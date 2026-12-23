"""
Tendencia con cortos — momentum de serie temporal (D-112, 23-dic).

Idea: estar del lado de la tendencia de cada moneda, también cuando baja. Comprada si el precio está por encima del de
hace lookback_days días; vendida en corto si está por debajo. No predice: sigue. Gana en los desplomes largos (como
diciembre de 2026 o el año 2022), que es justo cuando las estrategias que compran pierden todas juntas.

Por qué esta y no otras (prueba larga del 23-dic, velas diarias de Bybit 2020→2026, 13 monedas, costos y funding;
en cada semestre desde 2022 el número de días se eligió SOLO con lo anterior y se midió en ese semestre): +230 % en
total (+27 %/año), 7 de 10 semestres ganadores, +8,9 % en 2022 y +8,4 % en diciembre de 2026; parecido 0,00 a BTC y
0,12 a la cartera; eligió 30 días en los 10 semestres. Rotación, ruptura y reversión rindieron menos como complemento.

Señales (vela cerrada, sin mirar al futuro), en cada vela:
  +1  si cierre > cierre de hace N velas × (1 + band_pct/100)
  -1  si cierre < cierre de hace N velas × (1 − band_pct/100)
   0  en la banda muerta (si band_pct > 0) o sin historia suficiente
  N = lookback_days en velas del intervalo (30 días = 30 velas en 1D, 180 en 4h).
  La señal es CONTINUA (no solo en el cruce): con close_on_opposite=true el motor da vuelta la posición cuando la
  tendencia cambia, y si un stop la saca, vuelve a entrar en la vela siguiente mientras la tendencia siga. Así se
  reproduce la regla probada (siempre del lado de la tendencia).

Intervalos válidos: 1D (el probado), 4h y 2h. En 15m y 1h, 30 días pasan de 450 velas (Paper carga 500): no da señales,
para que el backtest no muestre algo que Paper/Real no pueden repetir.

Configuración recomendada de operación (formulario de backtest / config Paper):
  intervalo 1D · casilla «Cierre por señal opuesta» MARCADA (en el motor es close_on_opposite: cierra y abre la
  contraria; el formulario manda sobre el JSON: si queda sin marcar, no da vuelta y la estrategia no funciona) ·
  allow_short=true · SL de catástrofe amplio (p. ej. 15–20 %; la salida normal es la vuelta de la tendencia) ·
  TP amplio, 90 % (la plataforma pide menos de 100) · break-even 99 (= sin break-even; con 0 el stop pasa al precio de
  entrada apenas abre) · trailing apagado · duración máxima 0 (sin cierre por tiempo) · filtros de régimen, macro, BTC
  y volumen apagados (bloquearían la vuelta).
  Riesgo: bajo. Con el motor de TR2 (13 monedas, 1D, SL 18 %, TP 90 %, dic-2024 → 22-dic-2026, 1 % por operación):
  817 operaciones, win rate 32 %, PF 1,23, 10 de 13 monedas ganando, diciembre 2026 +25 % (suma); parecido −0,35 con la
  cartera. El backtest del formulario corta a fin del mes anterior (sin diciembre: PF 1,11).
"""


class TendenciaCortos(BaseStrategy):
    name = 'tendencia_cortos'
    allowed_regimes = ['TRENDING', 'RANGING', 'VOLATILE']

    BARS_PER_DAY = {'120': 12, '240': 6, 'D': 1, '1440': 1}
    MAX_WINDOW = 450          # velas de historia que la estrategia puede pedir (Paper carga 500)

    def __init__(self, params: dict):
        super().__init__(params)
        self.lookback_days = int(params.get('lookback_days', 30))
        self.band_pct = float(params.get('band_pct', 0.0))
        if not (self.lookback_days >= 2 and 0.0 <= self.band_pct < 50.0):
            raise ValueError('Tendencia con cortos: parámetros fuera de rango (lookback_days>=2, 0<=band_pct<50)')

    def lookback_bars(self) -> int | None:
        per_day = self.BARS_PER_DAY.get(str(self.interval))
        if per_day is None:
            return None
        n = self.lookback_days * per_day
        return n if n <= self.MAX_WINDOW else None

    def prepare(self, df):
        df = df.copy()
        n = self.lookback_bars()
        close = df['close'].astype(float)
        df['tc_ref'] = close.shift(n) if n is not None else np.nan
        df['tc_ret_pct'] = (close / df['tc_ref'] - 1.0) * 100.0
        return df

    def generate_signals(self, df):
        df = df.copy()
        r = df['tc_ret_pct']
        up = r > self.band_pct
        down = r < -self.band_pct
        df['signal'] = np.where(up, 1, np.where(down, -1, 0)).astype(int)
        return df
