"""
p143 (D-84, dueño 05-dic): pausa de Paper desde su pantalla (clave paper_paused_at en python_engine_state).
P1 pausado y sin posición: no abre nada; motivo «paper_paused» · P2 pausado con posición y regla de señal opuesta:
cierra pero NO reversa (como el kill switch) · P3 sin pausa: abre igual que siempre · P4 la pausa es SOLO de Paper:
Real no la lee (sigue con el kill switch global) · P5 RiskManager.is_paper_paused lee la clave exacta.
Sin base de datos (harness de paper_opposite_test). Uso: cd python-engine && venv/bin/python ../tests/Forensic/paper_pause_test.py
Antes del parche: FALLAN P1, P2 y P5.
"""
import asyncio
import inspect
import os
import sys

sys.path.insert(0, os.getcwd())                                   # python-engine/
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))    # tests/Forensic/

import paper_opposite_test as po  # noqa: E402  (harness de Paper: velas, reloj, precio y pool simulados)

fails = 0


def check(name, ok, detail=''):
    global fails
    fails += 0 if ok else 1
    print(('PASS ' if ok else 'FAIL ') + name + (f'  -> {detail}' if detail != '' else ''))


class PStore(po.Store):
    def __init__(self, paused=False):
        super().__init__()
        self.paused, self.state_sql = paused, []


class PConn(po.FakeConn):
    async def fetchrow(self, sql, *a):
        if 'python_engine_state' in sql:
            self.s.state_sql.append(sql)
            return {'key': 'paper_paused_at'} if self.s.paused and "'paper_paused_at'" in sql else None
        return await super().fetchrow(sql, *a)


class PPool(po.FakePool):
    def acquire(self):
        s = self.s

        class _C:
            async def __aenter__(self):
                return PConn(s)

            async def __aexit__(self, *e):
                return False
        return _C()


def trader(params, store):
    t = po.mk_trader(params, store)
    t.pool = PPool(store)
    t.risk_manager.pool = t.pool
    return t


async def main():
    df = po.candles(n=75, seed=6, p_sig=0.0)
    df.loc[68, 'sig'] = 1
    df.loc[70, 'sig'] = -1

    # P1
    store = PStore(paused=True)
    res = await po.tick(trader(dict(po.BASE), store), df, 69)
    check('P1: pausado y sin posición: no abre nada; motivo «Paper PAUSADO»',
          not store.trades and any('PAUSADO' in v for v in res.values()), list(res.values()))
    # P2
    store = PStore()
    tr = trader(dict(po.BASE, close_on_opposite=True), store)
    await po.tick(tr, df, 69)
    opened = len(store.trades)
    store.paused = True
    await po.tick(tr, df, 71)
    check('P2: pausado con posición y regla de señal opuesta: la cierra pero NO reversa',
          opened == 1 and len(store.trades) == 1 and store.trades[0]['status'] == 'closed',
          [(t['side'], t['status']) for t in store.trades])
    # P3
    store = PStore()
    await po.tick(trader(dict(po.BASE), store), df, 69)
    check('P3: sin pausa: abre igual que siempre', len(store.trades) == 1 and store.trades[0]['status'] == 'open')
    # P4
    import api.v1.real_trading as rt_api
    import trading.real_trader as rt
    src = inspect.getsource(rt) + inspect.getsource(rt_api)
    check('P4: la pausa es solo de Paper: Real no la lee', 'is_paper_paused' not in src and 'paper_paused_at' not in src)
    # P5
    from trading.risk_manager import RiskManager
    s = PStore(paused=True)
    ok_on = await RiskManager(PPool(s)).is_paper_paused() if hasattr(RiskManager, 'is_paper_paused') else None
    s.paused = False
    ok_off = await RiskManager(PPool(s)).is_paper_paused() if hasattr(RiskManager, 'is_paper_paused') else None
    check('P5: RiskManager.is_paper_paused lee la clave paper_paused_at', ok_on is True and ok_off is False, (ok_on, ok_off))

    print('\nRESULTADO:', 'TODO OK' if fails == 0 else f'{fails} FALLA(N)')
    return 1 if fails else 0


if __name__ == '__main__':
    sys.exit(asyncio.run(main()))
