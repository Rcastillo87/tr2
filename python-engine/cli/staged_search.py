"""
Búsqueda por etapas (dueño, 30-nov; p132). En lugar de sortear 40 combinaciones con todo al azar, cada etapa prueba
TODAS las opciones de su parte y pasa a la siguiente solo con las mejores. Todas eligen SOLO con el tramo «elegir»
(primer 60 %); la validación y la prueba final no cambian (cli/param_search.py: accept, symbol/interval_mode_rows).

  1  SL y TP en cuadrícula (fijos 5×4 y automáticos 3×3), sin gestión ni filtros. Se elige por ZONA: la puntuación
     propia junto con la de sus vecinos de la cuadrícula (un paso de SL o de TP). Un pico rodeado de pérdidas es suerte.
  2a gestión: break-even (sin / mitad del TP / al ganar lo que arriesga) × trailing (sin / ATR 2 / ATR 3 / fijo 1,5 %).
  2b cierre en el TP (D-73): 70 / 50 / 30 % en las que tienen trailing (sin trailing no tiene sentido partir).
  3a filtros, de a uno: régimen (si la estrategia limita regímenes), macro, volumen, BTC, duración máxima, señal opuesta.
  3b juntos los filtros que mejoraron a cada una.
Pasan TOP las mejores de cada etapa. El enfoque decide cómo se ordena: ganancia = retorno; win rate = % de ganadas con
PF ≥ 1,2; consistencia = % de meses positivos.

Puro (sin base ni motor): tests/Forensic/staged_search_test.py.
"""
from __future__ import annotations

import json

TOP = 3
STAGE_MIN_TRADES = 18          # mínimo en «elegir» (≈ 60 % de las 30 operaciones de 24 meses) para poder ordenar
WR_MIN_PF = 1.2
SL_GRID = (1.0, 1.5, 2.0, 2.5, 3.0)          # SL fijo (%)
R_GRID = (1.5, 2.0, 3.0, 4.0)                # TP = R × SL
ATR_SL_GRID = (1.5, 2.0, 2.5)                # SL automático: veces el ATR
ATR_R_GRID = (1.5, 2.0, 3.0)                 # TP automático: veces el SL
NO_BE_PCT, NO_BE_R = 99.0, 20.0              # «sin break-even» (como la búsqueda de siempre)
TRAILINGS = (None, ('atr', 2.0), ('atr', 3.0), ('fixed', 1.5))
PARTIALS = (70.0, 50.0, 30.0)
MAX_DURATION_BARS = 48
STAGES = ('1', '2a', '2b', '3a', '3b')

BASE = dict(be_pct=NO_BE_PCT, trailing_mode=None, trailing_atr_mult=2.0, trailing_distance_pct=1.0,
            trailing_activation_buffer_pct=0.0, regime_filter=False, macro_trend_filter=False, volume_filter=False,
            volume_filter_period=20, volume_filter_mult=1.2, max_duration=0, max_duration_profit=False,
            close_on_opposite=False, regime_adx_trending=25.0, regime_adx_ranging=20.0, regime_ambiguous_as='RANGING',
            btc_trend_filter=False, tp1_close_pct=100.0)


def key(cfg: dict) -> str:
    """Identidad de una configuración (sin la marca de cuadrícula)."""
    return json.dumps({k: v for k, v in cfg.items() if not k.startswith('_')}, sort_keys=True)


def clean(cfg: dict) -> dict:
    return {k: v for k, v in cfg.items() if not k.startswith('_')}


# ─────────────────────────────── etapas ───────────────────────────────

def stage1() -> list[dict]:
    """Cuadrícula de SL/TP: 20 fijas + 9 automáticas, sin gestión ni filtros. _grid = (familia, i, j) para las zonas."""
    out = []
    for i, sl in enumerate(SL_GRID):
        for j, r in enumerate(R_GRID):
            out.append(dict(BASE, sl_pct=sl, tp_pct=round(sl * r, 2), _grid=('fixed', i, j)))
    for i, k in enumerate(ATR_SL_GRID):
        for j, r in enumerate(ATR_R_GRID):
            # sl_pct / tp_pct de respaldo (sin ATR), como el formulario
            out.append(dict(BASE, sl_pct=2.0, tp_pct=round(2.0 * r, 2), sl_level_mode='atr', sl_atr_mult=k,
                            sl_min_pct=0.8, sl_max_pct=5.0, be_r_mult=NO_BE_R, tp_level_mode='r', tp_r_mult=r,
                            _grid=('auto', i, j)))
    return out


def _with_be(cfg: dict, be: str) -> dict:
    """be: 'none' | 'half' (a la mitad del TP) | 'r1' (al ganar lo que arriesga)."""
    c = clean(cfg)
    if c.get('sl_level_mode') == 'atr':
        c['be_r_mult'] = {'none': NO_BE_R, 'half': round(c.get('tp_r_mult', 2.0) / 2, 2), 'r1': 1.0}[be]
    else:
        c['be_pct'] = {'none': NO_BE_PCT, 'half': round(c['tp_pct'] / 2, 2), 'r1': c['sl_pct']}[be]
    return c


def _with_trailing(cfg: dict, tr) -> dict:
    c = dict(cfg)
    c['trailing_mode'] = tr[0] if tr else None
    c['trailing_atr_mult'] = tr[1] if tr and tr[0] == 'atr' else 2.0
    c['trailing_distance_pct'] = tr[1] if tr and tr[0] == 'fixed' else 1.0
    c['trailing_activation_buffer_pct'] = 0.5 if tr else 0.0
    return c


def stage2a(bases: list[dict]) -> list[dict]:
    return [_with_trailing(_with_be(b, be), tr) for b in bases for be in ('none', 'half', 'r1') for tr in TRAILINGS]


def stage2b(bases: list[dict]) -> list[dict]:
    return [dict(clean(b), tp1_close_pct=p) for b in bases if b.get('trailing_mode') for p in PARTIALS]


FILTERS = ('regime_filter', 'macro_trend_filter', 'volume_filter', 'btc_trend_filter', 'max_duration', 'close_on_opposite')


def _with_filter(cfg: dict, f: str) -> dict:
    c = clean(cfg)
    if f == 'max_duration':
        c['max_duration'] = MAX_DURATION_BARS
    else:
        c[f] = True
    c['_filter'] = f
    return c


def stage3a(bases: list[dict], regime: bool) -> list[dict]:
    return [_with_filter(b, f) for b in bases for f in FILTERS if regime or f != 'regime_filter']


def stage3b(bases: list[dict], improved: dict[str, list[str]]) -> list[dict]:
    """Cada base con TODOS los filtros que la mejoraron por separado (si fueron 2 o más)."""
    out = []
    for b in bases:
        fs = improved.get(key(b), [])
        if len(fs) >= 2:
            c = clean(b)
            for f in fs:
                c = _with_filter(c, f)
            c['_filter'] = '+'.join(fs)
            out.append(c)
    return out


# ─────────────────────────────── puntuación ───────────────────────────────

def choose_stats(entries: list[tuple], split_idx: int) -> dict:
    """«Elegir» sumado de una o varias monedas. entries: (elegir, validar, completo, prueba final) por moneda;
    split_idx: cuántos meses del periodo caen en «elegir» (para la consistencia)."""
    n = sum(e[0]['n'] for e in entries)
    wins = sum(e[0].get('wins', 0) for e in entries)
    gp = sum(e[0]['gp'] for e in entries)
    gl = sum(e[0]['gl'] for e in entries)
    pnl = sum(e[0]['pnl'] for e in entries)
    months = None
    for e in entries:
        m = [x or 0.0 for x in e[2]['m'][:split_idx]]
        months = m if months is None else [a + b for a, b in zip(months, m)]
    months = months or []
    return dict(n=n, k=len(entries), wins=wins, pf=(gp / gl) if gl > 0 else (99.0 if gp > 0 else 0.0),
                ret=pnl / (10000.0 * max(1, len(entries))) * 100,
                pos=(sum(1 for x in months if x > 0) / len(months) * 100) if months else 0.0)


def value(st: dict, focus: str) -> float:
    """Lo que ordena el enfoque (más es mejor). Win rate: con PF < 1,2 queda por debajo de cualquiera que lo cumpla."""
    if focus == 'wr':
        return (st['wins'] / st['n'] * 100) if st['n'] and st['pf'] >= WR_MIN_PF else st['pf'] - 100
    if focus == 'cons':
        return st['pos'] + st['ret'] / 1000   # desempate por retorno
    return st['ret']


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
    """Las TOP mejores (con operaciones suficientes en «elegir»), sin repetir. zone: puntuación de zona (etapa 1)."""
    seen, ranked = set(), []
    for c in cfgs:
        k = key(c)
        if k in seen or k not in stats or not valid(stats[k]):
            continue
        seen.add(k)
        ranked.append((zone[k]['score'] if zone and k in zone else value(stats[k], focus), c))
    ranked.sort(key=lambda x: -x[0])
    return [c for _, c in ranked[:top]]


def improved_filters(bases: list[dict], tried: list[dict], stats: dict[str, dict], focus: str) -> dict[str, list[str]]:
    """Etapa 3a: por base, los filtros que la mejoraron (mayor puntuación y con operaciones suficientes)."""
    out: dict[str, list[str]] = {}
    for b in bases:
        kb = key(b)
        if kb not in stats:
            continue
        for c in tried:
            f = c.get('_filter')
            if not f or '+' in f:
                continue
            kc = key(c)
            base_of = key({**clean(c), **({'max_duration': b['max_duration']} if f == 'max_duration' else {f: b[f]})})
            if base_of == kb and kc in stats and valid(stats[kc]) and value(stats[kc], focus) > value(stats[kb], focus):
                out.setdefault(kb, []).append(f)
    return out
