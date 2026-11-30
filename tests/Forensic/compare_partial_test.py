"""
Tendencias largas, opción A (dueño, 30-nov): tools/analysis/compare_partial.py compara la salida actual contra «cierre
parcial en el TP» (30/50/70 %) con TODO lo demás igual.
Q1 las pruebas solo difieren en el % que se cierra en el TP (y el trailing del resto)
Q2 trailing del resto: el de la config si tiene (sin cambios); si no, k × ATR SOLO después del parcial
Q3 resumen: contra «actual» por métrica, la mejor por config, retornos por moneda
Q4 main: config que falla no frena las demás; JSON; periodo D-58; k y % inválidos
Q5 backtest real sobre velas sintéticas con tendencia: los % cierran parcial, mismas velas sin pisarse, misma primera
   entrada, un trade por operación
S  solo lectura y baja prioridad (reusa compare_levels)
Uso: cd python-engine && venv/bin/python ../tests/Forensic/compare_partial_test.py
"""
import io
import json
import os
import sys
import tempfile
from contextlib import redirect_stdout
from datetime import date
from pathlib import Path

sys.path.insert(0, os.getcwd())
import numpy as np  # noqa: E402
import pandas as pd  # noqa: E402

ROOT = Path(__file__).resolve().parents[2]
SRC = (ROOT / 'python-engine' / 'tools' / 'analysis' / 'compare_partial.py').read_text(encoding='utf-8')
fails = 0


def check(name, ok, detail=''):
    global fails
    fails += 0 if ok else 1
    print(('PASS ' if ok else 'FAIL ') + name + (f'  -> {detail}' if detail != '' else ''))


from tools.analysis import compare_partial as cp  # noqa: E402

CODE = """class T(BaseStrategy):
    def generate_signals(self, df):
        df['signal'] = 0
        df.iloc[60::40, df.columns.get_loc('signal')] = -1
        return df
"""
PARAMS = dict(strategy_code=CODE, sl_pct=1.0, tp_pct=2.0, be_pct=1.0, max_duration=0, regime_filter=False,
              commission_pct=0.055, slippage_pct=0.02, volume_filter=False)
CFG = dict(id=70, display_name='Prueba', symbol='SOLUSDT', interval='240', params=json.dumps(PARAMS), active=True)

pl = cp.variant_payloads(CFG, '2024-11-01', '2026-10-31', 2.5)
check('Q1a: variantes actual, p30, p50, p70', list(pl) == ['actual', 'p30', 'p50', 'p70'], list(pl))
a = pl['actual']
for n, pct in (('p30', 30), ('p50', 50), ('p70', 70)):
    v = pl[n]
    diff = {k for k in set(a) | set(v) if a.get(k) != v.get(k)}
    if diff != {'tp1_close_pct', 'trailing_mode', 'trailing_atr_mult', 'trailing_after_tp1'} or v['tp1_close_pct'] != pct:
        check(f'Q1b: {n} solo cambia el % en el TP y el trailing del resto', False, diff)
        break
else:
    check('Q1b: cada % solo cambia el % en el TP y el trailing del resto (TP, SL, BE, entradas, costos iguales)', True)
check('Q1c: «actual» es la config tal cual', 'tp1_close_pct' not in a and 'trailing_mode' not in a and a['tp_pct'] == 2.0)
check('Q2a: sin trailing en la config → k × ATR solo después del parcial', pl['p50']['trailing_mode'] == 'atr'
      and pl['p50']['trailing_atr_mult'] == 2.5 and pl['p50']['trailing_after_tp1'] is True)
pl2 = cp.variant_payloads(dict(CFG, params=json.dumps(dict(PARAMS, trailing_mode='fixed', trailing_distance_pct=1.5))),
                          '2024-11-01', '2026-10-31', 2.5)
check('Q2b: con trailing propio se conserva el de la config, desde la entrada (como hoy)',
      pl2['p50']['trailing_mode'] == 'fixed' and pl2['p50']['trailing_distance_pct'] == 1.5
      and 'trailing_atr_mult' not in pl2['p50'] and 'trailing_after_tp1' not in pl2['p50'])
check('Q2c: otros % por parámetro', list(cp.variant_payloads(CFG, 's', 'e', 2.5, (40,))) == ['actual', 'p40'])

names = cp.variant_names((30, 50))
mk = lambda r, pf, dd: dict(retorno_pct=r, profit_factor=pf, drawdown_pct=dd)  # noqa: E731
rows = [dict(symbol='SOLUSDT', actual=mk(10, 1.5, 5), p30=mk(12, 1.5, 6), p50=mk(14, 1.4, 4)),
        dict(symbol='SOLUSDT', actual=mk(3, 1.1, 4), p30=mk(1, 1.0, 3), p50=mk(3, 1.2, 3))]
o = cp.overall(rows, names)
check('Q3a: contra actual (caída: menor es mejor)',
      o['contra_actual']['p50']['retorno_pct'] == dict(gana=1, pierde=0, empate=1, sin_dato=0)
      and o['contra_actual']['p30']['profit_factor'] == dict(gana=0, pierde=1, empate=1, sin_dato=0)
      and o['contra_actual']['p50']['drawdown_pct'] == dict(gana=2, pierde=0, empate=0, sin_dato=0), o['contra_actual'])
check('Q3b: la mejor por config (empates cuentan para todas)',
      o['mejor']['retorno_pct'] == dict(actual=1, p30=0, p50=2) and o['mejor']['drawdown_pct'] == dict(actual=0, p30=1, p50=2),
      o['mejor'])
check('Q3c: retornos por moneda', o['por_moneda']['SOLUSDT'] == dict(configs=2, actual=13.0, p30=13.0, p50=17.0),
      o['por_moneda'])
check('Q3d: «Mejor» en la tabla de una config', cp.best('drawdown_pct', rows[1], names) == 'TP 30 %/TP 50 %'
      and cp.best('retorno_pct', rows[0], names) == 'TP 50 %')

res = dict(metrics=dict(total_return_pct=10.0, profit_factor=1.4, max_drawdown_pct=5.0, total_trades=2, win_rate=50, expectancy=3),
           trades=[dict(pnl=5, pnl_pct=0.5, bars_open=2, exit_reason='take_profit_1'), dict(pnl=-2, pnl_pct=-0.2, bars_open=4, exit_reason='stop_loss')],
           monthly_breakdown=[dict(month='2025-01', total_pnl_pct=1.0)])


async def loader(ids):
    return [CFG, dict(CFG, id=71)]


async def runner(cfg, payloads):
    if cfg['id'] == 71:
        raise ValueError('sin velas')
    assert payloads['p50']['tp1_close_pct'] == 50
    better_res = dict(res, metrics=dict(res['metrics'], total_return_pct=12.0))
    return {k: (res if k == 'actual' else better_res) for k in payloads}, []


with tempfile.TemporaryDirectory() as td:
    jp = os.path.join(td, 'x.json')
    buf = io.StringIO()
    with redirect_stdout(buf):
        rc = cp.main(['--json-out', jp], loader=loader, runner=runner, today=date(2026, 11, 30))
    txt = buf.getvalue()
    j = json.load(open(jp, encoding='utf-8'))
check('Q4a: una config que falla no frena las demás', rc == 0 and j['failed'] == [71] and 'Config #71: no se pudo probar' in txt)
check('Q4b: periodo D-58, % por defecto y reporte', j['start'] == '2024-11-01' and j['end'] == '2026-10-31'
      and j['pcts'] == [30, 50, 70] and 'TP 50 %' in txt and 'contra actual: gana en 1' in txt
      and 'trailing 2.5×ATR desde el parcial' in txt and 'solo en el backtest' in txt, txt[-600:])
for bad in (['--trail-atr', '0'], ['--pcts', '0,50'], ['--pcts', '100'], ['--pcts', 'x']):
    with redirect_stdout(io.StringIO()):
        rc2 = cp.main(bad, loader=loader, runner=runner, today=date(2026, 11, 30))
    if rc2 != 2:
        check(f'Q4c: {bad} no corre', False, rc2)
        break
else:
    check('Q4c: k o % inválidos no corren', True)
check('Q4d: % válidos 1-99, sin repetidos', cp.parse_pcts('100') is None and cp.parse_pcts('0') is None
      and cp.parse_pcts('70,30,70') == (70, 30) and cp.parse_pcts('99') == (99,))

# ── Q5: backtest real sobre velas sintéticas con tendencia bajista larga ──
from api.v1.backtest import BacktestData, parse_range  # noqa: E402

rng = np.random.default_rng(5)
n = 900
close = 100 * np.exp(np.cumsum(rng.normal(-0.0025, 0.004, n)))
dfx = pd.DataFrame({'time': pd.date_range('2024-08-01', periods=n, freq='4h', tz='UTC'), 'open': np.r_[close[0], close[:-1]],
                    'high': close * (1 + rng.uniform(0.001, 0.006, n)), 'low': close * (1 - rng.uniform(0.001, 0.006, n)),
                    'close': close, 'volume': 1.0 + rng.uniform(0, 1, n)})
start, end = parse_range('2024-11-01', '2025-01-31')
data = BacktestData(df=dfx, macro_df=None, minute_df=None, warnings=[], coverage={})
snap = dfx.copy()
pl5 = cp.variant_payloads(CFG, '2024-11-01', '2025-01-31', 2.5)
out, _ = cp.simulate_all(pl5, data, start, end)
ta, t50 = out['actual']['trades'], out['p50']['trades']
check('Q5a: «actual» cierra todo en el TP (sin parciales)', any(x['exit_reason'] == 'take_profit_1' for x in ta)
      and not any('tp1_partial_size' in x for x in ta))
check('Q5b: 50 %: nunca take_profit_1 como salida final; hay parciales y el resto sale por trailing o break-even',
      'take_profit_1' not in {x['exit_reason'] for x in t50} and any('tp1_partial_size' in x for x in t50)
      and {x['exit_reason'] for x in t50 if 'tp1_partial_size' in x} <= {'trailing_stop', 'break_even', 'end_of_data'},
      {x['exit_reason'] for x in t50})
check('Q5c: misma primera entrada, mismas operaciones hasta el primer TP y velas sin pisarse',
      ta and t50 and ta[0]['entry_time'] == t50[0]['entry_time'] and data.df.equals(snap))
check('Q5d: un trade por operación: el parcial es la mitad del tamaño del trade',
      all(abs(x['tp1_partial_size'] - x['size'] / 2) < 1e-5 for x in t50 if 'tp1_partial_size' in x))
check('Q5e: en tendencia larga, la mayor ganancia de una operación es mayor con el resto abierto',
      max(x['pnl'] for x in t50) > max(x['pnl'] for x in ta), (max(x['pnl'] for x in ta), max(x['pnl'] for x in t50)))

code = '\n'.join(l for l in SRC.splitlines() if not l.lstrip().startswith('#'))
check('S1: reusa la carga de solo lectura de compare_levels y no escribe', 'load_configs' in code
      and not any(w in code.upper() for w in ('INSERT ', 'UPDATE ', 'DELETE ')))
check('S2: baja prioridad antes de cargar y una config a la vez', 0 < code.find('low_priority()') < code.find('asyncio.run(loader(ids))'))

print('TODO OK' if fails == 0 else f'{fails} FALLOS')
sys.exit(1 if fails else 0)
