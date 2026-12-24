"""
p198 (D-123): GET /v1/trade-indicators/{module}/{trade_id}. Indicadores de la estrategia de una operación para su gráfica.
Solo lectura; lo pide Laravel, que ya comprobó que es administración y, en Real, que la cuenta es suya. El cálculo va en un
hilo y de a uno: el motor sigue atendiendo los ticks de Real.
"""
import asyncio
import logging
from datetime import datetime, timedelta, timezone

from fastapi import APIRouter, HTTPException

from collectors.bars import bars_frame
from collectors.broker_resolver import interval_delta
from db import get_pool as shared_get_pool
from trading import trade_indicators as ti

logger = logging.getLogger(__name__)
router = APIRouter()
_slot = asyncio.Semaphore(1)
TABLES = {'paper': 'paper_trades', 'real': 'real_trades'}



def _as_utc(t: datetime) -> datetime:
    return t.replace(tzinfo=timezone.utc) if t.tzinfo is None else t.astimezone(timezone.utc)


@router.get("/trade-indicators/{module}/{trade_id}")
async def trade_indicators(module: str, trade_id: int):
    table = TABLES.get(module)
    if table is None:
        raise HTTPException(404, 'módulo desconocido')
    pool = await shared_get_pool('live')
    async with pool.acquire() as conn:
        t = await conn.fetchrow(
            f"SELECT t.symbol, t.interval, t.side, t.entry_time, t.exit_time, t.config_snapshot, c.params->>'strategy_code' AS live_code"
            f" FROM {table} t LEFT JOIN paper_strategy_configs c ON c.id = t.paper_strategy_config_id WHERE t.id = $1", trade_id)
        if t is None:
            raise HTTPException(404, 'operación no encontrada')
        step = interval_delta(t['interval'])
        now = datetime.now(timezone.utc)
        entry = _as_utc(t['entry_time'])
        end = min(now, _as_utc(t['exit_time']) + step * ti.AFTER) if t['exit_time'] else now
        rows = await conn.fetch(
            "SELECT time, open, high, low, close, volume FROM ohlcv_data WHERE broker = 'bybit' AND symbol = $1 AND interval = $2"
            " AND time >= $3 AND time <= $4 ORDER BY time DESC LIMIT $5",
            t['symbol'], str(t['interval']), entry - step * (ti.WARMUP + 1), end - step if end == now else end, ti.MAX_BARS)
    if len(rows) < 30:
        raise HTTPException(422, 'no hay velas suficientes guardadas')
    params = ti.snapshot_params(dict(t))
    if not params['strategy_code'].strip():
        raise HTTPException(422, 'la operación no guardó el código de su estrategia')
    df = bars_frame(rows, f'indicadores {module} #{trade_id}').sort_values('time').reset_index(drop=True)
    try:
        async with _slot:
            return await asyncio.to_thread(ti.compute, params, df, t['side'], int(entry.timestamp()), int(step / timedelta(seconds=1)))
    except Exception as e:   # noqa: BLE001 — un fallo de la estrategia solo deja la gráfica sin indicadores
        logger.warning(f"[INDICADORES] {module} #{trade_id}: {type(e).__name__}: {str(e)[:200]}")
        raise HTTPException(422, f'la estrategia no se pudo calcular ({type(e).__name__})') from e
