"""
p149 (D-86): el motor de la búsqueda sin modos de consola ni enfoques (reemplaza a param_search_v3_test, que probaba
los espacios de sorteo por enfoque, quitados). Sin DB: datos sintéticos y el motor real.
A regla «gana»: mínimo de operaciones, gana al elegir Y en la validación (un PF bajo no descarta: lo marca la etiqueta).
M corrida real (tres tramos) por moneda y por temporalidad: filas con lo que usa Laravel, serializables a JSON, sin
  claves de esquemas anteriores (discarded, oos_ok, m1).
F filtros: régimen solo si la estrategia limita regímenes; la caché de señales distingue nivel de volumen y BTC.
Uso: cd python-engine && venv/bin/python ../tests/Forensic/search_engine_v5_test.py
Antes del parche: FALLAN A1 (accept pedía enfoque) y M3.
"""
import json
import os
import sys

sys.path.insert(0, os.getcwd())

import cli.param_search as ps  # noqa: E402
from cli import staged_search as ss  # noqa: E402

fails = 0


def check(name, ok, detail=''):
    global fails
    fails += 0 if ok else 1
    print(('PASS ' if ok else 'FAIL ') + name + (f'  -> {detail}' if detail != '' else ''))


def seg(pnl, n=20):
    gp, gl = (pnl, 0.0) if pnl > 0 else (0.0, -pnl)
    return dict(n=n, gp=gp + 50, gl=gl + 50, pnl=pnl, dd=3.0)


def full(n=60, pf=1.5):
    return dict(n=n, pf=pf)


# A. Regla «gana»
try:
    ok = (ps.accept(seg(100), seg(50), full()) is None
          and 'operaciones' in (ps.accept(seg(100), seg(50), full(n=20)) or '')
          and 'primeros' in (ps.accept(seg(-10), seg(50), full()) or '')
          and 'validación' in (ps.accept(seg(100), seg(-5), full()) or '')
          and ps.accept(seg(100), seg(50), full(pf=1.05)) is None)
except TypeError as e:
    ok = str(e)
check('A1: gana = ≥ 30 operaciones, gana al elegir y en la validación; un PF bajo no descarta', ok is True, ok)

# M. Corrida real con datos sintéticos
start, end = ps.synthetic_data(['XAUSDT', 'XBUSDT'], ['60'], 8)
code = ("class T(BaseStrategy):\n    def generate_signals(self, df):\n        import numpy as np\n        df = df.copy()\n"
        "        x = np.random.default_rng(3).random(len(df))\n        df['signal'] = 0\n        df.loc[x < 0.04, 'signal'] = 1\n"
        "        df.loc[x > 0.96, 'signal'] = -1\n        return df\n")
end_n = ps.naive_utc(end)
cuts = ps.segment_cuts(start, end)
configs = {'60': [ss.clean(c) for c in ss.stage1()][:6]}
per_cfg = {}
for sym in ('XAUSDT', 'XBUSDT'):
    for i, segs, f in ps.evaluate_segments('t', code, {}, sym, '60', configs['60'], start, cuts, end_n):
        per_cfg.setdefault(('60', i), {})[sym] = (segs[0], segs[1], f, segs[2])
check('M1: 6 configuraciones × 2 monedas evaluadas', len(per_cfg) == 6 and all(len(v) == 2 for v in per_cfg.values()))
r1, n1 = ps.symbol_mode_rows(per_cfg, configs, ['XAUSDT', 'XBUSDT'])
r2, n2, _ = ps.interval_mode_rows(per_cfg, configs, ['XAUSDT', 'XBUSDT'])
try:
    json.dumps(dict(rows=r1 + r2, near=n1, near2=n2))
    ser = True
except (TypeError, ValueError) as e:
    ser = str(e)
check('M2: filas y «las que más se acercaron» serializables a JSON', ser is True, ser)
rows = r1 + r2 + [x for v in n1.values() for x in v] + n2
check('M3: cada fila trae lo que usa Laravel y nada de esquemas anteriores',
      rows and all({'id', 'interval', 'cfg', 'symbols', 'is', 'oos', 'test'} <= set(r) for r in rows)
      and all(not ({'discarded', 'oos_ok'} & set(r)) for r in rows)
      and all('m1' not in v and {'n', 'wins', 'pf', 'ret', 'dd', 'gp', 'gl', 'm'} <= set(v) for r in rows for v in r['symbols'].values()),
      sorted(set().union(*(set(r) for r in rows))) if rows else None)

# F. Filtros
check('F1: régimen útil: estrategia con los 3 regímenes -> no', ps.regime_useful(code) is False)
code_rng = code.replace("    def generate_signals", "    allowed_regimes = ['RANGING']\n    def generate_signals")
check('F2: régimen útil: estrategia solo lateral -> sí', ps.regime_useful(code_rng) is True)
base = dict(configs['60'][0], volume_filter=True, macro_trend_filter=False, trailing_mode=None)
pair = [dict(base, volume_filter_mult=0.8), dict(base, volume_filter_mult=1.5)]
ps.SIGNAL_CACHE.clear()
res = ps.evaluate_segments('t', code, {}, 'XAUSDT', '60', pair, start, cuts, end_n)
check('F3: la caché de señales distingue el nivel de volumen (×0,8 ≠ ×1,5)', res[0][2]['n'] != res[1][2]['n'],
      (res[0][2]['n'], res[1][2]['n']))
pair = [dict(base, volume_filter=False, btc_trend_filter=False), dict(base, volume_filter=False, btc_trend_filter=True)]
ps.SIGNAL_CACHE.clear()
res = ps.evaluate_segments('t', code, {}, 'XAUSDT', '60', pair, start, cuts, end_n)
check('F4: BTC sin velas de BTC: no opera (pesimista) y la caché no mezcla', res[0][2]['n'] > 0 and res[1][2]['n'] == 0,
      (res[0][2]['n'], res[1][2]['n']))

print('\nRESULTADO:', 'TODO OK' if fails == 0 else f'{fails} FALLO(S)')
sys.exit(1 if fails else 0)
