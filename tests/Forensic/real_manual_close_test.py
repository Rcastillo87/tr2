"""
p160 (D-95): cierre manual de una operación Real desde /trading (motor).
M1 operación 'open' de la cuenta: se audita el pedido (con el usuario), se cierra con close_trade('manual_close') y el
   turno de la cuenta se suelta al terminar
M2 operación que ya no está 'open' (pending_close, closed...): 409, no se envía nada
M3 operación de otra cuenta o inexistente: 404
M4 cuenta ocupada (tick, circuit breaker o conciliación con el turno): 409 tras la espera, sin enviar nada
M5 doble clic: mientras el primer cierre corre, el segundo pedido no envía otra orden
M6 si close_trade falla de forma inesperada: queda auditado y el turno se suelta (el monitor resuelve el pending_close)
M7 el endpoint exige la clave interna y está registrado; usa close_trade (sin órdenes propias)
Sin DB ni Bybit reales. Uso: cd python-engine && venv/bin/python ../tests/Forensic/real_manual_close_test.py
"""
import asyncio
import inspect
import logging
import os
import sys

sys.path.insert(0, os.getcwd())   # python-engine/
logging.disable(logging.CRITICAL)

import api.v1.real_trading as api  # noqa: E402
from fastapi import HTTPException  # noqa: E402

fails = 0


def check(name, ok, detail=''):
    global fails
    fails += 0 if ok else 1
    print(('PASS ' if ok else 'FAIL ') + name + (f'  -> {detail}' if detail != '' else ''))


class Pool:
    def __init__(self, rows):
        self.rows = rows   # {(trade_id, account_id): row}
        self.sql = []

    def acquire(self):
        pool = self

        class _C:
            async def __aenter__(self_):
                class _Conn:
                    async def fetchrow(self, sql, trade_id, account_id):
                        pool.sql.append(sql)
                        # como la base: sin el filtro de cuenta, la operación se encuentra por su id en cualquier cuenta
                        if 'broker_account_id = $2' not in sql:
                            return next((r for (tid, _), r in pool.rows.items() if tid == trade_id), None)
                        return pool.rows.get((trade_id, account_id))
                return _Conn()

            async def __aexit__(self_, *e):
                return False
        return _C()


class Trader:
    def __init__(self, rows, close_delay=0.0, fail=False):
        self.pool = Pool(rows)
        self.audit, self.closes = [], []
        self.close_delay, self.fail = close_delay, fail

    async def log_audit(self, trade_id, action, data):
        self.audit.append((trade_id, action, data))

    async def close_trade(self, trade, reason, client, account_id):
        self.closes.append((trade['id'], reason, account_id))
        await asyncio.sleep(self.close_delay)
        if self.fail:
            raise RuntimeError('Bybit se cayó')
        return True


def row(tid, status='open', symbol='LINKUSDT'):
    return {'id': tid, 'status': status, 'symbol': symbol, 'side': 'long', 'size': 10.0, 'entry_price': 22.4}


async def refused(coro):
    try:
        await coro
        return None
    except api.ManualCloseRefused as e:
        return e.status


async def main():
    api._account_locks.clear()

    # M1
    t = Trader({(1, 11): row(1)})
    task = await api.start_manual_close(t, 11, 1, 7, client='cli')
    await task
    check('M1 open: audita el pedido con el usuario, cierra con close_trade(manual_close) y suelta el turno',
          t.closes == [(1, 'manual_close', 11)] and t.audit[0] == (1, 'manual_close_requested', {'user_id': 7})
          and t.audit[-1] == (1, 'manual_close_result', {'user_id': 7, 'closed': True}) and not api._account_locks[11].locked(), (t.closes, t.audit))

    # M2
    for st in ('pending_close', 'pending_open', 'orphaned', 'closed'):
        t = Trader({(2, 11): row(2, st)})
        code = await refused(api.start_manual_close(t, 11, 2, 7, client='cli'))
        if not (code == 409 and t.closes == [] and t.audit == [] and not api._account_locks[11].locked()):
            check(f'M2 estado {st}: 409 sin orden', False, (code, t.closes)); break
    else:
        check('M2 ya no está open (pending_close/pending_open/orphaned/closed): 409, no se envía nada', True)

    # M3
    t = Trader({(3, 99): row(3)})
    code = await refused(api.start_manual_close(t, 11, 3, 7, client='cli'))
    check('M3 de otra cuenta o inexistente: 404 sin orden', code == 404 and t.closes == [] and not api._account_locks[11].locked(), code)

    # M4
    lock = api._account_locks.setdefault(12, asyncio.Lock())
    await lock.acquire()
    t = Trader({(4, 12): row(4)})
    code = await refused(api.start_manual_close(t, 12, 4, 7, client='cli', wait=0.05))
    lock.release()
    check('M4 cuenta ocupada: 409 tras la espera, sin orden', code == 409 and t.closes == [], code)

    # M5
    t = Trader({(5, 13): row(5)}, close_delay=0.2)
    first = await api.start_manual_close(t, 13, 5, 7, client='cli')
    code = await refused(api.start_manual_close(t, 13, 5, 7, client='cli', wait=0.05))
    await first
    check('M5 doble clic: el segundo pedido no envía otra orden', code == 409 and len(t.closes) == 1, (code, t.closes))

    # M6
    t = Trader({(6, 14): row(6)}, fail=True)
    task = await api.start_manual_close(t, 14, 6, 7, client='cli')
    await task
    last = t.audit[-1]
    check('M6 falla inesperada: auditada y turno suelto', last[1] == 'manual_close_result' and last[2]['closed'] is False
          and 'Bybit se cayó' in last[2]['error'] and not api._account_locks[14].locked(), last)

    # M7
    req = api.ManualCloseRequest(account=api.AccountRef(id=1, broker='bybit', account_type='demo', api_key='k', api_secret='s'),
                                 trade_id=1, user_id=1)
    try:
        await api.manual_close_trade(req, x_internal_api_key='mala')
        unauthorized = False
    except HTTPException as e:
        unauthorized = e.status_code == 401
    paths = {getattr(r, 'path', None) for r in api.router.routes}
    src = inspect.getsource(api.start_manual_close)
    check('M7 exige la clave interna, está registrado y usa close_trade (sin órdenes propias)',
          unauthorized and '/real/close-trade' in paths and 'trader.close_trade(trade, MANUAL_CLOSE_REASON' in src
          and 'place_market_order' not in src and api.MANUAL_CLOSE_REASON == 'manual_close', (unauthorized, '/real/close-trade' in paths))

    print('\nRESULTADO:', 'TODO OK' if fails == 0 else f'{fails} FALLO(S)')
    sys.exit(1 if fails else 0)


if __name__ == '__main__':
    asyncio.run(main())
