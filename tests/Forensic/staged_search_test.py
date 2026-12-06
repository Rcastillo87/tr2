"""
Búsqueda por etapas (p132), ampliada y unificada en p140 (D-81): cli/staged_search.py y su uso en cli/param_search.py.
A. Etapas (puro): cuadrícula fina de SL/TP (fijos 10×9, ATR 5×5 en veces el SL y 5×4 en veces el ATR); BE (sin, ⅓,
   ½, al ganar lo arriesgado) × 7 trailings; activación 0/1 %; cierre en el TP × trailing solo para el resto; filtros
   de a uno (régimen solo si sirve, 3 duraciones cerrando siempre o solo en ganancia); juntos los que mejoraron (una
   sola duración); ajustes de régimen y volumen. Solo herramientas del formulario de backtest actual.
B. Orden (puro): zona, mínimo de operaciones, cada objetivo ordena a su modo y pasan las mejores de los TRES sin
   repetir (best_union); un filtro «mejora» si sube algún objetivo sin bajar la ganancia.
C. De punta a punta: run_mode con datos sintéticos (sin base real ni Bybit), por moneda y por temporalidad: resultado
   v5 por etapas, todas las etapas probadas, filas con su etapa y zona, cada configuración una sola vez por moneda.
D. p136: lo que no llega a +5 % no se guarda.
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
s1tr = [c for c in s1 if c['_grid'][0].endswith('+tr')]
s1 = [c for c in s1 if not c['_grid'][0].endswith('+tr')]
fam = Counter(c['_grid'][0] for c in s1)
check('A1: etapa 1 = 90 fijas + 25 ATR (TP veces el SL) + 20 ATR (TP veces el ATR), todas distintas, sin gestión ni filtros',
      fam == {'fixed': 90, 'auto': 25, 'auto_atr': 20} and len({ss.key(c) for c in s1}) == 135
      and all(c['be_pct'] == 99.0 and c['trailing_mode'] is None and not c['macro_trend_filter'] and c['tp1_close_pct'] == 100
              and c['trailing_after_tp1'] is False and c['max_duration'] == 0 for c in s1), fam)
check('A1b: p150: y las mismas 135 con trailing ATR ×3 (activación 0,5 %), en familias aparte para las zonas',
      len(s1tr) == 135 and len({ss.key(c) for c in s1tr} | {ss.key(c) for c in s1}) == 270
      and all(c['trailing_mode'] == 'atr' and c['trailing_atr_mult'] == 3.0 and c['trailing_activation_buffer_pct'] == 0.5 for c in s1tr)
      and Counter(c['_grid'][0] for c in s1tr) == {'fixed+tr': 90, 'auto+tr': 25, 'auto_atr+tr': 20})
fx = [c for c in s1 if c['_grid'][0] == 'fixed']
check('A2: SL fijo 0,5 a 5 %; TP fijo = R × SL con R de 1 a 6 (objetivos cercanos y amplios)',
      sorted({c['sl_pct'] for c in fx}) == [0.5, 0.75, 1.0, 1.25, 1.5, 2.0, 2.5, 3.0, 4.0, 5.0]
      and ss.R_GRID == (1.0, 1.25, 1.5, 2.0, 2.5, 3.0, 4.0, 5.0, 6.0)
      and all(c['tp_pct'] == round(ss.SL_GRID[c['_grid'][1]] * ss.R_GRID[c['_grid'][2]], 2) for c in fx))
aa = [c for c in s1 if c['_grid'][0] == 'auto_atr']
check('A2b: TP automático según el ATR (1,5 / 2 / 3 / 4) con SL ATR 1 a 3 y topes del formulario 0,8–5 %',
      sorted({c['tp_atr_mult'] for c in aa}) == [1.5, 2.0, 3.0, 4.0] and all(c['tp_level_mode'] == 'atr' for c in aa)
      and sorted({c['sl_atr_mult'] for c in s1 if c.get('sl_level_mode') == 'atr'}) == [1.0, 1.5, 2.0, 2.5, 3.0]
      and all(c['sl_min_pct'] == 0.8 and c['sl_max_pct'] == 5.0 for c in s1 if c.get('sl_level_mode') == 'atr'))
fx2 = [c for c in fx if c['sl_pct'] == 2.0 and round(c['tp_pct'] / c['sl_pct'], 2) == 4.0][0]
au = [c for c in s1 if c['_grid'][0] == 'auto' and c['tp_r_mult'] == 4.0][0]
s2 = ss.stage2a([fx2, au])
check('A3: etapa 2a = 4 break-even × 7 trailing por base (56), activación 0,5 %', len(s2) == 56 and len({ss.key(c) for c in s2}) == 56
      and {c['trailing_activation_buffer_pct'] for c in s2 if c['trailing_mode']} == {0.5})
fixed_be = sorted({c['be_pct'] for c in s2 if c.get('sl_level_mode') != 'atr'})
auto_be = sorted({c['be_r_mult'] for c in s2 if c.get('sl_level_mode') == 'atr'})
check('A4: BE sin / ⅓ del TP / ½ del TP / al ganar lo que arriesga (fijo en %, automático en veces el SL)',
      fixed_be == [2.0, 2.67, 4.0, 99.0] and auto_be == [1.0, 1.33, 2.0, 20.0], (fixed_be, auto_be))
r3 = [c for c in fx if c['sl_pct'] == 2.0 and round(c['tp_pct'] / c['sl_pct'], 2) == 3.0][0]   # ⅓ del TP = lo arriesgado
check('A4c: si dos break-even coinciden (⅓ del TP = SL), se prueba una vez', len(ss.stage2a([r3])) == 21)
trs = {(c['trailing_mode'], c['trailing_atr_mult'] if c['trailing_mode'] == 'atr' else c['trailing_distance_pct']) for c in s2 if c['trailing_mode']}
check('A4b: trailings del formulario: ATR 1,5 · 2 · 3 y fijo 1 · 1,5 · 2,5 % (sin escalonado)',
      trs == {('atr', 1.5), ('atr', 2.0), ('atr', 3.0), ('fixed', 1.0), ('fixed', 1.5), ('fixed', 2.5)}
      and not any(c['trailing_mode'] == 'stepped' for c in s2))
with_tr = [c for c in s2 if c['trailing_mode']][:2] + [c for c in s2 if not c['trailing_mode']][:1]
s2b = ss.stage2b(with_tr)
check('A5: activación del trailing 0 y 1 % (además de 0,5), solo con trailing', len(s2b) == 4
      and sorted({c['trailing_activation_buffer_pct'] for c in s2b}) == [0.0, 1.0] and all(c['trailing_mode'] for c in s2b))
s2c = ss.stage2c(with_tr)
check('A5b: cierre en el TP 70/50/30 × «trailing solo para el resto» (no/sí), solo con trailing', len(s2c) == 12
      and sorted({c['tp1_close_pct'] for c in s2c}) == [30.0, 50.0, 70.0] and {c['trailing_after_tp1'] for c in s2c} == {False, True}
      and all(c['trailing_mode'] for c in s2c))
s3 = ss.stage3a(with_tr[:1], regime=False)
s3r = ss.stage3a(with_tr[:1], regime=True)
durs = sorted((c['max_duration'], c['max_duration_profit']) for c in s3 if c['max_duration'])
check('A6: filtros de a uno (macro, volumen, BTC, señal opuesta, 3 duraciones × siempre/solo en ganancia); régimen solo si sirve',
      len(s3) == 10 and len(s3r) == 11 and durs == [(24, False), (24, True), (48, False), (48, True), (96, False), (96, True)]
      and all(sum([c['macro_trend_filter'], c['volume_filter'], c['btc_trend_filter'], c['close_on_opposite'],
                   c['max_duration'] > 0]) == 1 for c in s3), durs)
base = with_tr[0]
s3b = ss.stage3b([base], {ss.key(base): ['duración 48', 'macro_trend_filter', 'duración 96 en ganancia', 'volume_filter']})
check('A7: 3b junta los filtros que mejoraron (2 o más grupos) con UNA sola duración (la mejor)', len(s3b) == 1
      and s3b[0]['macro_trend_filter'] and s3b[0]['volume_filter'] and s3b[0]['max_duration'] == 48 and not s3b[0]['max_duration_profit']
      and ss.stage3b([base], {ss.key(base): ['duración 48', 'duración 96']}) == [])
rb = dict(ss.clean(base), regime_filter=True, volume_filter=True)
s3c = ss.stage3c([rb], ['TRENDING', 'RANGING'])
tags = sorted(c['_filter'] for c in s3c)
check('A8: 3c ajusta régimen (ADX 20/30, ambiguo = tendencia, quitando un régimen) y volumen (50 / ×1,5), solo si ya se usan',
      tags == sorted(['régimen ADX 20', 'régimen ADX 30', 'régimen ambiguo = tendencia', 'régimen sin TRENDING', 'régimen sin RANGING',
                      'volumen 50 ×1.2', 'volumen 20 ×1.5', 'volumen 50 ×1.5'])
      and [c for c in s3c if c['_filter'] == 'régimen ADX 30'][0]['regime_adx_ranging'] == 25.0
      and [c for c in s3c if c['_filter'] == 'régimen sin TRENDING'][0]['allowed_regimes'] == ['RANGING']
      and ss.stage3c([ss.clean(base)], ['TRENDING', 'RANGING']) == [], tags)
check('A9: solo herramientas del formulario actual (nada retirado: escalonado, horario, fin de semana, horas/días, TP2-4, volatilidad)',
      not any(k in c for c in s1 + s2 + s2b + s2c + s3 + s3c for k in ('trailing_steps', 'hour_filter', 'weekend_filter', 'blocked_hours',
                                                                       'blocked_days', 'tp2_pct', 'volatility_protection_mode')))

# ── B. orden ──
def st(ret, n=40, k=1, wins=None, pf=1.5, pos=50.0):
    return dict(n=n, k=k, wins=wins if wins is not None else n // 2, pf=pf, ret=ret, pos=pos)


# meseta en (fixed, 4, 3) con vecinos buenos; pico en (fixed, 0, 8) con vecinos que pierden
grid = {c['_grid']: c for c in fx}
stats = {ss.key(c): st(-1.0) for c in fx}
for g in [(4, 3), (3, 3), (5, 3), (4, 2), (4, 4)]:
    stats[ss.key(grid[('fixed',) + g])] = st(6.0)
stats[ss.key(grid[('fixed', 0, 8)])] = st(9.0)
z = ss.zones(fx, stats, 'gain')
top = ss.best(fx, stats, 'gain', z, top=1)
check('B1: la meseta gana al pico suelto (la zona manda)', top and top[0]['_grid'] == ('fixed', 4, 3), top[0].get('_grid') if top else None)
check('B2: sin zona, el pico ganaría (por eso se usa)', ss.best(fx, stats, 'gain', None, top=1)[0]['_grid'] == ('fixed', 0, 8))
zk = z[ss.key(grid[('fixed', 4, 3)])]
check('B3: la zona cuenta los vecinos que ganan', zk['neighbors'] == 4 and zk['winning'] == 4, zk)
few = dict(stats)
few[ss.key(grid[('fixed', 4, 3)])] = st(6.0, n=10)
check('B4: con pocas operaciones en «elegir» no se puede elegir', ss.key(ss.best(fx, few, 'gain', z, top=1)[0]) != ss.key(grid[('fixed', 4, 3)]))
check('B5: win rate exige PF ≥ 1,2; consistencia = meses positivos',
      ss.value(st(5, wins=30, pf=1.1), 'wr') < ss.value(st(1, wins=20, pf=1.3), 'wr')
      and ss.value(st(1, pos=70), 'cons') > ss.value(st(9, pos=60), 'cons'))
# best_union: la mejor en ganancia, la mejor en win rate y la mejor en consistencia pasan TODAS (sin repetir)
u = fx[:6]
us = {ss.key(c): st(0.5) for c in u}
us[ss.key(u[0])] = st(9.0, wins=18, pos=50)        # gana más
us[ss.key(u[1])] = st(2.0, wins=34, pf=1.4)        # más win rate (con PF ≥ 1,2)
us[ss.key(u[2])] = st(1.0, pos=95)                 # más consistente
us[ss.key(u[3])] = st(8.0, wins=36, pos=90)        # buena en todo: aparece una sola vez
bu = ss.best_union(u, us, top=2)
check('B6: pasan las mejores de los TRES objetivos sin repetir (ganancia, win rate, consistencia)',
      {ss.key(c) for c in bu} == {ss.key(u[i]) for i in (0, 1, 2, 3)} and len(bu) == len({ss.key(c) for c in bu}),
      [u.index(c) for c in bu])
check('B6b: con un solo objetivo se perderían (por eso se unen)', ss.key(u[1]) not in {ss.key(c) for c in ss.best(u, us, 'gain', top=2)}
      and ss.key(u[2]) not in {ss.key(c) for c in ss.best(u, us, 'gain', top=2)})
f_on = ss.stage3a([base], regime=False)
sm = {ss.key(base): st(4.0)}
for c in f_on:
    sm[ss.key(c)] = {'macro_trend_filter': st(5.0), 'close_on_opposite': st(6.0), 'volume_filter': st(4.0, pos=70),
                     'btc_trend_filter': st(3.0, pos=90)}.get(c['_filter'], st(3.0))
imp = ss.improved_filters([base], f_on, sm)
check('B7: un filtro mejora si sube algún objetivo sin bajar la ganancia (ordenados por retorno)',
      imp.get(ss.key(base)) == ['close_on_opposite', 'macro_trend_filter', 'volume_filter'], imp)
mix = ss.choose_stats([({'n': 20, 'wins': 12, 'gp': 300.0, 'gl': 100.0, 'pnl': 200.0}, None, {'m': [1.0, -2.0, 3.0]}, None),
                       ({'n': 10, 'wins': 4, 'gp': 50.0, 'gl': 150.0, 'pnl': -100.0}, None, {'m': [2.0, 1.0, -9.0]}, None)], 2)
check('B8: «elegir» de varias monedas sumado (PF global, retorno promedio, meses de «elegir» sumados)',
      mix['n'] == 30 and mix['wins'] == 16 and abs(mix['pf'] - 350 / 250) < 1e-9 and abs(mix['ret'] - 0.5) < 1e-9
      and mix['pos'] == 50.0, mix)

# ── P. p150: historial, sorteo y refinamiento ──
sd = ss.seed(dict(sl_pct=3, tp_pct=9, be_pct=99, trailing_mode='atr', trailing_atr_mult=3, trailing_activation_buffer_pct=0.5,
                  volume_filter=True, volume_filter_period=21, strategy_code='x', initial_balance=10000), 'historial #162')
check('P1: historial: solo las claves de la búsqueda (sin código ni capital), lo que falta como BASE, tipos numéricos',
      sd['sl_pct'] == 3.0 and sd['tp_pct'] == 9.0 and sd['volume_filter_period'] == 21 and 'strategy_code' not in sd
      and 'initial_balance' not in sd and sd['macro_trend_filter'] is False and sd['_filter'] == 'historial #162'
      and ss.seed({'tp_pct': 2}, 'x') is None and ss.seed('no', 'x') is None, sd)
r1, r2 = ss.sorteo(200, 11, True, ['TRENDING', 'RANGING']), ss.sorteo(200, 11, True, ['TRENDING', 'RANGING'])
from api.v1.backtest import BacktestRequest  # noqa: E402
okreq = all(BacktestRequest(strategy='x', strategy_code='c', symbol='BTCUSDT', interval='60', **ss.clean(c)) for c in r1)
check('P2: sorteo: 200 completas, distintas, reproducibles, válidas para el motor; con gestión y filtros a la vez',
      len(r1) == 200 and [ss.key(c) for c in r1] == [ss.key(c) for c in r2] and len({ss.key(c) for c in r1}) == 200
      and [ss.key(c) for c in ss.sorteo(200, 12, True)] != [ss.key(c) for c in r1] and bool(okreq)
      and sum(1 for c in r1 if c['trailing_mode'] and (c['volume_filter'] or c['macro_trend_filter'])) >= 20
      and not any(c['regime_filter'] for c in ss.sorteo(100, 3, False)))
b162 = ss.clean(sd)
nb = ss.refine([b162])
tp = sorted({(c['sl_pct'], c['tp_pct']) for c in nb})
check('P3: refinamiento de SL 3 / TP 9 con trailing ATR ×3: SL un paso (2,5 / 4 con el mismo 3R), TP un paso (2,5R / 4R), '
      'trailing vecino y los break-even; sin perder volumen 21',
      {(2.5, 7.5), (4.0, 12.0), (3.0, 7.5), (3.0, 12.0)} <= set(tp)
      and {('atr', 2.0), ('fixed', 1.0)} <= {(c['trailing_mode'], c['trailing_atr_mult'] if c['trailing_mode'] == 'atr' else c['trailing_distance_pct']) for c in nb}
      and {c['be_pct'] for c in nb} >= {3.0, 4.5, 3.0} and all(c['volume_filter_period'] == 21 for c in nb)
      and ss.key(b162) not in {ss.key(c) for c in nb}, tp)
auto = ss.clean(ss.stage1()[100])
check('P4: refinamiento con SL automático: veces el ATR y TP un paso, sin salirse de la cuadrícula',
      all(c.get('sl_atr_mult') in ss.ATR_SL_GRID for c in ss.refine([auto]) if c.get('sl_level_mode') == 'atr'))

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

        async def fetch(self, sql, *a):   # p150: historial de backtests (una configuración guardada, como la #162)
            assert 'FROM backtests' in sql and a[0] == 1 and a[1] == ['240'], (sql, a)
            return [dict(id=162, iv='240', symbols='["XAUSDT"]',
                         cfg=json.dumps(dict(interval='240', sl_pct=3, tp_pct=9, be_pct=99, trailing_mode='atr', trailing_atr_mult=3,
                                             trailing_activation_buffer_pct=0.5, volume_filter=True, volume_filter_period=21,
                                             strategy_code='no debe pasar')))]

        async def close(self):
            pass

    import asyncpg

    async def _connect(*a, **k):
        return Conn()

    asyncpg.connect = _connect
    rc = ps.run_mode(1, 60)
    return rc, store


# Datos aleatorios: casi nada ganaría la validación. Para ver las filas de TODAS las etapas se acepta todo aquí (la
# validación misma se prueba en search_three_segments_test / search_engine_v5_test).
ps.accept = lambda is_, oos, full: None
REAL_MIN = ps.MIN_TOTAL_RETURN_PCT
ps.MIN_TOTAL_RETURN_PCT = -1e9   # C: ver todas las filas; el mínimo de retorno al guardar se prueba en D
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
    check(f'C2 {mode}: rango amplio: ~1000 configuraciones por moneda y temporalidad (p150; antes ~600)', 800 <= per_unit <= 1500, res.get('tested'))
    check(f'C3 {mode}: cada fila dice en qué etapa se probó; las de la etapa 1 traen su zona', allr
          and all((r.get('meta') or {}).get('stage') in ss.STAGES for r in allr)
          and all('zona' in r['meta'] for r in allr if r['meta']['stage'] == '1'), dict(stages))
    check(f'C4 {mode}: con todo aceptado, cada configuración probada es una fila (nada se pierde), de todas las etapas',
          (len(rows) >= res.get('tested', 0) if mode == 'symbol' else len(rows) == res.get('tested'))
          and {'1', '2a', '2b', '2c', '3a', 'historial', 'sorteo', 'refinamiento'} <= set(stages), (len(rows), res.get('tested'), dict(stages)))   # 3b/3c: si aplican
    seed162 = [r for r in rows if (r.get('meta') or {}).get('filtro') == 'historial #162']
    check(f'C7 {mode}: p150: la configuración del historial (#162) compite tal cual (SL 3 / TP 9, trailing ATR 3, volumen 21)',
          bool(seed162) and seed162[0]['cfg']['sl_pct'] == 3.0 and seed162[0]['cfg']['tp_pct'] == 9.0
          and seed162[0]['cfg']['trailing_atr_mult'] == 3.0 and seed162[0]['cfg']['volume_filter_period'] == 21
          and 'strategy_code' not in seed162[0]['cfg'], [r['cfg'] for r in seed162][:1])
    tr1 = [r for r in rows if (r.get('meta') or {}).get('stage') == '1' and r['cfg'].get('trailing_mode') == 'atr']
    check(f'C8 {mode}: p150: la etapa 1 también prueba cada SL/TP con trailing ATR ×3', len(tr1) >= 100, len(tr1))
    full = [r for r in rows if (r.get('meta') or {}).get('stage') == 'sorteo']
    check(f'C9 {mode}: p150: sorteo de configuraciones COMPLETAS (gestión y filtros a la vez)', len(full) >= 150
          and any(r['cfg'].get('trailing_mode') and (r['cfg'].get('volume_filter') or r['cfg'].get('macro_trend_filter')) for r in full),
          len(full))
    check(f'C6 {mode}: hay filas con cierre parcial en el TP y con filtros', any('tp1_close_pct' in r['cfg'] for r in rows)
          and any(r['cfg'].get('macro_trend_filter') or r['cfg'].get('volume_filter') for r in rows))
    check(f'C5 {mode}: cierre en el TP en la fila solo si es menos de 100', all(float(r['cfg'].get('tp1_close_pct', 50)) < 100
                                                                              for r in allr if 'tp1_close_pct' in r['cfg']))

# ── D. p136: lo que no llega al mínimo en 24 meses no se guarda (dueño 02-dic: «si no cumple el filtro principal, no lo
#    guardes»); D-89 (p153): el mínimo es +16 % ──
ps.MIN_TOTAL_RETURN_PCT = REAL_MIN
kept, below = ps.keep_min_return([dict(id='a', ret_total=16.0), dict(id='b', ret_total=15.99), dict(id='c', ret_total=42.0),
                                  dict(id='d', ret_total=5.0), dict(id='e', ret_total=-3.0)])
check('D1: guarda solo +16 % o más (16,00 entra; 15,99 y el +5 % de antes no) y cuenta las que quedaron fuera',
      [r['id'] for r in kept] == ['a', 'c'] and below == 3, ([r['id'] for r in kept], below))
php = open(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', 'app', 'Services', 'ParamSearchService.php')).read()
check('D2: los mínimos de Python son los de la pantalla (D-89: +16 % y 45 operaciones)',
      REAL_MIN == 16.0 and ps.MIN_TRADES == 45 and 'public const MIN_TOTAL_RETURN_PCT = 16.0;' in php
      and 'public const MIN_TRADES = 45;' in php and ss.STAGE_MIN_TRADES == 27)
for mode in ('symbol', 'interval'):
    rc, st = run(mode)
    res = json.loads(st['results']) if isinstance(st.get('results'), str) else (st.get('results') or {})
    rows = res.get('rows') or []
    check(f'D3 {mode}: ninguna fila guardada bajo +16 % ni con una moneda ganadora de menos de 45 operaciones; '
          'guardadas + fuera = las que ganaron en los dos tramos',
          rc == 0 and all(float(r['ret_total']) >= 16.0 for r in rows)
          and all(int(r['symbols'][s]['n']) >= 45 for r in rows for s in r.get('survivors', []))
          and res.get('survivors') == len(rows) and res.get('passed_both') == len(rows) + res.get('below_min_return', -1)
          and res.get('below_min_return', 0) > 0 and res.get('min_total_return_pct') == 16.0 and res.get('min_trades') == 45,
          (len(rows), res.get('passed_both'), res.get('below_min_return')))

# ── E. p140: búsqueda unificada (sin enfoque) y claves nuevas que se guardan ──
import importlib  # noqa: E402
ps2 = importlib.reload(ps)   # accept real (C lo reemplazó)
seg = lambda pnl: dict(n=20, pnl=pnl, gp=100.0, gl=100.0)
full = dict(n=50, pf=1.1)
check('E1: unificada: un PF bajo no descarta (lo marca la etiqueta); p149: sin enfoques',
      ps2.accept(seg(10), seg(10), full) is None and not hasattr(ps2, 'RUN_FOCUSES') and not hasattr(ps2, 'WR_MIN_PF'))
check('E1b: D-89: una moneda con 44 operaciones en 24 meses no gana; con 45 sí',
      ps2.accept(seg(10), seg(10), dict(full, n=44)) == 'solo 44 operaciones (< 45)' and ps2.accept(seg(10), seg(10), dict(full, n=45)) is None)
rc = ps2.row_cfg(dict(ss.BASE, sl_pct=1.0, tp_pct=2.0, trailing_mode='atr', tp1_close_pct=50.0, trailing_after_tp1=True,
                      allowed_regimes=['TRENDING']))
check('E2: la fila guarda «trailing solo para el resto» (con cierre parcial) y los regímenes permitidos (3c)',
      rc.get('tp1_close_pct') == 50.0 and rc.get('trailing_after_tp1') is True and rc.get('allowed_regimes') == ['TRENDING']
      and 'trailing_after_tp1' not in ps2.row_cfg(dict(ss.BASE, sl_pct=1.0, tp_pct=2.0, trailing_after_tp1=True)))
check('E3: regímenes de la estrategia (para «quitando uno»)', ps2.strategy_regimes(CODE) == ['TRENDING', 'RANGING', 'VOLATILE']
      and ps2.strategy_regimes('no compila (') == [])

print('TODO OK' if fails == 0 else f'{fails} FALLOS')
sys.exit(1 if fails else 0)
