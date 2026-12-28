"""
Real Trader V1
Ejecuta ordenes reales en Bybit usando las mismas estrategias y parametros
que paper trading. La logica de señales es identica — solo cambia la capa
de ejecucion (ordenes reales en lugar de filas en DB simuladas).

Flujo por suscripcion activa:
  1. Verificar que no hay posicion abierta (DB + Bybit)
  2. Generar señal con la misma estrategia/params de paper_strategy_configs
  3. Consultar balance real en Bybit
  4. Calcular tamaño de posicion con balance real
  5. Colocar orden MARKET en Bybit
  6. Confirmar ejecucion (status = Filled)
  7. Guardar en real_trades con order_id, balance_before, etc.

Cierre de posiciones:
  1. Monitorear precios vs SL/TP/BE/tiempo
  2. Colocar orden MARKET de cierre en Bybit
  3. Confirmar ejecucion
  4. Actualizar real_trades con balance_after, comision, net_pnl
"""

import asyncpg
import asyncio
import httpx
import json
import logging
import math
import os
import time
import uuid
from datetime import datetime, timedelta, timezone
from zoneinfo import ZoneInfo
from dotenv import load_dotenv

import pandas as pd

from trading.bybit_client import bybit_sign
from collectors.bars import bars_frame
from collectors.broker_resolver import closed_bars, final_closed_bars, interval_delta, pending_text, resolve_live_broker
from indicators.regime_indicators import calculate_atr, calculate_adx, calculate_bb_width, classify_regime
from backtesting.strategies.loader import build_strategy
from backtesting import auto_levels
from backtesting.strategies.base_strategy import opposite_exit_rule, NATIVE_TRAILING_MIN_BUFFER_PCT, tp1_partial_fraction
from backtesting.exit_reasons import STOP_LOSS, stop_exit_reason
from trading.broker_events import emit_event
from trading import black_light, size_light

load_dotenv()
logger = logging.getLogger(__name__)

DB_DSN = f"postgresql://{os.getenv('DB_USER')}:{os.getenv('DB_PASSWORD')}@{os.getenv('DB_HOST')}:{os.getenv('DB_PORT')}/{os.getenv('DB_NAME')}"

BYBIT_MAINNET = os.getenv('BYBIT_BASE_URL', 'https://api.bybit.com')
BYBIT_DEMO_URL = os.getenv('BYBIT_DEMO_URL', 'https://api-demo.bybit.com')  # Bybit Demo Trading (precios reales)
MAX_PAGES = 10   # páginas de Bybit por consulta paginada (C5-01: si quedan más, la respuesta es «no sé»)


def compute_native_trailing_params(entry_price, side, trailing_distance_pct,
                                   buffer_pct=NATIVE_TRAILING_MIN_BUFFER_PCT / 100):
    """
    Calcula trailingStop (distancia en precio absoluto, no %) y activePrice
    (nivel donde arma el trailing nativo de Bybit) a partir del
    trailing_distance_pct configurado en la estrategia.

    activePrice queda mas favorable que el precio de ENTRADA por buffer_pct
    (default 0.3%, subido desde 0.05% el 2026-07-06: con 0.05% el ruido
    normal de precio en los primeros segundos post-apertura cruzaba el
    umbral casi de inmediato, armando el trailing practicamente en la
    entrada y anulando el margen real que la estrategia pretendia dar —
    confirmado empiricamente contra Bybit Demo, ver sesion de diagnostico).
    Configurable desde 2026-07-08 via trailing_activation_buffer_pct en los
    params de la estrategia (mismo campo que usa el motor de backtesting
    para simular este mismo comportamiento) — se sincronizan solos, si se
    cambia el default en el form de backtesting real lo hereda automatico.
    Confirmado contra Bybit testnet: activePrice se valida contra el precio
    de entrada de la posicion, no contra el precio de mercado actual.
    """
    trailing_stop_price = entry_price * (trailing_distance_pct / 100)
    if side == 'long':
        active_price = entry_price * (1 + buffer_pct)
    else:
        active_price = entry_price * (1 - buffer_pct)
    return round(trailing_stop_price, 8), round(active_price, 8)

def native_trailing_waits(strategy, partial_planned: bool) -> bool:
    """
    p141 (D-1): con trailing fijo (nativo de Bybit) y «trailing solo para el resto» (trailing_after_tp1), el trailing NO
    se arma al abrir si la operación tiene orden parcial en el TP: se arma cuando esa parte se llena, como el backtest y
    Paper (el trailing empieza después del cierre parcial). Antes Bybit lo movía desde la apertura.
    """
    return (getattr(strategy, 'trailing_mode', None) == 'fixed' and bool(getattr(strategy, 'trailing_after_tp1', False))
            and partial_planned)


# p141 (S-1): el trailing del bot (ATR/escalonado) mira también los máximos/mínimos de las velas de 1m CERRADAS de los
# últimos minutos (el monitor corre cada minuto; 3 cubren un ciclo perdido), como backtest y Paper, que lo mueven con la
# mecha de cada minuto. Antes solo veía el precio del momento y perdía los picos.
TRAIL_LOOKBACK = timedelta(minutes=3)

# Circuit breaker: pausar cuenta tras N errores consecutivos de API
CIRCUIT_BREAKER_THRESHOLD = 3

# Límites de riesgo: el mes se cuenta en hora de Bogotá
RISK_TZ = ZoneInfo('America/Bogota')
_MONTHLY_NOTIFIED: set = set()
_UNPROTECTED_NOTIFIED: set = set()   # C6-03: (cuenta, operación) ya avisadas como dudosas sin poder protegerse
PROVISIONAL_SL_PCT = 0.02            # D-13: SL provisional de la orden de apertura (place_market_order)


def risk_limit_options_enabled() -> bool:
    """D-66 / D-49: interruptor general de la pausa por pérdida y de «sin límite» (RISK_LIMIT_OPTIONS_ENABLED en el
    .env del motor; por defecto encendido). Apagado: los límites funcionan como antes de p111 en todas las cuentas."""
    return os.getenv('RISK_LIMIT_OPTIONS_ENABLED', 'true').strip().lower() not in ('0', 'false', 'no', 'off')


def _bogota(ts: datetime) -> str:
    """Instante UTC sin tz (como se guarda) en hora de Bogotá, para los mensajes: «13-nov 10:00»."""
    months = ('ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic')
    local = ts.replace(tzinfo=timezone.utc).astimezone(RISK_TZ)
    return f"{local.day}-{months[local.month - 1]} {local:%H:%M}"

# Comisión taker de Bybit por lado (cierres hechos por el bot). Los cierres detectados
# en Bybit usan su closedPnl, que ya trae las comisiones reales descontadas.
BYBIT_TAKER_FEE = 0.00055  # 0.055%
# closed-pnl tras el Filled de un cierre: intentos y espera entre ellos (Bybit lo indexa unos segundos después)
CLOSED_PNL_TRIES  = 3
CLOSED_PNL_WAIT_S = 2

# El SL debe quedar al menos este margen ANTES del precio de liquidación (la liquidación usa el precio
# de marca; el SL, el último precio: con el SL pegado a la liquidación, la liquidación puede ganar).
LIQ_BUFFER = 0.005

# Estados finales de una orden sin ejecución
ORDER_DEAD_STATUSES = ('Rejected', 'Cancelled', 'Deactivated')
# C5-16 (p95): operaciones en estado dudoso (la posición puede estar viva en Bybit sin que TR2 lo sepa con certeza).
# Mientras la cuenta tenga una, no abre nada (D-50); las abiertas se siguen gestionando.
# C5-07 (p100): tipo de huérfana con una marca fija al comienzo de error_message (no con el texto del mensaje).
#   cierre   = la posición ya cerró en Bybit y falta el closed-pnl: la conciliación reintenta la liquidación;
#   apertura = no se sabe si la orden quedó viva: la conciliación busca la posición o la orden.
ORPHAN_CLOSE_TAG = '[huerfana:cierre]'
ORPHAN_OPEN_TAG = '[huerfana:apertura]'
_LEGACY_CLOSE_TEXT = 'no se pudo obtener pnl real'   # filas anteriores a p100 (sin marca)


def orphan_message(kind: str, detail: str) -> str:
    """error_message de una operación que pasa a 'orphaned' (kind: 'close' o 'open'). La de cierre conserva además el
    texto anterior, para que el código previo a p100 (p100_revertir.sh) la siga reconociendo."""
    if kind == 'close':
        return f"{ORPHAN_CLOSE_TAG} {detail} ({_LEGACY_CLOSE_TEXT})"
    return f"{ORPHAN_OPEN_TAG} {detail}"


def is_close_orphan(trade: dict) -> bool:
    """Huérfana de cierre (con la marca de p100, o el texto de las filas anteriores)."""
    msg = trade.get('error_message') or ''
    return msg.startswith(ORPHAN_CLOSE_TAG) or (not msg.startswith(ORPHAN_OPEN_TAG) and _LEGACY_CLOSE_TEXT in msg)


UNRESOLVED_SQL = ("(status = 'orphaned' OR (status = 'pending_open' AND created_at < now() - interval '3 minutes'))")


def executed_qty(order: dict | None) -> float:
    """C5-14 (p95): cantidad que Bybit ya ejecutó de una orden (cumExecQty). Una orden 'Cancelled' puede tenerla
    (market parcialmente llena y cancelado el resto): entonces SÍ hubo posición."""
    try:
        return float((order or {}).get('cumExecQty') or 0)
    except (TypeError, ValueError):
        return 0.0

# Rechazos de /v5/order/create con tratamiento propio (confirmados en Bybit Demo)
ORDER_LINK_DUPLICATE = 110072    # el orderLinkId ya existe: la orden se creó antes, se devuelve esa
ORDER_FINAL_REJECTS = {110017}   # reduceOnly con la posición en cero: reintentar no cambia nada
# Claves rechazadas: inválida, firma, sin permisos, IP no permitida, expirada
BYBIT_AUTH_FAIL_CODES = {10003, 10004, 10005, 10010, 33004}


# ─────────────────────────────────────────────────────────────────
# Cliente Bybit autenticado
# ─────────────────────────────────────────────────────────────────

# Tamaño mínimo y paso de cada moneda (REAL-11): casi nunca cambian, se guardan 6 h por entorno y moneda.
# Si Bybit falla se usa el último dato real; sin ninguno, no se opera (nunca un valor inventado).
LOT_CACHE_TTL_SECONDS = 6 * 3600
_LOT_CACHE: dict[tuple[str, str], tuple[float, float, float]] = {}
# Paso de precio (priceFilter.tickSize) por (base_url, símbolo); se llena con la misma consulta que el lote.
_TICK_CACHE: dict[tuple[str, str], float] = {}
# Bybit responde 34040 «not modified» cuando el SL/TP pedido, redondeado a su paso de precio, ya es el vigente.
BYBIT_NOT_MODIFIED = 34040


def floor_to_step(qty: float, step: float) -> float:
    """Redondea hacia abajo al paso de Bybit sin perder un paso por error de coma flotante (0.3 / 0.1 = 2.999…)."""
    if step <= 0:
        return qty
    decimals = max(0, -int(math.floor(math.log10(step))))
    return round(math.floor(qty / step + 1e-9) * step, decimals)


def partial_plan(size: float, frac: float | None, min_qty: float, qty_step: float) -> float | None:
    """D-73: tamaño que se cierra en el TP (al paso de Bybit). None = no se puede partir (la parte o el resto quedan bajo
    el mínimo de la moneda): la operación usa el TP de siempre, que cierra todo."""
    if frac is None or size <= 0:
        return None
    part = floor_to_step(size * frac, qty_step)
    rest = floor_to_step(size - part, qty_step)
    return part if part >= min_qty and rest >= min_qty and part > 0 and rest > 0 else None


def round_to_tick(price: float, tick: float | None) -> float:
    """Precio al paso de Bybit (el más cercano)."""
    if not tick or tick <= 0:
        return round(price, 8)
    decimals = max(0, -int(math.floor(math.log10(tick)))) + 1
    return round(round(price / tick) * tick, decimals)


# D-76 (dueño, 30-nov): Real no abre una señal vencida. Backtest y Paper entran al abrir la vela siguiente a la señal;
# Real puede llegar tarde (límite de abiertas, cuenta en pausa, suscripción recién activada: SOL 24-nov entró 4 h tarde,
# con el movimiento ya hecho, y perdió donde Paper ganó). Vencida = más de SIGNAL_MAX_AGE_MIN minutos después del cierre
# de la vela, o el precio ya recorrió más de SIGNAL_MAX_TP_FRACTION del camino al TP. En contra sí abre (decisión del
# dueño: si la tendencia se mantiene, el precio peor para la señal es mejor entrada).
SIGNAL_MAX_AGE_MIN = 10
SIGNAL_MAX_TP_FRACTION = 0.25


def stale_signal_reason(candle_close: datetime, now: datetime, ref_price: float, price: float, side: str,
                        tp_pct: float | None) -> str | None:
    """D-76: motivo por el que la señal ya no se abre, o None. candle_close/now en UTC sin tz; ref_price = cierre de la
    vela de la señal (≈ apertura de la siguiente, donde entran backtest y Paper); tp_pct = TP de la señal (%)."""
    age_min = (now - candle_close).total_seconds() / 60
    if age_min > SIGNAL_MAX_AGE_MIN:
        return (f"señal vencida: {age_min:.0f} min después del cierre de la vela "
                f"(máximo {SIGNAL_MAX_AGE_MIN})")
    if tp_pct and tp_pct > 0 and ref_price > 0:
        moved = (price - ref_price) if side == 'long' else (ref_price - price)
        frac = moved / (ref_price * tp_pct / 100)
        if frac > SIGNAL_MAX_TP_FRACTION:
            return (f"señal vencida por precio: ya recorrió {frac * 100:.0f} % del camino al TP "
                    f"(máximo {SIGNAL_MAX_TP_FRACTION * 100:.0f} %; señal {ref_price:g}, ahora {price:g})")
    return None


TP1_DONE_STATUSES = ('Filled', 'PartiallyFilledCanceled')
TP1_LOST_STATUSES = ('Rejected', 'Cancelled', 'Deactivated')


def close_figures(side: str, entry: float, exit_price: float, size: float, balance_before: float | None,
                  bybit_net: float | None) -> dict:
    """
    Cifras de un cierre Real. Con closedPnl de Bybit (bybit_net) el neto es el suyo, que ya descuenta comisiones de
    entrada y salida y funding: costos = bruto - neto. Sin él, comisión taker estimada (entrada + salida).
    pnl_pct es NETO sobre el saldo previo, como en Paper (N-06).
    """
    leg = (exit_price - entry) * size if side == 'long' else (entry - exit_price) * size
    pnl = leg
    if bybit_net is not None:
        net = float(bybit_net)
        commission = pnl - net
    else:
        commission = (entry + exit_price) * size * BYBIT_TAKER_FEE
        net = pnl - commission
    pct = net / balance_before * 100 if balance_before else 0.0
    return {'pnl': round(pnl, 4), 'net_pnl': round(net, 4), 'commission': round(commission, 6),
            'pnl_pct': round(pct, 4), 'source': 'bybit' if bybit_net is not None else 'estimado'}


def fee_breakdown(history: list[dict], costs: float) -> dict:
    """
    Desglose de los costos (bruto - neto) cuando Bybit informa openFee/closeFee en el closed-pnl: comisiones y,
    por diferencia, funding. Sin esos campos no se inventa el reparto ({}).
    """
    try:
        fees = sum(float(h['openFee']) + float(h['closeFee']) for h in history) if history else None
    except (KeyError, TypeError, ValueError):
        fees = None
    if fees is None:
        return {}
    return {'fees': round(fees, 6), 'funding': round(costs - fees, 6)}


def epoch_ms(t: datetime) -> int:
    """Milisegundos epoch de una hora de la DB (timestamp sin tz = UTC), como los pide la API de Bybit."""
    return int((t.replace(tzinfo=timezone.utc) if t.tzinfo is None else t).timestamp() * 1000)


def bybit_close_time(history: list[dict]) -> datetime | None:
    """Hora del cierre según Bybit (UTC sin tz): el último tramo del closed-pnl (updatedTime, o createdTime).
    None si ningún tramo trae una hora válida (quien llama usa ahora)."""
    stamps = []
    for h in history:
        try:
            ms = int(h.get('updatedTime') or h.get('createdTime') or 0)
        except (TypeError, ValueError):
            continue
        if ms > 0:
            stamps.append(ms)
    if not stamps:
        return None
    return datetime.fromtimestamp(max(stamps) / 1000, tz=timezone.utc).replace(tzinfo=None)


# R-16 (p70): qué disparó la orden de cierre según Bybit (historial de órdenes). stopOrderType manda; createType es el
# respaldo. Lo que no está aquí (cierre manual, liquidación, desconocido) cae a la regla por precio.
_STOP_ORDER_REASON = {
    'TakeProfit': 'take_profit_1', 'PartialTakeProfit': 'take_profit_1',
    'StopLoss': 'stop_loss', 'PartialStopLoss': 'stop_loss',
    'TrailingStop': 'trailing_stop',
}
_CREATE_TYPE_REASON = {
    'CreateByTakeProfit': 'take_profit_1', 'CreateByPartialTakeProfit': 'take_profit_1',
    'CreateByStopLoss': 'stop_loss', 'CreateByPartialStopLoss': 'stop_loss',
    'CreateByTrailingStop': 'trailing_stop', 'CreateByTrailingProfit': 'trailing_stop',   # Bybit usa este (p70: #93)
}


def close_trigger_reason(order: dict | None, trailing_applied: bool = False, trade: dict | None = None) -> str | None:
    """Motivo de salida según la orden de cierre de Bybit; None si Bybit no lo dice (se usa el precio).
    Un StopLoss de Bybit se nombra con la regla común (D-40): 'trailing_stop' si el trailing del bot había movido el SL,
    'break_even' si el break-even lo había llevado a la entrada (o mejor), 'stop_loss' si no."""
    if not order:
        return None
    reason = _STOP_ORDER_REASON.get(order.get('stopOrderType') or '') or _CREATE_TYPE_REASON.get(order.get('createType') or '')
    if reason == STOP_LOSS:
        if trade is not None:
            return stop_exit_reason(trade['side'], trade['sl'], trade['entry_price'], bool(trade.get('be_activated')),
                                    bool(trade.get('trailing_applied')))
        if trailing_applied:
            return 'trailing_stop'
    return reason


def last_close_order_id(history: list[dict]) -> str | None:
    """orderId del último tramo del closed-pnl (el que terminó de cerrar la posición)."""
    best, best_ms = None, -1
    for h in history:
        try:
            ms = int(h.get('updatedTime') or h.get('createdTime') or 0)
        except (TypeError, ValueError):
            continue
        if h.get('orderId') and ms >= best_ms:
            best, best_ms = h['orderId'], ms
    return best


class BybitAPIError(Exception):
    """Error real de comunicacion con la API de Bybit (HTTP/retCode/red).
    Distinto de 'no hay posicion' — nunca debe interpretarse como cierre."""
    pass


class BybitClient:

    def __init__(self, api_key: str, api_secret: str, account_type: str = 'real'):
        self.api_key    = api_key
        self.api_secret = api_secret
        self.base_url   = BYBIT_DEMO_URL if account_type == 'demo' else BYBIT_MAINNET
        self.last_order_error: str | None = None   # motivo del último rechazo (para el aviso)

    async def get_closed_pnl_history(self, symbol, entry_price_hint, since_time_ms, limit=20, end_time_ms=None,
                                     strict=False):
        """
        Trae el historial de cierres de Bybit para este simbolo, filtrado a
        los que pertenecen a ESTA posicion especifica (mismo precio de
        entrada, cerrados despues de since_time_ms). Usado para capturar
        TODOS los tramos cuando Bybit divide el cierre en varias ordenes
        por iliquidez, en vez de quedarnos solo con el ultimo tramo.

        strict=True (C5-01, libro de ejecuciones): recorre todas las páginas (cursor) y devuelve None si Bybit falla o
        quedan páginas sin leer, para no confundir un error con «no hay cierres». Sin strict, como siempre ([] si falla).
        """
        if strict:
            return await self._closed_pnl_all(symbol, entry_price_hint, since_time_ms, limit, end_time_ms)
        params = {"category": "linear", "limit": str(limit), "symbol": symbol}
        if end_time_ms:
            # Sin ventana Bybit responde solo los últimos 7 días; con ventana, como máximo 7 días hasta end_time_ms (R-16)
            params.update(startTime=str(max(int(since_time_ms), int(end_time_ms) - 7 * 86_400_000 + 1000)),
                          endTime=str(int(end_time_ms)))
        query_string = "&".join(f"{k}={v}" for k, v in sorted(params.items()))
        headers = self._sign(params)
        try:
            async with httpx.AsyncClient(timeout=10) as client:
                r = await client.get(
                    f"{self.base_url}/v5/position/closed-pnl?{query_string}",
                    headers=headers,
                )
            data = r.json()
            if data.get("retCode") != 0:
                retmsg_hist = data.get("retMsg")
                logger.error(f"[BYBIT] get_closed_pnl_history error: {retmsg_hist}")
                return []

            return [i for i in data.get("result", {}).get("list", [])
                    if self._closed_pnl_match(i, entry_price_hint, since_time_ms)]
        except Exception as e:
            logger.error(f"[BYBIT] get_closed_pnl_history exception: {e}")
            return []

    @staticmethod
    def _closed_pnl_match(item: dict, entry_price_hint, since_time_ms) -> bool:
        """El cierre es de esta posición: misma entrada (± 0,05 %) y creado desde since_time_ms."""
        try:
            item_entry = float(item.get("avgEntryPrice", 0))
            item_time = int(item.get("createdTime", 0))
        except (TypeError, ValueError):
            return False
        return item_time >= since_time_ms and not (
            entry_price_hint > 0 and abs(item_entry - entry_price_hint) / entry_price_hint > 0.0005)

    async def _closed_pnl_all(self, symbol, entry_price_hint, since_time_ms, limit, end_time_ms) -> list[dict] | None:
        """C5-01: closed-pnl con todas las páginas; None = no se pudo saber (error o páginas sin leer)."""
        out, cursor = [], None
        for _ in range(MAX_PAGES):
            params = {'category': 'linear', 'limit': str(min(int(limit), 100)), 'symbol': symbol}
            if end_time_ms:
                params.update(startTime=str(max(int(since_time_ms), int(end_time_ms) - 7 * 86_400_000 + 1000)),
                              endTime=str(int(end_time_ms)))
            if cursor:
                params['cursor'] = cursor
            try:
                data = (await self._signed_get('/v5/position/closed-pnl', params)).json()
            except Exception as e:   # noqa: BLE001
                logger.warning(f"[BYBIT] closed-pnl {symbol}: {e}")
                return None
            if data.get('retCode') != 0:
                logger.warning(f"[BYBIT] closed-pnl {symbol}: {data.get('retMsg')}")
                return None
            result = data.get('result') or {}
            out += [i for i in (result.get('list') or []) if self._closed_pnl_match(i, entry_price_hint, since_time_ms)]
            cursor = result.get('nextPageCursor')
            if not cursor:
                return out
        logger.warning(f"[BYBIT] closed-pnl {symbol}: más de {MAX_PAGES} páginas; respuesta incompleta")
        return None

    async def get_executions(self, symbol: str, order_id: str, start_ms: int, end_ms: int) -> list[dict] | None:
        """
        MEJ-004 (p89): ejecuciones (fills) de UNA orden, de GET /v5/execution/list (solo lectura). La ventana
        start_ms..end_ms (≤ 7 días, la máxima que acepta Bybit) debe contener la orden; se pagina con cursor.
        None = no se pudo consultar o quedaron páginas sin leer (se reintenta después); [] = Bybit no tiene ejecuciones
        de esa orden en la ventana.
        """
        out, cursor = [], None
        for _ in range(MAX_PAGES):   # 10 páginas de 100: una orden nunca tiene tantas partes
            params = {'category': 'linear', 'symbol': symbol, 'orderId': order_id, 'limit': '100',
                      'startTime': str(int(start_ms)), 'endTime': str(int(min(end_ms, start_ms + 7 * 86_400_000 - 1000)))}
            if cursor:
                params['cursor'] = cursor
            try:
                data = (await self._signed_get('/v5/execution/list', params)).json()
            except Exception as e:   # noqa: BLE001
                logger.warning(f"[BYBIT] get_executions {symbol} {order_id}: {e}")
                return None
            if data.get('retCode') != 0:
                logger.warning(f"[BYBIT] get_executions {symbol} {order_id}: {data.get('retMsg')}")
                return None
            result = data.get('result') or {}
            out += [e for e in (result.get('list') or []) if e.get('orderId') == order_id]
            cursor = result.get('nextPageCursor')
            if not cursor:
                return out
        logger.warning(f"[BYBIT] get_executions {symbol} {order_id}: más de {MAX_PAGES} páginas; respuesta incompleta")
        return None   # C5-01: quedó cursor: incompleto = «no sé», nunca «completo»

    async def get_market_price(self, symbol: str) -> float | None:
        """Obtiene precio actual usando la URL de la cuenta (Demo Trading o real)."""
        try:
            async with httpx.AsyncClient(timeout=10) as client:
                r = await client.get(
                    f'{self.base_url}/v5/market/tickers',
                    params={'category': 'linear', 'symbol': symbol}
                )
                data = r.json()
                tickers = data.get('result', {}).get('list', [])
                if tickers:
                    return float(tickers[0]['lastPrice'])
        except Exception as e:
            logger.error(f"[BYBIT] Error obteniendo precio {symbol}: {e}")
        return None

    def _sign(self, params: dict) -> dict:
        """Firma para requests GET. Delega la firma HMAC a bybit_sign (bybit_client.py) -
        antes esta formula estaba duplicada aca y en broker.py por separado."""
        query_string = '&'.join(f'{k}={v}' for k, v in sorted(params.items()))
        headers = bybit_sign(self.api_key, self.api_secret, query_string, recv_window='10000')
        headers['Content-Type'] = 'application/json'
        return headers

    async def _signed_get(self, path: str, params: dict, timeout: float = 10) -> httpx.Response:
        """
        GET firmado. El query string se arma UNA vez (ordenado) y se usa tanto para firmar como en la URL:
        con params= httpx respeta el orden del dict y la firma no coincidía (Bybit la rechazaba).
        """
        query = '&'.join(f'{k}={v}' for k, v in sorted(params.items()))
        headers = self._sign(params)
        async with httpx.AsyncClient(timeout=timeout) as client:
            return await client.get(f'{self.base_url}{path}?{query}', headers=headers)

    def _sign_body(self, body: dict) -> dict:
        """Firma para requests con body JSON (POST). Delega la firma HMAC a bybit_sign."""
        body_str = json.dumps(body, separators=(',', ':'), ensure_ascii=True)
        headers = bybit_sign(self.api_key, self.api_secret, body_str, recv_window='10000')
        headers['Content-Type'] = 'application/json'
        return headers

    @staticmethod
    def _positive(value) -> float | None:
        try:
            v = float(value)
        except (TypeError, ValueError):
            return None
        return v if v > 0 else None

    async def get_balance(self) -> float | None:
        """
        Capital base para dimensionar (REAL-06): saldo REALIZADO de la cuenta UNIFIED, la misma base que el backtest
        (balance × riesgo % / distancia al SL). A propósito NO es el saldo libre (totalAvailableBalance): con
        posiciones abiertas ese saldo baja y cada entrada nueva saldría más chica que en el backtest; si falta
        margen, Bybit rechaza la orden y llega el aviso open_rejected.
          1. walletBalance de USDT (saldo realizado del colateral USDT).
          2. Si USDT no tiene saldo (colateral en otra moneda): totalWalletBalance de la cuenta (USD, realizado).
        availableToWithdraw no se usa: Bybit lo devuelve vacío en cuentas unificadas desde 2025-01-09.
        None = no se pudo saber; 0.0 = la cuenta no tiene saldo.
        """
        params = {'accountType': 'UNIFIED', 'coin': 'USDT'}
        try:
            r = await self._signed_get('/v5/account/wallet-balance', params)
            if not r.text or r.status_code in (401, 403):
                logger.error(f"[BYBIT] get_balance auth error: HTTP {r.status_code}")
                return None
            data = r.json()
            if data.get('retCode') != 0:
                logger.error(f"[BYBIT] get_balance error: {data.get('retMsg')}")
                return None
            accounts = (data.get('result') or {}).get('list') or []
            if not accounts:
                return None
            account = accounts[0]
            usdt = next((c for c in account.get('coin') or [] if c.get('coin') == 'USDT'), {})
            balance = self._positive(usdt.get('walletBalance'))
            if balance is not None:
                return balance
            total = self._positive(account.get('totalWalletBalance'))
            if total is not None:
                logger.warning(f"[BYBIT] get_balance: USDT sin saldo, se usa totalWalletBalance={total} (otro colateral)")
                return total
            return 0.0
        except Exception as e:
            logger.error(f"[BYBIT] get_balance exception: {e}")
            return None

    async def check_auth(self) -> tuple[bool | None, str]:
        """
        ¿Bybit acepta las claves? (True, '') | (False, motivo) | (None, motivo) si no se pudo saber
        (red, Bybit caído): None nunca cambia el estado de las claves.
        """
        try:
            r = await self._signed_get('/v5/account/wallet-balance', {'accountType': 'UNIFIED', 'coin': 'USDT'})
        except Exception as e:
            return None, f'sin respuesta de Bybit: {e!r}'[:200]
        if r.status_code in (401, 403):
            return False, f'HTTP {r.status_code}'
        try:
            data = r.json()
        except ValueError:
            return None, f'respuesta no válida de Bybit (HTTP {r.status_code})'
        code = data.get('retCode')
        if code == 0:
            return True, ''
        reason = f"{data.get('retMsg')} (code {code})"
        return (False, reason) if code in BYBIT_AUTH_FAIL_CODES else (None, reason)

    async def get_api_key_info(self) -> dict | None:
        """`result` de GET /v5/user/query-api (permisos y vencimiento de la clave). None si no se pudo saber."""
        try:
            r = await self._signed_get('/v5/user/query-api', {})
            data = r.json()
        except Exception as e:
            logger.error(f"[BYBIT] get_api_key_info exception: {e}")
            return None
        if data.get('retCode') != 0:
            logger.error(f"[BYBIT] get_api_key_info error: {data.get('retMsg')} (code {data.get('retCode')})")
            return None
        return data.get('result') or None

    async def get_equity(self) -> float | None:
        """Patrimonio de la cuenta UNIFIED (totalEquity; si no, el equity de USDT). Base del límite mensual."""
        try:
            r = await self._signed_get('/v5/account/wallet-balance', {'accountType': 'UNIFIED', 'coin': 'USDT'})
            data = r.json()
        except Exception as e:
            logger.error(f"[BYBIT] get_equity exception: {e}")
            return None
        if data.get('retCode') != 0:
            logger.error(f"[BYBIT] get_equity error: {data.get('retMsg')}")
            return None
        accounts = (data.get('result') or {}).get('list') or []
        if not accounts:
            return None
        for value in (accounts[0].get('totalEquity'),
                      next((c.get('equity') for c in accounts[0].get('coin', []) if c.get('coin') == 'USDT'), None)):
            try:
                if value not in (None, '') and float(value) > 0:
                    return float(value)
            except (TypeError, ValueError):
                continue
        return None

    async def get_lot_size(self, symbol: str) -> tuple[float, float] | None:
        """
        (minOrderQty, qtyStep) reales de la moneda (REAL-11). Caché de 6 h; si Bybit falla, el último dato real
        conocido; si nunca se obtuvo, None (quien abre no envía la orden).
        """
        key = (self.base_url, symbol)
        cached = _LOT_CACHE.get(key)
        now = time.time()
        if cached and now - cached[2] < LOT_CACHE_TTL_SECONDS:
            return cached[0], cached[1]
        try:
            async with httpx.AsyncClient(timeout=10) as client:
                r = await client.get(
                    f'{self.base_url}/v5/market/instruments-info',
                    params={'category': 'linear', 'symbol': symbol},
                )
            data = r.json()
            items = (data.get('result') or {}).get('list') or [] if data.get('retCode') == 0 else []
            lot = items[0].get('lotSizeFilter', {}) if items else {}
            tick = float((items[0].get('priceFilter') or {}).get('tickSize') or 0) if items else 0.0
            if tick > 0:
                _TICK_CACHE[key] = tick
            min_qty = float(lot.get('minOrderQty') or 0)
            qty_step = float(lot.get('qtyStep') or min_qty or 0)
            if min_qty > 0 and qty_step > 0:
                _LOT_CACHE[key] = (min_qty, qty_step, now)
                logger.info(f"[BYBIT] {symbol} minQty={min_qty} qtyStep={qty_step}")
                return min_qty, qty_step
            logger.error(f"[BYBIT] {symbol}: instruments-info sin lote válido (retCode={data.get('retCode')})")
        except Exception as e:
            logger.error(f"[BYBIT] {symbol}: instruments-info falló: {e}")
        if cached:
            logger.warning(f"[BYBIT] {symbol}: se usa el último lote conocido minQty={cached[0]} qtyStep={cached[1]}")
            return cached[0], cached[1]
        return None

    async def get_tick_size(self, symbol: str) -> float | None:
        """Paso de precio de la moneda (lo trae la consulta del lote, caché de 6 h). None si nunca se obtuvo."""
        key = (self.base_url, symbol)
        if key not in _TICK_CACHE:
            await self.get_lot_size(symbol)
        return _TICK_CACHE.get(key)

    async def get_min_qty(self, symbol: str) -> tuple[float, float]:
        """Solo para los scripts de prueba demo: el lote real o (0.001, 0.001). La operación usa get_lot_size."""
        return await self.get_lot_size(symbol) or (0.001, 0.001)

    @staticmethod
    def new_order_link_id() -> str:
        """orderLinkId propio (máx. 36 caracteres). Se usa el MISMO en todos los reintentos de una orden:
        Bybit no acepta dos órdenes con el mismo id y permite consultar si la primera llegó."""
        return f"tr2-{uuid.uuid4().hex[:28]}"

    async def _signed_post(self, path: str, body: dict, timeout: float = 15) -> httpx.Response:
        """POST firmado. Firma en cada llamada (timestamp nuevo): un reintento con la firma del primer
        intento puede quedar fuera de recv_window. El body se serializa una sola vez para firma y envío."""
        payload = json.dumps(body, separators=(',', ':'), ensure_ascii=True)
        headers = bybit_sign(self.api_key, self.api_secret, payload, recv_window='10000')
        headers['Content-Type'] = 'application/json'
        async with httpx.AsyncClient(timeout=timeout) as client:
            return await client.post(f'{self.base_url}{path}', content=payload.encode(), headers=headers)

    async def get_order_by_link_id(self, symbol: str, link_id: str) -> dict | None:
        """
        Busca una orden por orderLinkId en realtime y en history.
        Devuelve la orden, o None si NO existe (ambas consultas respondieron vacías).
        Lanza BybitAPIError si alguna consulta falló y no apareció: estado desconocido, nunca "no existe".
        """
        params = {'category': 'linear', 'symbol': symbol, 'orderLinkId': link_id}
        answered = 0
        for path in ('/v5/order/realtime', '/v5/order/history'):
            try:
                data = (await self._signed_get(path, params)).json()
            except Exception as e:
                logger.error(f"[BYBIT] get_order_by_link_id {path} exception: {e}")
                continue
            if data.get('retCode') != 0:
                logger.error(f"[BYBIT] get_order_by_link_id {path} error: {data.get('retMsg')} code={data.get('retCode')}")
                continue
            answered += 1
            items = (data.get('result') or {}).get('list') or []
            if items:
                return items[0]
        if answered < 2:
            raise BybitAPIError(f"no se pudo consultar la orden {link_id}")
        return None

    async def _resolve_link_id(self, symbol: str, link_id: str) -> tuple[str, dict | None]:
        """Estado de una orden enviada con respuesta ambigua: ('found', orden) | ('absent', None) | ('unknown', None)."""
        try:
            order = await self.get_order_by_link_id(symbol, link_id)
        except BybitAPIError:
            return 'unknown', None
        return ('found', order) if order else ('absent', None)

    async def place_market_order(self, symbol: str, side: str, qty: float,
                                  sl: float = None, tp: float = None,
                                  reduce_only: bool = False, link_id: str | None = None) -> dict | None:
        """
        Orden MARKET idempotente.
          - Apertura: lleva SL/TP provisionales (2 % / 4 %) hasta fijar los de la estrategia con trading-stop.
            Decisión de diseño (revisada 2026-11-03, REAL-02): NO usar aquí el SL/TP de la estrategia. Con ellos Bybit
            rechazaba aperturas (10001 stopLoss/takeProfit) y las posiciones quedaban huérfanas (commit 3170f98,
            2026-06-28). set_trading_stop los reemplaza tras el fill; si falla, aviso protection_failed (REAL-01).
          - Cierre (reduce_only=True): sin SL/TP y con reduceOnly; si la posición ya no existe, Bybit la
            rechaza en vez de abrir una posición en sentido contrario.
        Todos los intentos usan el mismo orderLinkId. Tras una respuesta ambigua (red, timeout, no-JSON)
        se consulta la orden por ese id ANTES de reenviar.
        Devuelve:
          {'orderId', 'orderLinkId'}                       -> creada
          {'orderId': None, 'orderLinkId', 'unconfirmed'}  -> estado desconocido; NO se reenvió
          None                                             -> rechazada por Bybit (no existe)
        """
        link_id = link_id or self.new_order_link_id()
        self.last_order_error = None
        body = {
            'category':    'linear',
            'symbol':      symbol,
            'side':        side,
            'orderType':   'Market',
            'qty':         str(qty),
            'orderLinkId': link_id,
        }
        if reduce_only:
            body['reduceOnly'] = True
        else:
            mark_price = await self.get_market_price(symbol)
            if mark_price:
                # SL/TP provisionales (2% / 4%) hasta fijar los de la estrategia con trading-stop. Igual en demo y
                # real: Demo Trading usa los precios reales del mercado.
                sl_margin, tp_margin = 1.02, 0.96
                if side == 'Sell':  # SHORT
                    sl_prov = round(mark_price * sl_margin, 8)         # SL arriba
                    tp_prov = round(mark_price * tp_margin, 8)         # TP abajo
                else:  # LONG
                    sl_prov = round(mark_price * (2 - sl_margin), 8)  # SL abajo
                    tp_prov = round(mark_price * (2 - tp_margin), 8)  # TP arriba
                body['stopLoss']    = str(sl_prov)
                body['slTriggerBy'] = 'LastPrice'
                body['takeProfit']  = str(tp_prov)
                body['tpTriggerBy'] = 'LastPrice'
                logger.info(f"[BYBIT] SL provisional={sl_prov} TP provisional={tp_prov} mark={mark_price} "
                            f"side={side} symbol={symbol} demo={self.base_url == BYBIT_DEMO_URL}")
            else:
                # Sin mark price — incluir SL/TP originales si existen
                if sl and sl > 0:
                    body['stopLoss']    = str(round(sl, 8))
                    body['slTriggerBy'] = 'LastPrice'
                if tp and tp > 0:
                    body['takeProfit']  = str(round(tp, 8))
                    body['tpTriggerBy'] = 'LastPrice'
        logger.info(f"[BYBIT] body orden: {body}")

        def created(order_id):
            return {'orderId': order_id, 'orderLinkId': link_id}

        def unconfirmed():
            logger.critical(f"[BYBIT] Orden {link_id} {symbol} en estado DESCONOCIDO: no se reenvía "
                            f"(se confirma por posición/orderLinkId; si no, conciliación)")
            return {'orderId': None, 'orderLinkId': link_id, 'unconfirmed': True}

        ambiguous = False  # alguna respuesta no permitió saber si Bybit creó la orden
        for attempt in range(3):
            if attempt:
                await asyncio.sleep(2)
                if ambiguous:
                    state, order = await self._resolve_link_id(symbol, link_id)
                    if state == 'unknown':
                        return unconfirmed()
                    if state == 'found':
                        status = order.get('orderStatus')
                        logger.warning(f"[BYBIT] Orden {link_id} ya existía en Bybit ({status}): no se reenvía")
                        return None if status in ORDER_DEAD_STATUSES else created(order.get('orderId'))
            try:
                data = (await self._signed_post('/v5/order/create', body)).json()
            except Exception as e:
                ambiguous = True
                self.last_order_error = f'sin respuesta de Bybit: {e!r}'[:200]
                logger.error(f"[BYBIT] place_order respuesta ambigua (attempt {attempt+1}) {link_id}: {e!r}")
                continue
            if data.get('retCode') == 0:
                return created((data.get('result') or {}).get('orderId'))
            code = data.get('retCode')
            self.last_order_error = f"{data.get('retMsg')} (code {code})"
            logger.error(f"[BYBIT] place_order error (attempt {attempt+1}) {link_id}: "
                         f"{data.get('retMsg')} code={code}")
            if code == ORDER_LINK_DUPLICATE:
                # La orden ya existe (intento anterior o reenvío): devolver la original, nunca crear otra
                state, order = await self._resolve_link_id(symbol, link_id)
                if state == 'found':
                    return None if order.get('orderStatus') in ORDER_DEAD_STATUSES else created(order.get('orderId'))
                return unconfirmed()
            if code in ORDER_FINAL_REJECTS:
                break

        if ambiguous:
            await asyncio.sleep(2)
            state, order = await self._resolve_link_id(symbol, link_id)
            if state == 'unknown':
                return unconfirmed()
            if state == 'found' and order.get('orderStatus') not in ORDER_DEAD_STATUSES:
                logger.warning(f"[BYBIT] Orden {link_id} sí se creó pese a los errores: {order.get('orderStatus')}")
                return created(order.get('orderId'))
        return None

    async def place_tp_limit(self, symbol: str, side: str, qty: float, price: float, link_id: str) -> dict | None:
        """
        D-73: orden LÍMITE «solo reducir» (GTC) al precio del TP por una parte de la posición: queda esperando en Bybit y
        se ejecuta al tocar el TP aunque el bot esté entre dos ciclos. Solo reduce: nunca abre ni invierte la posición.
        Devuelve {'orderId', 'orderLinkId'} | {'orderId': None, 'orderLinkId', 'unconfirmed': True} (sin respuesta y
        sin poder consultarla: el monitor la busca por orderLinkId) | None (rechazada o no existe).
        """
        self.last_order_error = None
        body = {'category': 'linear', 'symbol': symbol, 'side': side, 'orderType': 'Limit', 'qty': str(qty),
                'price': str(price), 'reduceOnly': True, 'timeInForce': 'GTC', 'orderLinkId': link_id}
        try:
            data = (await self._signed_post('/v5/order/create', body)).json()
        except Exception as e:   # noqa: BLE001 — respuesta ambigua: se consulta antes de decidir
            self.last_order_error = f'sin respuesta de Bybit: {e!r}'[:200]
            await asyncio.sleep(2)
            state, order = await self._resolve_link_id(symbol, link_id)
            if state == 'found' and order.get('orderStatus') not in ORDER_DEAD_STATUSES:
                return {'orderId': order.get('orderId'), 'orderLinkId': link_id}
            if state == 'unknown':
                return {'orderId': None, 'orderLinkId': link_id, 'unconfirmed': True}
            return None
        if data.get('retCode') == 0:
            return {'orderId': (data.get('result') or {}).get('orderId'), 'orderLinkId': link_id}
        self.last_order_error = f"{data.get('retMsg')} (code {data.get('retCode')})"
        logger.error(f"[BYBIT] TP parcial {symbol} rechazado: {self.last_order_error} body={body}")
        return None

    async def cancel_order(self, symbol: str, order_id: str | None = None, link_id: str | None = None) -> bool:
        """Cancela una orden viva. True también si ya no existe o ya terminó (110001: nada que cancelar)."""
        body = {'category': 'linear', 'symbol': symbol}
        if order_id:
            body['orderId'] = order_id
        elif link_id:
            body['orderLinkId'] = link_id
        else:
            return True
        try:
            data = (await self._signed_post('/v5/order/cancel', body)).json()
        except Exception as e:   # noqa: BLE001
            logger.error(f"[BYBIT] cancel_order {symbol} {order_id or link_id}: {e!r}")
            return False
        if data.get('retCode') in (0, 110001):
            return True
        logger.error(f"[BYBIT] cancel_order {symbol} {order_id or link_id}: {data.get('retMsg')} code={data.get('retCode')}")
        return False

    async def get_native_trailing_level(self, symbol):
        """
        Consulta el nivel actual del trailing NATIVO de Bybit (orden
        condicional tipo TrailingProfit, aun no disparada). Bybit no
        expone este nivel en position/list, solo en order/realtime.
        Devuelve None si no hay trailing armado.
        """
        params = {'category': 'linear', 'orderFilter': 'StopOrder', 'symbol': symbol}
        query_string = '&'.join(f'{k}={v}' for k, v in sorted(params.items()))
        headers = self._sign(params)
        try:
            async with httpx.AsyncClient(timeout=10) as client:
                r = await client.get(
                    f'{self.base_url}/v5/order/realtime?{query_string}',
                    headers=headers,
                )
            data = r.json()
            if data.get('retCode') != 0:
                return None
            for order in data.get('result', {}).get('list', []):
                if order.get('stopOrderType') == 'TrailingProfit' and order.get('orderStatus') == 'Untriggered':
                    return float(order.get('triggerPrice'))
        except Exception as e:
            logger.error(f"[BYBIT] get_native_trailing_level exception: {e}")
        return None

    async def set_trading_stop(self, symbol: str, sl: float, tp: float = None, side: str = None,
                                trailing_stop: float = None, active_price: float = None) -> bool:
        """
        Configura SL y TP en Bybit para una posicion abierta.
        Se llama despues de confirmar la apertura de la orden.
        side: 'long' o 'short' (se convierte a Buy/Sell internamente)

        trailing_stop / active_price: si se pasan, arma ADEMAS el trailing
        NATIVO de Bybit. No reemplaza el stopLoss fijo - coexisten
        (confirmado empiricamente contra Bybit testnet). activePrice debe
        ser mas favorable que el precio de ENTRADA de la posicion, no que
        el precio de mercado actual, o Bybit rechaza el pedido.
        """
        # Modo de posición One-Way (positionIdx=0), revisado 2026-11-03 (REAL-08): es el modo por defecto de Bybit en
        # perpetuos USDT. Una cuenta en Hedge rechaza la APERTURA («position idx not match position mode»), así que
        # nunca queda una posición a medias; el aviso open_rejected explica cómo pasar a One-Way. El bot no cambia
        # el modo de la cuenta (es configuración del dueño en Bybit).
        # Trigger LastPrice (revisado 2026-11-03, REAL-13): el backtest simula con velas de /v5/market/kline (último
        # precio negociado), así que LastPrice dispara SL/TP en los mismos precios que el backtest; MarkPrice no.
        position_idx = 0
        body = {
            'category':    'linear',
            'symbol':      symbol,
            'positionIdx': position_idx,
            'tpslMode':    'Full',
            'stopLoss':    str(round(sl, 8)),
            'slTriggerBy': 'LastPrice',
        }
        if tp is not None:
            body['takeProfit']  = str(round(tp, 8))
            body['tpTriggerBy'] = 'LastPrice'
        if trailing_stop is not None:
            body['trailingStop'] = str(round(trailing_stop, 8))
        if active_price is not None:
            body['activePrice'] = str(round(active_price, 8))
        headers = self._sign_body(body)
        try:
            async with httpx.AsyncClient(timeout=10) as client:
                r = await client.post(
                    f'{self.base_url}/v5/position/trading-stop',
                    content=json.dumps(body, separators=(',', ':'), ensure_ascii=True).encode(),
                    headers=headers,
                )
            data = r.json()
            logger.info(f"[BYBIT] trading-stop response: retCode={data.get('retCode')} msg={data.get('retMsg')} symbol={symbol}")
            if data.get('retCode') == 0:
                logger.info(f"[BYBIT] SL/TP configurado en Bybit: {symbol} SL={sl} TP={tp}")
                return True
            if data.get('retCode') == BYBIT_NOT_MODIFIED:
                # Lo pedido, redondeado al paso de precio de la moneda, ya es lo vigente en Bybit: la posición tiene
                # esos niveles. No es un fallo (19-nov, DOGEUSDT #99: falsa «protección fallida» y un ERROR por minuto).
                # C5-10 (p97): no se da por hecho: se leen los niveles de la posición y se confirman (± un paso).
                ok = await self.confirm_levels(symbol, sl, tp)
                logger.info(f"[BYBIT] SL/TP sin cambios en Bybit (34040): {symbol} SL={sl} TP={tp} — "
                            f"{'confirmados en la posición' if ok else 'NO coinciden con la posición'}")
                return ok
            else:
                logger.error(f"[BYBIT] set_trading_stop error: {data.get('retMsg')} code={data.get('retCode')} body={body}")
                return False
        except Exception as e:
            logger.error(f"[BYBIT] set_trading_stop exception: {e}")
            return False

    async def confirm_levels(self, symbol: str, sl: float, tp: float | None) -> bool:
        """C5-10 (p97): True si la posición de Bybit tiene ese SL (y ese TP, si se pide) con la tolerancia de un paso de
        precio, la misma de la alineación del monitor. Sin posición o sin respuesta de Bybit: False (no confirmado)."""
        try:
            pos = await self.get_open_position(symbol)
        except Exception as e:   # noqa: BLE001 — no confirmado, nunca «protegida»
            logger.error(f"[BYBIT] {symbol}: no se pudieron leer los niveles para confirmarlos ({e})")
            return False
        if not pos:
            return False
        tick = await self.get_tick_size(symbol)
        ref = abs(float(sl or 0)) or abs(float(tp or 0))
        tol = max(ref * 1e-4, tick * 0.999) if tick else ref * 1e-4
        ex_sl, ex_tp = float(pos.get('stopLoss') or 0), float(pos.get('takeProfit') or 0)
        return abs(ex_sl - float(sl)) <= tol and (tp is None or abs(ex_tp - float(tp)) <= tol)

    async def get_order(self, symbol: str, order_id: str | None = None, link_id: str | None = None) -> dict | None:
        """Estado de una orden por orderId o, si no llegó el orderId, por orderLinkId. None si no se encuentra."""
        if order_id:
            params = {'category': 'linear', 'symbol': symbol, 'orderId': order_id}
        elif link_id:
            params = {'category': 'linear', 'symbol': symbol, 'orderLinkId': link_id}
        else:
            return None
        try:
            # realtime: órdenes vivas/recientes; history: las ya llenadas/canceladas que salieron de realtime
            for path in ('/v5/order/realtime', '/v5/order/history'):
                data = (await self._signed_get(path, params)).json()
                if data.get('retCode') != 0:
                    logger.error(f"[BYBIT] get_order {path} error: {data.get('retMsg')} code={data.get('retCode')}")
                    continue
                items = data['result']['list']
                if items:
                    return items[0]
        except Exception as e:
            logger.error(f"[BYBIT] get_order exception: {e}")
        return None

    async def get_close_order(self, symbol: str, order_id: str, around_ms: int) -> dict | None:
        """Orden de cierre en el historial de Bybit (R-16), con una ventana de ±3 días alrededor del cierre (Bybit
        limita cada consulta a 7 días; las órdenes ejecutadas se conservan). None si no aparece o falla (se registra)."""
        params = {'category': 'linear', 'symbol': symbol, 'orderId': order_id,
                  'startTime': str(around_ms - 3 * 86_400_000), 'endTime': str(around_ms + 3 * 86_400_000)}
        try:
            data = (await self._signed_get('/v5/order/history', params)).json()
            if data.get('retCode') != 0:
                logger.error(f"[BYBIT] get_close_order error: {data.get('retMsg')} code={data.get('retCode')}")
                return None
            items = data.get('result', {}).get('list', [])
            return items[0] if items else None
        except Exception as e:
            logger.error(f"[BYBIT] get_close_order exception: {e}")
            return None

    async def get_open_position(self, symbol: str) -> dict | None:
        """
        Verifica si hay posicion abierta en Bybit para ese simbolo.
        IMPORTANTE: lanza BybitAPIError si la consulta falla (HTTP, retCode!=0,
        excepcion de red). Un error de API NUNCA debe interpretarse como
        "no hay posicion" — confundir ambos casos causaba que trades reales
        abiertos se marcaran como cerrados con pnl falso.
        """
        params = {'category': 'linear', 'symbol': symbol}
        try:
            r = await self._signed_get('/v5/position/list', params)
        except Exception as e:
            logger.error(f"[BYBIT] get_position network exception: {e}")
            raise BybitAPIError(f"network error: {e}") from e

        if not r.text or r.status_code in (401, 403):
            logger.error(f"[BYBIT] get_position auth error: HTTP {r.status_code}")
            raise BybitAPIError(f"HTTP {r.status_code}")

        data = r.json()
        if data.get('retCode') != 0:
            logger.error(f"[BYBIT] get_position retCode error: {data.get('retMsg')}")
            raise BybitAPIError(data.get('retMsg') or f"retCode={data.get('retCode')}")

        positions = data['result']['list']
        for pos in positions:
            if float(pos.get('size', 0)) > 0:
                return pos
        return None


# ─────────────────────────────────────────────────────────────────
# Real Trader
# ─────────────────────────────────────────────────────────────────

class RealTrader:

    def __init__(self, pool: asyncpg.Pool):
        self.pool = pool

    async def check_max_loss_circuit_breaker(self, account_id: int, client: BybitClient,
                                              max_loss_multiplier: float = 1.2) -> dict:
        """
        Circuit breaker de perdida maxima. Corre independiente del monitoreo
        normal (mas seguido, cada 1 min via Horizon) — red de seguridad ante
        SL/trailing nativo de Bybit que no se dispara cuando deberia (ej.
        activePrice mal calibrado, fallos del motor Demo, desincronizaciones).
        No reemplaza el SL/trailing nativo, actua independientemente sin
        confiar en que Bybit vaya a cerrar la posicion solo.

        Logica hibrida de referencia (evidencia real del 2026-07-06):
        - Si el trailing NO se activo todavia: referencia = original_sl
          (columna fijada una unica vez al abrir, inmune a que la columna
          `sl` se mueva despues por trailing/BE/bugs de sincronizacion),
          anclada a entry_price. Con esto el circuit breaker respeta la
          tolerancia de riesgo original de la estrategia mientras no haya
          ganancia protegida en juego.
        - Si el trailing YA se activo (trailing_applied=true): referencia =
          trailing_distance_pct de la config, anclada al SL EN VIVO (no a
          la entrada) — reacciona mucho mas rapido una vez que hay ganancia
          protegida, en vez de tolerar retrocesos grandes calculados desde
          la entrada (que fue el bug detectado: distancia entrada-a-SL deja
          de tener sentido una vez que el SL cruza a zona de ganancia).
        """
        results = {"checked": 0, "closed": 0, "errors": 0}
        open_trades = await self.get_open_trades(account_id)
        for trade in open_trades:
            if trade["status"] != "open":
                continue
            results["checked"] += 1
            symbol      = trade["symbol"]
            side        = trade["side"]
            entry_price = float(trade["entry_price"])
            live_sl     = float(trade["sl"]) if trade["sl"] else None
            if entry_price <= 0:
                continue

            trailing_live = bool(trade.get("trailing_applied") and live_sl)
            if trailing_live and self._snapshot(trade).get("trailing_mode") == "fixed":
                # R-12: con trailing nativo, solo es referencia si de verdad se activó (si no, el SL de la DB es ficticio
                # hasta que el monitor lo repare: se usa el SL original)
                strat = self._trade_strategy(trade)
                trailing_live = strat is not None and await self._native_trailing_activated(trade, strat, None)
            if trailing_live:
                snap = self._snapshot(trade)
                trailing_dist_pct = float(snap["trailing_distance_pct"]) if snap.get("trailing_distance_pct") else None
                if trailing_dist_pct:
                    reference_price = live_sl
                    max_allowed_loss_pct = (trailing_dist_pct / 100) * max_loss_multiplier
                else:
                    reference_price = float(trade.get("original_sl") or live_sl)
                    max_allowed_loss_pct = abs(entry_price - reference_price) / entry_price * max_loss_multiplier
            else:
                reference_price = float(trade.get("original_sl") or live_sl) if (trade.get("original_sl") or live_sl) else None
                if not reference_price:
                    continue
                max_allowed_loss_pct = abs(entry_price - reference_price) / entry_price * max_loss_multiplier

            try:
                position = await client.get_open_position(symbol)
            except BybitAPIError as e:
                logger.error(f"[CIRCUIT-MAXLOSS] error consultando Bybit para {symbol}: {e}")
                results["errors"] += 1
                continue
            if not position:
                continue
            mark_price = float(position.get("markPrice") or position.get("avgPrice") or 0)
            if mark_price <= 0:
                continue

            if side == "long":
                current_loss_pct = (reference_price - mark_price) / reference_price
            else:
                current_loss_pct = (mark_price - reference_price) / reference_price

            if current_loss_pct > max_allowed_loss_pct:
                logger.error(
                    f"[CIRCUIT-MAXLOSS] Trade #{trade['id']} {symbol} retrocedio "
                    f"{current_loss_pct*100:.3f}% desde el nivel de referencia "
                    f"({reference_price}), supera {max_loss_multiplier}x el margen tolerado "
                    f"({max_allowed_loss_pct*100:.3f}%) — forzando cierre"
                )
                closed = await self.close_trade(trade, "circuit_breaker_max_loss", client, account_id)
                if closed:
                    results["closed"] += 1
                    await emit_event(self.pool, account_id, 'max_loss_close', trade['id'], symbol=symbol,
                                     loss_pct=round(current_loss_pct * 100, 3),
                                     limit_pct=round(max_allowed_loss_pct * 100, 3))
                else:
                    results["errors"] += 1
        await self._circuit_breaker_unresolved(account_id, client, max_loss_multiplier, results)
        return results

    @staticmethod
    def identify_unresolved_position(trade: dict, position: dict, others_live: int) -> str | None:
        """C6-03 (D-68): None si la posición viva de Bybit es CON CERTEZA la de esta operación dudosa (pending_open
        viejo u orphaned de apertura); si no, el motivo. One-Way: una sola posición por moneda."""
        if is_close_orphan(trade):
            return 'huérfana de cierre con la posición todavía viva'
        if others_live:
            return 'hay otra operación del bot viva en la misma moneda'
        side = {'Buy': 'long', 'Sell': 'short'}.get(position.get('side'))
        if side != trade.get('side'):
            return f"lado distinto (Bybit {position.get('side')}, operación {trade.get('side')})"
        size, asked = float(position.get('size') or 0), float(trade.get('size') or 0)
        if asked <= 0 or size > asked * (1 + 1e-9):
            return f"tamaño en Bybit {size:g} mayor que el pedido {asked:g}"
        return None

    async def _circuit_breaker_unresolved(self, account_id: int, client: BybitClient, mult: float, results: dict) -> None:
        """C6-03 (D-68): el circuit breaker también cubre las operaciones dudosas vivas en Bybit. Si la posición es con
        certeza la de la operación, la misma regla que las abiertas, con la entrada de Bybit y su SL (el provisional,
        D-13; si no lo tiene, 2 % desde la entrada): si la pérdida pasa el tope, cierre reduce-only y la conciliación
        anota el resultado. Si no hay certeza: nunca se cierra; aviso de máxima prioridad (una vez) y la cuenta sigue sin
        abrir (D-50). Error de Bybit = «no sé»: nada."""
        async with self.pool.acquire() as conn:
            rows = await conn.fetch(
                f"SELECT id, symbol, side, size, status, error_message FROM real_trades WHERE broker_account_id = $1"
                f" AND {UNRESOLVED_SQL} ORDER BY id", account_id)
            if not rows:
                return
            live = await conn.fetch(
                "SELECT id, symbol FROM real_trades WHERE broker_account_id = $1"
                " AND status IN ('pending_open', 'open', 'pending_close', 'orphaned')", account_id)
        for row in rows:
            trade = dict(row)
            symbol = trade['symbol']
            results['unresolved_checked'] = results.get('unresolved_checked', 0) + 1
            try:
                position = await client.get_open_position(symbol)
            except BybitAPIError as e:
                logger.error(f"[CIRCUIT-MAXLOSS] #{trade['id']} {symbol} (dudosa): error consultando Bybit: {e}")
                results['errors'] += 1
                continue
            if not position or float(position.get('size') or 0) <= 0:
                continue   # nada vivo en Bybit: la conciliación la resuelve
            others = sum(1 for x in live if x['symbol'] == symbol and x['id'] != trade['id'])
            why = self.identify_unresolved_position(trade, position, others)
            if why is not None:
                results['unidentified'] = results.get('unidentified', 0) + 1
                key = (account_id, trade['id'])
                if key not in _UNPROTECTED_NOTIFIED:
                    _UNPROTECTED_NOTIFIED.add(key)
                    logger.critical(f"[CIRCUIT-MAXLOSS] #{trade['id']} {symbol} dudosa con posición viva que no se puede "
                                    f"identificar con certeza ({why}): NO se cierra; revisar a mano")
                    await emit_event(self.pool, account_id, 'unresolved_unprotected', trade['id'], symbol=symbol, reason=why)
                continue
            avg = float(position.get('avgPrice') or 0)
            mark = float(position.get('markPrice') or 0)
            if avg <= 0 or mark <= 0:
                continue
            side = trade['side']
            ref = float(position.get('stopLoss') or 0) or (
                avg * (1 - PROVISIONAL_SL_PCT) if side == 'long' else avg * (1 + PROVISIONAL_SL_PCT))
            max_allowed = abs(avg - ref) / avg * mult
            loss = (ref - mark) / ref if side == 'long' else (mark - ref) / ref
            if loss <= max_allowed:
                continue
            size = float(position['size'])
            logger.error(f"[CIRCUIT-MAXLOSS] #{trade['id']} {symbol} dudosa ({trade['status']}) retrocedió "
                         f"{loss * 100:.3f}% desde {ref}, supera {mult}x ({max_allowed * 100:.3f}%) — cierre de {size:g}")
            res = await client.place_market_order(symbol, 'Sell' if side == 'long' else 'Buy', size, reduce_only=True)
            if res and res.get('orderId'):
                results['closed'] += 1
                await self.log_audit(trade['id'], 'circuit_breaker_unresolved_close', {
                    'status': trade['status'], 'size': size, 'avg_price': avg, 'mark_price': mark, 'reference': ref,
                    'loss_pct': round(loss * 100, 3), 'limit_pct': round(max_allowed * 100, 3), 'order_id': res['orderId']})
                await emit_event(self.pool, account_id, 'max_loss_close', trade['id'], symbol=symbol,
                                 loss_pct=round(loss * 100, 3), limit_pct=round(max_allowed * 100, 3), unresolved=True)
            else:
                results['errors'] += 1

    @staticmethod
    def _sl_beyond_liquidation(side: str, sl: float, liq_price: float, buffer: float = LIQ_BUFFER) -> bool:
        """True si el SL queda en o más allá del precio de liquidación (con margen): Bybit liquidaría antes
        de que el SL se ejecute. liq_price 0/vacío = sin liquidación calculable (no hay riesgo que medir)."""
        if not liq_price or liq_price <= 0 or not sl:
            return False
        return sl <= liq_price * (1 + buffer) if side == 'long' else sl >= liq_price * (1 - buffer)

    async def get_open_trades(self, account_id: int) -> list[dict]:
        """Trades vivos con sus parámetros congelados (snapshot; config de la suscripción si es anterior)."""
        async with self.pool.acquire() as conn:
            rows = await conn.fetch(
                """
                SELECT rt.id, rt.subscription_id, rt.strategy, rt.symbol, rt.interval, rt.side,
                       rt.entry_price, rt.sl, rt.tp, rt.be_level, rt.be_activated,
                       rt.size, rt.original_size,
                       rt.entry_time, rt.updated_at, rt.order_id, rt.balance_before, rt.status,
                       rt.trailing_applied, rt.original_sl, rt.vol_widened,
                       rt.tp1_order_id, rt.tp1_order_link_id, rt.tp1_partial_size, rt.tp1_partial_price,
                       rt.tp1_partial_time,
                       COALESCE(rt.config_snapshot, psc.params) AS config_snapshot,
                       psc.params->>'strategy_code' AS live_strategy_code
                FROM real_trades rt
                LEFT JOIN real_strategy_subscriptions rss ON rss.id = rt.subscription_id
                LEFT JOIN paper_strategy_configs psc ON psc.id = rss.paper_strategy_config_id
                WHERE rt.broker_account_id = $1
                  AND rt.status IN ('open', 'pending_close')
                """,
                account_id
            )
        return [dict(r) for r in rows]

    async def get_open_trade_for_subscription(self, subscription_id: int) -> dict | None:
        """Trade 'open' de la suscripción con sus parámetros congelados (pending_* no: ya hay una orden en curso)."""
        async with self.pool.acquire() as conn:
            row = await conn.fetchrow(
                """
                SELECT rt.id, rt.subscription_id, rt.strategy, rt.symbol, rt.interval, rt.side,
                       rt.entry_price, rt.sl, rt.tp, rt.be_level, rt.be_activated,
                       rt.size, rt.original_size,
                       rt.entry_time, rt.updated_at, rt.order_id, rt.balance_before, rt.status,
                       rt.trailing_applied, rt.original_sl, rt.vol_widened,
                       rt.tp1_order_id, rt.tp1_order_link_id, rt.tp1_partial_size, rt.tp1_partial_price,
                       rt.tp1_partial_time,
                       COALESCE(rt.config_snapshot, psc.params) AS config_snapshot,
                       psc.params->>'strategy_code' AS live_strategy_code
                FROM real_trades rt
                LEFT JOIN real_strategy_subscriptions rss ON rss.id = rt.subscription_id
                LEFT JOIN paper_strategy_configs psc ON psc.id = rss.paper_strategy_config_id
                WHERE rt.subscription_id = $1 AND rt.status = 'open'
                ORDER BY rt.entry_time DESC LIMIT 1
                """,
                subscription_id
            )
        return dict(row) if row else None

    # ─────────────────────────────────────────────
    # Parámetros y niveles (mismas fórmulas que backtest y paper)
    # ─────────────────────────────────────────────

    @staticmethod
    def _snapshot(trade: dict) -> dict:
        snap = trade.get('config_snapshot')
        if isinstance(snap, str):
            snap = json.loads(snap)
        return snap or {}

    def _trade_strategy(self, trade: dict):
        """Estrategia con los parámetros CONGELADOS del trade. None si no se puede construir."""
        params = self._snapshot(trade)
        if not params:
            logger.error(f"[REAL] Trade #{trade['id']}: sin config_snapshot ni config de suscripción")
            return None
        live = trade.get('live_strategy_code') or ''
        if not (params.get('strategy_code') or '').strip() and live.strip():
            # BP-07: sin el código no hay gestión del bot (BE, trailing, volatilidad, duración). Solo el código
            # viene de la config viva de la suscripción; los parámetros siguen siendo los congelados.
            logger.warning(f"[REAL] Trade #{trade['id']}: el snapshot no trae strategy_code; se usa el código de la "
                           f"config viva de la suscripción con los parámetros congelados")
            params = {**params, 'strategy_code': live}
        try:
            return build_strategy({**params, 'symbol': trade['symbol'], 'interval': trade['interval']})
        except Exception as e:
            logger.error(f"[REAL] Trade #{trade['id']}: la estrategia del snapshot no se puede construir: {e}")
            return None

    @staticmethod
    def _effective_levels(strategy, params: dict | None) -> tuple:
        """(sl %, tp %, be %) con que se abrió: los de la señal (estrategia o automáticos, D-45) si los hubo; si no,
        sl_pct de la config y None (= TP y BE fijos de la config)."""
        p = params or {}
        sig = lambda k: float(p[k]) if p.get(k) is not None else None   # noqa: E731
        sl = sig('signal_sl_pct')
        return (sl if sl is not None else float(strategy.sl_pct)), sig('signal_tp_pct'), sig('signal_be_pct')

    @staticmethod
    def _levels(strategy, price: float, side: str, sl_pct: float, tp_pct: float | None = None,
                be_pct: float | None = None) -> tuple:
        """(sl, tp, be) desde un precio de referencia. tp_pct / be_pct None = los fijos de la config."""
        sl = round(price * (1 - sl_pct / 100) if side == 'long' else price * (1 + sl_pct / 100), 8)
        be = round(strategy.calculate_breakeven(price, side, be_pct), 8)
        return sl, strategy.calculate_tp1(price, side, tp_pct), be

    async def _minute_extremes_since_entry(self, trade: dict) -> tuple[float | None, float | None]:
        """(máximo, mínimo) de las velas de 1m CERRADAS desde la entrada (mismo dato que usan backtest y paper)."""
        return await self._minute_extremes_since(trade, trade['entry_time'])

    async def _minute_extremes_since(self, trade: dict, since: datetime) -> tuple[float | None, float | None]:
        """(máximo, mínimo) de las velas de 1m CERRADAS posteriores a `since`."""
        broker = await resolve_live_broker(self.pool, trade['symbol'], '1', require_fresh=False)
        if broker is None:
            return None, None
        entry_time = since if since.tzinfo else since.replace(tzinfo=timezone.utc)
        async with self.pool.acquire() as conn:
            row = await conn.fetchrow(
                """
                SELECT max(high) AS hi, min(low) AS lo
                FROM ohlcv_data
                WHERE broker = $1 AND symbol = $2 AND interval = '1' AND time > $3 AND time <= $4
                """,
                broker, trade['symbol'], entry_time, datetime.now(timezone.utc) - timedelta(minutes=1))
        if not row or row['hi'] is None:
            return None, None
        return float(row['hi']), float(row['lo'])

    @staticmethod
    def _native_active_price(strategy, entry: float, side: str) -> float:
        """activePrice con el que open_trade armó el trailing nativo (misma función y mismo buffer: el configurado o,
        si es <= 0, el mínimo NATIVE_TRAILING_MIN_BUFFER_PCT)."""
        buf = getattr(strategy, 'trailing_activation_buffer_pct', None)
        buffer_pct = (buf if buf and buf > 0 else NATIVE_TRAILING_MIN_BUFFER_PCT) / 100
        return compute_native_trailing_params(entry, side, strategy.trailing_distance_pct, buffer_pct=buffer_pct)[1]

    async def _native_trailing_activated(self, trade: dict, strategy, current_price: float | None) -> bool:
        """
        ¿El trailing nativo de Bybit ya se activó? Solo si el precio llegó al activePrice desde la entrada (precio actual
        o extremo de las velas de 1m cerradas). Antes de activarse, Bybit informa en la orden TrailingProfit
        triggerPrice = activePrice ± trailingStop, que NO es un SL vivo (R-12: se tomaba como tal desde el primer
        minuto). Misma regla que backtest y Paper: el trailing empieza con ganancia mayor que el buffer.
        """
        long = trade['side'] == 'long'
        active = self._native_active_price(strategy, float(trade['entry_price']), trade['side'])
        if current_price is not None and (current_price >= active if long else current_price <= active):
            return True
        hi, lo = await self._minute_extremes_since_entry(trade)
        best = hi if long else lo
        return best is not None and (best >= active if long else best <= active)

    async def _native_armed(self, trade_id: int) -> bool:
        """¿Ya se armó el trailing nativo de esta operación? (registro trailing_native_armed)."""
        async with self.pool.acquire() as conn:
            raw = await conn.fetchval("SELECT audit_log FROM real_trades WHERE id = $1", trade_id)
        return any(isinstance(e, dict) and e.get('action') == 'trailing_native_armed' for e in self._audit_list(raw))

    async def _arm_native_after_partial(self, trade: dict, client, strategy, sl: float) -> bool:
        """
        D-1: arma el trailing nativo del resto cuando la parte del TP ya se llenó. Si el precio del parcial ya pasó el
        activePrice (lo normal: el TP está más lejos que la activación), sin activePrice: Bybit lo activa enseguida, como
        el backtest, que mueve el trailing desde el minuto siguiente al parcial. Si falla, el monitor reintenta.
        """
        side = trade['side']
        buf = getattr(strategy, 'trailing_activation_buffer_pct', None)
        buffer_pct = (buf if buf and buf > 0 else NATIVE_TRAILING_MIN_BUFFER_PCT) / 100
        dist, active = compute_native_trailing_params(float(trade['entry_price']), side, strategy.trailing_distance_pct,
                                                      buffer_pct=buffer_pct)
        part = float(trade.get('tp1_partial_price') or trade['tp'])
        reached = part >= active if side == 'long' else part <= active
        ok = await client.set_trading_stop(trade['symbol'], sl, 0, trailing_stop=dist,
                                           active_price=None if reached else active)
        if ok:
            await self.log_audit(trade['id'], 'trailing_native_armed', {
                'trailing_stop': dist, 'active_price': None if reached else active, 'after_partial': True})
            logger.info(f"[REAL] Trailing NATIVO armado tras el parcial: {trade['symbol']} #{trade['id']} "
                        f"trailingStop={dist}" + ('' if reached else f" activePrice={active}"))
        else:
            logger.warning(f"[REAL] #{trade['id']} {trade['symbol']}: trailing nativo tras el parcial no aceptado; "
                           f"se reintenta el próximo ciclo")
        return ok

    async def _trail_price(self, trade: dict, current_price: float, gated: bool) -> float:
        """
        S-1: precio para el trailing del bot: el más favorable entre el actual y la mecha de las velas de 1m cerradas de
        los últimos TRAIL_LOOKBACK (nunca antes de la entrada ni, con trailing solo para el resto, antes del parcial).
        """
        long = trade['side'] == 'long'
        bounds = [trade['entry_time'], datetime.now(timezone.utc) - TRAIL_LOOKBACK]
        if gated and trade.get('tp1_partial_time') is not None:
            bounds.append(trade['tp1_partial_time'])
        since = max(b if b.tzinfo else b.replace(tzinfo=timezone.utc) for b in bounds)
        hi, lo = await self._minute_extremes_since(trade, since)
        best = hi if long else lo
        if best is None:
            return current_price
        return max(current_price, best) if long else min(current_price, best)

    async def _repair_native_sync(self, trade: dict, position: dict | None, fake_sl: float) -> float:
        """
        R-12: trade con trailing_applied pero el trailing nativo nunca se activó. El SL de la DB vuelve al que de verdad
        tiene la posición en Bybit (stopLoss; si no lo informa, original_sl) y trailing_applied a false. Devuelve el SL.
        """
        ex_sl = float((position or {}).get('stopLoss') or 0)
        fixed = ex_sl if ex_sl > 0 else float(trade.get('original_sl') or 0)
        if fixed <= 0:
            logger.error(f"[MONITOR] #{trade['id']} {trade['symbol']}: trailing nativo no activado y sin SL de Bybit ni "
                         f"original_sl para repararlo")
            return fake_sl
        async with self.pool.acquire() as conn:
            await conn.execute("UPDATE real_trades SET sl=$1, trailing_applied=false, updated_at=now()"
                               " WHERE id=$2 AND trailing_applied", fixed, trade['id'])
        await self.log_audit(trade['id'], 'trailing_sync_repaired',
                             {'fake_sl': fake_sl, 'sl': fixed, 'source': 'bybit' if ex_sl > 0 else 'original_sl'})
        logger.warning(f"[MONITOR] {trade['symbol']} #{trade['id']}: trailing nativo no activado: se repara "
                       f"sl {fake_sl} -> {fixed} y trailing_applied=false (R-12)")
        trade['trailing_applied'], trade['sl'] = False, fixed
        return fixed

    async def _closed_atr(self, symbol: str, interval: str) -> tuple[float | None, float | None]:
        """(ATR, media 50 del ATR) de la última vela CERRADA del intervalo."""
        df = closed_bars(await self.get_bars(symbol, interval), interval)
        if df is None or len(df) < 51:
            return None, None
        atr = calculate_atr(df)
        return float(atr.iloc[-1]), float(atr.rolling(50).mean().iloc[-1])

    async def has_open_trade(self, subscription_id: int, symbol: str) -> bool:
        # Verifica por simbolo Y por broker_account_id — evita duplicados entre suscripciones del mismo simbolo
        async with self.pool.acquire() as conn:
            # Obtener broker_account_id de la suscripcion
            sub_row = await conn.fetchrow(
                "SELECT broker_account_id FROM real_strategy_subscriptions WHERE id = $1",
                subscription_id
            )
            if not sub_row:
                return False
            row = await conn.fetchrow(
                """
                SELECT id FROM real_trades
                WHERE broker_account_id = $1 AND symbol = $2
                  AND status IN ('pending_open', 'open', 'pending_close', 'orphaned')
                """,
                sub_row['broker_account_id'], symbol
            )
        return row is not None

    async def get_circuit_breaker_errors(self, account_id: int) -> int:
        """Cuenta errores consecutivos de API en las ultimas 2 horas."""
        async with self.pool.acquire() as conn:
            count = await conn.fetchval(
                """
                SELECT COUNT(*) FROM real_trades
                WHERE broker_account_id = $1 AND status = 'error'
                  AND updated_at >= NOW() - INTERVAL '2 hours'
                """,
                account_id
            )
        return int(count or 0)

    async def get_last_error_messages(self, account_id: int) -> list:
        """Obtiene los mensajes de error recientes para clasificar el circuit breaker."""
        async with self.pool.acquire() as conn:
            rows = await conn.fetch(
                """
                SELECT error_message FROM real_trades
                WHERE broker_account_id = $1 AND status = 'error'
                AND updated_at >= NOW() - INTERVAL '2 hours'
                ORDER BY updated_at DESC LIMIT 5
                """,
                account_id
            )
        return [r['error_message'] for r in rows]

    async def clear_non_critical_errors(self, account_id: int):
        """Marca errores no criticos como 'ignored' para no contar en el circuit breaker."""
        async with self.pool.acquire() as conn:
            await conn.execute(
                """
                UPDATE real_trades SET status = 'ignored', updated_at = now()
                WHERE broker_account_id = $1 AND status = 'error'
                AND updated_at >= NOW() - INTERVAL '2 hours'
                """,
                account_id
            )
        logger.info(f"[CIRCUIT] Errores no criticos limpiados para cuenta {account_id}")

    async def pause_account(self, account_id: int, reason: str):
        """Pausa la cuenta automaticamente (circuit breaker)."""
        async with self.pool.acquire() as conn:
            await conn.execute(
                "UPDATE broker_accounts SET status = 'paused', updated_at = now() WHERE id = $1",
                account_id
            )
        logger.warning(f"[REAL] Circuit breaker activado — cuenta {account_id} pausada: {reason}")
        await emit_event(self.pool, account_id, 'account_paused', reason=reason)

    @staticmethod
    def _audit_list(raw) -> list:
        """audit_log normalizado a lista (filas antiguas: string JSON, incluso doble)."""
        for _ in range(2):
            if isinstance(raw, str):
                try:
                    raw = json.loads(raw)
                except ValueError:
                    return []
        return raw if isinstance(raw, list) else []

    PROTECTION_FAILED = ('sl_tp_final_failed', 'sl_tp_realign_failed')
    PROTECTION_OK = ('sl_tp_final_set', 'sl_tp_realigned')

    async def _protection_alerted(self, trade_id: int) -> bool:
        """True si el último registro de protección del trade es un fallo (incidente abierto, ya avisado)."""
        async with self.pool.acquire() as conn:
            raw = await conn.fetchval("SELECT audit_log FROM real_trades WHERE id = $1", trade_id)
        for entry in reversed(self._audit_list(raw)):
            action = entry.get('action') if isinstance(entry, dict) else None
            if action in self.PROTECTION_FAILED:
                return True
            if action in self.PROTECTION_OK:
                return False
        return False

    async def log_audit(self, trade_id: int, action: str, data: dict):
        """Agrega una entrada al audit_log del trade."""
        try:
            async with self.pool.acquire() as conn:
                async with conn.transaction():
                    raw = await conn.fetchval("SELECT audit_log FROM real_trades WHERE id = $1 FOR UPDATE", trade_id)
                    entries = self._audit_list(raw)
                    entries.append({'action': action, 'timestamp': datetime.now(timezone.utc).isoformat(), 'data': data})
                    await conn.execute("UPDATE real_trades SET audit_log = $1, updated_at = now() WHERE id = $2",
                                       entries, trade_id)
        except Exception as e:
            logger.error(f"[REAL] log_audit error trade #{trade_id}: {e}")

    # ─────────────────────────────────────────────
    # Datos de mercado
    # ─────────────────────────────────────────────

    async def get_bars(self, symbol: str, interval: str, broker: str | None = None) -> list:
        if broker is None:
            broker = await resolve_live_broker(self.pool, symbol, interval)
            if broker is None:  # sin datos o desactualizados: no operar
                return []
        async with self.pool.acquire() as conn:
            rows = await conn.fetch(
                """
                SELECT time, open, high, low, close, volume
                FROM ohlcv_data
                WHERE broker = $1 AND symbol = $2 AND interval = $3
                ORDER BY time DESC LIMIT 500
                """,
                broker, symbol, interval
            )
        if not rows:
            return []

        return bars_frame(rows, f"real {symbol}/{interval} ({broker})")

    async def get_current_regime(self, df, trending_threshold: float = 25, ranging_threshold: float = 20,
                                  ambiguous_as: str = "RANGING") -> str:
        if len(df) < 64:
            return "RANGING"
        atr      = calculate_atr(df)
        adx      = calculate_adx(df)
        bb_width = calculate_bb_width(df)
        atr_avg      = atr.rolling(50).mean()
        bb_width_avg = bb_width.rolling(50).mean()
        last = len(df) - 1
        return classify_regime(
            adx=float(adx.iloc[last]),
            atr=float(atr.iloc[last]),
            atr_avg=float(atr_avg.iloc[last]),
            bb_width=float(bb_width.iloc[last]),
            bb_width_avg=float(bb_width_avg.iloc[last]),
            trending_threshold=trending_threshold,
            ranging_threshold=ranging_threshold,
            ambiguous_as=ambiguous_as,
        )

    # ─────────────────────────────────────────────
    # Abrir posicion real
    # ─────────────────────────────────────────────

    # ─────────────────────────────────────────────
    # Límites de riesgo por cuenta (los define el dueño en /trading/accounts)
    # ─────────────────────────────────────────────

    @staticmethod
    def _month_start(now: datetime | None = None) -> tuple:
        """(primer día del mes en Bogotá como date, ese instante en UTC sin tz — como se guarda exit_time)."""
        local = (now or datetime.now(timezone.utc)).astimezone(RISK_TZ)
        first = local.replace(day=1, hour=0, minute=0, second=0, microsecond=0)
        return first.date(), first.astimezone(timezone.utc).replace(tzinfo=None)

    async def ensure_month_baseline(self, account_id: int, client: BybitClient) -> None:
        """Al empezar el mes (o al conectar la cuenta) guarda el patrimonio como saldo inicial del mes."""
        month, _ = self._month_start()
        async with self.pool.acquire() as conn:
            current = await conn.fetchval("SELECT month_start_at FROM broker_accounts WHERE id = $1", account_id)
            paused_until = await conn.fetchval("SELECT loss_paused_until FROM broker_accounts WHERE id = $1", account_id) \
                if risk_limit_options_enabled() else None
        if current == month:
            return
        equity = await client.get_equity()
        if not equity:
            logger.warning(f"[RISK] cuenta {account_id}: sin patrimonio de Bybit para el saldo inicial del mes; próximo ciclo")
            return
        async with self.pool.acquire() as conn:
            result = await conn.execute(
                "UPDATE broker_accounts SET month_start_balance = $1, month_start_at = $2"
                " WHERE id = $3 AND month_start_at IS DISTINCT FROM $2",
                round(equity, 8), month, account_id
            )
        if result != "UPDATE 0":
            logger.info(f"[RISK] cuenta {account_id}: saldo inicial de {month:%Y-%m} = {equity}")
            paused = paused_until is not None and datetime.now(timezone.utc).replace(tzinfo=None) < paused_until
            if current is not None and not paused:  # cambio de mes: cierra el aviso de límite mensual, si lo hubo
                await emit_event(self.pool, account_id, 'monthly_limit_reset', month=f"{month:%Y-%m}")
            # D-66: con una pausa por pérdida en curso el mes nuevo no la borra; el aviso se cierra al reanudar

    async def ensure_loss_pause_end(self, account_id: int, client: BybitClient) -> None:
        """D-66, en cada ciclo de la cuenta (no solo cuando llega una señal):
        - si la cuenta tiene pausa de N días y llegó a la pérdida máxima, la pausa empieza ahora (entry_limit_reason);
        - al terminar la pausa, la pérdida se cuenta de cero desde ese momento: el patrimonio de Bybit de ahora es la nueva
          base. Sin patrimonio sigue sin abrir y se reintenta cada ciclo (como D-51)."""
        if not risk_limit_options_enabled():
            return
        now = datetime.now(timezone.utc).replace(tzinfo=None)
        async with self.pool.acquire() as conn:
            acc = await conn.fetchrow(
                "SELECT loss_paused_until, loss_pause_days, monthly_loss_enabled, max_monthly_loss_pct"
                " FROM broker_accounts WHERE id = $1", account_id)
        acc = dict(acc) if acc is not None else None
        if acc is None or acc.get('monthly_loss_enabled') is False or not float(acc.get('max_monthly_loss_pct') or 0) > 0:
            return
        until = acc.get('loss_paused_until')
        if until is None:
            if acc.get('loss_pause_days'):
                await self.entry_limit_reason(account_id)   # empieza la pausa si ya se llegó al límite
            return
        if now < until:
            return
        equity = await client.get_equity()
        if not equity:
            logger.warning(f"[RISK] cuenta {account_id}: terminó la pausa por pérdida pero Bybit no da el patrimonio; próximo ciclo")
            return
        async with self.pool.acquire() as conn:
            result = await conn.execute(
                "UPDATE broker_accounts SET loss_period_start = $1, loss_period_balance = $2, loss_paused_until = NULL"
                " WHERE id = $3 AND loss_paused_until = $4", now, round(equity, 8), account_id, until)
        if result != "UPDATE 0":
            logger.info(f"[RISK] cuenta {account_id}: fin de la pausa por pérdida; la pérdida se cuenta desde {now} con base {equity}")
            await emit_event(self.pool, account_id, 'loss_pause_ended', since=_bogota(now), base=round(equity, 2))

    @staticmethod
    def loss_window(acc, month, month_since: datetime, options_on: bool) -> tuple:
        """D-66: (base, desde, período) con que se cuenta la pérdida. Tras una pausa, el período que empezó al reanudar
        (si empezó dentro de este mes); si no, el mes con su saldo inicial (D-51). base None = no hay base válida."""
        start, balance = acc.get('loss_period_start'), acc.get('loss_period_balance')
        if options_on and start is not None and balance is not None and float(balance) > 0 and start > month_since:
            return float(balance), start, start
        if acc['month_start_at'] == month and acc['month_start_balance'] and float(acc['month_start_balance']) > 0:
            return float(acc['month_start_balance']), month_since, None
        return None, month_since, None

    async def entry_limit_reason(self, account_id: int) -> str | None:
        """Motivo por el que la cuenta NO puede abrir otra posición (None = puede). Solo bloquea entradas.
        D-66: cada límite se puede desactivar («sin límite») y, al llegar a la pérdida máxima, la cuenta puede pausar N
        días (1–30) en vez de esperar al mes siguiente; al reanudar la pérdida se cuenta de cero."""
        month, since = self._month_start()
        now = datetime.now(timezone.utc).replace(tzinfo=None)
        options = risk_limit_options_enabled()
        async with self.pool.acquire() as conn:
            acc = await conn.fetchrow(
                "SELECT max_monthly_loss_pct, max_open_trades, month_start_balance, month_start_at,"
                " monthly_loss_enabled, open_trades_limit_enabled, loss_pause_days, loss_paused_until,"
                " loss_period_start, loss_period_balance, black_enabled FROM broker_accounts WHERE id = $1", account_id)
            # C5-16: las 'orphaned' cuentan (pueden estar vivas en Bybit)
            open_count = await conn.fetchval(
                "SELECT count(*) FROM real_trades WHERE broker_account_id = $1"
                " AND status IN ('pending_open', 'open', 'pending_close', 'orphaned')", account_id)
            unresolved = await conn.fetchrow(
                f"SELECT id, symbol, status FROM real_trades WHERE broker_account_id = $1 AND {UNRESOLVED_SQL}"
                " ORDER BY id LIMIT 1", account_id)
            month_pnl, base, period = None, None, None
            if acc is not None:
                base, pnl_since, period = self.loss_window(dict(acc), month, since, options)
                if base is not None:
                    month_pnl = await conn.fetchval(
                        "SELECT COALESCE(SUM(COALESCE(net_pnl, pnl, 0)), 0) FROM real_trades"
                        " WHERE broker_account_id = $1 AND status = 'closed' AND exit_time >= $2", account_id, pnl_since)

        if acc is None:   # C5-18 (p96): una cuenta que no está en la base no abre
            return "cuenta no encontrada en la base: sin entradas"
        acc = dict(acc)   # D-66: columnas nuevas con sus valores por defecto si faltaran (límites activos, sin pausa)
        limit_pct = float(acc['max_monthly_loss_pct'] or 0)
        loss_on = limit_pct > 0 and (not options or acc.get('monthly_loss_enabled') is not False)
        open_on = not options or acc.get('open_trades_limit_enabled') is not False
        paused_until = acc.get('loss_paused_until') if options and loss_on else None
        if paused_until is not None:   # D-66: pausa por pérdida (se respeta aunque cambie el mes)
            if now < paused_until:
                return f"pausa por pérdida máxima hasta el {_bogota(paused_until)}: sin entradas nuevas"
            return ("terminó la pausa por pérdida: falta el patrimonio de Bybit para contar de cero "
                    "(se reintenta cada minuto)")
        if loss_on and base is None:
            # C5-18 / D-51: sin el saldo inicial del mes el límite de pérdida mensual no se puede aplicar: no se abre
            # hasta que ensure_month_baseline lo guarde (lo reintenta cada tick); las abiertas se siguen gestionando
            key = (account_id, month, 'baseline')
            if key not in _MONTHLY_NOTIFIED:
                _MONTHLY_NOTIFIED.add(key)
                logger.error(f"[RISK] cuenta {account_id}: sin saldo inicial de {month:%Y-%m}: sin entradas hasta tenerlo")
            return f"sin saldo inicial del mes ({month:%Y-%m}): el límite de pérdida mensual no se puede aplicar"
        if unresolved is not None:   # D-50: con una operación en estado dudoso no se abre nada
            return (f"operación #{unresolved['id']} {unresolved['symbol']} sin confirmar ({unresolved['status']}): "
                    "sin entradas nuevas hasta que la conciliación la resuelva")
        if loss_on and month_pnl is not None:
            pct = float(month_pnl) / base * 100
            what = f"pérdida desde el {_bogota(period)}" if period is not None else "pérdida del mes"
            if pct <= -limit_pct:
                days = int(acc.get('loss_pause_days') or 0) if options else 0
                if days > 0:   # D-66: pausa de N días; al terminar se cuenta de cero
                    until = now + timedelta(days=days)
                    async with self.pool.acquire() as conn:
                        result = await conn.execute(
                            "UPDATE broker_accounts SET loss_paused_until = $1, loss_period_start = NULL,"
                            " loss_period_balance = NULL WHERE id = $2 AND loss_paused_until IS NULL", until, account_id)
                    if result != "UPDATE 0":
                        await emit_event(self.pool, account_id, 'monthly_limit_reached', pct=round(pct, 2),
                                         limit=limit_pct, pause_days=days, paused_until=_bogota(until))
                    return (f"{what} {pct:.2f} % alcanzó el máximo −{limit_pct:g} %: pausa de {days} día(s) "
                            f"hasta el {_bogota(until)}")
                key = (account_id, month)
                if key not in _MONTHLY_NOTIFIED:  # un evento por cuenta y mes (Laravel deduplica tras reinicios)
                    _MONTHLY_NOTIFIED.add(key)
                    await emit_event(self.pool, account_id, 'monthly_limit_reached', pct=round(pct, 2), limit=limit_pct)
                return f"{what} {pct:.2f} % alcanzó el máximo −{limit_pct:g} %"
        if open_on and int(open_count or 0) >= int(acc['max_open_trades']):
            return f"máximo de trades abiertos ({open_count}/{acc['max_open_trades']})"
        if acc.get('black_enabled'):   # p209 (D-136): semáforo negro, lo decide Paper
            return await black_light.block_reason(self.pool, account_id)
        return None

    @staticmethod
    def subscription_risk(sub: dict) -> tuple[float | None, str | None]:
        """C5-20: % de riesgo de la operación y, si no es válido, el motivo. El riesgo propio de la suscripción
        (risk_override_pct) manda sobre el de la configuración (risk_per_trade_pct, 1 % si falta). Válido: número
        con 0 < r ≤ 100 (la misma regla F-03 del backtest y el CHECK de la base)."""
        override = sub.get('risk_override_pct')
        if override is not None and str(override).strip() not in ('', 'None', 'null'):
            raw, label = override, 'riesgo propio de la suscripción'
        else:
            cfg = sub.get('config_params') or {}
            if isinstance(cfg, str):
                try:
                    cfg = json.loads(cfg)
                except ValueError:
                    return None, 'configuración ilegible (no se pudo leer el riesgo por operación)'
            raw, label = (cfg if isinstance(cfg, dict) else {}).get('risk_per_trade_pct', 1.0), 'riesgo de la configuración'
        try:
            pct = float(raw)
        except (TypeError, ValueError):
            pct = None
        if pct is None or not 0 < pct <= 100:   # NaN e infinito tampoco pasan
            return None, f"{label} inválido ({raw} %): debe ser mayor que 0 y hasta 100"
        return pct, None

    async def size_light(self, account_id: int) -> dict:
        """p186 (D-115): escalón del semáforo de tamaño de la cuenta (trading/size_light.py). Si la cuenta no tiene las
        columnas (base sin migrar) o la lectura falla, riesgo normal: el semáforo nunca impide operar."""
        try:
            async with self.pool.acquire() as conn:
                row = await conn.fetchrow(size_light.ACCOUNT_SQL, account_id)
                cfg = size_light.settings(dict(row) if row else None)
                if not cfg['enabled']:
                    return size_light.level([], cfg)
                rows = await conn.fetch(size_light.RECENT_SQL, account_id, int(cfg['window']) * 3)
            return size_light.level([size_light.trade_r(r['net'], r['size'], r['entry_price'], r['sl']) for r in rows], cfg)
        except Exception as e:
            logger.warning(f"[REAL] semáforo de tamaño de la cuenta {account_id} sin leer ({str(e)[:120]}): riesgo normal")
            return {'mult': 1.0, 'level': 'normal', 'total': None, 'n': 0}

    @staticmethod
    def _risk_size(balance: float, risk_pct: float, price: float, sl: float, max_leverage: float, min_qty: float,
                   qty_step: float) -> float | None:
        """C5-19: tamaño para arriesgar risk_pct del saldo con ese SL, con el tope de apalancamiento y el paso de Bybit.
        None si no llega al mínimo de la moneda."""
        dist = abs(price - sl)
        if not balance or not price or dist <= 0:
            return None
        size = round(min(balance * risk_pct / 100 / dist, balance * max_leverage / price), 6)
        size = floor_to_step(size, qty_step)
        return size if size >= min_qty and size > 0 else None

    async def open_trade(self, sub: dict, strategy_instance, side: str,
                          entry_signal_price: float, regime: str, client: BybitClient,
                          signal_sl_pct: float | None = None, signal_tp_pct: float | None = None,
                          signal_be_pct: float | None = None) -> bool:
        symbol   = sub['symbol']
        interval = sub['interval']

        # 0. Riesgo válido (C5-20): uno inválido no abre y avisa (antes: 0 o negativo dejaba de abrir en silencio y un
        #    valor absurdo solo lo frenaba max_leverage)
        risk_pct, risk_error = self.subscription_risk(sub)
        if risk_error:
            logger.error(f"[REAL] {symbol}: {risk_error} — no se abre (suscripción {sub.get('subscription_id')})")
            await emit_event(self.pool, sub['broker_account_id'], 'open_rejected', symbol=symbol, side=side,
                             strategy=sub['strategy'], reason=f"{risk_error}; no se envió la orden")
            return False

        # 0b. p186 (D-115): semáforo de tamaño de la cuenta: el riesgo de la suscripción × su escalón (×1,5 / ×1 / ×0,5)
        base_risk_pct = risk_pct
        light = await self.size_light(sub['broker_account_id'])
        risk_pct = size_light.apply(base_risk_pct, light)
        if light['mult'] != 1.0:
            logger.info(f"[REAL] {symbol}: semáforo {light['level']} (últimas {light['n']}: {light['total']:+.2f} R) → "
                        f"riesgo {base_risk_pct:g} % × {light['mult']:g} = {risk_pct:g} %")

        # 1. Balance real antes de abrir
        balance = await client.get_balance()
        if balance is None or balance <= 0:
            logger.error(f"[REAL] No se pudo obtener balance para {sub['broker_account_id']}")
            return False

        # 2. Obtener precio actual del mercado para calcular SL/TP
        # Usar el precio del mismo entorno (Demo Trading / real) donde se ejecutara la orden
        current_price = await client.get_market_price(symbol)
        entry_price_for_calc = current_price if current_price else entry_signal_price
        if current_price and abs(current_price - entry_signal_price) / entry_signal_price > 0.02:
            logger.warning(f"[REAL] Precio actual ({current_price}) difiere >2% del precio de señal ({entry_signal_price}) para {symbol}")

        sl_pct = signal_sl_pct if signal_sl_pct is not None else float(strategy_instance.sl_pct)
        sl, tp1, be = self._levels(strategy_instance, entry_price_for_calc, side, sl_pct, signal_tp_pct, signal_be_pct)

        # 3. Calcular tamaño con balance real y el riesgo validado en el paso 0 (el de la suscripción manda)
        logger.debug(f"[REAL] Riesgo {risk_pct} % (propio={sub.get('risk_override_pct')}) para {symbol}")
        risk_amount = balance * (risk_pct / 100)
        sl_distance = abs(entry_price_for_calc - sl)  # mismo precio con el que se calculó el SL
        raw_size    = (risk_amount / sl_distance) if sl_distance > 0 else 0
        _cfg = sub.get('config_params') or {}   # config de la suscripción: va al snapshot congelado del trade
        if isinstance(_cfg, str):
            _cfg = json.loads(_cfg)
        # Tope de nocional = saldo × max_leverage, con la MISMA lectura que el motor de backtest (engine.py:
        # 0 / null / ausente = 1x). Decisión de diseño (revisada 2026-11-03, REAL-07): max_leverage limita el TAMAÑO;
        # el apalancamiento de la cuenta lo configura el dueño en Bybit y el bot no lo cambia. El bot lee el
        # apalancamiento real de la posición, lo guarda y, si el SL quedaría más allá de la liquidación, cierra y
        # avisa (liquidation_risk, commit d2d463e).
        max_leverage = float(getattr(strategy_instance, 'max_leverage', 1.0) or 1.0)
        max_size     = (balance * max_leverage) / entry_price_for_calc
        size         = round(min(raw_size, max_size), 6)

        if size <= 0:
            logger.warning(f"[REAL] Tamaño calculado <= 0 para {symbol}")
            return False

        # 4. Lote real de la moneda (REAL-11): sin él no se envía la orden (antes se inventaba 0.001 / 0.001)
        lot = await client.get_lot_size(symbol)
        if lot is None:
            logger.error(f"[REAL] {symbol}: Bybit no entregó el tamaño mínimo / paso de la moneda — no se opera")
            await emit_event(self.pool, sub['broker_account_id'], 'open_rejected', symbol=symbol, side=side,
                             strategy=sub['strategy'],
                             reason='Bybit no entregó el tamaño mínimo / paso de la moneda; no se envió la orden')
            return False
        min_qty, qty_step = lot
        if size < min_qty:
            logger.warning(f"[REAL] Tamaño {size} < minimo {min_qty} para {symbol}")
            return False
        size = floor_to_step(size, qty_step)   # ej. BTCUSDT 0.001, NEARUSDT 0.1, DOGEUSDT 1
        if size <= 0 or size < min_qty:
            logger.warning(f"[REAL] Tamaño tras redondeo <= 0 para {symbol}")
            return False

        # 4b. Obtener balance actualizado justo antes de insertar
        balance = await client.get_balance() or balance
        # 5. Crear registro en pending_open ANTES de enviar a Bybit, con el orderLinkId que llevará la orden:
        #    si el motor se cae a mitad, la conciliación puede preguntarle a Bybit por ESA orden.
        link_id = BybitClient.new_order_link_id()
        async with self.pool.acquire() as conn:
            trade_id = await conn.fetchval(
                """
                INSERT INTO real_trades
                    (user_id, subscription_id, broker_account_id, paper_strategy_config_id,
                     strategy, symbol, broker, interval, side,
                     entry_price, entry_price_signal, sl, tp,
                     be_level, be_activated, size, original_size, leverage,
                     balance_before, regime, entry_time, order_link_id, config_snapshot,
                     status, created_at, updated_at)
                VALUES
                    ($1, $2, $3, $4, $5, $6, $7, $8, $9,
                     $10, $11, $12, $13,
                     $14, false, $15, $15, 1,
                     $16, $17, $18, $19, $20,
                     'pending_open', now(), now())
                RETURNING id
                """,
                sub['user_id'], sub['subscription_id'], sub['broker_account_id'],
                sub['paper_strategy_config_id'],
                sub['strategy'], symbol, sub['broker'], interval, side,
                entry_signal_price, entry_signal_price, sl, tp1,
                be, size, balance, regime,
                datetime.now(timezone.utc).replace(tzinfo=None),
                link_id,
                # Parámetros congelados de ESTA posición (el pool codifica jsonb desde dict)
                {**_cfg, 'symbol': symbol, 'interval': interval, 'risk_per_trade_pct': risk_pct,
                 'risk_base_pct': base_risk_pct, 'size_light_mult': light['mult'],   # p186 (D-115)
                 'signal_sl_pct': signal_sl_pct,
                 **({'signal_tp_pct': signal_tp_pct} if signal_tp_pct is not None else {}),
                 **({'signal_be_pct': signal_be_pct} if signal_be_pct is not None else {})},
            )

        # 6. Recalcular SL/TP con precio actual justo antes de enviar
        bybit_side = 'Buy' if side == 'long' else 'Sell'
        current_price = await client.get_market_price(symbol)
        if current_price and abs(current_price - entry_signal_price) / entry_signal_price > 0.005:
            # Precio movio mas de 0.5% — recalcular SL/TP con precio actual
            logger.warning(f"[REAL] Precio movio de {entry_signal_price} a {current_price} — recalculando SL/TP")
            sl, tp1, be = self._levels(strategy_instance, current_price, side, sl_pct, signal_tp_pct, signal_be_pct)
            entry_signal_price = current_price
            # C5-19 (p97): y el tamaño, con ese precio y el último saldo, para que el riesgo siga siendo el configurado
            new_size = self._risk_size(balance, risk_pct, current_price, sl, max_leverage, min_qty, qty_step)
            if new_size and new_size != size:
                logger.warning(f"[REAL] {symbol}: tamaño recalculado {size} → {new_size} (precio {current_price})")
                size = new_size
        # Actualizar SL/TP (y tamaño) en DB si fueron recalculados
        async with self.pool.acquire() as conn:
            await conn.execute(
                "UPDATE real_trades SET sl=$1, tp=$2, entry_price_signal=$3, size=$5, original_size=$5, updated_at=now()"
                " WHERE id=$4",
                sl, tp1, entry_signal_price, trade_id, size
            )
        logger.info(f"[REAL] Abriendo {side} {symbol} entry={entry_signal_price} sl={sl} tp1={tp1} size={size}")
        result = await client.place_market_order(symbol, bybit_side, size, sl=sl, tp=tp1, link_id=link_id)

        if result is None:
            # Marcar como error
            async with self.pool.acquire() as conn:
                await conn.execute(
                    """
                    UPDATE real_trades
                    SET status = 'error', error_message = 'Orden rechazada por Bybit tras 3 intentos',
                        updated_at = now()
                    WHERE id = $1
                    """,
                    trade_id
                )
            await self.log_audit(trade_id, 'open_failed', {'reason': 'bybit_rejected'})
            await emit_event(self.pool, sub['broker_account_id'], 'open_rejected', trade_id, symbol=symbol,
                             side=side, strategy=sub['strategy'],
                             reason=getattr(client, 'last_order_error', None))
            return False

        order_id = result.get('orderId')
        link_id  = result.get('orderLinkId')
        if result.get('unconfirmed'):
            await self.log_audit(trade_id, 'order_unconfirmed', {'order_link_id': link_id})

        # 7. Esperar confirmacion — 1s inicial
        filled_price = entry_signal_price
        filled = False
        await asyncio.sleep(1)
        position = await client.get_open_position(symbol)
        if position and float(position.get('size', 0) or 0) > 0:
            filled_price = float(position.get('avgPrice', entry_signal_price) or entry_signal_price)
            filled = True
            logger.info(f"[REAL] Confirmado via posicion (3s): {symbol} @ {filled_price}")

        # Si no confirmo — 5s luego verificar de nuevo
        if not filled:
            await asyncio.sleep(5)
            position = await client.get_open_position(symbol)
            if position and float(position.get('size', 0) or 0) > 0:
                filled_price = float(position.get('avgPrice', entry_signal_price) or entry_signal_price)
                filled = True
                logger.warning(f"[REAL] Confirmado via posicion (8s): {symbol} @ {filled_price}")

        # Sin confirmación: consultar el estado REAL de la orden. Nunca se reenvía a ciegas
        # (si la primera se llenaba tarde, el reenvío duplicaba la posición sin SL/TP).
        if not filled:
            for check in range(3):
                await asyncio.sleep(10)
                order = await client.get_order(symbol, order_id, link_id=link_id)
                status = (order or {}).get('orderStatus')
                position = await client.get_open_position(symbol)
                if position and float(position.get('size', 0) or 0) > 0:
                    filled_price = float(position.get('avgPrice', entry_signal_price) or entry_signal_price)
                    filled = True
                    logger.warning(f"[REAL] Confirmado en verificación {check + 1}: {symbol} @ {filled_price}")
                    break
                if status in ORDER_DEAD_STATUSES and executed_qty(order) > 0:
                    # C5-14: llenada en parte y cancelado el resto: hay posición aunque Bybit aún no la muestre. Nunca
                    # 'failed': se sigue verificando y, si no aparece, queda 'orphaned' para la conciliación.
                    logger.error(f"[REAL] Orden {order_id} {symbol} terminó en {status} con {executed_qty(order)} "
                                 f"ejecutado: se espera la posición")
                    continue
                if status in ORDER_DEAD_STATUSES:
                    logger.error(f"[REAL] Orden {order_id} {symbol} terminó en {status}: no hay posición")
                    async with self.pool.acquire() as conn:
                        await conn.execute(
                            "UPDATE real_trades SET status='failed', error_message=$1, updated_at=now() WHERE id=$2",
                            f'Orden {status} en Bybit', trade_id
                        )
                    await emit_event(self.pool, sub['broker_account_id'], 'open_rejected', trade_id,
                                     symbol=symbol, side=side, strategy=sub['strategy'],
                                     reason=f'la orden terminó en {status}')
                    return False

        # Si despues de 3 reintentos sigue sin confirmar → orphaned
        if not filled:
            async with self.pool.acquire() as conn:
                await conn.execute(
                    "UPDATE real_trades SET status='orphaned', error_message=$2, updated_at=now() WHERE id=$1",
                    trade_id, orphan_message('open', 'No confirmada tras 3 verificaciones (38s)')
                )
            logger.error(f"[REAL] Trade #{trade_id} {symbol} marcado como orphaned tras 3 verificaciones")
            await emit_event(self.pool, sub['broker_account_id'], 'open_unconfirmed', trade_id,
                             symbol=symbol, side=side, strategy=sub['strategy'])
            return False

        # orderId que no llegó en la respuesta (envío ambiguo): recuperarlo por orderLinkId
        if not order_id and link_id:
            order_id = ((await client.get_order(symbol, link_id=link_id)) or {}).get('orderId')

        # 7b. Calcular SL/TP reales con avgPrice real de ejecucion
        avg_price = filled_price
        sl, tp1, be = self._levels(strategy_instance, avg_price, side, sl_pct, signal_tp_pct, signal_be_pct)
        logger.info(f"[REAL] SL/TP reales calculados: sl={sl} tp={tp1} be={be} avg={avg_price}")
        liq_price = float((position or {}).get('liqPrice') or 0)
        leverage = float((position or {}).get('leverage') or 0) or None
        liq_risk = self._sl_beyond_liquidation(side, sl, liq_price)

        # 7c. Actualizar SL/TP reales en Bybit via trading-stop.
        # Si trailing_mode='fixed', se arma ADEMAS el trailing NATIVO de
        # Bybit (Bybit lo gestiona solo desde este momento). Modo 'stepped'
        # no tiene equivalente nativo, lo sigue manejando el bot.
        trailing_stop_price = None
        active_price = None
        if getattr(strategy_instance, 'trailing_mode', None) == 'fixed':
            configured_buffer = getattr(strategy_instance, 'trailing_activation_buffer_pct', None)
            # Bybit exige activePrice distinto al precio de entrada (rechaza
            # la orden si son iguales) - un buffer de 0 o ausente SIEMPRE
            # falla contra el exchange, a diferencia del backtest donde 0
            # es un valor valido (activacion inmediata simulada). Por eso
            # aca tratamos None Y <=0 como "no configurado", usando el
            # default seguro de 0.3%. Confirmado en real 2026-07-08: un
            # trade con buffer=0.0 (default de config sin el campo) genero
            # activePrice == entry_price exacto, Bybit lo rechazo con
            # 'TrailingProfit... should be less than session_average_price',
            # dejando la posicion con SL/TP provisional (entonces 5%/10%; hoy 2%/4%, D-13) sin trailing.
            # REAL-10 (revisado 2026-11-03): el mínimo es la constante compartida con el backtest y Paper
            # (NATIVE_TRAILING_MIN_BUFFER_PCT): los tres activan el trailing en el mismo punto con buffer 0.
            buffer_pct = ((configured_buffer if configured_buffer and configured_buffer > 0
                           else NATIVE_TRAILING_MIN_BUFFER_PCT) / 100)
            trailing_stop_price, active_price = compute_native_trailing_params(
                avg_price, side, strategy_instance.trailing_distance_pct, buffer_pct=buffer_pct
            )
            logger.info(f"[REAL] Trailing NATIVO armado: {symbol} trailingStop={trailing_stop_price} activePrice={active_price}")

        # D-73: cierre parcial en el TP. Si la config lo pide y la posición se puede partir al lote de Bybit, el TP de
        # Bybit queda vacío (0) y en su lugar se deja una orden límite «solo reducir» por esa parte al precio del TP.
        tp1_part = None
        frac = tp1_partial_fraction(strategy_instance)
        if frac is not None and tp1:
            tp1_part = partial_plan(size, frac, min_qty, qty_step)
            if tp1_part is None:
                await self.log_audit(trade_id, 'tp1_partial_skipped', {
                    'size': size, 'fraction': frac, 'min_qty': min_qty, 'qty_step': qty_step,
                    'reason': 'la parte o el resto quedan bajo el mínimo de Bybit: TP de siempre (cierra todo)'})
        if trailing_stop_price is not None and native_trailing_waits(strategy_instance, tp1_part is not None):
            trailing_stop_price = active_price = None   # D-1: se arma cuando se llene la parte del TP
            logger.info(f"[REAL] Trailing nativo de {symbol}: espera al cierre parcial (trailing solo para el resto)")
        ts_ok = await client.set_trading_stop(
            symbol, sl, 0 if tp1_part else tp1, trailing_stop=trailing_stop_price, active_price=active_price
        )
        tp1_order_id = tp1_link = None
        if tp1_part:
            tp1_link = client.new_order_link_id()
            tp1_price = round_to_tick(tp1, await client.get_tick_size(symbol))
            placed = await client.place_tp_limit(symbol, 'Sell' if side == 'long' else 'Buy', tp1_part, tp1_price, tp1_link)
            if placed:
                tp1_order_id = placed.get('orderId')
                await self.log_audit(trade_id, 'tp1_partial_order', {
                    'qty': tp1_part, 'price': tp1_price, 'order_id': tp1_order_id, 'order_link_id': tp1_link,
                    'unconfirmed': bool(placed.get('unconfirmed'))})
            else:
                # Sin la orden parcial, el TP de siempre: la posición nunca queda sin TP
                reason = getattr(client, 'last_order_error', None) or 'rechazada por Bybit'
                tp1_link = None
                ts_ok = await client.set_trading_stop(
                    symbol, sl, tp1, trailing_stop=trailing_stop_price, active_price=active_price)
                await self.log_audit(trade_id, 'tp1_partial_failed', {'qty': tp1_part, 'reason': reason,
                                                                      'fallback_full_tp': bool(ts_ok)})
        if not ts_ok:
            # REAL-01: la posición queda con el SL/TP provisional de la orden; el monitor reintenta cada minuto.
            logger.error(f"[REAL] trading-stop fallo para {symbol} #{trade_id} — posicion con SL provisional")
            await self.log_audit(trade_id, 'sl_tp_final_failed', {'sl': sl, 'tp': tp1, 'avg_price': avg_price})
            await emit_event(self.pool, sub['broker_account_id'], 'protection_failed', trade_id, symbol=symbol,
                             side=side, strategy=sub['strategy'], sl=sl, tp=tp1, stage='open')
        else:
            await self.log_audit(trade_id, 'sl_tp_final_set', {
                'sl': sl, 'tp': tp1, 'avg_price': avg_price
            })
            if trailing_stop_price is not None:
                await self.log_audit(trade_id, 'trailing_native_armed', {
                    'trailing_stop': trailing_stop_price, 'active_price': active_price
                })

        slippage_pct = abs(filled_price - entry_signal_price) / entry_signal_price * 100

        # 8. Actualizar a 'open' con precio real y SL/TP exactos
        update_ok = False
        for attempt in range(4):
            try:
                async with self.pool.acquire() as conn:
                    await conn.execute(
                        """
                        UPDATE real_trades
                        SET status = 'open', order_id = $1,
                            entry_price = $2, slippage_pct = $3,
                            sl = $4, tp = $5,
                            be_level = $6, original_sl = $4, leverage = COALESCE($10, leverage),
                            tp1_order_id = $8, tp1_order_link_id = $9,
                            updated_at = now()
                        WHERE id = $7
                        """,
                        order_id, filled_price, round(slippage_pct, 6),
                        sl, tp1, be, trade_id, tp1_order_id, tp1_link, leverage
                    )
                update_ok = True
                break
            except Exception as e:
                wait = [2, 5, 30][attempt] if attempt < 3 else 0
                logger.error(f"[REAL] UPDATE a open fallo (intento {attempt+1}): {e}")
                if wait:
                    await asyncio.sleep(wait)
        if not update_ok:
            logger.critical(
                f"[REAL] CRITICO: trade #{trade_id} {symbol} abierto en Bybit "
                f"order_id={order_id} pero no se pudo actualizar en DB tras 4 intentos."
            )
            # C5-15 (p95): no se informa «abierta». La fila sigue 'pending_open' (bloquea entradas nuevas, D-50) y la
            # conciliación la adopta con la posición de Bybit apenas pasen 3 min (el tick la adelanta). El SL/TP ya
            # está en Bybit.
            await emit_event(self.pool, sub['broker_account_id'], 'open_unconfirmed', trade_id, symbol=symbol,
                             side=side, strategy=sub['strategy'],
                             reason='ejecutada en Bybit; no se pudo guardar en la base: la conciliación la recupera')
            return False

        risk_real = (size * abs(filled_price - sl) / balance * 100) if balance else None
        await self.log_audit(trade_id, 'opened', {
            'order_id': order_id,
            'order_link_id': link_id,
            'risk_planned_pct': risk_pct,                     # C5-19 (p97): riesgo configurado (p186: con el semáforo)
            'risk_base_pct': base_risk_pct,                   # p186 (D-115): el de la suscripción, antes del semáforo
            'size_light': light,                              # p186: escalón, multiplicador y suma de las últimas
            'risk_real_pct': round(risk_real, 4) if risk_real is not None else None,   # con el fill y el SL final
            'filled_price': filled_price,
            'signal_price': entry_signal_price,
            'slippage_pct': slippage_pct,
            'balance_before': balance,
            'leverage': leverage,
            'liq_price': liq_price or None,
        })

        if liq_risk:
            # El SL nunca se ejecutaría: Bybit liquidaría antes (más pérdida + comisión de liquidación).
            logger.error(f"[REAL] #{trade_id} {symbol} {side}: SL {sl} más allá de la liquidación {liq_price} "
                         f"(apalancamiento {leverage}x) — cierre inmediato")
            await self.log_audit(trade_id, 'liquidation_risk', {'sl': sl, 'liq_price': liq_price, 'leverage': leverage})
            row = next((t for t in await self.get_open_trades(sub['broker_account_id']) if t['id'] == trade_id), None)
            closed = bool(row) and await self.close_trade(row, 'liquidation_risk', client, sub['broker_account_id'])
            await emit_event(self.pool, sub['broker_account_id'], 'liquidation_risk', trade_id, symbol=symbol,
                             side=side, sl=sl, liq_price=liq_price, leverage=leverage, closed=bool(closed))
            return False

        logger.info(
            f"[REAL] OPEN #{trade_id} {sub['strategy']} {symbol} {side.upper()} "
            f"@ {filled_price} (señal={entry_signal_price}) "
            f"SL={sl} TP={tp1} size={size} balance_before={balance}"
        )
        return True

    # ─────────────────────────────────────────────
    # Cerrar posicion real
    # ─────────────────────────────────────────────

    async def close_trade(self, trade: dict, exit_reason: str, client: BybitClient,
                           account_id: int, exit_price_override: float = None,
                           bybit_net_pnl: float | None = None, closed_size: float | None = None,
                           exit_time: datetime | None = None) -> bool:
        """exit_time (UTC sin tz): hora del cierre en Bybit (closed-pnl) cuando la posición ya cerró allí;
        None = ahora. La regla de señal ya operada depende de ella."""
        side   = trade['side']
        symbol = trade['symbol']
        # Si viene exit_price_override — posicion ya cerrada en Bybit por SL/TP
        if exit_price_override:
            fig = close_figures(side, float(trade["entry_price"]), exit_price_override,
                                float(closed_size or trade["size"]),
                                float(trade["balance_before"]) if trade.get("balance_before") else None, bybit_net_pnl)
            pnl, net_pnl, commission, pnl_pct = fig['pnl'], fig['net_pnl'], fig['commission'], fig['pnl_pct']
            balance_after = await client.get_balance() or 0
            async with self.pool.acquire() as conn:
                # Guarda status='open': evita que 2 ciclos de monitoreo que
                # detectan el mismo cierre casi simultaneo (ej. via SL nativo
                # de Bybit) se pisen entre si sobreescribiendo con un precio
                # de cierre distinto - el primero en llegar gana, el segundo
                # no encuentra fila que actualizar y no hace nada.
                result = await conn.execute(
                    "UPDATE real_trades SET status='closed', exit_price=$1, exit_reason=$2,"
                    " exit_time=COALESCE($9::timestamp, now()), pnl=$3, pnl_pct=$4, net_pnl=$5, commission=$6,"
                    " balance_after=$7, updated_at=now() WHERE id=$8 AND status IN ('open','pending_close')",
                    exit_price_override, exit_reason,
                    round(pnl,4), round(pnl_pct,4), round(net_pnl,4), round(commission,4),
                    balance_after, trade["id"], exit_time
                )
            if result == "UPDATE 0":
                logger.info(f"[REAL] CLOSE #{trade['id']} {symbol} omitido — ya estaba cerrado (cierre concurrente detectado)")
                return True
            logger.info(f"[REAL] CLOSE #{trade['id']} {symbol} override exit={exit_price_override} pnl={round(pnl,4)}")
            return True

        # Verificar que hay posicion abierta en Bybit
        try:
            position = await client.get_open_position(symbol)
        except BybitAPIError as e:
            logger.error(f"[REAL] close_trade #{trade['id']} {symbol}: error consultando Bybit ({e}) — abortando cierre, no se puede confirmar estado")
            return False
        if not position:
            # Ya cerrada en Bybit (SL/TP nativo, liquidación o cierre manual) entre el monitor y esta orden: se
            # liquida con SUS números (closed-pnl desde la apertura). El motivo sale del precio, no del llamador:
            # este cierre no lo ejecutó él. Sin closed-pnl todavía NO se cierra sin cifras (N-05): el trade queda
            # como está y el próximo ciclo o la reconciliación lo liquidan.
            logger.warning(f"[REAL] Trade #{trade['id']} {symbol} ya no tiene posición en Bybit — se liquida con su closed-pnl")
            settled = await self.settle_exchange_close(trade, client, account_id, epoch_ms(trade['entry_time']))
            if settled is None:
                logger.error(f"[REAL] CLOSE #{trade['id']} {symbol}: cerrada en Bybit sin closed-pnl todavía — "
                             f"se liquida en el próximo ciclo")
                await self.log_audit(trade['id'], 'close_unconfirmed', {'state': 'pnl_pending', 'requested': exit_reason})
                return False
            return settled

        # Reclamar el cierre: solo un proceso pasa el trade de 'open' a 'pending_close' y envía la orden (N-07)
        async with self.pool.acquire() as conn:
            claimed = await conn.execute(
                "UPDATE real_trades SET status = 'pending_close', updated_at = now() WHERE id = $1 AND status = 'open'",
                trade['id']
            )
        if claimed == "UPDATE 0":
            logger.warning(f"[REAL] CLOSE #{trade['id']} {symbol} omitido: ya no está 'open' (otro proceso lo cierra o lo cerró)")
            return False

        # Orden de cierre (lado contrario) - usa el tamano REAL de la posicion en Bybit (no el guardado en DB), por si
        # difieren (p. ej. un fill parcial al abrir: R-10).
        await self._cancel_tp1(trade, client)   # D-73: la orden parcial del TP no queda esperando
        close_side  = 'Sell' if side == 'long' else 'Buy'
        live_size   = float(position.get('size', 0) or 0)
        size        = live_size if live_size > 0 else float(trade['size'])
        since_ms    = int(datetime.now(timezone.utc).timestamp() * 1000) - 5000  # ventana del closed-pnl
        result      = await client.place_market_order(symbol, close_side, size, reduce_only=True)

        if result is None:
            # Rechazada: se decide por la posición REAL. Con reduceOnly un rechazo puede significar que ya
            # estaba en cero (110017) -> se liquida con Bybit; si sigue viva vuelve a 'open' y se reintenta.
            reason = getattr(client, 'last_order_error', None) or 'rechazada por Bybit'
            await self.log_audit(trade['id'], 'close_rejected', {'reason': reason})
            return await self._settle_unconfirmed_close(trade, exit_reason, client, account_id, None, since_ms,
                                                        reason=reason)

        close_order_id = result.get('orderId')
        close_link_id  = result.get('orderLinkId')

        # Esperar confirmacion (~30 s). Sin Filled NO se inventa el cierre con el precio de mercado.
        exit_price, filled_ms = None, None
        for _ in range(6):
            await asyncio.sleep(5)
            order = await client.get_order(symbol, close_order_id, link_id=close_link_id)
            if order and order.get('orderStatus') == 'Filled':
                close_order_id = close_order_id or order.get('orderId')
                exit_price = float(order.get('avgPrice') or 0) or await client.get_market_price(symbol)
                filled_ms = order.get('updatedTime')
                break
        if not exit_price:
            return await self._settle_unconfirmed_close(trade, exit_reason, client, account_id,
                                                        close_link_id, since_ms)

        # Liquidación con los números de Bybit (N-06, N-16): closed-pnl de esta orden (neto con comisiones y
        # funding reales, hora del cierre). Bybit lo indexa unos segundos después del Filled; si no llega, se
        # estima la comisión y la hora es la de ejecución de la orden, no la de este proceso.
        entry_price = float(trade['entry_price'])
        # D-73: con orden parcial del TP, la operación suma TODOS sus cierres desde la apertura (la parte del TP + este)
        partial_mode = bool(trade.get('tp1_order_link_id'))
        hist_since = epoch_ms(trade['entry_time']) if partial_mode else since_ms
        history = []
        for attempt in range(CLOSED_PNL_TRIES):
            history = await client.get_closed_pnl_history(symbol, entry_price, hist_since, limit=50)
            if sum(float(h.get('closedSize') or 0) for h in history) > 0:
                break
            history = []
            if attempt < CLOSED_PNL_TRIES - 1:
                await asyncio.sleep(CLOSED_PNL_WAIT_S)
        bybit_net = sum(float(h.get('closedPnl') or 0) for h in history) if history else None
        close_time = bybit_close_time(history) if history else None
        if close_time is None and filled_ms:
            close_time = datetime.fromtimestamp(int(filled_ms) / 1000, tz=timezone.utc).replace(tzinfo=None)
        if bybit_net is None:
            logger.warning(f"[REAL] CLOSE #{trade['id']} {symbol}: closed-pnl todavía no disponible — comisión estimada")

        if partial_mode:
            h_size = sum(float(h.get('closedSize') or 0) for h in history)
            if h_size > 0:   # salida promedio y tamaño de todos los tramos (los números de Bybit)
                exit_price = sum(float(h.get('cumExitValue') or 0) for h in history) / h_size
                size = h_size
            elif trade.get('tp1_partial_size') is not None:   # sin closed-pnl todavía: se suma la parte registrada
                part, p_price = float(trade['tp1_partial_size']), float(trade['tp1_partial_price'])
                exit_price = (exit_price * size + p_price * part) / (size + part)
                size += part
        balance_after = await client.get_balance()
        fig = close_figures(side, entry_price, exit_price, size,
                            float(trade['balance_before']) if trade.get('balance_before') else None,
                            bybit_net)
        pnl, net_pnl, commission, pnl_pct = fig['pnl'], fig['net_pnl'], fig['commission'], fig['pnl_pct']

        async with self.pool.acquire() as conn:
            await conn.execute(
                """
                UPDATE real_trades
                SET status = 'closed', close_order_id = $1,
                    exit_price = $2, exit_reason = $3, exit_time = $4,
                    pnl = $5, pnl_pct = $6, net_pnl = $7, commission = $8,
                    balance_after = $9, updated_at = now()
                WHERE id = $10 AND status = 'pending_close'
                """,
                close_order_id, exit_price, exit_reason,
                close_time or datetime.now(timezone.utc).replace(tzinfo=None),
                pnl, pnl_pct, net_pnl, commission, balance_after, trade['id']
            )

        await self.log_audit(trade['id'], 'closed', {
            'close_order_id': close_order_id,
            'exit_price': exit_price,
            'exit_reason': exit_reason,
            'pnl': pnl,
            'net_pnl': net_pnl,
            'commission': commission,
            'figures': fig['source'],
            **fee_breakdown(history, commission),
            'balance_after': balance_after,
        })

        logger.info(
            f"[REAL] CLOSE #{trade['id']} {trade['strategy']} {symbol} "
            f"{side.upper()} @ {exit_price} reason={exit_reason} "
            f"pnl={round(pnl, 2)} net_pnl={round(net_pnl, 2)} commission={round(commission, 4)}"
        )
        return True

    async def _settle_unconfirmed_close(self, trade: dict, exit_reason: str, client: BybitClient,
                                        account_id: int, link_id: str | None, since_ms: int,
                                        reason: str | None = None) -> bool:
        """
        Bybit no confirmó el Filled del cierre. Se decide por el estado REAL de la posición, nunca con el
        precio de mercado:
          - sigue abierta      -> vuelve a 'open'; el monitor reintenta el cierre (reduceOnly, sin riesgo de invertir)
          - ya no existe       -> se liquida con el closed-pnl de Bybit
          - Bybit no responde  -> queda 'pending_close'; el monitor lo resuelve en el próximo ciclo
        """
        trade_id, symbol = trade['id'], trade['symbol']
        try:
            position = await client.get_open_position(symbol)
        except BybitAPIError as e:
            logger.error(f"[REAL] CLOSE #{trade_id} {symbol} sin confirmar y Bybit no responde ({e}): queda pending_close")
            await self.log_audit(trade_id, 'close_unconfirmed', {'order_link_id': link_id, 'state': 'unknown'})
            await emit_event(self.pool, account_id, 'close_unconfirmed', trade_id, symbol=symbol,
                             exit_reason=exit_reason, reason=reason)
            return False
        live_size = float(position.get('size', 0) or 0) if position else 0.0
        if live_size > 0:
            async with self.pool.acquire() as conn:
                await conn.execute(
                    "UPDATE real_trades SET status='open', updated_at=now() WHERE id=$1 AND status='pending_close'",
                    trade_id
                )
            logger.error(f"[REAL] CLOSE #{trade_id} {symbol} NO ejecutado (posición viva {live_size}): vuelve a open")
            await self.log_audit(trade_id, 'close_not_filled', {'order_link_id': link_id, 'live_size': live_size})
            await emit_event(self.pool, account_id, 'close_failed', trade_id, symbol=symbol, exit_reason=exit_reason,
                             reason=reason or 'Bybit no confirmó la orden de cierre', live_size=live_size)
            return False
        settled = await self.settle_exchange_close(trade, client, account_id, since_ms, exit_reason=exit_reason)
        if settled is None:
            logger.error(f"[REAL] CLOSE #{trade_id} {symbol} cerrado en Bybit sin closed-pnl todavía: queda pending_close")
            await self.log_audit(trade_id, 'close_unconfirmed', {'order_link_id': link_id, 'state': 'pnl_pending'})
            return False
        return settled

    async def _exchange_close_reason(self, trade: dict, client, history: list[dict], exit_price: float) -> str:
        """Motivo de un cierre hecho por Bybit. Primero lo que dice la orden de cierre (R-16: TP/SL ejecutados con
        deslizamiento y el trailing nativo, cuyo SL móvil no está en la DB, quedaban 'closed_other'); si Bybit no lo
        dice, el precio de salida contra el SL/TP de la DB."""
        order, order_id = None, last_close_order_id(history)
        fetch = getattr(client, 'get_close_order', None)
        close_ms = epoch_ms(bybit_close_time(history) or datetime.now(timezone.utc).replace(tzinfo=None))
        if order_id and fetch:
            order = await fetch(trade['symbol'], order_id, close_ms)
        reason = close_trigger_reason(order, bool(trade.get('trailing_applied')), trade)
        source = 'bybit'
        if reason is None:
            source = 'price'
            sl, tp = float(trade['sl']), float(trade['tp'])
            sl_label = stop_exit_reason(trade['side'], sl, float(trade['entry_price']), bool(trade.get('be_activated')),
                                        bool(trade.get('trailing_applied')))   # D-40
            if trade['side'] == 'long':
                reason = sl_label if exit_price <= sl else 'take_profit_1' if exit_price >= tp else 'closed_other'
            else:
                reason = sl_label if exit_price >= sl else 'take_profit_1' if exit_price <= tp else 'closed_other'
        await self.log_audit(trade['id'], 'exit_reason_source', {
            'source': source, 'reason': reason, 'order_id': order_id,
            'stop_order_type': (order or {}).get('stopOrderType'), 'create_type': (order or {}).get('createType')})
        return reason

    async def settle_exchange_close(self, trade: dict, client: BybitClient, account_id: int,
                                    since_time_ms: int, exit_reason: str | None = None) -> bool | None:
        """
        La posición ya no existe en Bybit: registra el cierre con los números de Bybit.
        Devuelve el resultado de close_trade, o None si Bybit todavía no indexó el cierre.
        """
        entry   = float(trade['entry_price'])
        if trade.get('tp1_order_link_id'):   # D-73: la parte cerrada en el TP también es de esta operación
            since_time_ms = min(int(since_time_ms), epoch_ms(trade['entry_time']))
            await self._cancel_tp1(trade, client)
        history = await client.get_closed_pnl_history(trade['symbol'], entry, since_time_ms, limit=50)
        closed_size = sum(float(h.get('closedSize') or 0) for h in history)
        if closed_size <= 0:
            return None
        exit_price = sum(float(h.get('cumExitValue') or 0) for h in history) / closed_size
        net_pnl    = sum(float(h.get('closedPnl') or 0) for h in history)
        db_size    = float(trade['size'] or 0)
        if db_size > 0 and abs(closed_size - db_size) / db_size > 0.01:
            logger.warning(f"[REAL] #{trade['id']} {trade['symbol']}: tamaño cerrado en Bybit {closed_size} != DB {db_size}")
        if len(history) > 1:
            logger.info(f"[REAL] {trade['symbol']}: cierre dividido en {len(history)} tramos por Bybit")
        if exit_reason is None:
            exit_reason = await self._exchange_close_reason(trade, client, history, exit_price)
        return await self.close_trade(trade, exit_reason, client, account_id, exit_price_override=exit_price,
                                      bybit_net_pnl=net_pnl, closed_size=closed_size,
                                      exit_time=bybit_close_time(history))

    # ─────────────────────────────────────────────
    # Monitor: revisar posiciones abiertas
    # ─────────────────────────────────────────────

    async def _check_tp1_partial(self, trade: dict, client, account_id: int, position: dict,
                                 sl: float) -> tuple[float, bool, float]:
        """
        D-73: estado de la orden parcial del TP. Devuelve (sl, partial_mode, tp_de_bybit).
          - ejecutada: guarda tamaño, precio y hora de la parte cerrada; SL del resto a la entrada (break-even).
          - cancelada/rechazada sin ejecutar: vuelve el TP de siempre (todo) y la operación sigue como cualquier otra.
          - viva o sin respuesta: nada (se revisa el próximo ciclo).
        """
        trade_id, symbol, side = trade['id'], trade['symbol'], trade['side']
        entry, tp = float(trade['entry_price']), float(trade['tp'])
        order = await client.get_order(symbol, trade.get('tp1_order_id'), link_id=trade.get('tp1_order_link_id'))
        status = (order or {}).get('orderStatus')
        filled = float((order or {}).get('cumExecQty') or 0)
        if status in TP1_DONE_STATUSES and filled > 0:
            price = float(order.get('avgPrice') or 0) or tp
            t = order.get('updatedTime')
            t = datetime.fromtimestamp(int(t) / 1000, tz=timezone.utc).replace(tzinfo=None) if t else \
                datetime.now(timezone.utc).replace(tzinfo=None)
            async with self.pool.acquire() as conn:
                done = await conn.execute(
                    """UPDATE real_trades SET tp1_partial_size = $1, tp1_partial_price = $2, tp1_partial_time = $3,
                           tp1_order_id = COALESCE(tp1_order_id, $4), updated_at = now()
                       WHERE id = $5 AND tp1_partial_size IS NULL""",
                    filled, price, t, order.get('orderId'), trade_id)
            trade.update(tp1_partial_size=filled, tp1_partial_price=price, tp1_partial_time=t,
                         tp1_order_id=trade.get('tp1_order_id') or order.get('orderId'))
            if done == 'UPDATE 1':
                await self.log_audit(trade_id, 'tp1_partial_filled', {'qty': filled, 'price': price,
                                                                      'order_id': order.get('orderId'),
                                                                      'live_size': float(position.get('size') or 0)})
                logger.info(f"[REAL] TP PARCIAL #{trade_id} {symbol} {side} {filled} @ {price}")
            new_sl = max(sl, entry) if side == 'long' else min(sl, entry)
            if new_sl != sl:
                if await client.set_trading_stop(symbol, new_sl, 0):
                    async with self.pool.acquire() as conn:
                        await conn.execute("UPDATE real_trades SET sl=$1, be_activated=true, updated_at=now() WHERE id=$2",
                                           new_sl, trade_id)
                    trade['be_activated'] = True
                    return new_sl, True, 0
                logger.warning(f"[REAL] #{trade_id} {symbol}: SL del resto a la entrada no aceptado; se reintenta")
                return sl, True, 0
            async with self.pool.acquire() as conn:
                await conn.execute("UPDATE real_trades SET be_activated=true WHERE id=$1", trade_id)
            trade['be_activated'] = True
            return sl, True, 0
        if status in TP1_LOST_STATUSES:
            ok = await client.set_trading_stop(symbol, sl, tp)
            if ok:
                async with self.pool.acquire() as conn:
                    await conn.execute("UPDATE real_trades SET tp1_order_link_id = NULL, tp1_order_id = NULL, "
                                       "updated_at = now() WHERE id = $1", trade_id)
                trade['tp1_order_link_id'] = trade['tp1_order_id'] = None
            await self.log_audit(trade_id, 'tp1_partial_lost', {'status': status, 'full_tp_restored': bool(ok)})
            return sl, not ok, (0 if not ok else tp)
        return sl, True, 0

    async def _cancel_tp1(self, trade: dict, client) -> None:
        """D-73: la orden parcial del TP que sigue esperando se cancela al cerrar (solo reduce, pero no debe quedar
        viva para una posición futura de la misma moneda)."""
        if trade.get('tp1_order_link_id') and trade.get('tp1_partial_size') is None:
            if not await client.cancel_order(trade['symbol'], trade.get('tp1_order_id'), trade.get('tp1_order_link_id')):
                await self.log_audit(trade['id'], 'tp1_cancel_failed', {'order_link_id': trade.get('tp1_order_link_id')})

    async def _monitor_single_trade(self, trade: dict, client: BybitClient,
                                     price_cache: dict, account_id: int) -> dict:
        """
        Un trade abierto, con las reglas de backtest y paper. SL/TP los ejecuta Bybit;
        el bot mueve el SL (break-even, trailing del bot, volatilidad) y cierra por
        volatilidad o duración. Corre en paralelo por cuenta (monitor_open_trades).
        """
        outcome  = {"checked": 1, "closed": 0, "be_activated": 0, "errors": 0}
        symbol   = trade["symbol"]
        side     = trade["side"]
        entry    = float(trade["entry_price"])
        sl       = float(trade["sl"])
        tp       = float(trade["tp"])
        be_level = float(trade["be_level"]) if trade.get("be_level") else 0
        trade_id = trade["id"]
        long     = side == "long"

        strategy = self._trade_strategy(trade)
        if strategy is None:
            outcome["errors"] += 1
            return outcome

        # D-73: con la orden parcial del TP, el TP de Bybit queda vacío (0): lo cubre esa orden y, hecho el parcial,
        # el resto sigue sin TP (como el backtest).
        partial_mode = bool(trade.get("tp1_order_link_id"))
        tp_ex = 0 if partial_mode else tp

        async def move_sl(new_sl: float, label: str, extra_sql: str = "") -> bool:
            ok = await client.set_trading_stop(symbol, new_sl, tp_ex)
            if ok:
                async with self.pool.acquire() as conn:
                    await conn.execute(f"UPDATE real_trades SET sl=$1{extra_sql}, updated_at=now() WHERE id=$2",
                                       new_sl, trade_id)
                logger.info(f"[MONITOR] {label}: {symbol} #{trade_id} sl={new_sl}")
            else:
                logger.warning(f"[MONITOR] Fallo {label}: {symbol} #{trade_id} sl={new_sl}; se reintenta el próximo ciclo")
            return ok

        try:
            # 1. ¿Sigue abierta en Bybit?
            try:
                position = await client.get_open_position(symbol)
            except BybitAPIError as e:
                logger.error(f"[MONITOR] {symbol} #{trade_id}: error consultando Bybit ({e}) — se omite este ciclo, NO se marca cerrado")
                outcome["errors"] += 1
                return outcome

            if not position or float(position.get("size", 0) or 0) <= 0:
                # R-09 (p69): el closed-pnl se busca desde la APERTURA, como en los otros 4 puntos de liquidación. Con
                # updated_at, cualquier escritura posterior al cierre dejaba el tramo fuera y el trade quedaba
                # 'orphaned' (6 de 6 cierres hechos por Bybit entre el 09 y el 17-nov)
                since_ms = epoch_ms(trade['entry_time'])
                settled = await self.settle_exchange_close(trade, client, account_id, since_ms)
                if settled is None:  # Bybit puede tardar en indexar el cierre
                    await asyncio.sleep(3)
                    settled = await self.settle_exchange_close(trade, client, account_id, since_ms)
                if settled is None:
                    # NO inventar pnl: queda para el reconciliador
                    logger.error(f"[REAL] {symbol} #{trade_id}: cerrada en Bybit sin closed-pnl tras reintento — 'orphaned'")
                    async with self.pool.acquire() as conn:
                        await conn.execute(
                            """UPDATE real_trades SET status = 'orphaned', error_message = $2, updated_at = now()
                               WHERE id = $1 AND status IN ('open', 'pending_close')""",
                            trade_id, orphan_message('close', 'Posicion cerrada en Bybit, sin closed-pnl tras reintento')
                        )
                    outcome["errors"] += 1
                elif settled:
                    outcome["closed"] += 1
                else:
                    outcome["errors"] += 1
                return outcome

            # 1b. 'pending_close' con la posición viva: un cierre anterior quedó sin confirmar (Bybit no respondió).
            #     El monitor corre con el turno exclusivo de la cuenta, así que nadie más lo está cerrando: vuelve a
            #     'open' y sigue con las reglas normales (un cierre se reintenta reclamándolo de nuevo, N-07).
            if trade.get("status") == "pending_close":
                async with self.pool.acquire() as conn:
                    await conn.execute(
                        "UPDATE real_trades SET status='open', updated_at=now() WHERE id=$1 AND status='pending_close'",
                        trade_id
                    )
                trade["status"] = "open"
                logger.warning(f"[MONITOR] {symbol} #{trade_id}: cierre anterior sin confirmar y la posición sigue viva — vuelve a open")

            # 1b'. D-73: ¿se ejecutó la orden parcial del TP? Se registra la parte cerrada y el SL del resto pasa a la
            #      entrada. Si Bybit la canceló sin ejecutarla, vuelve el TP de siempre (la posición nunca queda sin TP).
            if partial_mode and trade.get("tp1_partial_size") is None:
                sl, partial_mode, tp_ex = await self._check_tp1_partial(trade, client, account_id, position, sl)

            # 1c. Trailing nativo (fixed): ¿activado? Si no, un trailing_applied heredado es un SL ficticio (R-12) y se
            #     repara ANTES del BE y de la alineación, que leen el SL de la DB.
            #     D-1 (p141): con «trailing solo para el resto» y orden parcial, el trailing nativo no existe hasta que
            #     se llena esa parte; entonces se arma (y se reintenta cada ciclo hasta que Bybit lo acepte).
            native_active = False
            native_waits = native_trailing_waits(
                strategy, bool(trade.get("tp1_order_link_id")) or trade.get("tp1_partial_size") is not None)
            if strategy.trailing_mode == "fixed" and not (native_waits and trade.get("tp1_partial_size") is None):
                if native_waits and not await self._native_armed(trade_id):
                    await self._arm_native_after_partial(trade, client, strategy, sl)
                native_active = await self._native_trailing_activated(trade, strategy, price_cache.get(symbol))
                if not native_active and trade.get("trailing_applied"):
                    sl = await self._repair_native_sync(trade, position, sl)

            # 2. SL/TP del exchange = los de la DB (p. ej. trading-stop fallido tras abrir).
            #    Con trailing nativo ya activo, Bybit es la fuente del SL: no se pisa.
            if not (strategy.trailing_mode == "fixed" and trade.get("trailing_applied")):
                ex_sl = float(position.get("stopLoss") or 0)
                ex_tp = float(position.get("takeProfit") or 0)
                # Bybit guarda los niveles redondeados a su paso de precio: una diferencia menor que un paso no es
                # desalineación (DOGE: TP 0.0562272 de la estrategia = 0.05622 en Bybit). Un paso entero sí lo es
                # (0,999: margen del redondeo de coma flotante). Sin paso conocido, la tolerancia de siempre (0,01 %).
                tick = await client.get_tick_size(symbol)
                tol = max(entry * 1e-4, tick * 0.999) if tick else entry * 1e-4

                def off(a: float, b: float) -> bool:
                    return abs(a - b) > tol

                mismatch = sl > 0 and (off(ex_sl, sl) or off(ex_tp, tp_ex))
                aligned = (await client.set_trading_stop(symbol, sl, tp_ex)) if mismatch else True
                if mismatch and aligned:
                    logger.warning(f"[MONITOR] {symbol} #{trade_id}: SL/TP en Bybit ({ex_sl}/{ex_tp}) alineados a DB ({sl}/{tp})")
                alerted = await self._protection_alerted(trade_id)
                if aligned and alerted:   # cierra el incidente abierto (también si se corrigió a mano en Bybit)
                    await self.log_audit(trade_id, 'sl_tp_realigned', {'sl': sl, 'tp': tp, 'exchange_sl': ex_sl,
                                                                       'exchange_tp': ex_tp})
                    await emit_event(self.pool, account_id, 'protection_restored', trade_id, symbol=symbol,
                                     side=side, sl=sl, tp=tp)
                elif not aligned:
                    logger.error(f"[MONITOR] {symbol} #{trade_id}: Bybit no acepta el SL/TP ({sl}/{tp}); "
                                 f"sigue con {ex_sl}/{ex_tp}, se reintenta el próximo ciclo")
                    if not alerted:   # abre el incidente una sola vez (no un registro por minuto)
                        await self.log_audit(trade_id, 'sl_tp_realign_failed', {'sl': sl, 'tp': tp, 'exchange_sl': ex_sl,
                                                                                'exchange_tp': ex_tp})
                        await emit_event(self.pool, account_id, 'protection_failed', trade_id, symbol=symbol,
                                         side=side, strategy=trade.get('strategy'), sl=sl, tp=tp,
                                         exchange_sl=ex_sl or None, exchange_tp=ex_tp or None, stage='monitor')

            current_price = price_cache.get(symbol)
            if current_price is None:
                return outcome

            needs_atr = strategy.volatility_protection_mode is not None or strategy.trailing_mode == "atr"
            closed_atr, closed_atr_avg = (await self._closed_atr(symbol, trade["interval"])) if needs_atr else (None, None)

            # 3. Break-even: precio actual O mecha de 1m desde la entrada (como backtest/paper);
            #    nunca baja un SL que el trailing ya subió
            be_hit = False
            if be_level > 0 and not trade["be_activated"]:
                be_hit = (long and current_price >= be_level) or (not long and current_price <= be_level)
                if not be_hit:
                    hi, lo = await self._minute_extremes_since_entry(trade)
                    be_hit = (long and hi is not None and hi >= be_level) or \
                             (not long and lo is not None and lo <= be_level)
            if be_hit:
                new_sl = max(sl, entry) if long else min(sl, entry)
                price_ok = current_price > new_sl if long else current_price < new_sl
                if new_sl != sl and not price_ok:
                    # El precio ya volvió más allá de la entrada: Bybit rechazaría ese SL. Se reintenta.
                    logger.warning(f"[MONITOR] {symbol} #{trade_id}: BE alcanzado pero precio {current_price} "
                                   f"ya cruzó la entrada {entry}; SL no movido, se reintenta el próximo ciclo")
                elif new_sl == sl:
                    async with self.pool.acquire() as conn:
                        await conn.execute("UPDATE real_trades SET be_activated=true WHERE id=$1", trade_id)
                    outcome["be_activated"] += 1
                elif await move_sl(new_sl, "BE activado", ", be_activated=true"):
                    sl = new_sl
                    outcome["be_activated"] += 1

            # 4. Trailing: 'fixed' = nativo de Bybit (armado al abrir); 'stepped'/'atr' = bot
            trail_gated = bool(getattr(strategy, 'trailing_after_tp1', False)) and trade.get("tp1_partial_size") is None
            if strategy.trailing_mode in ("stepped", "atr") and not trail_gated:
                # S-1 (p141): con la mecha de 1m de los últimos minutos, como backtest y Paper; si ese SL ya no protege
                # (el precio volvió por debajo), el del precio actual (Bybit rechazaría un SL del otro lado del precio)
                gated = bool(getattr(strategy, 'trailing_after_tp1', False))
                px = await self._trail_price(trade, current_price, gated)
                new_sl = strategy.calculate_trailing_sl(entry, side, px, sl, current_atr=closed_atr)
                if px != current_price and not (new_sl < current_price if long else new_sl > current_price):
                    new_sl = strategy.calculate_trailing_sl(entry, side, current_price, sl, current_atr=closed_atr)
                if new_sl != sl and await move_sl(new_sl, f"Trailing {strategy.trailing_mode}", ", trailing_applied=true"):
                    sl = new_sl
            elif strategy.trailing_mode == "fixed" and native_active:
                # Solo un trailing ACTIVADO (R-12), con el nivel del lado que protege y que mejora el SL vigente
                # (en Bybit conviven el stopLoss fijo y el trailing: protege el más cercano al precio).
                native_sl = await client.get_native_trailing_level(symbol)
                if native_sl is not None and round(native_sl, 8) != round(sl, 8):
                    protective = native_sl < current_price if long else native_sl > current_price
                    improves = native_sl > sl if long else native_sl < sl
                    if protective and improves:
                        async with self.pool.acquire() as conn:
                            await conn.execute("UPDATE real_trades SET sl=$1, trailing_applied=true WHERE id=$2",
                                               native_sl, trade_id)
                        sl = native_sl
                        logger.info(f"[MONITOR] Trailing nativo sincronizado: {symbol} #{trade_id} sl={native_sl}")
                    else:
                        logger.warning(f"[MONITOR] {symbol} #{trade_id}: nivel del trailing nativo {native_sl} descartado "
                                       f"(precio {current_price}, SL vigente {sl}: no protege o no mejora)")

            # 5. Protección por volatilidad (velas cerradas; 'widen' una sola vez por trade)
            if strategy.volatility_protection_mode and closed_atr is not None and closed_atr_avg is not None:
                vol = strategy.check_volatility_protection(sl, side, closed_atr, closed_atr_avg)
                if vol["action"] == "close":
                    success = await self.close_trade(trade, "volatility_protection", client, account_id)
                    outcome["closed" if success else "errors"] += 1
                    return outcome
                if vol["action"] == "widen" and vol["new_sl"] is not None and not trade.get("vol_widened"):
                    if await move_sl(vol["new_sl"], "SL ensanchado por volatilidad", ", vol_widened=true"):
                        sl = vol["new_sl"]
                        await self.log_audit(trade_id, "volatility_widen", {"new_sl": sl, "atr": closed_atr})

            # 6. Duración máxima en VELAS del intervalo (y max_duration_profit)
            max_bars = int(strategy.max_duration or 0)
            entry_time = trade["entry_time"]
            if entry_time.tzinfo is None:
                entry_time = entry_time.replace(tzinfo=timezone.utc)
            if max_bars > 0 and datetime.now(timezone.utc) - entry_time >= interval_delta(trade["interval"]) * max_bars:
                in_profit = current_price > entry if long else current_price < entry
                if not strategy.max_duration_profit or in_profit:
                    reason = "time_exit_profit" if strategy.max_duration_profit else "time_exit"
                    success = await self.close_trade(trade, reason, client, account_id)
                    outcome["closed" if success else "errors"] += 1

        except Exception as e:
            logger.error(f"[MONITOR] Error trade #{trade_id} {symbol}: {e}", exc_info=True)
            outcome["errors"] += 1

        return outcome

    async def monitor_open_trades(self, account_id: int, client: BybitClient) -> dict:
        open_trades = await self.get_open_trades(account_id)
        results     = {"checked": 0, "closed": 0, "be_activated": 0, "errors": 0}
        if not open_trades:
            return results

        unique_symbols = list({t["symbol"] for t in open_trades})
        prices = await asyncio.gather(
            *[client.get_market_price(s) for s in unique_symbols],
            return_exceptions=True
        )
        price_cache = {}
        for sym, p in zip(unique_symbols, prices):
            if isinstance(p, Exception) or p is None:
                continue
            price_cache[sym] = p

        semaphore = asyncio.Semaphore(5)

        async def _bounded(trade):
            async with semaphore:
                return await self._monitor_single_trade(trade, client, price_cache, account_id)

        trade_outcomes = await asyncio.gather(
            *[_bounded(t) for t in open_trades],
            return_exceptions=True
        )
        for outcome in trade_outcomes:
            if isinstance(outcome, Exception):
                logger.error(f"[MONITOR] Excepcion no capturada procesando un trade: {outcome}")
                results["checked"] += 1
                results["errors"] += 1
                continue
            for key in results:
                results[key] += outcome.get(key, 0)

        return results

    # Buscar nuevas señales
    # ─────────────────────────────────────────────

    async def check_new_signals(self, sub: dict, strategy_instance,
                                 client: BybitClient, entries_allowed: bool = True) -> str:
        """
        Señal de la última vela cerrada para una suscripción ejecutable (ella y su config Paper activas).
        - Con posición abierta de la suscripción: salida por señal opuesta (misma regla que el motor y Paper) si su
          snapshot la tiene; con close_on_opposite se invierte, solo si el cierre quedó confirmado en Bybit.
        - Sin posición: entrada normal. entries_allowed=False (cuenta pausada o kill switch) bloquea entradas y
          reversas, pero no la salida por señal opuesta.
        """
        symbol   = sub['symbol']
        interval = sub['interval']
        account_id = sub['broker_account_id']

        open_row  = await self.get_open_trade_for_subscription(sub['subscription_id'])
        exit_rule = opposite_exit_rule(self._snapshot(open_row)) if open_row is not None else None
        if open_row is not None and exit_rule is None:
            return f"{symbol}: ya tiene posicion abierta"
        if open_row is None:
            if not entries_allowed:
                return f"{symbol}: entradas bloqueadas (cuenta pausada o kill switch)"
            # Verificar duplicado en DB (cualquier suscripción de la cuenta en el mismo símbolo)
            if await self.has_open_trade(sub['subscription_id'], symbol):
                return f"{symbol}: ya tiene posicion abierta"
            # Verificar duplicado en Bybit (doble verificacion)
            try:
                bybit_position = await client.get_open_position(symbol)
            except BybitAPIError as e:
                return f"{symbol}: error consultando Bybit, se omite apertura por seguridad ({e})"
            if bybit_position:
                return f"{symbol}: posicion abierta en Bybit (no registrada en DB)"

        # Velas CERRADAS (por tiempo): señal y régimen como en backtest y paper
        now = datetime.now(timezone.utc)
        df, pending = final_closed_bars(await self.get_bars(symbol, interval), interval, now)
        if df is None or len(df) < 64:
            return f"{symbol}: datos insuficientes"
        if pd.to_datetime(df['time'].iloc[-1], utc=True) + 2 * interval_delta(interval) <= now:
            return f"{symbol}: falta la última vela cerrada (collector atrasado), no se opera"
        if pending is not None:   # D-39: la vela cerró pero la base aún no tiene sus valores finales
            return pending_text(symbol, pending)

        regime = await self.get_current_regime(
            df, trending_threshold=strategy_instance.regime_adx_trending,
            ranging_threshold=strategy_instance.regime_adx_ranging,
            ambiguous_as=strategy_instance.regime_ambiguous_as
        )
        regime_ok = strategy_instance.should_operate(regime)
        if not regime_ok and open_row is None:   # la salida por señal opuesta no mira el régimen (igual que el motor)
            return f"{symbol}: regimen no permitido ({regime})"

        if strategy_instance.macro_trend_filter:  # velas H4 cerradas (y completas, D-39) para la tendencia macro
            strategy_instance.macro_df, pending = final_closed_bars(await self.get_bars(symbol, '240'), '240', now)
            if pending is not None:
                return pending_text(symbol, pending, 'vela H4 de la tendencia macro')
        if strategy_instance.btc_filter_applies():  # velas H4 cerradas (y completas) de BTC para la tendencia de BTC
            strategy_instance.btc_macro_df, pending = final_closed_bars(await self.get_bars('BTCUSDT', '240'), '240', now)
            if pending is not None:
                return pending_text(symbol, pending, 'vela H4 de BTC')
        df = strategy_instance.with_levels(strategy_instance.compute_signals(df))   # D-45 (si el modo está activo)

        last_closed = df.iloc[-1]  # df solo contiene velas cerradas
        signal = int(last_closed['signal'])
        reversal = False
        closed_note = ''

        if open_row is not None:
            # Señal contraria a la posición en una vela que cerró DESPUÉS de la entrada (la que la abrió no cuenta)
            candle_open = pd.to_datetime(last_closed['time'], utc=True).to_pydatetime()
            opened_at   = open_row['entry_time']
            if opened_at.tzinfo is None:
                opened_at = opened_at.replace(tzinfo=timezone.utc)
            opposite = (open_row['side'] == 'long' and signal == -1) or (open_row['side'] == 'short' and signal == 1)
            if not opposite or candle_open + interval_delta(interval) <= opened_at:
                return f"{symbol}: ya tiene posicion abierta"
            if not await self.close_trade(open_row, 'opposite_signal', client, account_id):
                return f"{symbol}: señal opuesta, cierre no confirmado en Bybit; se reintenta el próximo ciclo"
            closed_note = f"{symbol}: CERRADA {open_row['side']} por señal opuesta"
            if exit_rule == 'exit':
                return closed_note
            if not entries_allowed:
                return f"{closed_note}; entradas bloqueadas, sin reversa"
            if not regime_ok:
                return f"{closed_note}; regimen no permitido ({regime}), sin reversa"
            reversal = True

        if signal == 0:
            return f"{symbol}: sin señal"
        side = 'long' if signal == 1 else 'short'
        if not strategy_instance.allows_side(side):   # allow_short desactivado (misma regla que backtest y paper)
            return (f"{closed_note}; short no permitido, sin reversa" if reversal
                    else f"{symbol}: señal short ignorada (short no permitido)")
        lv = auto_levels.row_levels(last_closed)   # SL de la estrategia o automático; TP/BE automáticos (D-45)
        candle_time = last_closed['time']
        if hasattr(candle_time, 'tzinfo') and candle_time.tzinfo is not None:
            candle_time = candle_time.tz_convert('UTC').tz_localize(None)
        if not reversal:
            async with self.pool.acquire() as conn:
                # Regla del motor (igual que Paper): la señal de la vela que cierra en T solo abre si en T no había
                # posición y nadie entró desde T. exit_time >= T = seguía abierta en T o la señal ya se consumió en
                # una salida por señal opuesta. Filas sin exit_time (error/failed) solo cuentan por entry_time.
                already_traded = await conn.fetchrow(
                    """SELECT id FROM real_trades
                       WHERE subscription_id = $1 AND symbol = $2
                         AND (entry_time >= $3 OR exit_time >= $3)
                       ORDER BY entry_time DESC LIMIT 1""",
                    sub['subscription_id'], symbol, candle_time + interval_delta(interval)
                )
            if already_traded:
                return f"{symbol}: señal ya operada en esta vela (trade #{already_traded['id']})"

        limit = await self.entry_limit_reason(account_id)
        if limit:
            return (f"{closed_note}; límite de riesgo — {limit}, sin reversa" if reversal
                    else f"{symbol}: límite de riesgo — {limit} (sin entrada)")

        if reversal:
            # La reversa solo sale con la posición en cero en Bybit (nunca dos posiciones a la vez)
            try:
                live = await client.get_open_position(symbol)
            except BybitAPIError as e:
                return f"{closed_note}; Bybit no confirma la posición en cero ({e}), sin reversa"
            if live:
                return f"{closed_note}; Bybit aún muestra posición, sin reversa"

        entry_price = await client.get_market_price(symbol)

        if entry_price is None:
            return f"{closed_note}; error obteniendo precio, sin reversa" if reversal else f"{symbol}: error obteniendo precio"
        # D-76: señal vencida (tarde o con el precio ya camino al TP): no se abre y queda en el registro
        stale = stale_signal_reason(pd.Timestamp(candle_time).to_pydatetime() + interval_delta(interval),
                                    datetime.now(timezone.utc).replace(tzinfo=None), float(last_closed['close']),
                                    float(entry_price), side, lv['tp'] if lv['tp'] is not None else strategy_instance.tp_pct)
        if stale:
            logger.warning(f"[REAL] {symbol} {side}: {stale} — no se abre")
            return f"{closed_note}; {stale}, sin reversa" if reversal else f"{symbol}: {stale} (sin entrada)"
        label = 'REVERSA' if reversal else 'ABIERTA'
        try:
            success = await self.open_trade(sub, strategy_instance, side,
                                            entry_price, regime, client, lv['sl'], lv['tp'], lv['be'])
            return f"{symbol}: {label if success else 'ERROR'} {side} @ {entry_price}"
        except Exception as e:
            logger.error(f"[REAL] open_trade exception {symbol}: {e}", exc_info=True)
            return f"{symbol}: EXCEPTION {side} @ {entry_price}: {str(e)}"
