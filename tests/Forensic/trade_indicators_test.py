"""
p198 (D-123): indicadores de la estrategia para la gráfica de una operación (trading/trade_indicators.py).
I1 una estrategia cualquiera: medias y bandas sobre las velas; RSI abajo aunque valga parecido al precio; no salen la señal,
   las marcas de sí / no, las columnas vacías ni las constantes
I2 la vela de la señal: la última cerrada al entrar; hasta 3 atrás si la orden salió tarde; si no se repite, se dice
I3 se ven las velas desde 45 antes de la entrada; los valores son los de la estrategia (misma cuenta que compute_signals)
I4 parámetros: los congelados al abrir; sin código guardado, el de su configuración
I5 nombres legibles; valores no finitos fuera; JSON válido
I6 el motor: ruta protegida, solo lectura, velas cerradas, cálculo en un hilo y de a uno
I7 la estrategia real del repositorio (Ruptura tras compresión) da sus tres bandas
Sin base de datos. Uso: cd python-engine && venv/bin/python ../tests/Forensic/trade_indicators_test.py
"""
import json
import os
import sys
from pathlib import Path

import numpy as np
import pandas as pd

sys.path.insert(0, os.getcwd())
ROOT = Path(__file__).resolve().parents[2]
fails = 0


def check(name, ok, detail=''):
    global fails
    fails += 0 if ok else 1
    print(('PASS ' if ok else 'FAIL ') + name + (f'  -> {detail}' if detail != '' and not ok else ''))


try:
    from trading import trade_indicators as ti
except Exception as e:  # noqa: BLE001
    ti = None
    check('I0 existe trading/trade_indicators.py', False, repr(e))

CODE = '''
class Demo(BaseStrategy):
    name = 'demo'
    def prepare(self, df):
        c = df['close']
        df['ema_fast'] = c.ewm(span=9).mean(); df['bb_upper'] = c.rolling(20).mean() * 1.02
        df['rsi_14'] = 40.0 + np.sin(np.arange(len(df))) * 5; df['adx'] = np.arange(len(df)) % 17 * 1.0
        df['is_up'] = (c > df['ema_fast']); df['flag'] = (c > df['ema_fast']).astype(int)
        df['vacia'] = np.nan; df['fija'] = 7.0; df['texto'] = 'x'; df['roto'] = np.where(np.arange(len(df)) % 2, np.inf, c)
        return df
    def generate_signals(self, df):
        df['signal'] = 0; df.loc[df.index[int(self.params['at'])], 'signal'] = int(self.params.get('dir', 1)); df['signal_sl_pct'] = 2.0
        return df
'''
N, STEP = 600, 14400
T0 = 1_790_000_000 // STEP * STEP
rng = np.random.default_rng(3)
px = 41 + np.cumsum(rng.normal(0, .15, N))
bars = pd.DataFrame({'time': pd.to_datetime(T0 + np.arange(N) * STEP, unit='s', utc=True), 'open': px, 'high': px + .3, 'low': px - .3,
                     'close': px + rng.normal(0, .05, N), 'volume': 100.0 + np.arange(N)})

if ti:
    P = {'strategy_code': CODE, 'symbol': 'HYPEUSDT', 'interval': '240', 'at': 520, 'sl_pct': 2, 'tp_pct': 4}
    entry = T0 + 521 * STEP + 40   # la señal es la vela 520; la orden sale 40 s después de que cierra
    r = ti.compute(P, bars, 'long', entry, STEP)
    got = {c['key']: c['pane'] for c in r['cols']}
    check('I1 media, banda y columna con huecos sobre las velas; RSI (~40 con precio ~41) y ADX abajo; nada más',
          got == {'ema_fast': 'price', 'bb_upper': 'price', 'roto': 'price', 'rsi_14': 'sub', 'adx': 'sub'}, got)
    check('I2 la vela de la señal es la última cerrada al entrar', r['signal']['found'] and r['signal']['time'] == T0 + 520 * STEP, r['signal'])
    late = ti.compute(dict(P, at=518), bars, 'long', entry, STEP)['signal']
    none = ti.compute(dict(P, at=510), bars, 'long', entry, STEP)['signal']
    opp = ti.compute(P, bars, 'short', entry, STEP)['signal']
    check('I2 hasta 3 velas atrás; más atrás o del lado contrario: no se repite y quedan los valores de la última cerrada',
          late['found'] and late['time'] == T0 + 518 * STEP and not none['found'] and none['time'] == T0 + 520 * STEP and not opp['found'], (late, none, opp))
    forming = ti.compute(P, bars, 'long', T0 + 520 * STEP + 40, STEP)['signal']
    check('I2 la vela que aún no cerraba al entrar no cuenta', not forming['found'] and forming['time'] == T0 + 519 * STEP, forming)
    ema = next(c for c in r['cols'] if c['key'] == 'ema_fast')['values']
    check('I3 desde 45 velas antes de la entrada hasta el final, con los números de la estrategia',
          ema[0][0] == T0 + (521 - 45) * STEP and ema[-1][0] == T0 + (N - 1) * STEP
          and abs(ema[-1][1] - bars['close'].ewm(span=9).mean().iloc[-1]) < 1e-5, (ema[0], ema[-1]))
    sp = ti.snapshot_params({'config_snapshot': '{"sl_pct": 3, "strategy_code": "A"}', 'live_code': 'B', 'symbol': 'X', 'interval': 60})
    old = ti.snapshot_params({'config_snapshot': None, 'live_code': 'B', 'symbol': 'X', 'interval': '60'})
    check('I4 manda el código congelado; sin él, el de la configuración', sp['strategy_code'] == 'A' and sp['interval'] == '60' and old['strategy_code'] == 'B', (sp, old))
    roto = next(c for c in r['cols'] if c['key'] == 'roto')['values']
    check('I5 nombres; los infinitos no salen; JSON sin NaN', [ti.label(x) for x in ('ema_fast', 'rsi_14', 'vwap', 'rc_up', 'bb_mid', 'mi_linea')] == ['Media exp. rápida', 'RSI 14', 'VWAP', 'Banda alta', 'Media', 'Mi linea']
          and len(roto) < len(ema) and bool(json.dumps(r, allow_nan=False)), [ti.label(x) for x in ('ema_fast', 'rsi_14', 'vwap', 'rc_up')])
    rup = (ROOT / 'docs/estrategias/ruptura_compresion.py').read_text(encoding='utf-8')
    rr = ti.compute({'strategy_code': rup, 'symbol': 'X', 'interval': 'D', 'sl_pct': 2, 'tp_pct': 4}, bars, 'long', entry, STEP)
    check('I7 Ruptura tras compresión: media y dos bandas sobre las velas', [c['key'] for c in rr['cols']] == ['rc_mid', 'rc_up', 'rc_lo']
          and all(c['pane'] == 'price' for c in rr['cols']), [(c['key'], c['pane']) for c in rr['cols']])

p = ROOT / 'python-engine/api/v1/trade_indicators.py'
api = p.read_text(encoding='utf-8') if p.exists() else ''
main = (ROOT / 'python-engine/main.py').read_text(encoding='utf-8')
check('I6 ruta del motor: solo SELECT, velas cerradas, en un hilo y de a uno; registrada (con la clave interna de siempre)',
      'asyncio.to_thread(ti.compute' in api and '_slot = asyncio.Semaphore(1)' in api and 'end - step if end == now else end' in api
      and not any(w in api for w in ('UPDATE ', 'INSERT ', 'DELETE ', '.execute(')) and 'app.include_router(trade_indicators_router, prefix="/v1")' in main)

print('\nRESULTADO:', 'TODO OK' if fails == 0 else f'{fails} FALLA(N)')
sys.exit(1 if fails else 0)
