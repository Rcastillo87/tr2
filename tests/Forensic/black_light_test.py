"""
p209 (D-136): semáforo negro. La cuenta de Real no abre cuando Paper va mucho peor de lo normal; vuelve sola; Paper nunca para.
 B1 r_stats del backtest: en veces lo arriesgado, sin la posición que quedó abierta, con el riesgo que se corrió
 B2 lo esperado: con pocas operaciones se acerca al promedio de todas; sin dato, el promedio
 B3 para y vuelve con números distintos (automático y a mano); sin operaciones suficientes o sin backtests no para
 B4 RealTrader.entry_limit_reason: solo bloquea si la cuenta lo tiene encendido; los límites de siempre van antes; si falla, se opera
 B5 una sola lectura cada 20 s y el estado queda escrito; el ciclo de Real lo refresca
 B6 Paper no lo mira
Sin base. Uso: cd python-engine && venv/bin/python ../tests/Forensic/black_light_test.py · Antes del parche: FALLA todo.
"""
import asyncio
import json
import math
import sys
from datetime import datetime, timedelta
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path[:0] = [str(ROOT / 'python-engine'), str(ROOT / 'tests' / 'Forensic')]
fails = 0


def check(name, ok, detail=''):
    global fails
    fails += 0 if ok else 1
    print(('PASS  ' if ok else 'FAIL  ') + name + ('' if ok or detail == '' else f'  -> {detail}'))


try:
    from backtesting.metrics import r_stats  # noqa: E402
    from trading import black_light as bl  # noqa: E402
except ImportError as e:
    check('B0 existe trading/black_light.py', False, repr(e))
    sys.exit(1)
import risk_limits_test as rl  # noqa: E402  (los dobles de la base de los límites)

# ── B1
t = [{'pnl_pct': p, 'exit_reason': 'x'} for p in (4.0, -2.0, -2.0, 2.0)] + [{'pnl_pct': 90, 'exit_reason': 'end_of_data'}]
s = r_stats(t, 2.0)
check('B1 en R con riesgo 2 %: +2, −1, −1, +1', s == {'n': 4, 'avg': 0.25, 'sd': 1.299, 'flat': round(math.sqrt((4 * 4 / 9 + 1 + 1 + 4 / 9) / 4), 4)}, s)
check('B1 si no gana, flat no achica nada; sin operaciones, nada', r_stats(t[1:3], 2.0)['flat'] == 1.0 and r_stats([], 1.0) is None)

# ── B2
C = [dict(id=1, active=True, avg_monthly_trades=30, r_stats={'n': 270, 'avg': 0.4, 'sd': 2.0, 'flat': 1}),
     dict(id=2, active=True, avg_monthly_trades=None, r_stats=json.dumps({'n': 30, 'avg': -0.6, 'sd': 1.0, 'flat': 1})),
     dict(id=3, active=False, avg_monthly_trades=500, r_stats=None)]
ex, (ea, va) = bl.expectations(C)
check('B2 promedio de todas 0,3; la de 30 operaciones queda a mitad de camino; sin dato no aparece',
      abs(ea - 0.3) < 1e-9 and abs(ex[2][0] - (-0.15)) < 1e-9 and abs(ex[1][0] - 0.39) < 1e-9 and 3 not in ex, (ex, ea))
check('B2 varianza de todas: la de cada una y lo que se separan', abs(va - (270 * (4 + .01) + 30 * (1 + .81)) / 300) < 1e-9, va)

# ── B3
T0 = datetime(2026, 12, 1)
ON = dict(id=7, black_enabled=True, black_auto=True, black_stop=-10, black_back=-5)


def closed(rs):
    """De la más nueva a la más vieja, como RECENT_SQL; SL 2 % de 100 y tamaño 5 = 10 arriesgados."""
    return [dict(cfg=1, exit_time=T0 + timedelta(hours=i), pnl=10 * r, size=5, entry_price=100, side='long', sl=98, sl_pct='2', be_activated=False,
                 trailing_applied=False, vol_widened=False) for i, r in enumerate(rs)][::-1]


def run(rs, acc=None, cfgs=C):
    b = bl.build(cfgs, closed(rs), [{**ON, **(acc or {})}])
    return b, b['accounts']['7']


b, a = run([0.4] * 44)

check('B3 mira 22 (60 al mes × 11 días; la detenida no cuenta)', b['window'] == 22, b)
w = b['window']
e, sd = w * ex[1][0], 1.2 * math.sqrt(w * ex[1][1])
check('B3 para = esperado − 1,5 × movimiento; vuelve = esperado − 0,5 ×', b['stop'] == round(e - 1.5 * sd, 1) and b['back'] == round(e - .5 * sd, 1), (b, e, sd))
check('B3 va normal: abre', not a['on'] and b['sum'] == round(.4 * w, 2), (b, a))
bad = [0.4] * w + [-1.0] * 25
b2, a2 = run(bad)
one = lambda s: bl.replay([{'at': 'x', 'sum': s, 'stop': -1.0, 'back': 5.0}], ON)['on']
check('B3 automático: para apenas baja del número, no justo en él', one(-1.01) and not one(-1.0))
check('B3 racha mala: negro, y dice desde qué cierre', a2['on'] and b2['sum'] < b2['stop'] and a2['since'] and a2['since'] < (T0 + timedelta(hours=len(bad) - 1)).isoformat(), (b2, a2))
mid = next(k for k in range(1, 60) if b2['stop'] < run(bad + [1.8] * k)[0]['sum'] < b2['back'])
check('B3 mejora a medias (entre los dos números): sigue en negro', run(bad + [1.8] * mid)[1]['on'])
b3, a3 = run(bad + [1.8] * 40)
check('B3 Paper mejora: vuelve sola', not a3['on'] and b3['sum'] >= b3['back'], (b3, a3))
b4, a4 = run([-1.0] * (w - 1))
check('B3 sin juntar las que mira: no para', not a4['on'] and b4['have'] == w - 1 and b4['sum'] is None and b4['stop'] is None, (b4, a4))
none = [dict(c, r_stats=None) for c in C]
b5, a5 = run([-1.0] * 60, cfgs=none)
check('B3 sin resultados de backtest, el automático no para', not a5['on'] and b5['stop'] is None and b5['ready'] is False, (b5, a5))
man = {'black_auto': False, 'black_stop': -4, 'black_back': 2}
seq = lambda r: run([0.0] * w + r, man)[1]['on']
check('B3 a mano: para en −4 justo, sigue en +1, vuelve en +2 justo', seq([-1] * 4) and not seq([-1] * 3) and seq([-1] * 4 + [1] * 5) and not seq([-1] * 4 + [1] * 6))
check('B3 a mano funciona aunque falten los backtests', run([0.0] * w + [-1] * 4, man, none)[1]['on'])


# ── B4 / B5
class Conn(rl.RiskConn):
    async def fetch(self, sql, *a):
        self.s['reads'] = self.s.get('reads', 0) + 1
        if self.s.get('boom'):
            raise RuntimeError('sin base')
        return {bl.CONFIGS_SQL: C, bl.RECENT_SQL: closed(self.s['paper']), bl.ACCOUNTS_SQL: [dict(ON, id=7), dict(ON, id=8, black_enabled=False)]}[sql]


class Pool(rl.RiskPool):
    def acquire(self):
        pool = self

        class _C:
            async def __aenter__(self_):
                return Conn(pool.s)

            async def __aexit__(self_, *e):
                return False
        return _C()


def ask(account=7, black=True, paper=bad, fresh=True, **k):
    if fresh:
        bl._cache.update(at=0.0, state=None)
    s = {'exec': [], 'acc': {**rl.acc(**k), 'black_enabled': black}, 'open': k.get('n', 0), 'pnl': 0, 'paper': paper}
    return s, asyncio.run(rl.RealTrader(Pool(s)).entry_limit_reason(account))


s, r = ask()
check('B4 encendido y Paper muy mal: no abre y dice por qué', r is not None and r.startswith('semáforo negro: Paper suma −') or (r or '').startswith('semáforo negro: Paper suma -'), r)
saved = [a for q, a in s['exec'] if q == bl.SAVE_SQL]
check('B5 deja el estado escrito para la pantalla', len(saved) == 1 and saved[0][0] == 'black_light' and json.loads(saved[0][1])['accounts']['7']['on'] is True, saved)
s, r = ask(fresh=False)
check('B5 dentro de 20 s no vuelve a leer', r is not None and 'reads' not in s, s.get('reads'))
s, r = ask(black=False)
check('B4 apagado: abre, y ni lo calcula', r is None and 'reads' not in s, (r, s.get('reads')))
check('B4 encendido y Paper normal: abre', ask(paper=[0.4] * 44)[1] is None)
check('B4 los límites de siempre van antes', 'máximo de trades abiertos' in (ask(max_open=0)[1] or ''), ask(max_open=0)[1])
bl._cache.update(at=0.0, state=None)
s = {'exec': [], 'acc': {**rl.acc(), 'black_enabled': True}, 'open': 0, 'pnl': 0, 'paper': bad, 'boom': True}
check('B4 si no se puede calcular, se opera normal', asyncio.run(rl.RealTrader(Pool(s)).entry_limit_reason(7)) is None)
asyncio.run(bl.refresh(Pool(s)))   # tampoco rompe el ciclo
src = (ROOT / 'python-engine/api/v1/real_trading.py').read_text(encoding='utf-8')
check('B5 el ciclo de Real lo refresca antes de las señales', 0 < src.find('await black_light.refresh(trader.pool)') < src.find('for sub in account.subscriptions'))

# ── B6
check('B6 Paper no lo mira: nunca para', 'black_light' not in (ROOT / 'python-engine/trading/paper_trader.py').read_text(encoding='utf-8'))
check('B6 la consulta de Paper es la misma del tamaño, con la configuración y la hora', bl.RECENT_SQL.startswith('SELECT paper_strategy_config_id AS cfg, exit_time, pnl,') and 'LIMIT $1' in bl.RECENT_SQL)

print('RESULTADO:', 'TODO OK' if fails == 0 else f'{fails} FALLOS')
sys.exit(1 if fails else 0)
