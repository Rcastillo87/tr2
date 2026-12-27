"""
p207 (D-135): Paper abre con un solo riesgo (0,3 % por defecto, no el del backtest) por su propio semáforo, igual que Real.
 S1 ajustes guardados: por defecto, fuera de rango o ilegibles
 S2 SL inicial de una operación de Paper (guarda el último): señal, fijo, corto, movido, ensanchado
 S3 escalón con las cerradas de Paper; en automático, sin el recorte de «una por moneda»; apagado no lee; si falla, 0,3 % × 1
 S4 open_trade: tamaño y foto de la operación, con el riesgo del backtest en 1 %
 S5 la misma regla en Laravel (App\\Services\\PaperSize) y Real sin cambios
Sin base. Uso: cd python-engine && venv/bin/python ../tests/Forensic/paper_size_test.py · Antes del parche: FALLA todo.
"""
import asyncio
import json
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path[:0] = [str(ROOT / 'python-engine'), str(ROOT / 'tests' / 'Forensic')]
fails = 0


def check(name, ok, detail=''):
    global fails
    fails += 0 if ok else 1
    print(('PASS  ' if ok else 'FAIL  ') + name + ('' if ok or detail == '' else f'  -> {detail}'))


def read(p):
    return (ROOT / p).read_text(encoding='utf-8')


try:
    from trading import paper_size as ps, size_light as sl  # noqa: E402
    import paper_parity_test as pp  # noqa: E402
except ImportError as e:
    check('S0 existe trading/paper_size.py', False, repr(e))
    sys.exit(1)

# ── S1
d = [ps.parse(v)['risk_pct'] for v in (None, '', '{}', 'no es json', '[1]', '{"risk_pct": 9}', '{"risk_pct": 0.01}', '{"risk_pct": "x"}')]
check('S1 sin guardar, ilegible o fuera de rango: 0,3 %; guardado: ese', d == [0.3] * 8 and ps.parse('{"risk_pct": 0.5}')['risk_pct'] == 0.5, d)

# ── S2
T = {'entry_price': 100, 'side': 'long', 'sl': 100.1, 'sl_pct': '2', 'be_activated': True, 'trailing_applied': False, 'vol_widened': False}
got = [ps.initial_sl(T), ps.initial_sl(dict(T, side='short')), ps.initial_sl(dict(T, sl_pct=None)), ps.initial_sl(dict(T, sl_pct=None, be_activated=False, sl=97)),
       ps.initial_sl(dict(T, vol_widened=True))]
check('S2 del % aunque el SL ya esté en la entrada; sin el %: el guardado si no se movió, si no no se sabe', got == [98.0, 102.0, None, 97.0, None], got)


class Conn(pp.FakeConn):
    async def fetchrow(self, sql, *a):
        if 'python_engine_state' in sql:
            if self.s.get('boom'):
                raise RuntimeError('sin base')
            return {'value': self.s.get('value'), 'monthly': self.s.get('monthly')}
        return await super().fetchrow(sql, *a)

    async def fetch(self, sql, *a):
        if 'FROM paper_trades WHERE status = \'closed\'' in sql:
            self.s.setdefault('asked', []).append(a)
            return self.s.get('closed', [])
        return await super().fetch(sql, *a)


class Pool(pp.FakePool):
    def acquire(self):
        pool = self

        class _C:
            async def __aenter__(self_):
                return Conn(pool.store)

            async def __aexit__(self_, *e):
                return False
        return _C()


def closed(r, n):
    """n cerradas de r veces lo arriesgado: tamaño 5, SL 2 % de 100 = 2 → 10 arriesgados; el SL guardado ya está en la entrada."""
    return [dict(T, pnl=10 * r, size=5) for _ in range(n)]


def now(**s):
    s = {'exec': [], 'minutes': [], **s}
    return asyncio.run(ps.current(Pool(s))), s


(r_up, l_up), s_up = now(closed=closed(0.1, 31), monthly=83.6)
(r_dn, l_dn), _ = now(closed=closed(-0.1, 31), monthly=83.6)
(r_off, l_off), s_off = now(closed=closed(-1, 31), value=json.dumps({'risk_pct': 0.5, 'size_light_enabled': False}))
(r_man, l_man), s_man = now(closed=closed(-1, 40), monthly=83.6, value=json.dumps({'risk_pct': 0.4, 'size_light_auto': False, 'size_light_window': 12, 'size_light_down_mult': 0.7}))
(r_bad, l_bad), _ = now(boom=True)
check('S3 sin nada guardado: 0,3 % y encendido; van bien ×1,5, en negativo ×0,5', (r_up, l_up['mult'], r_dn, l_dn['mult']) == (0.3, 1.5, 0.3, 0.5), (l_up, l_dn))
check('S3 automático sin recorte: 83,6 al mes → 31 en Paper (Real mira 25)', l_up['n'] == 31 and s_up['asked'] == [(93,)] and sl.auto_window(83.6) == 25, (l_up, s_up.get('asked')))
check('S3 apagado: su riesgo, ×1 y sin leer operaciones; manual: sus números', (r_off, l_off['mult'], l_off['level']) == (0.5, 1.0, 'off') and 'asked' not in s_off
      and (r_man, l_man['mult'], l_man['n']) == (0.4, 0.7, 12) and s_man['asked'] == [(36,)], (l_off, l_man))
check('S3 si la lectura falla: 0,3 % × 1 (nunca impide operar)', (r_bad, l_bad['mult']) == (0.3, 1.0), (r_bad, l_bad))


# ── S4: la configuración trae 1 % (el del backtest)
def opened(**s):
    st = {'exec': [], 'minutes': [], **s}
    cfg = {'id': 9, 'display_name': 'T', 'symbol': 'BTCUSDT', 'interval': '60', 'params': json.dumps(dict(pp.P, risk_per_trade_pct=1.0))}
    t = pp.PaperTrader(Pool(st), {}, {9: cfg})
    asyncio.run(t.open_trade(9, pp.pt_mod.build_strategy(t._get_params_for(9)), 'long', 100.0, 'RANGING', signal_sl_pct=2.0))
    a = next(a for q, a in st['exec'] if 'INSERT INTO paper_trades' in q)
    return a[9], json.loads(a[-1])


z = {k: opened(closed=closed(r, 31), monthly=83.6) for k, r in (('n', 0.01), ('u', 0.1), ('d', -0.1))}
# 10.000 × 0,3 % = 30 arriesgados ÷ 2 = 15 unidades; ×1,5 = 22,5; ×0,5 = 7,5 (con el 1 % del backtest serían 50)
check('S4 tamaño 15 (normal), 22,5 (×1,5) y 7,5 (×0,5): el 1 % del backtest no decide', (z['n'][0], z['u'][0], z['d'][0]) == (15.0, 22.5, 7.5), {k: v[0] for k, v in z.items()})
snap = z['d'][1]
check('S4 la foto guarda el riesgo usado, el base y el multiplicador, y conserva lo demás',
      (snap['risk_per_trade_pct'], snap['risk_base_pct'], snap['size_light_mult'], snap['signal_sl_pct'], snap['strategy_code']) == (0.15, 0.3, 0.5, 2.0, pp.P['strategy_code']), snap)

# ── S5
php = read('app/Services/PaperSize.php')
rr = read('app/Support/RealRisk.php')
check('S5 Laravel: la misma clave, 0,3 %, rangos, sin recorte y la misma lectura',
      f"KEY = '{ps.KEY}';" in php and 'SHARE = 1.0;' in php and 'DEFAULT = 0.3;' in rr and 'MIN = 0.05;' in rr and 'MAX = 2.0;' in rr and ps.RISK_LIMITS == (0.05, 2.0) and ps.DEFAULT_RISK == 0.3
      and "status = 'closed' AND exit_time IS NOT NULL ORDER BY exit_time DESC, id DESC LIMIT" in php and "status = 'closed' AND exit_time IS NOT NULL ORDER BY exit_time DESC, id DESC LIMIT" in ps.RECENT_SQL
      and 'avg(avg_monthly_trades) * count(*) AS monthly FROM paper_strategy_configs WHERE active' in php)
real = read('python-engine/trading/real_trader.py')
check('S5 Real no lee los ajustes de Paper', 'paper_size' not in real and 'size_light.settings(dict(row) if row else None)' in real)

print('RESULTADO: TODO OK' if fails == 0 else f'RESULTADO: {fails} FALLOS')
sys.exit(1 if fails else 0)
