#!/usr/bin/env python3
"""
Opción A de tendencias largas (dueño, 30-nov): comparación CONTROLADA de la salida actual contra «cierre parcial en el TP».

Cada config de Paper/Real se prueba en backtest con TODO igual (moneda, temporalidad, periodo, capital, comisiones,
entradas, filtros, SL, TP y break-even, y las mismas velas cargadas una vez); solo cambia qué pasa al tocar el TP:
  actual   los parámetros de la config tal cual (el TP cierra todo)
  pNN      el TP cierra NN % (30, 50 y 70 por defecto); el SL del resto pasa a la entrada y el resto sigue con trailing:
           el de la config si ya tiene (igual que hoy, desde la entrada); si no, k × ATR(14) detrás del mejor precio
           (k = --trail-atr, 2,5 por defecto) SOLO para el resto, después del parcial: antes del TP todo es como hoy.
Periodo: el de la pantalla de backtest (D-58/D-70: 24 meses completos). Solo lee la base y no cambia ninguna config;
nada de lo que opera cambia (el cierre parcial existe solo en el backtest). Proceso aparte, prioridad mínima, una config
a la vez (como compare_levels.py y compare_exits.py).

Uso (desde python-engine/):
  venv/bin/python tools/analysis/compare_partial.py [--configs 70,74] [--pcts 30,50,70] [--months 24] [--trail-atr 2.5]
                                                    [--json-out /root/x.json]
Código de salida: 0 = comparación hecha · 2 = no se pudo comparar.
"""
from __future__ import annotations

import argparse
import asyncio
import json
import os
import sys
from datetime import date, datetime, timedelta, timezone

sys.path.insert(0, os.getcwd())

from tools.analysis.compare_levels import (ROWS, SCORED, SKIP_KEYS, as_dict, better, fmt, load_configs,  # noqa: E402
                                           params_key, summarize)

DEFAULT_PCTS = (30, 50, 70)


def variant_names(pcts) -> tuple[str, ...]:
    return ('actual',) + tuple(f'p{int(p)}' for p in pcts)


def label(name: str) -> str:
    return 'Actual' if name == 'actual' else f'TP {name[1:]} %'


def variant_payloads(cfg: dict, start: str, end: str, trail_atr: float, pcts=DEFAULT_PCTS) -> dict[str, dict]:
    """Las pruebas de una config: idénticas salvo el % que se cierra en el TP (y el trailing del resto)."""
    p = {k: v for k, v in as_dict(cfg['params']).items() if k not in SKIP_KEYS}
    base = dict(p, strategy=cfg.get('display_name') or f"config #{cfg['id']}", symbol=cfg['symbol'],
                interval=str(cfg['interval']), start_date=start, end_date=end, walk_forward=False,
                monthly_breakdown=True)
    out = {'actual': base}
    for pct in pcts:
        v = dict(base, tp1_close_pct=float(pct))
        if not base.get('trailing_mode'):
            v.update(trailing_mode='atr', trailing_atr_mult=trail_atr, trailing_after_tp1=True)
        out[f'p{int(pct)}'] = v
    return out


def best(metric: str, s: dict[str, dict], names) -> str:
    """Variante que gana la métrica ('' sin datos; varias empatadas: separadas por '/')."""
    vals = {n: s[n][metric] for n in names if s[n].get(metric) is not None}
    if not vals:
        return ''
    top = min(vals.values()) if metric == 'drawdown_pct' else max(vals.values())
    return '/'.join(label(n) for n, v in vals.items() if abs(float(v) - float(top)) < 1e-9)


def config_report(cfg: dict, s: dict[str, dict], names, trailing_note: str, warnings: list[str]) -> str:
    lines = [f"\n=== Config #{cfg['id']} · {cfg.get('display_name') or ''} · {cfg['symbol']} {cfg['interval']}"
             f"{'' if cfg.get('active', True) else ' · (inactiva)'} · parámetros {params_key(as_dict(cfg['params']))}"
             f" · resto: {trailing_note}",
             f"{'':34}" + ''.join(f'{label(n):>12}' for n in names) + '  Mejor']
    for k, text in ROWS:
        w = best(k, s, names) if k in SCORED else ''
        lines.append(f'{text:34}' + ''.join(f'{fmt(s[n][k]):>12}' for n in names) + f'  {w}')
    for n in names:
        lines.append(f'Motivos de salida {label(n):>9}: ' + (', '.join(f'{k} {v}' for k, v in s[n]['salidas'].items()) or '—'))
    for w in dict.fromkeys(warnings):
        lines.append(f'  {w}')
    return '\n'.join(lines)


def overall(rows: list[dict], names) -> dict:
    """Por métrica: contra «actual», cuántas configs gana cada %; y cuál es la mejor en cada config. Por moneda: retornos."""
    vs_actual = {n: {k: dict(gana=0, pierde=0, empate=0, sin_dato=0) for k in SCORED} for n in names if n != 'actual'}
    mejor = {k: {n: 0 for n in names} for k in SCORED}
    by_symbol: dict[str, dict] = {}
    for r in rows:
        for n in vs_actual:
            for k in SCORED:
                w = better(k, r['actual'][k], r[n][k])   # 'auto' = gana el %, 'fijo' = gana actual
                vs_actual[n][k][{'auto': 'gana', 'fijo': 'pierde', '=': 'empate', None: 'sin_dato'}[w]] += 1
        for k in SCORED:
            vals = {n: r[n][k] for n in names if r[n].get(k) is not None}
            if vals:
                top = min(vals.values()) if k == 'drawdown_pct' else max(vals.values())
                for n, v in vals.items():
                    if abs(float(v) - float(top)) < 1e-9:
                        mejor[k][n] += 1
        b = by_symbol.setdefault(r['symbol'], dict(configs=0, **{n: 0.0 for n in names}))
        b['configs'] += 1
        for n in names:
            b[n] = round(b[n] + float(r[n]['retorno_pct'] or 0), 2)
    return dict(contra_actual=vs_actual, mejor=mejor, por_moneda=by_symbol)


def overall_report(ov: dict, names, n: int, start: str, end: str, trail_atr: float) -> str:
    lines = [f"\n=== Resumen: {n} config(s) · {start} → {end} · resto con el trailing de la config o {trail_atr:g}×ATR"]
    for k, text in ROWS:
        if k not in SCORED:
            continue
        lines.append(f'{text}:')
        for v in names:
            if v == 'actual':
                continue
            c = ov['contra_actual'][v][k]
            lines.append(f"  {label(v):9} contra actual: gana en {c['gana']}, pierde en {c['pierde']}, empate {c['empate']}"
                         + (f", sin dato {c['sin_dato']}" if c['sin_dato'] else ''))
        lines.append('  la mejor en cada config: ' + ', '.join(f'{label(v)} {ov["mejor"][k][v]}' for v in names))
    lines.append('Por moneda (suma de retornos de sus configs, %):')
    for sym, b in sorted(ov['por_moneda'].items()):
        lines.append(f"  {sym:12} {b['configs']} config(s) · " + ' · '.join(f'{label(v)} {b[v]:g}' for v in names))
    lines.append('Nota: backtest del pasado; ninguna config cambia por esto (decide el dueño). El cierre parcial existe '
                 'solo en el backtest: Paper y Real no lo tienen.')
    return '\n'.join(lines)


def simulate_all(payloads: dict[str, dict], data, start, end) -> tuple[dict[str, dict], list[str]]:
    """Todas las variantes sobre LAS MISMAS velas (cada una con su copia)."""
    from dataclasses import replace

    from api.v1.backtest import BacktestRequest, _simulate
    out, warnings = {}, list(data.warnings)
    for k, p in payloads.items():
        w: list[str] = []
        out[k] = _simulate(BacktestRequest(**p), replace(data, df=data.df.copy()), start, end, w)
        warnings += w
    return out, warnings


async def run_all(cfg: dict, payloads: dict[str, dict]) -> tuple[dict[str, dict], list[str]]:
    from api.v1.backtest import BacktestRequest, load_backtest_data, parse_range
    from db import close_pools, get_pool
    r0 = BacktestRequest(**payloads['actual'])
    start, end = parse_range(r0.start_date, r0.end_date)
    pool = await get_pool('backtest')
    try:
        data = await load_backtest_data(pool, r0.symbol, r0.interval, start, end, macro=r0.macro_trend_filter,
                                        data_broker=r0.data_broker, btc_macro=r0.btc_trend_filter)
    finally:
        await close_pools()
    return simulate_all(payloads, data, start, end)


def parse_pcts(text: str) -> tuple[int, ...] | None:
    try:
        pcts = tuple(dict.fromkeys(int(x) for x in text.split(',') if x.strip()))
    except ValueError:
        return None
    return pcts if pcts and all(0 < p < 100 for p in pcts) else None


def main(argv=None, loader=load_configs, runner=run_all, today: date | None = None) -> int:
    ap = argparse.ArgumentParser(description='Tendencias largas: salida actual vs cierre parcial en el TP (misma config y velas)')
    ap.add_argument('--configs', help='ids de paper_strategy_configs separados por coma (por defecto: todas)')
    ap.add_argument('--pcts', default=','.join(str(p) for p in DEFAULT_PCTS), help='%% que se cierra en el TP (1-99)')
    ap.add_argument('--months', type=int, default=24, help='meses completos (D-58: 24)')
    ap.add_argument('--trail-atr', type=float, default=2.5, help='trailing por ATR del resto, para las configs sin trailing')
    ap.add_argument('--json-out')
    a = ap.parse_args(argv)
    if a.trail_atr <= 0:
        print('--trail-atr debe ser mayor que 0')
        return 2
    pcts = parse_pcts(a.pcts)
    if pcts is None:
        print('--pcts: enteros entre 1 y 99 separados por coma (ej. 30,50,70)')
        return 2
    names = variant_names(pcts)
    ids = [int(x) for x in a.configs.split(',')] if a.configs else None
    from cli.param_search import low_priority, ui_period
    low_priority()
    s_dt, e_dt = ui_period(a.months, today or datetime.now(timezone.utc).date())
    start, end = s_dt.date().isoformat(), (e_dt - timedelta(days=1)).date().isoformat()
    cfgs = asyncio.run(loader(ids))
    if not cfgs:
        print('No hay configs para comparar')
        return 2
    print(f'Comparando {len(cfgs)} config(s), una a la vez y en baja prioridad · {start} → {end} · '
          f'cierre en el TP: {", ".join(f"{p} %" for p in pcts)}')
    rows, failed = [], []
    for cfg in cfgs:
        payloads = variant_payloads(cfg, start, end, a.trail_atr, pcts)
        p = as_dict(cfg['params'])
        note = (f"trailing de la config ({p.get('trailing_mode')})" if p.get('trailing_mode')
                else f'trailing {a.trail_atr:g}×ATR desde el parcial')
        try:
            res, warns = asyncio.run(runner(cfg, payloads))
        except Exception as e:   # una config que no corre no frena las demás
            failed.append(cfg['id'])
            print(f"\n=== Config #{cfg['id']}: no se pudo probar ({str(e)[:200]})")
            continue
        s = {k: summarize(res[k], str(cfg['interval'])) for k in names}
        print(config_report(cfg, s, names, note, warns), flush=True)
        rows.append(dict(id=cfg['id'], name=cfg.get('display_name'), symbol=cfg['symbol'], interval=str(cfg['interval']),
                         active=cfg.get('active', True), params_key=params_key(p), trailing=note, **s))
    if not rows:
        return 2
    ov = overall(rows, names)
    print(overall_report(ov, names, len(rows), start, end, a.trail_atr))
    if failed:
        print(f"No se pudieron probar: {', '.join('#' + str(i) for i in failed)}")
    if a.json_out:
        with open(a.json_out, 'w', encoding='utf-8') as fh:
            json.dump(dict(start=start, end=end, months=a.months, pcts=list(pcts), trail_atr=a.trail_atr, rows=rows,
                           overall=ov, failed=failed), fh, ensure_ascii=False, default=str, indent=1)
    return 0


if __name__ == '__main__':
    sys.exit(main())
