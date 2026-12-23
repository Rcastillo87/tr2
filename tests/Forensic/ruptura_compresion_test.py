"""
p184 (D-113): estrategia «Ruptura tras compresión» (docs/estrategias/ruptura_compresion.py). Señales en series
sintéticas: rompe hacia arriba tras comprimirse → +1, hacia abajo → −1, sin compresión no entra; stop de la señal hasta
la media (con mínimo y máximo); sin mirar al futuro; Paper (500 velas) = backtest; parámetros inválidos; y con el motor
real, que la operación abre en la ruptura con el stop de la señal.
Uso: cd python-engine && venv/bin/python ../tests/Forensic/ruptura_compresion_test.py
"""
import json
import os
import sys

sys.path.insert(0, os.getcwd())
import numpy as np  # noqa: E402
import pandas as pd  # noqa: E402

from backtesting.engine import BacktestEngine  # noqa: E402
from backtesting.strategies.loader import build_strategy  # noqa: E402

D = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', 'docs', 'estrategias') + os.sep
fails = 0


def check(name, ok, d=''):
    global fails
    fails += 0 if ok else 1
    print(('PASS ' if ok else 'FAIL ') + name + ('' if ok else f'  -> {d}'))


def frame(close, freq='1D'):
    close = np.asarray(close, float)
    op = np.r_[close[0], close[:-1]]
    return pd.DataFrame({'time': pd.date_range('2024-01-01', periods=len(close), freq=freq), 'open': op,
                         'high': np.maximum(op, close) * 1.002, 'low': np.minimum(op, close) * 0.998, 'close': close,
                         'volume': np.full(len(close), 1000.0)})


def run(params, df):
    s = build_strategy(params)
    return s.generate_signals(s.prepare(df))


code = open(D + 'ruptura_compresion.py').read()
cfg = json.load(open(D + 'ruptura_compresion.config.json'))
P = dict(cfg, strategy_code=code, interval='D')
check('R0: configuración: 40 velas, 2 desviaciones, 120 de ventana, 20 %, 5 velas, stop 1–25 %, cortos',
      cfg == {'bb_period': 40, 'bb_std': 2.0, 'squeeze_window': 120, 'squeeze_pct': 20.0, 'recent_bars': 5,
              'min_sl_pct': 1.0, 'max_sl_pct': 25.0, 'allow_short': True}, cfg)

rng = np.random.default_rng(7)
wild = 100 * np.exp(np.cumsum(rng.normal(0, 0.03, 200)))                 # movido: bandas anchas
quiet = wild[-1] * (1 + rng.normal(0, 0.002, 60))                          # se comprime
up = quiet[-1] * np.exp(np.cumsum(np.full(15, 0.03)))                      # rompe hacia arriba
c = np.r_[wild, quiet, up]
out = run(P, frame(c))
sig = out['signal'].to_numpy()
b = len(wild) + len(quiet)
first = int(np.argmax(sig[b:] != 0)) + b if (sig[b:] != 0).any() else -1
check('R1: tras comprimirse, rompe hacia arriba → compra (+1) en las primeras velas de la ruptura',
      first != -1 and sig[first] == 1 and first - b <= 3, (first - b, sig[first] if first != -1 else None))
check('R2: mientras está movido (sin compresión) no entra aunque haya saltos', (sig[120:len(wild)] == 0).all(),
      np.nonzero(sig[120:len(wild)])[0][:5])
row = out.iloc[first]
exp_sl = float(np.clip(abs(row['close'] - row['rc_mid']) / row['close'] * 100, 1.0, 25.0))
check('R3: stop de la señal = distancia a la media al entrar (con mínimo 1 % y máximo 25 %)',
      abs(row['signal_sl_pct'] - exp_sl) < 1e-9 and np.isnan(out['signal_sl_pct'].iloc[first - 5]), (row['signal_sl_pct'], exp_sl))
down = quiet[-1] * np.exp(np.cumsum(np.full(15, -0.03)))
sd = run(P, frame(np.r_[wild, quiet, down]))['signal'].to_numpy()
fd = int(np.argmax(sd[b:] != 0)) + b
check('R4: tras comprimirse, rompe hacia abajo → corto (−1)', sd[fd] == -1 and fd - b <= 3, (fd - b, sd[fd]))
check('R5: sin historia suficiente (menos de 40 velas) no hay señales', (sig[:40] == 0).all())

bad = [t for t in range(b - 5, len(c)) if run(P, frame(c[:t + 1]))['signal'].iloc[-1] != sig[t]]
check('R6: sin mirar al futuro: la señal en t es la misma con datos hasta t que con toda la serie', bad == [], bad[:5])
w = [t for t in range(170, len(c), 3) if run(P, frame(c[max(0, t - 499):t + 1]))['signal'].iloc[-1] != sig[t]]
check('R7: Paper (últimas 500 velas) = backtest', w == [], w[:5])
far = run(dict(P, max_sl_pct=2.0, min_sl_pct=1.5), frame(c))
fs = far['signal_sl_pct'].dropna()
check('R8: el stop respeta el máximo y el mínimo configurados', len(fs) > 0 and fs.max() <= 2.0 + 1e-12 and fs.min() >= 1.5 - 1e-12)

for bad_p in ({'bb_period': 3}, {'squeeze_pct': 0}, {'min_sl_pct': 30, 'max_sl_pct': 20}, {'recent_bars': 0}):
    try:
        build_strategy(dict(P, **bad_p))
        check(f'R9: parámetros inválidos {bad_p} → error claro', False)
    except ValueError as ex:
        check(f'R9: parámetros inválidos {bad_p} → error claro', 'fuera de rango' in str(ex), str(ex))

st = build_strategy(dict(P, tp_pct=60.0, sl_pct=10.0, be_pct=99.0, max_duration=0, trailing_mode=None, close_on_opposite=True))
res = BacktestEngine(strategy=st, df=frame(c), initial_balance=10000, risk_per_trade_pct=1.0).run()
brk_time = frame(c)['time'].iloc[first + 1]                              # entra en la vela siguiente a la señal
t0 = next((t for t in res['trades'] if pd.Timestamp(t['entry_time']).tz_localize(None) == brk_time), None)
exp_stop = None
if t0 is not None:
    e = float(t0['entry_price'])
    exp_stop = e * (1 - float(out['signal_sl_pct'].iloc[first]) / 100)
check('R10: motor (con «Cierre por señal opuesta»): da vuelta y compra en la ruptura con el stop de la señal (no el SL fijo de 10 %)',
      t0 is not None and t0['side'] == 'long' and abs(float(t0['sl']) - exp_stop) / exp_stop < 1e-6,
      (t0 and (t0['side'], t0['sl'], exp_stop)))

print('\nRESULTADO: ' + ('TODO OK' if fails == 0 else f'{fails} FALLO(S)'))
sys.exit(0 if fails == 0 else 1)
