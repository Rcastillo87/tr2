"""
D-76 (dueño, 30-nov): Real no abre una señal vencida. SOL 24-nov: Real abrió casi 4 h después de la señal, con el precio
ya camino al TP, y perdió donde Paper ganó.
A. stale_signal_reason (puro): más de 10 min después del cierre de la vela = vencida; el precio ya recorrió más del 25 %
   del camino al TP = vencida (long y short); en contra sí abre (decisión del dueño); sin TP no mira el precio.
B. check_new_signals (pool y cliente simulados, reloj fijo): a los 2 min abre; a los 30 min no abre y lo dice; con el
   precio pasado del 25 % no abre; en contra abre; la reversa por señal opuesta tampoco abre vencida.
Uso: cd python-engine && venv/bin/python ../tests/Forensic/signal_freshness_test.py
"""
import asyncio
import os
import sys
from datetime import datetime, timedelta, timezone

sys.path.insert(0, os.getcwd())                                   # python-engine/
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))    # tests/Forensic/

import real_parity_test as rp  # noqa: E402  (pool y cliente simulados)
import trading.real_trader as rt_mod  # noqa: E402
from trading.real_trader import RealTrader, stale_signal_reason as S  # noqa: E402

fails = 0


def check(name, ok, detail=''):
    global fails
    fails += 0 if ok else 1
    print(('PASS ' if ok else 'FAIL ') + name + (f'  -> {detail}' if detail != '' else ''))


T = datetime(2026, 11, 24, 12, 0)
check('A1: 2 min después del cierre, precio igual: abre', S(T, T + timedelta(minutes=2), 100, 100, 'short', 4.0) is None)
check('A2: 10 min justos abre; 11 min no (y lo dice)', S(T, T + timedelta(minutes=10), 100, 100, 'long', 4.0) is None
      and 'señal vencida: 11 min' in (S(T, T + timedelta(minutes=11), 100, 100, 'long', 4.0) or ''))
check('A3: SOL 24-nov (4 h tarde): vencida', 'señal vencida' in (S(T, T + timedelta(hours=3, minutes=59), 70.78, 69.06, 'short', 2.7) or ''))
check('A4: short, el precio ya recorrió más del 25 % hacia el TP (TP 4 %: 1,0 de 4,0): 25 % justo abre, más no',
      S(T, T + timedelta(minutes=1), 100, 99.0, 'short', 4.0) is None
      and 'del camino al TP' in (S(T, T + timedelta(minutes=1), 100, 98.9, 'short', 4.0) or ''))
check('A5: long, ejemplo del dueño (señal 5, TP 10 → +100 %; precio 8 = 60 % del camino): no abre',
      '60 % del camino' in (S(T, T + timedelta(minutes=1), 5.0, 8.0, 'long', 100.0) or ''), S(T, T + timedelta(minutes=1), 5.0, 8.0, 'long', 100.0))
check('A6: en contra sí abre (precio 3 con señal 5, long)', S(T, T + timedelta(minutes=1), 5.0, 3.0, 'long', 100.0) is None
      and S(T, T + timedelta(minutes=1), 100, 103.0, 'short', 4.0) is None)
check('A7: sin TP no mira el precio', S(T, T + timedelta(minutes=1), 100, 120, 'long', None) is None)


# ── B. check_new_signals con reloj fijo ──
def code(signal):
    return f"class T(BaseStrategy):\n    def generate_signals(self, df):\n        df['signal'] = {signal}\n        return df\n"


bars = rp.bars()                       # H1 planas a 100, hasta la hora actual (la última en formación)
last_close = bars['time'].iloc[-1].to_pydatetime().replace(tzinfo=None)   # cierre de la última vela cerrada


class Clock(datetime):
    at = None

    @classmethod
    def now(cls, tz=None):
        return cls.at.replace(tzinfo=timezone.utc) if tz else cls.at


async def case(minutes, price, open_row=None, extra=None):
    Clock.at = last_close + timedelta(minutes=minutes)
    old = rt_mod.datetime
    rt_mod.datetime = Clock
    try:
        strat = rt_mod.build_strategy({**rp.P, 'strategy_code': code(-1), 'symbol': 'ETHUSDT', 'interval': '60', **(extra or {})})
        tr = RealTrader(rp.FakePool({'exec': []}))
        opened = []

        async def _row(*a, **k):
            return open_row

        async def _false(*a, **k):
            return False

        async def _no(*a, **k):
            return None

        async def _bars(symbol, interval, broker=None):
            return bars.copy()

        async def _open(sub, strategy, side, *a, **k):
            opened.append(side)
            return True

        async def _close(*a, **k):
            return True
        tr.get_open_trade_for_subscription, tr.has_open_trade = _row, _false
        tr.get_bars, tr.open_trade, tr.entry_limit_reason, tr.close_trade = _bars, _open, _no, _close
        client = rp.FakeClient(price=price)
        sub = {'symbol': 'ETHUSDT', 'interval': '60', 'broker_account_id': 7, 'subscription_id': 1, 'strategy': 'T'}
        msg = await tr.check_new_signals(sub, strat, client)
        return msg, opened
    finally:
        rt_mod.datetime = old


async def main():
    msg, opened = await case(2, 100.0)
    check('B1: a los 2 min del cierre abre el short', opened == ['short'], (msg, opened))
    msg, opened = await case(30, 100.0)
    check('B2: a los 30 min no abre y lo dice', opened == [] and 'señal vencida: 30 min' in msg, (msg, opened))
    msg, opened = await case(2, 98.5)   # rp.P: TP 4 % -> 25 % = 1,0
    check('B3: el precio ya bajó 1,5 (37 % del camino al TP del short): no abre', opened == [] and 'del camino al TP' in msg, (msg, opened))
    msg, opened = await case(2, 101.0)
    check('B4: el precio subió (en contra del short): abre', opened == ['short'], (msg, opened))
    long_row = {'id': 9, 'side': 'long', 'entry_time': last_close - timedelta(hours=3), 'symbol': 'ETHUSDT', 'size': 1.0,
                'config_snapshot': {**rp.P, 'close_on_opposite': True}}
    msg, opened = await case(30, 100.0, open_row=long_row, extra={'close_on_opposite': True})
    check('B5: reversa por señal opuesta a los 30 min: cierra pero no abre la reversa', opened == [] and 'sin reversa' in msg
          and 'señal vencida' in msg, (msg, opened))

asyncio.run(main())
print('RESULTADO: ' + ('TODO OK' if fails == 0 else f'{fails} FALLA(N)'))
sys.exit(1 if fails else 0)
