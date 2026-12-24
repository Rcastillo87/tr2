"""
p186 (dueño 23-dic, D-115): SEMÁFORO DE TAMAÑO por cuenta de Real (trading/size_light.py y RealTrader.size_light).
L1 trade_r: el resultado en veces lo arriesgado (SL tocado = −1; +2; sin distancia o datos malos = None)
L2 level: suma < 0 → ×0,5; ≥ +2 → ×1,5; en medio (0 incluido) → ×1; justo +2 → sube; apagado → ×1
L3 level: mira solo las últimas N (la más nueva primero; los None no cuentan); mientras junta N, las últimas 5 (p194,
   D-119); con menos de 5, ×1
L4 settings: valores por defecto (25, +2, ×1,5, ×0,5, encendido); fuera de rango o sin columna = por defecto
L10 p196 (D-121): en automático la ventana sale de los trades al mes de las suscripciones activas (11 días, entre 5 y 40);
    sin el dato o en manual, el número de la cuenta; mismas constantes en Laravel
L5 apply: riesgo de la suscripción × escalón, sin pasar de 100
L6 RealTrader.size_light: lee la cuenta y sus cerradas; apagado no lee operaciones; si la lectura falla, ×1
L7 open_trade: la orden sale ×1,5 / ×0,5 / ×1 según el escalón y lo deja en la auditoría y la foto de la operación
L8 la lectura de cerradas: solo cerradas con SL inicial, de la cuenta, de la más nueva a la más vieja
L9 la misma regla y los mismos valores en Laravel (App\\Support\\SizeLight) y en la base (migración)
Sin base de datos. Uso: cd python-engine && venv/bin/python ../tests/Forensic/size_light_test.py
"""
import asyncio
import os
import re
import sys

sys.path.insert(0, os.getcwd())                                   # python-engine/
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))    # tests/Forensic/

fails = 0


def check(name, ok, detail=''):
    global fails
    fails += 0 if ok else 1
    print(('PASS ' if ok else 'FAIL ') + name + (f'  -> {detail}' if detail != '' and not ok else ''))


try:
    from trading import size_light as sl
except Exception as e:  # noqa: BLE001
    sl = None
    check('L0 existe trading/size_light.py', False, repr(e))

ROOT = os.path.join(os.getcwd(), '..')
read = lambda p: open(os.path.join(ROOT, p), encoding='utf-8').read() if os.path.exists(os.path.join(ROOT, p)) else ''

if sl:
    check('L1 SL tocado = −1; ganó el doble de lo arriesgado = +2 (tamaño 2 × distancia 5 = 10 arriesgados)',
          sl.trade_r(-10, 2, 100, 95) == -1.0 and sl.trade_r(20, 2, 100, 105) == 2.0)
    check('L1 sin distancia, sin tamaño o datos malos: no se mide (None)',
          sl.trade_r(5, 2, 100, 100) is None and sl.trade_r(5, 0, 100, 95) is None and sl.trade_r(None, 1, 100, 95) is None
          and sl.trade_r('x', 1, 100, 95) is None)

    D = dict(sl.DEFAULTS)
    fifteen = lambda vals: list(vals) + [0.0] * (25 - len(vals))   # completa la ventana
    down, up, mid = sl.level(fifteen([-1.0]), D), sl.level(fifteen([1.0, 1.5]), D), sl.level(fifteen([1.0, 0.5]), D)
    edge, zero = sl.level(fifteen([2.0]), D), sl.level(fifteen([]), D)
    check('L2 en negativo ×0,5; ≥ +2 ×1,5; +1,5 ×1; justo +2 sube; suma 0 = normal',
          (down['mult'], down['level']) == (0.5, 'down') and (up['mult'], up['level']) == (1.5, 'up')
          and (mid['mult'], mid['level']) == (1.0, 'normal') and edge['level'] == 'up' and zero['level'] == 'normal'
          and down['total'] == -1.0 and up['total'] == 2.5, (down, up, mid, edge, zero))
    off = sl.level(fifteen([-5.0]), dict(D, enabled=False))
    check('L2 apagado: ×1 y no mira nada', (off['mult'], off['level']) == (1.0, 'off'), off)

    newest_bad = [-1.0] * 25 + [9.0] * 10
    warm = sl.level([2.0] * 4, D)
    with_none = sl.level([None] * 5 + [1.0] * 4, D)
    # la cuenta 11 del dueño el 24-dic: 11 cerradas, 1 ganada y 10 perdidas
    acc11 = sl.level([1.76, -1.09, -1.06, -1.06, -1.02, -1.02, -1.05, -1.03, -1.12, -1.06, -1.04], D)
    better = sl.level([1.0] * 5 + [-1.0] * 19, D)   # 24 cerradas: aún decide con 5; con la 25.ª, con las 25
    full = sl.level([1.0] * 5 + [-1.0] * 20, D)
    check('L3 solo las últimas 25 (las más nuevas primero): 25 perdidas recientes pesan aunque antes ganara mucho',
          sl.level(newest_bad, D)['level'] == 'down' and sl.level(newest_bad, D)['total'] == -25.0)
    check('L3 con menos de 5 cerradas, ×1 aunque vayan bien; las que no se miden no cuentan para completar',
          (warm['mult'], warm['level'], warm['n']) == (1.0, 'warmup', 4) and with_none['level'] == 'warmup'
          and with_none['n'] == 4, (warm, with_none))
    check('L3 p194: con 11 de 25 decide con las últimas 5 (la cuenta 11: −2,47 → ×0,5)',
          acc11 == {'mult': 0.5, 'level': 'down', 'total': -2.47, 'n': 5, 'have': 11}, acc11)
    check('L3 p194: con 24 aún mira 5 (sube); con 25 ya mira las 25 (baja)',
          (better['level'], better['n'], better['have']) == ('up', 5, 24) and (full['level'], full['n'], full['have']) == ('down', 25, 25)
          and full['total'] == -15.0, (better, full))
    check('L3 la ventana y el umbral se pueden cambiar (5 operaciones que suman +5: sube con +2 o +5, no con +6)',
          sl.level([1.0] * 5, dict(D, window=5))['level'] == 'up' and sl.level([1.0] * 5, dict(D, window=5, up_r=5.0))['level'] == 'up'
          and sl.level([1.0] * 5, dict(D, window=5, up_r=6.0))['level'] == 'normal')

    check('L4 por defecto: encendido, últimas 25, +2, ×1,5 y ×0,5',
          sl.DEFAULTS == {'enabled': True, 'auto': True, 'window': 25, 'up_r': 2.0, 'up_mult': 1.5, 'down_mult': 0.5}
          and sl.settings(None) == sl.DEFAULTS)
    s2 = sl.settings({'size_light_enabled': False, 'size_light_window': 20, 'size_light_up_r': '4',
                      'size_light_up_mult': 9, 'size_light_down_mult': 0.0})
    check('L4 lee la cuenta; un valor fuera de rango (×9, ×0) queda en el de por defecto',
          s2 == {'enabled': False, 'auto': True, 'window': 20, 'up_r': 4.0, 'up_mult': 1.5, 'down_mult': 0.5}, s2)

    aw = getattr(sl, 'auto_window', lambda m: 'NO EXISTE')
    check('L10 83,6 al mes en backtests (68,6 con una por moneda) → 25; la mitad → 13; pocas → 5; muchas → 40; sin dato → None',
          [aw(83.6), aw(41.8), aw(5), aw(500), aw(None), aw(0), aw('x')] == [25, 13, 5, 40, None, None, None],
          [aw(83.6), aw(41.8), aw(5), aw(500), aw(None), aw(0), aw('x')])
    acc = {'size_light_auto': True, 'size_light_window': 30, 'size_light_monthly': 41.8}
    check('L10 automático usa el cálculo; manual, el número; automático sin suscripciones, el número',
          sl.settings(acc)['window'] == 13 and sl.settings(dict(acc, size_light_auto=False))['window'] == 30
          and sl.settings(dict(acc, size_light_auto=False))['auto'] is False and sl.settings(dict(acc, size_light_monthly=None))['window'] == 30)
    check('L10 la lectura: solo suscripciones activas que no están terminando, de esa cuenta; sin dato = promedio de las demás',
          "s.broker_account_id = b.id AND s.status = 'active' AND NOT s.retire_on_close" in getattr(sl, 'ACCOUNT_SQL', '')
          and 'avg(c.avg_monthly_trades) * count(*)' in sl.ACCOUNT_SQL and 's.paper_strategy_config_id AND c.active' in sl.ACCOUNT_SQL)

    check('L5 0,3 × 1,5 = 0,45; 0,3 × 0,5 = 0,15; 0,6 × 1,5 = 0,9; nunca más de 100',
          sl.apply(0.3, up) == 0.45 and sl.apply(0.3, down) == 0.15 and sl.apply(0.6, up) == 0.9
          and sl.apply(90, up) == 100.0 and sl.apply(0.3, mid) == 0.3)

    check('L8 la lectura: solo cerradas de la cuenta con SL inicial, de la más nueva a la más vieja',
          "broker_account_id = $1 AND status = 'closed'" in sl.RECENT_SQL and 'original_sl IS NOT NULL' in sl.RECENT_SQL
          and 'ORDER BY exit_time DESC, id DESC LIMIT $2' in sl.RECENT_SQL
          and 'COALESCE(net_pnl, pnl, 0) AS net' in sl.RECENT_SQL and 'COALESCE(original_size, size) AS size' in sl.RECENT_SQL)

# ── L6 / L7: el motor de Real con una base simulada
try:
    import real_parity_test as rp  # noqa: E402  (pool/cliente simulados; anula las esperas)
    import trading.real_trader as rt_mod  # noqa: E402
    from trading.real_trader import RealTrader  # noqa: E402
except Exception as e:  # noqa: BLE001
    rp = None
    check('L6 motor de Real importable', False, repr(e))


def rows_for(total_r, n=15):
    """n cerradas cuya suma en R es total_r (tamaño 1, entrada 100, SL 98 → 2 arriesgados por operación)."""
    each = total_r / n
    return [{'net': each * 2, 'size': 1, 'entry_price': 100, 'sl': 98} for _ in range(n)]


if rp and sl:
    class Conn(rp.FakeConn):
        async def fetchrow(self, sql, *a):
            if 'size_light_enabled' in sql:
                if self.s.get('boom'):
                    raise RuntimeError('column "size_light_enabled" does not exist')
                return self.s.get('acc')
            return await super().fetchrow(sql, *a)

        async def fetch(self, sql, *a):
            if 'original_sl IS NOT NULL' in sql:
                self.s.setdefault('fetched', []).append(a)
                return self.s.get('rows', [])
            return await super().fetch(sql, *a)

    class Pool(rp.FakePool):
        def acquire(self):
            pool = self

            class _C:
                async def __aenter__(self_):
                    return Conn(pool.s)

                async def __aexit__(self_, *e):
                    return False
            return _C()

    async def light(state):
        return await RealTrader(Pool(state)).size_light(7)

    on = {'size_light_enabled': True, 'size_light_window': 15, 'size_light_up_r': 2, 'size_light_up_mult': 1.5,
          'size_light_down_mult': 0.5}
    st_up = {'exec': [], 'acc': on, 'rows': rows_for(3.0)}
    st_off = {'exec': [], 'acc': dict(on, size_light_enabled=False), 'rows': rows_for(-3.0)}
    st_boom = {'exec': [], 'boom': True}
    a, b, c = asyncio.run(light(st_up)), asyncio.run(light(st_off)), asyncio.run(light(st_boom))
    check('L6 lee la cuenta y sus cerradas (pide 3 × 15 = 45 por si alguna no se mide): +3 R → ×1,5',
          (a['mult'], a['level']) == (1.5, 'up') and st_up['fetched'] == [(7, 45)], (a, st_up.get('fetched')))
    check('L6 apagado: ×1 sin leer operaciones; si la base no tiene las columnas, ×1 (nunca impide operar)',
          (b['mult'], b['level']) == (1.0, 'off') and 'fetched' not in st_off and c['mult'] == 1.0, (b, c))

    class Client(rp.FakeClient):
        def __init__(self):
            super().__init__(price=100.0, fill_on_check=2)

        async def get_balance(self):
            return 1000.0

    async def order(state):
        sub = {'symbol': 'BTCUSDT', 'interval': '60', 'broker_account_id': 7, 'user_id': 1, 'subscription_id': 1,
               'paper_strategy_config_id': 9, 'strategy': 'T', 'broker': 'bybit',
               'config_params': {**rp.P, 'sl_pct': 2.0, 'risk_per_trade_pct': 1.0}}
        strat = rt_mod.build_strategy({**rp.P, 'sl_pct': 2.0, 'symbol': 'BTCUSDT', 'interval': '60'})
        cl = Client()
        ok = await RealTrader(Pool(state)).open_trade(sub, strat, 'long', 100.0, 'RANGING', cl)
        return (cl.orders[0][1] if ok and cl.orders else 0.0), state

    try:
        (q_n, s_n), (q_u, s_u), (q_d, s_d) = (asyncio.run(order({'exec': [], 'acc': on, 'rows': rows_for(r)}))
                                             for r in (1.0, 3.0, -1.0))
        # 1 % de 1000 = 10 arriesgados; SL 2 % de 100 = 2 → 5 unidades; ×1,5 = 7,5; ×0,5 = 2,5
        check('L7 la orden sale con 5 (normal), 7,5 (×1,5) y 2,5 (×0,5) unidades', (q_n, q_u, q_d) == (5.0, 7.5, 2.5),
              (q_n, q_u, q_d))
        aud = str(s_u.get('audit') or '') + str([x for x in s_u['exec'] if 'audit' in x[0]])
        snap = s_u.get('insert', [None] * 20)[19] if s_u.get('insert') else {}
        check('L7 la foto de la operación guarda el riesgo usado (1,5), el de la suscripción (1) y el multiplicador',
              isinstance(snap, dict) and snap.get('risk_per_trade_pct') == 1.5 and snap.get('risk_base_pct') == 1.0
              and snap.get('size_light_mult') == 1.5, snap)
    except Exception as e:  # noqa: BLE001
        check('L7 open_trade con el semáforo', False, repr(e))

src = read('python-engine/trading/real_trader.py')
check('L7 open_trade: el semáforo se aplica tras validar el riesgo y antes de calcular el tamaño; queda en la auditoría',
      re.search(r"risk_pct, risk_error = self\.subscription_risk\(sub\).*?light = await self\.size_light\(sub\['broker_account_id'\]\)\n"
                r"\s+risk_pct = size_light\.apply\(base_risk_pct, light\).*?risk_amount = balance \* \(risk_pct / 100\)", src, re.S) is not None
      and "'risk_base_pct': base_risk_pct," in src and "'size_light': light," in src)

php = read('app/Support/SizeLight.php')
mig = read('database/sql-migrations/2026_12_23_02_size_light.up.sql')
mig25 = read('database/sql-migrations/2026_12_24_02_size_light_25.up.sql')
check('L10 las mismas constantes y la misma cuenta en Laravel',
      'AUTO_DAYS = 11;' in php and 'ONE_PER_COIN = 0.82;' in php and 'AUTO_RANGE = [5, 40];' in php
      and (not sl or (getattr(sl, 'AUTO_DAYS', 0), getattr(sl, 'ONE_PER_COIN', 0), getattr(sl, 'AUTO_RANGE', 0)) == (11, 0.82, (5, 40)))
      and "avg(c.avg_monthly_trades) * count(*) AS monthly" in read('app/Services/RiskLimits.php')
      and "s.paper_strategy_config_id AND c.active'" in read('app/Services/RiskLimits.php')
      and "AND s.status = 'active' AND NOT s.retire_on_close GROUP BY" in read('app/Services/RiskLimits.php'))
check('L9 Laravel con los mismos valores por defecto y rangos que el motor',
      "WARMUP = 5;" in php and (not sl or sl.WARMUP == 5) and "DEFAULTS = ['enabled' => true, 'auto' => true, 'window' => 25, 'up_r' => 2.0, 'up_mult' => 1.5, 'down_mult' => 0.5]" in php
      and "LIMITS = ['window' => [5, 100], 'up_r' => [0.0, 20.0], 'up_mult' => [1.0, 3.0], 'down_mult' => [0.1, 1.0]]" in php
      and (not sl or sl.LIMITS == {'window': (5, 100), 'up_r': (0.0, 20.0), 'up_mult': (1.0, 3.0), 'down_mult': (0.1, 1.0)}))
check('L9 la base: encendido por defecto, 25 desde p194 (pasan las que estaban en 15 o 5), +2 / ×1,5 / ×0,5 y los mismos rangos',
      'size_light_window SET DEFAULT 25' in mig25 and 'SET size_light_window = 25 WHERE size_light_window IN (5, 15)' in mig25 and
      'size_light_enabled boolean NOT NULL DEFAULT true' in mig and 'size_light_window smallint NOT NULL DEFAULT 15' in mig
      and 'size_light_up_r numeric(5,2) NOT NULL DEFAULT 2' in mig and 'size_light_up_mult numeric(4,2) NOT NULL DEFAULT 1.5' in mig
      and 'size_light_down_mult numeric(4,2) NOT NULL DEFAULT 0.5' in mig
      and 'size_light_window BETWEEN 5 AND 100 AND size_light_up_r BETWEEN 0 AND 20' in mig
      and 'size_light_up_mult BETWEEN 1 AND 3 AND size_light_down_mult BETWEEN 0.1 AND 1' in mig)

print('RESULTADO: TODO OK' if fails == 0 else f'RESULTADO: {fails} FALLOS')
sys.exit(1 if fails else 0)
