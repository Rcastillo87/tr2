"""
Opción A de tendencias largas (dueño, 30-nov; SOLO backtest): cierre parcial en el TP.
tp1_close_pct < 100: al tocar el TP se cierra ese % de la posición, el SL pasa a la entrada (break-even) y el resto sigue
abierto sin TP, con el trailing de la estrategia. Todo queda en UN solo trade (una operación = un trade en las métricas)
con lo cerrado en el TP sumado. 100 (o sin el parámetro) = exactamente lo de siempre. Sin base de datos.
Uso: cd python-engine && venv/bin/python ../tests/Forensic/partial_tp_test.py
Antes del parche: FALLAN los casos con cierre parcial (el TP cerraba todo) y la validación del parámetro.
"""
import os
import sys
from datetime import datetime, timedelta, timezone

sys.path.insert(0, os.getcwd())  # python-engine/

import numpy as np  # noqa: E402
import pandas as pd  # noqa: E402
from pydantic import ValidationError  # noqa: E402

from api.v1.backtest import BacktestRequest  # noqa: E402
from backtesting.engine import BacktestEngine  # noqa: E402
from backtesting.request_rules import errors  # noqa: E402
from backtesting.strategies.loader import build_strategy  # noqa: E402
from collectors.funding_collector import FundingData  # noqa: E402

fails = 0


def check(name, ok, detail=''):
    global fails
    fails += 0 if ok else 1
    print(('PASS ' if ok else 'FAIL ') + name + (f'  -> {detail}' if detail != '' else ''))


UTC = timezone.utc
T0 = datetime(2026, 3, 2, 0, 0, tzinfo=UTC)
CODE = ("class S(BaseStrategy):\n    def generate_signals(self, df):\n        df = df.copy()\n"
        "        df['signal'] = df['sig'].fillna(0).astype(int)\n        return df\n")
# SL 5 % (95), TP 3 % (103), break-even inalcanzable (50 %): el SL solo pasa a la entrada por el cierre parcial
P = dict(symbol='BTCUSDT', interval='60', sl_pct=5.0, tp_pct=3.0, be_pct=50.0, max_duration=0, regime_filter=False,
         commission_pct=0.0, slippage_pct=0.0, strategy_code=CODE)


def frame(ohlc, sig):
    rows = [(T0 + timedelta(hours=h), o, hi, lo, c, 1.0, sig.get(h, 0)) for h, (o, hi, lo, c) in enumerate(ohlc)]
    return pd.DataFrame(rows, columns=['time', 'open', 'high', 'low', 'close', 'volume', 'sig'])


FLAT = (100.0, 100.4, 99.6, 100.0)


def long_path(after):
    """Long que entra al open de la vela 5 (100) y toca el TP (103) en la vela 6, cuyo low (99,8) queda bajo la entrada."""
    return frame([FLAT] * 5 + [(100.0, 101.0, 99.5, 100.5), (100.5, 103.5, 99.8, 103.0)] + after, {4: 1})


def run(df, minute_df=None, funding=None, **kw):
    eng = BacktestEngine(build_strategy(dict(P, **kw)), df, initial_balance=10000.0, risk_per_trade_pct=1.0,
                         minute_df=minute_df, funding=funding)
    return eng.run()


def at(h, m=0):
    return pd.Timestamp(T0 + timedelta(hours=h, minutes=m))


def minutes(df, high=None, low=None):
    """1m completos: cada minuto plano al open de su vela, salvo los minutos indicados ({(h, m): precio})."""
    rows = []
    for h, o in enumerate(df['open']):
        for m in range(60):
            t = T0 + timedelta(hours=h, minutes=m)
            hi = (high or {}).get((h, m), o)
            lo = (low or {}).get((h, m), o)
            rows.append((t.replace(tzinfo=None), hi, lo, o))
    return pd.DataFrame(rows, columns=['time', 'high', 'low', 'close'])


def main():
    # 1. Sin el parámetro y con 100: exactamente lo de siempre (el TP cierra todo, sin campos nuevos)
    df = long_path([(103.0, 104.0, 101.0, 102.0), (102.0, 102.0, 99.5, 99.8)] + [FLAT] * 2)
    base, full = run(df), run(df, tp1_close_pct=100)
    check('sin parámetro y con 100: mismos trades que siempre', base['trades'] == full['trades'], full['trades'])
    t = base['trades'][0]
    check('100 %: el TP cierra todo (take_profit_1, tamaño 20, PnL 60)',
          t['exit_reason'] == 'take_profit_1' and t['size'] == 20 and abs(t['pnl'] - 60) < 1e-9
          and 'tp1_partial_size' not in t, t)

    # 2. 50 % sin 1m: cierra 10 en el TP (103), el resto vuelve a la entrada -> break_even. UN trade.
    r = run(df, tp1_close_pct=50)
    tr = r['trades']
    t = tr[0] if tr else {}
    check('50 %: un solo trade con lo cerrado en el TP sumado', len(tr) == 1 and r['metrics']['total_trades'] == 1, tr)
    check('50 %: mitad en el TP, resto a break-even en la entrada (PnL 30 = 10 × 3 + 10 × 0)',
          t.get('exit_reason') == 'break_even' and t.get('size') == 20 and t.get('tp1_partial_size') == 10
          and abs(t.get('tp1_partial_price', 0) - 103) < 1e-9 and abs(t.get('pnl', 0) - 30) < 1e-9, t)
    check('50 %: precio de salida = promedio ponderado (101,5) y TP original guardado',
          abs(t.get('exit_price', 0) - 101.5) < 1e-9 and abs((t.get('tp1') or 0) - 103) < 1e-9, t)
    check('sin 1m: la vela del TP no se vuelve a revisar (su low 99,8 no cierra el resto); sale en la vela 8',
          t.get('exit_time') == at(8) and t.get('tp1_partial_time') == at(6), (t.get('tp1_partial_time'), t.get('exit_time')))
    check('el saldo final incluye lo cerrado en el TP una sola vez',
          abs(r['metrics']['equity_curve'][-1] - 10030) < 1e-9, r['metrics']['equity_curve'])

    # 3. 70 % y 30 %: la parte cerrada sigue el porcentaje
    t70, t30 = run(df, tp1_close_pct=70)['trades'][0], run(df, tp1_close_pct=30)['trades'][0]
    check('70 % cierra 14 (PnL 42, salida promedio 102,1) y 30 % cierra 6 (PnL 18)',
          t70.get('tp1_partial_size') == 14 and abs(t70['pnl'] - 42) < 1e-9 and abs(t70['exit_price'] - 102.1) < 1e-9
          and t30.get('tp1_partial_size') == 6 and abs(t30['pnl'] - 18) < 1e-9, (t70, t30))

    # 4. Tendencia larga con trailing: el resto sigue la subida y gana más que cerrar todo en el TP
    up = [(103.0 + k, 104.5 + k, 102.5 + k, 104.0 + k) for k in range(6)] + [(108.0, 108.2, 106.0, 106.5)] + [FLAT]
    df_up = long_path(up)
    kw = dict(trailing_mode='fixed', trailing_distance_pct=2.0)
    f_up, p_up = run(df_up, **kw)['trades'][0], run(df_up, tp1_close_pct=50, **kw)['trades'][0]
    check('tendencia: con todo en el TP gana 60 (take_profit_1)',
          f_up['exit_reason'] == 'take_profit_1' and abs(f_up['pnl'] - 60) < 1e-9, f_up)
    check('tendencia: 50 % sigue con trailing (trailing_stop en 107,5 -> PnL 30 + 75 = 105)',
          p_up.get('exit_reason') == 'trailing_stop' and abs(p_up.get('exit_level', 0) - 107.5) < 1e-9
          and abs(p_up.get('pnl', 0) - 105) < 1e-9, p_up)

    # 5. Con 1m: TP en el minuto 10 de la vela 6; el resto vuelve a la entrada en el minuto 30 de LA MISMA vela
    df1 = long_path([(103.0, 104.0, 101.0, 102.0)] + [FLAT] * 3)
    # el minuto del TP también baja de la entrada: dentro de un minuto no se sabe el orden -> el resto sigue desde el siguiente
    mins = minutes(df1, high={(6, 10): 103.2}, low={(6, 10): 99.9, (6, 30): 99.9})
    f1, p1 = run(df1, minute_df=mins)['trades'][0], run(df1, minute_df=mins, tp1_close_pct=50)['trades'][0]
    check('1m, 100 %: sale por TP en el minuto 10', f1['exit_reason'] == 'take_profit_1' and f1['exit_time'] == at(6, 10), f1)
    check('1m, 50 %: parcial en el minuto 10 y el resto a break-even en el minuto 30 de la misma vela',
          p1.get('exit_reason') == 'break_even' and p1.get('tp1_partial_time') == at(6, 10)
          and p1.get('exit_time') == at(6, 30) and abs(p1.get('pnl', 0) - 30) < 1e-9, p1)

    # 6. Short: espejo
    dfs = frame([FLAT] * 5 + [(100.0, 100.5, 99.0, 99.5), (99.5, 100.2, 96.5, 97.0),
                              (97.0, 99.0, 96.0, 98.0), (98.0, 100.5, 97.5, 100.2)] + [FLAT] * 2, {4: -1})
    ts = run(dfs, tp1_close_pct=50)['trades']
    t = ts[0] if ts else {}
    check('short 50 %: mitad en el TP (97), resto a break-even (100) -> PnL 30',
          t.get('side') == 'short' and t.get('exit_reason') == 'break_even' and t.get('tp1_partial_size') == 10
          and abs(t.get('pnl', 0) - 30) < 1e-9, t)

    # 7. Comisión, slippage y funding: el trade cuadra (pnl = bruto - comisión - funding); el funding posterior al
    #    parcial solo lo paga lo que sigue abierto (liquidaciones a las 6:00, vela del parcial, y a las 7:00, después)
    f_t = np.array([np.datetime64(at(h).tz_convert(None).to_datetime64(), 'ns') for h in (6, 7)])
    fund = FundingData('BTCUSDT', f_t, np.array([0.001, 0.001]), T0, T0 + timedelta(days=1))
    costs = dict(commission_pct=0.055, slippage_pct=0.05)
    t = run(df, funding=fund, tp1_close_pct=50, **costs)['trades'][0]
    rest = t['size'] - t['tp1_partial_size']
    check('con costos: pnl = bruto - comisión - funding y bruto = (salida promedio - entrada) × tamaño',
          abs(t['pnl'] - round(t['gross_pnl'] - t['commission'] - t['funding'], 4)) < 1e-3
          and abs(t['gross_pnl'] - round((t['exit_price'] - t['entry_price']) * t['size'], 4)) < 1e-3, t)
    check('funding: el de las 6:00 sobre todo (open 100,5) y el de las 7:00 solo sobre lo que sigue abierto (open 103)',
          abs(t['funding'] - 0.001 * (t['size'] * 100.5 + rest * 103.0)) < 1e-3, (t['funding'], rest))
    check('comisión de las dos partes (entrada + salida de cada una)',
          abs(t['commission'] - round((t['entry_price'] * t['size'] + t['tp1_partial_price'] * t['tp1_partial_size']
                                       + (t['exit_price'] * t['size'] - t['tp1_partial_price'] * t['tp1_partial_size']))
                                      * 0.00055, 4)) < 1e-3, t['commission'])
    check('pnl % sobre el saldo al abrir el trade', abs(t['pnl_pct'] - t['pnl'] / 10000 * 100) < 5e-5, t['pnl_pct'])

    # 8. Parcial y luego fin de los datos: end_of_data con el parcial incluido; no cuenta en las métricas (D-35)
    df_eod = long_path([(103.0, 104.0, 101.0, 102.0)] * 2)
    r = run(df_eod, tp1_close_pct=50)
    t = r['trades'][0] if r['trades'] else {}
    check('parcial y fin de datos: end_of_data con el parcial incluido y fuera de las métricas',
          t.get('exit_reason') == 'end_of_data' and t.get('tp1_partial_size') == 10 and r['metrics']['total_trades'] == 0, t)

    # 9. trailing_after_tp1: antes del TP la salida es la de hoy (el trailing no se mueve); después, trailing para el resto.
    #    Sin el interruptor, este trailing de 2 % saca la operación en 100,9 antes de llegar al TP.
    pre = [FLAT] * 5 + [(100.0, 102.9, 99.5, 102.5), (102.5, 102.6, 100.5, 101.0), (101.0, 103.5, 100.8, 103.0)]
    df_g = frame(pre + up, {4: 1})
    t_free = run(df_g, tp1_close_pct=50, **kw)['trades'][0]
    t_gate = run(df_g, tp1_close_pct=50, trailing_after_tp1=True, **kw)['trades'][0]
    check('sin interruptor: el trailing desde la entrada sale antes del TP (trailing_stop 100,9, sin parcial)',
          t_free['exit_reason'] == 'trailing_stop' and abs(t_free['exit_level'] - 100.9) < 1e-9
          and 'tp1_partial_size' not in t_free, t_free)
    check('con interruptor: llega al TP (parcial en la vela 7) y el resto sigue con trailing (107,5)',
          t_gate.get('tp1_partial_time') == at(7) and t_gate.get('exit_reason') == 'trailing_stop'
          and abs(t_gate.get('exit_level', 0) - 107.5) < 1e-9, t_gate)
    hl = {(h, 20): float(x) for h, x in enumerate(df_g['high'])}, {(h, 40): float(x) for h, x in enumerate(df_g['low'])}
    t_g1 = run(df_g, minute_df=minutes(df_g, high=hl[0], low=hl[1]), tp1_close_pct=50, trailing_after_tp1=True,
               **kw)['trades'][0]
    # con 1m el máximo (min 20) va antes que el mínimo (min 40): en la vela 8 el trailing sube a 102,5 y el mínimo lo toca
    check('con interruptor y 1m: parcial en el minuto exacto (7:20) y trailing minuto a minuto (102,5 a las 8:40)',
          t_g1.get('tp1_partial_time') == at(7, 20) and t_g1.get('exit_reason') == 'trailing_stop'
          and abs(t_g1.get('exit_level', 0) - 102.5) < 1e-9 and t_g1.get('exit_time') == at(8, 40), t_g1)

    # 10. Validación (las mismas reglas en Laravel y Python)
    check('tp1_close_pct: 0 y 100,5 se rechazan; 50 y 100 se aceptan',
          errors({'tp1_close_pct': 0}) and errors({'tp1_close_pct': 100.5})
          and not errors({'tp1_close_pct': 50}) and not errors({'tp1_close_pct': 100}),
          (errors({'tp1_close_pct': 0}), errors({'tp1_close_pct': 100.5})))
    try:
        BacktestRequest(strategy='S', tp1_close_pct=0)
        ok = False
    except ValidationError:
        ok = True
    check('BacktestRequest rechaza tp1_close_pct 0', ok)
    check('BacktestRequest: por defecto 100 (todo en el TP)', BacktestRequest(strategy='S').tp1_close_pct == 100)

    print('RESULTADO: ' + ('TODO OK' if fails == 0 else f'{fails} FALLA(N)'))
    return 1 if fails else 0


if __name__ == '__main__':
    sys.exit(main())
