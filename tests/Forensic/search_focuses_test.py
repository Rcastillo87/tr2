"""
p185 (dueño 23-dic, D-114): ENFOQUES de la búsqueda. La búsqueda prueba lo mismo; al terminar, cada enfoque marcado guarda
sus 10 mejores con su propia medida en «elegir» y su regla (opción b: Edge, Consistencia y Ganancia con +16 %; Win rate y
Drawdown bajo sin el +16 %, con PF ≥ 1,2).
F1 value: 'dd' = menor caída entre las que ganan (la que pierde, debajo de todas); 'edge' = ganancia por operación
F2 choose_stats trae la caída de «elegir» (la peor moneda); sin dato, 0
F3 focus_ok: la regla de cada enfoque
F4 pick_by_focus: cada enfoque escoge sus mejores con SU medida (configuraciones distintas por enfoque)
F5 pick_by_focus: tope por unidad (moneda y temporalidad, o grupo y temporalidad), no por búsqueda
F6 pick_by_focus: una fila escogida por varios enfoques sale una sola vez, con todos en 'focos' (orden de FOCUSES)
F7 pick_by_focus: solo los enfoques marcados; el que no pasa su regla no se guarda aunque sea el mejor
F8 run_focuses: lee la columna (jsonb texto o lista); None = búsqueda de antes; vacía o inválida = error
F9 keep_by_focus con filas reales del motor (por moneda y en grupo): unidad, PF de 24 meses y cuántas quedaron fuera
F10 run_mode: con enfoques guarda por enfoque; sin enfoques, como siempre (+16 %); el resultado dice los enfoques
F11 los enfoques y su regla son iguales en el motor y en Laravel (SearchFocuses)
Sin base de datos. Uso: cd python-engine && venv/bin/python ../tests/Forensic/search_focuses_test.py
"""
import os
import re
import sys

sys.path.insert(0, os.getcwd())

from cli import staged_search as ss  # noqa: E402
import cli.param_search as ps  # noqa: E402

fails = 0


def check(name, ok, detail=''):
    global fails
    fails += 0 if ok else 1
    print(('PASS ' if ok else 'FAIL ') + name + (f'  -> {detail}' if detail != '' and not ok else ''))


def st(ret, n=40, wins=20, pf=1.5, pos=50.0, dd=5.0):
    return dict(ret=ret, n=n, wins=wins, pf=pf, pos=pos, dd=dd, k=1)


try:
    check('F1 drawdown bajo: menor caída es mejor; la que pierde queda debajo de cualquiera que gane',
          ss.value(st(5, dd=2.0), 'dd') > ss.value(st(30, dd=9.0), 'dd') > ss.value(st(-1, dd=0.5), 'dd'))
    check('F1 edge: ganancia ÷ operaciones (10 % en 20 > 20 % en 80); sin operaciones, al fondo',
          ss.value(st(10, n=20), 'edge') == 0.5 and ss.value(st(20, n=80), 'edge') == 0.25
          and ss.value(st(10, n=0), 'edge') < -100)
    check('F1 los objetivos de siempre no cambian (gain = retorno; la búsqueda sigue con ganancia, win rate y consistencia)',
          ss.value(st(12.5), 'gain') == 12.5 and ss.OBJECTIVES == ('gain', 'wr', 'cons'))
except Exception as e:
    check('F1 value con dd y edge', False, repr(e))

seg = lambda dd=None: dict(n=10, wins=6, gp=300.0, gl=100.0, pnl=200.0, **({} if dd is None else {'dd': dd}))
full = {'m': [1.0, 2.0, -1.0], 'mn': [1, 1, 1]}
try:
    a = ss.choose_stats([(seg(3.5), None, full, None), (seg(7.25), None, full, None)], 2)
    b = ss.choose_stats([(seg(), None, full, None)], 2)
    check('F2 choose_stats trae la caída de «elegir» (la peor moneda: 7,25); sin dato, 0', a.get('dd') == 7.25 and b.get('dd') == 0.0, (a, b))
except Exception as e:
    check('F2 choose_stats con caída', False, repr(e))

try:
    ok = ss.focus_ok
    check('F3 Edge, Consistencia y Ganancia piden +16 %; Win rate y Drawdown bajo no, pero sí PF ≥ 1,2',
          ok('edge', 16.0, 1.0, 16.0) and not ok('gain', 15.9, 3.0, 16.0) and not ok('cons', 10.0, 2.0, 16.0)
          and ok('wr', 4.0, 1.2, 16.0) and not ok('wr', 40.0, 1.19, 16.0) and ok('dd', 2.0, 1.5, 16.0)
          and not ok('dd', 2.0, 1.1, 16.0))
    check('F3 enfoques, orden y marcados por defecto', ss.FOCUSES == ('edge', 'cons', 'gain', 'wr', 'dd')
          and ss.FOCUS_DEFAULT == ('edge', 'cons', 'gain') and ss.FOCUS_TOP == 10 and ss.FOCUS_MIN_PF == 1.2)
except Exception as e:
    check('F3 focus_ok', False, repr(e))


def cand(name, unit=('BTCUSDT', '240'), ret_total=30.0, pf_total=1.5, **kw):
    return dict(unit=unit, choose=st(**kw), ret_total=ret_total, pf_total=pf_total, row={'id': name})


try:
    cs = [cand('gana_mucho', ret=40, n=120, wins=40, dd=15.0, pos=55),
          cand('acierta', ret=12, n=60, wins=45, dd=6.0, pos=60, ret_total=18),
          cand('cae_poco', ret=8, n=50, wins=26, dd=1.5, pos=58, ret_total=17),
          cand('edge', ret=30, n=40, wins=16, dd=9.0, pos=52),
          cand('constante', ret=10, n=70, wins=30, dd=8.0, pos=80, ret_total=20)]
    top1 = {f: [r['id'] for r in ss.pick_by_focus(cs, [f], 16.0, top=1)] for f in ss.FOCUSES}
    want = {'gain': ['gana_mucho'], 'wr': ['acierta'], 'dd': ['cae_poco'], 'edge': ['edge'], 'cons': ['constante']}
    check('F4 cada enfoque escoge con su medida: ganancia, acierto, caída, ganancia por operación y meses positivos',
          top1 == want, top1)
except Exception as e:
    check('F4 pick_by_focus', False, repr(e))

try:
    cs = [cand(f'b{i}', ret=i) for i in range(1, 15)] + [cand(f'e{i}', unit=('ETHUSDT', '240'), ret=i) for i in range(1, 4)]
    got = ss.pick_by_focus(cs, ['gain'], 16.0)
    ids = {r['id'] for r in got}
    check('F5 hasta 10 por unidad: BTC guarda sus 10 mejores (5..14) y ETH sus 3, sin competir entre ellas',
          len(got) == 13 and ids == {f'b{i}' for i in range(5, 15)} | {'e1', 'e2', 'e3'}, sorted(ids))
except Exception as e:
    check('F5 tope por unidad', False, repr(e))

try:
    cs = [cand('ambos', ret=50, n=40, pos=90), cand('otra', ret=10, n=40, pos=10)]
    got = ss.pick_by_focus(cs, ['gain', 'cons', 'edge'], 16.0, top=1)
    check("F6 la mejor en ganancia, consistencia y edge sale una vez con focos = ['edge', 'cons', 'gain']",
          len(got) == 1 and got[0]['id'] == 'ambos' and got[0]['focos'] == ['edge', 'cons', 'gain'], got)
except Exception as e:
    check('F6 una vez con varios enfoques', False, repr(e))

try:
    cs = [cand('estrella_baja', ret=60, n=40, wins=35, ret_total=12.0, pf_total=2.0),   # no llega a +16 %
          cand('normal', ret=20, n=40, wins=20, ret_total=25.0),
          cand('pf_bajo', ret=5, n=40, wins=38, ret_total=3.0, pf_total=1.1)]
    g = [r['id'] for r in ss.pick_by_focus(cs, ['gain'], 16.0)]
    w = [r['id'] for r in ss.pick_by_focus(cs, ['wr'], 16.0)]
    none = ss.pick_by_focus(cs, [], 16.0)
    check('F7 Ganancia: la que no llega a +16 % no se guarda aunque sea la mejor; Win rate sí, salvo PF < 1,2; sin enfoques, nada',
          g == ['normal'] and w == ['estrella_baja', 'normal'] and none == [], (g, w))
except Exception as e:
    check('F7 solo los marcados y su regla', False, repr(e))

try:
    bad = 0
    for raw in ('[]', '["nada"]'):
        try:
            ps.run_focuses(raw)
        except ValueError:
            bad += 1
    check('F8 columna focuses: texto jsonb u objeto, en el orden de FOCUSES; None = de antes; vacía o inválida = error',
          ps.run_focuses('["gain", "edge"]') == ['edge', 'gain'] and ps.run_focuses(['dd']) == ['dd']
          and ps.run_focuses(None) is None and bad == 2)
except Exception as e:
    check('F8 run_focuses', False, repr(e))


def entry(pnl_is, pnl_val, gp, gl, ret_full, n=50, dd=4.0):
    is_ = dict(n=30, wins=15, gp=max(pnl_is, 0) + 100, gl=100 - min(pnl_is, 0), pnl=pnl_is, dd=dd, cross=0)
    val = dict(n=10, wins=5, gp=max(pnl_val, 0) + 50, gl=50 - min(pnl_val, 0), pnl=pnl_val, dd=dd, cross=0)
    test = dict(n=10, wins=5, gp=60.0, gl=50.0, pnl=10.0, dd=dd, cross=0)
    fl = dict(n=n, wins=25, wr=50.0, sharpe=1.0, pf=1.3, ret=ret_full, dd=dd, ddf=dd, gp=gp, gl=gl,
              m=[ret_full / 6] * 6, mn=[5] * 6)
    return (is_, val, fl, test)


try:
    per_cfg = {('240', 0): {'BTCUSDT': entry(800, 300, 3000, 1000, 20.0), 'ETHUSDT': entry(500, 200, 1300, 1000, 3.0)},
               ('240', 1): {'BTCUSDT': entry(400, 100, 1200, 1150, 1.5), 'ETHUSDT': entry(-50, 100, 900, 1000, -1.0)}}
    configs = {'240': [dict(ss.BASE, sl_pct=1.0, tp_pct=2.0), dict(ss.BASE, sl_pct=2.0, tp_pct=4.0)]}
    rows, _ = ps.symbol_mode_rows(per_cfg, configs, ['BTCUSDT', 'ETHUSDT'])
    kept, out = ps.keep_by_focus(rows, per_cfg, 'symbol', 3, ['gain', 'wr'])
    by = {r['id']: r['focos'] for r in kept}
    cands = ps.focus_candidates(rows, per_cfg, 'symbol', 3)
    units = {c['row']['id']: c['unit'] for c in cands}
    check('F9 separadas: unidad = (moneda, temporalidad); BTC +20 % entra por ganancia y win rate; ETH +3 % con PF 1,3 solo '
          'por win rate; BTC +1,5 % con PF 1,04 en ninguno (queda fuera)',
          by == {'BTCUSDT-240-0': ['gain', 'wr'], 'ETHUSDT-240-0': ['wr']} and out == 1
          and units['BTCUSDT-240-0'] == ('BTCUSDT', '240'), (by, out, units))
    rows_g, _, _ = ps.interval_mode_rows(per_cfg, configs, ['BTCUSDT', 'ETHUSDT'])
    cg = ps.focus_candidates(rows_g, per_cfg, 'interval', 3)
    check('F9 en grupo: unidad = (temporalidad,), PF de 24 meses con las monedas sumadas (4300 / 2000 = 2,15)',
          len(cg) == len(rows_g) and all(c['unit'] == ('240',) for c in cg)
          and any(abs(c['pf_total'] - 2.15) < 1e-9 for c in cg), [(c['unit'], c['pf_total']) for c in cg])
except Exception as e:
    check('F9 keep_by_focus con filas del motor', False, repr(e))

src = open(os.path.join(os.getcwd(), 'cli', 'param_search.py'), encoding='utf-8').read()
check('F10 run_mode: lee los enfoques, guarda por enfoque si los hay y si no como siempre (+16 %); el resultado los dice',
      "focuses = run_focuses(row.get('focuses'))" in src
      and re.search(r"if focuses:.*\n\s+rows, below_min = keep_by_focus\(rows, per_cfg, mode, split_idx, focuses\)\n\s+else:\n\s+rows, below_min = keep_min_return\(rows\)", src) is not None
      and 'focuses=focuses,' in src)

php = open(os.path.join(os.getcwd(), '..', 'app', 'Support', 'SearchFocuses.php'), encoding='utf-8').read() \
    if os.path.exists(os.path.join(os.getcwd(), '..', 'app', 'Support', 'SearchFocuses.php')) else ''
keys = re.findall(r"^\s+'(\w+)'\s+=>\s+\['", php[php.find('DEFS = ['):php.find('];', php.find('DEFS = ['))], re.M) if php else []
check('F11 motor y Laravel con los mismos enfoques, orden, marcados, relajados, PF y tope',
      tuple(keys) == getattr(ss, 'FOCUSES', None) and "DEFAULT = ['edge', 'cons', 'gain']" in php and "RELAXED = ['wr', 'dd']" in php
      and 'MIN_PF = 1.2' in php and 'TOP = 10' in php
      and tuple(f for f in getattr(ss, 'FOCUSES', ()) if f not in getattr(ss, 'FOCUS_NEEDS_MIN_RETURN', ())) == ('wr', 'dd'), keys)

print('RESULTADO: TODO OK' if fails == 0 else f'RESULTADO: {fails} FALLOS')
sys.exit(1 if fails else 0)
