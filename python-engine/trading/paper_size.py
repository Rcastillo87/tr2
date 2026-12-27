"""
p207 (D-135, dueño 26-dic): TAMAÑO de las operaciones de Paper, para que se parezca a lo que hace Real.
- Un solo riesgo por operación para todas las configuraciones (0,3 % por defecto; el del backtest, 1 %, no se usa).
- El mismo semáforo de Real (trading/size_light.py), con sus ajustes propios y mirando las cerradas de Paper.
Los ajustes viven en python_engine_state (clave KEY, JSON); los escribe Laravel (App\\Services\\PaperSize). Sin la clave, los de
por defecto. En automático cuenta los trades al mes de las configuraciones activas SIN el recorte de una posición por moneda:
Paper abre una por configuración. Solo operaciones nuevas.
"""
import json
import logging

from trading import size_light

logger = logging.getLogger(__name__)

KEY = 'paper_size'
DEFAULT_RISK = 0.3
RISK_LIMITS = (0.05, 2.0)   # App\Support\RealRisk::MIN / MAX

SETTINGS_SQL = ("SELECT (SELECT value FROM python_engine_state WHERE key = $1) AS value,"
                " (SELECT avg(avg_monthly_trades) * count(*) FROM paper_strategy_configs WHERE active) AS monthly")
# De la más nueva a la más vieja. pnl ya incluye la parte cerrada en el TP; `size` es siempre el de apertura.
RECENT_SQL = ("SELECT pnl, size, entry_price, side, sl, be_activated, trailing_applied, vol_widened,"
              " COALESCE(config_snapshot->>'signal_sl_pct', config_snapshot->>'sl_pct') AS sl_pct"
              " FROM paper_trades WHERE status = 'closed' AND exit_time IS NOT NULL ORDER BY exit_time DESC, id DESC LIMIT $1")


def initial_sl(t: dict) -> float | None:
    """SL con que abrió (Paper guarda el último): el % de la señal o el fijo. None si no se sabe (la misma regla de
    App\\Services\\TradeChart::initialSl)."""
    if t.get('vol_widened'):
        return None
    try:
        pct = float(t['sl_pct'])
    except (KeyError, TypeError, ValueError):
        pct = 0.0
    if pct > 0:
        return float(t['entry_price']) * (1 + (1 if t['side'] == 'short' else -1) * pct / 100)
    return None if t.get('be_activated') or t.get('trailing_applied') else float(t['sl'])


def parse(value: str | None) -> dict:
    """Ajustes guardados; lo que falte o no sirva queda en el valor por defecto (nunca impide operar)."""
    try:
        d = json.loads(value) if value else {}
    except ValueError:
        logger.warning(f"[PAPER] ajustes de tamaño ilegibles ({KEY}): se usan los de por defecto")
        d = {}
    d = d if isinstance(d, dict) else {}
    try:
        risk = float(d.get('risk_pct'))
    except (TypeError, ValueError):
        risk = DEFAULT_RISK
    return {**d, 'risk_pct': risk if RISK_LIMITS[0] <= risk <= RISK_LIMITS[1] else DEFAULT_RISK}


async def current(pool) -> tuple[float, dict]:
    """(riesgo base %, escalón del semáforo) para la próxima operación. Si algo falla, riesgo por defecto y ×1."""
    try:
        async with pool.acquire() as conn:
            row = await conn.fetchrow(SETTINGS_SQL, KEY)
            row = dict(row) if row else {}
            conf = parse(row.get('value'))
            cfg = size_light.settings({**conf, 'size_light_monthly': row.get('monthly')}, one_per_coin=1.0)
            if not cfg['enabled']:
                return conf['risk_pct'], size_light.level([], cfg)
            rows = [dict(r) for r in await conn.fetch(RECENT_SQL, int(cfg['window']) * 3)]
        return conf['risk_pct'], size_light.level(
            [size_light.trade_r(t['pnl'], t['size'], t['entry_price'], initial_sl(t)) for t in rows], cfg)
    except Exception as e:   # noqa: BLE001 - el tamaño nunca impide operar
        logger.warning(f"[PAPER] tamaño sin leer ({str(e)[:120]}): {DEFAULT_RISK} % sin semáforo")
        return DEFAULT_RISK, {'mult': 1.0, 'level': 'normal', 'total': None, 'n': 0}
