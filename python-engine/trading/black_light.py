"""
p209 (D-136, dueño 28-dic): SEMÁFORO NEGRO. La cuenta de Real deja de abrir cuando PAPER va mucho peor de lo normal para sus
estrategias, y vuelve sola cuando Paper mejora. Opcional por cuenta (broker_accounts.black_enabled, apagado). Lo abierto sigue con
su SL y su TP; Paper nunca para, por eso puede decir cuándo volver.
Tras cada cierre de Paper suma sus últimas `window` operaciones (unos 11 días, el automático de size_light sin el recorte de una por
moneda) en veces lo arriesgado (R). Automático:  z = (suma − lo que se espera) ÷ lo que es normal que se mueva
  para con z < −STOP_Z · vuelve con z ≥ −BACK_Z
Lo esperado y el movimiento salen del backtest de cada configuración (paper_strategy_configs.r_stats); con pocas operaciones se acercan al
promedio de todas (PRIOR_N). GROUP: cuánto más se mueven las sumas porque varias pierden juntas. A mano: para con suma ≤ black_stop y
vuelve con suma ≥ black_back. Medido el 28-dic (ml_lab/nucleo.py, mar → dic-2026, riesgo fijo): 4 paradas, 44 días; peor caída 6,5 → 5,5 %,
diciembre +2,2 → +7,1 %, ganancia 101 % de la de siempre; con las configuraciones del 24-dic, 96 % y diciembre −1,3 → +1,2 %.
El motor decide y deja escrito el estado (python_engine_state, clave KEY); Laravel solo lo muestra (App\\Services\\BlackLight).
"""
import json
import logging
import math
import time

from trading import paper_size, size_light

logger = logging.getLogger(__name__)

KEY = 'black_light'
STOP_Z, BACK_Z = 1.5, 0.5
GROUP = 1.2
PRIOR_N = 30
LOOK = 400        # cierres de Paper que repasa para saber si sigue en negro (unos 4 meses)
CACHE_S = 20.0

CONFIGS_SQL = "SELECT id, active, avg_monthly_trades, r_stats FROM paper_strategy_configs"
RECENT_SQL = paper_size.RECENT_SQL.replace("SELECT pnl,", "SELECT paper_strategy_config_id AS cfg, exit_time, pnl,", 1)
ACCOUNTS_SQL = "SELECT id, black_enabled, black_auto, black_stop, black_back FROM broker_accounts"
SAVE_SQL = ("INSERT INTO python_engine_state (key, value, updated_at) VALUES ($1, $2, now())"
            " ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()")
_cache: dict = {'at': 0.0, 'state': None}


def expectations(configs: list[dict]) -> tuple[dict, tuple[float, float]]:
    """({config: (esperado, varianza)} por operación en R, y el promedio de todas para las que no tienen dato)."""
    raw = {}
    for c in configs:
        s = c.get('r_stats')
        try:
            s = json.loads(s) if isinstance(s, str) else s
            n, avg, sd = int(s['n']), float(s['avg']), float(s['sd'])
        except (KeyError, TypeError, ValueError):
            continue
        if n > 0 and math.isfinite(avg) and math.isfinite(sd):
            raw[c['id']] = (n, avg, sd)
    total = sum(n for n, _, _ in raw.values())
    if not total:
        return {}, (0.0, 0.0)
    e_all = sum(n * a for n, a, _ in raw.values()) / total
    v_all = sum(n * (sd * sd + (a - e_all) ** 2) for n, a, sd in raw.values()) / total
    out = {}
    for c, (n, a, sd) in raw.items():
        w = n / (n + PRIOR_N)
        out[c] = (w * a + (1 - w) * e_all, w * sd * sd + (1 - w) * v_all)
    return out, (e_all, v_all)


def series(trades: list[dict], expect: dict, default: tuple[float, float], window: int) -> list[dict]:
    """De la más vieja a la más nueva, tras cada cierre con `window` detrás: suma, y con cuánto para y vuelve en automático."""
    out = []
    for i in range(window, len(trades) + 1):
        sel = trades[i - window:i]
        pairs = [expect.get(t['cfg'], default) for t in sel]
        e, sd = sum(p[0] for p in pairs), GROUP * math.sqrt(sum(p[1] for p in pairs))
        out.append({'at': sel[-1]['at'], 'sum': sum(t['r'] for t in sel), 'stop': e - STOP_Z * sd, 'back': e - BACK_Z * sd})
    return out


def replay(points: list[dict], account: dict) -> dict:
    """¿En negro ahora? Repasa los cierres porque para y vuelve con números distintos. {'on', 'since' (cierre que lo puso)}."""
    auto = account.get('black_auto') is not False
    on, since = False, None
    for p in points:
        stop, back = (p['stop'], p['back']) if auto else (float(account['black_stop']), float(account['black_back']))
        if on and p['sum'] >= back:
            on, since = False, None
        elif not on and (p['sum'] < stop if auto else p['sum'] <= stop):
            on, since = True, p['at']
    return {'on': on, 'since': since}


def build(configs: list[dict], closed: list[dict], accounts: list[dict]) -> dict:
    """Estado completo, puro. `closed`: cerradas de Paper de la más nueva a la más vieja (RECENT_SQL)."""
    active = [c for c in configs if c.get('active')]
    paces = [float(c['avg_monthly_trades']) for c in active if c.get('avg_monthly_trades') is not None]
    monthly = sum(paces) / len(paces) * len(active) if paces else None
    window = size_light.auto_window(monthly, 1.0) or size_light.DEFAULTS['window']
    trades = []
    for t in reversed(closed):
        r = size_light.trade_r(t['pnl'], t['size'], t['entry_price'], paper_size.initial_sl(t))
        if r is not None:
            trades.append({'cfg': t['cfg'], 'at': t['exit_time'].isoformat() if t.get('exit_time') else None, 'r': r})
    expect, default = expectations(configs)
    ready = bool(expect)
    points = series(trades, expect, default, window)
    last = points[-1] if points else None
    out = {'window': window, 'have': min(len(trades), window), 'ready': ready,
           'sum': round(last['sum'], 2) if last else None,
           'stop': round(last['stop'], 1) if last and ready else None, 'back': round(last['back'], 1) if last and ready else None,
           'accounts': {}}
    for a in accounts:
        # en automático, sin resultados de backtest no se sabe qué es normal: no para
        out['accounts'][str(a['id'])] = replay(points if ready or a.get('black_auto') is False else [], a)
    return out


async def state(pool, now: float | None = None) -> dict:
    """Estado de todas las cuentas (repetido hasta CACHE_S segundos) y lo deja escrito para la pantalla."""
    now = time.monotonic() if now is None else now
    if _cache['state'] is not None and now - _cache['at'] < CACHE_S:
        return _cache['state']
    async with pool.acquire() as conn:
        configs = [dict(r) for r in await conn.fetch(CONFIGS_SQL)]
        closed = [dict(r) for r in await conn.fetch(RECENT_SQL, LOOK)]
        accounts = [dict(r) for r in await conn.fetch(ACCOUNTS_SQL)]
        new = build(configs, closed, accounts)
        await conn.execute(SAVE_SQL, KEY, json.dumps(new))
    old = (_cache['state'] or {}).get('accounts', {})
    for a in accounts:
        k, was = str(a['id']), old.get(str(a['id']), {}).get('on')
        if a.get('black_enabled') and was is not None and was != new['accounts'][k]['on']:
            logger.warning(f"[REAL] cuenta {k}: semáforo negro {'ENCENDIDO: no abre' if not was else 'apagado: vuelve a abrir'}"
                           f" (Paper suma {new['sum']:+.1f} en {new['window']})")
    _cache.update(at=now, state=new)
    return new


async def refresh(pool) -> None:
    """Al empezar el ciclo de Real: mantiene al día lo que muestra la pantalla. Nunca frena el ciclo."""
    try:
        await state(pool)
    except Exception as e:   # noqa: BLE001
        logger.warning(f"[REAL] semáforo negro sin calcular: {str(e)[:120]}")


async def block_reason(pool, account_id: int) -> str | None:
    """Motivo para no abrir (None = puede). Si no se puede calcular no impide operar: es un extra, no un límite de pérdida."""
    try:
        s = await state(pool)
        mine = s['accounts'].get(str(account_id)) or {}
    except Exception as e:   # noqa: BLE001
        logger.warning(f"[REAL] semáforo negro de la cuenta {account_id} sin leer ({str(e)[:120]}): se opera normal")
        return None
    return f"semáforo negro: Paper suma {s['sum']:+.1f} en sus últimas {s['window']}" if mine.get('on') else None
