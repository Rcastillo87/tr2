"""
p151 (D-87): auditoría de cobertura de la búsqueda (cli/search_audit.py). Sin DB: datos sintéticos y el motor real,
con la cuadrícula achicada para que corra en segundos.
G la completa = todos los SL/TP × 4 break-even × (sin trailing | cada trailing × cada activación), sin repetir.
C comparación (pura): mejor de cada una con la regla de la pantalla y con la de elegir, puesto, brecha y cobertura.
E de punta a punta: la búsqueda (etapas, historial, sorteo, refinamiento) y la completa sobre la misma moneda; informe
  coherente y legible; no escribe en la base.
Uso: cd python-engine && venv/bin/python ../tests/Forensic/search_audit_test.py
Antes del parche: FALLAN todas.
"""
import os
import sys

sys.path.insert(0, os.getcwd())
fails = 0


def check(name, ok, detail=''):
    global fails
    fails += 0 if ok else 1
    print(('PASS ' if ok else 'FAIL ') + name + (f'  -> {detail}' if detail != '' else ''))


try:
    from cli import search_audit as sa
except ImportError as e:
    check('G0: existe cli/search_audit.py', False, str(e))
    print('\nRESULTADO: 1 FALLO(S)')
    sys.exit(1)
import cli.param_search as ps  # noqa: E402
from cli import staged_search as ss  # noqa: E402

core = sa.core_grid()
nt = len(ss.TRAILINGS) - 1
check('G1: núcleo ≈ SL/TP × 4 BE × (1 + trailing × activación), sin repetir (≈ 9.300)',
      9000 <= len(core) <= len(ss._grid1()) * 4 * (1 + nt * 3) and len({ss.key(c) for c in core}) == len(core), len(core))
check('G2: incluye la #162 (SL 3 % · TP 9 % · sin BE · trailing ATR ×3 · activación 0,5)',
      any(c['sl_pct'] == 3.0 and c['tp_pct'] == 9.0 and c['be_pct'] == 99.0 and c['trailing_mode'] == 'atr'
          and c['trailing_atr_mult'] == 3.0 and c['trailing_activation_buffer_pct'] == 0.5 for c in core))


def row(k, total, final, elegir, shown=True, valid=True):
    return dict(key=k, cfg=dict(ss.BASE, sl_pct=1.0, tp_pct=2.0), total=total, final=final, elegir=elegir, validacion=1.0,
                n=40, pf=1.5, dd=5.0, elegir_valida=valid, elegir_score=elegir, shown=shown)


full = [row('a', 60, 10, 30), row('b', 40, 5, 35), row('c', 70, -2, 20), row('d', 30, 3, 10), row('e', 20, 1, 5, shown=False)]
staged = [row('b', 40, 5, 35), row('d', 30, 3, 10)]
rep = sa.compare(staged, full)
p, e = rep['pantalla'], rep['elegir']
check('C1: regla de la pantalla: la mejor gana la prueba final y luego tiene más retorno (c tiene más total pero pierde la final)',
      p['mejor_completa']['key'] == 'a' and p['mejor_busqueda']['key'] == 'b', (p['mejor_completa']['key'], p['mejor_busqueda']['key']))
check('C2: puesto de la mejor de la búsqueda en la completa, brecha en el total y cobertura de las mejores',
      p['puesto_de_la_mejor_de_la_busqueda_en_la_completa'] == 2 and p['brecha_total'] == 20.0 and p['top10_cubiertas'] == 2
      and p['top10'] == 4 and p['mostrables'] == {'busqueda': 2, 'completa': 4},
      {k: v for k, v in p.items() if not k.startswith('mejor')})
check('C3: regla de elegir: la de más ganancia en «elegir»', e['mejor_completa']['key'] == 'b' and e['brecha_elegir'] == 0.0
      and e['top10_cubiertas'] == 2, {k: v for k, v in e.items() if not k.startswith('mejor')})
txt = sa.text(rep, 'cabecera')
check('C4: informe legible', 'puesto 2' in txt and 'brecha en el total: 20 pp' in txt and 'probó 2' in txt, txt[:300])

# ── E. de punta a punta (cuadrícula chica) ──
ss.SL_GRID, ss.R_GRID = (1.0, 2.0, 3.0), (1.5, 3.0)
ss.ATR_SL_GRID, ss.ATR_R_GRID, ss.ATR_TP_GRID = (2.0,), (2.0,), (3.0,)
ss.TRAILINGS = (None, ('atr', 3.0), ('fixed', 1.5))
ss.SORTEO, ss.REFINE = 12, 1
sa.FILTER_TOP = 3
start, end = ps.synthetic_data(['XAUSDT'], ['240'], 8)
end_n = ps.naive_utc(end)
cuts = ps.segment_cuts(start, end)
code = ("class T(BaseStrategy):\n    def generate_signals(self, df):\n        df['signal'] = 0\n"
        "        df.iloc[30::25, df.columns.get_loc('signal')] = 1\n        df.iloc[42::25, df.columns.get_loc('signal')] = -1\n"
        "        return df\n")
lab = sa.Lab('T', code, {}, 'XAUSDT', '240', start, cuts, end_n, split_idx=5, log=lambda *_: None)
hist = [(162, '240', {'XAUSDT'}, dict(sl_pct=3, tp_pct=9, be_pct=99, trailing_mode='atr', trailing_atr_mult=3,
                                      trailing_activation_buffer_pct=0.5, volume_filter=True, volume_filter_period=21))]
sk = sa.run_staged(lab, hist, False, [], salt=7)
fk = sa.run_full(lab, False)
check('E1: la búsqueda probó sus etapas, el historial (#162 con volumen 21), el sorteo y el refinamiento',
      len(sk) > 40 and any(lab.cfg[k].get('volume_filter_period') == 21 for k in sk), len(sk))
check('E2: la completa probó el núcleo y, a las 3 mejores, filtros y cierre parcial',
      len(fk) >= len(sa.core_grid()) and any(lab.cfg[k].get('macro_trend_filter') for k in fk[len(sa.core_grid()):]), len(fk))
check('E3: cada configuración se evalúa una sola vez (lo que comparten la búsqueda y la completa no se repite)',
      lab.n == len(lab.store) and len(lab.store) < len(set(sk)) + len(set(fk)), (lab.n, len(lab.store), len(sk), len(fk)))
rep = sa.compare(sa.rows_of(lab, sk), sa.rows_of(lab, fk))
check('E4: informe completo (pantalla y elegir), con números', rep['pruebas']['busqueda'] == len(set(sk))
      and rep['pruebas']['completa'] == len(set(fk)) and rep['elegir']['mejor_completa'] is not None, rep['pruebas'])
rr = sa.rows_of(lab, fk)
check('E6: «la pantalla la mostraría» = gana al elegir y en la validación, ≥ 30 operaciones y +5 % (las demás no cuentan)',
      any(not r['shown'] for r in rr) and all(r['elegir'] > 0 and r['validacion'] > 0 and r['n'] >= ps.MIN_TRADES
                                               and r['total'] >= ps.MIN_TOTAL_RETURN_PCT for r in rr if r['shown']),
      (sum(r['shown'] for r in rr), len(rr)))
src = open(sa.__file__, encoding='utf-8').read()
check('E5: no escribe en la base (solo SELECT) y corre con prioridad mínima',
      'INSERT' not in src and 'UPDATE' not in src and 'DELETE' not in src and 'ps.low_priority()' in src)

print('\nRESULTADO:', 'TODO OK' if fails == 0 else f'{fails} FALLO(S)')
sys.exit(1 if fails else 0)
