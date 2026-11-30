"""
Tendencias largas, opción B (dueño, 30-nov): tools/analysis/compare_exits.py compara la salida actual contra «sin TP,
solo trailing» con TODO lo demás igual.
P1 las dos pruebas solo difieren en TP y trailing      P2 trailing: el de la config si tiene; si no, k × ATR
P3 una config con TP automático (D-45) también queda sin TP     P4 resumen por métrica y por moneda
P5 main: config que falla no frena las demás; JSON; periodo D-58; k inválido
P6 backtest real sobre velas sintéticas con tendencia: «tendencia» nunca cierra por TP, cierra por trailing, mismas
   velas sin pisarse y misma primera entrada
S  solo lectura y baja prioridad (reusa compare_levels)
Uso: cd python-engine && venv/bin/python ../tests/Forensic/compare_exits_test.py
"""
import asyncio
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
SRC = (ROOT / 'python-engine' / 'tools' / 'analysis' / 'compare_exits.py').read_text(encoding='utf-8')
fails = 0


def check(name, ok, detail=''):
    global fails
    fails += 0 if ok else 1
    print(('PASS ' if ok else 'FAIL ') + name + (f'  -> {detail}' if detail != '' else ''))


from tools.analysis import compare_exits as ce  # noqa: E402

CODE = """class T(BaseStrategy):
    def generate_signals(self, df):
        df['signal'] = 0
        df.iloc[60::40, df.columns.get_loc('signal')] = -1
        return df
"""
PARAMS = dict(strategy_code=CODE, sl_pct=1.0, tp_pct=2.0, be_pct=1.0, max_duration=0, regime_filter=False,
              commission_pct=0.055, slippage_pct=0.02, volume_filter=False)
CFG = dict(id=70, display_name='Prueba', symbol='SOLUSDT', interval='240', params=json.dumps(PARAMS), active=True)

pl = ce.variant_payloads(CFG, '2024-11-01', '2026-10-31', 2.5)
a, t = pl['actual'], pl['tendencia']
diff = {k for k in set(a) | set(t) if a.get(k) != t.get(k)}
check('P1a: solo cambian TP y trailing (SL, BE, entradas, costos, periodo iguales)',
      diff <= {'tp_pct', 'tp_level_mode', 'trailing_mode', 'trailing_atr_mult'}, diff)
check('P1b: «actual» es la config tal cual', a['tp_pct'] == 2.0 and 'trailing_mode' not in a and a['sl_pct'] == 1.0)
check('P1c: «tendencia» sin TP alcanzable', t['tp_pct'] == ce.NO_TP_PCT and t['tp_level_mode'] == 'fixed')
check('P2a: sin trailing en la config → trailing por ATR con el k pedido', t['trailing_mode'] == 'atr' and t['trailing_atr_mult'] == 2.5)
pl2 = ce.variant_payloads(dict(CFG, params=json.dumps(dict(PARAMS, trailing_mode='fixed', trailing_distance_pct=1.5))),
                          '2024-11-01', '2026-10-31', 2.5)
check('P2b: con trailing propio se conserva el de la config', pl2['tendencia']['trailing_mode'] == 'fixed'
      and pl2['tendencia']['trailing_distance_pct'] == 1.5 and 'trailing_atr_mult' not in pl2['tendencia'])
pl3 = ce.variant_payloads(dict(CFG, params=json.dumps(dict(PARAMS, sl_level_mode='atr', tp_level_mode='r', tp_r_mult=2.0))),
                          '2024-11-01', '2026-10-31', 2.5)
check('P3: config con TP automático: «tendencia» sin TP y con el mismo SL automático',
      pl3['tendencia']['tp_level_mode'] == 'fixed' and 'tp_r_mult' not in pl3['tendencia']
      and pl3['tendencia']['sl_level_mode'] == 'atr' and pl3['actual']['tp_level_mode'] == 'r')

rows = [dict(symbol='SOLUSDT', actual=dict(retorno_pct=10, profit_factor=1.5, drawdown_pct=5),
             tendencia=dict(retorno_pct=14, profit_factor=1.4, drawdown_pct=7)),
        dict(symbol='SOLUSDT', actual=dict(retorno_pct=3, profit_factor=1.1, drawdown_pct=4),
             tendencia=dict(retorno_pct=1, profit_factor=1.1, drawdown_pct=3))]
o = ce.overall(rows)
check('P4: resumen (caída: menor es mejor)', o['por_metrica']['retorno_pct'] == dict(tendencia=1, actual=1, empate=0, sin_dato=0)
      and o['por_metrica']['profit_factor'] == dict(tendencia=0, actual=1, empate=1, sin_dato=0)
      and o['por_metrica']['drawdown_pct'] == dict(tendencia=1, actual=1, empate=0, sin_dato=0)
      and o['por_moneda']['SOLUSDT'] == dict(configs=2, actual_retorno=13.0, tendencia_retorno=15.0), o)

res = dict(metrics=dict(total_return_pct=10.0, profit_factor=1.4, max_drawdown_pct=5.0, total_trades=2, win_rate=50, expectancy=3),
           trades=[dict(pnl=5, pnl_pct=0.5, bars_open=2, exit_reason='take_profit_1'), dict(pnl=-2, pnl_pct=-0.2, bars_open=4, exit_reason='stop_loss')],
           monthly_breakdown=[dict(month='2025-01', total_pnl_pct=1.0)])


async def loader(ids):
    return [CFG, dict(CFG, id=71)]


async def runner(cfg, payloads):
    if cfg['id'] == 71:
        raise ValueError('sin velas')
    assert payloads['tendencia']['tp_pct'] == ce.NO_TP_PCT
    return dict(actual=res, tendencia=dict(res, metrics=dict(res['metrics'], total_return_pct=12.0))), []


with tempfile.TemporaryDirectory() as td:
    jp = os.path.join(td, 'x.json')
    buf = io.StringIO()
    with redirect_stdout(buf):
        rc = ce.main(['--json-out', jp], loader=loader, runner=runner, today=date(2026, 11, 30))
    txt = buf.getvalue()
    j = json.load(open(jp, encoding='utf-8'))
check('P5a: una config que falla no frena las demás', rc == 0 and j['failed'] == [71] and 'Config #71: no se pudo probar' in txt)
check('P5b: periodo D-58 y reporte con «Actual» / «Tendencia»', j['start'] == '2024-11-01' and j['end'] == '2026-10-31'
      and 'Tendencia' in txt and 'gana tendencia en 1' in txt and 'trailing 2.5×ATR' in txt, txt[-500:])
with redirect_stdout(io.StringIO()):
    rc2 = ce.main(['--trail-atr', '0'], loader=loader, runner=runner, today=date(2026, 11, 30))
check('P5c: k inválido no corre', rc2 == 2)

# ── P6: backtest real sobre velas sintéticas con tendencia bajista larga ──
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
pl6 = ce.variant_payloads(CFG, '2024-11-01', '2025-01-31', 2.5)
out, _ = ce.simulate_pair(pl6, data, start, end)
ta, tt = out['actual']['trades'], out['tendencia']['trades']
reasons = {x['exit_reason'] for x in tt}
check('P6a: «actual» cierra por TP en tendencia', any(x['exit_reason'] == 'take_profit_1' for x in ta), {x['exit_reason'] for x in ta})
check('P6b: «tendencia» nunca cierra por TP y sí por trailing', 'take_profit_1' not in reasons and 'trailing_stop' in reasons, reasons)
check('P6c: misma primera entrada y velas sin pisarse', ta and tt and ta[0]['entry_time'] == tt[0]['entry_time']
      and data.df.equals(snap))
check('P6d: en tendencia larga, la ganancia media por operación ganadora es mayor sin TP',
      max(x['pnl'] for x in tt) > max(x['pnl'] for x in ta), (max(x['pnl'] for x in ta), max(x['pnl'] for x in tt)))

code = '\n'.join(l for l in SRC.splitlines() if not l.lstrip().startswith('#'))
check('S1: reusa la carga de solo lectura de compare_levels y no escribe', 'load_configs' in code
      and not any(w in code.upper() for w in ('INSERT ', 'UPDATE ', 'DELETE ')))
check('S2: baja prioridad antes de cargar y una config a la vez', 0 < code.find('low_priority()') < code.find('asyncio.run(loader(ids))'))

print('TODO OK' if fails == 0 else f'{fails} FALLOS')
sys.exit(1 if fails else 0)
