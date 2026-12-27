"""
Paper Trader V2 — Refactorizado
Abre y gestiona posiciones simuladas usando precios en vivo de Bybit.
Los parametros de cada estrategia/simbolo se leen desde config_map
(cargado desde paper_strategy_configs en DB), no hardcodeados.
"""

import asyncpg
import pandas as pd
import logging
import os
import json
from datetime import datetime, timedelta, timezone
from dotenv import load_dotenv

from trading.bybit_client import get_current_price
from indicators.regime_indicators import calculate_atr, calculate_adx, calculate_bb_width, classify_regime
from trading import paper_size, size_light
from trading.risk_manager import RiskManager
from collectors.bars import bars_frame, sorted_records
from collectors.broker_resolver import closed_bars, final_closed_bars, interval_delta, pending_text, resolve_live_broker
from collectors.funding_collector import load_funding
from backtesting.strategies.loader import build_strategy
from backtesting.strategies.base_strategy import opposite_exit_rule, tp1_partial_fraction
from backtesting.exit_reasons import stop_exit_reason
from backtesting import auto_levels

load_dotenv()

logger = logging.getLogger(__name__)

DB_DSN = f"postgresql://{os.getenv('DB_USER')}:{os.getenv('DB_PASSWORD')}@{os.getenv('DB_HOST')}:{os.getenv('DB_PORT')}/{os.getenv('DB_NAME')}"

VIRTUAL_BALANCE = 10000.0

# Hueco dentro del 1m (BP-03): el monitor se detiene antes del hueco y espera la reparación (validación diaria 04:00).
# Si tras este plazo sigue sin llenarse, las velas del intervalo que lo contienen se evalúan como vela completa con
# SL primero (la misma regla que el backtest sin 1m). Lo mismo con el final sin velas si la serie de 1m de la fuente
# lleva este plazo detenida (N-02).
MINUTE_GAP_WAIT = timedelta(hours=float(os.getenv('PAPER_MINUTE_GAP_WAIT_HOURS', '26')))
ONE_MINUTE = timedelta(minutes=1)


def _as_utc(t: datetime) -> datetime:
    return t.replace(tzinfo=timezone.utc) if t.tzinfo is None else t.astimezone(timezone.utc)


# Diagnóstico de Paper (RQ-01.5): historial de decisiones por config y su retención.
EVAL_RETENTION_DAYS = int(os.getenv('PAPER_EVAL_RETENTION_DAYS', '30'))
_eval_purged_on = None   # fecha UTC de la última limpieza del historial (una por día)


def blocking_filter(trace: list | None) -> str | None:
    """
    Primer filtro que anuló la señal de la estrategia en la última vela, según la traza de compute_signals
    [{'step', 'signal'}, …]. None si la estrategia no dio señal (o la traza no está: estrategia con compute_signals
    propio): eso es «sin señal», no un bloqueo. Los filtros solo anulan, nunca crean señales: el bloqueante es el
    primero que deja la señal en 0.
    """
    if not trace or not trace[0]['signal']:
        return None
    return next((cur['step'] for cur in trace[1:] if not cur['signal']), None)


def split_at_minute_gap(bars: list, after: datetime) -> tuple[list, tuple | None]:
    """
    (minutos seguidos, hueco): las velas de 1m consecutivas desde el minuto siguiente a `after`, y el primer hueco
    como (primer minuto faltante, primer minuto presente después) o None si no hay. Un final sin velas no es hueco
    (son velas que todavía no llegan).
    """
    prev = _as_utc(after).replace(second=0, microsecond=0)
    for j, bar in enumerate(bars):
        t = _as_utc(bar['time'])
        if t - prev > ONE_MINUTE:
            return bars[:j], (prev + ONE_MINUTE, t)
        prev = t
    return bars, None


def final_minutes(bars: list, now: datetime) -> list:
    """
    Velas de 1m con sus valores FINALES (R-22, regla de D-39): el collector guarda el minuto en formación y lo completa en
    la pasada siguiente, que escribe también el minuto nuevo. Un minuto es final cuando la base ya tiene el siguiente;
    el último de la lista (sin siguiente) se deja para el próximo ciclo. Excepción: si la serie lleva MINUTE_GAP_WAIT
    detenida, el último ya no va a cambiar (N-02). Antes se evaluaba con `time <= ahora − 1 min` y el punto de control
    dejaba atrás un minuto incompleto: 7 de 16 cierres por SL/TP salieron 1–27 min tarde (19-nov).
    """
    if not bars or now - _as_utc(bars[-1]['time']) >= MINUTE_GAP_WAIT:
        return bars
    return bars[:-1]



def snapshot_with_levels(params: dict, sl_pct, tp_pct, be_pct) -> dict:
    """Parámetros congelados del trade + los % de SL/TP/BE de la señal (D-45), si los hubo (si no, igual que antes)."""
    lv = {k: v for k, v in (('signal_sl_pct', sl_pct), ('signal_tp_pct', tp_pct), ('signal_be_pct', be_pct)) if v is not None}
    return {**params, **lv} if lv else params

class PaperTrader:

    def __init__(self, pool: asyncpg.Pool, default_params: dict, config_map: dict | None = None):
        """
        pool:           asyncpg connection pool
        default_params: parámetros base de respaldo (los de cada config los sobrescriben)
        config_map:     {paper_strategy_config_id: config} de las configs ACTIVAS
        """
        self.pool           = pool
        self.default_params = default_params
        self.config_map     = config_map or {}
        self.risk_manager   = RiskManager(pool)

    # ─────────────────────────────────────────────
    # Helpers de params
    # ─────────────────────────────────────────────

    @staticmethod
    def _label(cfg: dict) -> str:
        return f"{cfg['display_name']} [#{cfg['id']}]"

    def _get_params_for(self, config_id: int) -> dict:
        """Parámetros VIVOS de una config activa (para entradas nuevas)."""
        cfg = self.config_map[config_id]
        params = dict(self.default_params)
        cfg_params = cfg['params'] if isinstance(cfg['params'], dict) else json.loads(cfg['params'])
        params.update(cfg_params)
        params['symbol']   = cfg['symbol']
        params['interval'] = cfg['interval']
        return params

    def _trade_params(self, trade: dict) -> dict | None:
        """
        Parámetros CONGELADOS con los que se abrió el trade (config_snapshot).
        Un cambio de config (Auto-Sync) solo afecta a entradas nuevas.
        """
        snapshot = trade.get('config_snapshot')
        if isinstance(snapshot, str):
            snapshot = json.loads(snapshot)
        config_id = trade.get('paper_strategy_config_id')
        if snapshot:
            if not (snapshot.get('strategy_code') or '').strip():
                # BP-07: sin el código la estrategia no se construye y la posición quedaría sin gestión de SL/TP.
                # Se toma SOLO el código de la config viva; los parámetros siguen siendo los congelados.
                live = self._get_params_for(config_id).get('strategy_code') or '' if config_id in self.config_map else ''
                if live.strip():
                    logger.warning(f"[PAPER] Trade #{trade['id']}: el snapshot no trae strategy_code; se usa el "
                                   f"código de la config viva #{config_id} con los parámetros congelados")
                    return {**snapshot, 'strategy_code': live}
            return snapshot
        if config_id in self.config_map:
            logger.warning(f"[PAPER] Trade #{trade['id']} sin config_snapshot (anterior al snapshot): "
                           f"se usa la config viva #{config_id}")
            return self._get_params_for(config_id)
        logger.error(f"[PAPER] Trade #{trade['id']} sin snapshot ni config activa (#{config_id}): no se gestiona")
        return None

    @staticmethod
    def _fill(price: float, side: str, is_entry: bool, params: dict | None) -> float:
        """Precio ejecutado con el slippage de la config, siempre en contra (igual que el backtest)."""
        rate = float((params or {}).get('slippage_pct') or 0.0) / 100
        buying = (side == 'long') == is_entry
        return price * (1 + rate) if buying else price * (1 - rate)

    @staticmethod
    def _closed_bars(df: pd.DataFrame, interval: str, now: datetime) -> pd.DataFrame:
        """Solo velas cerradas (time + intervalo <= ahora), guarde o no el collector la vela en formación."""
        return closed_bars(df, interval, now)

    def _strategy_for_open_trade(self, trade: dict):
        params = self._trade_params(trade)
        if params is None:
            return None
        try:
            return build_strategy(params)
        except Exception as e:
            logger.error(f"[PAPER] Trade #{trade['id']}: la estrategia del snapshot no se puede construir: {e}")
            return None

    # ─────────────────────────────────────────────
    # Datos
    # ─────────────────────────────────────────────

    async def get_bars(self, symbol: str, interval: str, broker: str | None = None) -> pd.DataFrame:
        if broker is None:
            broker = await resolve_live_broker(self.pool, symbol, interval)
            if broker is None:  # sin datos o desactualizados: no operar
                return pd.DataFrame()
        async with self.pool.acquire() as conn:
            rows = await conn.fetch(
                """
                SELECT time, open, high, low, close, volume
                FROM ohlcv_data
                WHERE broker = $1 AND symbol = $2 AND interval = $3
                ORDER BY time DESC
                LIMIT 500
                """,
                broker, symbol, interval
            )

        if not rows:
            return pd.DataFrame()

        return bars_frame(rows, f"paper {symbol}/{interval} ({broker})")

    async def _gap_candles(self, broker: str, symbol: str, interval: str, gap: tuple, now: datetime) -> list:
        """Velas CERRADAS del intervalo operado que se solapan con el hueco [desde, hasta) del 1m."""
        step = interval_delta(interval)
        async with self.pool.acquire() as conn:
            rows = await conn.fetch(
                """
                SELECT time, open, high, low, close
                FROM ohlcv_data
                WHERE broker = $1 AND symbol = $2 AND interval = $3 AND time > $4 AND time < $5
                ORDER BY time ASC
                """,
                broker, symbol, str(interval), gap[0] - step, gap[1]
            )
        rows = sorted_records(rows, f"paper {symbol}/{interval} ({broker}) respaldo de hueco 1m")
        return [r for r in rows if _as_utc(r['time']) + step > gap[0] and _as_utc(r['time']) + step <= now]

    async def _stale_minute_tail(self, trade: dict, broker: str, first_missing: datetime, now: datetime) -> tuple | None:
        """
        Final sin velas de 1m como hueco [primer minuto sin evaluar, ahora) cuando la serie de 1m de la fuente lleva
        más de MINUTE_GAP_WAIT sin datos (N-02); None si las velas solo vienen con retraso. Solo consulta la base
        cuando ya pudo cerrar una vela completa del intervalo después del último minuto evaluado.
        """
        if now - first_missing < interval_delta(trade['interval']):
            return None
        async with self.pool.acquire() as conn:
            last = await conn.fetchval(
                "SELECT max(time) FROM ohlcv_data WHERE broker = $1 AND symbol = $2 AND interval = '1'",
                broker, trade['symbol']
            )
        if last is not None and now - _as_utc(last) < MINUTE_GAP_WAIT:
            return None
        return first_missing, now

    async def _minute_path(self, trade: dict, bars: list, checkpoint: datetime, broker: str, now: datetime) -> list:
        """
        Sub-velas a evaluar, en orden: (high, low, close, desde, hasta, punto de control). Los minutos seguidos desde
        el punto de control; ante un hueco se detiene ahí (espera la reparación) y, si el hueco tiene más de
        MINUTE_GAP_WAIT, lo cubre con las velas del intervalo operado (vela completa: SL vigente primero) y sigue.
        El final sin velas es igual a un hueco cuando la serie de 1m de esa fuente está detenida (N-02).
        """
        path, after, rest = [], checkpoint, bars
        step = interval_delta(trade['interval'])
        while True:
            run, gap = split_at_minute_gap(rest, after)
            for b in run:
                t = _as_utc(b['time'])
                path.append((float(b['high']), float(b['low']), float(b['close']), t, t + ONE_MINUTE - timedelta(microseconds=1), b['time']))
            evaluated = _as_utc(run[-1]['time']) if run else after   # último minuto evaluado
            tail = gap is None
            if tail:
                gap = await self._stale_minute_tail(trade, broker, evaluated.replace(second=0, microsecond=0) + ONE_MINUTE, now)
                if gap is None:
                    return path
            label = (f"[PAPER] Trade #{trade['id']} {trade['symbol']}: faltan velas de 1m {gap[0]:%Y-%m-%d %H:%M}–"
                     f"{gap[1]:%H:%M} UTC" + (" (la serie de 1m está detenida)" if tail else ""))
            if not tail and now - gap[0] < MINUTE_GAP_WAIT:
                logger.error(f"{label}; SL/TP evaluados hasta {evaluated:%Y-%m-%d %H:%M}, se espera la reparación "
                             f"(respaldo con vela completa desde {gap[0] + MINUTE_GAP_WAIT:%Y-%m-%d %H:%M} UTC)")
                return path
            candles = await self._gap_candles(broker, trade['symbol'], trade['interval'], gap, now)
            if not candles and tail:   # serie detenida, pero la próxima vela del intervalo todavía no cierra
                return path
            if not candles:
                logger.error(f"{label}; sin velas {trade['interval']} de respaldo: se sigue esperando")
                return path
            logger.error(f"{label} desde hace más de {MINUTE_GAP_WAIT.total_seconds() / 3600:g} h: evaluado con "
                         f"{len(candles)} vela(s) completa(s) de {trade['interval']} y SL primero (como el backtest sin 1m)")
            path.extend(self._candle_path(trade, candles))
            covered = _as_utc(candles[-1]['time']) + step - ONE_MINUTE
            if covered <= after:   # defensa: el respaldo siempre avanza; si no, se detiene en vez de girar sin fin
                logger.error(f"{label}; el respaldo no avanzó (vela {candles[-1]['time']}): se sigue esperando")
                return path
            after = covered
            rest = [b for b in rest if _as_utc(b['time']) > after]

    @staticmethod
    def _candle_path(trade: dict, candles: list) -> list:
        """Velas completas del intervalo como sub-velas del recorrido (SL vigente primero). El punto de control queda en
        el último minuto de cada vela; el inicio del tramo nunca antes de la entrada."""
        entry_time = _as_utc(trade['entry_time'])
        step = interval_delta(trade['interval'])
        out = []
        for c in candles:
            t = _as_utc(c['time'])
            out.append((float(c['high']), float(c['low']), float(c['close']), max(t, entry_time),
                        t + step - timedelta(microseconds=1), (t + step - ONE_MINUTE).replace(tzinfo=None)))
        return out

    async def _no_minute_source_path(self, trade: dict, checkpoint: datetime, now: datetime) -> list:
        """
        La fuente en vivo no tiene NINGUNA vela de 1m del símbolo (auditoría 13-nov §3.5): no hay reparación que
        esperar. Se evalúan las velas CERRADAS del intervalo operado desde el punto de control, con SL primero (regla del
        backtest sin 1m, de BP-03 y de N-02). Antes el SL/TP no se evaluaba nunca.
        """
        symbol, interval = trade['symbol'], trade['interval']
        broker = await resolve_live_broker(self.pool, symbol, interval, require_fresh=False)
        if broker is None:
            logger.error(f"[PAPER] Trade #{trade['id']} {symbol}: sin serie de 1m ni velas de {interval}; "
                         f"SL/TP no evaluados este ciclo")
            return []
        first_missing = checkpoint.replace(second=0, microsecond=0) + ONE_MINUTE
        candles = await self._gap_candles(broker, symbol, interval, (first_missing, now), now)
        if not candles:   # la próxima vela del intervalo todavía no cierra
            return []
        logger.error(f"[PAPER] Trade #{trade['id']} {symbol}: sin serie de 1m en la fuente en vivo; evaluado con "
                     f"{len(candles)} vela(s) completa(s) de {interval} y SL primero (como el backtest sin 1m)")
        return self._candle_path(trade, candles)

    async def get_current_regime(self, df: pd.DataFrame, trending_threshold: float = 25,
                                  ranging_threshold: float = 20, ambiguous_as: str = "RANGING") -> str:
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
    # Posiciones abiertas en DB
    # ─────────────────────────────────────────────

    async def get_open_trades(self) -> list[dict]:
        async with self.pool.acquire() as conn:
            rows = await conn.fetch(
                """
                SELECT id, strategy, paper_strategy_config_id, config_snapshot, symbol, interval, side,
                       entry_price, sl, tp, be_level, be_activated, trailing_applied, vol_widened,
                       size, entry_time, regime, max_profit_pct, max_loss_pct, last_monitored_at,
                       tp1_partial_size, tp1_partial_price, tp1_partial_time, tp1_partial_net,
                       tp1_partial_commission, tp1_partial_funding
                FROM paper_trades
                WHERE status = 'open'
                """
            )
        return [dict(r) for r in rows]

    async def has_open_trade(self, config_id: int) -> bool:
        async with self.pool.acquire() as conn:
            row = await conn.fetchrow(
                "SELECT id FROM paper_trades WHERE paper_strategy_config_id = $1 AND status = 'open'",
                config_id
            )
        return row is not None

    async def get_open_trade_for_config(self, config_id: int) -> dict | None:
        """La posición abierta de una config (con todas las columnas que necesita close_trade) o None."""
        for t in await self.get_open_trades():
            if t['paper_strategy_config_id'] == config_id:
                return t
        return None

    def _opposite_rule(self, trade: dict) -> str | None:
        """Regla de salida por señal opuesta del trade (parámetros congelados): 'reverse', 'exit' o None."""
        return opposite_exit_rule(self._trade_params(trade))

    # ─────────────────────────────────────────────
    # Calculo de PnL flotante
    # ─────────────────────────────────────────────

    @staticmethod
    def calculate_floating_pnl_pct(entry_price: float, current_price: float,
                                    side: str, size: float) -> float:
        if side == 'long':
            pnl = (current_price - entry_price) * size
        else:
            pnl = (entry_price - current_price) * size
        return (pnl / VIRTUAL_BALANCE) * 100

    # ─────────────────────────────────────────────
    # Abrir nueva posicion
    # ─────────────────────────────────────────────

    async def open_trade(self, config_id: int, strategy_instance, side: str, entry_price: float, regime: str,
                         signal_sl_pct: float | None = None, signal_tp_pct: float | None = None,
                         signal_be_pct: float | None = None):
        cfg          = self.config_map[config_id]
        cfg_params   = self._get_params_for(config_id)  # los mismos con los que se construyó strategy_instance
        display_name = cfg['display_name']
        symbol       = cfg['symbol']
        interval     = cfg['interval']
        entry_price  = self._fill(entry_price, side, True, cfg_params)

        if signal_sl_pct is not None:  # SL propuesto por la señal (mismo criterio que el backtest)
            sl = round(entry_price * (1 - signal_sl_pct / 100) if side == 'long'
                       else entry_price * (1 + signal_sl_pct / 100), 8)
        else:
            sl, _ = strategy_instance.calculate_sl_tp(entry_price, side)
        be     = strategy_instance.calculate_breakeven(entry_price, side, signal_be_pct)   # D-45: de la señal si la hay
        tp     = strategy_instance.calculate_tp1(entry_price, side, signal_tp_pct)
        # p207 (D-135): riesgo de Paper (uno para todas) × su semáforo; el del backtest (cfg_params) no decide el tamaño
        base_risk_pct, light = await paper_size.current(self.pool)
        risk_pct    = size_light.apply(base_risk_pct, light)
        risk_amount = VIRTUAL_BALANCE * (risk_pct / 100)
        sl_distance = abs(entry_price - sl)
        raw_size    = (risk_amount / sl_distance) if sl_distance > 0 else 0.0
        max_leverage = float(cfg_params.get('max_leverage', 1.0))
        max_size    = (VIRTUAL_BALANCE * max_leverage) / entry_price
        size        = round(min(raw_size, max_size), 6)

        if size <= 0:
            return

        # config_snapshot: parámetros congelados de ESTE trade. La gestión de la
        # posición y la comisión de cierre se calculan con ellos, no con la config viva.
        try:
            async with self.pool.acquire() as conn:
                await conn.execute(
                    """
                    INSERT INTO paper_trades
                        (strategy, paper_strategy_config_id, symbol, interval, side, entry_price, sl, tp,
                         be_level, be_activated, size, regime, entry_time, status,
                         max_profit_pct, max_loss_pct, config_snapshot, created_at, updated_at)
                    VALUES
                        ($1, $2, $3, $4, $5, $6, $7, $8, $9, false, $10, $11, $12, 'open', 0, 0, $13::jsonb, now(), now())
                    """,
                    display_name, config_id, symbol, interval, side, entry_price, sl, tp, be,
                    size, regime, datetime.now(timezone.utc).replace(tzinfo=None),
                    json.dumps({**snapshot_with_levels(cfg_params, signal_sl_pct, signal_tp_pct, signal_be_pct),
                                'risk_per_trade_pct': risk_pct, 'risk_base_pct': base_risk_pct,   # como Real (p186)
                                'size_light_mult': light['mult']})
                )
        except asyncpg.UniqueViolationError:
            logger.warning(f"[PAPER] {self._label(cfg)}: ya existe una posición abierta (tick concurrente); no se duplica")
            return

        logger.info(
            f"[PAPER] OPEN {self._label(cfg)} {symbol} {side.upper()} @ {entry_price} "
            f"SL={sl} TP={tp} BE={be} regime={regime} interval={interval} riesgo={base_risk_pct:g}% x{light['mult']:g}"
        )

    # ─────────────────────────────────────────────
    # Funding (mismo criterio que el motor de backtest)
    # ─────────────────────────────────────────────

    async def _trade_funding(self, trade: dict, exit_lo: datetime, exit_hi: datetime) -> float:
        """
        Funding de Bybit del trade (positivo = costo). La salida ocurrió en [exit_lo, exit_hi]:
        lo que se PAGA cuenta en [entrada, exit_hi]; lo que se COBRA solo en (entrada, exit_lo).
        Precio de cada liquidación: cierre del minuto previo (si falta, el precio de entrada).
        Si no hay funding disponible se cierra igual (0) y queda en el log.
        """
        symbol = trade['symbol']
        t0 = trade['entry_time'] if trade['entry_time'].tzinfo else trade['entry_time'].replace(tzinfo=timezone.utc)
        try:
            funding, warnings = await load_funding(self.pool, symbol, t0, exit_hi)
        except Exception as e:
            logger.error(f"[PAPER] Trade #{trade['id']} {symbol}: funding no disponible ({e}); se cierra sin funding")
            return 0.0
        for w in warnings:
            logger.warning(f"[PAPER] Trade #{trade['id']}: {w}")
        if not len(funding.times):
            return 0.0

        settle = [pd.Timestamp(t).tz_localize('UTC').to_pydatetime() for t in funding.times]
        prices: dict = {}
        broker = await resolve_live_broker(self.pool, symbol, '1', require_fresh=False)
        if broker:
            async with self.pool.acquire() as conn:
                rows = await conn.fetch(
                    "SELECT time, close FROM ohlcv_data WHERE broker = $1 AND symbol = $2 AND interval = $3"
                    " AND time = ANY($4::timestamptz[])",
                    broker, symbol, '1', [t - timedelta(minutes=1) for t in settle])
            prices = {(r['time'] if r['time'].tzinfo else r['time'].replace(tzinfo=timezone.utc)) + timedelta(minutes=1):
                      float(r['close']) for r in rows}
        size, sign = float(trade['size']), (1.0 if trade['side'] == 'long' else -1.0)
        total, missing = 0.0, 0
        for ft, rate in zip(settle, funding.rates):
            price = prices.get(ft)
            if price is None:
                missing += 1
                price = float(trade['entry_price'])
            cost = sign * float(rate) * size * price
            if (cost > 0 and t0 <= ft <= exit_hi) or (cost < 0 and t0 < ft < exit_lo):
                total += cost
        if missing:
            logger.warning(f"[PAPER] Trade #{trade['id']} {symbol}: {missing} liquidación(es) sin vela de 1m; "
                           f"funding al precio de entrada")
        return total

    # ─────────────────────────────────────────────
    # Cerrar posicion
    # ─────────────────────────────────────────────

    async def close_trade(self, trade: dict, exit_price: float, exit_reason: str, exit_span: tuple | None = None):
        """exit_span: (desde, hasta) en que ocurrió la salida (minuto de 1m que la disparó); None = ahora.
        exit_time = inicio de exit_span: la hora del EVENTO (como el motor), no la del proceso; la regla de
        señal ya operada (check_new_signals) depende de ella."""
        entry_price  = float(trade['entry_price'])
        side         = trade['side']
        trade_params = self._trade_params(trade) or {}
        exit_price   = self._fill(exit_price, side, False, trade_params)
        # D-73: con cierre parcial en el TP, aquí se cierra el RESTO y se suma la parte ya cerrada (un solo trade)
        part = float(trade['tp1_partial_size']) if trade.get('tp1_partial_size') is not None else 0.0
        size = float(trade['size']) - part

        if side == 'long':
            gross_pnl = (exit_price - entry_price) * size
        else:
            gross_pnl = (entry_price - exit_price) * size

        # Comision configurable por estrategia (misma logica que el motor de
        # backtest: % del valor nocional, entrada + salida). Real NO necesita
        # esto - ya descuenta la comision real de Bybit via BYBIT_TAKER_FEE.
        # Paper si la necesita para reflejar el costo real de operar, igual
        # que backtest - sin esto, Paper subestimaba resultados igual que
        # el backtest lo hacia antes del fix de 2026-07-09.
        cfg_params = trade_params  # comisión con la que se abrió el trade
        # Config sin commission_pct (anterior a 2026-07-09): taker de Bybit, único broker operado
        commission_pct = float(cfg_params.get('commission_pct', 0.055)) / 100
        commission = (entry_price * size + exit_price * size) * commission_pct
        now = datetime.now(timezone.utc)
        exit_lo, exit_hi = exit_span or (now, now)
        funding = await self._trade_funding(dict(trade, size=size), exit_lo, exit_hi)
        pnl = gross_pnl - commission - funding
        if part > 0:
            p_price = float(trade['tp1_partial_price'])
            exit_price = (exit_price * size + p_price * part) / (size + part)   # salida promedio ponderada
            pnl += float(trade['tp1_partial_net'] or 0)
            commission += float(trade['tp1_partial_commission'] or 0)
            funding += float(trade['tp1_partial_funding'] or 0)

        pnl_pct = pnl / VIRTUAL_BALANCE * 100

        max_profit_pct = max(float(trade.get('max_profit_pct', 0)), pnl_pct)
        max_loss_pct   = min(float(trade.get('max_loss_pct', 0)), pnl_pct)

        async with self.pool.acquire() as conn:
            await conn.execute(
                """
                UPDATE paper_trades
                SET exit_price = $1, pnl = $2, pnl_pct = $3, exit_reason = $4,
                    exit_time = $5, status = 'closed',
                    max_profit_pct = $6, max_loss_pct = $7, commission = $8,
                    funding = $10, updated_at = now()
                WHERE id = $9
                """,
                exit_price, round(pnl, 4), round(pnl_pct, 4), exit_reason,
                exit_lo.astimezone(timezone.utc).replace(tzinfo=None) if exit_lo.tzinfo else exit_lo,
                round(max_profit_pct, 4), round(max_loss_pct, 4), round(commission, 4),
                trade['id'], round(funding, 8)
            )

        logger.info(
            f"[PAPER] CLOSE #{trade['id']} {trade['strategy']} {trade['symbol']} "
            f"{side.upper()} @ {exit_price} reason={exit_reason} pnl={round(pnl, 2)} funding={round(funding, 4)}"
        )

    async def close_partial_tp(self, trade: dict, part: float, tp: float, span: tuple, new_sl: float) -> None:
        """D-73: cierra `part` de la posición al TP (precio con deslizamiento, comisión y funding de esa parte, igual
        que el backtest) y lo guarda en la operación. El resto sigue abierto; close_trade lo suma al final."""
        side = trade['side']
        params = self._trade_params(trade) or {}
        entry = float(trade['entry_price'])
        price = self._fill(tp, side, False, params)
        gross = (price - entry) * part if side == 'long' else (entry - price) * part
        commission = (entry + price) * part * float(params.get('commission_pct', 0.055)) / 100
        funding = await self._trade_funding(dict(trade, size=part), span[0], span[1])
        pnl = gross - commission - funding
        t = span[0].astimezone(timezone.utc).replace(tzinfo=None) if span[0].tzinfo else span[0]
        async with self.pool.acquire() as conn:
            await conn.execute(
                """UPDATE paper_trades SET tp1_partial_size = $1, tp1_partial_price = $2, tp1_partial_time = $3,
                       tp1_partial_net = $4, tp1_partial_commission = $5, tp1_partial_funding = $6,
                       sl = $8, be_activated = true, updated_at = now()
                   WHERE id = $7 AND status = 'open' AND tp1_partial_size IS NULL""",
                part, price, t, round(pnl, 4), round(commission, 4), round(funding, 8), trade['id'], new_sl)
        trade.update(tp1_partial_size=part, tp1_partial_price=price, tp1_partial_time=t, tp1_partial_net=round(pnl, 4),
                     tp1_partial_commission=round(commission, 4), tp1_partial_funding=round(funding, 8))
        logger.info(f"[PAPER] TP PARCIAL #{trade['id']} {trade['symbol']} {side.upper()} {part} @ {price} pnl={round(pnl, 2)}")

    # ─────────────────────────────────────────────
    # Monitor: revisar posiciones abiertas
    # ─────────────────────────────────────────────

    async def monitor_open_trades(self) -> dict:
        """
        Evalua cada trade abierto recorriendo, vela a vela, las velas de 1min
        acumuladas desde el ultimo chequeo (no solo el precio actual). Esto
        replica la regla del motor de backtest por sub-vela: SL vigente ->
        TP1 -> break-even -> trailing (lo adverso primero); la protección por
        volatilidad va una vez por ciclo con la última vela CERRADA del
        intervalo, y la duración máxima al final. Sin 1m (hueco > 26 h, serie
        detenida o inexistente) la sub-vela es la vela completa del intervalo.
        Sin esto, una mecha que toca SL/trailing y se recupera antes
        del proximo ciclo de paper queda invisible para paper pero SI la
        detecta el trailing nativo de Bybit en real, sesgando a paper hacia
        mejores resultados de forma sistematica, no solo por ruido.
        """
        open_trades = await self.get_open_trades()
        results     = {"checked": 0, "closed": 0, "be_activated": 0}

        now = datetime.now(timezone.utc)

        for trade in open_trades:
            results["checked"] += 1
            symbol = trade['symbol']
            side   = trade['side']
            strategy_instance = self._strategy_for_open_trade(trade)  # parámetros congelados del trade
            if strategy_instance is None:
                logger.error(f"[PAPER] Trade #{trade['id']}: no se pudo determinar la estrategia, saltando este ciclo")
                continue
            sl       = float(trade['sl'])
            tp       = float(trade['tp'])
            be_level = float(trade['be_level'])
            be_activated = bool(trade['be_activated'])
            vol_widened  = bool(trade.get('vol_widened', False))
            trailing_applied = bool(trade.get('trailing_applied', False))
            entry    = float(trade['entry_price'])
            size     = float(trade['size'])
            # D-73: cierre parcial en el TP (backtest, Paper y Real con la misma regla). Hecho el parcial: sin TP, SL en
            # la entrada y el resto con trailing; antes, con trailing_after_tp1, el trailing no se mueve.
            frac = tp1_partial_fraction(strategy_instance)
            partial_done = trade.get('tp1_partial_size') is not None
            if partial_done:
                size -= float(trade['tp1_partial_size'])
            trail_gate = bool(getattr(strategy_instance, 'trailing_after_tp1', False))
            max_profit_pct = float(trade.get('max_profit_pct', 0) or 0)
            max_loss_pct   = float(trade.get('max_loss_pct', 0) or 0)

            last_checkpoint = trade.get('last_monitored_at') or trade['entry_time']
            if last_checkpoint.tzinfo is None:
                last_checkpoint = last_checkpoint.replace(tzinfo=timezone.utc)

            # Velas 1m de UNA sola fuente: si dos fuentes se solapan, sin este
            # filtro cada minuto se evaluaría dos veces (y con precios distintos).
            minute_broker = await resolve_live_broker(self.pool, symbol, '1', require_fresh=False)
            async with self.pool.acquire() as conn:
                bars = await conn.fetch(
                    """
                    SELECT time, open, high, low, close
                    FROM ohlcv_data
                    WHERE broker = $4 AND symbol = $1 AND interval = '1' AND time > $2 AND time <= $3
                    ORDER BY time ASC
                    """,
                    symbol, last_checkpoint, now, minute_broker   # hasta ahora: el siguiente marca el final (R-22)
                ) if minute_broker else []
            bars = final_minutes(sorted_records(bars, f"paper #{trade['id']} {symbol}/1 ({minute_broker})"), now)
            # Minutos seguidos desde el punto de control; un hueco no se salta (BP-03). Sin serie de 1m: velas del
            # intervalo con SL primero (auditoría 13-nov §3.5)
            path = (await self._minute_path(trade, bars, last_checkpoint, minute_broker, now) if minute_broker
                    else await self._no_minute_source_path(trade, last_checkpoint, now))

            exit_price    = None
            exit_reason   = None
            exit_span     = None
            last_bar_time = last_checkpoint

            # ATR de la última vela CERRADA del intervalo (trailing ATR y protección por volatilidad)
            needs_atr = (getattr(strategy_instance, 'volatility_protection_mode', None) is not None
                         or getattr(strategy_instance, 'trailing_mode', None) == 'atr')
            closed_atr = closed_atr_avg = None
            if needs_atr:
                vbars = self._closed_bars(await self.get_bars(symbol, trade['interval']), trade['interval'], now)
                if len(vbars) >= 51:
                    atr_series = calculate_atr(vbars)
                    closed_atr = float(atr_series.iloc[-1])
                    closed_atr_avg = float(atr_series.rolling(50).mean().iloc[-1])

            for high, low, _close, span_lo, span_hi, checkpoint in path:
                last_bar_time = checkpoint

                # Mismo orden que el motor V3: SL vigente -> TP1 -> break-even -> trailing
                sl_label = stop_exit_reason(side, sl, entry, be_activated, trailing_applied)   # D-40
                if (side == 'long' and low <= sl) or (side == 'short' and high >= sl):
                    exit_price, exit_reason = sl, sl_label
                elif not partial_done and ((side == 'long' and high >= tp) or (side == 'short' and low <= tp)):
                    part = round(float(trade['size']) * frac, 6) if frac is not None else 0.0
                    rest = round(float(trade['size']) - part, 6)
                    if part > 0 and rest > 0:
                        sl = max(sl, entry) if side == 'long' else min(sl, entry)   # SL del resto a la entrada
                        await self.close_partial_tp(trade, part, tp, (span_lo, span_hi), sl)
                        partial_done, size, be_activated = True, rest, True
                        continue   # el resto sigue desde el minuto siguiente (como el backtest)
                    exit_price, exit_reason = tp, 'take_profit_1'
                else:
                    if not be_activated and ((side == 'long' and high >= be_level) or (side == 'short' and low <= be_level)):
                        sl = max(sl, entry) if side == 'long' else min(sl, entry)
                        be_activated = True
                        results["be_activated"] += 1
                    if getattr(strategy_instance, 'trailing_mode', None) is not None and (partial_done or not trail_gate):
                        new_sl = strategy_instance.calculate_trailing_sl(
                            entry, side, high if side == 'long' else low, sl, current_atr=closed_atr)
                        if new_sl != sl:
                            sl = new_sl
                            trailing_applied = True

                fav_price = high if side == 'long' else low
                adv_price = low if side == 'long' else high
                fav_pct = self.calculate_floating_pnl_pct(entry, fav_price, side, size)
                adv_pct = self.calculate_floating_pnl_pct(entry, adv_price, side, size)
                if fav_pct > max_profit_pct:
                    max_profit_pct = fav_pct
                if adv_pct < max_loss_pct:
                    max_loss_pct = adv_pct

                if exit_price is not None:
                    exit_span = (span_lo, span_hi)   # dentro de ese minuto (o de la vela completa de respaldo)
                    break

            # Protección por volatilidad: una vez por ciclo, con la última vela cerrada del intervalo
            if exit_price is None and path and closed_atr is not None and closed_atr_avg is not None \
                    and getattr(strategy_instance, 'volatility_protection_mode', None) is not None:
                vol_check = strategy_instance.check_volatility_protection(sl, side, closed_atr, closed_atr_avg)
                if vol_check['action'] == 'close':
                    exit_price, exit_reason = path[-1][2], 'volatility_protection'
                    end = path[-1][4] + timedelta(microseconds=1)
                    exit_span = (end, end)   # al cierre de esa sub-vela
                elif vol_check['action'] == 'widen' and vol_check['new_sl'] is not None and not vol_widened:
                    sl = vol_check['new_sl']   # una sola vez por trade
                    vol_widened = True

            if exit_price is not None:
                await self.close_trade(trade, exit_price, exit_reason, exit_span)
                results["closed"] += 1
                continue

            checkpoint_to_store = last_bar_time.replace(tzinfo=None) if last_bar_time.tzinfo else last_bar_time
            async with self.pool.acquire() as conn:
                await conn.execute(
                    """
                    UPDATE paper_trades
                    SET sl = $1, be_activated = $2, trailing_applied = $3,
                        max_profit_pct = $4, max_loss_pct = $5,
                        last_monitored_at = $6, vol_widened = $8, updated_at = now()
                    WHERE id = $7
                    """,
                    sl, be_activated, trailing_applied,
                    round(max_profit_pct, 4), round(max_loss_pct, 4),
                    checkpoint_to_store, trade['id'], vol_widened
                )

            entry_time = trade['entry_time']
            if entry_time.tzinfo is None:
                entry_time = entry_time.replace(tzinfo=timezone.utc)
            max_bars = int(getattr(strategy_instance, 'max_duration', 0) or 0)
            if max_bars > 0 and now - entry_time >= interval_delta(trade['interval']) * max_bars:
                last_price = path[-1][2] if path else await get_current_price(symbol)
                if last_price is None:
                    logger.warning(f"[PAPER] Trade #{trade['id']}: duración máxima cumplida pero sin precio; reintento próximo ciclo")
                    continue
                in_profit = last_price > entry if side == 'long' else last_price < entry
                if not getattr(strategy_instance, 'max_duration_profit', False):
                    await self.close_trade(trade, last_price, 'time_exit')
                    results["closed"] += 1
                elif in_profit:
                    await self.close_trade(trade, last_price, 'time_exit_profit')
                    results["closed"] += 1

        return results

    # ─────────────────────────────────────────────
    # Posiciones abiertas con precio actual
    # ─────────────────────────────────────────────

    async def get_open_trades_with_live_price(self) -> list[dict]:
        open_trades = await self.get_open_trades()
        price_cache: dict[str, float] = {}
        enriched = []

        for trade in open_trades:
            symbol = trade['symbol']

            if symbol not in price_cache:
                price = await get_current_price(symbol)
                price_cache[symbol] = price

            current_price = price_cache[symbol]
            trade = dict(trade)
            trade['current_price'] = current_price

            if current_price is not None:
                entry = float(trade['entry_price'])
                size  = float(trade['size'])
                side  = trade['side']

                floating_pnl_pct = self.calculate_floating_pnl_pct(entry, current_price, side, size)
                trade['floating_pnl_pct'] = round(floating_pnl_pct, 4)
                trade['floating_pnl']     = round(floating_pnl_pct / 100 * VIRTUAL_BALANCE, 4)
            else:
                trade['floating_pnl_pct'] = None
                trade['floating_pnl']     = None

            enriched.append(trade)

        return enriched

    # ─────────────────────────────────────────────
    # Buscar nuevas senales
    # ─────────────────────────────────────────────

    async def _record_evaluations(self, evaluations: list[dict]) -> None:
        """
        Diagnóstico (RQ-01.5): estado actual por config (una fila, se reemplaza en cada tick) e historial agrupado
        por (config, vela, motivo) con la cantidad de evaluaciones: en H4 son unas pocas filas por día, no una por
        minuto. Las decisiones sin vela (kill switch, posición abierta antes de leer velas) se agrupan por hora.
        Observa y nada más: un fallo aquí solo deja un aviso, nunca toca el trading.
        """
        global _eval_purged_on
        if not evaluations:
            return
        now = datetime.now(timezone.utc).replace(tzinfo=None)
        rows = []
        for ev in evaluations:
            candle = ev.get('candle_time')
            candle = candle.astimezone(timezone.utc).replace(tzinfo=None) if candle is not None and candle.tzinfo else candle
            last_bar = ev.get('last_bar_time')
            last_bar = last_bar.astimezone(timezone.utc).replace(tzinfo=None) if last_bar is not None and last_bar.tzinfo else last_bar
            bucket = candle or now.replace(minute=0, second=0, microsecond=0)
            filters = json.dumps(ev['filters']) if ev.get('filters') is not None else None
            rows.append((ev['config_id'], now, ev['code'], ev['detail'][:500], ev.get('regime'), ev.get('signal'),
                         filters, candle, last_bar, ev.get('bars'), bucket))
        try:
            async with self.pool.acquire() as conn:
                await conn.executemany(
                    """INSERT INTO paper_eval_state (paper_strategy_config_id, evaluated_at, code, detail, regime, signal,
                                                     filters, candle_time, last_bar_time, bars)
                       VALUES ($1, $2, $3, $4, $5, $6, $7::jsonb, $8, $9, $10)
                       ON CONFLICT (paper_strategy_config_id) DO UPDATE SET
                           evaluated_at = EXCLUDED.evaluated_at, code = EXCLUDED.code, detail = EXCLUDED.detail,
                           regime = EXCLUDED.regime, signal = EXCLUDED.signal, filters = EXCLUDED.filters,
                           candle_time = EXCLUDED.candle_time, last_bar_time = EXCLUDED.last_bar_time,
                           bars = EXCLUDED.bars""",
                    [r[:10] for r in rows])
                await conn.executemany(
                    """INSERT INTO paper_eval_log (paper_strategy_config_id, bucket_time, code, detail, regime, signal,
                                                   filters, first_at, last_at, evaluations)
                       VALUES ($1, $2, $3, $4, $5, $6, $7::jsonb, $8, $8, 1)
                       ON CONFLICT (paper_strategy_config_id, bucket_time, code) DO UPDATE SET
                           last_at = EXCLUDED.last_at, evaluations = paper_eval_log.evaluations + 1,
                           detail = EXCLUDED.detail, regime = EXCLUDED.regime, signal = EXCLUDED.signal,
                           filters = EXCLUDED.filters""",
                    [(r[0], r[10], r[2], r[3], r[4], r[5], r[6], r[1]) for r in rows])
                if _eval_purged_on != now.date():
                    await conn.execute("DELETE FROM paper_eval_log WHERE last_at < $1",
                                       now - timedelta(days=EVAL_RETENTION_DAYS))
                    _eval_purged_on = now.date()
        except Exception as e:   # noqa: BLE001 - el diagnóstico nunca interrumpe el tick
            logger.warning(f"[PAPER] diagnóstico no registrado ({len(rows)} decisiones): {e}")

    async def check_new_signals(self) -> dict:
        results = {}
        evaluations: list[dict] = []   # decisión de cada config en este tick (diagnóstico RQ-01.5)

        kill = await self.risk_manager.is_kill_switch_active()
        paused = await self.risk_manager.is_paper_paused()   # p143 (D-84): pausa de Paper (Real sigue)

        # Solo el kill switch manual (igual que real); sin pausas automáticas (no las simula el backtest).
        # Con kill switch no se abren posiciones nuevas, pero las abiertas se siguen gestionando: la salida por
        # señal opuesta sigue aplicando (sin reversa).

        for config_id, cfg in self.config_map.items():
            label    = self._label(cfg)
            symbol   = cfg['symbol']
            interval = cfg['interval']
            reversal = False   # True si este tick cierra por señal opuesta y abre la contraria
            px       = None    # precio único de ese cierre y esa reversa (≈ open de la vela siguiente)
            ev = {'config_id': config_id, 'regime': None, 'signal': None, 'filters': None, 'candle_time': None,
                  'last_bar_time': None, 'bars': None}

            def decide(code: str, text: str, _ev=ev, _label=label) -> None:
                """Resultado del tick para esta config: el texto de siempre para Laravel + el motivo normalizado."""
                results[_label] = text
                _ev.update(code=code, detail=text)
                evaluations.append(_ev)

            open_row  = await self.get_open_trade_for_config(config_id)
            exit_rule = self._opposite_rule(open_row) if open_row is not None else None
            if kill and exit_rule is None:
                decide('kill_switch', "KILL SWITCH activo — sin nuevas entradas")
                continue
            if paused and exit_rule is None:
                decide('paper_paused', "Paper PAUSADO — sin nuevas entradas")
                continue
            if open_row is not None and exit_rule is None:
                decide('open_position', f"{symbol}: ya tiene posicion abierta")
                continue

            now = datetime.now(timezone.utc)
            df, pending = final_closed_bars(await self.get_bars(symbol, interval), interval, now)
            if df is None:
                df = pd.DataFrame()
            ev['bars'] = len(df)
            if len(df):
                ev['last_bar_time'] = pd.to_datetime(df['time'].iloc[-1], utc=True).to_pydatetime()
            if len(df) < 64:
                decide('insufficient_data', f"{symbol}: datos insuficientes o desactualizados")
                continue
            if pd.to_datetime(df['time'].iloc[-1], utc=True) + 2 * interval_delta(interval) <= now:
                decide('collector_stale', f"{symbol}: falta la última vela cerrada (collector atrasado), no se opera")
                continue
            if pending is not None:   # D-39: la vela cerró pero la base aún no tiene sus valores finales
                decide('candle_pending', pending_text(symbol, pending))
                continue
            ev['candle_time'] = ev['last_bar_time']

            try:
                strategy = build_strategy(self._get_params_for(config_id))
            except Exception as e:
                decide('build_error', f"Error construyendo la estrategia: {e}")
                continue

            regime = await self.get_current_regime(
                df, trending_threshold=strategy.regime_adx_trending,
                ranging_threshold=strategy.regime_adx_ranging,
                ambiguous_as=strategy.regime_ambiguous_as
            )
            regime_ok = strategy.should_operate(regime)
            ev['regime'] = regime
            if not regime_ok and open_row is None:   # la salida por señal opuesta no mira el régimen (igual que el motor)
                decide('regime_blocked', f"{symbol}: regimen no permitido ({regime})")
                continue

            if strategy.macro_trend_filter:  # velas H4 cerradas (y completas, D-39) para la tendencia macro
                strategy.macro_df, pending = final_closed_bars(await self.get_bars(symbol, '240'), '240', now)
                if pending is not None:
                    decide('candle_pending', pending_text(symbol, pending, 'vela H4 de la tendencia macro'))
                    continue
            if strategy.btc_filter_applies():  # velas H4 cerradas (y completas) de BTC para la tendencia de BTC
                strategy.btc_macro_df, pending = final_closed_bars(await self.get_bars('BTCUSDT', '240'), '240', now)
                if pending is not None:
                    decide('candle_pending', pending_text(symbol, pending, 'vela H4 de BTC'))
                    continue
            strategy.signal_trace = []   # señal de la última vela tras la estrategia y cada filtro (solo observa)
            df = strategy.with_levels(strategy.compute_signals(df))   # D-45: niveles automáticos (si el modo está activo)

            last_closed = df.iloc[-1]  # df ya solo contiene velas cerradas
            signal = int(last_closed['signal'])
            ev['signal'] = signal
            ev['filters'] = [{'step': step, 'signal': sig} for step, sig in strategy.signal_trace]

            if open_row is not None:
                # Salida por señal opuesta (misma regla que el motor): la señal de la última vela cerrada es contraria
                # a la posición y esa vela cerró DESPUÉS de la entrada (la señal que abrió el trade no cuenta).
                # Se cierra al precio actual (≈ open de la vela siguiente); con close_on_opposite se invierte.
                # La señal se calcula con la estrategia viva de la config, como las entradas.
                candle_open = pd.to_datetime(last_closed['time'], utc=True).to_pydatetime()
                opened_at   = open_row['entry_time']
                if opened_at.tzinfo is None:
                    opened_at = opened_at.replace(tzinfo=timezone.utc)
                opposite = (open_row['side'] == 'long' and signal == -1) or (open_row['side'] == 'short' and signal == 1)
                if not opposite or candle_open + interval_delta(interval) <= opened_at:
                    decide('open_position', f"{symbol}: ya tiene posicion abierta")
                    continue
                px = await get_current_price(symbol)
                if px is None:
                    decide('no_price', f"{symbol}: señal opuesta pero sin precio; se reintenta el próximo ciclo")
                    continue
                signal_close = candle_open + interval_delta(interval)   # como el motor: sale en el open siguiente
                await self.close_trade(open_row, px, 'opposite_signal', (signal_close, signal_close))
                if exit_rule == 'exit' or kill or paused:   # pausado: cierra por señal opuesta, sin reversa
                    decide('closed_opposite', f"{symbol}: CERRADA {open_row['side']} por señal opuesta @ {px}")
                    continue
                if not regime_ok:
                    decide('closed_opposite', f"{symbol}: CERRADA {open_row['side']} por señal opuesta @ {px}; "
                                              f"regimen no permitido ({regime}), sin reversa")
                    continue
                reversal = True

            if signal == 0:
                blocker = blocking_filter(ev['filters'])
                if blocker:
                    decide('filter_blocked', f"{symbol}: sin senal (la anuló el filtro {blocker})")
                else:
                    decide('no_signal', f"{symbol}: sin senal")
                continue
            side = 'long' if signal == 1 else 'short'
            if not strategy.allows_side(side):   # allow_short desactivado: como el motor, ni entrada ni reversa
                decide('closed_opposite' if reversal else 'short_not_allowed',
                       f"{symbol}: CERRADA {open_row['side']} por señal opuesta @ {px}; short no permitido, "
                       f"sin reversa" if reversal else f"{symbol}: señal short ignorada (short no permitido)")
                continue

            candle_time = last_closed['time']
            if hasattr(candle_time, 'tzinfo') and candle_time.tzinfo is not None:
                candle_time = candle_time.tz_convert('UTC').tz_localize(None)
            async with self.pool.acquire() as conn:
                # Regla del motor: la señal de la vela que cierra en T solo abre si en T no había posición y nadie
                # entró desde T. exit_time >= T = seguía abierta en T (señal vieja tras un SL a mitad de la vela
                # siguiente) o la señal ya se consumió en una salida por señal opuesta (exit_time = T).
                already_traded = await conn.fetchrow(
                    """SELECT id FROM paper_trades
                       WHERE paper_strategy_config_id = $1
                         AND (entry_time >= $2 OR exit_time >= $2)
                       ORDER BY entry_time DESC LIMIT 1""",
                    config_id, candle_time + interval_delta(interval)
                )
            if already_traded and not reversal:
                decide('signal_already_traded', f"{symbol}: senal ya operada en esta vela (trade #{already_traded['id']})")
                continue

            entry_price = px if reversal else await get_current_price(symbol)
            if entry_price is None:
                decide('no_price', f"{symbol}: error obteniendo precio")
                continue

            lv = auto_levels.row_levels(last_closed)   # SL de la estrategia o automático; TP/BE automáticos (D-45)
            await self.open_trade(config_id, strategy, side, entry_price, regime, lv['sl'], lv['tp'], lv['be'])
            decide('reversal' if reversal else 'opened',
                   f"{symbol}: {'REVERSA' if reversal else 'ABIERTA'} {side} @ {entry_price} (regime={regime})")

        await self._record_evaluations(evaluations)
        return results
