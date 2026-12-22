"""
p151 (D-87) — Auditoría de cobertura de la búsqueda. Dueño 06-dic: «no quiero tomar una configuración pensando que es
la mejor si hay muchas más que no se probaron».

Para UNA estrategia, moneda y temporalidad compara:
  · la búsqueda tal como corre en la pantalla (cli/param_search.staged_plan: etapas, historial, sorteo, refinamiento);
  · una búsqueda COMPLETA de la parte que más pesa: todos los SL/TP de la cuadrícula × los 4 break-even × sin trailing o
    cada trailing con cada activación (≈ 10.000), y a las 50 mejores (por «elegir») sus filtros de a uno y el cierre
    parcial en el TP.
Pregunta: ¿la búsqueda encuentra lo mejor de la completa, o algo muy cerca? Se mira con la MISMA regla de la pantalla
(gana al elegir Y en la validación, ≥ 45 operaciones, +16 % en 24 meses, D-89; orden: gana la prueba final → retorno) y con
la que usa la búsqueda para elegir (solo el tramo «elegir»).

No escribe nada en la base (solo lee velas, la estrategia y el historial de backtests). Prioridad mínima.
Uso (desde python-engine/):
  venv/bin/python cli/search_audit.py --strategy "Reversión a la Media" --symbol 1000PEPEUSDT --interval 240 \
      [--json /ruta/informe.json]
"""
import argparse
import asyncio
import hashlib
import json
import os
import sys
import time
from datetime import datetime

sys.path.insert(0, os.getcwd())

import cli.param_search as ps  # noqa: E402
from cli import staged_search as ss  # noqa: E402

FILTER_TOP = 50          # a las mejores de la completa (por «elegir») se les prueban filtros y cierre parcial
TOP_K = 10               # «las 10 mejores» para la cobertura


def core_grid() -> list[dict]:
    """Todos los SL/TP × break-even × (sin trailing | cada trailing × cada activación), sin repetir."""
    out, seen = [], set()
    for b in ss._grid1():
        for be in ss.BES:
            base = ss._with_be(b, be)
            for tr in ss.TRAILINGS:
                for act in ((ss.ACTIVATION,) + ss.ACTIVATIONS if tr else (ss.ACTIVATION,)):
                    c = ss._with_trailing(base, tr, act)
                    if ss.key(c) not in seen:
                        seen.add(ss.key(c))
                        out.append(c)
    return out


class Lab:
    """Evalúa configuraciones de UNA moneda y temporalidad (tres tramos) y guarda cada una una sola vez."""

    def __init__(self, name, code, scfg, sym, iv, start, cuts, end, split_idx, log=print):
        self.name, self.code, self.scfg, self.sym, self.iv = name, code, scfg, sym, iv
        self.start, self.cuts, self.end, self.split_idx = start, cuts, end, split_idx
        self.store: dict = {}      # clave -> (elegir, validar, completo, prueba final)
        self.cfg: dict = {}        # clave -> configuración
        self.log, self.t0, self.n = log, time.time(), 0

    def run(self, cfgs: list[dict], label: str = '') -> None:
        todo, seen = [], set()
        for c in cfgs:
            k = ss.key(c)
            if k not in self.store and k not in seen:
                seen.add(k)
                todo.append(ss.clean(c))
        for i in range(0, len(todo), 200):
            part = todo[i:i + 200]
            out = ps.evaluate_segments(self.name, self.code, self.scfg, self.sym, self.iv, part, self.start, self.cuts, self.end)
            for j, segs, full in out or []:
                k = ss.key(part[j])
                self.store[k] = (segs[0], segs[1], full, segs[2])
                self.cfg[k] = part[j]
            self.n += len(part)
            el = time.time() - self.t0
            self.log(f"  {label}: {min(i + 200, len(todo))}/{len(todo)} · total {self.n} pruebas · {el / 60:.1f} min")

    def stats(self, cfgs: list[dict]) -> dict:
        out = {}
        for c in cfgs:
            v = self.store.get(ss.key(c))
            if v is not None:
                out[ss.key(c)] = ss.choose_stats([v], self.split_idx)
        return out


def rows_of(lab: Lab, keys) -> list[dict]:
    """Por configuración: tramos, total (suma mensual, como la pantalla), operaciones y si la pantalla la mostraría."""
    out = []
    for k in keys:
        if k not in lab.store:
            continue
        choose, val, full, test = lab.store[k]
        total = round(sum(x or 0.0 for x in full['m']), 2)
        st = ss.choose_stats([lab.store[k]], lab.split_idx)
        shown = ps.accept(choose, val, full) is None and total >= ps.MIN_TOTAL_RETURN_PCT
        out.append(dict(key=k, cfg=lab.cfg[k], elegir=ps.seg_view(choose)['ret'], validacion=ps.seg_view(val)['ret'],
                        final=ps.seg_view(test)['ret'], total=total, n=full['n'], pf=full['pf'], dd=full.get('ddf', full['dd']),
                        elegir_valida=ss.valid(st), elegir_score=st['ret'], shown=shown))
    return out


def board_order(rows: list[dict]) -> list[dict]:
    """El orden de la pantalla (p176, D-107): más ganancia en la prueba final → retorno total (las que mostraría)."""
    return sorted([r for r in rows if r['shown']], key=lambda r: (r['final'], r['total']), reverse=True)


def choose_order(rows: list[dict]) -> list[dict]:
    """Lo que ve la búsqueda al elegir: ganancia en «elegir» (con operaciones suficientes)."""
    return sorted([r for r in rows if r['elegir_valida']], key=lambda r: r['elegir_score'], reverse=True)


def short(cfg: dict) -> str:
    c = cfg
    sl = f"SL ATR×{c['sl_atr_mult']}" if c.get('sl_level_mode') == 'atr' else f"SL {c['sl_pct']:g}%"
    tp = (f"TP {c['tp_r_mult']:g}R" if c.get('tp_level_mode') == 'r' else f"TP ATR×{c['tp_atr_mult']:g}") \
        if c.get('sl_level_mode') == 'atr' else f"TP {c['tp_pct']:g}%"
    tr = (f"trail ATR×{c['trailing_atr_mult']:g}" if c['trailing_mode'] == 'atr' else f"trail {c['trailing_distance_pct']:g}%") \
        + f" act {c['trailing_activation_buffer_pct']:g}" if c.get('trailing_mode') else 'sin trail'
    be = 'sin BE' if float(c.get('be_pct', 99)) >= 99 and float(c.get('be_r_mult', 20)) >= 20 else 'BE'
    f = [n for n in ('regime_filter', 'macro_trend_filter', 'volume_filter', 'btc_trend_filter', 'close_on_opposite') if c.get(n)]
    if int(c.get('max_duration') or 0):
        f.append(f"dur {c['max_duration']}")
    if float(c.get('tp1_close_pct', 100)) < 100:
        f.append(f"parcial {c['tp1_close_pct']:g}%")
    return ' · '.join([sl, tp, be, tr] + [x.replace('_filter', '').replace('_', ' ') for x in f])


def compare(staged: list[dict], full: list[dict]) -> dict:
    """Informe: lo mejor de cada una por la regla de la pantalla y por la de elegir; cobertura de las 10 mejores."""
    sk = {r['key'] for r in staged}
    fb, sb = board_order(full), board_order(staged)
    fc, sc = choose_order(full), choose_order(staged)
    top = fb[:TOP_K]
    rank = next((i + 1 for i, r in enumerate(fb) if sb and r['key'] == sb[0]['key']), None)
    return dict(
        pruebas=dict(busqueda=len(staged), completa=len(full)),
        pantalla=dict(mejor_completa=fb[0] if fb else None, mejor_busqueda=sb[0] if sb else None,
                      puesto_de_la_mejor_de_la_busqueda_en_la_completa=rank,
                      brecha_total=round(fb[0]['total'] - sb[0]['total'], 2) if fb and sb else None,
                      top10_cubiertas=sum(1 for r in top if r['key'] in sk), top10=len(top),
                      mostrables=dict(busqueda=len(sb), completa=len(fb))),
        elegir=dict(mejor_completa=fc[0] if fc else None, mejor_busqueda=sc[0] if sc else None,
                    brecha_elegir=round(fc[0]['elegir_score'] - sc[0]['elegir_score'], 2) if fc and sc else None,
                    top10_cubiertas=sum(1 for r in fc[:TOP_K] if r['key'] in sk)),
    )


def run_staged(lab: Lab, history: list, regime: bool, regimes: list, salt: int) -> list[str]:
    """La búsqueda de la pantalla (por moneda) sobre esta moneda y temporalidad; devuelve las claves que probó."""
    unit = (lab.iv, (lab.sym,))
    tried = set()

    def evaluate_stage(stage, cands):
        cs = cands.get(unit, [])
        tried.update(ss.key(c) for c in cs)
        lab.run(cs, f'búsqueda · etapa {stage}')

    ps.staged_plan([unit], evaluate_stage, lambda u, cfgs: lab.stats(cfgs), regime, regimes,
                   seeds=ps.seeds_for([unit], history), salt=salt)
    return list(tried)


def run_full(lab: Lab, regime: bool) -> list[str]:
    """La completa: núcleo (SL/TP × BE × trailing × activación) y, a las FILTER_TOP mejores, filtros y cierre parcial."""
    core = core_grid()
    lab.run(core, 'completa · núcleo')
    best = [r['cfg'] for r in choose_order(rows_of(lab, [ss.key(c) for c in core]))[:FILTER_TOP]]
    extra = ss.stage3a(best, regime) + ss.stage2c(best)
    lab.run(extra, 'completa · filtros y cierre parcial')
    return [ss.key(c) for c in core + extra]


def text(rep: dict, head: str) -> str:
    def line(r):
        if not r:
            return '—'
        return (f"total {r['total']:+.1f} % · elegir {r['elegir']:+.1f} · validación {r['validacion']:+.1f} · final {r['final']:+.1f}"
                f" · PF {r['pf']} · caída {r['dd']} % · {r['n']} op. · {short(r['cfg'])}")
    p, e = rep['pantalla'], rep['elegir']
    return '\n'.join([
        head,
        f"Pruebas: búsqueda {rep['pruebas']['busqueda']} · completa {rep['pruebas']['completa']}",
        f'— Con la regla de la pantalla (gana al elegir y en la validación, {ps.MIN_TRADES}+ operaciones, '
        f'+{ps.MIN_TOTAL_RETURN_PCT:g} %, orden: gana la final → retorno):',
        f"  mejor de la completa: {line(p['mejor_completa'])}",
        f"  mejor de la búsqueda: {line(p['mejor_busqueda'])}",
        f"  la de la búsqueda está en el puesto {p['puesto_de_la_mejor_de_la_busqueda_en_la_completa']} de la completa"
        f" · brecha en el total: {p['brecha_total']} pp · de las {p['top10']} mejores de la completa, la búsqueda probó "
        f"{p['top10_cubiertas']} · mostrables: búsqueda {p['mostrables']['busqueda']}, completa {p['mostrables']['completa']}",
        '— Con lo que ve la búsqueda al elegir (ganancia en el primer 60 %):',
        f"  mejor de la completa: {line(e['mejor_completa'])}",
        f"  mejor de la búsqueda: {line(e['mejor_busqueda'])}",
        f"  brecha en «elegir»: {e['brecha_elegir']} pp · de las 10 mejores de la completa, la búsqueda probó {e['top10_cubiertas']}",
    ])


async def history_for(strategy: str, interval: str) -> list:
    import asyncpg
    c = await asyncpg.connect(ps.dsn())
    try:
        rows = await c.fetch(
            """SELECT b.id, b."interval" AS iv, b.symbols::text AS symbols, b.config_params::text AS cfg FROM backtests b
               JOIN strategies s ON s.id = b.strategy_id WHERE s.name = $1 AND b."interval" = $2 ORDER BY b.id DESC LIMIT 500""",
            strategy, interval)
    finally:
        await c.close()
    return [(r['id'], str(r['iv']), set(json.loads(r['symbols'] or '[]')), json.loads(r['cfg'] or '{}')) for r in rows]


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument('--strategy', required=True)
    ap.add_argument('--symbol', required=True)
    ap.add_argument('--interval', required=True, choices=ps.ALLOWED_INTERVALS)
    ap.add_argument('--months', type=int, default=24)
    ap.add_argument('--json', help='guarda el informe completo en este archivo')
    a = ap.parse_args()
    ps.low_priority()
    strat = asyncio.run(ps.strategies_from_db(names=[a.strategy]))
    if not strat:
        print(f"No existe la estrategia «{a.strategy}».", file=sys.stderr)
        return 2
    name, code, scfg = strat[0]
    start, end = ps.ui_period(a.months)
    cuts = ps.segment_cuts(start, end)
    end_n = ps.naive_utc(end)
    asyncio.run(ps.load_data([a.symbol], [a.interval], start, end))
    if ps.DATA.get((a.symbol, a.interval)) is None:
        print(f"Sin velas de {a.symbol} {a.interval}.", file=sys.stderr)
        return 2
    mk = ps.month_keys(start, end_n)
    split_idx = sum(1 for k in mk if datetime.strptime(k, '%Y-%m') < ps.naive_utc(cuts[0]))
    lab = Lab(name, code, scfg, a.symbol, a.interval, start, cuts, end_n, split_idx)
    history = asyncio.run(history_for(name, a.interval))
    salt = int(hashlib.md5(f"auditoria|{name}|{a.symbol}|{a.interval}".encode()).hexdigest()[:8], 16)
    t0 = time.time()
    staged_keys = run_staged(lab, history, ps.regime_useful(code), ps.strategy_regimes(code), salt)
    t1 = time.time()
    full_keys = run_full(lab, ps.regime_useful(code))
    rep = compare(rows_of(lab, staged_keys), rows_of(lab, full_keys))
    rep.update(estrategia=name, moneda=a.symbol, temporalidad=a.interval, periodo=[str(start), str(end)],
               minutos=dict(busqueda=round((t1 - t0) / 60, 1), completa=round((time.time() - t1) / 60, 1)))
    print('\n' + text(rep, f"== Auditoría de cobertura · {name} · {a.symbol} · {a.interval} · "
                           f"búsqueda {rep['minutos']['busqueda']} min · completa {rep['minutos']['completa']} min"))
    if a.json:
        with open(a.json, 'w', encoding='utf-8') as fh:
            json.dump(rep, fh, ensure_ascii=False, indent=1, default=str)
        print(f"Informe: {a.json}")
    return 0


if __name__ == '__main__':
    sys.exit(main())
