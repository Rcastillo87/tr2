"""
p173 (dueño 20-dic, D-105): la búsqueda cuenta la consistencia como la pantalla: solo los meses con operaciones.
S1 active_months: con las operaciones por mes ('mn') exacta; sin ellas (resultados viejos), retorno 0 = sin operar
S2 consistency: positivos ÷ meses con operaciones; 0 si no operó
S3 totals (orden y «consistencia» de la fila): suma de las monedas; un mes cuenta si operó alguna
S4 choose_stats (qué pasa de etapa por consistencia): solo los meses de «elegir» y con la regla nueva
S5 la búsqueda guarda las operaciones de cada mes ('mn') junto al retorno ('m')
Sin base de datos. Uso: cd python-engine && venv/bin/python ../tests/Forensic/search_consistency_active_test.py
"""
import os
import sys

sys.path.insert(0, os.getcwd())

from cli import staged_search as ss  # noqa: E402
import cli.param_search as ps  # noqa: E402

fails = 0


def check(name, ok, detail=''):
    global fails
    fails += 0 if ok else 1
    print(('PASS ' if ok else 'FAIL ') + name + (f'  -> {detail}' if detail != '' and not ok else ''))


m = [1.0, -2.0, 0.0, 3.0, 0.0, 0.5]
check('S1 con «mn» exacta (operó y quedó en 0 cuenta); sin «mn», retorno 0 = sin operar',
      ss.active_months({'m': m, 'mn': [5, 4, 0, 6, 2, 2]}) == [True, True, False, True, True, True]
      and ss.active_months({'m': m}) == [True, True, False, True, False, True]
      and ss.active_months({'m': [None, 1e-12, 0.2]}) == [False, False, True])

check('S2 positivos ÷ meses con operaciones (3/4 = 75 %, antes 3/6 = 50 %); sin meses activos, 0',
      ss.consistency(m, ss.active_months({'m': m})) == 75.0 and ss.consistency(m, [False] * 6) == 0.0
      and ss.consistency([], []) == 0.0)

a = {'m': [1.0, 0.0, -2.0, 0.0], 'mn': [3, 0, 1, 0]}
b = {'m': [0.0, 0.0, 1.0, 0.0], 'mn': [0, 0, 2, 0]}
c = {'m': [0.0, -0.5, 0.0, 0.0], 'mn': [0, 1, 0, 0]}
r = ps.totals({'A': a, 'B': b, 'C': c})
check('S3 totals: retorno = suma; un mes cuenta si operó alguna moneda (activos 3, positivos 1 → 33,3 %)',
      r == (-0.5, 33.3) and ps.totals({}) == (0.0, 0.0) and ps.totals({'A': {'m': [0.0, 0.0]}}) == (0.0, 0.0), r)

seg = dict(n=10, wins=6, gp=300.0, gl=100.0, pnl=200.0)
full = {'m': [1.0, 0.0, 2.0, -1.0, 5.0, 0.0], 'mn': [2, 0, 3, 1, 4, 0]}
st = ss.choose_stats([(seg, None, full, None)], split_idx=4)   # «elegir» = los 4 primeros meses: activos 3, positivos 2
check('S4 choose_stats: solo «elegir» y solo meses con operaciones (2/3 = 66,7 %, antes 2/4 = 50 %)',
      round(st['pos'], 1) == 66.7 and st['n'] == 10 and st['k'] == 1, st)
full2 = {'m': [0.0, 1.0, 0.0, 0.0, 0.0, 0.0], 'mn': [0, 1, 0, 0, 0, 0]}   # 2.ª moneda: opera el mes que la 1.ª no
st2 = ss.choose_stats([(seg, None, full, None), (seg, None, full2, None)], split_idx=4)
check('S4b dos monedas: un mes cuenta si operó cualquiera (activos 4, positivos 3 → 75 %)', st2['pos'] == 75.0, st2)

src = open(os.path.join(os.getcwd(), 'cli', 'param_search.py'), encoding='utf-8').read()
check("S5 la búsqueda guarda 'mn' (operaciones por mes) junto a 'm'",
      "mn=[n_month.get(k, 0) for k in month_keys(start, end)])" in src
      and "n_month = {x['month']: int(x.get('total_trades', 0)) for x in breakdown}" in src
      and 'from cli.staged_search import active_months, consistency' in src)

print('TODO OK' if fails == 0 else f'{fails} FALLOS')
sys.exit(1 if fails else 0)
