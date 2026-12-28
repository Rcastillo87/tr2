"""
Endpoint Backtesting V2 — Extendido
Soporta: rango de fechas, hasta 4 niveles de TP, Trailing Stop,
Proteccion por volatilidad, y desglose de resultados mes a mes.
"""

import asyncio
import asyncpg
from db import get_pool as shared_get_pool
import pandas as pd
import logging
import math
from dataclasses import dataclass, field
import os
from typing import Optional
from datetime import datetime, timedelta, timezone
from fastapi import APIRouter, HTTPException
from pydantic import BaseModel, model_validator
from dotenv import load_dotenv
from backtesting import request_rules
from backtesting.metrics import calculate_metrics, counted_trades, r_stats
from backtesting.engine import BacktestEngine
from collectors.bars import bars_frame
from collectors.funding_collector import FundingData, load_funding
from backtesting.strategies.loader import build_strategy
from collectors.broker_resolver import (
    SESSION_MARKET_BROKERS, coverage_by_broker, interval_delta, resolve_backtest_source,
)

load_dotenv()

logger = logging.getLogger(__name__)
router = APIRouter()

DB_DSN = f"postgresql://{os.getenv('DB_USER')}:{os.getenv('DB_PASSWORD')}@{os.getenv('DB_HOST')}:{os.getenv('DB_PORT')}/{os.getenv('DB_NAME')}"


class BacktestRequest(BaseModel):
    strategy:            str
    strategy_code:       Optional[str]   = None
    strategy_config:     Optional[dict]  = None
    symbol:              str             = "BTCUSDT"
    interval:            str             = "60"
    initial_balance:     float           = 10000.0
    risk_per_trade_pct:  float           = 1.0
    sl_pct:              float           = 1.5
    tp_pct:              float           = 3.0
    tp1_close_pct:       float           = 100.0  # opción A (solo backtest): % que se cierra en el TP; 100 = todo
    trailing_after_tp1:  bool            = False  # opción A: el trailing solo para el resto, después del cierre parcial
    be_pct:              float           = 2.0
    max_duration:        int             = 24
    regime_filter:       bool            = True
    regime_adx_trending: float           = 25
    regime_adx_ranging:  float           = 20
    regime_ambiguous_as: str             = "RANGING"
    walk_forward:        bool            = True   # True = reportar estabilidad por ventanas (sin descartar datos)
    slippage_pct:        float           = 0.0    # % por lado en cada ejecución a mercado
    n_windows:           int             = 5
    macro_trend_filter:  bool            = False
    btc_trend_filter:    bool            = False   # tendencia de BTC (EMA 50 H4) para altcoins
    allowed_regimes:     Optional[list[str]] = None   # None = los de la estrategia

    # Rango de fechas opcional — si no se especifica, usa todo el historico disponible
    start_date: Optional[str] = None  # formato YYYY-MM-DD
    end_date:   Optional[str] = None  # formato YYYY-MM-DD

    # Trailing stop
    trailing_mode:          Optional[str]        = None  # None | "fixed" | "stepped" | "atr"
    trailing_distance_pct:  float                = 1.0
    trailing_activation_buffer_pct: float         = 0.0
    trailing_atr_mult:      float                = 2.0
    # D-45: SL/TP/BE automáticos por ATR (None = no enviado: manda el JSON de la estrategia o el default 'fixed')
    sl_level_mode:                Optional[str]        = None  # None | "fixed" | "atr"
    tp_level_mode:                Optional[str]        = None  # None | "fixed" | "r" | "atr"
    sl_tp_mode:             Optional[str]        = None  # p92: "atr" = sl_level_mode atr + tp_level_mode r
    tp_atr_mult:            Optional[float]      = None
    sl_atr_mult:            Optional[float]      = None
    tp_r_mult:              Optional[float]      = None
    be_r_mult:              Optional[float]      = None
    sl_min_pct:             Optional[float]      = None
    sl_max_pct:             Optional[float]      = None
    close_on_opposite:      bool                 = False
    exit_on_opposite:       bool                 = False
    allow_short:            bool                 = True
    max_duration_profit:    bool                 = False
    commission_pct:         float                = 0.055
    # data_broker: fuente de datos para el backtest. Si None, se resuelve
    # via collector_configs (mismo comportamiento que paper/real).
    # Valores válidos: None | "bybit" | "binance_vision".
    # Permite comparar la MISMA estrategia contra distintos exchanges.
    data_broker:            Optional[str]        = None
    max_leverage:           float                = 1.0
    trailing_steps:         list                 = []    # [[gain_pct, new_sl_pct], ...] (mismo default que BaseStrategy)

    # Proteccion por volatilidad
    volatility_protection_mode: Optional[str] = None  # None | "close" | "widen"
    volatility_atr_multiplier:  float         = 2.5
    volatility_widen_pct:       float         = 1.0
    # Filtro de volumen
    volume_filter:              bool          = False
    volume_filter_period:       int           = 20
    volume_filter_mult:         float         = 1.2
    # Filtro horario
    hour_filter:                bool          = False
    hour_filter_start:          int           = 7
    hour_filter_end:            int           = 21
    # Filtro fin de semana
    weekend_filter:             bool          = False
    # Horas bloqueadas (lista de horas UTC 0-23)
    blocked_hours:              list          = []
    # Dias bloqueados (0=Lun,1=Mar,2=Mie,3=Jue,4=Vie,5=Sab,6=Dom)
    blocked_days:               list          = []

    # Si True, ademas de las metricas agregadas devuelve un desglose mes a mes
    monthly_breakdown: bool = False

    @model_validator(mode='after')
    def _valid_ranges(self):
        """F-03: rechaza valores imposibles (mismas reglas que Laravel: backtesting/request_rules.json)."""
        errs = request_rules.errors(self.model_dump())
        # D-45: las mismas reglas para esas claves escritas en el JSON de la estrategia (hoy se activan desde ahí)
        nested = {k: v for k, v in (self.strategy_config or {}).items() if k in request_rules.AUTO_LEVEL_FIELDS}
        errs += [e for e in request_rules.errors(nested) if e not in errs]
        if errs:
            raise ValueError(' '.join(errs))
        return self


async def get_pool():
    return await shared_get_pool('backtest')  # pool compartido por proceso (db.py)


def parse_range(start_date: str | None, end_date: str | None) -> tuple[datetime | None, datetime | None]:
    """Rango semiabierto [start, end) en UTC. Un end_date 'YYYY-MM-DD' incluye ese día completo."""
    def to_utc(value: str) -> datetime:
        dt = datetime.fromisoformat(value)
        return dt.replace(tzinfo=timezone.utc) if dt.tzinfo is None else dt.astimezone(timezone.utc)

    start = to_utc(start_date) if start_date else None
    end = None
    if end_date:
        end = to_utc(end_date)
        if len(end_date) == 10:  # solo fecha: día completo
            end += timedelta(days=1)
    return start, end


async def load_ohlcv(pool: asyncpg.Pool, symbol: str, interval: str, broker: str,
                     start: datetime | None, end: datetime | None) -> pd.DataFrame:
    """Velas de UNA fuente en [start, end). Sin datos -> ValueError."""
    query = """
        SELECT time, open, high, low, close, volume
        FROM ohlcv_data
        WHERE broker = $1 AND symbol = $2 AND interval = $3
    """
    args: list = [broker, symbol, interval]
    if start is not None:
        args.append(start)
        query += f" AND time >= ${len(args)}"
    if end is not None:
        args.append(end)
        query += f" AND time < ${len(args)}"
    query += " ORDER BY time ASC"

    async with pool.acquire() as conn:
        rows = await conn.fetch(query, *args)

    if not rows:
        raise ValueError(f"No hay datos para {symbol}/{interval} ({broker}) en el rango especificado")

    return bars_frame(rows, f"{symbol}/{interval} ({broker})")


# Campos del request que son del backtest (datos/reporte), no de la estrategia
_RUN_ONLY_FIELDS = {'strategy', 'start_date', 'end_date', 'walk_forward', 'n_windows',
                    'monthly_breakdown', 'data_broker', 'initial_balance'}


def strategy_params(request: BacktestRequest) -> dict:
    """
    Parámetros de la estrategia: los mismos que Laravel guarda en config_params (snapshot de paper/real).
    Solo los campos ENVIADOS: un valor por defecto del request no debe pisar una opción escrita en el JSON de la
    estrategia (allow_short, hour_filter, blocked_days...), igual que en paper/real (loader.build_strategy).
    """
    params = request.model_dump(exclude=_RUN_ONLY_FIELDS, exclude_unset=True)
    params['strategy_config'] = dict(request.strategy_config or {})
    return params


def load_strategy(request: BacktestRequest):
    """Construye la estrategia con el MISMO constructor que paper y real (loader.build_strategy)."""
    if not (request.strategy_code or '').strip():
        raise ValueError("La estrategia no trae código (strategy_code): no hay nada que ejecutar.")
    try:
        return build_strategy(strategy_params(request))
    except ValueError:
        raise
    except Exception as e:
        raise ValueError(f"Error compilando la estrategia: {e}") from e


WARMUP_BARS = 500  # velas previas al inicio para calentar indicadores (paper usa 500)
ONE_MINUTE_BAR = timedelta(minutes=1)   # p141 (S-3): toda vela mayor que 1m se simula por dentro con 1m
MAX_LISTING_TRIM = timedelta(days=7)    # p166 (D-100): recorte máximo del inicio para operar con velas de 1m


def listing_trade_from(main_times: pd.Series, data_start: datetime, data_end: datetime, minute_src) -> datetime | None:
    """
    p166 (D-100): moneda que empieza a cotizar dentro del periodo. Si las velas de 1m cubren hasta el final pero empiezan
    DESPUÉS de la primera vela operable (HYPE: H4 a las 12:00, 1m desde las 12:55), devuelve la primera vela principal
    que ya tiene 1m desde su apertura, para operar desde ahí con 1m en todo el rango (un solo método: Regla de oro 4).
    None si no hace falta (ya cubren), si no alcanza (hueco en el medio, final corto, completitud baja) o si el recorte
    pasaría de MAX_LISTING_TRIM.
    """
    if minute_src is None or minute_src.covers(data_start, data_end) or minute_src.first_bar <= data_start:
        return None
    times = pd.Series(pd.to_datetime(main_times, utc=True))
    later = times[times >= pd.Timestamp(minute_src.first_bar)]
    if later.empty:
        return None
    eff = later.iloc[0].to_pydatetime()
    if eff - data_start > MAX_LISTING_TRIM or not minute_src.covers(eff, data_end):
        return None
    return eff


def build_monthly_breakdown(trades: list[dict], initial_balance: float,
                            start: datetime | None = None, end: datetime | None = None) -> list[dict]:
    """
    Métricas por mes calendario (según entry_time). Incluye TODOS los meses del rango
    pedido: un mes sin operaciones aparece con 0 (antes se omitía e inflaba el promedio
    mensual y la consistencia).
    """
    trades = counted_trades(trades)   # D-35: sin el 'end_of_data'
    rows: dict[str, dict] = {}
    if start is not None and end is not None:
        for p in pd.period_range(start.replace(tzinfo=None), (end - timedelta(seconds=1)).replace(tzinfo=None), freq='M'):
            rows[str(p)] = {"month": str(p), "total_trades": 0, "wins": 0, "losses": 0,
                            "win_rate": 0.0, "total_pnl": 0.0, "total_pnl_pct": 0.0}
    groups: dict[str, list[dict]] = {}
    for t in trades:
        ts = pd.Timestamp(t['entry_time'])
        ts = ts.tz_convert('UTC') if ts.tzinfo is not None else ts
        groups.setdefault(f"{ts.year:04d}-{ts.month:02d}", []).append(t)
    for month, group in groups.items():
        total = len(group)
        wins = sum(1 for t in group if t['pnl'] > 0)
        rows[month] = {
            "month":         month,
            "total_trades":  total,
            "wins":          wins,
            "losses":        total - wins,
            "win_rate":      round(wins / total * 100, 2),
            "total_pnl":     round(math.fsum(t['pnl'] for t in group), 4),
            "total_pnl_pct": round(math.fsum(t['pnl_pct'] for t in group), 4),
        }
    return [rows[k] for k in sorted(rows)]


def window_stats(trades: list[dict], start: datetime | None, end: datetime | None,
                 n_windows: int, initial_balance: float) -> list[dict]:
    """Estabilidad: métricas de los trades de cada tramo temporal (todos los datos simulados)."""
    if start is None or end is None or n_windows < 2:
        return []
    edges = pd.date_range(start, end, periods=n_windows + 1)
    entry_times = pd.to_datetime([t['entry_time'] for t in trades], utc=True) if trades else []
    out = []
    for k in range(n_windows):
        chunk = [t for t, ts in zip(trades, entry_times) if edges[k] <= ts < edges[k + 1]]
        m = calculate_metrics(chunk, initial_balance)
        out.append({
            "window": k + 1, "from": edges[k].isoformat(), "to": edges[k + 1].isoformat(),
            "total_trades": m['total_trades'], "win_rate": m['win_rate'],
            "profit_factor": m['profit_factor'], "sharpe_ratio": m['sharpe_ratio'],
            "max_drawdown_pct": m['max_drawdown_pct'], "total_return_pct": m['total_return_pct'],
            "total_pnl": m['total_pnl'],
        })
    return out


BYBIT_TAKER_COMMISSION_PCT = 0.055   # comisión taker real de Bybit (%, por lado)


def candle_gaps(times, step: timedelta, lo: datetime | None = None, hi: datetime | None = None) -> list[tuple]:
    """
    Huecos internos de una serie de velas: [(primera_faltante, última_faltante, velas_faltantes)], ordenados por
    tiempo. Solo dentro de [lo, hi) (el rango pedido; el calentamiento y el inicio tardío / final corto se informan
    aparte, en SourceCoverage.problems()).
    """
    def utc(x):
        x = pd.Timestamp(x)
        return x.tz_localize('UTC') if x.tzinfo is None else x.tz_convert('UTC')

    t = pd.to_datetime(pd.Series(list(times)), utc=True).sort_values()
    if lo is not None:
        t = t[t >= utc(lo)]
    if hi is not None:
        t = t[t < utc(hi)]
    t = t.reset_index(drop=True)
    if len(t) < 2:
        return []
    st = pd.Timedelta(step)
    out = []
    for a, b in zip(t[:-1], t[1:]):
        missing = int(round((b - a) / st)) - 1
        if missing > 0:
            out.append((a + st, b - st, missing))
    return out


def gaps_warning(label: str, gaps: list[tuple]) -> str | None:
    """D-36: texto del aviso de huecos (cuántos, velas faltantes y el mayor, con fechas) para el «Log de Errores»."""
    if not gaps:
        return None
    total = sum(g[2] for g in gaps)
    a, b, m = max(gaps, key=lambda g: g[2])
    return (f"Aviso: {label}: {len(gaps)} hueco(s) en las velas, {total} vela(s) faltantes en total; el mayor: {m} "
            f"vela(s) del {a:%Y-%m-%d %H:%M} al {b:%Y-%m-%d %H:%M} UTC. El backtest se hizo igual (D-36).")


def data_quality_issues(slippage_pct: float, commission_pct: float, funding_available: bool,
                        data_problems: list, coarse_exits: bool = False) -> list[str]:
    """
    Condiciones que hacen OPTIMISTA el resultado (N-04): con alguna, las métricas no bastan para pasar a Paper.
    El cierre al final del rango no cuenta. p166 (D-100): la vela completa por falta de 1m SÍ cuenta (antes se
    suponía pesimista; con break-even o trailing puede ser muy optimista).
    """
    issues = []
    if slippage_pct <= 0:
        issues.append("slippage en 0%: entradas y salidas al precio exacto")
    if commission_pct < BYBIT_TAKER_COMMISSION_PCT:
        issues.append(f"comisión {commission_pct:g}% menor que la taker de Bybit ({BYBIT_TAKER_COMMISSION_PCT:g}%)")
    if not funding_available:
        issues.append("funding no disponible: los trades no lo descuentan")
    if data_problems:
        issues.append(f"velas principales incompletas ({len(data_problems)} aviso(s) de cobertura o huecos)")
    if coarse_exits:
        issues.append("salidas simuladas con vela grande (sin velas de 1 minuto): resultado no confiable")
    return issues


def evaluate_for_paper(aggregate: dict, quality_issues: list | tuple = ()) -> dict:
    """
    Dos compuertas separadas (N-04): 'passed' = criterios estadísticos mínimos (los mismos que usaba el walk-forward);
    'quality_ok' = sin condiciones optimistas de datos o costos. 'ready_for_paper' exige las dos.
    """
    reasons = []
    if aggregate['total_trades'] < 10:
        reasons.append(f"Trades insuficientes: {aggregate['total_trades']} (mínimo 10)")
    if aggregate['sharpe_ratio'] < 0.5:
        reasons.append(f"Sharpe Ratio bajo: {aggregate['sharpe_ratio']} (mínimo 0.5)")
    if aggregate['win_rate'] < 45:
        reasons.append(f"Win Rate bajo: {aggregate['win_rate']}% (mínimo 45%)")
    if aggregate['max_drawdown_pct'] > 15:
        reasons.append(f"Drawdown alto: {aggregate['max_drawdown_pct']}% (máximo 15%)")
    if aggregate['profit_factor'] is not None and aggregate['profit_factor'] < 1.2:
        reasons.append(f"Profit Factor bajo: {aggregate['profit_factor']} (mínimo 1.2)")
    passed = not reasons
    quality = [f"Calidad: {q}" for q in quality_issues]
    ready = passed and not quality
    if ready:
        head = ["Estrategia aprobada para paper trading"]
    elif passed:
        head = ["Métricas aprobadas, pero no lista para Paper: resultado optimista por datos o costos"]
    else:
        head = []
    return {"passed": passed, "quality_ok": not quality, "quality_reasons": list(quality_issues),
            "ready_for_paper": ready, "reasons": head + reasons + quality}


@dataclass
class BacktestData:
    df: pd.DataFrame                       # velas principales (con calentamiento)
    macro_df: Optional[pd.DataFrame]       # H4 para 'Tendencia macro H4' (None si no se pidió o no hay)
    minute_df: Optional[pd.DataFrame]      # 1m para simular salidas (None = vela grande, SL primero)
    warnings: list
    coverage: dict
    funding: Optional[FundingData] = None  # funding de Bybit del rango operado (None = no disponible)
    btc_macro_df: Optional[pd.DataFrame] = None   # H4 de BTC para 'Tendencia de BTC' (None si no se pidió o no hay)
    data_problems: list = field(default_factory=list)   # avisos de cobertura/huecos de las velas principales (N-04)
    trade_from: Optional[datetime] = None   # p166: se opera desde aquí (moneda nueva: primera vela con 1m); None = start
    coarse_exits: bool = False              # p166: salidas con vela grande en todo el rango (sin 1m): NO confiable


async def load_backtest_data(pool: asyncpg.Pool, symbol: str, interval: str, start: datetime | None,
                             end: datetime | None, macro: bool, data_broker: str | None = None,
                             minute_cache: dict | None = None, btc_macro: bool = False) -> BacktestData:
    """
    Velas de un backtest. ÚNICO camino de datos para /backtest/run y cli/param_search (la búsqueda de
    configuraciones debe dar exactamente lo mismo que un backtest de la pantalla). Sin velas -> ValueError.
    minute_cache: dict del llamador (búsqueda de configuraciones) para compartir, entre temporalidades de la misma
    moneda, la cobertura y las velas de 1m del mismo rango: se consultan una vez y es el mismo DataFrame (sin copias).
    """
    warnings: list = []
    coverage: dict = {}
    # 1. Velas principales: fuente con la mayor cobertura REAL del rango pedido.
    if data_broker:
        forced = [c for c in await coverage_by_broker(pool, symbol, interval, start, end) if c.broker == data_broker]
        main_src = forced[0] if forced else None
    else:
        main_src = await resolve_backtest_source(pool, symbol, interval, start, end)
    if main_src is None:
        raise ValueError(f"No hay velas de {symbol} {interval} en el rango solicitado.")
    data_problems = main_src.problems()
    warnings.extend(data_problems)
    coverage['main'] = main_src.as_dict()
    # Calentamiento: velas previas al inicio solo para indicadores (como paper, 500 velas)
    warm_start = start - interval_delta(interval) * WARMUP_BARS if start else None
    df = await load_ohlcv(pool, symbol, interval, main_src.broker, warm_start, end)
    if main_src.broker not in SESSION_MARKET_BROKERS:
        gap_note = gaps_warning(f"{symbol} {interval}", candle_gaps(df['time'], interval_delta(interval), start, end))
        if gap_note:
            warnings.append(gap_note)   # D-36: el backtest corre igual; el aviso va al «Log de Errores»

    # Tendencia macro H4: velas H4 reales con calentamiento para la EMA (igual que paper/real)
    macro_df = None
    if macro:
        from backtesting.strategies.base_strategy import MACRO_INTERVAL, MACRO_WARMUP_BARS
        m_from = (start or df['time'].iloc[0].to_pydatetime()) - interval_delta(MACRO_INTERVAL) * MACRO_WARMUP_BARS
        m_src = await resolve_backtest_source(pool, symbol, MACRO_INTERVAL, m_from, end)
        if m_src is None:
            warnings.append(f"Aviso: sin velas H4 de {symbol}: con 'Tendencia macro H4' activa no se opera.")
        else:
            warnings.extend(m_src.problems())
            macro_df = await load_ohlcv(pool, symbol, MACRO_INTERVAL, m_src.broker, m_from, end)
            coverage['macro'] = m_src.as_dict()

    # 2. Velas de 1m para simular la salida dentro de cada vela (toda temporalidad mayor que 1m; p141, S-3: antes solo
    #    desde H1, y en 15m/30m el break-even y el trailing se evaluaban con la vela completa, algo optimista con
    #    trailing: medido 05-dic). Regla de oro 4: solo si cubren TODO el rango del dataset principal.
    #    Si no, vela grande con SL primero en TODO el rango: mezclar ambos métodos daría un backtest con dos criterios
    #    distintos según el mes. p166 (D-100): ese modo NO es siempre pesimista (con break-even, trailing o TP dentro
    #    de la vela puede ser muy optimista: #134 +100 % con vela grande, −28 % con 1m), así que se avisa como «NO
    #    CONFIABLE» en el Log de Errores y cuenta como problema de calidad. Moneda nueva (1m desde unos minutos u horas
    #    después de la primera vela): se opera desde la primera vela con 1m (listing_trade_from), sin aviso de error.
    minute_df = None
    trade_from = None
    coarse_exits = False
    if interval_delta(interval) > ONE_MINUTE_BAR:
        data_start = max(df['time'].iloc[0].to_pydatetime(), start) if start else df['time'].iloc[0].to_pydatetime()
        data_end = df['time'].iloc[-1].to_pydatetime() + interval_delta(interval)
        cache_key = (symbol, data_start, data_end)
        cached = minute_cache.get(cache_key) if minute_cache is not None else None
        if cached is None:
            minute_src = await resolve_backtest_source(pool, symbol, '1', data_start, data_end)
            eff = None
            if minute_src is not None and minute_src.covers(data_start, data_end):
                minute_df = await load_ohlcv(pool, symbol, '1', minute_src.broker, data_start, data_end)
            else:
                eff = listing_trade_from(df['time'], data_start, data_end, minute_src)
                if eff is not None:
                    minute_df = await load_ohlcv(pool, symbol, '1', minute_src.broker, eff, data_end)
            cached = (minute_src, minute_df, eff)
            if minute_cache is not None:
                minute_cache[cache_key] = cached
        minute_src, minute_df, trade_from = cached
        coverage['minute'] = minute_src.as_dict() if minute_src else None
        if minute_df is None:
            coarse_exits = True
            available = (
                f"{minute_src.first_bar:%Y-%m-%d} → {minute_src.last_bar:%Y-%m-%d}, "
                f"{minute_src.completeness * 100:.0f}% completo" if minute_src else "ninguna"
            )
            warnings.append(
                f"NO CONFIABLE: velas de 1 minuto de {symbol} insuficientes para "
                f"{data_start:%Y-%m-%d} → {data_end:%Y-%m-%d} (disponibles: {available}). Las salidas se simularon con "
                f"la vela completa en todo el rango: con break-even, trailing o TP dentro de la vela el resultado puede "
                f"salir optimista. Revísalo antes de llevarlo a Paper/Real."
            )
    # 3. Funding de Bybit del rango operado (se opera en Bybit aunque las velas sean de otra fuente)
    funding = None
    f_start = start or df['time'].iloc[0].to_pydatetime()
    f_end = df['time'].iloc[-1].to_pydatetime() + interval_delta(interval)
    try:
        funding, f_warnings = await load_funding(pool, symbol, f_start, f_end)
        warnings.extend(f_warnings)
        coverage['funding'] = funding.as_dict()
    except Exception as e:  # sin funding el backtest corre igual, avisando que es optimista
        logger.error(f"[FUNDING] {symbol}: {e}")
        warnings.append(f"Aviso: funding de {symbol} no disponible ({e}): los trades no descuentan funding (optimista).")
    # 4. Tendencia de BTC (altcoins): velas H4 de BTC con el mismo calentamiento que la macro
    btc_macro_df = None
    if btc_macro and symbol.upper() != 'BTCUSDT':
        from backtesting.strategies.base_strategy import BTC_SYMBOL, MACRO_INTERVAL, MACRO_WARMUP_BARS
        b_from = (start or df['time'].iloc[0].to_pydatetime()) - interval_delta(MACRO_INTERVAL) * MACRO_WARMUP_BARS
        b_src = await resolve_backtest_source(pool, BTC_SYMBOL, MACRO_INTERVAL, b_from, end)
        if b_src is None:
            warnings.append("Aviso: sin velas H4 de BTCUSDT: con 'Tendencia de BTC' activa no se opera.")
        else:
            warnings.extend(b_src.problems())
            btc_macro_df = await load_ohlcv(pool, BTC_SYMBOL, MACRO_INTERVAL, b_src.broker, b_from, end)
            coverage['btc_macro'] = b_src.as_dict()
    return BacktestData(df=df, macro_df=macro_df, minute_df=minute_df, warnings=warnings, coverage=coverage,
                        funding=funding, btc_macro_df=btc_macro_df, data_problems=data_problems,
                        trade_from=trade_from, coarse_exits=coarse_exits)


# R-06: un backtest a la vez (CPU y memoria acotadas en un VPS de 2 núcleos); el siguiente espera su turno
BACKTEST_SLOT = asyncio.Semaphore(1)


def _simulate(request: BacktestRequest, data: BacktestData, start: datetime, end: datetime, warnings: list) -> dict:
    """Parte de CPU del backtest (estrategia, simulación continua, métricas). Sin I/O: corre en un hilo (R-06)."""
    df, minute_df = data.df, data.minute_df
    strategy = load_strategy(request)
    if request.macro_trend_filter:
        strategy.macro_df = data.macro_df   # None si no hay H4: con el filtro activo no se opera
    if strategy.btc_filter_applies():
        strategy.btc_macro_df = data.btc_macro_df   # None si no hay H4 de BTC: no se opera

    strategy.slippage_pct = float(request.slippage_pct)
    if request.slippage_pct <= 0:
        warnings.append("Aviso: slippage en 0%: entradas y salidas al precio exacto (optimista frente a órdenes reales).")

    # Simulación CONTINUA de todo el rango (sin descartar datos)
    engine = BacktestEngine(
        strategy=strategy, df=df,
        initial_balance=request.initial_balance,
        risk_per_trade_pct=request.risk_per_trade_pct,
        minute_df=minute_df,
        trade_from=max(start, data.trade_from) if data.trade_from else start,   # p166: moneda nueva
        funding=data.funding,
    )
    result = engine.run()
    if result.get('minute_fallback_bars'):
        warnings.append(f"Aviso: {result['minute_fallback_bars']} vela(s) de {request.symbol} con minutos de 1m "
                        f"faltantes: evaluadas con vela completa y SL primero (pesimista).")
    if result.get('closed_at_end'):
        warnings.append("Aviso: 1 posición seguía abierta al final del rango: se muestra valorada al último cierre "
                        "(motivo end_of_data) y NO cuenta en las métricas (D-35).")
    result['metrics']['r_stats'] = r_stats(result['trades'], request.risk_per_trade_pct)   # p209 (D-136)
    result['aggregate_metrics'] = result['metrics']
    result['n_windows'] = request.n_windows if request.walk_forward else 1
    result['window_results'] = (window_stats(result['trades'], start, end, request.n_windows, request.initial_balance)
                                if request.walk_forward else [])
    quality = data_quality_issues(float(request.slippage_pct), float(request.commission_pct),
                                  data.funding is not None, data.data_problems, data.coarse_exits)
    verdict = evaluate_for_paper(result['metrics'], quality)
    result.update(passed=verdict['passed'], pass_reasons=verdict['reasons'], quality_ok=verdict['quality_ok'],
                  quality_reasons=verdict['quality_reasons'], ready_for_paper=verdict['ready_for_paper'])
    if request.monthly_breakdown:
        result['monthly_breakdown'] = build_monthly_breakdown(result['trades'], request.initial_balance, start, end)
    return result


@router.post("/backtest/run")
async def run_backtest(request: BacktestRequest):
    """Backtest continuo de todo el rango, con calentamiento, régimen, slippage y comisiones."""
    warnings = []
    coverage = {}
    try:
        start, end = parse_range(request.start_date, request.end_date)
        pool = await get_pool()
        try:
            data = await load_backtest_data(pool, request.symbol, request.interval, start, end,
                                            macro=request.macro_trend_filter, data_broker=request.data_broker,
                                            btc_macro=request.btc_trend_filter)
        finally:
            await pool.close()
        warnings.extend(data.warnings)
        coverage.update(data.coverage)

        # R-06: la simulación (CPU) corre en un hilo y de a una; el event loop sigue atendiendo ticks, circuit breaker y
        # conciliación mientras tanto (producción 13-nov: congelaba 1,64 s; en hilo 0,01 s)
        async with BACKTEST_SLOT:
            result = await asyncio.to_thread(_simulate, request, data, start, end, warnings)

        return {"status": "ok", "result": result, "warnings": warnings, "data_coverage": coverage}

    except ValueError as e:
        raise HTTPException(status_code=400, detail=str(e))
    except Exception as e:
        logger.error(f"Backtest error: {e}")
        raise HTTPException(status_code=500, detail=str(e))


class ValidateStrategyRequest(BaseModel):
    run_backtest: bool = False
    code: str
    type: str = "python"
    config: Optional[dict] = None   # config propia de la estrategia (strategy_config)
    matrix: list[str] = ["BTCUSDT:60", "BTCUSDT:240", "ETHUSDT:60"]  # "símbolo:intervalo"
    days: int = 90

@router.post("/strategies/validate")
async def validate_strategy_code(req: ValidateStrategyRequest):
    """Smoke test: valida sintaxis y ejecuta un backtest REAL de los últimos `days` días."""
    if req.type == "json":
        try:
            import json
            json.loads(req.code)
            return {"status": "ok", "message": "JSON válido"}
        except Exception as e:
            raise HTTPException(status_code=400, detail=f"JSON inválido: {str(e)}")

    import ast
    try:
        ast.parse(req.code)
    except SyntaxError as e:
        raise HTTPException(status_code=400, detail=f"Error de sintaxis Python: {e.msg} (línea {e.lineno})")

    if req.run_backtest:
        # p84 (R-21): no se guarda una estrategia que mira el futuro (el backtest mostraría operaciones falsas)
        from backtesting import lookahead
        pool = await get_pool()   # ya es el pool de backtests (no recibe parámetros)
        try:
            reason = await lookahead.guard_code(pool, BACKTEST_SLOT, req.code, req.config, req.matrix)
        finally:
            await pool.close()
        if reason:
            raise HTTPException(status_code=400, detail=reason[:1].upper() + reason[1:])
        end = datetime.now(timezone.utc).date() - timedelta(days=1)   # último día completo
        start = end - timedelta(days=req.days - 1)
        tried, errors = [], []
        for combo in req.matrix:
            symbol, _, interval = combo.partition(':')
            smoke = BacktestRequest(
                strategy='smoke-test', strategy_code=req.code, strategy_config=req.config or {},
                symbol=symbol, interval=interval,
                start_date=start.isoformat(), end_date=end.isoformat(),
                walk_forward=False, monthly_breakdown=False,
            )
            try:
                out = await run_backtest(smoke)
            except HTTPException as e:
                errors.append(f"{symbol} {interval}: {e.detail}")
                continue
            trades = int(out['result']['metrics']['total_trades'])
            tried.append(f"{symbol} {interval}={trades}")
            if trades > 0:  # basta una combinación con operaciones
                return {
                    "status": "ok",
                    "message": f"Smoke Test: {trades} operaciones en {symbol} {interval} ({start} → {end})",
                    "trades": trades,
                    "warnings": out.get('warnings', []),
                }
        if not tried:
            raise HTTPException(status_code=400, detail="Error en Smoke Test: " + " | ".join(errors))
        return {
            "status": "ok",
            "message": f"Sin operaciones en ninguna combinación ({', '.join(tried)}; {start} → {end})",
            "trades": 0,
            "warnings": errors,
        }

    return {"status": "ok", "message": "Sintaxis Python válida"}


@router.post("/strategies/lookahead-audit")
async def strategies_lookahead_audit():
    """Revisión diaria (p84): ¿alguna config activa de Paper o estrategia mira el futuro? Solo lectura."""
    from backtesting import lookahead
    pool = await get_pool()   # ya es el pool de backtests (no recibe parámetros)
    try:
        out = await lookahead.audit(pool, BACKTEST_SLOT)
    finally:
        await pool.close()
    return {"status": "ok", **out}
