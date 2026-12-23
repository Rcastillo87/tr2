"""
Ruptura tras compresión — compra o vende en corto cuando el precio rompe después de un periodo muy quieto (D-113, 23-dic).

Idea: cuando las bandas de Bollinger se estrechan (el mercado se «comprime»), suele venir un movimiento fuerte. Si el
precio rompe la banda de arriba poco después de comprimirse, compra; si rompe la de abajo, vende en corto.

Por qué esta (prueba larga del 23-dic, velas diarias de Bybit 2020→2026, 13 monedas, costos y funding; en cada semestre
desde 2022 la longitud se eligió SOLO con lo anterior): +130 % en total (+18 %/año), 7 de 10 semestres ganadores, eligió
40 velas en los 10 semestres. Como complemento de la cartera fue más floja que la tendencia (diciembre 2026: +1,3 %).

Señales (vela cerrada, sin mirar al futuro):
  Bandas de `bb_period` velas (40) a `bb_std` desviaciones (2). Ancho = (banda alta − banda baja) ÷ media.
  «Comprimida» = el ancho está entre el `squeeze_pct` % (20 %) más angosto de las últimas `squeeze_window` velas (120),
  en alguna de las últimas `recent_bars` velas (5).
  +1  comprimida y cierre > banda alta  ·  −1  comprimida y cierre < banda baja  ·  0  el resto.
  Stop de cada señal (signal_sl_pct): hasta la media de las bandas en el momento de entrar (la prueba larga salía al
  volver a la media), con un mínimo de `min_sl_pct` (1 %) y un máximo de `max_sl_pct` (25 %). Diferencia con la prueba
  larga: allí la salida seguía a la media día a día; aquí el stop queda fijo donde estaba la media al entrar (el
  trailing por ATR del formulario puede acompañar la subida).

Historia: 160 velas (40 + 120): sirve en 1D (el probado), 4h y 2h; Paper carga 500.
Configuración recomendada: 1D · allow_short=true · TP amplio (p. ej. 60 %) · break-even 99 (= sin break-even) ·
  trailing ATR (p. ej. 2×) o sin trailing · duración máxima 0 · filtros apagados · «Cierre por señal opuesta» marcado
  (si rompe al revés, da vuelta) · riesgo bajo.
"""


class RupturaCompresion(BaseStrategy):
    name = 'ruptura_compresion'
    allowed_regimes = ['TRENDING', 'RANGING', 'VOLATILE']

    def __init__(self, params: dict):
        super().__init__(params)
        self.bb_period = int(params.get('bb_period', 40))
        self.bb_std = float(params.get('bb_std', 2.0))
        self.squeeze_window = int(params.get('squeeze_window', 120))
        self.squeeze_pct = float(params.get('squeeze_pct', 20.0))
        self.recent_bars = int(params.get('recent_bars', 5))
        self.min_sl_pct = float(params.get('min_sl_pct', 1.0))
        self.max_sl_pct = float(params.get('max_sl_pct', 25.0))
        if not (self.bb_period >= 5 and self.bb_std > 0 and self.squeeze_window >= 20 and 0 < self.squeeze_pct < 100
                and self.recent_bars >= 1 and 0 < self.min_sl_pct <= self.max_sl_pct < 100):
            raise ValueError('Ruptura tras compresión: parámetros fuera de rango')

    def prepare(self, df):
        df = df.copy()
        close = df['close'].astype(float)
        mid = close.rolling(self.bb_period).mean()
        sd = close.rolling(self.bb_period).std()
        df['rc_mid'], df['rc_up'], df['rc_lo'] = mid, mid + self.bb_std * sd, mid - self.bb_std * sd
        width = (df['rc_up'] - df['rc_lo']) / mid
        cut = width.rolling(self.squeeze_window, min_periods=self.squeeze_window // 2).quantile(self.squeeze_pct / 100.0)
        tight = (width <= cut).astype(float).where(cut.notna())
        df['rc_tight'] = tight.rolling(self.recent_bars, min_periods=1).max().fillna(0.0) > 0
        return df

    def generate_signals(self, df):
        df = df.copy()
        c = df['close'].astype(float)
        long_ = df['rc_tight'] & (c > df['rc_up'])
        short = df['rc_tight'] & (c < df['rc_lo'])
        df['signal'] = np.where(long_, 1, np.where(short, -1, 0)).astype(int)
        dist = ((c - df['rc_mid']).abs() / c * 100.0).clip(lower=self.min_sl_pct, upper=self.max_sl_pct)
        df['signal_sl_pct'] = np.where(df['signal'] != 0, dist, np.nan)
        return df
