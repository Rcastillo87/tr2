"""
Búsqueda por etapas (dueño, 30-nov; p132): cli/staged_search.py y su uso en cli/param_search.py --run-id.
A. Etapas (puro): cuadrícula de SL/TP 20 fijas + 9 automáticas; gestión BE × trailing; cierre en el TP solo con
   trailing; filtros de a uno (régimen solo si sirve) y juntos los que mejoraron.
B. Orden (puro): zona (un pico rodeado de pérdidas pierde contra una meseta), mínimo de operaciones en «elegir», el
   enfoque decide el orden (win rate exige PF ≥ 1,2; consistencia = meses positivos), filtros que mejoran.
C. De punta a punta: run_mode con datos sintéticos, base y estrategia simuladas (sin base real ni Bybit), por moneda
   y por temporalidad: resultado v5 por etapas, las cinco etapas probadas, filas con su etapa y zona, validación de
   siempre (accept), y cada configuración probada una sola vez por moneda.
Uso: cd python-engine && venv/bin/python ../tests/Forensic/staged_search_test.py
"""
import asyncio
import json
import os
import sys
from collections import Counter

sys.path.insert(0, os.getcwd())
fails = 0


def check(name, ok, detail=''):
    global fails
    fails += 0 if ok else 1
    print(('PASS ' if ok else 'FAIL ') + name + (f'  -> {detail}' if detail != '' else ''))


from cli import staged_search as ss  # noqa: E402

# ── A. etapas ──
s1 = ss.stage1()
fam = Counter(c['_grid'][0] for c in s1)
check('A1: etapa 1 = 20 fijas + 9 automáticas, todas distintas, sin gestión ni filtros',
      fam == {'fixed': 20, 'auto': 9} and len({ss.key(c) for c in s1}) == 29
      and all(c['be_pct'] == 99.0 and c['trailing_mode'] is None and not c['macro_trend_filter'] and c['tp1_close_pct'] == 100
              for c in s1), fam)
fx = [c for c in s1 if c['_grid'][0] == 'fixed']
check('A2: TP fijo = R × SL (1,5 / 2 / 3 / 4)', sorted({round(c['tp_pct'] / c['sl_pct'], 2) for c in fx}) == [1.5, 2.0, 3.0, 4.0])
b = [fx[0], [c for c in s1 if c['_grid'][0] == 'auto'][0]]
s2 = ss.stage2a(b)
check('A3: etapa 2a = 3 break-even × 4 trailing por base (24)', len(s2) == 24 and len({ss.key(c) for c in s2}) == 24)
fixed_be = sorted({c['be_pct'] for c in s2 if c.get('sl_level_mode') != 'atr'})
auto_be = sorted({c['be_r_mult'] for c in s2 if c.get('sl_level_mode') == 'atr'})
check('A4: BE fijo sin / mitad del TP / al ganar lo que arriesga; automático en veces el SL',
      fixed_be == sorted([99.0, round(fx[0]['tp_pct'] / 2, 2), fx[0]['sl_pct']]) and ss.NO_BE_R in auto_be and 1.0 in auto_be,
      (fixed_be, auto_be))
with_tr = [c for c in s2 if c['trailing_mode']][:2] + [c for c in s2 if not c['trailing_mode']][:1]
s2b = ss.stage2b(with_tr)
check('A5: cierre en el TP (70/50/30) solo en las que tienen trailing', len(s2b) == 6
      and sorted({c['tp1_close_pct'] for c in s2b}) == [30.0, 50.0, 70.0] and all(c['trailing_mode'] for c in s2b))
s3 = ss.stage3a(with_tr[:1], regime=False)
s3r = ss.stage3a(with_tr[:1], regime=True)
check('A6: filtros de a uno; régimen solo si la estrategia limita regímenes', len(s3) == 5 and len(s3r) == 6
      and all(sum([c['macro_trend_filter'], c['volume_filter'], c['btc_trend_filter'], c['close_on_opposite'],
                   c['max_duration'] > 0]) == 1 for c in s3))
base = with_tr[0]
s3b = ss.stage3b([base], {ss.key(base): ['macro_trend_filter', 'volume_filter']})
check('A7: 3b junta los filtros que mejoraron (2 o más)', len(s3b) == 1 and s3b[0]['macro_trend_filter'] and s3b[0]['volume_filter']
      and ss.stage3b([base], {ss.key(base): ['macro_trend_filter']}) == [])

# ── B. orden ──
def st(ret, n=40, k=1, wins=None, pf=1.5, pos=50.0):
    return dict(n=n, k=k, wins=wins if wins is not None else n // 2, pf=pf, ret=ret, pos=pos)


# meseta en (fixed, 2, 1) con vecinos buenos; pico en (fixed, 0, 3) con vecinos que pierden
grid = {c['_grid']: c for c in fx}
stats = {ss.key(c): st(-1.0) for c in fx}
for g in [(2, 1), (1, 1), (3, 1), (2, 0), (2, 2)]:
    stats[ss.key(grid[('fixed',) + g])] = st(6.0)
stats[ss.key(grid[('fixed', 0, 3)])] = st(9.0)
z = ss.zones(fx, stats, 'gain')
top = ss.best(fx, stats, 'gain', z, top=1)
check('B1: la meseta gana al pico suelto (la zona manda)', top and top[0]['_grid'] == ('fixed', 2, 1), top[0].get('_grid') if top else None)
check('B2: sin zona, el pico ganaría (por eso se usa)', ss.best(fx, stats, 'gain', None, top=1)[0]['_grid'] == ('fixed', 0, 3))
zk = z[ss.key(grid[('fixed', 2, 1)])]
check('B3: la zona cuenta los vecinos que ganan', zk['neighbors'] == 4 and zk['winning'] == 4, zk)
few = dict(stats)
few[ss.key(grid[('fixed', 2, 1)])] = st(6.0, n=10)
check('B4: con pocas operaciones en «elegir» no se puede elegir', ss.key(ss.best(fx, few, 'gain', z, top=1)[0]) != ss.key(grid[('fixed', 2, 1)]))
check('B5: win rate exige PF ≥ 1,2; consistencia = meses positivos',
      ss.value(st(5, wins=30, pf=1.1), 'wr') < ss.value(st(1, wins=20, pf=1.3), 'wr')
      and ss.value(st(1, pos=70), 'cons') > ss.value(st(9, pos=60), 'cons'))
f_on = ss.stage3a([base], regime=False)
sm = {ss.key(base): st(4.0)}
for c in f_on:
    sm[ss.key(c)] = st(5.0 if c['_filter'] in ('macro_trend_filter', 'close_on_opposite') else 3.0)
imp = ss.improved_filters([base], f_on, sm, 'gain')
check('B6: filtros que mejoran a su base', sorted(imp.get(ss.key(base), [])) == ['close_on_opposite', 'macro_trend_filter'], imp)
mix = ss.choose_stats([({'n': 20, 'wins': 12, 'gp': 300.0, 'gl': 100.0, 'pnl': 200.0}, None, {'m': [1.0, -2.0, 3.0]}, None),
                       ({'n': 10, 'wins': 4, 'gp': 50.0, 'gl': 150.0, 'pnl': -100.0}, None, {'m': [2.0, 1.0, -9.0]}, None)], 2)
check('B7: «elegir» de varias monedas sumado (PF global, retorno promedio, meses de «elegir» sumados)',
      mix['n'] == 30 and mix['wins'] == 16 and abs(mix['pf'] - 350 / 250) < 1e-9 and abs(mix['ret'] - 0.5) < 1e-9
      and mix['pos'] == 50.0, mix)

# ── C. de punta a punta ──
import cli.param_search as ps  # noqa: E402

CODE = ("class T(BaseStrategy):\n    def generate_signals(self, df):\n        df['signal'] = 0\n"
        "        df.iloc[30::25, df.columns.get_loc('signal')] = 1\n        df.iloc[42::25, df.columns.get_loc('signal')] = -1\n"
        "        return df\n")
start, end = ps.synthetic_data(['XAUSDT', 'XBUSDT'], ['240'], 8)
ps.ui_period = lambda months, today=None: (start, end)


async def _noop(*a, **k):
    return None


async def _strats(names=None, strategy_id=None):
    return [('T', CODE, {'fast': 9})]


ps.load_data = _noop
ps.drop_data = lambda syms: None
ps.strategies_from_db = _strats
ps.dsn = lambda: 'simulada'
ps.low_priority = lambda: None


def run(mode):
    store = {}

    class Conn:
        async def fetchrow(self, sql, *a):
            if "SET status = 'running'" in sql:
                return dict(id=1, intervals='["240"]', search_symbols='["XAUSDT", "XBUSDT"]', focus='gain', mode=mode,
                            sltp='both', strategy_id=1, months=8, samples=40, seed=3)
            if 'SET status = $2, results' in sql:
                store['status'], store['results'], store['error'] = a[1], a[2], a[3]
            if 'strategy_config = $6' in sql:
                store['cfg'] = a[5]
            return {'id': 1, 'cancel_requested': False}

        async def close(self):
            pass

    import asyncpg

    async def _connect(*a, **k):
        return Conn()

    asyncpg.connect = _connect
    rc = ps.run_mode(1, 60)
    return rc, store


# Datos aleatorios: casi nada ganaría la validación. Para ver las filas de TODAS las etapas se acepta todo aquí (la
# validación misma se prueba en search_three_segments_test / param_search_v3_test).
ps.accept = lambda is_, oos, full, focus: None
REAL_MIN = ps.MIN_TOTAL_RETURN_PCT
ps.MIN_TOTAL_RETURN_PCT = -1e9   # C: ver todas las filas; el filtro de +5 % al guardar se prueba en D
for mode in ('symbol', 'interval'):
    rc, out = run(mode)
    res = json.loads(out.get('results') or '{}')
    rows = res.get('rows', [])
    allr = rows + (res['near'] if isinstance(res.get('near'), list) else [x for v in (res.get('near') or {}).values() for x in v])
    stages = Counter((r.get('meta') or {}).get('stage') for r in allr)
    check(f'C1 {mode}: termina bien, resultado v5 por etapas y guarda los parámetros de la estrategia',
          rc == 0 and out.get('status') == 'done' and res.get('version') == 5 and res.get('staged') is True
          and json.loads(out.get('cfg') or 'null') == {'fast': 9}, (rc, out.get('status'), (out.get('error') or '')[:300]))
    per_unit = res.get('tested', 0) / (2 if mode == 'symbol' else 1)
    check(f'C2 {mode}: ~100 configuraciones por moneda y temporalidad (no 40 al azar)', 60 <= per_unit <= 110, res.get('tested'))
    check(f'C3 {mode}: cada fila dice en qué etapa se probó; las de la etapa 1 traen su zona', allr
          and all((r.get('meta') or {}).get('stage') in ss.STAGES for r in allr)
          and all('zona' in r['meta'] for r in allr if r['meta']['stage'] == '1'), dict(stages))
    check(f'C4 {mode}: con todo aceptado, cada configuración probada es una fila (nada se pierde), de todas las etapas',
          (len(rows) >= res.get('tested', 0) if mode == 'symbol' else len(rows) == res.get('tested'))
          and {'1', '2a', '2b', '3a'} <= set(stages), (len(rows), res.get('tested'), dict(stages)))   # 3b: si 2+ filtros mejoran
    check(f'C6 {mode}: hay filas con cierre parcial en el TP y con filtros', any('tp1_close_pct' in r['cfg'] for r in rows)
          and any(r['cfg'].get('macro_trend_filter') or r['cfg'].get('volume_filter') for r in rows))
    check(f'C5 {mode}: cierre en el TP en la fila solo si es menos de 100', all(float(r['cfg'].get('tp1_close_pct', 50)) < 100
                                                                              for r in allr if 'tp1_close_pct' in r['cfg']))

# ── D. p136: lo que no llega a +5 % en 24 meses no se guarda (dueño 02-dic: «si no cumple el filtro principal, no lo guardes») ──
ps.MIN_TOTAL_RETURN_PCT = REAL_MIN
kept, below = ps.keep_min_return([dict(id='a', ret_total=5.0), dict(id='b', ret_total=4.99), dict(id='c', ret_total=12.0),
                                  dict(id='d', ret_total=-3.0)])
check('D1: guarda solo +5 % o más (5,00 entra, 4,99 no) y cuenta las que quedaron fuera',
      [r['id'] for r in kept] == ['a', 'c'] and below == 2, ([r['id'] for r in kept], below))
php = open(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', 'app', 'Services', 'ParamSearchService.php')).read()
check('D2: el mínimo de Python es el mismo de la pantalla (ParamSearchService::MIN_TOTAL_RETURN_PCT = 5.0)',
      REAL_MIN == 5.0 and 'public const MIN_TOTAL_RETURN_PCT = 5.0;' in php)
for mode in ('symbol', 'interval'):
    rc, st = run(mode)
    res = json.loads(st['results']) if isinstance(st.get('results'), str) else (st.get('results') or {})
    rows = res.get('rows') or []
    check(f'D3 {mode}: ninguna fila guardada bajo +5 %; guardadas + fuera = las que ganaron en los dos tramos',
          rc == 0 and all(float(r['ret_total']) >= 5.0 for r in rows)
          and res.get('survivors') == len(rows) and res.get('passed_both') == len(rows) + res.get('below_min_return', -1)
          and res.get('below_min_return', 0) > 0 and res.get('min_total_return_pct') == 5.0,
          (len(rows), res.get('passed_both'), res.get('below_min_return')))

print('TODO OK' if fails == 0 else f'{fails} FALLOS')
sys.exit(1 if fails else 0)
