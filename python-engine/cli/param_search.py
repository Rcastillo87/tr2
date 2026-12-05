"""
Búsqueda de configuraciones con validación fuera de muestra (anti-sobreajuste).

Para cada estrategia × intervalo × símbolo prueba combinaciones de SL/TP, break-even, trailing, filtros y duración
con el MOTOR REAL y los MISMOS datos que un backtest de la pantalla (api.v1.backtest.load_backtest_data: fuente,
calentamiento, velas de 1m, tendencia macro H4) y el MISMO periodo que la pantalla ("24 meses" = 24 meses
calendario completos hasta el último mes cerrado). Módulo Estrategias (--run-id, v4, D-38 1A): tres tramos
  · ELEGIR (primer 60 %): el único que se usa para elegir configuraciones.
  · VALIDACIÓN (siguiente 20 %): nunca elige; una configuración se acepta solo si también gana aquí.
  · PRUEBA FINAL (último 20 %): ni elige ni acepta; solo se informa (el número honesto: con cientos de combinaciones
    alguna pasa la validación por suerte, y la prueba final no participó en nada).
Modos de consola: dos tramos de siempre (EN MUESTRA 2/3 · FUERA DE MUESTRA 1/3).
"ROBUSTA" = gana en muestra en la mayoría de los símbolos Y también fuera de muestra.
"VALIDADA" = robusta que además gana en monedas que la búsqueda nunca vio.

Modos (desde python-engine/):
  venv/bin/python cli/param_search.py                       # consola: 5 estrategias · 15m/H1/H4 · BTC ETH SOL LINK
  venv/bin/python cli/param_search.py --strategies "VWAP Reversión" --intervals 60,120 --samples 40
  venv/bin/python cli/param_search.py --validar /tmp/x_robustas.json --symbols otros
  venv/bin/python cli/param_search.py --run-id N            # búsqueda del módulo Estrategias (tabla param_search_runs)
El modo --run-id corre en 1 proceso con prioridad mínima, escribe progreso/latido en la fila y respeta la cancelación.
Resultados v3 (--run-id): una configuración GANA en una moneda si tiene ≥ MIN_TRADES operaciones y gana en muestra Y fuera
de muestra (enfoque win rate: además PF ≥ 1,2). Modo por moneda: cada moneda con su propio ranking. Modo por temporalidad:
se acepta si gana en ≥ 3/4 de las monedas, con métricas de TODAS (ninguna se descarta después de ver el resultado).
"""
import argparse
import asyncio
import csv
import hashlib
import json
import math
import os
import random
import resource
import sys
import time
import traceback
import zlib
from datetime import date, datetime, timedelta, timezone
from pathlib import Path

sys.path.insert(0, os.getcwd())

import numpy as np  # noqa: E402
import pandas as pd  # noqa: E402
from dotenv import load_dotenv  # noqa: E402

load_dotenv(Path.cwd() / '.env')

from api.v1.backtest import (  # noqa: E402
    BacktestData, BacktestRequest, build_monthly_breakdown, load_backtest_data, load_strategy, parse_range,
)
from backtesting.engine import BacktestEngine  # noqa: E402
from backtesting.metrics import counted_trades  # noqa: E402

INITIAL = 10000.0
RISK_PCT = 1.0
COSTS = dict(commission_pct=0.055, slippage_pct=0.05)  # costos honestos, los mismos de la UI
# Lo que la pantalla de Backtesting envía siempre además del espacio de búsqueda. Desde F-01 la protección por
# volatilidad NO se envía (no está en el formulario): manda el JSON de la estrategia, igual que en la pantalla.
UI_FIXED: dict = {}
ALLOWED_INTERVALS = ('15', '60', '120', '240', 'D')
MAX_VALIDATE = 5          # robustas que se validan en otras monedas (las de mayor retorno)
MIN_TRADES = 30           # operaciones mínimas (24 meses) para que una moneda cuente como sobreviviente
NEAR_MAX = 5              # si nada sobrevive: cuántas "más cercanas" se muestran
HEARTBEAT_EVERY = 3.0     # segundos entre escrituras de progreso / lectura de cancelación

# Espacio de búsqueda (todos son campos de la UI de Backtesting). Modos de consola: SLTP/TRAILING de siempre.
SLTP = [(1.0, 2.0), (1.5, 3.0), (2.0, 4.0), (1.5, 4.5), (2.5, 5.0), (3.0, 6.0)]
TRAILING = [None, ('atr', 2.0), ('atr', 3.0), ('fixed', 1.5)]
# Módulo Estrategias (v3): el enfoque elegido decide dónde se busca (y cómo se ordena: lo hace Laravel).
#   gain: objetivos amplios y trailing (dejar correr) · wr: objetivos cercanos y break-even temprano (cerrar seguido)
#   cons: objetivos medios con filtros de régimen/macro/volumen más frecuentes (evitar meses malos)
FOCUSES = ('gain', 'wr', 'cons')          # espacios de los modos de consola (SPACES) y búsquedas de antes
RUN_FOCUSES = ('all',) + FOCUSES          # p140: 'all' = unificada (las búsquedas nuevas)
SPACES = {
    'gain': dict(sltp=[(1.5, 3.0), (2.0, 4.0), (1.5, 4.5), (2.5, 5.0), (3.0, 6.0), (2.0, 6.0)],
                 trailing=[None, ('atr', 2.0), ('atr', 3.0), ('fixed', 1.5), ('fixed', 2.5)],
                 be=(99.0, 0.5), duration=(0, 48, 96), filters=0.4),
    'wr':   dict(sltp=[(1.5, 1.0), (2.0, 1.5), (2.0, 2.0), (2.5, 1.5), (3.0, 2.0), (1.5, 2.0)],
                 trailing=[None, None, ('fixed', 1.0)],
                 be=(0.4, 0.6, 99.0), duration=(0, 24, 48), filters=0.5),
    'cons': dict(sltp=[(1.0, 2.0), (1.5, 3.0), (2.0, 4.0), (1.5, 2.5), (2.0, 3.0)],
                 trailing=[None, ('atr', 2.0), ('fixed', 1.5)],
                 be=(0.5, 99.0), duration=(24, 48), filters=0.65),
}
VOLUME_MULTS = (0.8, 1.0, 1.2, 1.5)   # filtro de volumen: el mejor nivel cambia por moneda (auditoría de filtros)
ALL_REGIMES = frozenset({'TRENDING', 'RANGING', 'VOLATILE'})
CHOOSE_SHARE, ACCEPT_SHARE = 0.6, 0.2   # tres tramos (D-38 1A): 60 % elegir · 20 % validar · 20 % prueba final
WR_MIN_PF = 1.2           # enfoque win rate: además profit factor ≥ 1,2 (ganar seguido sin perder plata)
MIN_TOTAL_RETURN_PCT = 5.0   # D-58 = ParamSearchService::MIN_TOTAL_RETURN_PCT: sin +5 % en 24 meses no se guarda (p136)
INTERVAL_MODE_SHARE = 0.75  # modo por temporalidad: debe ganar en ≥ 3/4 de las monedas
BASE_KEYS = ('sl_pct', 'tp_pct', 'be_pct', 'trailing_mode', 'trailing_atr_mult', 'trailing_distance_pct',
             'trailing_activation_buffer_pct', 'regime_filter', 'macro_trend_filter', 'volume_filter',
             'volume_filter_period', 'volume_filter_mult', 'max_duration', 'max_duration_profit', 'close_on_opposite',
             'regime_adx_trending', 'regime_adx_ranging', 'regime_ambiguous_as', 'btc_trend_filter')

# D-45 (p93): SL/TP automáticos en la búsqueda. 'fixed' = como siempre (mismo sorteo); 'auto' = todas automáticas;
# 'both' = una de cada dos automática (las fijas salen del mismo sorteo de siempre). Topes del SL: los de auto_levels.
SLTP_CHOICES = ('fixed', 'auto', 'both')
AUTO_KEYS = ('sl_level_mode', 'tp_level_mode', 'sl_atr_mult', 'sl_min_pct', 'sl_max_pct', 'be_r_mult', 'tp_r_mult', 'tp_atr_mult')
NO_BE_R = 20.0            # break-even a 20 veces el SL = nunca (equivale al «sin BE» de 99 % del modo fijo)
AUTO_SPACES = {
    'gain': dict(sl_k=(1.5, 2.0, 2.5, 3.0), tp=(('r', 2.0), ('r', 3.0), ('atr', 4.0), ('atr', 6.0), ('fixed', None)),
                 be_r=(NO_BE_R, 1.0)),
    'wr':   dict(sl_k=(1.5, 2.0, 2.5, 3.0), tp=(('r', 1.0), ('r', 1.5), ('atr', 2.0), ('atr', 3.0)),
                 be_r=(0.5, 1.0, NO_BE_R)),
    'cons': dict(sl_k=(1.5, 2.0, 2.5), tp=(('r', 1.5), ('r', 2.0), ('atr', 3.0), ('fixed', None)),
                 be_r=(1.0, NO_BE_R)),
}

DATA: dict = {}           # (símbolo, intervalo) -> BacktestData | None
SIGNAL_CACHE: dict = {}


class Cancelled(Exception):
    pass


def regime_useful(code: str) -> bool:
    """
    El filtro de régimen solo bloquea si la estrategia limita sus regímenes (allowed_regimes). Con los 3 permitidos y
    ambiguo = lateral no cambia ninguna operación (auditoría de filtros): probarlo es gastar la mitad de la búsqueda.
    """
    from backtesting.strategies.loader import _compile_strategy_class
    try:
        return frozenset(_compile_strategy_class(code).allowed_regimes) != ALL_REGIMES
    except Exception:
        return True   # si no compila aquí, fallará igual en evaluate(); no se decide nada


def strategy_regimes(code: str) -> list:
    """p140: regímenes que permite la estrategia (orden fijo), para «quitando uno» de la etapa 3c."""
    from backtesting.strategies.loader import _compile_strategy_class
    try:
        allowed = set(_compile_strategy_class(code).allowed_regimes)
    except Exception:
        return []
    return [r for r in ('TRENDING', 'RANGING', 'VOLATILE') if r in allowed]


def with_auto_levels(cfg: dict, rng: random.Random, focus: str | None) -> dict:
    """D-45: la misma configuración con SL automático y un TP de AUTO_SPACES (sl_pct / tp_pct / be_pct quedan de
    respaldo, como en el formulario)."""
    sp = AUTO_SPACES.get(focus or 'gain', AUTO_SPACES['gain'])
    tp_level_mode, mult = rng.choice(sp['tp'])
    out = dict(cfg, sl_level_mode='atr', sl_atr_mult=rng.choice(sp['sl_k']), sl_min_pct=0.8, sl_max_pct=5.0,
               be_r_mult=rng.choice(sp['be_r']), tp_level_mode=tp_level_mode)
    if tp_level_mode == 'r':
        out['tp_r_mult'] = mult
    elif tp_level_mode == 'atr':
        out['tp_atr_mult'] = mult
    return out


def sample_configs(n: int, seed: int, focus: str | None = None, regime: bool = True, sltp: str = 'fixed') -> list[dict]:
    """
    n configuraciones distintas. focus=None: espacio de los modos de consola; 'gain'|'wr'|'cons': SPACES.
    regime=False: la estrategia no limita regímenes -> filtro de régimen siempre apagado (no tendría efecto).
    En los enfoques se prueba además el nivel del filtro de volumen (VOLUME_MULTS).
    """
    rng = random.Random(seed)
    auto_rng = random.Random(seed * 7919 + 1)   # sorteo aparte: las fijas salen idénticas a las de siempre
    sp = SPACES.get(focus) if focus else None
    seen, out = set(), []
    while len(out) < n and len(seen) < 5000:
        sl, tp = rng.choice(sp['sltp'] if sp else SLTP)
        tr = rng.choice(sp['trailing'] if sp else TRAILING)
        if sp:   # break-even: 99 = sin BE; si no, fracción del TP
            be = rng.choice(sp['be'])
            be_pct = 99.0 if be >= 99 else round(tp * be, 2)
        else:
            be_pct = rng.choice([99.0, round(tp * 0.5, 2)])
        f = sp['filters'] if sp else None
        buffer = rng.choice([0.5, 1.0]) if tr else 0.0      # mismo orden de sorteo que antes (consola reproducible)
        regime_on = (rng.random() < (f if sp else 0.5)) and regime
        macro_on = rng.random() < (f if sp else 0.5)
        volume_on = rng.random() < (f * 0.8 if sp else 0.4)
        # nivel de volumen solo si el filtro está encendido (apagado, el nivel no cambia nada: evita duplicados)
        volume_mult = rng.choice(VOLUME_MULTS) if sp and volume_on else 1.2
        cfg = dict(sl_pct=sl, tp_pct=tp,
                   be_pct=be_pct,
                   trailing_mode=tr[0] if tr else None,
                   trailing_atr_mult=tr[1] if tr and tr[0] == 'atr' else 2.0,
                   trailing_distance_pct=tr[1] if tr and tr[0] == 'fixed' else 1.0,
                   trailing_activation_buffer_pct=buffer,
                   regime_filter=regime_on, macro_trend_filter=macro_on,
                   volume_filter=volume_on, volume_filter_period=20, volume_filter_mult=volume_mult,
                   max_duration=rng.choice(sp['duration'] if sp else [0, 24, 48]), max_duration_profit=False,
                   close_on_opposite=rng.random() < 0.3,
                   regime_adx_trending=25.0, regime_adx_ranging=20.0, regime_ambiguous_as='RANGING',
                   # tendencia de BTC (altcoins): solo en los enfoques y al final del sorteo (consola reproducible)
                   btc_trend_filter=bool(sp) and rng.random() < f * 0.5)
        if sltp == 'auto' or (sltp == 'both' and len(out) % 2 == 1):
            cfg = with_auto_levels(cfg, auto_rng, focus)
        key = json.dumps(cfg, sort_keys=True)
        if key not in seen:
            seen.add(key)
            out.append(cfg)
    return out


def ui_period(months: int, today: date | None = None) -> tuple[datetime, datetime]:
    """
    El MISMO periodo que BacktestingController::executeAjax: termina el último día del mes anterior y empieza el
    día 1 de (months - 1) meses antes. Devuelve [inicio, fin) en UTC vía parse_range (igual que /backtest/run).
    """
    today = today or datetime.now(timezone.utc).date()
    end_d = today.replace(day=1) - timedelta(days=1)
    m = end_d.year * 12 + (end_d.month - 1) - (months - 1)
    start_d = date(m // 12, m % 12 + 1, 1)
    return parse_range(start_d.isoformat(), end_d.isoformat())


def dsn() -> str:
    return (f"postgresql://{os.getenv('DB_USER')}:{os.getenv('DB_PASSWORD')}@{os.getenv('DB_HOST')}:"
            f"{os.getenv('DB_PORT')}/{os.getenv('DB_NAME')}")


def low_priority():
    """Prioridad mínima de CPU y disco: la búsqueda nunca compite con los ticks de paper/real."""
    try:
        os.nice(19 - os.nice(0))
    except Exception:
        pass
    try:
        import subprocess
        subprocess.run(['ionice', '-c3', '-p', str(os.getpid())], check=False, capture_output=True, timeout=5)
    except Exception:
        pass


# ─────────────────────────────── datos ───────────────────────────────

async def load_data(symbols, intervals, start, end, log=print, close=True):
    """
    Carga con el loader de /backtest/run (macro H4 incluida: la usan las configuraciones con ese filtro).
    close=True cierra los pools al terminar (modos de consola: un asyncio.run por carga).
    """
    from db import close_pools, get_pool
    pool = await get_pool('backtest')
    try:
        await _load(pool, symbols, intervals, start, end, log)
    finally:
        if close:
            await close_pools()


async def _load(pool, symbols, intervals, start, end, log):
    for sym in symbols:
        parts = []
        minute_cache: dict = {}   # velas de 1m de la moneda: una carga y un solo DataFrame para todas las temporalidades
        for iv in intervals:
            try:
                DATA[(sym, iv)] = await load_backtest_data(pool, sym, iv, start, end, macro=True, minute_cache=minute_cache,
                                                           btc_macro=True)
                d = DATA[(sym, iv)]
                parts.append(f"{iv}={len(d.df)}{'' if d.minute_df is not None or iv == '15' else ' (sin 1m)'}")
            except ValueError:
                DATA[(sym, iv)] = None
                parts.append(f"{iv}=sin datos")
        log(f"  {sym}: " + " · ".join(parts))


def drop_data(symbols):
    for key in [k for k in DATA if k[0] in symbols]:
        DATA.pop(key, None)
    for key in [k for k in SIGNAL_CACHE if k[1] in symbols]:
        SIGNAL_CACHE.pop(key, None)


def synthetic_data(symbols, intervals, months):
    rng = np.random.default_rng(3)
    for k, sym in enumerate(symbols):
        n = (months * 30 + 120) * 1440
        vol = np.repeat(rng.choice([0.0004, 0.0009, 0.0018], size=n // 1440 + 1), 1440)[:n]
        close = 100 * (k + 1) * np.exp(np.cumsum(rng.normal(0, 1, n) * vol))
        open_ = np.concatenate([[close[0]], close[:-1]])
        wick = np.abs(rng.normal(0, 1, n)) * vol * close * 0.6
        t = pd.date_range(datetime(2024, 1, 1, tzinfo=timezone.utc), periods=n, freq='1min')
        m = pd.DataFrame({'time': t, 'open': open_, 'high': np.maximum(open_, close) + wick,
                          'low': np.minimum(open_, close) - wick, 'close': close, 'volume': rng.gamma(2.0, 50, n)})

        def rs(iv):
            rule = '1D' if iv == 'D' else f'{iv}min'
            return (m.set_index('time').resample(rule, label='left', closed='left')
                    .agg({'open': 'first', 'high': 'max', 'low': 'min', 'close': 'last', 'volume': 'sum'})
                    .dropna().reset_index())
        start = t[0] + timedelta(days=120)
        h4 = rs('240')
        for iv in intervals:
            DATA[(sym, iv)] = BacktestData(df=rs(iv), macro_df=h4, minute_df=m[m['time'] >= start].reset_index(drop=True),
                                           warnings=[], coverage={})
    return start.to_pydatetime(), t[-1].to_pydatetime()


async def strategies_from_db(names=None, strategy_id=None):
    import asyncpg
    c = await asyncpg.connect(dsn())
    try:
        rows = await c.fetch("SELECT id, name, code, config FROM strategies ORDER BY id")
    finally:
        await c.close()
    out = []
    for r in rows:
        if (names and r['name'] not in names) or (strategy_id is not None and r['id'] != strategy_id):
            continue
        cfg = json.loads(r['config']) if isinstance(r['config'], str) else (r['config'] or {})
        out.append((r['name'], r['code'], cfg))
    return out


async def other_symbols(exclude: set) -> list[str]:
    import asyncpg
    c = await asyncpg.connect(dsn())
    try:
        rows = await c.fetch("SELECT DISTINCT symbol FROM collector_configs WHERE broker = 'bybit' AND active ORDER BY symbol")
    finally:
        await c.close()
    return [r['symbol'] for r in rows if r['symbol'] not in exclude]


# ─────────────────────────────── evaluación ───────────────────────────────

def naive_utc(x) -> pd.Timestamp:
    ts = pd.Timestamp(x)
    return ts.tz_convert(None) if ts.tzinfo is not None else ts


def pf(gp, gl):
    return round(gp / gl, 3) if gl > 0 else (99.0 if gp > 0 else 0.0)


def finite(x, nd=4):
    try:
        x = float(x)
    except (TypeError, ValueError):
        return None
    return round(x, nd) if math.isfinite(x) else None


def month_keys(start, end) -> list[str]:
    """Meses calendario del rango [start, end): los mismos que build_monthly_breakdown (incluye meses sin operaciones)."""
    return [str(p) for p in pd.period_range(naive_utc(start), naive_utc(end) - timedelta(seconds=1), freq='M')]


def segment_stats(trades, lo, hi, last=False):
    """
    Tramo [lo, hi) sin contaminación entre tramos (N-03):
    - un trade cuenta solo si ABRE y CIERRA dentro del tramo; el que abre antes del corte y cierra después no cuenta
      en ninguno de los dos (se informa en 'cross' del tramo donde abrió). En el último tramo (last=True) no hay corte
      posterior: cuentan todos los que abren en él, salvo la posición abierta al final ('end_of_data': D-35, no cuenta).
    - el PnL de cada trade se lleva al capital inicial (pnl_pct × INITIAL): la simulación es continua y, sin esto, el
      tramo posterior heredaba el tamaño del saldo ganado o perdido en el anterior.
    """
    pnl, cross = [], 0
    for t in counted_trades(trades):
        if not lo <= naive_utc(t['entry_time']) < hi:
            continue
        if not last and naive_utc(t['exit_time']) >= hi:
            cross += 1
            continue
        pnl.append(float(t['pnl_pct']) / 100 * INITIAL)
    gp = sum(p for p in pnl if p > 0)
    gl = -sum(p for p in pnl if p <= 0)
    eq = np.cumsum([0.0] + pnl) + INITIAL
    peak = np.maximum.accumulate(eq)
    dd = float(((peak - eq) / peak).max() * 100) if len(eq) else 0.0
    return dict(n=len(pnl), gp=float(gp), gl=float(gl), pnl=float(sum(pnl)), dd=float(dd), cross=cross,
                wins=sum(1 for p in pnl if p > 0))


def evaluate(name, code, scfg, sym, iv, configs, start, split, end, tick=None):
    """
    Dos tramos (modos de consola): por configuración, (i, en muestra, fuera de muestra, métricas del periodo completo
    tal como las calcula /backtest/run, las de las estrellas).
    """
    out = evaluate_segments(name, code, scfg, sym, iv, configs, start, [split], end, tick=tick)
    return None if out is None else [(i, segs[0], segs[1], full) for i, segs, full in out]


def segment_cuts(start, end) -> list:
    """Cortes de los tres tramos del módulo Estrategias: 60 % elegir · 20 % validar · 20 % prueba final (D-38 1A)."""
    lo, hi = naive_utc(start), naive_utc(end)
    return [lo + (hi - lo) * CHOOSE_SHARE, lo + (hi - lo) * (CHOOSE_SHARE + ACCEPT_SHARE)]


def evaluate_segments(name, code, scfg, sym, iv, configs, start, cuts, end, tick=None):
    """
    Un (estrategia, intervalo, símbolo) con varias configuraciones. Por configuración: (i, tramos, métricas del periodo
    completo). Tramos = [start, cuts[0]), [cuts[0], cuts[1]), … , [cuts[-1], end): ningún trade cuenta en dos tramos
    (segment_stats). Las señales se calculan una vez por combinación de filtros que las afectan (volumen, macro).
    """
    data = DATA.get((sym, iv))
    if data is None:
        return None
    edges = [naive_utc(start), *cuts, end]
    out = []
    for i, cfg in enumerate(configs):
        req = BacktestRequest(strategy=name, strategy_code=code, strategy_config=scfg, symbol=sym, interval=iv,
                              initial_balance=INITIAL, risk_per_trade_pct=RISK_PCT, **COSTS, **UI_FIXED, **cfg)
        s = load_strategy(req)
        s.slippage_pct = COSTS['slippage_pct']
        if cfg['macro_trend_filter']:
            s.macro_df = data.macro_df
        if s.btc_filter_applies():
            s.btc_macro_df = data.btc_macro_df
        key = (name, sym, iv, cfg['macro_trend_filter'], cfg['volume_filter'],
               (cfg['volume_filter_period'], cfg['volume_filter_mult']) if cfg['volume_filter'] else None,
               s.btc_filter_applies())
        if key not in SIGNAL_CACHE:
            SIGNAL_CACHE[key] = s.compute_signals(data.df)
        cached = SIGNAL_CACHE[key]
        s.compute_signals = lambda _df, c=cached: c.copy()   # mismas señales: solo cambian SL/TP/gestión
        res = BacktestEngine(strategy=s, df=data.df, initial_balance=INITIAL, risk_per_trade_pct=RISK_PCT,
                             minute_df=data.minute_df, trade_from=start, funding=data.funding).run()
        trades, m = res['trades'], res['metrics']
        by_month = {x['month']: x['total_pnl_pct'] for x in build_monthly_breakdown(trades, INITIAL, start, end)}
        full = dict(n=int(m['total_trades']), wins=int(m['winning_trades']), wr=finite(m['win_rate'], 2),
                    sharpe=finite(m['sharpe_ratio'], 2), pf=finite(m['profit_factor'], 2),
                    ret=finite(m['total_return_pct'], 2), dd=finite(m['max_drawdown_pct'], 2),
                    # p141 (D-2): caída con la operación abierta (flotante); la de cierres sola la subestima
                    ddf=finite(m.get('max_drawdown_floating_pct', m['max_drawdown_pct']), 2),
                    gp=finite(m.get('gross_profit', 0.0)), gl=finite(m.get('gross_loss', 0.0)),
                    m=[finite(by_month.get(k, 0.0)) for k in month_keys(start, end)], m1=data.minute_df is not None)
        segs = [segment_stats(trades, a, b, last=(k == len(edges) - 2)) for k, (a, b) in enumerate(zip(edges, edges[1:]))]
        out.append((i, segs, full))
        if tick:
            tick(f"{sym} · {iv}")
    return out


def aggregate(by_sym: dict, symbols: list) -> dict | None:
    """Tramos en/fuera de muestra sumados sobre los símbolos de búsqueda + criterios candidata/robusta."""
    if len(by_sym) < len(symbols):
        return None
    need = math.ceil(len(symbols) * 0.75)
    agg = {}
    for part, k in (('is', 0), ('oos', 1)):
        st = [v[k] for v in by_sym.values()]
        agg[part] = dict(n=sum(x['n'] for x in st), pf=pf(sum(x['gp'] for x in st), sum(x['gl'] for x in st)),
                         ret=round(sum(x['pnl'] for x in st) / (INITIAL * len(st)) * 100, 2),
                         pos=int(sum(x['pnl'] > 0 for x in st)), dd=round(max(x['dd'] for x in st), 1))
    cand = (agg['is']['pf'] >= 1.15 and agg['is']['pos'] >= need and agg['is']['n'] >= 15 * len(symbols)
            and agg['is']['dd'] <= 25)
    robust = cand and agg['oos']['pf'] >= 1.1 and agg['oos']['pos'] >= need and agg['oos']['n'] >= 6 * len(symbols)
    return dict(**agg, candidata=bool(cand), robusta=bool(robust))


def totals(symbols_full: dict) -> tuple[float, float]:
    """Retorno total y consistencia como la pantalla: suma mensual de todas las monedas; % de meses > 0."""
    months = None
    for f in symbols_full.values():
        arr = np.array([x or 0.0 for x in f['m']], dtype=float)
        months = arr if months is None else months + arr
    if months is None or not len(months):
        return 0.0, 0.0
    return round(float(months.sum()), 2), round(float((months > 0).sum() / len(months) * 100), 1)


# ─────────────────────────────── modo --run-id (módulo Estrategias) ───────────────────────────────

class RunReporter:
    """Progreso, latido y cancelación sobre la fila de param_search_runs (escrituras limitadas a 1 cada 3 s)."""

    def __init__(self, conn, run_id: int, loop):
        self.conn, self.run_id, self.loop = conn, run_id, loop
        self.done = self.total = 0
        self.phase, self.note = None, None
        self._last = 0.0

    def q(self, sql, *args):
        return self.loop.run_until_complete(self.conn.fetchrow(sql, *args))

    def set(self, force=False, **cols):
        for k, v in cols.items():
            setattr(self, k, v)
        now = time.time()
        if not force and now - self._last < HEARTBEAT_EVERY:
            return
        self._last = now
        row = self.q("""UPDATE param_search_runs SET phase = $2, progress_done = $3, progress_total = $4,
                        progress_note = $5, heartbeat_at = now(), updated_at = now()
                        WHERE id = $1 RETURNING cancel_requested""",
                     self.run_id, self.phase, self.done, self.total, self.note)
        if row is None or row['cancel_requested']:
            raise Cancelled()

    def tick(self, note):
        self.set(done=self.done + 1, note=note)


def seg_view(st: dict) -> dict:
    """Tramo (en / fuera de muestra) de una moneda: operaciones, PF, retorno % sobre el capital inicial."""
    return dict(n=st['n'], pf=pf(st['gp'], st['gl']), ret=round(st['pnl'] / INITIAL * 100, 2), pos=int(st['pnl'] > 0),
                cross=st.get('cross', 0))


def seg_sum(parts: list) -> dict:
    """Tramo sumado de varias monedas: PF global por gp/gl, retorno promedio por moneda."""
    gp, gl = sum(x['gp'] for x in parts), sum(x['gl'] for x in parts)
    return dict(n=sum(x['n'] for x in parts), pf=pf(gp, gl),
                ret=round(sum(x['pnl'] for x in parts) / (INITIAL * max(1, len(parts))) * 100, 2),
                pos=int(sum(x['pnl'] > 0 for x in parts)), cross=sum(x.get('cross', 0) for x in parts))


def accept(is_: dict, oos: dict, full: dict, focus: str) -> str | None:
    """
    None si la configuración GANA en esa moneda; si no, el motivo. Gana = mínimo de operaciones, ganancia en el tramo
    donde se elige Y en el de validación (que nunca elige); enfoque win rate: además PF ≥ 1,2. La prueba final (v4) no
    participa: solo se informa.
    """
    if full['n'] < MIN_TRADES:
        return f"solo {full['n']} operaciones (< {MIN_TRADES})"
    if is_['pnl'] <= 0:
        return f"pierde en los primeros meses ({seg_view(is_)['ret']:+.1f}%)"
    if oos['pnl'] <= 0:
        return f"gana al principio ({seg_view(is_)['ret']:+.1f}%) pero pierde en la validación ({seg_view(oos)['ret']:+.1f}%)"
    if focus == 'wr' and (full['pf'] or 0) < WR_MIN_PF:
        return f"profit factor {full['pf']} (< {WR_MIN_PF})"
    return None


def keep_min_return(rows: list) -> tuple[list, int]:
    """
    p136 (dueño 02-dic: «si no cumple el filtro principal, no lo guardes»): solo se guardan las filas con +5 % o más en
    24 meses (D-58), el mismo filtro con que la pantalla las muestra. Devuelve (las que quedan, cuántas ganaron en los
    dos tramos pero no llegaron): ese número alimenta el motivo «N ganan en los dos tramos, pero ninguna llega a +5 %».
    """
    kept = [r for r in rows if float(r.get('ret_total') or 0) >= MIN_TOTAL_RETURN_PCT]
    return kept, len(rows) - len(kept)


def closeness(is_: dict, oos: dict) -> float:
    """Para "las que más se acercaron": el peor de los dos tramos (cuanto más alto, más cerca de ganar en ambos)."""
    return min(seg_view(is_)['ret'], seg_view(oos)['ret'])


def parts(v: tuple) -> tuple:
    """(elegir, validar, completo, prueba final | None): v3 guardaba 3 elementos, v4 agrega la prueba final."""
    return (v[0], v[1], v[2], v[3] if len(v) > 3 else None)


def row_cfg(config: dict) -> dict:
    """Lo que se guarda de una configuración en los resultados: BASE_KEYS y, si es automática (D-45), sus claves."""
    out = {**{k: config[k] for k in BASE_KEYS}, **{k: config[k] for k in AUTO_KEYS if k in config}}
    if float(config.get('tp1_close_pct', 100) or 100) < 100:   # D-73 (p132): cierre en el TP de la búsqueda por etapas
        out['tp1_close_pct'] = config['tp1_close_pct']
        if config.get('trailing_after_tp1'):                  # p140: trailing solo para el resto
            out['trailing_after_tp1'] = True
    if config.get('allowed_regimes') is not None:             # p140 (3c): régimen quitando uno de los permitidos
        out['allowed_regimes'] = list(config['allowed_regimes'])
    return out


def symbol_mode_rows(per_cfg: dict, configs: dict, focus: str, symbols: list) -> tuple[list, dict]:
    """Modo por moneda: cada moneda por separado. Una fila por (configuración, moneda) que gana; casi-ganadoras por moneda."""
    rows, near = [], {s: [] for s in symbols}
    for (iv, i), by_sym in per_cfg.items():
        cfg = row_cfg(configs[iv][i])
        for sym, v in by_sym.items():
            is_, oos, full, test = parts(v)
            why = accept(is_, oos, full, focus)
            base = dict(interval=iv, cfg=cfg, symbol=sym, symbols={sym: dict(role='win' if why is None else 'lose', why=why, **full)},
                        **{'is': seg_view(is_), 'oos': seg_view(oos)})
            if test is not None:   # prueba final: solo informa (no cambia why)
                base['test'] = seg_view(test)
            if why is None:
                r = dict(id=f"{sym}-{iv}-{i}", survivors=[sym], discarded=[], oos_ok=True, **base)
                r['ret_total'], r['consist'] = totals({sym: full})
                rows.append(r)
            else:
                near[sym].append(dict(id=f"{sym}-{iv}-{i}", why=why, score=closeness(is_, oos), n=full['n'], **base))
    near = {s: sorted(v, key=lambda r: -r['score'])[:3] for s, v in near.items()}
    return rows, near


def interval_mode_rows(per_cfg: dict, configs: dict, focus: str, symbols: list) -> tuple[list, list, int]:
    """
    Modo por temporalidad: la configuración se acepta si gana (accept) en ≥ 3/4 de las monedas. Ninguna moneda se descarta
    después de ver el resultado: las métricas (tramos y totales) son de TODAS las monedas probadas.
    """
    need = max(1, math.ceil(len(symbols) * INTERVAL_MODE_SHARE))
    rows, near = [], []
    for (iv, i), by_sym in per_cfg.items():
        if len(by_sym) < len(symbols):   # sin datos en alguna moneda: no se puede juzgar
            continue
        cfg = row_cfg(configs[iv][i])
        pv = {s: parts(v) for s, v in by_sym.items()}
        why = {s: accept(is_, oos, full, focus) for s, (is_, oos, full, _) in pv.items()}
        wins = sorted(s for s, w in why.items() if w is None)
        r = dict(id=f"{iv}-{i}", interval=iv, cfg=cfg,
                 symbols={s: dict(role='win' if why[s] is None else 'lose', why=why[s], **full) for s, (_, _, full, _) in pv.items()},
                 survivors=wins, discarded=sorted(s for s in by_sym if s not in wins),
                 **{'is': seg_sum([v[0] for v in pv.values()]), 'oos': seg_sum([v[1] for v in pv.values()])})
        if all(v[3] is not None for v in pv.values()):   # prueba final (v4): de TODAS las monedas, solo informa
            r['test'] = seg_sum([v[3] for v in pv.values()])
        r['ret_total'], r['consist'] = totals({s: v[2] for s, v in pv.items()})
        if len(wins) >= need:
            rows.append(dict(r, oos_ok=True))
        else:
            near.append(dict(r, why=f"gana en {len(wins)} de {len(symbols)} monedas (necesita {need})",
                             score=(len(wins), min(r['is']['ret'], r['oos']['ret']))))
    near = sorted(near, key=lambda r: r['score'], reverse=True)[:NEAR_MAX]
    for r in near:
        r['score'] = list(r['score'])
    return rows, near, need


def sltp_id(cfg: dict) -> tuple:
    """Identidad del SL/TP de una configuración (la zona de la etapa 1 sigue a sus descendientes)."""
    return (cfg.get('sl_level_mode'), cfg['sl_pct'], cfg['tp_pct'], cfg.get('sl_atr_mult'), cfg.get('tp_r_mult'))


def staged_plan(units: list, evaluate_stage, stats_fn, focus: str, regime: bool, regimes: list | None = None) -> dict:
    """
    Búsqueda por etapas (p132; ampliada y unificada en p140, cli/staged_search.py) sobre varias unidades a la vez.
    unidad = (intervalo, monedas): por moneda, una por moneda; por temporalidad, una con todas las monedas (se ordena
    con la suma de todas). evaluate_stage(etapa, {unidad: configs}) corre los backtests; stats_fn(unidad, configs) ->
    {clave: «elegir»}. p140: en cada etapa pasan las mejores por ganancia, win rate y consistencia (best_union); el
    enfoque (focus) ya no decide (se conserva el parámetro por las búsquedas en cola de antes). regimes: los regímenes
    que permite la estrategia (para «quitando uno» en 3c). Devuelve las zonas de la etapa 1 por (unidad, SL/TP).
    """
    from cli import staged_search as ss
    zone_by, bases, cands = {}, {}, {u: ss.stage1() for u in units}
    evaluate_stage('1', cands)
    for u in units:
        st = stats_fn(u, cands[u])
        z = ss.zones(cands[u], st, 'gain')   # la de ganancia: «vecinos que ganan» no depende del objetivo
        for c in cands[u]:
            if ss.key(c) in z:
                zone_by[(u, sltp_id(c))] = z[ss.key(c)]
        bases[u] = ss.best_union(cands[u], st, with_zones=True)

    def step(stage, make, keep_bases=False):
        nonlocal bases
        cs = {u: make(bases[u]) for u in units}
        evaluate_stage(stage, cs)
        pool = {u: (bases[u] + cs[u]) if keep_bases else cs[u] for u in units}
        bases = {u: ss.best_union(pool[u], stats_fn(u, pool[u])) for u in units}
        return cs

    step('2a', ss.stage2a)
    step('2b', ss.stage2b, keep_bases=True)
    step('2c', ss.stage2c, keep_bases=True)
    cands = {u: ss.stage3a(bases[u], regime) for u in units}
    evaluate_stage('3a', cands)
    improved = {u: ss.improved_filters(bases[u], cands[u], stats_fn(u, bases[u] + cands[u])) for u in units}
    pool = {u: bases[u] + cands[u] for u in units}
    cands3b = {u: ss.stage3b(bases[u], improved[u]) for u in units}
    evaluate_stage('3b', cands3b)
    pool = {u: pool[u] + cands3b[u] for u in units}
    bases = {u: ss.best_union(pool[u], stats_fn(u, pool[u])) for u in units}
    evaluate_stage('3c', {u: ss.stage3c(bases[u], regimes) for u in units})
    return zone_by


def run_mode(run_id: int, max_minutes: float) -> int:
    import asyncpg
    low_priority()
    t0 = time.time()
    loop = asyncio.new_event_loop()
    conn = loop.run_until_complete(asyncpg.connect(dsn()))
    rep = RunReporter(conn, run_id, loop)

    def finish(status, results=None, error=None):
        rep.q("""UPDATE param_search_runs SET status = $2, results = $3::jsonb, error = $4, finished_at = now(),
                 heartbeat_at = now(), updated_at = now(), progress_done = $5, progress_total = $6, phase = $7,
                 progress_note = $8 WHERE id = $1 RETURNING id""",
              run_id, status, json.dumps(results, ensure_ascii=False) if results is not None else None, error,
              rep.done, rep.total, rep.phase, rep.note)

    row = rep.q("""UPDATE param_search_runs SET status = 'running', pid = $2, started_at = now(), heartbeat_at = now(),
                   updated_at = now() WHERE id = $1 AND status = 'queued' RETURNING *""", run_id, os.getpid())
    if row is None:
        print(f"La búsqueda #{run_id} no existe o ya no está en cola.", file=sys.stderr)
        return 2
    try:
        intervals = [str(x) for x in json.loads(row['intervals'])]
        search = [str(x) for x in json.loads(row['search_symbols'])]
        focus = row['focus'] if row['focus'] in RUN_FOCUSES else 'all'
        sltp = row.get('sltp') if row.get('sltp') in SLTP_CHOICES else 'fixed'   # D-45 (columna de p93)
        mode = row['mode'] if row['mode'] in ('interval', 'symbol') else 'interval'
        bad = [iv for iv in intervals if iv not in ALLOWED_INTERVALS]
        if bad or not intervals or not search:
            raise ValueError(f"Parámetros inválidos (intervalos {intervals}, monedas {search}).")
        strat = loop.run_until_complete(strategies_from_db(strategy_id=row['strategy_id']))
        if not strat:
            raise ValueError("La estrategia ya no existe.")
        name, code, scfg = strat[0]
        start, end = ui_period(int(row['months']))
        split, test_start = segment_cuts(start, end)   # D-38 1A: elegir | validar | prueba final
        start_n, end_n = naive_utc(start), naive_utc(end)
        samples = int(row['samples'])
        # p130: también los parámetros de la estrategia con los que corre (los backtests creados desde aquí los usan)
        rep.q("""UPDATE param_search_runs SET strategy_code_md5 = $2, period_start = $3, split_date = $4,
                 period_end = $5, strategy_config = $6::jsonb WHERE id = $1 RETURNING id""",
              run_id, hashlib.md5((code or '').encode()).hexdigest(), start_n.date(), split.date(), end_n.date(),
              json.dumps(scfg or {}, ensure_ascii=False, default=str))

        deadline = t0 + max_minutes * 60
        use_regime = regime_useful(code)
        regimes = strategy_regimes(code)   # p140: para «quitando uno» (3c)
        # p132: búsqueda por etapas (cli/staged_search.py). Elige solo con «elegir»; la validación no cambia.
        from cli import staged_search as ss
        mk = month_keys(start, end_n)
        split_idx = sum(1 for k in mk if datetime.strptime(k, '%Y-%m') < naive_utc(split))
        store: dict = {}            # (iv, clave) -> {símbolo: (elegir, validar, completo, prueba final)}
        cfg_of: dict = {}           # (iv, clave) -> configuración
        meta: dict = {}             # (iv, clave, símbolo o None) -> {etapa, filtro}
        per_unit = 100              # pruebas aproximadas por moneda y temporalidad (para el progreso)
        rep.set(force=True, phase='busqueda', done=0, total=len(intervals) * len(search) * per_unit,
                note='Etapa 1: SL y TP')

        def tick(note):
            if time.time() > deadline:
                raise TimeoutError(f"superó el tiempo máximo ({max_minutes:.0f} min)")
            rep.tick(note)

        def eval_unit(stage, iv, sym, cfgs):
            todo, seen = [], set()
            for c in cfgs:
                k = ss.key(c)
                meta.setdefault((iv, k, sym if mode == 'symbol' else None), dict(stage=stage, filtro=c.get('_filter')))
                if k not in seen and sym not in store.get((iv, k), {}):
                    seen.add(k)
                    todo.append(c)
            if not todo:
                return
            out = evaluate_segments(name, code, scfg, sym, iv, [ss.clean(c) for c in todo], start, [split, test_start],
                                    end_n, tick=lambda n, st=stage: tick(f"Etapa {st} · {n}"))
            for i, (choose, val, test), full in out or []:
                k = ss.key(todo[i])
                store.setdefault((iv, k), {})[sym] = (choose, val, full, test)
                cfg_of[(iv, k)] = ss.clean(todo[i])

        def stats_fn(unit, cfgs):
            iv, syms = unit
            out = {}
            for c in cfgs:
                d = store.get((iv, ss.key(c)), {})
                ent = [d[s] for s in syms if s in d]
                if ent and len(ent) == len(syms):
                    out[ss.key(c)] = ss.choose_stats(ent, split_idx)
            return out

        zone_by: dict = {}
        if mode == 'symbol':
            # Por moneda: todas las etapas con la moneda cargada (una sola carga por moneda)
            for sym in search:
                rep.set(force=True, note=f"{sym}: cargando velas")
                loop.run_until_complete(load_data([sym], intervals, start, end, log=lambda *_: None, close=False))
                units = [(iv, (sym,)) for iv in intervals if DATA.get((sym, iv)) is not None]
                zone_by.update(staged_plan(
                    units, lambda st, cands: [eval_unit(st, u[0], sym, cs) for u, cs in cands.items()],
                    stats_fn, focus, use_regime, regimes))
                drop_data([sym])
        else:
            # Por temporalidad: cada etapa ordena con la suma de TODAS las monedas -> una pasada por moneda y etapa
            units = [(iv, tuple(search)) for iv in intervals]

            def eval_stage(st, cands):
                for sym in search:
                    rep.set(force=True, note=f"Etapa {st} · {sym}: cargando velas")
                    loop.run_until_complete(load_data([sym], intervals, start, end, log=lambda *_: None, close=False))
                    for u, cs in cands.items():
                        if DATA.get((sym, u[0])) is not None:
                            eval_unit(st, u[0], sym, cs)
                    drop_data([sym])

            zone_by = staged_plan(units, eval_stage, stats_fn, focus, use_regime, regimes)

        configs: dict = {}
        per_cfg: dict = {}
        index: dict = {}
        for (iv, k), by_sym in store.items():
            configs.setdefault(iv, []).append(cfg_of[(iv, k)])
            i = len(configs[iv]) - 1
            index[(iv, k)] = i
            per_cfg[(iv, i)] = by_sym
        need = None
        if mode == 'symbol':
            rows, near = symbol_mode_rows(per_cfg, configs, focus, search)
        else:
            rows, near, need = interval_mode_rows(per_cfg, configs, focus, search)
        passed_both = len(rows)
        rows, below_min = keep_min_return(rows)   # p136: lo que no llega a +5 % en 24 meses no se guarda
        rows.sort(key=lambda r: (-r['ret_total'], -r['consist']))   # Laravel reordena según el enfoque
        key_of = {(iv, i): k for (iv, k), i in index.items()}
        units_by_iv: dict = {}
        for u, _sid in zone_by:
            units_by_iv.setdefault(u[0], set()).add(u)
        for r in rows + (near if isinstance(near, list) else [x for v in near.values() for x in v]):
            iv, i = r['interval'], int(str(r['id']).rsplit('-', 1)[1])
            k = key_of.get((iv, i))
            sym = r.get('symbol') if mode == 'symbol' else None
            m = dict(meta.get((iv, k, sym)) or {})
            unit = (iv, (sym,)) if mode == 'symbol' else (iv, tuple(search))
            z = zone_by.get((unit, sltp_id(configs[iv][i])))
            if z:
                m['zona'] = dict(vecinos=z['neighbors'], ganan=z['winning'])
            r['meta'] = m

        results = dict(version=5, staged=True, strategy=name, focus=focus, sltp=sltp, mode=mode, need=need, months=month_keys(start, end),
                       period=dict(start=f"{start_n:%Y-%m-%d}", split=f"{split:%Y-%m-%d}", test=f"{test_start:%Y-%m-%d}",
                                   end=f"{end_n:%Y-%m-%d}"),
                       shares=dict(choose=CHOOSE_SHARE, accept=ACCEPT_SHARE),
                       intervals=intervals, search_symbols=search, min_trades=MIN_TRADES, wr_min_pf=WR_MIN_PF,
                       tested=len(per_cfg), candidates=passed_both, survivors=len(rows),
                       passed_both=passed_both, below_min_return=below_min, min_total_return_pct=MIN_TOTAL_RETURN_PCT,
                       oos_ok=len(rows), test_ok=sum(1 for r in rows if (r.get('test') or {}).get('ret', 0) > 0),
                       costs=dict(**COSTS, risk_pct=RISK_PCT, initial_balance=INITIAL),
                       elapsed_s=round(time.time() - t0, 1),
                       peak_mem_mb=round(resource.getrusage(resource.RUSAGE_SELF).ru_maxrss / 1024, 1),
                       rows=rows, near=near)
        rep.phase, rep.note, rep.done, rep.total = 'fin', 'Terminada', rep.total, rep.total   # 100 %
        finish('done', results)
        print(f"Búsqueda #{run_id} ({mode}, enfoque {focus}): {len(per_cfg)} configuraciones · {passed_both} pasan la "
              f"validación · {len(rows)} con +{MIN_TOTAL_RETURN_PCT:g} % (guardadas) · {results['test_ok']} ganan también en la prueba final · {results['elapsed_s']} s · "
              f"{results['peak_mem_mb']} MB")
        return 0
    except Cancelled:
        finish('cancelled', error='Cancelada por el usuario.')
        print(f"Búsqueda #{run_id} cancelada.")
        return 0
    except Exception as e:
        tb = traceback.format_exc(limit=4)
        finish('failed', error=f"{type(e).__name__}: {e}\n{tb}"[-4000:])
        print(tb, file=sys.stderr)
        return 1
    finally:
        loop.run_until_complete(conn.close())
        try:
            from db import close_pools
            loop.run_until_complete(close_pools())
        except Exception:
            pass
        loop.close()


# ─────────────────────────────── modos de consola ───────────────────────────────

def validate(a) -> int:
    """Valida configuraciones ya elegidas (un *_robustas.json) en otras monedas, con el mismo periodo que la UI."""
    t0 = time.time()
    picks = json.loads(Path(a.validar).read_text(encoding='utf-8'))
    used = set(picks[0].get('simbolos', []))
    symbols = asyncio.run(other_symbols(used)) if a.symbols.strip() == 'otros' else \
        [s.strip() for s in a.symbols.split(',') if s.strip()]
    intervals = sorted({str(p['intervalo']) for p in picks})
    strategies = {n: (code, cfg) for n, code, cfg in asyncio.run(strategies_from_db({p['estrategia'] for p in picks}))}
    start, end = ui_period(a.months)
    start_n, end_n = naive_utc(start), naive_utc(end)
    split = start_n + (end_n - start_n) * 2 / 3
    print(f"Validando {len(picks)} configuraciones en {len(symbols)} monedas: {', '.join(symbols)}")
    print(f"Periodo {start_n:%Y-%m-%d} → {end_n:%Y-%m-%d} ({a.months} meses, igual que la pantalla) · cargando datos…", flush=True)
    asyncio.run(load_data(symbols, intervals, start, end))
    for k, p in enumerate(picks, 1):
        cfg = {kk: p.get(kk, False) if kk == 'btc_trend_filter' else p[kk] for kk in BASE_KEYS}   # json viejos sin BTC
        code, scfg = strategies[p['estrategia']]
        print(f"\n═══ Configuración {k}: {p['estrategia']} · {p['intervalo']} · SL {cfg['sl_pct']} / TP {cfg['tp_pct']} / BE {cfg['be_pct']} "
              f"· trailing {cfg['trailing_mode']} · régimen {cfg['regime_filter']} · macro {cfg['macro_trend_filter']} "
              f"· volumen {cfg['volume_filter']} · dur {cfg['max_duration']} · opuesta {cfg['close_on_opposite']}")
        print(f"  {'Moneda':12} {'Trades':>6} │ {'PF':>6} {'Ret':>8} {'DD':>6} │ {'PF in':>6} {'PF fuera':>8}  datos 1m")
        agg_gp = agg_gl = 0.0
        pos = valid = 0
        for sym in symbols:
            res = evaluate(p['estrategia'], code, scfg, sym, str(p['intervalo']), [cfg], start, split, end_n)
            if not res:
                print(f"  {sym:12} sin datos suficientes")
                continue
            _, is_, oos, f = res[0]
            agg_gp, agg_gl, valid = agg_gp + (f['gp'] or 0), agg_gl + (f['gl'] or 0), valid + 1
            pos += (f['ret'] or 0) > 0
            print(f"  {sym:12} {f['n']:>6} │ {f['pf'] if f['pf'] is not None else '-':>6} {f['ret']:>7}% {f['dd']:>5}% │ "
                  f"{pf(is_['gp'], is_['gl']):>6} {pf(oos['gp'], oos['gl']):>8}  {'sí' if f['m1'] else 'NO (vela grande, SL primero)'}")
        print(f"  → PF conjunto {pf(agg_gp, agg_gl)} · ganan {pos}/{valid} monedas")
    print(f"\nTiempo total: {(time.time() - t0) / 60:.1f} min")
    return 0


def console_search(a) -> int:
    symbols = [s.strip() for s in a.symbols.split(',') if s.strip()]
    intervals = [s.strip() for s in a.intervals.split(',') if s.strip()]
    names = [s.strip() for s in a.strategies.split(',') if s.strip()]
    t0 = time.time()
    if a.synthetic:
        strategies = [('sintética', Path(a.synthetic).read_text(encoding='utf-8'), {})]
        start, end = synthetic_data(symbols, intervals, a.months)
    else:
        strategies = asyncio.run(strategies_from_db(names))
        start, end = ui_period(a.months)
        print(f"Cargando datos ({a.months} meses, igual que la pantalla)…", flush=True)
        asyncio.run(load_data(symbols, intervals, start, end))
    start_n, end_n = naive_utc(start), naive_utc(end)
    split = start_n + (end_n - start_n) * 2 / 3
    print(f"En muestra: {start_n:%Y-%m-%d} → {split:%Y-%m-%d} · Fuera de muestra: {split:%Y-%m-%d} → {end_n:%Y-%m-%d}")
    configs = {(n, iv): sample_configs(a.samples, a.seed + zlib.crc32(f'{n}|{iv}'.encode()) % 1000)
               for n, _, _ in strategies for iv in intervals}
    groups = [(n, code, scfg, iv, sym) for n, code, scfg in strategies for iv in intervals for sym in symbols]
    print(f"{len(strategies)} estrategias × {len(intervals)} intervalos × {len(symbols)} símbolos × {a.samples} configs "
          f"= {len(groups) * a.samples} backtests · 1 proceso\n", flush=True)
    per_cfg = {}
    for k, (n, code, scfg, iv, sym) in enumerate(groups, 1):
        out = evaluate(n, code, scfg, sym, iv, configs[(n, iv)], start, split, end_n)
        for i, is_, oos, _ in (out or []):
            per_cfg.setdefault((n, iv, i), {})[sym] = (is_, oos)
        print(f"  [{k}/{len(groups)}] {n} · {sym} · {iv} · {(time.time() - t0) / 60:.1f} min", flush=True)

    rows = []
    for (n, iv, i), by_sym in per_cfg.items():
        agg = aggregate(by_sym, symbols)
        if agg:
            rows.append(dict(estrategia=n, intervalo=iv, cfg=configs[(n, iv)][i], **agg))
    stamp = datetime.now().strftime('%Y%m%d_%H%M')
    out_csv = Path(f'/tmp/tr2_busqueda_{stamp}.csv')
    with out_csv.open('w', newline='', encoding='utf-8') as fh:
        w = csv.writer(fh)
        w.writerow(['estrategia', 'intervalo', 'robusta', 'candidata', 'is_pf', 'is_ret', 'is_pos', 'is_n', 'is_dd',
                    'oos_pf', 'oos_ret', 'oos_pos', 'oos_n', 'oos_dd', 'config'])
        for r in sorted(rows, key=lambda r: (-r['robusta'], -r['is']['pf'])):
            w.writerow([r['estrategia'], r['intervalo'], r['robusta'], r['candidata'],
                        *(r['is'][k] for k in ('pf', 'ret', 'pos', 'n', 'dd')),
                        *(r['oos'][k] for k in ('pf', 'ret', 'pos', 'n', 'dd')), json.dumps(r['cfg'], ensure_ascii=False)])
    cands = sorted([r for r in rows if r['candidata']], key=lambda r: -r['is']['pf'])
    robust = [r for r in cands if r['robusta']]
    print(f"\nProbadas {len(rows)} configuraciones · {len(cands)} candidatas · {len(robust)} ROBUSTAS\n")
    for r in cands[:20]:
        print(f"{'✔ ' if r['robusta'] else '  '}{r['estrategia'][:24]:24} {r['intervalo']:>4} │ PF in {r['is']['pf']:>6} "
              f"{r['is']['ret']:>6}% {r['is']['pos']}/{len(symbols)} │ PF fuera {r['oos']['pf']:>6} {r['oos']['ret']:>6}% "
              f"{r['oos']['pos']}/{len(symbols)} · {r['oos']['n']} trades")
    if robust:
        out_json = Path(f'/tmp/tr2_busqueda_{stamp}_robustas.json')
        out_json.write_text(json.dumps([dict(estrategia=r['estrategia'], intervalo=r['intervalo'], simbolos=symbols,
                                             meses=a.months, **COSTS, riesgo_pct=RISK_PCT, **r['cfg'],
                                             en_muestra=dict(pf=r['is']['pf'], ret=r['is']['ret']),
                                             fuera_de_muestra=dict(pf=r['oos']['pf'], ret=r['oos']['ret']))
                                        for r in robust[:5]], ensure_ascii=False, indent=1), encoding='utf-8')
        print(f"\nTop robustas: {out_json}")
    print(f"Todas: {out_csv}\nTiempo total: {(time.time() - t0) / 60:.1f} min")
    return 0


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument('--run-id', type=int, help='búsqueda del módulo Estrategias (fila de param_search_runs)')
    ap.add_argument('--max-minutes', type=float, default=180.0, help='tope técnico de duración del modo --run-id')
    ap.add_argument('--strategies', default='', help='nombres separados por coma (vacío = todas)')
    ap.add_argument('--symbols', default='BTCUSDT,ETHUSDT,SOLUSDT,LINKUSDT')
    ap.add_argument('--intervals', default='15,60,240')
    ap.add_argument('--months', type=int, default=24)
    ap.add_argument('--samples', type=int, default=60, help='configuraciones por estrategia e intervalo')
    ap.add_argument('--seed', type=int, default=7)
    ap.add_argument('--synthetic', metavar='CODIGO_PY', help=argparse.SUPPRESS)  # validar la herramienta sin DB
    ap.add_argument('--validar', metavar='JSON', help='evalúa SOLO las configuraciones de ese JSON en --symbols; '
                                                      '"--symbols otros" = monedas que la búsqueda no usó')
    a = ap.parse_args()
    if a.run_id:
        return run_mode(a.run_id, a.max_minutes)
    low_priority()
    if a.validar:
        return validate(a)
    return console_search(a)


if __name__ == '__main__':
    sys.exit(main())
