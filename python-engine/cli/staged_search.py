"""
Búsqueda por etapas (p132; ampliada y unificada en p140, D-81). Cada etapa prueba TODAS las opciones de su parte y pasa
a la siguiente solo con las mejores. Todas eligen SOLO con el tramo «elegir» (primer 60 %); la validación y la prueba
final no cambian (cli/param_search.py: accept, symbol/interval_mode_rows).

p140 (dueño 04-dic): una sola búsqueda, sin enfoque. En cada etapa pasan las TOP mejores por GANANCIA, más las TOP mejores
por WIN RATE (con PF ≥ 1,2) y las TOP mejores por CONSISTENCIA, sin repetir (best_union). Rango más fino y todas las
herramientas del formulario de backtest actual (backtesting/run.blade.php), nada de lo retirado (escalonado, horario…):
  1   SL y TP en cuadrícula: SL fijo 10 × TP 9 (veces el SL) · SL ATR 5 × TP 5 (veces el SL) · SL ATR 5 × TP ATR 4.
      Se elige por ZONA: la puntuación propia junto con la de sus vecinos (un paso de SL o de TP, misma familia).
  2a  gestión: break-even (sin / ⅓ / ½ del TP / al ganar lo que arriesga) × trailing (sin / ATR 1,5 · 2 · 3 /
      fijo 1 · 1,5 · 2,5 %), activación 0,5 %.
  2b  activación del trailing: 0 / 1 % (además del 0,5 %), solo con trailing.
  2c  cierre en el TP 70 / 50 / 30 % × «trailing solo para el resto» (no / sí), solo con trailing.
  3a  filtros de a uno: régimen (si la estrategia limita regímenes), macro H4, volumen, BTC, señal opuesta, duración
      máxima 24 / 48 / 96 velas (cerrando siempre o solo en ganancia).
  3b  juntos los filtros que mejoraron a cada base (una sola duración: la mejor).
  3c  ajustes: régimen (ADX 20 / 30 en vez de 25, ambiguo como tendencia, quitando un régimen permitido) y volumen
      (periodo 50, multiplicador 1,5), solo en las que ya usan ese filtro.
p150 (dueño 06-dic: «que abarque al menos lo que hacía bien la búsqueda vieja, y más»; backtest #162):
  1   además de sin gestión, cada SL/TP se prueba con un trailing típico (ATR ×3): un SL/TP que solo sirve con
      trailing ya no se descarta antes de llegar a la etapa de gestión (familias «…+tr» para las zonas).
  historial  las configuraciones ya guardadas en el historial de backtests para esa estrategia, temporalidad y moneda
      compiten como una más (no se aplica nada: solo se ve si siguen ganando).
  sorteo  SORTEO configuraciones COMPLETAS al azar (SL/TP, break-even, trailing, cierre parcial y filtros a la vez),
      como la búsqueda vieja pero con las opciones de esta: encuentran combinaciones que las etapas no arman.
  refinamiento  REFINE rondas: a las mejores de TODO lo probado (etapas, historial y sorteo) se les prueban los
      vecinos de SL / TP (un paso), los trailing vecinos y los cuatro break-even, sin perder el resto.
p185 (D-114, dueño 23-dic): ENFOQUES. La búsqueda no cambia (prueba todo lo de arriba); al terminar, cada enfoque
marcado se queda con sus FOCUS_TOP mejores, escogidas con su propia medida en «elegir» (value) y que pasen su regla
(focus_ok): Edge, Consistencia y Ganancia piden el +16 % en 24 meses; Win rate y Drawdown bajo no, pero sí PF ≥ 1,2.
Medido el 23-dic (ml_lab/enfoques.py, 10 configuraciones activas): cada enfoque escoge configuraciones distintas y
cumple lo suyo en los meses que no vio; buscar por separado con un enfoque no encuentra nada mejor.
Puro (sin base ni motor): tests/Forensic/staged_search_test.py, tests/Forensic/search_focuses_test.py.
"""
from __future__ import annotations
import json
import random

TOP = 5                        # p140: las 5 mejores de cada objetivo (antes 3 del enfoque)
OBJECTIVES = ('gain', 'wr', 'cons')
# p185 (D-114): enfoques que se pueden marcar (en este orden se muestran) y su regla para guardarse
FOCUSES = ('edge', 'cons', 'gain', 'wr', 'dd')
FOCUS_DEFAULT = ('edge', 'cons', 'gain')
FOCUS_NEEDS_MIN_RETURN = ('edge', 'cons', 'gain')   # los demás: sin el +16 %, con PF ≥ FOCUS_MIN_PF
FOCUS_MIN_PF = 1.2
FOCUS_TOP = 10                 # mejores que guarda cada enfoque por moneda y temporalidad (o por grupo y temporalidad)
STAGE_MIN_TRADES = 27          # mínimo en «elegir» (60 % de las 45 operaciones de 24 meses, D-89) para poder ordenar
WR_MIN_PF = 1.2
SL_GRID = (0.5, 0.75, 1.0, 1.25, 1.5, 2.0, 2.5, 3.0, 4.0, 5.0)     # SL fijo (%)
R_GRID = (1.0, 1.25, 1.5, 2.0, 2.5, 3.0, 4.0, 5.0, 6.0)            # TP = R × SL (fijo y SL automático)
ATR_SL_GRID = (1.0, 1.5, 2.0, 2.5, 3.0)                            # SL automático: veces el ATR
ATR_R_GRID = (1.0, 1.5, 2.0, 3.0, 4.0)                             # TP automático: veces el SL
ATR_TP_GRID = (1.5, 2.0, 3.0, 4.0)                                 # TP automático: veces el ATR
SL_MIN_PCT, SL_MAX_PCT = 0.8, 5.0                                  # topes del SL automático (los del formulario)
NO_BE_PCT, NO_BE_R = 99.0, 20.0              # «sin break-even» (como la búsqueda de siempre)
BES = ('none', 'third', 'half', 'r1')
TRAILINGS = (None, ('atr', 1.5), ('atr', 2.0), ('atr', 3.0), ('fixed', 1.0), ('fixed', 1.5), ('fixed', 2.5))
ACTIVATION = 0.5                             # activación del trailing de la etapa 2a
ACTIVATIONS = (0.0, 1.0)                     # 2b: además de 0,5
PARTIALS = (70.0, 50.0, 30.0)
DURATIONS = (24, 48, 96)
TRAIL_PROBE = ('atr', 3.0)                   # p150: trailing de la etapa 1 (además de sin gestión)
SORTEO = 200                                 # p150: configuraciones completas al azar por unidad
REFINE = 2                                   # p150: rondas de refinamiento
SEEDS_MAX = 30                               # p150: configuraciones del historial por unidad (las más recientes)
STAGES = ('1', '2a', '2b', '2c', '3a', '3b', '3c', 'historial', 'sorteo', 'refinamiento')
BASE = dict(be_pct=NO_BE_PCT, trailing_mode=None, trailing_atr_mult=2.0, trailing_distance_pct=1.0,
            trailing_activation_buffer_pct=0.0, regime_filter=False, macro_trend_filter=False, volume_filter=False,
            volume_filter_period=20, volume_filter_mult=1.2, max_duration=0, max_duration_profit=False,
            close_on_opposite=False, regime_adx_trending=25.0, regime_adx_ranging=20.0, regime_ambiguous_as='RANGING',
            btc_trend_filter=False, tp1_close_pct=100.0, trailing_after_tp1=False)


def key(cfg: dict) -> str:
    """Identidad de una configuración (sin las marcas internas _grid / _filter)."""
    return json.dumps({k: v for k, v in cfg.items() if not k.startswith('_')}, sort_keys=True)


def clean(cfg: dict) -> dict:
    return {k: v for k, v in cfg.items() if not k.startswith('_')}


# ─────────────────────────────── etapas ───────────────────────────────

def stage1() -> list[dict]:
    """Cuadrícula de SL/TP sin gestión ni filtros. _grid = (familia, i, j) para las zonas:
    'fixed' SL % × TP veces el SL · 'auto' SL ATR × TP veces el SL · 'auto_atr' SL ATR × TP veces el ATR.
    p150: cada una también con el trailing TRAIL_PROBE (familias 'fixed+tr', 'auto+tr', 'auto_atr+tr')."""
    grid = _grid1()
    return grid + [dict(_with_trailing(c, TRAIL_PROBE), _grid=(c['_grid'][0] + '+tr',) + c['_grid'][1:]) for c in grid]


def _grid1() -> list[dict]:
    out = []
    for i, sl in enumerate(SL_GRID):
        for j, r in enumerate(R_GRID):
            out.append(dict(BASE, sl_pct=sl, tp_pct=round(sl * r, 2), _grid=('fixed', i, j)))
    for i, k in enumerate(ATR_SL_GRID):
        for j, r in enumerate(ATR_R_GRID):
            # sl_pct / tp_pct de respaldo (sin ATR), como el formulario
            out.append(dict(BASE, sl_pct=2.0, tp_pct=round(2.0 * r, 2), sl_level_mode='atr', sl_atr_mult=k,
                            sl_min_pct=SL_MIN_PCT, sl_max_pct=SL_MAX_PCT, be_r_mult=NO_BE_R, tp_level_mode='r', tp_r_mult=r,
                            _grid=('auto', i, j)))
        for j, t in enumerate(ATR_TP_GRID):
            out.append(dict(BASE, sl_pct=2.0, tp_pct=4.0, sl_level_mode='atr', sl_atr_mult=k, sl_min_pct=SL_MIN_PCT,
                            sl_max_pct=SL_MAX_PCT, be_r_mult=NO_BE_R, tp_level_mode='atr', tp_atr_mult=t,
                            _grid=('auto_atr', i, j)))
    return out


def _with_be(cfg: dict, be: str) -> dict:
    """be: 'none' | 'third' (a ⅓ del TP) | 'half' (a la mitad del TP) | 'r1' (al ganar lo que arriesga).
    Con SL automático va en veces el SL (con TP por ATR, ⅓ y ½ se toman de 3 veces el SL)."""
    c = clean(cfg)
    if c.get('sl_level_mode') == 'atr':
        r = c.get('tp_r_mult', 3.0) if c.get('tp_level_mode') == 'r' else 3.0
        c['be_r_mult'] = {'none': NO_BE_R, 'third': round(r / 3, 2), 'half': round(r / 2, 2), 'r1': 1.0}[be]
    else:
        c['be_pct'] = {'none': NO_BE_PCT, 'third': round(c['tp_pct'] / 3, 2), 'half': round(c['tp_pct'] / 2, 2),
                       'r1': c['sl_pct']}[be]
    return c


def _with_trailing(cfg: dict, tr, activation: float = ACTIVATION) -> dict:
    c = dict(cfg)
    c['trailing_mode'] = tr[0] if tr else None
    c['trailing_atr_mult'] = tr[1] if tr and tr[0] == 'atr' else 2.0
    c['trailing_distance_pct'] = tr[1] if tr and tr[0] == 'fixed' else 1.0
    c['trailing_activation_buffer_pct'] = activation if tr else 0.0
    return c


def stage2a(bases: list[dict]) -> list[dict]:
    """Break-even × trailing (sin duplicados: dos BE pueden coincidir en un SL/TP chico)."""
    out, seen = [], set()
    for b in bases:
        for be in BES:
            for tr in TRAILINGS:
                c = _with_trailing(_with_be(b, be), tr)
                if key(c) not in seen:
                    seen.add(key(c))
                    out.append(c)
    return out


def stage2b(bases: list[dict]) -> list[dict]:
    """Activación del trailing 0 / 1 % (además de la de 2a), solo con trailing."""
    return [dict(clean(b), trailing_activation_buffer_pct=a) for b in bases if b.get('trailing_mode') for a in ACTIVATIONS
            if a != b.get('trailing_activation_buffer_pct')]


def stage2c(bases: list[dict]) -> list[dict]:
    """Cierre en el TP (70/50/30 %) × trailing solo para el resto, solo con trailing (sin trailing no tiene sentido partir)."""
    return [dict(clean(b), tp1_close_pct=p, trailing_after_tp1=after)
            for b in bases if b.get('trailing_mode') for p in PARTIALS for after in (False, True)]


# Filtros de la etapa 3a: nombre (lo que se muestra) -> cambios. Las duraciones son un solo grupo (en 3b, una sola).
FILTERS = {
    'regime_filter': dict(regime_filter=True),
    'macro_trend_filter': dict(macro_trend_filter=True),
    'volume_filter': dict(volume_filter=True),
    'btc_trend_filter': dict(btc_trend_filter=True),
    'close_on_opposite': dict(close_on_opposite=True),
    **{f'duración {n}': dict(max_duration=n, max_duration_profit=False) for n in DURATIONS},
    **{f'duración {n} en ganancia': dict(max_duration=n, max_duration_profit=True) for n in DURATIONS},
}


def _group(f: str) -> str:
    return 'duración' if f.startswith('duración') else f


def _with_filter(cfg: dict, f: str) -> dict:
    c = dict(clean(cfg), **FILTERS[f])
    c['_filter'] = f
    return c


def stage3a(bases: list[dict], regime: bool) -> list[dict]:
    return [_with_filter(b, f) for b in bases for f in FILTERS if regime or f != 'regime_filter']


def stage3b(bases: list[dict], improved: dict[str, list[str]]) -> list[dict]:
    """Cada base con TODOS los filtros que la mejoraron por separado (si fueron 2 o más grupos): de las duraciones
    que mejoraron, solo la primera de la lista (improved_filters las ordena de mejor a peor)."""
    out = []
    for b in bases:
        fs, groups = [], set()
        for f in improved.get(key(b), []):
            if _group(f) not in groups:
                groups.add(_group(f))
                fs.append(f)
        if len(fs) >= 2:
            c = clean(b)
            for f in fs:
                c = dict(c, **FILTERS[f])
            c['_filter'] = '+'.join(fs)
            out.append(c)
    return out


def stage3c(bases: list[dict], regimes: list[str] | None) -> list[dict]:
    """Ajustes de los filtros que ya usa cada base: régimen (ADX 20 o 30 en vez de 25 —lateral 5 menos—, ambiguo como
    tendencia, quitando uno de los regímenes permitidos de la estrategia) y volumen (periodo 50, ×1,5)."""
    out, seen = [], set()

    def add(c, tag):
        c = dict(c, _filter=tag)
        if key(c) not in seen:
            seen.add(key(c))
            out.append(c)

    for b in bases:
        c0 = clean(b)
        if c0.get('regime_filter'):
            for adx in (20.0, 30.0):
                add(dict(c0, regime_adx_trending=adx, regime_adx_ranging=adx - 5), f'régimen ADX {adx:g}')
            add(dict(c0, regime_ambiguous_as='TRENDING'), 'régimen ambiguo = tendencia')
            if regimes and len(regimes) > 1:
                for r in regimes:
                    add(dict(c0, allowed_regimes=[x for x in regimes if x != r]), f'régimen sin {r}')
        if c0.get('volume_filter'):
            for per, mult in ((50, 1.2), (20, 1.5), (50, 1.5)):
                add(dict(c0, volume_filter_period=per, volume_filter_mult=mult), f'volumen {per} ×{mult:g}')
    return out


# ─────────────────────── p150: historial, sorteo y refinamiento ───────────────────────

CFG_KEYS = tuple(BASE) + ('sl_pct', 'tp_pct', 'sl_level_mode', 'tp_level_mode', 'sl_atr_mult', 'sl_min_pct', 'sl_max_pct',
                          'be_r_mult', 'tp_r_mult', 'tp_atr_mult', 'allowed_regimes')


def seed(cfg: dict, label: str) -> dict | None:
    """Configuración del historial (config_params de un backtest) como candidata: solo las claves de la búsqueda (lo que
    falta, como BASE). None si no tiene SL/TP."""
    if not isinstance(cfg, dict) or cfg.get('sl_pct') in (None, '') or cfg.get('tp_pct') in (None, ''):
        return None
    c = dict(BASE)
    for k in CFG_KEYS:
        if k in cfg and cfg[k] is not None:
            c[k] = cfg[k]
    for k in ('sl_pct', 'tp_pct', 'be_pct', 'trailing_atr_mult', 'trailing_distance_pct', 'trailing_activation_buffer_pct',
              'volume_filter_mult', 'regime_adx_trending', 'regime_adx_ranging', 'tp1_close_pct'):
        c[k] = float(c[k])
    for k in ('volume_filter_period', 'max_duration'):
        c[k] = int(c[k])
    c['_filter'] = label
    return c


def sorteo(n: int, seed_: int, regime: bool, regimes: list | None = None) -> list[dict]:
    """n configuraciones COMPLETAS al azar, con las mismas opciones que las etapas (SL/TP de la cuadrícula, break-even,
    trailing con su activación, cierre parcial, filtros con sus ajustes y duración). Reproducible por semilla."""
    rng = random.Random(seed_)
    grid = _grid1()
    out, seen = [], set()
    tries = 0
    while len(out) < n and tries < n * 20:
        tries += 1
        c = clean(rng.choice(grid))
        c = _with_be(c, rng.choice(BES))
        tr = rng.choice(TRAILINGS)
        c = _with_trailing(c, tr, rng.choice((ACTIVATION,) + ACTIVATIONS))
        if tr and rng.random() < 0.4:
            c.update(tp1_close_pct=rng.choice(PARTIALS), trailing_after_tp1=rng.random() < 0.5)
        if regime and rng.random() < 0.3:
            c['regime_filter'] = True
            if rng.random() < 0.3:
                adx = rng.choice((20.0, 30.0))
                c.update(regime_adx_trending=adx, regime_adx_ranging=adx - 5)
            if regimes and len(regimes) > 1 and rng.random() < 0.2:
                drop = rng.choice(regimes)
                c['allowed_regimes'] = [x for x in regimes if x != drop]
        c['macro_trend_filter'] = rng.random() < 0.3
        if rng.random() < 0.3:
            per, mult = rng.choice(((20, 1.2), (50, 1.2), (20, 1.5), (50, 1.5)))
            c.update(volume_filter=True, volume_filter_period=per, volume_filter_mult=mult)
        c['btc_trend_filter'] = rng.random() < 0.2
        c['close_on_opposite'] = rng.random() < 0.25
        if rng.random() < 0.35:
            c.update(max_duration=rng.choice(DURATIONS), max_duration_profit=rng.random() < 0.5)
        k = key(c)
        if k not in seen:
            seen.add(k)
            c['_filter'] = 'sorteo'
            out.append(c)
    return out


def _step(grid: tuple, v: float, d: int):
    """El valor de la cuadrícula a d pasos del más cercano a v (None si se sale)."""
    i = min(range(len(grid)), key=lambda x: abs(grid[x] - v)) + d
    return grid[i] if 0 <= i < len(grid) else None


def refine(bases: list[dict]) -> list[dict]:
    """Vecinos de cada base, sin perder el resto de su configuración: SL y TP un paso arriba / abajo (TP en veces el SL,
    o en veces el ATR), el trailing vecino (o ninguno) y los cuatro break-even."""
    out, seen = [], {key(b) for b in bases}

    def add(c):
        c = dict(c, _filter='refinamiento')
        if key(c) not in seen:
            seen.add(key(c))
            out.append(c)

    for b in bases:
        c0 = clean(b)
        if c0.get('sl_level_mode') == 'atr':
            for d in (-1, 1):
                k = _step(ATR_SL_GRID, float(c0.get('sl_atr_mult', 2.0)), d)
                if k is not None:
                    add(dict(c0, sl_atr_mult=k))
                if c0.get('tp_level_mode') == 'atr':
                    t = _step(ATR_TP_GRID, float(c0.get('tp_atr_mult', 2.0)), d)
                    if t is not None:
                        add(dict(c0, tp_atr_mult=t))
                else:
                    r = _step(ATR_R_GRID, float(c0.get('tp_r_mult', 2.0)), d)
                    if r is not None:
                        add(dict(c0, tp_r_mult=r, tp_pct=round(c0['sl_pct'] * r, 2)))
        else:
            sl, r0 = float(c0['sl_pct']), float(c0['tp_pct']) / max(float(c0['sl_pct']), 1e-9)
            for d in (-1, 1):
                s2 = _step(SL_GRID, sl, d)
                if s2 is not None:   # mismo TP en veces el SL
                    add(dict(c0, sl_pct=s2, tp_pct=round(s2 * r0, 2)))
                r2 = _step(R_GRID, r0, d)
                if r2 is not None:
                    add(dict(c0, tp_pct=round(sl * r2, 2)))
        tr = (c0['trailing_mode'], c0['trailing_atr_mult'] if c0['trailing_mode'] == 'atr' else c0['trailing_distance_pct']) \
            if c0.get('trailing_mode') else None
        idx = TRAILINGS.index(tr) if tr in TRAILINGS else None
        for j in ((idx - 1, idx + 1) if idx is not None else range(len(TRAILINGS))):
            if 0 <= j < len(TRAILINGS):
                add(_with_trailing(c0, TRAILINGS[j], c0.get('trailing_activation_buffer_pct') or ACTIVATION))
        for be in BES:
            add(_with_be(c0, be))
    return out


# ─────────────────────────────── puntuación ───────────────────────────────

def active_months(f: dict) -> list[bool]:
    """p173 (D-105): meses con operaciones de una moneda. Sin 'mn' (resultados viejos): retorno distinto de 0."""
    if f.get('mn') is not None:
        return [int(x or 0) > 0 for x in f['mn']]
    return [abs(x or 0.0) > 1e-9 for x in f['m']]


def consistency(months: list[float], active: list[bool]) -> float:
    """% de meses positivos sobre los meses con operaciones (D-105); 0 si no operó ningún mes."""
    act = [v for v, a in zip(months, active) if a]
    return round(sum(1 for v in act if v > 0) / len(act) * 100, 1) if act else 0.0



def choose_stats(entries: list[tuple], split_idx: int) -> dict:
    """«Elegir» sumado de una o varias monedas. entries: (elegir, validar, completo, prueba final) por moneda;
    split_idx: cuántos meses del periodo caen en «elegir» (para la consistencia)."""
    n = sum(e[0]['n'] for e in entries)
    wins = sum(e[0].get('wins', 0) for e in entries)
    gp = sum(e[0]['gp'] for e in entries)
    gl = sum(e[0]['gl'] for e in entries)
    pnl = sum(e[0]['pnl'] for e in entries)
    months, active = None, None
    for e in entries:
        m = [x or 0.0 for x in e[2]['m'][:split_idx]]
        act = active_months(e[2])[:split_idx]
        months = m if months is None else [a + b for a, b in zip(months, m)]
        active = act if active is None else [a or b for a, b in zip(active, act)]
    return dict(n=n, k=len(entries), wins=wins, pf=(gp / gl) if gl > 0 else (99.0 if gp > 0 else 0.0),
                ret=pnl / (10000.0 * max(1, len(entries))) * 100,
                pos=consistency(months or [], active or []),   # p173 (D-105): sobre los meses con operaciones
                dd=max((float(e[0].get('dd') or 0.0) for e in entries), default=0.0))   # p185: la peor moneda


def value(st: dict, focus: str) -> float:
    """Lo que ordena cada objetivo (más es mejor). Win rate: con PF < 1,2 queda por debajo de cualquiera que lo cumpla.
    p185: 'dd' = menor caída entre las que ganan (una que pierde queda por debajo de todas); 'edge' = ganancia por
    operación."""
    if focus == 'dd':
        return -float(st.get('dd') or 0.0) if st['ret'] > 0 else -1000.0 + st['ret']
    if focus == 'edge':
        return st['ret'] / st['n'] if st['n'] else -1000.0
    if focus == 'wr':
        return (st['wins'] / st['n'] * 100) if st['n'] and st['pf'] >= WR_MIN_PF else st['pf'] - 100
    if focus == 'cons':
        return st['pos'] + st['ret'] / 1000   # desempate por retorno
    return st['ret']


def focus_ok(focus: str, ret_total: float, pf_total: float, min_return: float) -> bool:
    """p185 (D-114, opción b): regla de guardado de cada enfoque, ADEMÁS de ganar al elegir y en la validación con las
    operaciones mínimas (accept). Edge, Consistencia y Ganancia: +min_return % en 24 meses; Win rate y Drawdown bajo:
    PF ≥ FOCUS_MIN_PF (ganan plata, aunque poco)."""
    if focus in FOCUS_NEEDS_MIN_RETURN:
        return ret_total >= min_return
    return pf_total >= FOCUS_MIN_PF


def pick_by_focus(cands: list[dict], focuses: list[str], min_return: float, top: int = FOCUS_TOP) -> list[dict]:
    """
    p185 (D-114): de las candidatas (cada una: {'unit', 'choose' (stats de «elegir» de choose_stats), 'ret_total',
    'pf_total', 'row'}), cada enfoque marcado escoge sus `top` mejores por unidad (moneda y temporalidad, o grupo y
    temporalidad) con su propia medida en «elegir» entre las que pasan su regla. Devuelve las filas escogidas, una vez
    cada una, con 'focos' = los enfoques que la escogieron (en el orden de FOCUSES). Puro.
    """
    chosen: dict[int, list[str]] = {}
    units: dict = {}
    for i, c in enumerate(cands):
        units.setdefault(c['unit'], []).append(i)
    for f in [x for x in FOCUSES if x in focuses]:
        for idx in units.values():
            ok = [i for i in idx if focus_ok(f, cands[i]['ret_total'], cands[i]['pf_total'], min_return)]
            ok.sort(key=lambda i: -value(cands[i]['choose'], f))
            for i in ok[:top]:
                chosen.setdefault(i, []).append(f)
    return [dict(cands[i]['row'], focos=chosen[i]) for i in sorted(chosen)]


def valid(st: dict) -> bool:
    return st['n'] >= STAGE_MIN_TRADES * st['k']


def zones(cfgs: list[dict], stats: dict[str, dict], focus: str) -> dict[str, dict]:
    """Etapa 1: puntuación de zona = mitad la propia y mitad el promedio de sus vecinos de cuadrícula (un paso de SL o
    de TP, misma familia); vecinos que ganan = con retorno > 0 en «elegir»."""
    by_grid = {c['_grid']: key(c) for c in cfgs if '_grid' in c}
    out = {}
    for c in cfgs:
        g, k = c.get('_grid'), key(c)
        if g is None or k not in stats:
            continue
        fam, i, j = g
        nb = [by_grid[x] for x in ((fam, i - 1, j), (fam, i + 1, j), (fam, i, j - 1), (fam, i, j + 1))
              if x in by_grid and by_grid[x] in stats]
        own = value(stats[k], focus)
        nv = [value(stats[x], focus) for x in nb]
        out[k] = dict(score=own / 2 + (sum(nv) / len(nv) / 2 if nv else own / 2),
                      neighbors=len(nb), winning=sum(1 for x in nb if stats[x]['ret'] > 0))
    return out


def best(cfgs: list[dict], stats: dict[str, dict], focus: str, zone: dict | None = None, top: int = TOP) -> list[dict]:
    """Las TOP mejores de UN objetivo (con operaciones suficientes en «elegir»), sin repetir. zone: zona (etapa 1)."""
    seen, ranked = set(), []
    for c in cfgs:
        k = key(c)
        if k in seen or k not in stats or not valid(stats[k]):
            continue
        seen.add(k)
        ranked.append((zone[k]['score'] if zone and k in zone else value(stats[k], focus), c))
    ranked.sort(key=lambda x: -x[0])
    return [c for _, c in ranked[:top]]


def best_union(cfgs: list[dict], stats: dict[str, dict], top: int = TOP, with_zones: bool = False) -> list[dict]:
    """p140: las TOP mejores por ganancia + las TOP por win rate + las TOP por consistencia, sin repetir (en ese
    orden). with_zones (etapa 1): cada objetivo ordena por su propia zona."""
    out, seen = [], set()
    for f in OBJECTIVES:
        for c in best(cfgs, stats, f, zones(cfgs, stats, f) if with_zones else None, top):
            if key(c) not in seen:
                seen.add(key(c))
                out.append(c)
    return out


def _improves(cand: dict, base: dict) -> bool:
    """Mejora a su base en ALGÚN objetivo sin empeorar la ganancia."""
    return cand['ret'] >= base['ret'] and any(value(cand, f) > value(base, f) for f in OBJECTIVES)


def improved_filters(bases: list[dict], tried: list[dict], stats: dict[str, dict]) -> dict[str, list[str]]:
    """Etapa 3a: por base, los filtros (de a uno) que la mejoraron, de mejor a peor por retorno."""
    out: dict[str, list[tuple]] = {}
    for b in bases:
        kb = key(b)
        if kb not in stats:
            continue
        for c in tried:
            f = c.get('_filter')
            if not f or '+' in f or f not in FILTERS:
                continue
            kc = key(c)
            base_of = key({**clean(c), **{k: b.get(k, BASE.get(k)) for k in FILTERS[f]}})
            if base_of == kb and kc in stats and valid(stats[kc]) and _improves(stats[kc], stats[kb]):
                out.setdefault(kb, []).append((stats[kc]['ret'], f))
    return {k: [f for _, f in sorted(v, key=lambda x: -x[0])] for k, v in out.items()}
