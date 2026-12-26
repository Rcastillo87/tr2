@extends('layouts.app')
@section('title', 'Resultados de búsqueda')
@section('header', 'Estrategias y Backtesting')

@section('content')
@include('param-search._styles')
@include('param-search._helpers')
@include('param-search._cards')
{{-- p145 (D-86, dueño 05-dic): resultados de todas las búsquedas juntos, para comparar por estrategia, moneda y
     temporalidad y decidir cuál usar. Reemplaza la página de cada búsqueda y «Búsquedas de esta estrategia». --}}
<style>
    .sb-age { display: inline-block; width: 9px; height: 9px; border-radius: 50%; margin-right: 4px; vertical-align: 0; }
    .sb-age.fresh { background: var(--color-profit); } .sb-age.aging { background: #F59E0B; } .sb-age.stale { background: var(--color-loss); }
    .sb-sel { font-size: 12px; background: var(--color-surface); color: var(--color-text-primary); border: 1px solid var(--color-border-strong); border-radius: 6px; padding: 4px 8px; }
</style>

<div class="flex flex-wrap justify-between items-end gap-3 mb-3">
    <div>
        <h2 style="margin:0;font-size:18px;font-weight:600;color:var(--color-text-primary)">Resultados de búsqueda</h2>
        <p class="sb-muted" style="margin:3px 0 0;font-size:12px">De cada estrategia, moneda y temporalidad cuenta la búsqueda más reciente. Las estrategias pausadas no aparecen.</p>
    </div>
    <a href="{{ route('strategies.index') }}" class="sb-btn gray">← Volver a Estrategias</a>
</div>

<div id="sbBoardFilters" class="flex flex-wrap items-center gap-2 mb-3" style="font-size:12px">
    <label>Estrategia <select id="fStrategy" class="sb-sel"><option value="">Todas</option></select></label>
    <label>Moneda <select id="fSymbol" class="sb-sel"><option value="">Todas</option></select></label>
    <label>Temporalidad <select id="fInterval" class="sb-sel"><option value="">Todas</option></select></label>
</div>

{{-- Búsquedas en cola o en curso: se siguen aquí (antes, en la página de cada búsqueda) --}}
<div id="sbDone" class="mb-2"></div>
<div id="sbActive" class="mb-3"></div>

<div id="sbBoardLabels" class="sb-card mb-3" style="padding:10px 12px;display:none"></div>
<div id="sbBoardLoading" class="sb-card mb-3" style="padding:18px;text-align:center;font-size:13px;color:var(--color-text-secondary)">
    <span class="sb-spin" aria-hidden="true"></span> Cargando resultados…</div>
<div id="sbBoardEmpty" class="sb-alert info mb-3" style="display:none"></div>
{{-- p159 (dueño 18-dic): tarjetas de dos líneas como el Historial de backtests (param-search._cards); mismas funciones --}}
<div id="sbBoardList" style="display:none">
    <div class="hb-grid hb-head" style="padding-top:0;padding-bottom:6px">
        <span>Configuración</span><span>Retorno</span><span>Métricas</span><span>Tramos</span><span>Búsqueda</span><span style="text-align:right">Historial</span>
    </div>
    <div id="sbBoardRows"></div>
</div>
<div id="sbBoardPager" class="flex justify-center items-center gap-4 mt-3" style="font-size:12px"></div>
<div class="sb-foot mt-3" id="sbBoardFoot" style="display:none">
    <div style="font-size:12px;color:var(--color-text-secondary)"><b style="color:#DDD6FE" id="sbBoardSel">0 seleccionadas</b> · se crean en el historial de backtests con sus monedas
        · <button type="button" id="sbBoardAll" class="sb-coin" style="border-style:solid" onclick="sbBoardSelectAll()">Seleccionar las del filtro</button></div>
    <div class="flex gap-2 flex-wrap">
        {{-- p146 (D-86): borrar filas (sueltas o todas las del filtro); los backtests, Paper y Real no se tocan --}}
        <button type="button" class="sb-btn red" id="sbBoardDelete" onclick="sbBoardDelete()" disabled>🗑 Borrar seleccionadas</button>
        <button type="button" class="sb-btn purple" id="sbBoardCreate" onclick="sbBoardCreate()" disabled>💾 Crear en historial</button>
    </div>
</div>
<p class="sb-muted" style="font-size:11px;margin:10px 0 0">
    Orden: primero las que <b>más ganaron en la prueba final</b> (los meses más recientes) · luego retorno total · estrellas · consistencia · menor caída.
    Bandera de la búsqueda: <span class="sb-age fresh"></span>menos de 1 mes · <span class="sb-age aging"></span>de 1 a 3 meses · <span class="sb-age stale"></span>más de 3 meses.
    Desde 1 mes se habilita «↻ Rebuscar»: vuelve a lanzar la búsqueda completa y la reemplaza al terminar.
    Solo se guardan y aparecen las que ganan al elegir y en la validación, con <b>{{ \App\Services\ParamSearchService::MIN_TRADES }} o más operaciones</b> en cada moneda ganadora y <b>+{{ \App\Services\ParamSearchService::MIN_TOTAL_RETURN_PCT }} % o más</b> en el total de 24 meses.
    «Tramos»: retorno al elegir, en la validación y en la prueba final (que cuenta en el total, pero no se le exige ganar).
</p>

@push('scripts')
<script>
(function () {
    const URL_DATA = @json(route('strategies.search.board.data'));
    const URL_BOARD = @json(route('strategies.search.board'));
    const URL_STATUS = @json(route('strategies.search.status', '__RUN__'));
    const URL_ACTIVE = @json(route('strategies.search.board.active'));   // p148: avance liviano
    const URL_CREATED = @json(route('strategies.search.board.created'));   // p204: solo el estado de las que se crean
    const URL_CANCEL = @json(route('strategies.search.cancel', '__RUN__'));
    const URL_CREATE = @json(route('strategies.search.create', '__RUN__'));
    const URL_DELETE = @json(route('strategies.search.board.delete'));   // p146 (D-86)
    const URL_RERUN = @json(route('strategies.search.rerun', '__RUN__'));   // p147 (D-86)
    const RERUN_DAYS = {{ \App\Services\ParamSearchService::RERUN_AFTER_DAYS }};
    const FILTERS = @json($filters);
    const LABELS = @json($labelDefs);   // p139 (D-80): clave => [icono, nombre]
    const SORTS = @json($sortDefs);     // p188 (D-116): botones de orden, sin umbral: clave => [icono, nombre, sentido]
    const SCORE_HELP = @json(\App\Support\SearchLabels::SCORE_HELP);   // p189
    const FOCUS = @json($focusDefs);    // p185 (D-114): enfoque => [icono, nombre, qué escoge, regla]
    const PER_PAGE = 50;
    const CREATE_MAX = {{ \App\Http\Controllers\ParamSearchController::CREATE_MAX_ROWS }};   // p149: el servidor acepta hasta 5 por pedido
    const $ = id => document.getElementById(id);
    let data = null, rows = [], page = 1, labOn = new Set(), focOn = '', selected = new Map(), pending = new Set(), timer = null, open = new Set();
    let active = [], activeTimer = null;

    const short = a => (a || []).map(x => SB.esc(String(x).replace('USDT', ''))).join(', ');
    const fmtDay = iso => iso ? new Date(iso).toLocaleDateString('es-CO', { day: '2-digit', month: 'short', year: '2-digit' }) : '—';
    const key = r => r.run_id + ':' + r.id;
    const AGE_TXT = { fresh: 'menos de 1 mes', aging: 'de 1 a 3 meses: conviene rebuscar', stale: 'más de 3 meses: vencida' };

    function go(change) {   // los filtros viven en la dirección (se conservan al volver)
        const q = new URLSearchParams();
        const f = { ...FILTERS, ...change };
        Object.entries(f).forEach(([k, v]) => { if (v) q.set(k, v); });
        $('sbBoardLoading').style.display = ''; $('sbBoardList').style.display = 'none';   // p149: se ve que está cargando
        window.location.href = URL_BOARD + (q.toString() ? '?' + q : '');
    }
    function selects() {
        const opt = (sel, items, cur) => sel.innerHTML = '<option value="">Todas</option>' + items.map(([v, t]) =>
            `<option value="${SB.esc(v)}"${String(v) === String(cur ?? '') ? ' selected' : ''}>${SB.esc(t)}</option>`).join('');
        opt($('fStrategy'), Object.entries(data.strategies).sort((a, b) => a[1].localeCompare(b[1])), FILTERS.strategy);
        opt($('fSymbol'), data.symbols.map(s => [s, s.replace('USDT', '')]), FILTERS.symbol);
        opt($('fInterval'), data.intervals.map(i => [i, SB.LABEL[i] || i]), FILTERS.interval);
        $('fStrategy').onchange = e => go({ strategy: e.target.value });
        $('fSymbol').onchange = e => go({ symbol: e.target.value });
        $('fInterval').onchange = e => go({ interval: e.target.value });
    }

    // p148: panel de avance como el de la página vieja: barra, backtests hechos, tiempo, etapas, turno y cancelar
    const STEPS = [['datos', 'Cargando velas'], ['busqueda', 'Probando combinaciones'], ['fin', 'Quedándose con las rentables']];
    const mmss = sec => `${Math.floor(sec / 60)}:${String(Math.round(sec % 60)).padStart(2, '0')}`;
    function activeBar() {
        $('sbActive').innerHTML = active.map(s => {
            const title = `<b>${SB.esc(s.strategy || '')}</b> · ${(s.intervals || []).map(i => SB.LABEL[i] || i).join(', ')}`;
            const sub = `${short(s.search_symbols)} · Búsqueda #${s.id}${s.replaces_run_id ? ` (↻ rebúsqueda de #${s.replaces_run_id})` : ''}`;
            const cancel = `<button type="button" class="sb-btn red sm" data-cancel="${s.id}" style="margin-left:auto">Cancelar</button>`;
            if (s.status === 'queued') {
                return `<div class="sb-card" style="padding:10px 14px;margin-bottom:8px;display:flex;flex-wrap:wrap;gap:8px;align-items:center;font-size:13px">
                    <span>🕒 ${title}</span><span class="sb-badge run">En cola · ${s.turn === 1 ? 'la siguiente' : s.turn + '.º en turno'}</span>
                    <span class="sb-muted" style="font-size:12px">${sub} · corre una búsqueda a la vez</span>${cancel}</div>`;
            }
            const el = s.started_at ? Math.max(0, (Date.now() - new Date(s.started_at).getTime()) / 1000) : 0;
            const frac = s.progress_total ? Math.min(1, s.progress_done / s.progress_total) : 0;
            const eta = frac > 0.05 && el > 30 ? ` · faltan ~${Math.max(1, Math.round(el * (1 - frac) / frac / 60))} min` : '';
            const at = STEPS.findIndex(([k]) => k === s.phase);
            const steps = STEPS.map(([k, t], n) => {
                const st = n < at ? 'ok' : (n === at || (at < 0 && n === 0) ? 'now' : 'wait');
                return `<div><span class="sb-${st}">${st === 'ok' ? '✓' : (st === 'now' ? '●' : '○')}</span> ${t}</div>`;
            }).join('');
            return `<div class="sb-card" style="padding:12px 14px;margin-bottom:8px;border-color:#6D28D9">
                <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;font-size:13px">⏳ ${title}
                  <span class="sb-badge run">En curso · ${mmss(el)}</span>${cancel}</div>
                <div class="sb-muted" style="font-size:12px;margin-top:2px">${sub}</div>
                <div class="sb-bar"><i style="width:${Math.max(2, Math.round(frac * 100))}%"></i></div>
                <div style="display:flex;justify-content:space-between;gap:8px;font-size:12px;color:var(--color-text-secondary)">
                  <span>${s.progress_total ? `${s.progress_done.toLocaleString('es-CO')} de ${s.progress_total.toLocaleString('es-CO')} backtests` : 'Preparando…'}${s.progress_note ? ' · ' + SB.esc(s.progress_note) : ''}</span>
                  <span>${Math.round(frac * 100)} %${eta}</span></div>
                <div class="sb-steps" style="grid-template-columns:repeat(3,minmax(0,1fr))">${steps}</div></div>`;
        }).join('');
        document.querySelectorAll('[data-cancel]').forEach(b => b.onclick = () => cancelRun(+b.dataset.cancel));
    }
    // p148: cada 4 s solo el avance (liviano); cuando una termina, aviso y se recarga la tabla
    async function pollActive() {
        clearTimeout(activeTimer);
        let next;
        try { next = (await SB.api(URL_ACTIVE)).active || []; } catch (e) { activeTimer = setTimeout(pollActive, 8000); return; }
        const gone = active.filter(a => !next.some(n => n.id === a.id));
        active = next; activeBar();
        if (gone.length) {
            for (const g of gone) {
                try { finished(await SB.api(URL_STATUS.replace('__RUN__', g.id))); } catch (e) { /* ya no existe */ }
            }
            load();
            return;
        }
        if (active.length) activeTimer = setTimeout(pollActive, 4000);
    }
    function finished(s) {
        const what = `${SB.esc(s.strategy || '')} · ${(s.intervals || []).map(i => SB.LABEL[i] || i).join(', ')}`;
        const html = s.status === 'done'
            ? (s.survivors
                ? `<div class="sb-alert" style="margin-bottom:6px;background:#16331F;border:1px solid #1F5130;color:var(--color-profit)">✓ Terminó: ${what} · ${s.survivors} configuración(es) rentable(s)${s.replaces_run_id ? ` · reemplazó a la #${s.replaces_run_id}` : ''}. La tabla ya las incluye.</div>`
                : `<div class="sb-alert warn" style="margin-bottom:6px">○ Terminó sin configuraciones rentables: ${what}${s.empty_reason ? ' · ' + SB.esc(s.empty_reason) : ''}.</div>`)
            : `<div class="sb-alert err" style="margin-bottom:6px">${s.status === 'cancelled' ? '⏹ Cancelada' : '✗ Falló'}: ${what}${s.error ? ' · ' + SB.esc(s.error) : ''}</div>`;
        $('sbDone').insertAdjacentHTML('afterbegin', html);
    }
    async function cancelRun(id) {
        const ok = await Swal.fire({ ...SB.SWAL, icon: 'warning', title: '¿Cancelar la búsqueda?', text: 'Se detiene en unos segundos y no guarda resultados.',
            showCancelButton: true, confirmButtonText: 'Sí, cancelar', cancelButtonText: 'Seguir', confirmButtonColor: '#ef4444' });
        if (!ok.isConfirmed) return;
        try { await SB.api(URL_CANCEL.replace('__RUN__', id), { method: 'POST' }); } catch (e) { Swal.fire({ ...SB.SWAL, icon: 'error', title: 'Error', text: e.message }); }
        pollActive();
    }

    // p158 (D-94): cumple TODAS las etiquetas elegidas; sin filtro de pérdidas prolongadas (la alerta sigue en la tarjeta)
    // p185 (D-114): si hay un enfoque elegido, que ese enfoque la haya escogido (las de antes no tienen enfoque).
    // p187 (D-116): los botones de orden no filtran: ordenan (sortByScore)
    const passes = r => !focOn || (r.focuses || []).includes(focOn);
    function labelBar(shown) {
        const btn = (on, attr, txt) => `<button type="button" class="sb-coin${on ? ' on' : ''}" ${attr} style="border-style:solid">${txt}</button>`;
        $('sbBoardLabels').style.display = rows.length ? '' : 'none';
        $('sbBoardLabels').innerHTML = `<div style="display:flex;flex-wrap:wrap;gap:6px 10px;align-items:center;font-size:12px;margin-bottom:8px">
            <span class="sb-muted" title="Qué enfoque de la búsqueda la escogió. Las búsquedas de antes no tienen enfoque: se ven en «Todos».">Enfoque:</span>
            ${btn(!focOn, 'data-foc=""', 'Todos')}
            ${Object.entries(FOCUS).map(([k, [ic, nm, what]]) => btn(focOn === k, `data-foc="${k}" title="${SB.esc(what)}"`, `${ic} ${SB.esc(nm)}`)).join('')}</div>
            <div style="display:flex;flex-wrap:wrap;gap:6px 10px;align-items:center;font-size:12px">
            <span class="sb-muted" title="${SB.esc(SCORE_HELP)}">Ordenar por puntaje (el primero que marques pesa un poco más):</span>
            ${Object.entries(SORTS).map(([k, [, , dir]]) => btn(labOn.has(k), `data-lab="${k}" title="${dir === 'menor' ? 'Menor' : 'Mayor'} primero"`,
                SB.esc(SB.sortButton(k, [...labOn], SORTS)))).join('')}
            <span class="sb-muted" style="margin-left:auto">Mostrando ${shown.length} de ${rows.length}</span></div>`;
        document.querySelectorAll('#sbBoardLabels [data-foc]').forEach(b => b.onclick = () => { focOn = b.dataset.foc; page = 1; render(); });
        document.querySelectorAll('#sbBoardLabels [data-lab]').forEach(b => b.onclick = () => {
            labOn.has(b.dataset.lab) ? labOn.delete(b.dataset.lab) : labOn.add(b.dataset.lab); page = 1; render(); });
    }
    // p159: etiquetas y alerta en la línea de abajo de la tarjeta, como el Historial
    // p185 (D-114): «Encontrada por» los enfoques que la escogieron
    const focChips = r => (r.focuses || []).length ? `<span class="sb-muted" style="font-size:11px">Encontrada por:</span>`
        + r.focuses.map(k => FOCUS[k] ? `<span class="hb-lab on">${FOCUS[k][0]} ${SB.esc(FOCUS[k][1])}</span>` : '').join('') : '';
    const labChips = r => (r.labels || []).map(k => LABELS[k] ? `<span class="hb-lab">${LABELS[k][0]} ${SB.esc(LABELS[k][1])}</span>` : '').join('')
        + (r.loss_alert ? `<span class="hb-lab warn">⚠️ ${SB.num(r.summary.loss_streak, 0)} meses seguidos perdiendo</span>` : '');
    const dupNote = r => r.dups.length ? `<span class="sb-dup">≡ también ${r.dups.map(SB.esc).join(', ')} (mismo resultado)</span>` : '';
    const stars = m => `<span class="sb-stars" style="color:${SB.starColor(m.rating)}">${SB.stars(m.rating)}</span> <b style="color:${SB.starColor(m.rating)}">${SB.num(m.rating, 1)}</b>`;
    const AGE_COLOR = { fresh: 'var(--color-profit)', aging: '#F59E0B', stale: 'var(--color-loss)' };
    const runCell = r => `<span title="${SB.esc(AGE_TXT[r.age] || '')}"><span class="hb-dot" style="background:${AGE_COLOR[r.age] || AGE_COLOR.fresh}"></span>#${r.run_id} · ${fmtDay(r.run_at)}</span>`
        + `<span class="sb-sub">${r.age_days === null ? '' : (r.age_days === 0 ? 'hoy' : 'hace ' + r.age_days + ' d')}`
        + (r.period ? ` · <span title="${SB.esc((r.period.segments || []).map((s, i) => ['Elegir', 'Validación', 'Prueba final'][i] + ': ' + s).join(' · '))}">${SB.esc(r.period.total)}</span>` : '') + '</span>'
        + (r.outdated ? '<span class="sb-sub" style="color:#FBBF24">⚠️ el código de la estrategia cambió después: vuelve a buscar</span>' : '')
        + ((r.changed || []).length ? `<span class="sb-sub" style="color:#FBBF24;white-space:normal">⚠️ parámetros de la estrategia cambiados: ${r.changed.map(SB.esc).join(' · ')}. El backtest se crea con los de la búsqueda.</span>` : '');
    // p147 (D-86): ↻ Rebuscar la búsqueda completa; se habilita al cumplir 1 mes; mientras corre, «rebuscando…»
    function rerunBtn(r) {
        if (r.rerun_by) return `<span class="sb-sub" style="color:#9DC0F2">↻ rebuscando (#${r.rerun_by})…</span>`;
        const left = Math.max(1, RERUN_DAYS - (r.age_days || 0));
        return r.can_rerun
            ? `<button type="button" class="sb-btn gray sm" data-rerun="${r.run_id}" style="margin-top:4px" title="Vuelve a lanzar la búsqueda #${r.run_id} completa">↻ Rebuscar</button>`
            : `<button type="button" class="sb-btn gray sm" disabled style="margin-top:4px;opacity:.45" title="Se habilita cuando la búsqueda cumpla 1 mes">↻ en ${left} d</button>`;
    }
    // p159: tramos con barras, como el Historial (Elegir · Validación · Prueba final; la prueba final solo si existe)
    const SEGS = [['is', 'Elegir'], ['oos', 'Validación'], ['test', 'Prueba final']];
    const segs = r => {
        const max = Math.max(0.01, ...SEGS.map(([k]) => Math.abs(r[k]?.ret ?? 0)));
        return SEGS.filter(([k]) => r[k]).map(([k, name]) => `<div class="hb-bar"><span class="sb-muted">${name}</span>`
            + `<span><i style="width:${Math.max(2, Math.round(Math.abs(r[k].ret ?? 0) / max * 100))}%;background:${(r[k].ret ?? 0) >= 0 ? 'var(--color-profit)' : 'var(--color-loss)'}"></i></span>`
            + `<b class="${SB.cls(r[k].ret)}" style="text-align:right">${SB.pct(r[k].ret)}</b></div>`).join('')
        // N-03: operaciones que abrieron en un tramo y cerraron en el siguiente; solo si hay alguna
        + (r.cross > 0 ? `<span class="sb-sub" title="Abrieron en un tramo y cerraron en el siguiente: no se cuentan en ninguno de los dos para no mezclar tramos.">${r.cross} cruza${r.cross === 1 ? '' : 'n'} un corte (no cuenta${r.cross === 1 ? '' : 'n'})</span>` : '');
    };
    // p159: las monedas van en la línea del nombre; con varias, el detalle por moneda se despliega debajo
    function coinsCell(r) {
        if (r.coins.length < 2) return '';
        const det = open.has(key(r)) ? Object.entries(r.detail || {}).filter(([s]) => r.coins.includes(s)).map(([s, d]) =>
            `<span class="sb-sub">${SB.esc(s.replace('USDT', ''))}: <b class="${SB.cls(d.ret)}">${SB.pct(d.ret)}</b> · PF ${SB.num(d.pf)} · ${d.n} op. · DD ${SB.num(d.dd, 1)}%</span>`).join('') : '';
        return `<button type="button" class="sb-sub" data-open="${key(r)}" style="background:none;border:0;padding:0;color:#9DC0F2;cursor:pointer">${open.has(key(r)) ? '▾' : '▸'} detalle por moneda</button>${det}`;
    }
    function createdBadge(r) {
        const c = r.created, id = c ? parseInt(c.backtest_id, 10) : NaN;
        if (c && c.status === 'done') return id > 0 ? `<a class="sb-badge ok" href="${data.history_url}/${r.strategy_id}#bt-${id}" title="Ver en el historial">✓ Historial #${id} ↗</a>` : '<span class="sb-badge ok">✓ Creado</span>';
        if (c && c.status === 'running') return c.phase === 'queued' ? '<span class="sb-badge run">En cola…</span>' : '<span class="sb-badge run">Creando…</span>';
        if (c && c.status === 'deleted') return `<span class="sb-badge early" title="Su backtest se borró del historial: puedes volver a crearla.">Backtest${id > 0 ? ' #' + id : ''} borrado · disponible</span>`;
        if (c && c.status === 'error') return `<span class="sb-badge no" title="${SB.esc(c.error)}">✗ No se creó · reintentar</span>`;
        if (pending.has(key(r))) return '<span class="sb-badge run">En cola…</span>';
        return '';
    }
    const canPick = r => r.creatable && !r.outdated && !(r.created && ['done', 'running'].includes(r.created.status)) && !pending.has(key(r));

    // p189 (D-116): por puntaje (SB.scores con los valores del servidor, SearchLabels::sortValues) entre lo que se ve con
    // los filtros; el sort es estable: a igualdad, y sin nada marcado, queda el orden de siempre (Prueba final).
    let scoreOf = new Map();
    function sortByScore(shown) {
        const labs = SB.withFinal([...labOn]);   // p190: con la Prueba final de última
        scoreOf = new Map();
        if (!labs.length) return;
        SB.scores(shown.map(r => r.sortv), labs).forEach((s, i) => scoreOf.set(shown[i], s));
        shown.sort((a, b) => scoreOf.get(b).score - scoreOf.get(a).score);
    }
    const scoreChip = r => { const t = SB.scoreText(scoreOf.get(r), SORTS); return t ? `<span class="hb-lab on" title="${SB.esc(SCORE_HELP)}">${SB.esc(t)}</span>` : ''; };
    function render() {
        const shown = rows.filter(passes);
        sortByScore(shown);   // p189 (D-116)
        labelBar(shown);
        const pages = Math.max(1, Math.ceil(shown.length / PER_PAGE));
        page = Math.min(page, pages);
        const list = shown.slice((page - 1) * PER_PAGE, page * PER_PAGE);
        $('sbBoardEmpty').style.display = list.length ? 'none' : 'block';
        $('sbBoardEmpty').innerHTML = rows.length ? (focOn && !rows.some(r => (r.focuses || []).includes(focOn))
                ? `<b>Ningún resultado de ${SB.esc(FOCUS[focOn] ? FOCUS[focOn][1] : focOn)}.</b> Las búsquedas de antes no tienen enfoque (se ven en «Todos»); lanza una búsqueda con ese enfoque marcado.`
                : '<b>Ninguna configuración cumple los filtros elegidos.</b> Quita alguno para ver más.')
            : '<b>No hay resultados con estos filtros.</b> Prueba con otra estrategia, moneda o temporalidad, o lanza una búsqueda desde Estrategias.';
        $('sbBoardList').style.display = list.length ? '' : 'none';
        $('sbBoardFoot').style.display = rows.length ? '' : 'none';
        // p159 (dueño 18-dic): una tarjeta por configuración, con el diseño del Historial; Win rate y Sharpe en «Métricas»
        $('sbBoardRows').innerHTML = list.map(r => {
            const m = r.summary, k = key(r), on = selected.has(k);
            return `<div class="hb-row ${r.age || 'fresh'}${on ? ' sel' : ''}">
              <div class="hb-grid">
                <div style="font-size:12px">
                  <label class="hb-pick"><input type="checkbox" class="sb-chk" data-k="${k}" aria-label="Elegir configuración" ${on ? 'checked' : ''}>
                    <span><b style="color:var(--color-text-primary)">${SB.esc(r.strategy)}</b>
                    <span class="sb-sub">${short(r.coins)} · ${SB.LABEL[r.interval] || SB.esc(r.interval)} · ${r.months} m · ${r.run_mode === 'symbol' ? 'por moneda' : 'varias monedas'}</span></span></label>
                  ${coinsCell(r)}
                  ${stars(m)}
                </div>
                <div><b class="${SB.cls(m.total_return_pct)}" style="font-size:17px">${SB.pct(m.total_return_pct)}</b>
                  <span class="sb-sub">${SB.pct(m.avg_monthly_pnl, 2)} / mes · ${r.months} meses</span></div>
                <div class="hb-kv">
                  <span>Consistencia</span><span>${SB.num(m.consist_pct, 0)}%${m.active_months ? ` · ${m.positive_active_months ?? 0}/${m.active_months}` : ''}</span>
                  <span>PF</span><span class="${SB.pfCls(m.profit_factor)}">${SB.num(m.profit_factor)}</span>
                  <span title="Caída máxima con la operación abierta (la peor del periodo)">DD máx</span><span>${SB.num(m.max_drawdown_floating_pct ?? m.max_drawdown_pct, 1)}%</span>
                  <span>Trades</span><span>${m.total_trades.toLocaleString('es-CO')}</span>
                  <span>Win rate</span><span>${SB.num(m.win_rate, 0)}%</span>
                  <span>Sharpe</span><span>${SB.num(m.sharpe_ratio)}</span>
                  <span title="Edge por operación, por cada 1 % de riesgo: retorno total ÷ operaciones ÷ riesgo por operación (con 1 % es el mismo número). Verde ≥ 0.70 % (etiqueta «Edge alto»), ámbar 0.30–0.69 %, rojo &lt; 0.30 %">Edge</span><span class="hb-edge ${r.edge?.level || ''}">${r.edge?.pct == null ? '—' : SB.num(r.edge.pct) + ' %'}</span>
                </div>
                <div>${segs(r)}</div>
                <div style="font-size:11px">${runCell(r)}</div>
                <div style="display:flex;flex-direction:column;align-items:flex-end;gap:6px">${createdBadge(r)}${rerunBtn(r)}</div>
              </div>
              <div class="hb-bot">${SB.cfgTags(r.cfg)}${SB.metaTags(r)}${dupNote(r)}<span style="flex:1"></span>${scoreChip(r)}${focChips(r)}${labChips(r)}</div>
            </div>`;
        }).join('');
        $('sbBoardPager').innerHTML = pages > 1 ? `<button type="button" class="sb-btn gray sm" data-pg="${page - 1}" ${page <= 1 ? 'disabled' : ''}>« Anterior</button>
            <span class="sb-muted">Página ${page} de ${pages}</span>
            <button type="button" class="sb-btn gray sm" data-pg="${page + 1}" ${page >= pages ? 'disabled' : ''}>Siguiente »</button>` : '';
        document.querySelectorAll('[data-pg]').forEach(b => b.onclick = () => { page = +b.dataset.pg; render(); window.scrollTo(0, 0); });
        document.querySelectorAll('[data-rerun]').forEach(b => b.onclick = () => rerun(+b.dataset.rerun));
        document.querySelectorAll('[data-open]').forEach(b => b.onclick = () => { open.has(b.dataset.open) ? open.delete(b.dataset.open) : open.add(b.dataset.open); render(); });
        document.querySelectorAll('.sb-chk[data-k]').forEach(c => c.onchange = () => {
            const r = rows.find(x => key(x) === c.dataset.k);
            c.checked && r ? selected.set(c.dataset.k, r) : selected.delete(c.dataset.k); render(); });
        [...selected.keys()].forEach(k => { if (!rows.some(x => key(x) === k)) selected.delete(k); });
        const creatable = [...selected.values()].filter(canPick).length;
        $('sbBoardSel').textContent = selected.size === 1 ? '1 seleccionada' : selected.size + ' seleccionadas';
        $('sbBoardAll').textContent = `Seleccionar las ${shown.length} del filtro`;
        $('sbBoardCreate').textContent = creatable ? `💾 Crear ${creatable} en historial` : '💾 Crear en historial';
        $('sbBoardCreate').disabled = !creatable;
        $('sbBoardDelete').textContent = selected.size ? `🗑 Borrar seleccionadas (${selected.size})` : '🗑 Borrar seleccionadas';
        $('sbBoardDelete').disabled = !selected.size;
    }

    // p204: arma las filas de SearchResultsBoard::compact (lo común de cada búsqueda llega una sola vez)
    function unpack(d) {
        const zip = (keys, vals) => Object.fromEntries(keys.map((k, i) => [k, vals[i]]));
        return d.rows.map(([id, run_id, interval, coins, cfg, [is, oos, test], summary, sortv, [pct, level], extra]) => {
            const { cfg: common, ...run } = d.runs[run_id], seg = v => v === false ? null : { ret: v };
            return { ...run, id, run_id, interval, coins, creatable: true, cfg: { ...common, ...cfg }, is: seg(is), oos: seg(oos), test: seg(test),
                summary: zip(d.cols.summary, summary), sortv: zip(d.cols.sortv, sortv), edge: { pct, level }, dups: [], ...extra };
        });
    }

    async function load() {
        clearTimeout(timer);
        const q = new URLSearchParams(Object.entries(FILTERS).filter(([, v]) => v));
        if (!data) $('sbBoardLoading').style.display = '';   // p149: indicador mientras llegan los datos
        try { data = await SB.api(URL_DATA + (q.toString() ? '?' + q : '')); }
        catch (e) { $('sbBoardLoading').style.display = 'none'; $('sbBoardEmpty').style.display = 'block'; $('sbBoardEmpty').textContent = 'No se pudieron cargar los resultados: ' + e.message; return; }
        $('sbBoardLoading').style.display = 'none';
        rows = unpack(data);
        active = data.active || []; selects(); activeBar(); render();
        if (active.length) { clearTimeout(activeTimer); activeTimer = setTimeout(pollActive, 4000); }
        pending.clear();   // lo recién leído ya trae el estado de las pedidas
        watchCreated();
    }
    // p204: mientras se crean backtests se consulta solo su estado, no la tabla entera; nada si la pestaña no se ve
    const creating = () => rows.filter(r => pending.has(key(r)) || (r.created && r.created.status === 'running'));
    function watchCreated(ms = 6000) { clearTimeout(timer); if (creating().length) timer = setTimeout(pollCreated, ms); }
    async function pollCreated() {
        const wait = creating();
        if (!wait.length) return;
        if (document.hidden) return watchCreated();
        const q = new URLSearchParams([...new Set(wait.map(r => r.run_id))].slice(0, 200).map(id => ['runs[]', id]));
        try {
            const { created } = await SB.api(URL_CREATED + '?' + q);
            wait.forEach(r => { if (created[r.run_id]) { r.created = created[r.run_id][r.id] || null; pending.delete(key(r)); } });
            render();
        } catch (e) { /* sin respuesta: se reintenta */ }
        watchCreated();
    }

    window.sbBoardCreate = async function () {
        const picked = [...selected.values()].filter(canPick);   // p146: se pueden elegir todas; se crean las que se pueden crear
        const ok = await Swal.fire({ ...SB.SWAL, icon: 'question', title: 'Crear en el historial',
            html: `Se correrán y guardarán <b>${picked.length}</b> backtest(s), cada uno con sus monedas, por el mismo camino que la pantalla de Backtesting.<br><br>No se implementan en Paper: eso lo decides en el historial.`,
            showCancelButton: true, confirmButtonText: 'Crear', cancelButtonText: 'Volver' });
        if (!ok.isConfirmed) return;
        $('sbBoardCreate').disabled = true;
        const byRun = {};
        picked.forEach(r => (byRun[r.run_id] ??= []).push(r));
        const errors = [];
        for (const [run, all] of Object.entries(byRun)) {   // por búsqueda, de a CREATE_MAX (lo que acepta el servidor)
            for (let i = 0; i < all.length; i += CREATE_MAX) {
                const list = all.slice(i, i + CREATE_MAX);
                try {
                    await SB.api(URL_CREATE.replace('__RUN__', run), { method: 'POST', body: JSON.stringify({ rows: list.map(r => r.id) }) });
                    list.forEach(r => pending.add(key(r)));
                } catch (e) { errors.push(`#${run}: ${e.message}`); }
            }
        }
        selected.clear();
        Swal.fire({ ...SB.SWAL, icon: errors.length ? 'warning' : 'success', title: errors.length ? 'Algunas no se pudieron crear' : 'En cola',
            html: errors.length ? errors.map(SB.esc).join('<br>') : 'Se crean en segundo plano; el estado se actualiza aquí solo.', timer: errors.length ? undefined : 4000 });
        render(); watchCreated(3000);
    };

    async function rerun(runId) {
        const r = rows.find(x => x.run_id === runId);
        const n = rows.filter(x => x.run_id === runId).length;
        const ok = await Swal.fire({ ...SB.SWAL, icon: 'question', title: `↻ Rebuscar la búsqueda #${runId}`,
            html: `Se vuelve a lanzar <b>completa</b>: ${SB.esc(r ? r.strategy : '')}, las mismas monedas y temporalidades, con el código y los parámetros actuales de la estrategia.<br><br>`
                + `Al terminar: lo que <b>sigue cumpliendo</b> se actualiza con sus métricas nuevas, lo que <b>ya no cumple</b> se borra (queda registro) y lo <b>nuevo</b> se agrega.`
                + ` Hoy muestra ${n} resultado(s) en esta pantalla.<br><br>Si falla o la cancelas, la búsqueda anterior queda igual. Backtests, Paper y Real no se tocan.`,
            showCancelButton: true, confirmButtonText: '↻ Rebuscar', cancelButtonText: 'Cancelar' });
        if (!ok.isConfirmed) return;
        try {
            const res = await SB.api(URL_RERUN.replace('__RUN__', runId), { method: 'POST' });
            Swal.fire({ ...SB.SWAL, icon: 'success', title: 'En cola', text: res.message, timer: 4000 });
        } catch (e) { Swal.fire({ ...SB.SWAL, icon: 'error', title: 'No se pudo rebuscar', text: e.message }); }
        load();
    }

    // p146 (D-86): todas las filas que cumplen los filtros (todas las páginas), no solo las de la página que se ve
    window.sbBoardSelectAll = function () {
        const shown = rows.filter(passes);
        const all = shown.every(r => selected.has(key(r)));
        shown.forEach(r => all ? selected.delete(key(r)) : selected.set(key(r), r));
        render();
    };
    window.sbBoardDelete = async function () {
        const picked = [...selected.values()];
        const strategies = new Set(picked.map(r => r.strategy_id)).size, coins = new Set(picked.flatMap(r => r.coins)).size;
        const withBt = picked.filter(r => r.created && r.created.status === 'done').length;
        const ok = await Swal.fire({ ...SB.SWAL, icon: 'warning', title: `¿Borrar ${picked.length} resultado(s)?`,
            html: `${picked.length} resultado(s) de ${strategies} estrategia(s) en ${coins} moneda(s).<br><br>`
                + `Se borran de la búsqueda y queda registro (quién, cuándo, métricas y configuración). `
                + (withBt ? `<b>${withBt}</b> ya tienen backtest: el backtest no se borra y sigue en el Historial. ` : '')
                + 'Paper y Real no se tocan.<br><br>Si una búsqueda se queda sin resultados, se borra entera.',
            showCancelButton: true, confirmButtonText: 'Sí, borrar', cancelButtonText: 'Cancelar', confirmButtonColor: '#ef4444' });
        if (!ok.isConfirmed) return;
        $('sbBoardDelete').disabled = true;
        try {
            const r = await SB.api(URL_DELETE, { method: 'POST', body: JSON.stringify({ items: picked.map(x => ({ run: x.run_id, row: String(x.id) })) }) });
            selected.clear();
            Swal.fire({ ...SB.SWAL, icon: 'success', title: 'Borrados', timer: 3500,
                html: `${r.rows} resultado(s) borrados${r.runs_deleted ? ` · ${r.runs_deleted} búsqueda(s) quedaron vacías y se borraron` : ''}`
                    + `${r.skipped ? ` · ${r.skipped} no se pudieron (búsqueda en curso o ya borrada)` : ''}.` });
        } catch (e) { Swal.fire({ ...SB.SWAL, icon: 'error', title: 'No se pudo borrar', text: e.message }); }
        load();
    };

    load();
})();
</script>
@endpush
@endsection
