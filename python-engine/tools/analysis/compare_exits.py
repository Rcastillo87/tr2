#!/usr/bin/env python3
"""
Opción B de tendencias largas (dueño, 30-nov): comparación CONTROLADA de la salida actual contra «sin TP, solo trailing».

Cada config de Paper/Real se prueba dos veces en backtest con TODO igual (moneda, temporalidad, periodo, capital,
comisiones, entradas, filtros, SL y break-even, y las mismas velas cargadas una vez); solo cambia la salida:
  actual      los parámetros de la config tal cual (TP como hoy)
  tendencia   sin TP (no cierra al tocarlo) y con trailing: el de la config si ya tiene; si no, trailing por ATR
              (SL a k × ATR(14) detrás del mejor precio; k = --trail-atr, 2,5 por defecto)
Periodo: el de la pantalla de backtest (D-58/D-70: 24 meses completos). Solo lee la base y no cambia ninguna config;
nada de lo que opera cambia. Proceso aparte, prioridad mínima, una config a la vez (como compare_levels.py, C6-07).

Uso (desde python-engine/):
  venv/bin/python tools/analysis/compare_exits.py [--configs 70,74] [--months 24] [--trail-atr 2.5] [--json-out /root/x.json]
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

VARIANTS = ('actual', 'tendencia')
LABELS = {'actual': 'Actual', 'tendencia': 'Tendencia'}
NO_TP_PCT = 99.0            # TP a 99 % (el máximo que acepta el pedido; el motor no acepta «sin TP»): en la práctica nunca se toca
TP_KEYS = ('tp_level_mode', 'tp_r_mult', 'tp_atr_mult', 'sl_tp_mode')


def variant_payloads(cfg: dict, start: str, end: str, trail_atr: float) -> dict[str, dict]:
    """Las dos pruebas de una config: idénticas salvo la salida (TP y trailing)."""
    p = {k: v for k, v in as_dict(cfg['params']).items() if k not in SKIP_KEYS}
    base = dict(p, strategy=cfg.get('display_name') or f"config #{cfg['id']}", symbol=cfg['symbol'],
                interval=str(cfg['interval']), start_date=start, end_date=end, walk_forward=False,
                monthly_breakdown=True)
    trend = {k: v for k, v in base.items() if k not in TP_KEYS}
    if base.get('sl_tp_mode') == 'atr' and 'sl_level_mode' not in base:
        trend['sl_level_mode'] = 'atr'   # el modo viejo combinado ponía el SL por ATR: se conserva el SL
    trend.update(tp_pct=NO_TP_PCT, tp_level_mode='fixed')
    if not base.get('trailing_mode'):
        trend.update(trailing_mode='atr', trailing_atr_mult=trail_atr)
    return {'actual': base, 'tendencia': trend}


def config_report(cfg: dict, s: dict[str, dict], trailing_note: str, warnings: list[str]) -> str:
    a, t = s['actual'], s['tendencia']
    lines = [f"\n=== Config #{cfg['id']} · {cfg.get('display_name') or ''} · {cfg['symbol']} {cfg['interval']}"
             f"{'' if cfg.get('active', True) else ' · (inactiva)'} · parámetros {params_key(as_dict(cfg['params']))}"
             f" · tendencia: {trailing_note}",
             f"{'':34}{'Actual':>12}{'Tendencia':>12}  Mejor"]
    for k, label in ROWS:
        w = better(k, a[k], t[k]) if k in SCORED else ''
        w = {'fijo': 'actual', 'auto': 'tendencia'}.get(w, w)
        lines.append(f"{label:34}{fmt(a[k]):>12}{fmt(t[k]):>12}  {w or ''}")
    lines.append('Motivos de salida  actual:    ' + (', '.join(f'{k} {v}' for k, v in a['salidas'].items()) or '—'))
    lines.append('                   tendencia: ' + (', '.join(f'{k} {v}' for k, v in t['salidas'].items()) or '—'))
    for w in dict.fromkeys(warnings):
        lines.append(f'  {w}')
    return '\n'.join(lines)


def overall(rows: list[dict]) -> dict:
    out = {k: dict(tendencia=0, actual=0, empate=0, sin_dato=0) for k in SCORED}
    by_symbol: dict[str, dict] = {}
    for r in rows:
        for k in SCORED:
            w = better(k, r['actual'][k], r['tendencia'][k])
            out[k][{'auto': 'tendencia', 'fijo': 'actual', '=': 'empate', None: 'sin_dato'}[w]] += 1
        b = by_symbol.setdefault(r['symbol'], dict(configs=0, actual_retorno=0.0, tendencia_retorno=0.0))
        b['configs'] += 1
        b['actual_retorno'] = round(b['actual_retorno'] + float(r['actual']['retorno_pct'] or 0), 2)
        b['tendencia_retorno'] = round(b['tendencia_retorno'] + float(r['tendencia']['retorno_pct'] or 0), 2)
    return dict(por_metrica=out, por_moneda=by_symbol)


def overall_report(ov: dict, n: int, start: str, end: str, trail_atr: float) -> str:
    lines = [f"\n=== Resumen: {n} config(s) · {start} → {end} · tendencia: sin TP + trailing de la config o "
             f"{trail_atr:g}×ATR"]
    for k, label in ROWS:
        if k in SCORED:
            c = ov['por_metrica'][k]
            lines.append(f"{label:20} gana tendencia en {c['tendencia']}, actual en {c['actual']}, empate {c['empate']}"
                         + (f", sin dato {c['sin_dato']}" if c['sin_dato'] else ''))
    lines.append('Por moneda (suma de retornos de sus configs, %):')
    for sym, b in sorted(ov['por_moneda'].items()):
        lines.append(f"  {sym:12} {b['configs']} config(s) · actual {b['actual_retorno']:g} · tendencia "
                     f"{b['tendencia_retorno']:g}")
    lines.append('Nota: backtest del pasado; ninguna config cambia por esto (decide el dueño).')
    return '\n'.join(lines)


def simulate_pair(payloads: dict[str, dict], data, start, end) -> tuple[dict[str, dict], list[str]]:
    """Las dos variantes sobre LAS MISMAS velas (cada una con su copia)."""
    from dataclasses import replace

    from api.v1.backtest import BacktestRequest, _simulate
    out, warnings = {}, list(data.warnings)
    for k in VARIANTS:
        w: list[str] = []
        out[k] = _simulate(BacktestRequest(**payloads[k]), replace(data, df=data.df.copy()), start, end, w)
        warnings += w
    return out, warnings


async def run_pair(cfg: dict, payloads: dict[str, dict]) -> tuple[dict[str, dict], list[str]]:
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
    return simulate_pair(payloads, data, start, end)


def main(argv=None, loader=load_configs, runner=run_pair, today: date | None = None) -> int:
    ap = argparse.ArgumentParser(description='Tendencias largas: salida actual vs sin TP + trailing (misma config y velas)')
    ap.add_argument('--configs', help='ids de paper_strategy_configs separados por coma (por defecto: todas)')
    ap.add_argument('--months', type=int, default=24, help='meses completos (D-58: 24)')
    ap.add_argument('--trail-atr', type=float, default=2.5, help='trailing por ATR para las configs sin trailing')
    ap.add_argument('--json-out')
    a = ap.parse_args(argv)
    if a.trail_atr <= 0:
        print('--trail-atr debe ser mayor que 0')
        return 2
    ids = [int(x) for x in a.configs.split(',')] if a.configs else None
    from cli.param_search import low_priority, ui_period
    low_priority()
    s_dt, e_dt = ui_period(a.months, today or datetime.now(timezone.utc).date())
    start, end = s_dt.date().isoformat(), (e_dt - timedelta(days=1)).date().isoformat()
    cfgs = asyncio.run(loader(ids))
    if not cfgs:
        print('No hay configs para comparar')
        return 2
    print(f'Comparando {len(cfgs)} config(s), una a la vez y en baja prioridad · {start} → {end}')
    rows, failed = [], []
    for cfg in cfgs:
        payloads = variant_payloads(cfg, start, end, a.trail_atr)
        p = as_dict(cfg['params'])
        note = (f"trailing de la config ({p.get('trailing_mode')})" if p.get('trailing_mode')
                else f'trailing {a.trail_atr:g}×ATR')
        try:
            res, warns = asyncio.run(runner(cfg, payloads))
        except Exception as e:   # una config que no corre no frena las demás
            failed.append(cfg['id'])
            print(f"\n=== Config #{cfg['id']}: no se pudo probar ({str(e)[:200]})")
            continue
        s = {k: summarize(res[k], str(cfg['interval'])) for k in VARIANTS}
        print(config_report(cfg, s, note, warns), flush=True)
        rows.append(dict(id=cfg['id'], name=cfg.get('display_name'), symbol=cfg['symbol'], interval=str(cfg['interval']),
                         active=cfg.get('active', True), params_key=params_key(p), trailing=note, **s))
    if not rows:
        return 2
    ov = overall(rows)
    print(overall_report(ov, len(rows), start, end, a.trail_atr))
    if failed:
        print(f"No se pudieron probar: {', '.join('#' + str(i) for i in failed)}")
    if a.json_out:
        with open(a.json_out, 'w', encoding='utf-8') as fh:
            json.dump(dict(start=start, end=end, months=a.months, trail_atr=a.trail_atr, rows=rows, overall=ov,
                           failed=failed), fh, ensure_ascii=False, default=str, indent=1)
    return 0


if __name__ == '__main__':
    sys.exit(main())
