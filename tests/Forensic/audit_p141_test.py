"""
p141 (auditoría de instrumentos, 05-dic): Real y backtest miden igual.
D-1 Real, trailing fijo (nativo de Bybit) + «trailing solo para el resto» con orden parcial en el TP:
    A1 al abrir NO se arma el trailing nativo (antes sí: Bybit lo movía desde la apertura; backtest y Paper esperan)
    A2 sin orden parcial (cierra todo en el TP) o sin «solo para el resto»: se arma al abrir, como siempre
    A3 monitor con la orden parcial esperando: no se arma ni se lee el trailing nativo
    A4 parcial lleno: se arma (sin activePrice si el TP ya pasó la activación) y queda registrado
    A5 ya armado: no se vuelve a armar · A6 Bybit no lo acepta: no se registra y el ciclo siguiente reintenta
S-1 Real, trailing ATR/escalonado del bot: usa la mecha de 1m de los últimos minutos, como backtest y Paper
    T1 con un pico de 1m el SL sale del pico (antes, del precio actual) · T2 si ese SL ya no protege, el del precio
    actual · T3 la ventana empieza en el parcial (trailing solo para el resto) y nunca antes de TRAIL_LOOKBACK
S-3 backtest: velas de 1m también en 15m/30m (antes solo desde 1h) · V1 15m carga 1m · V2 1m no se carga a sí mismo
D-2 búsqueda: guarda la caída flotante (ddf) junto a la de cierres (dd) · B1
Sin base de datos ni Bybit. Uso: cd python-engine && venv/bin/python ../tests/Forensic/audit_p141_test.py
Antes del parche: FALLAN A1, A3, A4, A6, T1, T3 (el resto no llega a correr), V1 y B1.
"""
import asyncio
import json
import os
import sys
from datetime import datetime, timedelta, timezone

sys.path.insert(0, os.getcwd())                                   # python-engine/
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))    # tests/Forensic/

import pandas as pd  # noqa: E402

import real_parity_test as rp   # noqa: E402  (pool y cliente simulados de Real)
import tp1_partial_live_test as tl  # noqa: E402  (cliente con orden parcial)
import trading.real_trader as rt_mod  # noqa: E402

fails = 0


def check(name, ok, detail=''):
    global fails
    fails += 0 if ok else 1
    print(('PASS ' if ok else 'FAIL ') + name + (f'  -> {detail}' if detail != '' else ''))


POS = {'size': '10', 'avgPrice': '100', 'liqPrice': '50', 'leverage': '1'}
FIX = dict(tl.RP, trailing_mode='fixed', trailing_distance_pct=1.0, trailing_activation_buffer_pct=0.5,
           trailing_after_tp1=True)   # parcial 50 % en el TP (4 %), trailing fijo 1 % solo para el resto


def armed(stops):
    return [st for st in stops if st[2].get('trailing_stop') is not None]


def audit_actions(s):
    raw = s.get('audit')
    raw = json.loads(raw) if isinstance(raw, str) else (raw or [])
    return [e.get('action') for e in raw if isinstance(e, dict)]


async def d1():
    # A1
    c = tl.PClient(position=dict(POS))
    ok, s = await tl.real_open(FIX, c)
    check('A1: trailing fijo + solo para el resto + orden parcial: al abrir NO se arma el trailing nativo',
          ok and c.limits and not armed(c.stops) and 'trailing_native_armed' not in tl.audits(s), (c.stops, c.limits))
    # A2
    c = tl.PClient(position=dict(POS))
    ok, s = await tl.real_open(dict(FIX, tp1_close_pct=100), c)
    a = armed(c.stops)
    check('A2a: sin orden parcial (cierra todo en el TP): se arma al abrir, como siempre',
          ok and a and a[0][2]['active_price'] is not None, c.stops)
    c = tl.PClient(position=dict(POS))
    ok, s = await tl.real_open(dict(FIX, trailing_after_tp1=False), c)
    check('A2b: con parcial pero sin «solo para el resto»: se arma al abrir, como siempre', ok and armed(c.stops), c.stops)

    # A3
    class NClient(tl.PClient):
        reads = 0

        async def get_native_trailing_level(self, symbol):
            NClient.reads += 1
            return 99.5
    c = NClient(position={'size': '10', 'avgPrice': '100', 'stopLoss': '99', 'takeProfit': '0'},
                tp1_order={'orderStatus': 'New', 'cumExecQty': '0'})
    out, s = await rp.monitor(tl.ptrade(config_snapshot=dict(FIX)), c, 101.0, extremes={'hi': 101.0, 'lo': 99.8})
    check('A3: orden parcial esperando: no se arma ni se lee el trailing nativo',
          not armed(c.stops) and NClient.reads == 0 and 'trailing_native_armed' not in audit_actions(s), (c.stops, NClient.reads))
    # A4
    c = tl.PClient(position={'size': '5', 'avgPrice': '100', 'stopLoss': '99', 'takeProfit': '0'},
                   tp1_order={'orderStatus': 'Filled', 'cumExecQty': '5', 'avgPrice': '104', 'orderId': 'TP1',
                              'updatedTime': '1764500000000'})
    t = tl.ptrade(config_snapshot=dict(FIX))
    out, s = await rp.monitor(t, c, 104.5, extremes={'hi': 104.6, 'lo': 99.8})
    a = armed(c.stops)
    check('A4: parcial lleno: se arma el trailing del resto (1 % de la entrada, sin activePrice: el TP ya pasó la activación)',
          a and abs(a[0][2]['trailing_stop'] - 1.0) < 1e-9 and a[0][2]['active_price'] is None and a[0][1] == 0
          and a[0][0] == 100.0 and 'trailing_native_armed' in audit_actions(s), (c.stops, audit_actions(s)))
    # A5
    prev = [{'action': 'trailing_native_armed', 'data': {}}]
    c = tl.PClient(position={'size': '5', 'avgPrice': '100', 'stopLoss': '100', 'takeProfit': '0'})
    out, s = await rp.monitor(tl.ptrade(config_snapshot=dict(FIX), tp1_partial_size=5.0, tp1_partial_price=104.0,
                                        sl=100.0, be_activated=True), c, 104.2, audit=prev, extremes={'hi': 104.6, 'lo': 99.8})
    check('A5: ya armado: no se vuelve a armar', not armed(c.stops), c.stops)

    # A6
    class FailClient(tl.PClient):
        async def set_trading_stop(self, symbol, sl, tp=None, **k):
            self.stops.append((sl, tp, k))
            return k.get('trailing_stop') is None
    c = FailClient(position={'size': '5', 'avgPrice': '100', 'stopLoss': '100', 'takeProfit': '0'})
    t = tl.ptrade(config_snapshot=dict(FIX), tp1_partial_size=5.0, tp1_partial_price=104.0, sl=100.0, be_activated=True)
    out, s = await rp.monitor(t, c, 104.2, extremes={'hi': 104.6, 'lo': 99.8})
    tried1 = len(armed(c.stops))
    c2 = tl.PClient(position={'size': '5', 'avgPrice': '100', 'stopLoss': '100', 'takeProfit': '0'})
    out, s2 = await rp.monitor(t, c2, 104.2, audit=s.get('audit'), extremes={'hi': 104.6, 'lo': 99.8})
    check('A6: Bybit no lo acepta: no se registra y el ciclo siguiente lo reintenta (y lo arma)',
          tried1 == 1 and 'trailing_native_armed' not in audit_actions(s) and armed(c2.stops)
          and 'trailing_native_armed' in audit_actions(s2), (c.stops, c2.stops))


ATR = dict(rp.P, trailing_mode='atr', trailing_atr_mult=1.0)   # ATR de rp.bars() = 1,0 → SL = precio − 1


async def s1():
    # T1
    c = rp.FakeClient(position=rp.position())
    await rp.monitor(rp.trade(ATR), c, 103.5, df=rp.bars(), extremes={'hi': 104.0, 'lo': 99.8})
    sls = [st[0] for st in c.stops]
    check('T1: pico de 1m a 104 con precio actual 103,5: el SL sale del pico (≈103), no del precio actual (≈102,5)',
          sls and abs(max(sls) - 103.0) < 0.05, sls)
    # T2
    c = rp.FakeClient(position=rp.position())
    await rp.monitor(rp.trade(ATR), c, 102.5, df=rp.bars(), extremes={'hi': 104.0, 'lo': 99.8})
    sls = [st[0] for st in c.stops]
    check('T2: si el SL del pico (≈103) ya no protege (precio 102,5): el del precio actual (≈101,5)',
          sls and abs(max(sls) - 101.5) < 0.05 and max(sls) < 102.5, sls)
    # T3
    seen = []
    orig = rt_mod.RealTrader._minute_extremes_since

    async def spy(self, trade, since):
        seen.append(since)
        return await orig(self, trade, since)
    rt_mod.RealTrader._minute_extremes_since = spy
    try:
        pt = datetime.now(timezone.utc) - timedelta(minutes=1)
        t = dict(tl.ptrade(config_snapshot=dict(ATR, tp1_close_pct=50, trailing_after_tp1=True), tp1_partial_size=0.5,
                           tp1_partial_price=104.0, sl=100.0, be_activated=True),
                 tp1_partial_time=pt.replace(tzinfo=None))
        await rp.monitor(t, tl.PClient(position={'size': '0.5', 'avgPrice': '100', 'stopLoss': '100', 'takeProfit': '0'}),
                         104.5, df=rp.bars(), extremes={'hi': 105.0, 'lo': 99.8})
        t2 = rp.trade(ATR, hours_ago=5)
        seen_before = len(seen)
        await rp.monitor(t2, rp.FakeClient(position=rp.position()), 103.0, df=rp.bars(), extremes={'hi': 104.0, 'lo': 99.8})
    finally:
        rt_mod.RealTrader._minute_extremes_since = orig
    now = datetime.now(timezone.utc)
    w1 = seen[:seen_before]
    w2 = seen[seen_before:]
    check('T3a: trailing solo para el resto: la ventana empieza en el parcial',
          any(abs((w.replace(tzinfo=timezone.utc) if w.tzinfo is None else w) - pt) < timedelta(seconds=1) for w in w1), w1)
    check('T3b: sin parcial: la ventana es la de los últimos minutos (no desde la entrada de hace 5 h)',
          any(now - rt_mod.TRAIL_LOOKBACK - timedelta(seconds=5) <= w <= now - rt_mod.TRAIL_LOOKBACK + timedelta(seconds=5)
              for w in w2 if w.tzinfo), w2)


async def s3():
    import api.v1.backtest as api
    from collectors.broker_resolver import SourceCoverage
    T0 = datetime(2026, 3, 2, tzinfo=timezone.utc)
    loads = []

    def frame(iv, n):
        step = pd.Timedelta(minutes={'1': 1, '15': 15, '30': 30}[iv])
        return pd.DataFrame({'time': pd.to_datetime([T0 + step * k for k in range(n)], utc=True), 'open': 100.0,
                             'high': 101.0, 'low': 99.0, 'close': 100.0, 'volume': 1.0})

    async def _resolve(pool, symbol, interval, start, end):
        return SourceCoverage('bybit', symbol, interval, T0, T0 + timedelta(days=30), T0, T0 + timedelta(days=30), 10**6)

    async def _load(pool, symbol, interval, broker, a, b):
        loads.append(interval)
        return frame(interval, 2000 if interval == '1' else 100)

    async def _funding(*a, **k):
        raise ValueError('sin funding (prueba)')
    saved = api.resolve_backtest_source, api.load_ohlcv, api.load_funding
    api.resolve_backtest_source, api.load_ohlcv, api.load_funding = _resolve, _load, _funding
    try:
        d15 = await api.load_backtest_data(None, 'BTCUSDT', '15', T0, T0 + timedelta(days=1), macro=False)
        l15 = list(loads)
        loads.clear()
        d1 = await api.load_backtest_data(None, 'BTCUSDT', '1', T0, T0 + timedelta(days=1), macro=False)
        l1 = list(loads)
    finally:
        api.resolve_backtest_source, api.load_ohlcv, api.load_funding = saved
    check('V1: 15m carga las velas de 1m (antes solo desde 1h: break-even y trailing con la vela completa)',
          d15.minute_df is not None and '1' in l15, l15)
    check('V2: la temporalidad de 1m no se carga a sí misma como sub-velas', d1.minute_df is None and l1 == ['1'], l1)


def d2():
    import cli.param_search as ps
    src = open(ps.__file__, encoding='utf-8').read()
    check("B1: la búsqueda guarda la caída flotante (ddf, max_drawdown_floating_pct) junto a la de cierres",
          "ddf=finite(m.get('max_drawdown_floating_pct'" in src)


async def main():
    await d1()
    await s1()
    await s3()
    d2()
    print('RESULTADO: ' + ('TODO OK' if fails == 0 else f'{fails} FALLA(N)'))
    return 1 if fails else 0


if __name__ == '__main__':
    sys.exit(asyncio.run(main()))
