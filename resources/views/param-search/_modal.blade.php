{{-- Ventana "Buscar configuración" (Estrategias). p140 (D-81): una sola búsqueda (prueba todo). p185 (D-114): enfoques
     a marcar (cada uno guarda sus 10 mejores con su regla), monedas en grupo (interval) o separadas (symbol, 1..5) y una o
     varias temporalidades en los dos. Para una estrategia o para todas (en cola). Requiere _styles y _helpers. --}}
<div class="sb-overlay" id="sbModal" role="dialog" aria-modal="true" aria-labelledby="sbTitle">
    <div class="sb-modal">
        <div class="sb-mh">
            <div><h2 id="sbTitle">🔍 Buscar configuración</h2><p id="sbSub">Cargando…</p></div>
            <button type="button" class="sb-x" onclick="sbClose()" aria-label="Cerrar">✕</button>
        </div>
        <div class="sb-mb" id="sbBody">
            <div id="sbActive" class="sb-alert warn" style="display:none;order:0"></div>
            {{-- p140 (D-81): sin selector de enfoque: en cada etapa pasan las mejores por ganancia, win rate y consistencia --}}
            <div style="order:0">
                <span class="sb-t">Qué se prueba</span>
                <div class="sb-help">Una sola búsqueda, por etapas, con todas las herramientas del formulario de backtest:
                    <b>1)</b> SL y TP (fijos de 0,5 a 5 % con TP de 1 a 6 veces el SL, y automáticos según el ATR), eligiendo zonas
                    que ganan y no picos sueltos; <b>2)</b> break-even, trailing (fijo y ATR) y su activación, y cierre en el TP
                    (70/50/30 %, con o sin trailing para el resto); <b>3)</b> filtros de a uno (régimen, macro H4, volumen, BTC,
                    señal opuesta, duración máxima), juntos los que mejoran, y sus ajustes (ADX, regímenes, volumen).
                    Además: el SL/TP también se prueba con trailing desde el principio; tus configuraciones del
                    <b>historial</b> compiten como una más; un <b>sorteo</b> de 200 configuraciones completas (como la búsqueda
                    vieja) y un <b>refinamiento</b> de las mejores (SL, TP, trailing y break-even vecinos).
                    En cada etapa pasan las mejores por <b>ganancia</b>, por <b>win rate</b> y por <b>consistencia</b>, sin repetir.
                    Al terminar, <b>cada enfoque que marques se queda con sus mejores</b> y las guarda con su nombre.</div>
            </div>
            {{-- p185 (D-114): enfoques; los no marcados no guardan nada. La búsqueda y su tiempo no cambian --}}
            <div style="order:0">
                <span class="sb-t">¿Qué quieres guardar? <span style="text-transform:none;font-weight:400" class="sb-muted" id="sbFocusNote"></span></span>
                <div id="sbFocuses" style="display:flex;flex-direction:column;gap:5px;font-size:12px"></div>
                <div class="sb-help">Todos piden 45 operaciones y ganar al Elegir y en la Validación. Win rate y Drawdown bajo ganan
                    poco: sirven para operar tranquilo.</div>
            </div>
            <div style="order:0">
                <span class="sb-t">Monedas</span>
                <div class="sb-mode" id="sbModes">
                    <button type="button" data-mode="interval"><b>En grupo</b><small>se suman · debe ganar en ¾ de las monedas</small></button>
                    <button type="button" data-mode="symbol"><b>Separadas</b><small>cada moneda por su lado · hasta 5 monedas</small></button>
                </div>
            </div>
            <div id="sbIvBox">
                <span class="sb-t" id="sbIvTitle">Temporalidad</span>
                <div class="sb-seg" id="sbIntervals"></div>
                <div class="sb-help" id="sbIvHelp"></div>
            </div>
            <div id="sbCoinBox">
                <div class="sb-rowh">
                    <span class="sb-t" style="margin:0">Monedas <span style="text-transform:none;font-weight:400" class="sb-muted" id="sbLimits"></span></span>
                    <span id="sbAllNone" style="font-size:11px"><button type="button" class="sb-link" data-all="1">Todas</button> <span class="sb-muted">·</span> <button type="button" class="sb-link" data-all="0">Ninguna</button></span>
                </div>
                <div class="sb-coins" id="sbCoins"></div>
                <div class="sb-help" id="sbCoinHelp"></div>
            </div>
            <div class="sb-rule" id="sbRule" style="order:3"></div>
            <div class="sb-lock" id="sbFixed" style="order:4"></div>
            <div class="sb-est" id="sbEst" style="order:5"></div>
        </div>
        <div class="sb-mf">
            <button type="button" class="sb-btn gray" onclick="sbClose()">Cancelar</button>
            <button type="button" class="sb-btn purple" id="sbStart" onclick="sbStart()">Iniciar búsqueda</button>
        </div>
    </div>
</div>

@push('scripts')
<script>
(function () {
    const URL_OPTIONS = @json(route('strategies.search.options', '__ID__'));
    const URL_START = @json(route('strategies.search.start', '__ID__'));
    const URL_START_ALL = @json(route('strategies.search.start-all'));
    const URL_SHOW = @json(route('strategies.search.show', '__RUN__'));
    const URL_PREVIOUS = @json(route('strategies.search.previous'));   // p146 (D-86)
    const PREFERRED = ['BTCUSDT', 'ETHUSDT', 'SOLUSDT', 'XRPUSDT'];
    let opt = null, target = null, mode = 'interval', ivs = new Set(), coins = new Set(), focuses = new Set();

    const $ = id => document.getElementById(id);
    const short = s => s.replace('USDT', '');
    const union = () => [...new Set(opt.intervals.flatMap(i => opt.symbols[i] || []))].sort();
    const inter = list => list.length ? (opt.symbols[list[0]] || []).filter(c => list.every(i => (opt.symbols[i] || []).includes(c))) : [];
    const ivsFor = cs => cs.length ? opt.intervals.filter(i => cs.every(c => (opt.symbols[i] || []).includes(c))) : [];
    const maxSym = () => mode === 'symbol' ? opt.limits.max_symbols_symbol_mode : Infinity;
    const picked = () => opt.intervals.filter(i => ivs.has(i));
    // en grupo: monedas con datos en TODAS las temporalidades elegidas; separadas: cualquiera con datos
    const available = () => mode === 'interval' ? inter(picked()) : union();
    // p185: temporalidades que se van a probar (separadas: las elegidas donde todas las monedas tienen datos)
    const planned = () => mode === 'interval' ? picked() : picked().filter(i => ivsFor([...coins]).includes(i));

    function render() {
        document.querySelectorAll('#sbModes button').forEach(b => {
            b.classList.toggle('on', b.dataset.mode === mode); b.setAttribute('aria-pressed', b.dataset.mode === mode); });
        // p185 (D-114): enfoques, con lo que escoge cada uno y su regla
        $('sbFocuses').innerHTML = Object.entries(opt.focuses).map(([k, [ic, nm, what, rule]]) =>
            `<label style="display:flex;gap:8px;align-items:baseline;cursor:pointer"><input type="checkbox" data-f="${k}" ${focuses.has(k) ? 'checked' : ''}>
             <span><b>${ic} ${SB.esc(nm)}</b> <span class="sb-muted">· ${SB.esc(what)} · ${SB.esc(rule)}</span></span></label>`).join('');
        $('sbFocusNote').textContent = `(uno o varios · cada uno guarda sus ${opt.focus_top || 10} mejores)`;
        // p140: la regla real de la búsqueda por etapas (tres tramos de los 24 meses); p185: la de cada enfoque
        $('sbRule').innerHTML = `Una configuración se guarda solo si <b>gana al Elegir (meses 1–14)</b> y <b>también en la Validación
            (meses 15–19)</b>, que nunca se usa para elegir, con <b>${opt.limits.min_trades ?? 45} o más operaciones</b>`
            + (mode === 'interval' ? ', en al menos <b>¾ de las monedas</b> elegidas (las métricas son de todas),' : ', en cada moneda por separado,')
            + ` y con <b>+{{ \App\Services\ParamSearchService::MIN_TOTAL_RETURN_PCT }} % o más en los 24 meses</b> (Win rate y Drawdown bajo: sin ese mínimo, con PF ≥ 1,2).`
            + ' Luego cada enfoque marcado se queda con sus mejores. La <b>Prueba final</b> (meses 20–24) se muestra, pero no descarta.';
        const avail = available();
        [...coins].forEach(c => { if (!avail.includes(c)) coins.delete(c); });

        // p185 (D-114): una o varias temporalidades en los dos modos
        const inc = ivsFor([...coins]);
        $('sbIvTitle').textContent = 'Temporalidades (una o varias)';
        $('sbIntervals').innerHTML = opt.intervals.map(i => {
            const n = (opt.symbols[i] || []).length, on = ivs.has(i);
            const note = !n ? 'sin datos' : (mode === 'symbol' && on && coins.size && !inc.includes(i) ? 'sin datos de esas monedas' : n + ' monedas');
            return `<button type="button" class="sb-opt${on ? ' on' : ''}" data-iv="${i}" ${n ? '' : 'disabled'}><b>${SB.LABEL[i] || i}</b><small>${note}</small></button>`;
        }).join('');
        $('sbIvHelp').textContent = !ivs.size ? 'Elige al menos una temporalidad.'
            : (mode === 'interval' ? 'Cada temporalidad elegida se busca con todas las monedas juntas; solo aparecen las monedas con datos en todas.'
                : 'Cada moneda se busca por su lado en cada temporalidad elegida donde tiene datos.');

        const full = coins.size >= maxSym();
        $('sbCoins').innerHTML = !avail.length ? `<span class="sb-muted" style="font-size:11px">${ivs.size ? 'Ninguna moneda tiene datos en todas esas temporalidades.' : 'Elige una temporalidad.'}</span>`
            : avail.map(s => `<button type="button" class="sb-coin${coins.has(s) ? ' on' : ''}" data-c="${s}" ${!coins.has(s) && full ? 'disabled' : ''}>${SB.esc(short(s))}</button>`).join('');
        $('sbLimits').textContent = mode === 'interval' ? `(${coins.size} de ${avail.length})` : `(${coins.size} de máx. ${opt.limits.max_symbols_symbol_mode})`;
        $('sbAllNone').style.display = mode === 'interval' && avail.length ? '' : 'none';
        $('sbCoinHelp').textContent = mode === 'symbol' ? `Al llegar a ${maxSym()}, las demás se bloquean.` : '';
        $('sbIvBox').style.order = 1;
        $('sbCoinBox').style.order = 2;

        const ivList = planned();
        const ok = coins.size > 0 && ivList.length > 0 && focuses.size > 0;
        // p140: estimación por moneda y temporalidad (rango amplio); es aproximada. p185: no cambia con los enfoques
        const bt = coins.size * ivList.length * (opt.tests_per_unit || 1000);
        const mins = Math.max(1, Math.ceil(coins.size * ivList.reduce((a, i) => a + ((opt.minutes_per_coin || {})[i] ?? 1), 0)));
        $('sbEst').style.display = bt ? '' : 'none';
        $('sbEst').innerHTML = `<span>${coins.size} moneda(s) × ${ivList.length} temporalidad(es) × ≈ ${(opt.tests_per_unit || 1000).toLocaleString('es-CO')} pruebas = ≈ ${bt.toLocaleString('es-CO')} backtests (no cambia con los enfoques)</span>
            <b>≈ ${mins < 60 ? mins + ' min' : Math.floor(mins / 60) + ' h ' + (mins % 60) + ' min'}</b>`;
        $('sbStart').disabled = !!(opt.active && !target.all) || !ok;
        $('sbStart').title = !focuses.size ? 'Marca al menos un enfoque' : '';

        document.querySelectorAll('#sbFocuses [data-f]').forEach(b => b.onchange = () => {
            b.checked ? focuses.add(b.dataset.f) : focuses.delete(b.dataset.f); render(); });
        document.querySelectorAll('#sbIntervals button.sb-opt:not([disabled])').forEach(b => b.onclick = () => {
            ivs.has(b.dataset.iv) ? ivs.delete(b.dataset.iv) : ivs.add(b.dataset.iv); render(); });
        document.querySelectorAll('#sbCoins .sb-coin:not([disabled])').forEach(b => b.onclick = () => {
            const c = b.dataset.c; coins.has(c) ? coins.delete(c) : coins.add(c); render(); });
    }

    document.querySelectorAll('#sbModes button').forEach(b => b.onclick = () => {
        if (!opt || mode === b.dataset.mode) return;
        mode = b.dataset.mode;
        if (mode === 'symbol') coins = new Set([...coins].slice(0, opt.limits.max_symbols_symbol_mode));
        render();
    });
    document.querySelectorAll('#sbAllNone [data-all]').forEach(b => b.onclick = () => {
        coins = new Set(b.dataset.all === '1' ? available() : []); render(); });

    async function open(t, optionsId) {
        target = t; opt = null; mode = 'interval'; ivs = new Set(['240']); coins = new Set(); focuses = new Set();
        $('sbTitle').textContent = t.all ? '🔍 Buscar en todas las estrategias' : '🔍 Buscar configuración';
        $('sbSub').textContent = 'Cargando opciones…';
        $('sbStart').textContent = $('sbStart').dataset.label = t.all ? `Buscar en las ${t.all} estrategias` : 'Iniciar búsqueda';
        $('sbStart').disabled = true;
        $('sbModal').classList.add('on');
        try { opt = await SB.api(URL_OPTIONS.replace('__ID__', optionsId)); }
        catch (e) { $('sbSub').textContent = 'No se pudieron cargar las opciones: ' + e.message; return; }

        const what = `una sola búsqueda por etapas (≈ ${(opt.tests_per_unit || 1000).toLocaleString('es-CO')} pruebas por moneda y temporalidad) que guarda las mejores de cada enfoque que marques, con su nombre. No crea nada hasta que tú elijas.`;
        focuses = new Set(opt.focus_default || []);
        $('sbSub').textContent = t.all ? `Una búsqueda por estrategia activa (${t.all}); quedan en cola y corren una tras otra · ${what}` : `${t.name} · ${what}`;
        $('sbFixed').innerHTML = `<div><span>Periodo</span>${opt.limits.months} meses</div><div><span>Comisión</span>${opt.fixed.commission_pct}% por lado</div>
            <div><span>Slippage</span>${opt.fixed.slippage_pct}% por lado</div><div><span>Riesgo</span>${opt.fixed.risk_pct}% por operación</div>`;
        const a = t.all ? null : opt.active;
        $('sbActive').style.display = a ? 'block' : 'none';
        if (a) $('sbActive').innerHTML = `Esta estrategia ya tiene una búsqueda ${a.status === 'queued' ? 'en cola' : 'en curso'}.
            <a href="${URL_SHOW.replace('__RUN__', a.id)}" style="color:#fff;text-decoration:underline">Ver progreso</a>`;
        if (!(opt.symbols['240'] || []).length) { const f = opt.intervals.find(i => (opt.symbols[i] || []).length); ivs = new Set(f ? [f] : []); }
        inter(picked()).filter(s => PREFERRED.includes(s)).forEach(s => coins.add(s));
        render();
    }
    window.sbOpen = (id, name) => open({ id, name }, id);
    window.sbOpenAll = (count, anyStrategyId) => open({ all: count }, anyStrategyId);
    window.sbClose = () => $('sbModal').classList.remove('on');
    $('sbModal').addEventListener('click', e => { if (e.target.id === 'sbModal') sbClose(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') sbClose(); });

    /**
     * p146 (D-86): si ya hay resultados de esa estrategia (o de todas) en las monedas y temporalidades que se van a probar,
     * pregunta: «Sí, borrar y ejecutar» (true) / «No, solo ejecutar» (false) / «Cancelar» (null).
     */
    async function askPrevious(base) {
        let prev;
        try { prev = await SB.api(URL_PREVIOUS, { method: 'POST', body: JSON.stringify({ ...base, strategy: target.all ? null : target.id }) }); }
        catch (e) {   // p149: nunca en silencio (antes se ejecutaba sin preguntar si la consulta fallaba)
            const r = await Swal.fire({ ...SB.SWAL, icon: 'warning', title: 'No se pudo revisar los resultados anteriores',
                html: `${SB.esc(e.message)}<br><br>Puedes ejecutar sin borrar nada, o cancelar e intentarlo de nuevo.`,
                showCancelButton: true, confirmButtonText: 'Ejecutar sin borrar', cancelButtonText: 'Cancelar' });
            return r.isConfirmed ? false : null;
        }
        if (!prev.total) return false;
        const fmt = iso => iso ? new Date(iso).toLocaleDateString('es-CO', { day: '2-digit', month: 'short' }) : '';
        const list = prev.groups.slice(0, 12).map(g => `<li>${target.all ? SB.esc(g.strategy) + ' · ' : ''}${SB.esc(g.coins)} ${SB.esc(SB.LABEL[g.interval] || g.interval)}`
            + ` (#${g.runs.map(Number).join(', #')}, ${fmt(g.run_at)}) · ${g.rows} resultado(s)</li>`).join('')
            + (prev.groups.length > 12 ? `<li>… y ${prev.groups.length - 12} más</li>` : '');
        const r = await Swal.fire({ ...SB.SWAL, icon: 'question', title: 'Ya hay resultados',
            html: `${target.all ? 'Estas estrategias ya tienen' : SB.esc(target.name || 'Esta estrategia') + ' ya tiene'} ${prev.total} resultado(s) en lo que vas a buscar:`
                + `<ul style="text-align:left;margin:10px 0 10px 18px;font-size:13px;list-style:disc">${list}</ul>`
                + '¿Borrar esos resultados anteriores y ejecutar? Queda registro de lo borrado; los backtests ya creados, Paper y Real no se tocan.',
            showDenyButton: true, showCancelButton: true, confirmButtonText: 'Sí, borrar y ejecutar', denyButtonText: 'No, solo ejecutar',
            cancelButtonText: 'Cancelar', confirmButtonColor: '#ef4444', denyButtonColor: '#8B5CF6' });
        return r.isConfirmed ? true : (r.isDenied ? false : null);
    }

    // p148: el botón dice qué está haciendo (antes la ventana quedaba quieta mientras revisaba)
    function busy(txt) { $('sbStart').disabled = !!txt; $('sbStart').textContent = txt || $('sbStart').dataset.label || 'Iniciar búsqueda'; }

    window.sbStart = async function () {
        busy('⏳ Revisando resultados anteriores…');
        const base = { mode, intervals: planned(), symbols: [...coins], focuses: [...focuses] };
        const del = await askPrevious(base);
        if (del === null) { busy(null); return; }   // Cancelar: no se ejecuta nada
        busy(del ? '⏳ Borrando anteriores y lanzando…' : '⏳ Lanzando…');
        const body = JSON.stringify({ ...base, delete_previous: del });
        try {
            if (target.all) {
                const r = await SB.api(URL_START_ALL, { method: 'POST', body });
                const made = Object.values(r.created || {}), skip = Object.entries(r.skipped || {});
                await Swal.fire({ ...SB.SWAL, icon: made.length ? 'success' : 'warning',
                    title: made.length ? `${made.length} búsqueda(s) en cola` : 'No se encoló ninguna búsqueda',
                    html: (made.length ? 'Corren una tras otra: ' + made.map(SB.esc).join(', ') + '.' : '')
                        + (skip.length ? '<br><br><b>Se saltaron:</b><br>' + skip.map(([n, m]) => SB.esc(n) + ': ' + SB.esc(m)).join('<br>') : '') });
                window.location.reload();
            } else {
                const r = await SB.api(URL_START.replace('__ID__', target.id), { method: 'POST', body });
                window.location.href = URL_SHOW.replace('__RUN__', r.run.id);
            }
        } catch (e) {
            Swal.fire({ ...SB.SWAL, icon: 'error', title: 'No se pudo iniciar', text: e.message });
            busy(null);
        }
    };
})();
</script>
@endpush
