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
Lo lanza RunParamSearchJob (Laravel) con --run-id: 1 proceso con prioridad mínima, escribe progreso/latido en la fila
y respeta la cancelación. Por etapas (cli/staged_search.py). Una configuración GANA en una moneda si tiene ≥ MIN_TRADES
operaciones y gana al elegir Y en la validación. Por moneda: cada moneda con su propio ranking. Por temporalidad: se
acepta si gana en ≥ 3/4 de las monedas, con métricas de TODAS (ninguna se descarta después de ver el resultado).
  venv/bin/python cli/param_search.py --run-id N
p149: sin modos de consola, enfoques ni compatibilidad con resultados anteriores a v5.
p185 (D-114): ENFOQUES (columna focuses de la búsqueda). Si la búsqueda los trae, de lo que gana en los dos tramos cada
enfoque marcado guarda sus 10 mejores con su regla (staged_search.pick_by_focus) y cada fila lleva 'focos'. Sin enfoques
(búsquedas de antes): como siempre, todo lo que llega a +16 %.
"""
import argparse
import asyncio
import hashlib
import json
import math
import os
import pickle
import resource
import shutil
import sys
import tempfile
import time
import traceback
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
from cli.staged_search import active_months, consistency  # noqa: E402  (p173, D-105)

INITIAL = 10000.0
RISK_PCT = 1.0
COSTS = dict(commission_pct=0.055, slippage_pct=0.05)  # costos honestos, los mismos de la UI
# Lo que la pantalla de Backtesting envía siempre además del espacio de búsqueda. Desde F-01 la protección por
# volatilidad NO se envía (no está en el formulario): manda el JSON de la estrategia, igual que en la pantalla.
UI_FIXED: dict = {}
ALLOWED_INTERVALS = ('15', '60', '120', '240', 'D')
MIN_TRADES = 45           # D-89: operaciones mínimas (24 meses) para que una moneda cuente como sobreviviente
NEAR_MAX = 5              # si nada sobrevive: cuántas "más cercanas" se muestran
HEARTBEAT_EVERY = 3.0     # segundos entre escrituras de progreso / lectura de cancelación

ALL_REGIMES = frozenset({'TRENDING', 'RANGING', 'VOLATILE'})
CHOOSE_SHARE, ACCEPT_SHARE = 0.6, 0.2   # tres tramos (D-38 1A): 60 % elegir · 20 % validar · 20 % prueba final
MIN_TOTAL_RETURN_PCT = 16.0  # D-89 = ParamSearchService::MIN_TOTAL_RETURN_PCT: sin +16 % en 24 meses no se guarda (antes +5 %, p136)
INTERVAL_MODE_SHARE = 0.75  # modo por temporalidad: debe ganar en ≥ 3/4 de las monedas
BASE_KEYS = ('sl_pct', 'tp_pct', 'be_pct', 'trailing_mode', 'trailing_atr_mult', 'trailing_distance_pct',
             'trailing_activation_buffer_pct', 'regime_filter', 'macro_trend_filter', 'volume_filter',
             'volume_filter_period', 'volume_filter_mult', 'max_duration', 'max_duration_profit', 'close_on_opposite',
             'regime_adx_trending', 'regime_adx_ranging', 'regime_ambiguous_as', 'btc_trend_filter')

# D-45 (p93): SL/TP de la búsqueda: 'both' = fijos y automáticos (lo único que se lanza desde p132)
SLTP_CHOICES = ('fixed', 'auto', 'both')
AUTO_KEYS = ('sl_level_mode', 'tp_level_mode', 'sl_atr_mult', 'sl_min_pct', 'sl_max_pct', 'be_r_mult', 'tp_r_mult', 'tp_atr_mult')

DATA: dict = {}           # (símbolo, intervalo) -> BacktestData | None
SIGNAL_CACHE: dict = {}
SHARED: dict = {}          # p200: (símbolo, intervalo) -> lo que solo depende de las velas (BacktestEngine shared)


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
        return True   # si no compila aquí, fallará igual al evaluar; no se decide nada


def strategy_regimes(code: str) -> list:
    """p140: regímenes que permite la estrategia (orden fijo), para «quitando uno» de la etapa 3c."""
    from backtesting.strategies.loader import _compile_strategy_class
    try:
        allowed = set(_compile_strategy_class(code).allowed_regimes)
    except Exception:
        return []
    return [r for r in ('TRENDING', 'RANGING', 'VOLATILE') if r in allowed]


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
                d = await load_backtest_data(pool, sym, iv, start, end, macro=True, minute_cache=minute_cache,
                                             btc_macro=True)
                if d.coarse_exits:   # p166 (D-100): sin velas de 1m completas el resultado no es confiable: no se prueba
                    DATA[(sym, iv)] = None
                    parts.append(f"{iv}=sin velas de 1m completas: no se prueba")
                    continue
                DATA[(sym, iv)] = d
                note = f" (empieza el {d.trade_from:%Y-%m-%d %H:%M}: primera vela con 1m)" if d.trade_from else ''
                parts.append(f"{iv}={len(d.df)}{note}")
            except ValueError:
                DATA[(sym, iv)] = None
                parts.append(f"{iv}=sin datos")
        log(f"  {sym}: " + " · ".join(parts))


class CandleStore:
    """
    p200: en la búsqueda por temporalidad cada etapa recorre todas las monedas, y no caben juntas en memoria (~300 MB cada
    una). La primera vez se leen de la base y se guardan en una carpeta temporal privada; las demás etapas las leen de ahí:
    las mismas velas para todas las etapas y sin repetir consultas. Si el disco no alcanza, se lee de la base como antes.
    La carpeta se borra al terminar, y al empezar se borra la de una búsqueda que haya muerto (solo corre una a la vez).
    """
    ROOT = '/var/tmp'            # disco (en algunos servidores /tmp es memoria)
    PREFIX = 'tr2_busqueda_'
    MIN_FREE_MB = 3000

    def __init__(self, load, root: str | None = None):
        self._load, self._root = load, Path(root or self.ROOT)
        for old in self._root.glob(self.PREFIX + '*'):
            shutil.rmtree(old, ignore_errors=True)
        self._dir = None
        self._saved: set = set()

    def load(self, sym: str) -> None:
        if sym in self._saved:
            with open(self._dir / sym, 'rb') as f:
                DATA.update(pickle.load(f))
            return
        self._load(sym)
        try:
            if shutil.disk_usage(self._root).free < self.MIN_FREE_MB * 1024 * 1024:
                return
            self._dir = self._dir or Path(tempfile.mkdtemp(prefix=self.PREFIX, dir=self._root))   # solo la lee su dueño
            with open(self._dir / sym, 'wb') as f:
                pickle.dump({k: v for k, v in DATA.items() if k[0] == sym}, f, protocol=pickle.HIGHEST_PROTOCOL)
            self._saved.add(sym)
        except OSError as e:
            print(f"Velas de {sym} sin guardar en disco ({e}): se leerán de la base en cada etapa.", file=sys.stderr)

    def close(self) -> None:
        if self._dir:
            shutil.rmtree(self._dir, ignore_errors=True)
            self._dir, self._saved = None, set()


def drop_data(symbols):
    for key in [k for k in DATA if k[0] in symbols]:
        DATA.pop(key, None)
    for key in [k for k in SIGNAL_CACHE if k[1] in symbols]:
        SIGNAL_CACHE.pop(key, None)
    for key in [k for k in SHARED if k[0] in symbols]:
        SHARED.pop(key, None)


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


def segment_cuts(start, end) -> list:
    """Cortes de los tres tramos del módulo Estrategias: 60 % elegir · 20 % validar · 20 % prueba final (D-38 1A)."""
    lo, hi = naive_utc(start), naive_utc(end)
    return [lo + (hi - lo) * CHOOSE_SHARE, lo + (hi - lo) * (CHOOSE_SHARE + ACCEPT_SHARE)]


def same_candles(sig: pd.DataFrame, df: pd.DataFrame) -> bool:
    """¿Las señales traen las mismas velas que los datos? Una estrategia puede devolver otras (quitar filas, cambiar
    precios): entonces lo compartido no sirve y cada combinación de señales calcula lo suyo."""
    cols = ('time', 'open', 'high', 'low', 'close', 'volume')
    return len(sig) == len(df) and all(c in sig and np.array_equal(sig[c].to_numpy(), df[c].to_numpy()) for c in cols)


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
            sig = s.compute_signals(data.df.copy())   # como el backtest: una estrategia puede escribir en lo que recibe
            SIGNAL_CACHE[key] = (sig, SHARED.setdefault((sym, iv), {}) if same_candles(sig, data.df) else {})
        cached, shared = SIGNAL_CACHE[key]
        s.compute_signals = lambda _df, c=cached: c   # mismas señales: solo cambian SL/TP/gestión (el motor no las toca)
        res = BacktestEngine(strategy=s, df=data.df, initial_balance=INITIAL, risk_per_trade_pct=RISK_PCT,
                             minute_df=data.minute_df, trade_from=max(start, data.trade_from) if data.trade_from else start,
                             funding=data.funding, shared=shared).run()
        trades, m = res['trades'], res['metrics']
        breakdown = build_monthly_breakdown(trades, INITIAL, start, end)
        by_month = {x['month']: x['total_pnl_pct'] for x in breakdown}
        n_month = {x['month']: int(x.get('total_trades', 0)) for x in breakdown}   # p173 (D-105)
        full = dict(n=int(m['total_trades']), wins=int(m['winning_trades']), wr=finite(m['win_rate'], 2),
                    sharpe=finite(m['sharpe_ratio'], 2), pf=finite(m['profit_factor'], 2),
                    ret=finite(m['total_return_pct'], 2), dd=finite(m['max_drawdown_pct'], 2),
                    # p141 (D-2): caída con la operación abierta (flotante); la de cierres sola la subestima
                    ddf=finite(m.get('max_drawdown_floating_pct', m['max_drawdown_pct']), 2),
                    gp=finite(m.get('gross_profit', 0.0)), gl=finite(m.get('gross_loss', 0.0)),
                    m=[finite(by_month.get(k, 0.0)) for k in month_keys(start, end)],
                    # p173 (D-105): operaciones de cada mes (la consistencia solo cuenta los meses con operaciones)
                    mn=[n_month.get(k, 0) for k in month_keys(start, end)])
        segs = [segment_stats(trades, a, b, last=(k == len(edges) - 2)) for k, (a, b) in enumerate(zip(edges, edges[1:]))]
        out.append((i, segs, full))
        if tick:
            tick(f"{sym} · {iv}")
    return out


def totals(symbols_full: dict) -> tuple[float, float]:
    """Retorno total y consistencia como la pantalla: suma mensual de todas las monedas; % de meses > 0 entre los
    meses en que operó alguna moneda (D-105)."""
    months, active = None, None
    for f in symbols_full.values():
        arr = np.array([x or 0.0 for x in f['m']], dtype=float)
        act = active_months(f)
        months = arr if months is None else months + arr
        active = act if active is None else [a or b for a, b in zip(active, act)]
    if months is None or not len(months):
        return 0.0, 0.0
    return round(float(months.sum()), 2), consistency([float(x) for x in months], active)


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


def accept(is_: dict, oos: dict, full: dict) -> str | None:
    """
    None si la configuración GANA en esa moneda; si no, el motivo. Gana = mínimo de operaciones, ganancia en el tramo
    donde se elige Y en el de validación (que nunca elige). La prueba final no participa: solo se informa.
    """
    if full['n'] < MIN_TRADES:
        return f"solo {full['n']} operaciones (< {MIN_TRADES})"
    if is_['pnl'] <= 0:
        return f"pierde en los primeros meses ({seg_view(is_)['ret']:+.1f}%)"
    if oos['pnl'] <= 0:
        return f"gana al principio ({seg_view(is_)['ret']:+.1f}%) pero pierde en la validación ({seg_view(oos)['ret']:+.1f}%)"
    return None


def keep_min_return(rows: list) -> tuple[list, int]:
    """
    p136 (dueño 02-dic: «si no cumple el filtro principal, no lo guardes»): solo se guardan las filas con
    MIN_TOTAL_RETURN_PCT o más en 24 meses (D-89: +16 %), el mismo mínimo con que la pantalla las muestra. Devuelve (las
    que quedan, cuántas ganaron en los dos tramos pero no llegaron): ese número alimenta el motivo «N ganan en los dos
    tramos, pero ninguna llega a +16 %».
    """
    kept = [r for r in rows if float(r.get('ret_total') or 0) >= MIN_TOTAL_RETURN_PCT]
    return kept, len(rows) - len(kept)


def focus_candidates(rows: list, per_cfg: dict, mode: str, split_idx: int) -> list[dict]:
    """p185 (D-114): las filas que ganan en los dos tramos, con lo que necesita pick_by_focus: unidad (moneda y
    temporalidad, o temporalidad del grupo), «elegir» sumado (choose_stats), retorno y PF de los 24 meses."""
    from cli import staged_search as ss
    out = []
    for r in rows:
        iv, i = r['interval'], int(str(r['id']).rsplit('-', 1)[1])
        by_sym = per_cfg[(iv, i)]
        if mode == 'symbol':
            ents, unit = [parts(by_sym[r['symbol']])], (r['symbol'], iv)
        else:
            ents, unit = [parts(v) for v in by_sym.values()], (iv,)
        gp, gl = sum(float(e[2].get('gp') or 0) for e in ents), sum(float(e[2].get('gl') or 0) for e in ents)
        out.append(dict(unit=unit, choose=ss.choose_stats(ents, split_idx), ret_total=float(r['ret_total']),
                        pf_total=pf(gp, gl), row=r))
    return out


def keep_by_focus(rows: list, per_cfg: dict, mode: str, split_idx: int, focuses: list) -> tuple[list, int]:
    """p185 (D-114): lo que se guarda con enfoques. Devuelve (filas con 'focos', cuántas ganaron en los dos tramos pero
    no quedaron en ningún enfoque)."""
    from cli import staged_search as ss
    kept = ss.pick_by_focus(focus_candidates(rows, per_cfg, mode, split_idx), focuses, MIN_TOTAL_RETURN_PCT)
    return kept, len(rows) - len(kept)


def run_focuses(raw) -> list | None:
    """p185: enfoques de la fila de la búsqueda (jsonb o texto); None = búsqueda sin enfoques (de antes de p185)."""
    from cli import staged_search as ss
    if raw is None:
        return None
    vals = json.loads(raw) if isinstance(raw, str) else raw
    out = [f for f in ss.FOCUSES if f in (vals or [])]
    if not out:
        raise ValueError(f"Enfoques inválidos: {vals}.")
    return out


def closeness(is_: dict, oos: dict) -> float:
    """Para "las que más se acercaron": el peor de los dos tramos (cuanto más alto, más cerca de ganar en ambos)."""
    return min(seg_view(is_)['ret'], seg_view(oos)['ret'])


def parts(v: tuple) -> tuple:
    """(elegir, validar, completo, prueba final)."""
    return tuple(v)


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


def symbol_mode_rows(per_cfg: dict, configs: dict, symbols: list) -> tuple[list, dict]:
    """Modo por moneda: cada moneda por separado. Una fila por (configuración, moneda) que gana; casi-ganadoras por moneda."""
    rows, near = [], {s: [] for s in symbols}
    for (iv, i), by_sym in per_cfg.items():
        cfg = row_cfg(configs[iv][i])
        for sym, v in by_sym.items():
            is_, oos, full, test = parts(v)
            why = accept(is_, oos, full)
            base = dict(interval=iv, cfg=cfg, symbol=sym, symbols={sym: dict(role='win' if why is None else 'lose', why=why, **full)},
                        **{'is': seg_view(is_), 'oos': seg_view(oos)})
            base['test'] = seg_view(test)   # prueba final: solo informa (no cambia why)
            if why is None:
                r = dict(id=f"{sym}-{iv}-{i}", survivors=[sym], **base)
                r['ret_total'], r['consist'] = totals({sym: full})
                rows.append(r)
            else:
                near[sym].append(dict(id=f"{sym}-{iv}-{i}", why=why, score=closeness(is_, oos), n=full['n'], **base))
    near = {s: sorted(v, key=lambda r: -r['score'])[:3] for s, v in near.items()}
    return rows, near


def interval_mode_rows(per_cfg: dict, configs: dict, symbols: list) -> tuple[list, list, int]:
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
        why = {s: accept(is_, oos, full) for s, (is_, oos, full, _) in pv.items()}
        wins = sorted(s for s, w in why.items() if w is None)
        r = dict(id=f"{iv}-{i}", interval=iv, cfg=cfg,
                 symbols={s: dict(role='win' if why[s] is None else 'lose', why=why[s], **full) for s, (_, _, full, _) in pv.items()},
                 survivors=wins, **{'is': seg_sum([v[0] for v in pv.values()]), 'oos': seg_sum([v[1] for v in pv.values()]),
                                    'test': seg_sum([v[3] for v in pv.values()])})   # prueba final: de TODAS, solo informa
        r['ret_total'], r['consist'] = totals({s: v[2] for s, v in pv.items()})
        if len(wins) >= need:
            rows.append(r)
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


def seeds_for(units: list, history: list) -> dict:
    """p150: por unidad (temporalidad, monedas), las configuraciones del historial de esa temporalidad con alguna de
    esas monedas, sin repetir. history: [(id del backtest, temporalidad, monedas, config_params)], más recientes primero."""
    from cli import staged_search as ss
    out = {}
    for u in units:
        iv, syms = u
        seen, lst = set(), []
        for bid, hiv, hsyms, cfg in history:
            if str(hiv) != str(iv) or not (hsyms & set(syms)):
                continue
            c = ss.seed(cfg, f'historial #{bid}')
            if c is not None and ss.key(c) not in seen:
                seen.add(ss.key(c))
                lst.append(c)
        out[u] = lst
    return out


def staged_plan(units: list, evaluate_stage, stats_fn, regime: bool, regimes: list | None = None,
                seeds: dict | None = None, salt: int = 0) -> dict:
    """
    Búsqueda por etapas (p132; ampliada y unificada en p140, cli/staged_search.py) sobre varias unidades a la vez.
    unidad = (intervalo, monedas): por moneda, una por moneda; por temporalidad, una con todas las monedas (se ordena
    con la suma de todas). evaluate_stage(etapa, {unidad: configs}) corre los backtests; stats_fn(unidad, configs) ->
    {clave: «elegir»}. p140: en cada etapa pasan las mejores por ganancia, win rate y consistencia (best_union).
    regimes: los regímenes
    que permite la estrategia (para «quitando uno» en 3c). p150: después, el historial (seeds: {unidad: [config]}), el
    sorteo de configuraciones completas (reproducible: salt) y el refinamiento de las mejores de TODO lo probado.
    Devuelve las zonas de la etapa 1 por (unidad, SL/TP).
    """
    from cli import staged_search as ss
    zone_by, bases, cands = {}, {}, {u: ss.stage1() for u in units}
    tried = {u: list(cands[u]) for u in units}   # p150: todo lo probado por unidad (para el refinamiento)
    evaluate_stage('1', cands)
    for u in units:
        st = stats_fn(u, cands[u])
        z = ss.zones(cands[u], st, 'gain')   # la de ganancia: «vecinos que ganan» no depende del objetivo
        for c in cands[u]:
            if ss.key(c) in z and not c['_grid'][0].endswith('+tr'):   # la zona: la del SL/TP sin gestión
                zone_by[(u, sltp_id(c))] = z[ss.key(c)]
        bases[u] = ss.best_union(cands[u], st, with_zones=True)

    def run(stage, cs):
        evaluate_stage(stage, cs)
        for u in units:
            tried[u] += cs.get(u, [])

    def step(stage, make, keep_bases=False):
        nonlocal bases
        cs = {u: make(bases[u]) for u in units}
        run(stage, cs)
        pool = {u: (bases[u] + cs[u]) if keep_bases else cs[u] for u in units}
        bases = {u: ss.best_union(pool[u], stats_fn(u, pool[u])) for u in units}
        return cs

    step('2a', ss.stage2a)
    step('2b', ss.stage2b, keep_bases=True)
    step('2c', ss.stage2c, keep_bases=True)
    cands = {u: ss.stage3a(bases[u], regime) for u in units}
    run('3a', cands)
    improved = {u: ss.improved_filters(bases[u], cands[u], stats_fn(u, bases[u] + cands[u])) for u in units}
    pool = {u: bases[u] + cands[u] for u in units}
    cands3b = {u: ss.stage3b(bases[u], improved[u]) for u in units}
    run('3b', cands3b)
    pool = {u: pool[u] + cands3b[u] for u in units}
    bases = {u: ss.best_union(pool[u], stats_fn(u, pool[u])) for u in units}
    run('3c', {u: ss.stage3c(bases[u], regimes) for u in units})
    # p150: historial y sorteo de configuraciones completas (compiten como cualquier otra)
    hist = {u: list((seeds or {}).get(u, []))[:ss.SEEDS_MAX] for u in units}
    if any(hist.values()):
        run('historial', hist)
    run('sorteo', {u: ss.sorteo(ss.SORTEO, int(hashlib.md5(f"{salt}|{u}".encode()).hexdigest()[:8], 16), regime, regimes)
                   for u in units})
    # p150: refinamiento de las mejores de TODO lo probado (etapas, historial y sorteo)
    for _ in range(ss.REFINE):
        finals = {u: ss.best_union(tried[u], stats_fn(u, tried[u])) for u in units}
        cs = {u: [c for c in ss.refine(finals[u]) if ss.key(c) not in {ss.key(x) for x in tried[u]}] for u in units}
        if not any(cs.values()):
            break
        run('refinamiento', cs)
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

    row = rep.q("""UPDATE param_search_runs SET status = 'running', started_at = now(), heartbeat_at = now(),
                   updated_at = now() WHERE id = $1 AND status = 'queued' RETURNING *""", run_id)
    if row is None:
        print(f"La búsqueda #{run_id} no existe o ya no está en cola.", file=sys.stderr)
        return 2
    store_candles = None
    try:
        intervals = [str(x) for x in json.loads(row['intervals'])]
        search = [str(x) for x in json.loads(row['search_symbols'])]
        sltp = row.get('sltp') if row.get('sltp') in SLTP_CHOICES else 'fixed'   # D-45 (columna de p93)
        mode = row['mode'] if row['mode'] in ('interval', 'symbol') else 'interval'
        focuses = run_focuses(row.get('focuses'))   # p185 (D-114)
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
        # p150: configuraciones del historial de backtests de esta estrategia y temporalidades (las más recientes primero)
        hist_rows = rep.loop.run_until_complete(conn.fetch(
            """SELECT id, "interval" AS iv, symbols::text AS symbols, config_params::text AS cfg FROM backtests
               WHERE strategy_id = $1 AND "interval" = ANY($2::text[]) ORDER BY id DESC LIMIT 500""",
            row['strategy_id'], intervals))
        history = [(r['id'], str(r['iv']), set(json.loads(r['symbols'] or '[]')), json.loads(r['cfg'] or '{}'))
                   for r in hist_rows]
        mk = month_keys(start, end_n)
        split_idx = sum(1 for k in mk if datetime.strptime(k, '%Y-%m') < naive_utc(split))
        store: dict = {}            # (iv, clave) -> {símbolo: (elegir, validar, completo, prueba final)}
        cfg_of: dict = {}           # (iv, clave) -> configuración
        meta: dict = {}             # (iv, clave, símbolo o None) -> {etapa, filtro}
        per_unit = 1000             # p150: pruebas aproximadas por moneda y temporalidad (para el progreso; = TESTS_PER_UNIT)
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
                    stats_fn, use_regime, regimes, seeds=seeds_for(units, history), salt=run_id))
                drop_data([sym])
        else:
            # Por temporalidad: cada etapa ordena con la suma de TODAS las monedas -> una pasada por moneda y etapa
            units = [(iv, tuple(search)) for iv in intervals]
            store_candles = CandleStore(lambda sym: loop.run_until_complete(
                load_data([sym], intervals, start, end, log=lambda *_: None, close=False)))

            def eval_stage(st, cands):
                for sym in search:
                    rep.set(force=True, note=f"Etapa {st} · {sym}: cargando velas")
                    store_candles.load(sym)
                    for u, cs in cands.items():
                        if DATA.get((sym, u[0])) is not None:
                            eval_unit(st, u[0], sym, cs)
                    drop_data([sym])

            zone_by = staged_plan(units, eval_stage, stats_fn, use_regime, regimes, seeds=seeds_for(units, history),
                                  salt=run_id)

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
            rows, near = symbol_mode_rows(per_cfg, configs, search)
        else:
            rows, near, need = interval_mode_rows(per_cfg, configs, search)
        passed_both = len(rows)
        if focuses:   # p185 (D-114): cada enfoque marcado guarda sus 10 mejores con su regla
            rows, below_min = keep_by_focus(rows, per_cfg, mode, split_idx, focuses)
        else:
            rows, below_min = keep_min_return(rows)   # p136: lo que no llega a +16 % en 24 meses no se guarda
        rows.sort(key=lambda r: (-r['ret_total'], -r['consist']))   # Laravel reordena (SearchResultSummary::compareRows)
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

        results = dict(version=5, staged=True, strategy=name, sltp=sltp, mode=mode, need=need, months=month_keys(start, end),
                       period=dict(start=f"{start_n:%Y-%m-%d}", split=f"{split:%Y-%m-%d}", test=f"{test_start:%Y-%m-%d}",
                                   end=f"{end_n:%Y-%m-%d}"),
                       shares=dict(choose=CHOOSE_SHARE, accept=ACCEPT_SHARE),
                       intervals=intervals, search_symbols=search, min_trades=MIN_TRADES, focuses=focuses,
                       tested=len(per_cfg), candidates=passed_both, survivors=len(rows),
                       passed_both=passed_both, below_min_return=below_min, min_total_return_pct=MIN_TOTAL_RETURN_PCT,
                       test_ok=sum(1 for r in rows if (r.get('test') or {}).get('ret', 0) > 0),
                       costs=dict(**COSTS, risk_pct=RISK_PCT, initial_balance=INITIAL),
                       elapsed_s=round(time.time() - t0, 1),
                       peak_mem_mb=round(resource.getrusage(resource.RUSAGE_SELF).ru_maxrss / 1024, 1),
                       rows=rows, near=near)
        rep.phase, rep.note, rep.done, rep.total = 'fin', 'Terminada', rep.total, rep.total   # 100 %
        finish('done', results)
        print(f"Búsqueda #{run_id} ({mode}): {len(per_cfg)} configuraciones · {passed_both} pasan la "
              f"validación · {len(rows)} guardadas ({'enfoques ' + ', '.join(focuses) if focuses else f'+{MIN_TOTAL_RETURN_PCT:g} %'}) · {results['test_ok']} ganan también en la prueba final · {results['elapsed_s']} s · "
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
        if store_candles:
            store_candles.close()
        loop.run_until_complete(conn.close())
        try:
            from db import close_pools
            loop.run_until_complete(close_pools())
        except Exception:
            pass
        loop.close()


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument('--run-id', type=int, required=True, help='búsqueda del módulo Estrategias (fila de param_search_runs)')
    ap.add_argument('--max-minutes', type=float, default=180.0, help='tope técnico de duración')
    a = ap.parse_args()
    return run_mode(a.run_id, a.max_minutes)


if __name__ == '__main__':
    sys.exit(main())
