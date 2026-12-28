"""
Endpoint Real Trading V2
Recibe las credenciales ya descifradas desde Laravel (cast `encrypted` del modelo) en cada pedido. El motor nunca lee
credenciales de la base ni necesita el APP_KEY de Laravel (R-05, p65: se quitó el descifrado propio, que era código
muerto). Los 422 no repiten el pedido (R-07, main.py).
"""

import asyncio
from db import get_json_pool
import logging
import os
from datetime import datetime, timedelta, timezone
from fastapi import APIRouter, HTTPException, Header
from pydantic import BaseModel
from typing import Optional
from dotenv import load_dotenv

from trading.real_trader import (RealTrader, BybitClient, CIRCUIT_BREAKER_THRESHOLD, BybitAPIError,
                                 ORDER_DEAD_STATUSES, epoch_ms, executed_qty,
                                 orphan_message, is_close_orphan)
from trading.risk_manager import RiskManager
from trading import black_light, execution_ledger
from trading.broker_events import emit_event, manual_position_actions
from trading.bybit_client import api_permission_problems

load_dotenv()
logger = logging.getLogger(__name__)
router = APIRouter()

DB_DSN = f"postgresql://{os.getenv('DB_USER')}:{os.getenv('DB_PASSWORD')}@{os.getenv('DB_HOST')}:{os.getenv('DB_PORT')}/{os.getenv('DB_NAME')}"
INTERNAL_API_KEY = os.getenv('INTERNAL_API_KEY', '')

class SubscriptionPayload(BaseModel):
    subscription_id:          int
    user_id:                  int
    broker_account_id:        int
    paper_strategy_config_id: Optional[int] = None
    strategy:                 str
    symbol:                   str
    interval:                 str
    strategy_class:           Optional[str] = None
    config_params:            Optional[dict] = None
    risk_override_pct:        Optional[float] = None   # sin declararlo Pydantic lo descartaba
    # False: suscripción de un usuario inactivo con operaciones vivas -> se gestionan hasta terminar su ciclo (salida
    # por señal opuesta incluida), sin entradas ni reversas. Ausente (Laravel anterior a p62) = True.
    entries_allowed:          bool = True


class AccountPayload(BaseModel):
    id:           int
    broker:       str
    account_type: str
    api_key:      str
    api_secret:   str
    subscriptions: list[SubscriptionPayload]
    # False: cuenta pausada con posiciones abiertas -> se gestionan (BE, trailing, tiempo) pero no se abre nada
    entries_allowed: bool = True


def _build_broker_client(account) -> BybitClient:
    """Cliente del broker de la cuenta. Hoy solo Bybit."""
    if account.broker != 'bybit':
        raise ValueError(f"Broker no soportado en Real: {account.broker}")
    return BybitClient(
        api_key      = account.api_key,
        api_secret   = account.api_secret,
        account_type = account.account_type,
    )


class RealTickRequest(BaseModel):
    accounts: list[AccountPayload]


def instantiate_strategy(sub: SubscriptionPayload):
    """Misma construcción que paper y backtest (strategy_code compilado + params de la config)."""
    from backtesting.strategies.loader import build_strategy
    params = dict(sub.config_params or {})
    if not params:
        raise ValueError(f"Suscripción #{sub.subscription_id} sin config_params")
    params['symbol']   = sub.symbol
    params['interval'] = sub.interval
    instance = build_strategy(params)
    instance.params = params
    return instance


# Estado de las claves por cuenta (en memoria del motor): solo se emite evento en los cambios.
_auth_state: dict[int, bool] = {}

# Última decisión de señal por suscripción (en memoria del motor). Real devuelve a Laravel el motivo de cada
# suscripción pero Laravel solo registra conteos: el motivo de no abrir se perdía (19-nov, LINK). Se escribe en
# engine.log solo cuando cambia (una línea por suscripción y vela, no una por minuto); tras un reinicio, la primera.
_signal_reason: dict[int, str] = {}


def _log_signal_reason(account_id: int, subscription_id: int, strategy: str, result) -> None:
    text = str(result)
    if _signal_reason.get(subscription_id) == text:
        return
    _signal_reason[subscription_id] = text
    logger.info(f"[REAL-SEÑAL] cuenta {account_id} · {strategy} (suscripción {subscription_id}): {text}")


async def _track_auth(pool, account_id: int, ok: bool | None, reason: str) -> None:
    """Emite api_auth_failed / api_auth_ok solo al cambiar el estado (y el primer OK tras arrancar el motor,
    que cierra un aviso que hubiera quedado abierto). ok=None (no se pudo saber) no cambia nada."""
    if ok is None:
        return
    prev = _auth_state.get(account_id)
    _auth_state[account_id] = ok
    if ok is False and prev is not False:
        await emit_event(pool, account_id, 'api_auth_failed', reason=reason)
    elif ok is True and prev is not True:
        await emit_event(pool, account_id, 'api_auth_ok')


# Permisos de la clave por cuenta (REAL-09, opción A del dueño: solo avisa, la cuenta sigue operando).
# Se revisan una vez al día por cuenta; si Bybit no responde, se reintenta en una hora.
PERMISSIONS_CHECK_EVERY = timedelta(hours=24)
PERMISSIONS_RETRY_AFTER = timedelta(hours=1)
_perm_state: dict[int, bool] = {}
_perm_next_check: dict[int, datetime] = {}


async def _track_permissions(pool, account_id: int, client, now: datetime | None = None) -> None:
    """Emite api_permissions_bad / api_permissions_ok solo al cambiar (y el primero tras arrancar el motor:
    Laravel no repite un incidente abierto ni avisa un cierre si no había incidente). Nunca bloquea el tick."""
    now = now or datetime.now(timezone.utc)
    if now < _perm_next_check.get(account_id, now - timedelta(seconds=1)):
        return
    try:
        info = await client.get_api_key_info()
    except Exception as e:  # noqa: BLE001 - un fallo aquí no puede frenar la gestión de posiciones
        logger.error(f"[REAL] permisos de la clave (cuenta {account_id}): {e}")
        info = None
    if info is None:
        _perm_next_check[account_id] = now + PERMISSIONS_RETRY_AFTER
        return
    _perm_next_check[account_id] = now + PERMISSIONS_CHECK_EVERY
    problems = api_permission_problems(info)
    prev = _perm_state.get(account_id)
    _perm_state[account_id] = not problems
    if problems and prev is not False:
        await emit_event(pool, account_id, 'api_permissions_bad', problems=problems)
    elif not problems and prev is not True:
        await emit_event(pool, account_id, 'api_permissions_ok')


async def _process_account(trader, account):
    account_key     = f"account_{account.id}_{account.broker}"
    account_results = {}
    try:
        client = _build_broker_client(account)
        auth_ok, auth_reason = await client.check_auth()
        await _track_auth(trader.pool, account.id, auth_ok, auth_reason)
        if auth_ok is False:
            return account_key, {"error": f"Bybit rechaza las claves API: {auth_reason}"}
        await trader.ensure_month_baseline(account.id, client)
        await trader.ensure_loss_pause_end(account.id, client)   # D-66
        await _track_permissions(trader.pool, account.id, client)
        await black_light.refresh(trader.pool)   # p209 (D-136): estado para la pantalla

        entries_allowed = account.entries_allowed
        error_count = await trader.get_circuit_breaker_errors(account.id) if entries_allowed else 0
        if error_count >= CIRCUIT_BREAKER_THRESHOLD:
            last_errors = await trader.get_last_error_messages(account.id)
            non_critical_patterns = [
                'firma', 'timestamp', '10001', 'stopLoss', 'takeProfit',
                'rechazada por bybit', 'qty', 'invalid', 'no confirmada'
            ]
            critical = any(
                msg and not any(p in msg.lower() for p in non_critical_patterns)
                for msg in last_errors
                if msg
            )
            if critical:
                await trader.pause_account(
                    account.id,
                    f"{error_count} errores criticos en las ultimas 2h"
                )
                logger.error(f"[CIRCUIT] Cuenta {account.id} pausada por {error_count} errores criticos")
                entries_allowed = False  # las posiciones abiertas se siguen gestionando en este mismo tick
            else:
                await trader.clear_non_critical_errors(account.id)
                logger.warning(f"[CIRCUIT] {error_count} errores no criticos ignorados para cuenta {account.id}")

        monitor_result = await trader.monitor_open_trades(account.id, client)
        account_results["monitor"] = monitor_result

        # Cuenta pausada o kill switch: sin entradas ni reversas, pero las posiciones abiertas con salida por señal
        # opuesta se siguen gestionando (igual que Paper). check_new_signals sale enseguida si no hay posición.
        kill = await RiskManager(trader.pool).is_kill_switch_active()
        entries_ok = entries_allowed and not kill
        if not entries_allowed:
            account_results["entries"] = "Cuenta pausada — solo se gestionan las posiciones abiertas"
        elif kill:
            account_results["entries"] = "KILL SWITCH activo — sin nuevas entradas"

        signal_results = {}
        for sub in account.subscriptions:
            sub_dict = sub.dict()
            try:
                strategy = instantiate_strategy(sub)
                sub_dict["broker"] = account.broker
                result   = await trader.check_new_signals(sub_dict, strategy, client,
                                                          entries_allowed=entries_ok and sub.entries_allowed)
                signal_results[sub.strategy] = result
                _log_signal_reason(account.id, sub.subscription_id, sub.strategy, result)
            except Exception as e:
                logger.error(f"[REAL] Error procesando {sub.strategy}: {e}")
                signal_results[sub.strategy] = f"ERROR: {str(e)}"

        account_results["signals"] = signal_results
        # MEJ-004 (p89): partes de Bybit de las operaciones recién abiertas o cerradas (solo lectura; nunca frena el tick)
        try:
            account_results["executions"] = len(await execution_ledger.process_pending(trader.pool, trader, client, account.id))
        except Exception as e:   # noqa: BLE001
            logger.warning(f"[REAL] Cuenta {account.id}: libro de ejecuciones no disponible: {type(e).__name__}: {e}")
        return account_key, account_results

    except Exception as e:
        logger.error(f"[REAL] Error procesando cuenta {account.id}: {e}")
        return account_key, {"error": f"Error inesperado procesando la cuenta: {str(e)}"}


_account_locks: dict[int, asyncio.Lock] = {}

# Espera máxima del circuit breaker y de la reconciliación por el turno de una cuenta (s). Menor que los timeouts
# HTTP de sus jobs (25 s y 90 s): si se agota, la cuenta se omite y queda para el próximo ciclo.
CIRCUIT_BREAKER_LOCK_WAIT = 15.0
RECONCILE_LOCK_WAIT = 20.0
# El tick también espera (R-14): circuit breaker y tick salen del mismo schedule:run cada minuto y llegan casi juntos;
# con espera 0 el tick se omitía minuto tras minuto y las posiciones quedaban sin BE, trailing ni cierre por tiempo.
# Menor que el timeout HTTP de RealTradingAccountTickJob (60 s).
TICK_LOCK_WAIT = 15.0


async def _exclusive(account_id: int, wait: float, work):
    """
    Turno exclusivo de la cuenta para todo lo que abre, cierra o reescribe sus trades: tick, circuit breaker y
    reconciliación nunca corren a la vez sobre la misma cuenta (N-07). Un solo proceso del motor (uvicorn sin
    --workers): el candado es de memoria. wait=0 (tick, cada minuto): si la cuenta está ocupada se omite; wait>0:
    espera hasta ese plazo. Devuelve (True, resultado de work()) o (False, None) si no obtuvo el turno.
    """
    lock = _account_locks.setdefault(account_id, asyncio.Lock())
    if wait <= 0:
        if lock.locked():
            return False, None
        await lock.acquire()   # libre: no suspende
    else:
        try:
            await asyncio.wait_for(lock.acquire(), timeout=wait)
        except asyncio.TimeoutError:
            return False, None
    try:
        return True, await work()
    finally:
        lock.release()


async def _process_account_locked(trader, account):
    """Un tick a la vez por cuenta. Espera su turno hasta TICK_LOCK_WAIT (el circuit breaker o la reconciliación pueden
    tenerla unos segundos); si se agota, se omite con 'skipped' (estructura que Laravel distingue de 'signals')."""
    got, result = await _exclusive(account.id, TICK_LOCK_WAIT, lambda: _process_account(trader, account))
    if not got:
        logger.warning(f"[REAL] Tick de la cuenta {account.id} omitido: ocupada más de {TICK_LOCK_WAIT:g} s")
        return f"account_{account.id}_{account.broker}", {
            "skipped": f"la cuenta tiene otro proceso en curso más de {TICK_LOCK_WAIT:g} s: tick omitido"}
    return result


@router.post('/real/tick')
async def real_tick(
    request: RealTickRequest,
    x_internal_api_key: str = Header(None, alias='X-Internal-API-Key'),
):
    if x_internal_api_key != INTERNAL_API_KEY:
        raise HTTPException(status_code=401, detail='Unauthorized')

    # max_size=5: cada pedido ahora maneja tipicamente UNA cuenta (desde
    # RealTradingAccountTickJob), coincide con el limite de 5 trades
    # simultaneos por cuenta (semaphore en monitor_open_trades). Antes
    # necesitaba mas margen porque un solo pedido procesaba TODAS las
    # cuentas juntas.
    pool    = await get_json_pool()  # compartido (db.py), con codec jsonb
    trader  = RealTrader(pool)
    results = {}

    try:
        if not request.accounts:
            return {'status': 'ok', 'message': 'Sin cuentas activas', 'results': {}}

        account_results_list = await asyncio.gather(
            *[_process_account_locked(trader, account) for account in request.accounts],
            return_exceptions=True
        )
        for item in account_results_list:
            if isinstance(item, Exception):
                logger.error(f"[REAL] Excepcion no capturada procesando una cuenta: {item}")
                continue
            account_key, account_results = item
            results[account_key] = account_results

    finally:
        await pool.close()

    return {'status': 'ok', 'results': results}


@router.post('/real/circuit-breaker-max-loss')
async def circuit_breaker_max_loss(
    request: RealTickRequest,
    x_internal_api_key: str = Header(None, alias='X-Internal-API-Key'),
):
    if x_internal_api_key != INTERNAL_API_KEY:
        raise HTTPException(status_code=401, detail='Unauthorized')

    pool    = await get_json_pool()  # compartido (db.py), con codec jsonb
    trader  = RealTrader(pool)
    results = {}

    try:
        if not request.accounts:
            return {'status': 'ok', 'message': 'Sin cuentas activas', 'results': {}}

        async def _check_account(account):
            client = _build_broker_client(account)
            try:
                got, result = await _exclusive(account.id, CIRCUIT_BREAKER_LOCK_WAIT,
                                               lambda: trader.check_max_loss_circuit_breaker(account.id, client))
                if not got:
                    logger.warning(f"[CIRCUIT-MAXLOSS] Cuenta {account.id} ocupada más de {CIRCUIT_BREAKER_LOCK_WAIT:g} s: "
                                   f"se revisa en el próximo ciclo")
                    return account.id, {"skipped": "cuenta ocupada por otro proceso"}
                return account.id, result
            except Exception as e:
                logger.error(f"[CIRCUIT-MAXLOSS] Error inesperado en cuenta {account.id}: {e}")
                return account.id, {"error": str(e)}

        account_results_list = await asyncio.gather(
            *[_check_account(account) for account in request.accounts],
            return_exceptions=True
        )
        for item in account_results_list:
            if isinstance(item, Exception):
                logger.error(f"[CIRCUIT-MAXLOSS] Excepcion no capturada: {item}")
                continue
            account_id, account_result = item
            results[f"account_{account_id}"] = account_result

    finally:
        await pool.close()

    return {'status': 'ok', 'results': results}


# ── p160 (D-95): cierre manual de una operación Real desde /trading ──────────────────────────────────────────────
# Cierra TODA la posición con RealTrader.close_trade (la misma de siempre: reclama open -> pending_close antes de enviar,
# orden reduceOnly, cancela la parcial del TP, liquida con el closed-pnl de Bybit y audita), con el turno exclusivo de la
# cuenta (no choca con el tick, el circuit breaker ni la conciliación). Responde enseguida (202) y el cierre sigue en
# segundo plano con el turno tomado; la pantalla consulta el estado de la operación. No toca circuit breaker, límites,
# señales ni la suscripción.
MANUAL_CLOSE_LOCK_WAIT = 10.0   # menor que el timeout HTTP de Laravel (20 s)
MANUAL_CLOSE_REASON = 'manual_close'
_manual_close_tasks: set = set()   # referencia fuerte a las tareas en curso (si no, el recolector las puede cortar)


class AccountRef(BaseModel):
    id:           int
    broker:       str
    account_type: str
    api_key:      str
    api_secret:   str


class ManualCloseRequest(BaseModel):
    account:  AccountRef
    trade_id: int
    user_id:  int


class ManualCloseRefused(Exception):
    def __init__(self, status: int, message: str):
        super().__init__(message)
        self.status, self.message = status, message


async def start_manual_close(trader, account_id: int, trade_id: int, user_id: int, client,
                             wait: float = MANUAL_CLOSE_LOCK_WAIT) -> asyncio.Task:
    """Toma el turno de la cuenta, verifica que la operación sea de esa cuenta y esté 'open', audita el pedido y lanza
    el cierre en segundo plano (la tarea suelta el turno al terminar). Rechazos: ManualCloseRefused(404 | 409)."""
    lock = _account_locks.setdefault(account_id, asyncio.Lock())
    try:
        await asyncio.wait_for(lock.acquire(), timeout=wait)
    except asyncio.TimeoutError:
        raise ManualCloseRefused(409, 'La cuenta está ocupada (tick o conciliación en curso). Intenta de nuevo en unos segundos.')
    launched = False
    try:
        async with trader.pool.acquire() as conn:
            row = await conn.fetchrow("SELECT * FROM real_trades WHERE id = $1 AND broker_account_id = $2", trade_id, account_id)
        if row is None:
            raise ManualCloseRefused(404, 'La operación no existe en esta cuenta.')
        trade = dict(row)
        if trade.get('status') != 'open':
            raise ManualCloseRefused(409, f"La operación ya no está abierta (estado: {trade.get('status')}): no se envía otra orden.")
        await trader.log_audit(trade_id, 'manual_close_requested', {'user_id': user_id})
        logger.info(f"[REAL] CIERRE MANUAL #{trade_id} {trade.get('symbol')} pedido por el usuario {user_id} (cuenta {account_id})")

        async def _run():
            try:
                done = await trader.close_trade(trade, MANUAL_CLOSE_REASON, client, account_id)
                await trader.log_audit(trade_id, 'manual_close_result', {'user_id': user_id, 'closed': bool(done)})
            except Exception as e:  # noqa: BLE001 - se registra; el monitor resuelve un pending_close que quede
                logger.error(f"[REAL] CIERRE MANUAL #{trade_id}: error inesperado: {type(e).__name__}: {e}")
                await trader.log_audit(trade_id, 'manual_close_result', {'user_id': user_id, 'closed': False,
                                                                         'error': f'{type(e).__name__}: {e}'})
            finally:
                lock.release()

        task = asyncio.create_task(_run())
        _manual_close_tasks.add(task)
        task.add_done_callback(_manual_close_tasks.discard)
        launched = True
        return task
    finally:
        if not launched:
            lock.release()


@router.post('/real/close-trade', status_code=202)
async def manual_close_trade(
    request: ManualCloseRequest,
    x_internal_api_key: str = Header(None, alias='X-Internal-API-Key'),
):
    if x_internal_api_key != INTERNAL_API_KEY:
        raise HTTPException(status_code=401, detail='Unauthorized')
    pool   = await get_json_pool()
    trader = RealTrader(pool)
    try:
        client = _build_broker_client(request.account)
        await start_manual_close(trader, request.account.id, request.trade_id, request.user_id, client)
    except ManualCloseRefused as e:
        raise HTTPException(status_code=e.status, detail=e.message)
    except ValueError as e:   # broker no soportado
        raise HTTPException(status_code=422, detail=str(e))
    return {'status': 'closing', 'trade_id': request.trade_id}


# Aperturas interrumpidas: open_trade tarda < 1 min; una fila en 'pending_open' más vieja que esto quedó
# a medias (reinicio o caída del motor entre el registro y la confirmación).
PENDING_OPEN_STALE = '3 minutes'


async def _recover_pending_opens(trader, client, account, pool, results) -> None:
    """Resuelve cada 'pending_open' viejo preguntándole a Bybit por SU orden (order_link_id):
    ejecutada y viva -> se adopta; ejecutada y ya cerrada -> se liquida con Bybit; nunca ejecutada -> failed.
    Si Bybit no responde, no se toca (próximo ciclo)."""
    async with pool.acquire() as conn:
        rows = await conn.fetch(
            f"""SELECT rt.*, COALESCE(rt.config_snapshot, psc.params) AS snapshot
                FROM real_trades rt
                LEFT JOIN real_strategy_subscriptions rss ON rss.id = rt.subscription_id
                LEFT JOIN paper_strategy_configs psc ON psc.id = rss.paper_strategy_config_id
                WHERE rt.broker_account_id = $1 AND rt.status = 'pending_open'
                  AND rt.created_at < now() - interval '{PENDING_OPEN_STALE}'
                ORDER BY rt.id""",
            account.id
        )
    for row in rows:
        trade = {**dict(row), 'config_snapshot': row['snapshot']}
        tid, symbol, link = trade['id'], trade['symbol'], trade.get('order_link_id')
        order = None
        try:
            if link:
                order = await client.get_order_by_link_id(symbol, link)   # None = no existe; lanza si no se sabe
            # C5-14: también se ejecutó si Bybit la canceló después de llenarla en parte (cumExecQty > 0)
            executed = (order is not None and (order.get('orderStatus') not in ORDER_DEAD_STATUSES
                                               or executed_qty(order) > 0)) if link else None
            position = await client.get_open_position(symbol) if executed is not False else None
        except BybitAPIError as e:
            logger.error(f"[RECONCILE] pending_open #{tid} {symbol}: Bybit no responde ({e}) — próximo ciclo")
            results['errors'].append({'trade_id': tid, 'symbol': symbol, 'note': 'pending_open_api_error'})
            continue

        live = bool(position) and float(position.get('size', 0) or 0) > 0
        if live:
            async with pool.acquire() as conn:
                other = await conn.fetchval(
                    "SELECT id FROM real_trades WHERE broker_account_id=$1 AND symbol=$2"
                    " AND status IN ('open','pending_close') AND id<>$3 LIMIT 1",
                    account.id, symbol, tid
                )
            if other and not link:
                # fila antigua sin orderLinkId y la posición ya la gestiona otro trade: esta no se ejecutó
                live = False
        if live:
            avg = float(position.get('avgPrice', 0) or trade['entry_price'])
            adopted = await _adopt_position(trader, client, trade, avg, trade['side'], symbol,
                                            size=float(position.get('size') or 0))
            if order and order.get('orderId'):
                async with pool.acquire() as conn:
                    await conn.execute("UPDATE real_trades SET order_id=$1 WHERE id=$2", order['orderId'], tid)
            await emit_event(pool, account.id, 'reconcile_adopted', tid, symbol=symbol, side=trade['side'],
                             kind='pending', protected=adopted == 'protected')
            results['reconciled'].append({'trade_id': tid, 'symbol': symbol, 'reason': 'pending_open_adopted'})
            continue

        if executed:
            # La orden se ejecutó pero la posición ya no existe (p. ej. tocó el SL): se liquida con Bybit
            avg = float(order.get('avgPrice') or 0) or float(trade['entry_price'])
            async with pool.acquire() as conn:
                await conn.execute(
                    "UPDATE real_trades SET status='open', entry_price=$1, order_id=$2, updated_at=now()"
                    " WHERE id=$3 AND status='pending_open'", avg, order.get('orderId'), tid)
            trade.update(status='open', entry_price=avg)
            ref = trade['entry_time'] if trade['entry_time'].tzinfo else trade['entry_time'].replace(tzinfo=timezone.utc)
            settled = await trader.settle_exchange_close(trade, client, account.id, int(ref.timestamp() * 1000))
            if settled is None:
                async with pool.acquire() as conn:
                    await conn.execute(
                        "UPDATE real_trades SET status='orphaned', error_message=$2, updated_at=now() WHERE id=$1", tid,
                        orphan_message('close', 'Posicion cerrada en Bybit, sin closed-pnl (apertura interrumpida)'))
                results['pending'].append({'trade_id': tid, 'symbol': symbol, 'note': 'esperando closed-pnl'})
            else:
                await emit_event(pool, account.id, 'reconcile_closed', tid, symbol=symbol)
                results['reconciled'].append({'trade_id': tid, 'symbol': symbol, 'reason': 'pending_open_closed'})
            continue

        async with pool.acquire() as conn:
            await conn.execute(
                "UPDATE real_trades SET status='failed', error_message=$1, updated_at=now()"
                " WHERE id=$2 AND status='pending_open'",
                'Apertura interrumpida: la orden no llegó a ejecutarse en Bybit', tid)
        logger.warning(f"[RECONCILE] pending_open #{tid} {symbol} → failed (la orden no se ejecutó)")
        await emit_event(pool, account.id, 'reconcile_discarded', tid, symbol=symbol)


@router.post('/real/reconcile')
async def reconcile(
    request: RealTickRequest,
    x_internal_api_key: str = Header(None, alias='X-Internal-API-Key'),
):
    if x_internal_api_key != INTERNAL_API_KEY:
        raise HTTPException(status_code=401, detail='Unauthorized')

    pool    = await get_json_pool()  # compartido (db.py), con codec jsonb
    trader  = RealTrader(pool)
    # C5-07 (p100): ok = verificada sin cambios · reconciled = resuelta · pending = esperando a Bybit (closed-pnl) ·
    # errors = no se pudo verificar (Bybit falló, sin config, cuenta ocupada o error inesperado). complete = sin errors.
    results = {'reconciled': [], 'orphaned': [], 'ok': [], 'pending': [], 'errors': []}

    try:
        async def _reconcile_account(account):
            client = _build_broker_client(account)

            # 0. Aperturas interrumpidas ('pending_open' viejos)
            await _recover_pending_opens(trader, client, account, pool, results)

            # 1. Trades abiertos en DB cuya posición ya no existe en Bybit
            for trade in await trader.get_open_trades(account.id):
                symbol = trade['symbol']
                if datetime.now(timezone.utc) - trade['entry_time'].replace(tzinfo=timezone.utc) < timedelta(minutes=10):
                    results['ok'].append({'trade_id': trade['id'], 'symbol': symbol})
                    continue
                try:
                    position = await client.get_open_position(symbol)
                except BybitAPIError as e:
                    logger.error(f"[RECONCILE] {symbol} #{trade['id']}: error consultando Bybit ({e}) — se omite, NO se marca cerrado")
                    results['errors'].append({'trade_id': trade['id'], 'symbol': symbol, 'error': str(e)})
                    continue
                if position:
                    results['ok'].append({'trade_id': trade['id'], 'symbol': symbol})
                    continue
                settled = await trader.settle_exchange_close(trade, client, account.id, epoch_ms(trade['entry_time']))
                if settled is None:
                    logger.warning(f"[RECONCILE] Trade #{trade['id']} {symbol}: cerrada en Bybit sin closed-pnl — 'orphaned'")
                    async with pool.acquire() as conn:
                        await conn.execute(
                            """UPDATE real_trades SET status = 'orphaned', error_message = $2, updated_at = now()
                               WHERE id = $1 AND status IN ('open', 'pending_close')""",
                            trade['id'], orphan_message('close', 'Posicion cerrada en Bybit, sin closed-pnl (conciliacion)')
                        )
                    results['pending'].append({'trade_id': trade['id'], 'symbol': symbol, 'note': 'esperando closed-pnl'})
                else:
                    results['reconciled'].append({'trade_id': trade['id'], 'symbol': symbol, 'reason': 'closed_on_exchange'})
                    if settled:
                        await emit_event(pool, account.id, 'reconcile_closed', trade['id'], symbol=symbol)

            # 2. Trades 'orphaned'
            async with pool.acquire() as conn:
                orphaned_trades = await conn.fetch(
                    """SELECT rt.*, COALESCE(rt.config_snapshot, psc.params) AS snapshot
                       FROM real_trades rt
                       LEFT JOIN real_strategy_subscriptions rss ON rss.id = rt.subscription_id
                       LEFT JOIN paper_strategy_configs psc ON psc.id = rss.paper_strategy_config_id
                       WHERE rt.broker_account_id = $1 AND rt.status = 'orphaned'
                       ORDER BY rt.created_at DESC""",
                    account.id
                )
            for row in orphaned_trades:
                trade  = {**dict(row), 'config_snapshot': row['snapshot']}
                symbol = trade['symbol']

                # 2a. Orphaned de CIERRE: la posición cerró pero faltaba el pnl → reintentar
                if is_close_orphan(trade):
                    trade['status'] = 'open'  # close_trade solo actualiza filas 'open'
                    async with pool.acquire() as conn:
                        await conn.execute("UPDATE real_trades SET status='open' WHERE id=$1 AND status='orphaned'", trade['id'])
                    # R-09 (p69): el motivo sale del precio de salida de Bybit contra el SL/TP (la misma regla del
                    # monitor), no una etiqueta fija; la recuperación queda en el historial del trade
                    await trader.log_audit(trade['id'], 'close_recovered', {'by': 'reconcile', 'was': 'orphaned'})
                    settled = await trader.settle_exchange_close(trade, client, account.id, epoch_ms(trade['entry_time']))
                    if settled is None:
                        async with pool.acquire() as conn:
                            await conn.execute("UPDATE real_trades SET status='orphaned' WHERE id=$1 AND status='open'", trade['id'])
                        results['pending'].append({'trade_id': trade['id'], 'symbol': symbol, 'note': 'esperando closed-pnl'})
                    else:
                        results['reconciled'].append({'trade_id': trade['id'], 'symbol': symbol, 'reason': 'orphaned_pnl_recovered'})
                        if settled:
                            await emit_event(pool, account.id, 'reconcile_closed', trade['id'], symbol=symbol)
                    continue

                # 2b. Orphaned de APERTURA (confirmación perdida): ¿hay posición real?
                try:
                    position = await client.get_open_position(symbol)
                except BybitAPIError as e:
                    logger.error(f"[RECONCILE] Orphaned #{trade['id']} {symbol}: error consultando Bybit ({e}) — próximo ciclo")
                    results['errors'].append({'trade_id': trade['id'], 'symbol': symbol, 'note': 'orphaned_api_error'})
                    continue
                if position and float(position.get('size', 0) or 0) > 0:
                    avg_price = float(position.get('avgPrice', 0) or trade['entry_price'])
                    adopted = await _adopt_position(trader, client, trade, avg_price, trade['side'], trade['symbol'],
                                                    size=float(position.get('size') or 0))
                    await emit_event(pool, account.id, 'reconcile_adopted', trade['id'], symbol=symbol,
                                     side=trade['side'], kind='orphaned', protected=adopted == 'protected')
                    if adopted:
                        results['reconciled'].append({'trade_id': trade['id'], 'symbol': symbol, 'reason': 'orphaned_adopted',
                                                      'protected': adopted == 'protected'})
                    else:
                        results['errors'].append({'trade_id': trade['id'], 'symbol': symbol, 'note': 'orphaned_sin_config'})
                else:
                    # C5-14: sin posición, pero si la orden llegó a ejecutarse (aunque fuera en parte) la posición se
                    # abrió y ya cerró: se liquida con Bybit, nunca 'failed'
                    try:
                        order = (await client.get_order_by_link_id(symbol, trade['order_link_id'])
                                 if trade.get('order_link_id') else None)
                    except BybitAPIError as e:
                        logger.error(f"[RECONCILE] Orphaned #{trade['id']} {symbol}: no se pudo consultar la orden ({e})")
                        results['errors'].append({'trade_id': trade['id'], 'symbol': symbol, 'note': 'orphaned_api_error'})
                        continue
                    if executed_qty(order) > 0:
                        avg = float(order.get('avgPrice') or 0) or float(trade['entry_price'])
                        async with pool.acquire() as conn:
                            await conn.execute(
                                "UPDATE real_trades SET status='open', entry_price=$1, order_id=COALESCE(order_id, $2),"
                                " updated_at=now() WHERE id=$3 AND status='orphaned'", avg, order.get('orderId'), trade['id'])
                        trade.update(status='open', entry_price=avg)
                        settled = await trader.settle_exchange_close(trade, client, account.id, epoch_ms(trade['entry_time']))
                        if settled is None:
                            async with pool.acquire() as conn:
                                await conn.execute(
                                    "UPDATE real_trades SET status='orphaned', error_message=$2, updated_at=now() WHERE id=$1",
                                    trade['id'], orphan_message('close', 'Posicion cerrada en Bybit, sin closed-pnl (apertura ejecutada)'))
                            results['pending'].append({'trade_id': trade['id'], 'symbol': symbol, 'note': 'esperando closed-pnl'})
                        else:
                            results['reconciled'].append({'trade_id': trade['id'], 'symbol': symbol,
                                                          'reason': 'orphaned_executed_closed'})
                            if settled:
                                await emit_event(pool, account.id, 'reconcile_closed', trade['id'], symbol=symbol)
                        continue
                    async with pool.acquire() as conn:
                        await conn.execute(
                            """UPDATE real_trades SET status='failed',
                               error_message='Orphaned sin posicion en Bybit', updated_at=now()
                               WHERE id=$1 AND status='orphaned'""",
                            trade['id']
                        )
                    logger.warning(f"[RECONCILE] Orphaned #{trade['id']} {symbol} → failed (sin posicion en Bybit)")
                    await emit_event(pool, account.id, 'reconcile_discarded', trade['id'], symbol=symbol)

            # 3. Posiciones en Bybit sin registro en DB: abiertas a mano (las del bot siempre tienen fila, desde
            #    pending_open). D-18 (dueño, 19-nov): se IGNORAN — no se adoptan ni se gestionan. D-61 (C5-11): un
            #    aviso al aparecer cada posición manual y otro cuando ya no está; es la misma mientras siga abierta del
            #    mismo lado (aunque cambie precio o tamaño). Mientras exista, el bot no abre en esa moneda (D-19,
            #    check_new_signals); al cerrarse, abre solo si la señal sigue vigente.
            symbols_checked = set()
            for sub in account.subscriptions:
                if sub.symbol in symbols_checked:
                    continue
                symbols_checked.add(sub.symbol)
                try:
                    position = await client.get_open_position(sub.symbol)
                except BybitAPIError as e:   # «no sé»: no se deduce que la manual se cerró
                    logger.error(f"[RECONCILE] {sub.symbol} error consultando Bybit: {e}")
                    results['errors'].append({'account_id': account.id, 'symbol': sub.symbol, 'error': str(e)})
                    continue
                side_now = None
                if position and float(position.get('size', 0) or 0) > 0 \
                        and not await trader.has_open_trade(sub.subscription_id, sub.symbol):
                    async with pool.acquire() as conn:
                        existing = await conn.fetchrow(
                            "SELECT id FROM real_trades WHERE broker_account_id=$1 AND symbol=$2 AND status IN ('open','pending_open','pending_close','orphaned')",
                            account.id, sub.symbol
                        )
                    if not existing:
                        side_now = 'long' if position.get('side', '') == 'Buy' else 'short'
                async with pool.acquire() as conn:
                    last = await conn.fetchrow(
                        "SELECT event, data->>'side' AS side FROM broker_events WHERE broker_account_id = $1 "
                        "AND event IN ('manual_position_ignored', 'manual_position_closed') AND data->>'symbol' = $2 "
                        "ORDER BY id DESC LIMIT 1",
                        account.id, sub.symbol)
                last_event, last_side = (last['event'], last['side']) if last else (None, None)
                for action in manual_position_actions(last_event, last_side, side_now):
                    if action == 'closed':
                        logger.info(f"[RECONCILE] {sub.symbol} {last_side}: la posición manual ya no está (cuenta {account.id})")
                        if not await emit_event(pool, account.id, 'manual_position_closed', None,
                                                symbol=sub.symbol, side=last_side):
                            break   # sin el registro del cierre no se avisa la nueva: se reintenta en la próxima
                    else:
                        pos_size = float(position.get('size', 0))
                        avg_price = str(position.get('avgPrice') or position.get('entryPrice') or '')
                        logger.warning(f"[RECONCILE] {sub.symbol} {side_now} {pos_size} @ {avg_price}: posición abierta a "
                                       f"mano en Bybit (cuenta {account.id}); se ignora (D-18)")
                        await emit_event(pool, account.id, 'manual_position_ignored', None, symbol=sub.symbol,
                                         side=side_now, avg_price=avg_price, size=pos_size)
                if side_now is not None:
                    results.setdefault('manual_ignored', []).append(
                        {'symbol': sub.symbol, 'side': side_now, 'size': float(position.get('size', 0))})

        for account in request.accounts:
            try:   # C5-07: un error inesperado en una cuenta no deja sin conciliar a las demás
                got, _ = await _exclusive(account.id, RECONCILE_LOCK_WAIT, lambda: _reconcile_account(account))
            except Exception as e:   # noqa: BLE001
                logger.exception(f"[RECONCILE] Cuenta {account.id}: error inesperado — se sigue con las demás")
                results['errors'].append({'account_id': account.id, 'note': 'error inesperado',
                                          'error': f'{type(e).__name__}: {e}'[:300]})
                continue
            if not got:
                logger.warning(f"[RECONCILE] Cuenta {account.id} ocupada más de {RECONCILE_LOCK_WAIT:g} s: "
                               f"se reconcilia en el próximo ciclo")
                results['errors'].append({'account_id': account.id, 'note': 'cuenta ocupada: omitida'})

    finally:
        await pool.close()

    complete = not results['errors']
    return {'status': 'ok' if complete else 'partial', 'complete': complete, 'results': results}


async def _adopt_position(trader: RealTrader, client, trade: dict, avg_price: float, side: str, symbol: str,
                          size: float | None = None) -> str | None:
    """
    Deja un trade 'open' con SL/TP/BE de SU config (mismas fórmulas que una apertura normal) y el tamaño REAL de la
    posición en Bybit (C5-14: una apertura llenada en parte no tiene el tamaño pedido).
    Devuelve 'protected' si Bybit aceptó el SL/TP, 'unprotected' si no (C5-17: la fila queda 'open' para que el monitor
    reintente cada minuto y avise con protection_failed; nunca se informa protegida), None sin config.
    """
    strategy = trader._trade_strategy(trade)
    if strategy is None:
        return None
    params = trader._snapshot(trade)
    sl, tp, be = trader._levels(strategy, avg_price, side, *trader._effective_levels(strategy, params))
    ts_ok = await client.set_trading_stop(symbol, sl, tp)
    real_size = size if size and size > 0 else None
    async with trader.pool.acquire() as conn:
        await conn.execute(
            """UPDATE real_trades SET status='open', entry_price=$1, sl=$2, original_sl=$2, tp=$3, be_level=$4,
                   size=COALESCE($6, size), error_message='Adoptado por reconciliador', updated_at=now()
               WHERE id=$5""",
            avg_price, sl, tp, be, trade['id'], real_size
        )
    await trader.log_audit(trade['id'], 'adopted', {'avg_price': avg_price, 'size_db': float(trade['size']) if trade.get('size') is not None else None,
                                                    'size_bybit': real_size, 'sl': sl, 'tp': tp, 'protected': bool(ts_ok)})
    logger.warning(f"[RECONCILE] #{trade['id']} {symbol} adoptado @ {avg_price} size={real_size} sl={sl} tp={tp} be={be} "
                   f"ts={'OK' if ts_ok else 'FALLO'}")
    return 'protected' if ts_ok else 'unprotected'

