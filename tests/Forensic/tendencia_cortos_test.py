"""
p183 (D-112): estrategia «Tendencia con cortos» (docs/estrategias/tendencia_cortos.py). Señales esperadas en series
sintéticas, sin mirar al futuro (la señal de la vela t es la misma con datos hasta t que con toda la serie), Paper
(500 velas) = backtest, intervalos sin señales, banda muerta, parámetros inválidos y, con el motor real, que con
close_on_opposite da vuelta la posición en cada cambio de tendencia (la regla probada en la prueba larga).
Uso: cd python-engine && venv/bin/python ../tests/Forensic/tendencia_cortos_test.py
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


def frame(close, freq='1D', start='2024-01-01'):
    close = np.asarray(close, float)
    n = len(close)
    op = np.r_[close[0], close[:-1]]
    return pd.DataFrame({'time': pd.date_range(start, periods=n, freq=freq), 'open': op, 'high': np.maximum(op, close) * 1.001,
                         'low': np.minimum(op, close) * 0.999, 'close': close, 'volume': np.full(n, 1000.0)})


def signals(params, df):
    s = build_strategy(params)
    return s.generate_signals(s.prepare(df))['signal'].to_numpy()


code = open(D + 'tendencia_cortos.py').read()
cfg = json.load(open(D + 'tendencia_cortos.config.json'))
P = dict(cfg, strategy_code=code, interval='D')

check('T0: configuración recomendada en el JSON: 30 días, sin banda, cortos y dar vuelta',
      cfg == {'lookback_days': 30, 'band_pct': 0.0, 'allow_short': True, 'close_on_opposite': True}, cfg)

# Sube 100 días, baja 100, sube 100 (precio exacto: se sabe en qué vela cambia el signo del retorno de 30 días)
c = np.r_[np.linspace(100, 200, 100), np.linspace(199, 100, 100), np.linspace(101, 220, 100)]
df = frame(c)
sig = signals(P, df)
ref = np.r_[np.full(30, np.nan), c[30:] / c[:-30] - 1]
exp = np.where(np.isnan(ref), 0, np.where(ref > 0, 1, np.where(ref < 0, -1, 0)))
check('T1: señal = signo del retorno de 30 velas (0 sin historia)', np.array_equal(sig, exp), np.nonzero(sig != exp)[0][:5])
check('T2: comprada en la subida, en corto en la bajada, comprada otra vez', sig[60] == 1 and sig[170] == -1 and sig[280] == 1,
      (sig[60], sig[170], sig[280]))
check('T3: sin señal en las primeras 30 velas (no inventa historia)', (sig[:30] == 0).all())

bad = [t for t in range(30, len(c)) if signals(P, df.iloc[:t + 1])[-1] != sig[t]]
check('T4: sin mirar al futuro: la señal en t es la misma con datos hasta t que con toda la serie', bad == [], bad[:5])
w500 = [t for t in range(40, len(c), 7) if signals(P, df.iloc[max(0, t - 499):t + 1])[-1] != sig[t]]
check('T5: Paper (últimas 500 velas) = backtest en cada vela', w500 == [], w500[:5])

# Intervalos
c4 = np.r_[np.linspace(100, 150, 400), np.linspace(149, 90, 400)]
s4 = signals(dict(P, interval='240'), frame(c4, '4h'))
check('T6: en 4h usa 180 velas (30 días)', s4[179] == 0 and s4[180] == 1 and s4[-1] == -1, (s4[179], s4[180], s4[-1]))
check('T7: en 1h y 15m (más de 450 velas) no da señales', (signals(dict(P, interval='60'), frame(c4, '1h')) == 0).all()
      and (signals(dict(P, interval='15'), frame(c4, '15min')) == 0).all()
      and build_strategy(dict(P, interval='60')).lookback_bars() is None)

check('T7b: en 4h, 80 días (480 velas > 450 que alcanza Paper) no da señales', build_strategy(dict(P, interval='240', lookback_days=80)).lookback_bars() is None
      and (signals(dict(P, interval='240', lookback_days=80), frame(c4, '4h')) == 0).all())

# Banda muerta
flat = 100 * (1 + 0.01 * np.sin(np.arange(200) / 5))      # ±1 %: sin tendencia
check('T8: con banda de 3 %, un lateral de ±1 % no da señales; sin banda sí', (signals(dict(P, band_pct=3.0), frame(flat)) == 0).all()
      and (signals(P, frame(flat)) != 0).any())

for bad_p in ({'lookback_days': 1}, {'band_pct': -1}, {'band_pct': 60}):
    try:
        build_strategy(dict(P, **bad_p))
        check(f'T9: parámetros inválidos {bad_p} -> error claro', False)
    except ValueError as ex:
        check(f'T9: parámetros inválidos {bad_p} -> error claro', 'fuera de rango' in str(ex), str(ex))

# Motor real: con close_on_opposite da vuelta en cada cambio de tendencia (siempre del lado de la tendencia)
st = build_strategy(dict(P, sl_pct=50.0, tp_pct=90.0, be_pct=99.0, max_duration=0, trailing_mode=None))
res = BacktestEngine(strategy=st, df=df.copy(), initial_balance=10000, risk_per_trade_pct=1.0).run()
tr = [t for t in res['trades'] if t.get('exit_reason') != 'end_of_data'] + [t for t in res['trades'] if t.get('exit_reason') == 'end_of_data']
sides = [t['side'] for t in tr]
check('T10: motor: compra, da vuelta a corto, da vuelta a compra (3 operaciones, la última abierta al final)',
      sides == ['long', 'short', 'long'], [(t['side'], t.get('exit_reason')) for t in tr])
check('T11: la compra del final gana y el corto de la bajada gana (sigue la tendencia)',
      len(tr) == 3 and tr[1]['pnl'] > 0 and tr[2]['pnl'] > 0, [round(t['pnl'], 1) for t in tr])

print('\nRESULTADO: ' + ('TODO OK' if fails == 0 else f'{fails} FALLO(S)'))
sys.exit(0 if fails == 0 else 1)
