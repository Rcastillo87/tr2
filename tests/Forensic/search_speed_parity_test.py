"""
p200: la búsqueda más rápida da EXACTAMENTE lo mismo y prueba lo mismo.
V1 lo compartido entre backtests (shared) no cambia nada: mismos trades, métricas y curva que cada uno por su cuenta y que la referencia
V2 vela tranquila (_quiet) y trailing de una pasada (_trail_sweep) = minuto a minuto, también con el precio pegado al SL
V3 métricas y desglose mensual = los de antes con pandas (reference/metrics_ref.py)
V4 una estrategia que cambia las velas o escribe en ellas no contamina a las demás
V5 velas en disco: mismas velas, una lectura de la base por moneda, carpeta privada que se borra (también la de una búsqueda muerta)
V6 la cantidad de pruebas no baja: opciones de las etapas y topes vigentes
  cd python-engine && venv/bin/python ../tests/Forensic/search_speed_parity_test.py
"""
import importlib.util
import os
import random
import stat
import sys
import tempfile
import warnings
from datetime import timedelta
from pathlib import Path

import numpy as np
import pandas as pd

warnings.filterwarnings('ignore')
sys.path.insert(0, os.getcwd())
HERE = Path(__file__).resolve().parent


def module(name, path):
    spec = importlib.util.spec_from_file_location(name, path)
    m = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(m)
    return m


import cli.param_search as ps  # noqa: E402
from api.v1.backtest import build_monthly_breakdown  # noqa: E402
from backtesting import metrics as mt  # noqa: E402
from backtesting.engine import BacktestEngine  # noqa: E402
from backtesting.strategies.loader import build_strategy  # noqa: E402
from cli import staged_search as ss  # noqa: E402

old_metrics = module('metrics_ref', HERE / 'reference' / 'metrics_ref.py').calculate_metrics
COUNTS = (270, 133, 55, 200, 2, 5, 30)   # medidas en p199
fails = 0


def check(name, ok, detail=''):
    global fails
    fails += 0 if ok else 1
    print(('PASS ' if ok else 'FAIL ') + name + (f'  -> {detail}' if detail != '' and not ok else ''))


CODE = """class T(BaseStrategy):
    def generate_signals(self, df):
        df['signal'] = 0
        x = np.random.default_rng(7).random(len(df))
        df.loc[x < 0.05, 'signal'] = 1
        df.loc[x > 0.95, 'signal'] = -1
        return df
"""
start, end = ps.synthetic_data(['XAUSDT'], ['60', '240'], 8)
end_n = ps.naive_utc(end)
cuts = ps.segment_cuts(start, end)
rng = random.Random(4)
cfgs = [ss.clean(c) for c in rng.sample(ss.stage1(), 25) + ss.sorteo(70, 3, True, ['TRENDING', 'RANGING'])]


def engine(cfg, iv, **kw):
    d = ps.DATA[('XAUSDT', iv)]
    s = build_strategy(dict(cfg, strategy_code=CODE, symbol='XAUSDT', interval=iv, commission_pct=0.055, slippage_pct=0.05, allow_short=True))
    s.macro_df = d.macro_df
    return BacktestEngine(s, d.df, minute_df=kw.pop('minute_df', d.minute_df), trade_from=start, **kw)


# V1 y V2: compartido y atajos contra el motor minuto a minuto (sin atajos)
class Slow(BacktestEngine):
    def _quiet(self, *a):
        return False

    def _trail_sweep(self, *a):
        return None


diff, n, used = 0, 0, dict(quiet=0, sweep=0)
q0, w0 = BacktestEngine._quiet, BacktestEngine._trail_sweep


def q1(self, *a):
    r = q0(self, *a)
    used['quiet'] += r
    return r


def w1(self, *a):
    r = w0(self, *a)
    used['sweep'] += r is not None
    return r


BacktestEngine._quiet, BacktestEngine._trail_sweep = q1, w1
for iv in ('60', '240'):
    shared = {}
    d = ps.DATA[('XAUSDT', iv)]
    grid = d.minute_df.copy()   # precios en escalones de 0,1: muchos toques exactos del SL y del TP
    for c in ('open', 'high', 'low', 'close'):
        grid[c] = grid[c].round(1)
    for minute, share in ((d.minute_df, shared), (grid, {})):
        for cfg in cfgs:
            fast = engine(cfg, iv, minute_df=minute, shared=share).run()
            alone = engine(cfg, iv, minute_df=minute)
            alone.__class__ = Slow
            slow = alone.run()
            n += len(slow['trades'])
            diff += fast['trades'] != slow['trades'] or fast['metrics'] != slow['metrics']
BacktestEngine._quiet, BacktestEngine._trail_sweep = q0, w0
check(f'V1-V2 {len(cfgs) * 4} backtests ({n} operaciones): idénticos al minuto a minuto', diff == 0 and n > 5000, (diff, n))
check('V2 los atajos se usan de verdad', used['quiet'] > 5000 and used['sweep'] > 1000, used)

# V2b: recorrido de una vela suelta, con precios pegados al SL (redondeo a 8 decimales)
bad = 0
g = np.random.default_rng(11)
for k in range(6000):
    long = bool(k % 2)
    unit = (100.0, 0.004, 1.0)[k % 3]
    entry = round(unit * (1 + g.normal(0, 0.01)), 8)
    e = engine(dict(ss.BASE, sl_pct=2.0, tp_pct=6.0, trailing_mode=('fixed', 'atr')[k % 4 > 1], trailing_distance_pct=0.4,
                    trailing_atr_mult=0.5, trailing_activation_buffer_pct=(0.0, 0.3)[k % 5 > 2]), '240') if k < 8 or k % 500 == 0 else e
    walk = entry * (1 + np.cumsum(g.normal(0, 0.0008, 60)))
    spread = entry * np.abs(g.normal(0, 0.0004, 60))
    hs, ls = walk + spread, walk - spread
    if k % 3 == 0:
        hs, ls = np.round(hs, 8 if unit < 1 else 2), np.round(ls, 8 if unit < 1 else 2)
    sgn = 1 if long else -1
    pos = dict(side='long' if long else 'short', entry_price=entry, sl=round(entry * (1 - sgn * 0.02), 8), tp1=entry * (1 + sgn * 0.03) if k % 7 else None,
               be_level=entry * (1 + sgn * (0.004 if k % 4 else 9)), be_activated=False, trailing_applied=False, partial=None)
    a, b = dict(pos), dict(pos)
    atr = entry * 0.006
    ra = e._scan(a, hs, ls, atr)
    slow = [None, None, None]
    for i in range(60):
        lv, why = e._step(b, float(hs[i]), float(ls[i]), atr)
        if lv is not None:
            slow = [i, lv, why]
            break
    bad += list(ra) != slow or a != b or (e._quiet(pos, hs.max(), ls.min(), atr) and b != pos)
check('V2b 6.000 velas sueltas: misma salida, mismo SL y mismas marcas que la regla minuto a minuto', bad == 0, bad)

# V2c: justo en el borde
e = engine(dict(ss.BASE, sl_pct=2.0, tp_pct=6.0, trailing_mode='fixed', trailing_distance_pct=1.0), '240')
edge = []
for side, sgn in (('long', 1), ('short', -1)):
    pos = dict(side=side, entry_price=100.0, sl=100.0 - 2 * sgn, tp1=100.0 + 6 * sgn, be_level=100.0 + 3 * sgn, be_activated=False, trailing_applied=False, partial=None)

    def quiet(good, against, p=pos, long=side == 'long'):
        return e._quiet(p, good if long else against, against if long else good, None)
    e._trail_mode = None
    edge += [quiet(100.0 + sgn, 100.0 - 1.9 * sgn) is True, quiet(100.0 + sgn, 100.0 - 2 * sgn) is False,
             quiet(100.0 + 3 * sgn, 100.0) is False, quiet(100.0 + 6 * sgn, 100.0, dict(pos, be_activated=True)) is False,
             quiet(float('nan'), 100.0) is False, quiet(100.0, float('nan')) is False]
    e._trail_mode = 'fixed'
    # el SL se redondea a 8 decimales: 101,000000004 − 1 % queda en 100,00000000 y un precio de 100,000000002 NO lo toca
    for tail in (0.2, 0.4, -0.4):
        good = np.array([101 + sgn * 0.4e-8 if sgn > 0 else 99 - 0.4e-8, 100.5 + 0 * sgn if sgn > 0 else 99.5])
        bad_ = np.array([100.2 if sgn > 0 else 99.8, 100.0 + sgn * tail * 1e-8])
        hs, ls = (good, bad_) if sgn > 0 else (bad_, good)
        a, b = dict(pos, be_activated=True, sl=100.0 - sgn), dict(pos, be_activated=True, sl=100.0 - sgn)
        hs, ls = np.append(hs, [100.3] * 10), np.append(ls, [100.3 if sgn > 0 else 99.7] * 10) if sgn > 0 else np.append(ls, [99.7] * 10)
        if sgn < 0:
            hs[2:] = 99.7
        ra, want = e._scan(a, hs, ls, None), (None, None, None)
        for i in range(len(hs)):
            lv, why = e._step(b, float(hs[i]), float(ls[i]), None)
            if lv is not None:
                want = (i, lv, why)
                break
        edge.append(tuple(ra) == want and a == b)
check('V2c en el borde exacto (toca el SL, toca el TP, sin precio, redondeo a 8 decimales): igual que la regla', all(edge), edge)
d = ps.DATA[('XAUSDT', '240')]
wide = d.df.copy()   # la vela grande de Bybit puede no coincidir con sus minutos
wide['low'], wide['high'] = wide['low'] * 0.997, wide['high'] * 1.003
dds = []
for cls in (BacktestEngine, Slow):
    s = build_strategy(dict(cfgs[3], strategy_code=CODE, symbol='XAUSDT', interval='240', commission_pct=0.055, slippage_pct=0.05))
    dds.append(cls(s, wide, minute_df=d.minute_df, trade_from=start).run()['metrics']['max_drawdown_floating_pct'])
minute_dd = []
for c in cfgs[:20]:
    s, s2 = (build_strategy(dict(c, strategy_code=CODE, symbol='XAUSDT', interval='240', commission_pct=0.055, slippage_pct=0.05)) for _ in '12')
    s.sl_atr_mult = s2.sl_atr_mult = getattr(s, 'sl_atr_mult', 2.0)
    if s.is_auto() if hasattr(s, 'is_auto') else c.get('sl_level_mode') == 'atr' or c.get('trailing_mode') == 'atr':
        continue   # el ATR sí mira la vela grande
    s.compute_signals = s2.compute_signals = lambda _d, f=d.df: build_strategy(dict(cfgs[0], strategy_code=CODE, symbol='XAUSDT', interval='240')).compute_signals(f.copy())
    r1 = BacktestEngine(s, d.df, minute_df=d.minute_df, trade_from=start).run()
    w2 = s2.compute_signals(None).assign(low=wide['low'], high=wide['high'])
    s2.compute_signals = lambda _d, w=w2: w
    s2.regime_filter = s.regime_filter = False
    r2 = BacktestEngine(s2, wide, minute_df=d.minute_df, trade_from=start).run()
    minute_dd.append(r1['metrics']['max_drawdown_floating_pct'] == r2['metrics']['max_drawdown_floating_pct'])
check('V2d la caída flotante sale de los minutos, no de la vela grande', dds[0] == dds[1] and len(minute_dd) > 3 and all(minute_dd), (dds, minute_dd))

# V3: métricas y meses contra la versión con pandas
def old_months(trades, start, end):
    rows = {str(p): dict(month=str(p), total_trades=0, wins=0, losses=0, win_rate=0.0, total_pnl=0.0, total_pnl_pct=0.0)
            for p in pd.period_range(start.replace(tzinfo=None), (end - timedelta(seconds=1)).replace(tzinfo=None), freq='M')}
    df = pd.DataFrame(mt.counted_trades(trades))
    if len(df):
        df['month'] = pd.to_datetime(df['entry_time'], utc=True).dt.strftime('%Y-%m')
        for m, x in df.groupby('month'):
            w = int((x['pnl'] > 0).sum())
            rows[m] = dict(month=m, total_trades=len(x), wins=w, losses=len(x) - w, win_rate=round(w / len(x) * 100, 2),
                           total_pnl=round(float(x['pnl'].sum()), 4), total_pnl_pct=round(float(x['pnl_pct'].sum()), 4))
    return [rows[k] for k in sorted(rows)]


bad = []
for cfg in cfgs[:60]:
    t = engine(cfg, '60', shared={}).run()['trades']
    for part in (t, t[:1], t[:2], [x for x in t if x['pnl'] > 0], [x for x in t if x['pnl'] <= 0], []):
        a, b = mt.calculate_metrics(part, 10000.0), old_metrics(part, 10000.0)
        if a != b:
            bad.append({k: (a[k], b[k]) for k in a if a[k] != b[k]})
        if build_monthly_breakdown(part, 10000.0, start, end) != old_months(part, start, end):
            bad.append('meses')
check('V3 métricas y meses idénticos a los de pandas (también con 0, 1 y 2 operaciones, solo ganadas y solo perdidas)', not bad, bad[:2])
bogota = [dict(pnl=1.0, pnl_pct=0.1, entry_time=pd.Timestamp('2025-01-31 22:00', tz='America/Bogota'))]
check('V3b el mes es el de UTC', build_monthly_breakdown(bogota, 1e4)[0]['month'] == '2025-02')
zero = [dict(x, pnl=0.0, pnl_pct=0.0) if k % 3 == 0 else x for k, x in enumerate(engine(cfgs[2], '60').run()['trades'])]
check('V3d una operación en 0 no es ganada', mt.calculate_metrics(zero) == old_metrics(zero) and build_monthly_breakdown(zero, 1e4, start, end) == old_months(zero, start, end))
bare = [dict(pnl=5.0), dict(pnl=-2.0)]
check('V3c operaciones sin fecha, régimen ni %: igual que antes', mt.calculate_metrics(bare) == old_metrics(bare))

# V4: estrategias que cambian las velas
base = cfgs[:12]
mixed = [dict(c, volume_filter=bool(k % 2), volume_filter_period=20, volume_filter_mult=1.0) for k, c in enumerate(base)]
SHIFT = CODE.replace("        df['signal'] = 0", "        df['close'] = df['close'] * 1.01\n        df['high'] = df['high'] * 1.01\n        df['signal'] = 0")
CUT = CODE.replace('        return df', '        return df.iloc[40:].reset_index(drop=True)')
for label, code, same in (('escribe en lo que recibe', CODE, True), ('cambia precios', SHIFT, False), ('quita velas', CUT, False)):
    before = ps.DATA[('XAUSDT', '60')].df.copy()
    ps.SIGNAL_CACHE.clear(), ps.SHARED.clear()
    together = ps.evaluate_segments('t', code, {}, 'XAUSDT', '60', mixed, start, cuts, end_n)
    joined = bool(ps.SHARED.get(('XAUSDT', '60')))
    single = []
    for c in mixed:
        ps.SIGNAL_CACHE.clear(), ps.SHARED.clear()
        single.append(ps.evaluate_segments('t', code, {}, 'XAUSDT', '60', [c], start, cuts, end_n)[0][1:])
    check(f'V4 estrategia que {label}: juntas = de a una, y los datos quedan intactos', [x[1:] for x in together] == single
          and joined is same and before.equals(ps.DATA[('XAUSDT', '60')].df) and list(before) == list(ps.DATA[('XAUSDT', '60')].df))

# V5: velas en disco
root = Path(tempfile.mkdtemp())
(root / 'tr2_busqueda_muerta').mkdir()
(root / 'otra_cosa').mkdir()
full = {k: v for k, v in ps.DATA.items()}
full[('XAUSDT', '240')].minute_df = full[('XAUSDT', '60')].minute_df   # como load_backtest_data: un solo 1m por moneda
reads = []


def load(sym):
    reads.append(sym)
    ps.DATA.update({k: v for k, v in full.items() if k[0] == sym})
    ps.DATA[(sym, 'D')] = None


st = ps.CandleStore(load, str(root))
check('V5 borra la carpeta de una búsqueda muerta y nada más', [p.name for p in root.iterdir()] == ['otra_cosa'])
for _ in range(3):
    ps.drop_data(['XAUSDT'])
    st.load('XAUSDT')
a, b = ps.DATA[('XAUSDT', '60')], full[('XAUSDT', '60')]
check('V5b tres etapas = una lectura de la base, con las mismas velas (y la que no tiene datos sigue sin datos)', reads == ['XAUSDT'] and a is not b
      and a.df.equals(b.df) and a.minute_df.equals(b.minute_df) and str(a.df['time'].dtype) == str(b.df['time'].dtype)
      and ps.DATA[('XAUSDT', 'D')] is None and a.minute_df is ps.DATA[('XAUSDT', '240')].minute_df)
folder = next(p for p in root.iterdir() if p.name.startswith('tr2_busqueda_'))
check('V5c la carpeta es privada y se borra al terminar', stat.S_IMODE(folder.stat().st_mode) == 0o700 and st.close() is None and not folder.exists())
st = ps.CandleStore(load, str(root))
st.MIN_FREE_MB = 10 ** 12
reads.clear()
for _ in range(2):
    st.load('XAUSDT')
check('V5d sin espacio en disco: lee de la base como antes y no deja nada', reads == ['XAUSDT'] * 2 and [p.name for p in root.iterdir()] == ['otra_cosa'])
(root / 'otra_cosa').rmdir(), root.rmdir()
src = Path('cli/param_search.py').read_text()
tail = src[src.index('def run_mode('):]
check('V5e la búsqueda por temporalidad la usa y la cierra siempre', 'store_candles.load(sym)' in tail and 'store_candles.close()' in tail[tail.rindex('    finally:'):])

# V6: ni una prueba menos
s1 = ss.stage1()
b5 = [ss.clean(c) for c in s1[:5]]
counts = (len(s1), len(ss.stage2a(b5)), len(ss.stage3a(b5, True)), len(ss.sorteo(ss.SORTEO, 1, True, ['TRENDING'])), ss.REFINE, ss.TOP, ss.SEEDS_MAX)
check('V6 ni una prueba menos que antes de p200 (etapas, sorteo, refinamiento, historial)', counts == COUNTS, counts)

print('\nRESULTADO:', 'TODO OK' if fails == 0 else f'{fails} FALLO(S)')
sys.exit(1 if fails else 0)
