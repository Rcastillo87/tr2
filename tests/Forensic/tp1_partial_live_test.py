"""
D-73 (p129): cierre parcial en el TP en Paper y Real, con la misma regla que el backtest (p128).
Paper  P1 al tocar el TP cierra la mitad, SL del resto a la entrada; el resto sale en break-even: UN trade, salida
          promedio y PnL sumado · P2 sin el parámetro, como siempre · P3 parcial sin salida: queda guardado con el SL
          movido · P4 ciclo siguiente: el cierre suma lo guardado · P5 trailing_after_tp1: sin trailing antes del parcial
Real   O1 apertura: TP de Bybit vacío (0) y orden límite «solo reducir» por la mitad al precio del TP; se guarda
          · O2 sin el parámetro: TP de siempre · O3 orden rechazada: vuelve el TP de siempre · O4 no se puede partir
          al lote: TP de siempre y queda registrado
       M1 orden ejecutada: guarda la parte y sube el SL del resto a la entrada con TP 0 · M2 orden esperando: el TP 0
          de Bybit no es «desalineado» · M3 orden cancelada sin ejecutar: vuelve el TP de siempre · M4 trailing_after_tp1
       C1 cerrada por Bybit: suma todos los tramos desde la apertura y cancela la orden que espera · C2 cierre del
          bot: cancela la orden ANTES de cerrar y suma los tramos · L1 libro de ejecuciones: con orden parcial toma
          todas las órdenes del closed-pnl
Sin base de datos ni Bybit: pool y cliente simulados. Uso: cd python-engine && venv/bin/python ../tests/Forensic/tp1_partial_live_test.py
Antes del parche: FALLAN (el TP cierra todo en Paper y Real).
"""
import asyncio
import json
import os
import sys
from datetime import timedelta

sys.path.insert(0, os.getcwd())                                   # python-engine/
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))    # tests/Forensic/

import paper_parity_test as pp  # noqa: E402  (pool en memoria de Paper)
import real_parity_test as rp   # noqa: E402  (pool y cliente simulados de Real; anula las esperas)
import trading.execution_ledger as led  # noqa: E402
import trading.real_trader as rt_mod  # noqa: E402
from trading.paper_trader import PaperTrader  # noqa: E402
from trading.real_trader import RealTrader, partial_plan  # noqa: E402

fails = 0


def check(name, ok, detail=''):
    global fails
    fails += 0 if ok else 1
    print(('PASS ' if ok else 'FAIL ') + name + (f'  -> {detail}' if detail != '' else ''))


# ─────────────────────────────── Paper ───────────────────────────────
PP = dict(pp.P, tp1_close_pct=50)
M = lambda mins_ago, **k: pp.minute(pp.NOW - timedelta(minutes=mins_ago), **k)  # noqa: E731


async def paper(params, minutes, trade=None):
    store = {'minutes': minutes, 'trade': trade or pp.trade(params), 'exec': []}
    await PaperTrader(pp.FakePool(store), {}, {}).monitor_open_trades()
    closes = [a for sql, a in store['exec'] if "status = 'closed'" in sql]
    parts = [a for sql, a in store['exec'] if 'tp1_partial_size = $1' in sql]
    mon = [a for sql, a in store['exec'] if 'last_monitored_at = $6' in sql]
    return closes, parts, mon, store


async def part_paper():
    # TP 102 (2 %) tocado a los 50 min; a los 30 min vuelve bajo la entrada (100)
    mins = [M(50, high=102.1), M(30, low=99.9)]
    closes, parts, _, _ = await paper(PP, mins)
    c = closes[0] if closes else ()
    check('P1: parcial guardado (0,5 al TP 102) con el SL del resto en la entrada',
          parts and parts[0][0] == 0.5 and abs(parts[0][1] - 102) < 1e-9 and parts[0][7] == 100.0, parts)
    check('P1: el resto sale en break-even: un trade, salida promedio 101 y PnL 1 (0,5 × 2 + 0,5 × 0)',
          len(closes) == 1 and c[3] == 'break_even' and abs(c[0] - 101) < 1e-9 and abs(c[1] - 1.0) < 1e-9, c)

    closes, parts, _, _ = await paper(pp.P, mins)
    c = closes[0] if closes else ()
    check('P2: sin el parámetro, como siempre: todo en el TP (PnL 2)', not parts and c and c[3] == 'take_profit_1'
          and abs(c[1] - 2.0) < 1e-9, (parts, c))

    closes, parts, mon, _ = await paper(PP, [M(50, high=102.1)])
    check('P3: parcial sin salida del resto: sigue abierta con SL 100 y break-even', not closes and parts
          and mon and mon[0][0] == 100.0 and mon[0][1] is True, (closes, mon[:1]))

    # SL del resto en 99 (para que los minutos planos en 100 no lo cierren antes): 103 ya no es TP; sale en 99
    t = dict(pp.trade(PP), sl=99.0, be_activated=True, tp1_partial_size=0.5, tp1_partial_price=102.0,
             tp1_partial_net=1.0, tp1_partial_commission=0.0, tp1_partial_funding=0.0)
    closes, parts, _, _ = await paper(PP, [M(40, high=103.0, low=100.5), M(20, low=98.9)], trade=t)
    c = closes[0] if closes else ()
    check('P4: ciclo siguiente: sin TP para el resto (103 no cierra) y el cierre suma la parte guardada (1 - 0,5)',
          not parts and c and abs(c[1] - 0.5) < 1e-9 and abs(c[0] - 100.5) < 1e-9, (parts, c))

    trail = dict(PP, trailing_mode='fixed', trailing_distance_pct=1.0)
    mins = [M(50, high=101.5), M(40, low=100.3)]
    closes, _, _, _ = await paper(trail, mins)
    gated, _, _, _ = await paper(dict(trail, trailing_after_tp1=True), mins)
    check('P5: sin interruptor el trailing (1 %) sale en 100,5 antes del TP; con trailing_after_tp1 no se mueve',
          closes and closes[0][3] == 'trailing_stop' and not any(g[3] == 'trailing_stop' for g in gated), (closes, gated))


# ─────────────────────────────── Real ───────────────────────────────
SUB = {'symbol': 'BTCUSDT', 'interval': '60', 'broker_account_id': 7, 'user_id': 1, 'subscription_id': 1,
       'paper_strategy_config_id': 9, 'strategy': 'T', 'broker': 'bybit'}
RP = dict(rp.P, tp1_close_pct=50)


class PClient(rp.FakeClient):
    new_order_link_id = staticmethod(rt_mod.BybitClient.new_order_link_id)

    def __init__(self, limit_ok=True, tp1_order=None, lot=(0.001, 0.001), **kw):
        super().__init__(**kw)
        self.limit_ok, self.tp1_order, self.lot = limit_ok, tp1_order, lot
        self.limits, self.cancels, self.calls = [], [], []

    async def place_tp_limit(self, symbol, side, qty, price, link_id):
        self.limits.append((side, qty, price, link_id))
        self.calls.append('limit')
        if not self.limit_ok:
            self.last_order_error = 'rechazada (code 1)'
            return None
        return {'orderId': 'TP1', 'orderLinkId': link_id}

    async def cancel_order(self, symbol, order_id=None, link_id=None):
        self.cancels.append((order_id, link_id))
        self.calls.append('cancel')
        return True

    async def place_market_order(self, symbol, side, qty, sl=None, tp=None, **k):
        self.calls.append('market')
        return await super().place_market_order(symbol, side, qty, sl, tp, **k)

    async def get_order(self, symbol, order_id=None, link_id=None):
        if self.tp1_order is not None and (order_id == 'TP1' or link_id == 'tr2-tp1'):
            return self.tp1_order
        return await super().get_order(symbol, order_id, link_id)

    async def get_lot_size(self, symbol):
        return self.lot

    async def get_closed_pnl_history(self, symbol, entry, since, limit=20, **k):
        self.since = since
        return self.history


def opened_row(s):
    return next((a for sql, a in s['exec'] if "SET status = 'open'" in sql), None)


def audits(s):
    raw = s.get('audit')
    raw = json.loads(raw) if isinstance(raw, str) else (raw or [])
    return [e.get('action') for e in raw]


async def real_open(params, client):
    s = {'exec': []}
    strat = rt_mod.build_strategy({**params, 'symbol': 'BTCUSDT', 'interval': '60'})
    ok = await RealTrader(rp.FakePool(s)).open_trade(dict(SUB, config_params=dict(params)), strat, 'long', 100.0,
                                                     'RANGING', client)
    return ok, s


def ptrade(**kw):
    t = dict(rp.trade(RP), tp1_order_id='TP1', tp1_order_link_id='tr2-tp1', tp1_partial_size=None,
             tp1_partial_price=None, tp1_partial_time=None, size=10.0)
    t.update(kw)
    return t


async def part_real():
    # O1
    c = PClient(position={'size': '10', 'avgPrice': '100', 'liqPrice': '50', 'leverage': '1'})
    ok, s = await real_open(RP, c)
    row = opened_row(s)
    check('O1: TP de Bybit vacío (0) y orden límite «solo reducir» Sell por la mitad al precio del TP',
          ok and c.stops and c.stops[0][1] == 0 and len(c.limits) == 1 and c.limits[0][0] == 'Sell'
          and c.limits[0][1] == round(c.orders[0][1] / 2, 3) and abs(c.limits[0][2] - row[4]) < 1e-6, (c.stops, c.limits))
    check('O1: la fila guarda la orden del TP (id y orderLinkId) y el apalancamiento sigue último',
          row and row[7] == 'TP1' and row[8] == c.limits[0][3] and row[-1] == 1.0, row)
    # O2
    c = PClient(position={'size': '10', 'avgPrice': '100', 'liqPrice': '50', 'leverage': '1'})
    ok, s = await real_open(rp.P, c)
    check('O2: sin el parámetro: TP de siempre y sin orden límite', ok and c.stops[0][1] and c.stops[0][1] > 0
          and not c.limits and opened_row(s)[8] is None, c.stops)
    # O3
    c = PClient(limit_ok=False, position={'size': '10', 'avgPrice': '100', 'liqPrice': '50', 'leverage': '1'})
    ok, s = await real_open(RP, c)
    check('O3: orden rechazada: vuelve el TP de siempre (todo) y se registra',
          ok and [st[1] for st in c.stops][:2] == [0, opened_row(s)[4]] and opened_row(s)[8] is None
          and 'tp1_partial_failed' in audits(s), (c.stops, audits(s)))
    # O4
    check('O4a: partial_plan: mitad al paso; None si la parte o el resto quedan bajo el mínimo',
          partial_plan(10, 0.5, 0.001, 0.001) == 5 and partial_plan(0.003, 0.5, 0.001, 0.001) == 0.001
          and partial_plan(1, 0.5, 1, 1) is None and partial_plan(10, None, 1, 1) is None
          and partial_plan(2.5, 0.7, 1.5, 0.5) is None)   # parte 1,5 válida pero el resto (1) bajo el mínimo
    c = PClient(lot=(10.0, 10.0), position={'size': '10', 'avgPrice': '100', 'liqPrice': '50', 'leverage': '1'})
    ok, s = await real_open(RP, c)
    check('O4b: no se puede partir al lote: TP de siempre y queda registrado', ok and not c.limits
          and c.stops[0][1] > 0 and 'tp1_partial_skipped' in audits(s), (c.limits, audits(s)))

    # M1
    pos = {'size': '5', 'avgPrice': '100', 'stopLoss': '99', 'takeProfit': '0'}
    c = PClient(position=pos, tp1_order={'orderStatus': 'Filled', 'cumExecQty': '5', 'avgPrice': '104',
                                         'orderId': 'TP1', 'updatedTime': '1764500000000'})
    t = ptrade()
    out, s = await rp.monitor(t, c, 104.5)
    upd = [a for sql, a in s['exec'] if 'tp1_partial_size = $1' in sql]
    check('M1: orden ejecutada: guarda la parte (5 @ 104) y sube el SL del resto a la entrada con TP 0',
          upd and upd[0][0] == 5 and upd[0][1] == 104 and (100.0, 0, {}) in c.stops and t.get('be_activated'),
          (upd, c.stops))
    # M2
    c = PClient(position={'size': '10', 'avgPrice': '100', 'stopLoss': '99', 'takeProfit': '0'},
                tp1_order={'orderStatus': 'New', 'cumExecQty': '0'})
    out, s = await rp.monitor(ptrade(), c, 101.0)
    check('M2: orden esperando: TP 0 en Bybit no es desalineado (no se toca el SL/TP)', not c.stops, c.stops)
    c = PClient(position={'size': '10', 'avgPrice': '100', 'stopLoss': '99', 'takeProfit': '104'},
                tp1_order={'orderStatus': 'New', 'cumExecQty': '0'})
    await rp.monitor(ptrade(), c, 101.0)
    check('M2b: si Bybit tiene un TP «cerrar todo», se alinea a 0', c.stops == [(99.0, 0, {})], c.stops)
    # M3
    c = PClient(position={'size': '10', 'avgPrice': '100', 'stopLoss': '99', 'takeProfit': '0'},
                tp1_order={'orderStatus': 'Cancelled', 'cumExecQty': '0'})
    t = ptrade()
    out, s = await rp.monitor(t, c, 101.0)
    nulls = [sql for sql, a in s['exec'] if 'tp1_order_link_id = NULL' in sql]
    check('M3: cancelada sin ejecutar: vuelve el TP de siempre y la operación sigue como cualquier otra',
          c.stops and c.stops[0] == (99.0, 104.0, {}) and nulls and 'tp1_partial_lost' in audits(s)
          and t['tp1_order_link_id'] is None, (c.stops, audits(s)))
    # M4
    atr_p = dict(RP, trailing_mode='atr', trailing_atr_mult=0.5, trailing_after_tp1=True)
    c = PClient(position={'size': '10', 'avgPrice': '100', 'stopLoss': '99', 'takeProfit': '0'},
                tp1_order={'orderStatus': 'New', 'cumExecQty': '0'})
    await rp.monitor(ptrade(config_snapshot=dict(atr_p)), c, 103.0, df=rp.bars())
    gated = list(c.stops)
    c = PClient(position={'size': '5', 'avgPrice': '100', 'stopLoss': '100', 'takeProfit': '0'})
    await rp.monitor(ptrade(config_snapshot=dict(atr_p), tp1_partial_size=5.0, tp1_partial_price=104.0, sl=100.0,
                            be_activated=True), c, 106.0, df=rp.bars())
    check('M4: trailing_after_tp1: antes del parcial el trailing no se mueve (solo el break-even); después sí (SL > entrada, TP 0)',
          all(st[0] <= 100.0 for st in gated) and c.stops and c.stops[-1][0] > 100.0 and c.stops[-1][1] == 0, (gated, c.stops))

    # C1
    hist = [{'closedSize': '5', 'cumExitValue': '520', 'closedPnl': '19.7', 'createdTime': '1', 'orderId': 'TP1',
             'avgEntryPrice': '100'},
            {'closedSize': '5', 'cumExitValue': '500', 'closedPnl': '-0.3', 'createdTime': '2', 'orderId': 'C9',
             'avgEntryPrice': '100'}]
    c = PClient(position=None, history=hist)
    t = ptrade(tp1_partial_size=None)
    out, s = await rp.monitor(t, c, 100.0)
    cl = rp.closes(s)
    check('C1: cerrada por Bybit: suma los dos tramos (salida 102, neto 19,4) y cancela la orden que esperaba',
          cl and abs(cl[0][0] - 102) < 1e-9 and abs(cl[0][4] - 19.4) < 1e-9 and c.cancels
          and c.since <= rt_mod.epoch_ms(t['entry_time']), (cl, c.cancels))
    c = PClient(position=None, history=hist)
    t = ptrade()
    await RealTrader(rp.FakePool({'exec': []})).settle_exchange_close(t, c, 7, rt_mod.epoch_ms(t['entry_time']) + 3_600_000)
    check('C1b: aunque se pida desde más tarde, con orden parcial el closed-pnl se busca desde la apertura',
          c.since <= rt_mod.epoch_ms(t['entry_time']), c.since)
    # C2
    c = PClient(position={'size': '5', 'avgPrice': '100', 'stopLoss': '100', 'takeProfit': '0'}, history=hist)
    t = ptrade(tp1_partial_size=5.0, tp1_partial_price=104.0, hours_ago=10)
    ok = await RealTrader(rp.FakePool({'exec': []})).close_trade(t, 'time_exit', c, 7)
    c2 = PClient(position={'size': '10', 'avgPrice': '100', 'stopLoss': '99', 'takeProfit': '0'}, history=hist)
    s2 = {'exec': []}
    await RealTrader(rp.FakePool(s2)).close_trade(ptrade(), 'time_exit', c2, 7)
    fin = [a for sql, a in s2['exec'] if "status = 'closed'" in sql]
    check('C2: cierre del bot: la orden del TP que espera se cancela ANTES de la orden de cierre',
          c2.calls[:2] == ['cancel', 'market'], c2.calls)
    check('C2: con parcial ya ejecutado no se cancela nada y el cierre suma los tramos desde la apertura',
          ok and 'cancel' not in c.calls and fin and abs(fin[0][1] - 102) < 1e-9
          and c.since <= rt_mod.epoch_ms(t['entry_time']), (c.calls, fin, c.since))

    # L1
    class LClient:
        async def get_closed_pnl_history(self, *a, **k):
            return [dict(h, createdTime=str(rt_mod.epoch_ms(lt['exit_time']) - 1000)) for h in hist]
    lt = dict(ptrade(), exit_time=rp.trade()['entry_time'] + timedelta(minutes=30), close_order_id='C9')
    got = await led.close_orders(LClient(), lt)
    plain = await led.close_orders(LClient(), dict(lt, tp1_order_link_id=None))
    check('L1: libro de ejecuciones: con orden parcial, las dos órdenes del cierre; sin ella, la del bot',
          [g[0] for g in got] == ['TP1', 'C9'] and [g[0] for g in plain] == ['C9'], (got, plain))


async def main():
    await part_paper()
    await part_real()
    print('RESULTADO: ' + ('TODO OK' if fails == 0 else f'{fails} FALLA(N)'))
    return 1 if fails else 0


if __name__ == '__main__':
    sys.exit(asyncio.run(main()))
