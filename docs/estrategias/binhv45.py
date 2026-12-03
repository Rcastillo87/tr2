"""
BinHV45 — compra la vela de pánico que perfora la banda de Bollinger inferior y sale en el rebote. Solo largos.
Portada de BinHV45_ROI4 (Freqtrade, zevrichards; validada por el dueño: +25,3 % en 2,5 años, sin sesgo de futuro).

Señal (vela cerrada, sin mirar al futuro):
  +1  ENTRADA cuando, en la misma vela:
      - Bollinger(bb_period, bb_std) con desviación poblacional (como TA-Lib): delta = media - banda inferior > 0,
        banda inferior de la vela anterior > 0 y delta > close * bbdelta_pct %  (hay volatilidad)
      - |close - close anterior| > close * closedelta_pct %                       (vela grande)
      - close - low < delta * tail_ratio                                         (cierra cerca del mínimo)
      - close < banda inferior de la vela ANTERIOR y close <= close anterior      (perfora la banda)
      - volumen > 0 y < media de volumen (30 velas) de la vela anterior * 20      (sin velas de volumen anómalo)
      - filtro de tendencia corta (trend_filter=true): NO opera si en velas de trend_tf_minutes (30 m por defecto)
        el último cierre YA CERRADO está bajo su EMA 20, la EMA 20 bajo la EMA 50 y el RSI 14 < 45 (caída en curso).
        Se calcula con las velas de 30 m que forman las de 15 m: una vela de 15 m usa la última vela de 30 m que
        terminó a la vez que ella o antes (nunca la que todavía está abierta).
  Nunca da -1: la salida es por SL, TP y duración máxima.

Diferencias con Freqtrade (decididas por el dueño, 02-dic):
  - Temporalidad 15 m (TR2 no tiene 5 m; la versión de 15 m del dueño dio +21,7 %).
  - El filtro bajista de 1 h (EMA 200) no cabe en las 500 velas de Paper: se usa el filtro «Tendencia macro H4» de
    TR2 (macro_trend_filter=true en la config).
  - El ROI escalonado (4 % → 2 % a los 60 min → 1 % a los 180 min) se aproxima con tp_pct, cierre parcial y
    max_duration; la búsqueda por etapas elige los valores.
  - Sin «cooldown» ni «StoplossGuard» de Freqtrade.

EMA y RSI como TA-Lib (EMA sembrada con la media simple de las primeras n; RSI de Wilder sembrado igual): mismas
señales que Freqtrade con los mismos datos.
"""


class BinHV45(BaseStrategy):
    name = 'binhv45'
    allowed_regimes = ['TRENDING', 'RANGING', 'VOLATILE']

    def __init__(self, params: dict):
        super().__init__(params)
        self.allow_short = False   # solo largos, sin importar la configuración
        self.bb_period = int(params.get('bb_period', 40))
        self.bb_std = float(params.get('bb_std', 2.0))
        self.bbdelta_pct = float(params.get('bbdelta_pct', 0.7))
        self.closedelta_pct = float(params.get('closedelta_pct', 1.75))
        self.tail_ratio = float(params.get('tail_ratio', 0.25))
        self.volume_period = int(params.get('volume_period', 30))
        self.volume_max_mult = float(params.get('volume_max_mult', 20.0))
        self.trend_filter = str(params.get('trend_filter', True)).strip().lower() not in ('false', '0', 'no', 'off', '')
        self.trend_tf_minutes = int(params.get('trend_tf_minutes', 30))
        if not (self.bb_period >= 2 and self.bb_std > 0 and self.bbdelta_pct >= 0 and self.closedelta_pct >= 0
                and self.tail_ratio > 0 and self.volume_period >= 1 and self.volume_max_mult > 0
                and self.trend_tf_minutes >= 1):
            raise ValueError('BinHV45: parámetros fuera de rango (bb_period>=2, bb_std>0, bbdelta_pct>=0, '
                             'closedelta_pct>=0, tail_ratio>0, volume_period>=1, volume_max_mult>0, trend_tf_minutes>=1)')

    # ---- indicadores como TA-Lib ----
    @staticmethod
    def _ema(x, n: int):
        x = np.asarray(x, float)
        out = np.full(len(x), np.nan)
        if len(x) < n:
            return out
        a = 2.0 / (n + 1)
        out[n - 1] = x[:n].mean()
        for i in range(n, len(x)):
            out[i] = a * x[i] + (1 - a) * out[i - 1]
        return out

    @staticmethod
    def _rsi(x, n: int = 14):
        x = np.asarray(x, float)
        out = np.full(len(x), np.nan)
        if len(x) <= n:
            return out
        d = np.diff(x)
        up, dn = np.clip(d, 0, None), np.clip(-d, 0, None)
        au, ad = up[:n].mean(), dn[:n].mean()
        out[n] = 100.0 if ad == 0 else 100 - 100 / (1 + au / ad)
        for i in range(n + 1, len(x)):
            au = (au * (n - 1) + up[i - 1]) / n
            ad = (ad * (n - 1) + dn[i - 1]) / n
            out[i] = 100.0 if ad == 0 else 100 - 100 / (1 + au / ad)
        return out

    def base_minutes(self) -> int:
        iv = str(self.interval)
        return 1440 if iv in ('D', '1440') else int(iv)

    def downtrend(self, df):
        """1 = caída en curso en las velas de trend_tf_minutes ya cerradas (ver docstring); NaN antes de la primera."""
        base = self.base_minutes()
        tf = max(self.trend_tf_minutes, base)
        t = pd.to_datetime(df['time'])
        if t.dt.tz is not None:
            t = t.dt.tz_convert('UTC').dt.tz_localize(None)
        close_s = ((t + pd.Timedelta(minutes=base) - pd.Timestamp(0)) // pd.Timedelta(seconds=1)).to_numpy()  # cierre (s)
        ends = (close_s % (tf * 60)) == 0                                       # vela que cierra a la vez que una de tf
        sub = df['close'].to_numpy(float)[ends]
        e20, e50, rsi = self._ema(sub, 20), self._ema(sub, 50), self._rsi(sub, 14)
        with np.errstate(invalid='ignore'):   # sin historia de EMA/RSI cuenta como «no cae» (igual que Freqtrade)
            flag = ((sub < e20) & (e20 < e50) & (rsi < 45)).astype(float)
        col = np.full(len(df), np.nan)        # antes de la primera vela de tf cerrada: NaN (no opera)
        col[ends] = flag
        return pd.Series(col, index=df.index).ffill()

    def prepare(self, df):
        df = df.copy()
        close = df['close'].astype(float)
        mid = close.rolling(self.bb_period, min_periods=self.bb_period).mean()
        std = close.rolling(self.bb_period, min_periods=self.bb_period).std(ddof=0)
        df['bb_lower'] = mid - self.bb_std * std
        df['bb_delta'] = (mid - df['bb_lower']).abs()
        df['closedelta'] = (close - close.shift(1)).abs()
        df['tail'] = (close - df['low'].astype(float)).abs()
        df['volume_mean_slow'] = df['volume'].astype(float).rolling(self.volume_period, min_periods=self.volume_period).mean()
        df['in_downtrend'] = self.downtrend(df) if self.trend_filter else 0.0
        return df

    def generate_signals(self, df):
        df = df.copy()
        close, vol = df['close'].astype(float), df['volume'].astype(float)
        lower_prev = df['bb_lower'].shift(1)
        entry = (
            (df['in_downtrend'] == 0)
            & (df['bb_delta'] > 0)
            & (lower_prev > 0)
            & (df['bb_delta'] > close * self.bbdelta_pct / 100.0)
            & (df['closedelta'] > close * self.closedelta_pct / 100.0)
            & (df['tail'] < df['bb_delta'] * self.tail_ratio)
            & (close < lower_prev)
            & (close <= close.shift(1))
            & (vol < df['volume_mean_slow'].shift(1) * self.volume_max_mult)
            & (vol > 0)
        )
        df['signal'] = np.where(entry.fillna(False), 1, 0).astype(int)
        return df
