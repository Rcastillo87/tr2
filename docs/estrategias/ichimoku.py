"""
Ichimoku — sigue la tendencia cuando el precio está sobre la nube y la línea rápida sobre la lenta. Solo largos.
Portada de IchimokuStrategy (Freqtrade). En Freqtrade perdió por sus SALIDAS (stop 4 %, ROI que llegaba a 0 % a las
2 horas: cortaba una estrategia de tendencia en horas); las entradas y salidas por señal se portan idénticas y las
salidas por precio (SL, TP, trailing, duración) las elige la búsqueda por etapas de TR2.

Indicadores (como technical.indicators.ichimoku, con los periodos de la estrategia original 20/60/120/30):
  tenkan  = (máximo + mínimo de tenkan_period velas) / 2
  kijun   = (máximo + mínimo de kijun_period velas) / 2
  nube A  = (tenkan + kijun) / 2 de hace displacement-1 velas       (la nube que se ve HOY: calculada en el pasado)
  nube B  = (máximo + mínimo de senkou_b_period velas) / 2 de hace displacement-1 velas
  RSI 14 de Wilder (como TA-Lib).
  No se usa el chikou (mira al futuro).

Señales (vela cerrada, sin mirar al futuro):
  +1  ENTRADA: close > nube A y close > nube B y tenkan > kijun y RSI < rsi_max.
      entry_mode 'state' (por defecto, como Freqtrade): cada vela que cumple; el motor solo entra si no hay posición.
      entry_mode 'cross': solo la primera vela que cumple (no vuelve a entrar en la misma tendencia tras un SL).
  -1  SALIDA (con exit_on_opposite=true y allow_short=false: solo cierra el largo): close < nube A o tenkan < kijun.

Configuración recomendada de operación: exit_on_opposite=true (va en el JSON), close_on_opposite=false, SL y TP de
la búsqueda (TP amplio: la salida principal es la señal), max_duration 0 o amplio.
Con los periodos por defecto necesita 120 + 29 velas de historia: cabe en las 500 de Paper en cualquier temporalidad.
"""


class Ichimoku(BaseStrategy):
    name = 'ichimoku'
    allowed_regimes = ['TRENDING', 'RANGING', 'VOLATILE']

    def __init__(self, params: dict):
        super().__init__(params)
        self.allow_short = False   # solo largos: la señal -1 es SALIDA, nunca un corto
        self.tenkan_period = int(params.get('tenkan_period', 20))
        self.kijun_period = int(params.get('kijun_period', 60))
        self.senkou_b_period = int(params.get('senkou_b_period', 120))
        self.displacement = int(params.get('displacement', 30))
        self.rsi_period = int(params.get('rsi_period', 14))
        self.rsi_max = float(params.get('rsi_max', 70))
        self.entry_mode = str(params.get('entry_mode', 'state'))
        if not (self.tenkan_period >= 1 and self.kijun_period >= 1 and self.senkou_b_period >= 1
                and self.displacement >= 1 and self.rsi_period >= 1 and 0 < self.rsi_max <= 100
                and self.entry_mode in ('state', 'cross')
                and max(self.senkou_b_period, self.kijun_period) + self.displacement <= 450):
            raise ValueError("Ichimoku: parámetros fuera de rango (periodos>=1, displacement>=1, 0<rsi_max<=100, "
                             "entry_mode 'state' o 'cross', periodo mayor + displacement <= 450 para que Paper lo calcule)")

    @staticmethod
    def _rsi(x, n: int):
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

    def prepare(self, df):
        df = df.copy()
        hi, lo = df['high'].astype(float), df['low'].astype(float)
        mid = lambda n: (hi.rolling(n, min_periods=n).max() + lo.rolling(n, min_periods=n).min()) / 2
        df['tenkan'] = mid(self.tenkan_period)
        df['kijun'] = mid(self.kijun_period)
        shift = self.displacement - 1
        df['senkou_a'] = ((df['tenkan'] + df['kijun']) / 2).shift(shift)
        df['senkou_b'] = mid(self.senkou_b_period).shift(shift)
        df['rsi'] = self._rsi(df['close'], self.rsi_period)
        return df

    def generate_signals(self, df):
        df = df.copy()
        close = df['close'].astype(float)
        bull = ((close > df['senkou_a']) & (close > df['senkou_b']) & (df['tenkan'] > df['kijun'])
                & (df['rsi'] < self.rsi_max)).fillna(False)
        if self.entry_mode == 'cross':
            bull = bull & ~bull.shift(1, fill_value=False)
        exit_ = ((close < df['senkou_a']) | (df['tenkan'] < df['kijun'])).fillna(False)
        df['signal'] = np.where(bull, 1, np.where(exit_, -1, 0)).astype(int)
        return df
