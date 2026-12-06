{{-- Ventana "Buscar configuración" (Estrategias). p140 (D-81): una sola búsqueda, sin enfoque. Modos: por temporalidad
     (1 temporalidad, 1..N monedas) | por moneda (1..5 monedas, todas las temporalidades con datos, cada moneda por separado).
     Para una estrategia o para todas (en cola). Requiere _styles y _helpers. --}}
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
                    En cada etapa pasan las mejores por <b>ganancia</b>, por <b>win rate</b> y por <b>consistencia</b>, sin repetir;
                    en los resultados, las etiquetas (💰 🎯 📅 🛡️ ⚖️ 🧱) muestran en qué destaca cada una.</div>
            </div>
            <div style="order:0">
                <span class="sb-t">¿Cómo quieres buscar?</span>
                <div class="sb-mode" id="sbModes">
                    <button type="button" data-mode="interval"><b>Por temporalidad</b><small>1 temporalidad · 1 a todas las monedas</small></button>
                    <button type="button" data-mode="symbol"><b>Por moneda</b><small>1 a 5 monedas · todas las temporalidades · cada moneda por separado</small></button>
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
    let opt = null, target = null, mode = 'interval', iv = null, coins = new Set();
    // D-45 (p93): qué SL/TP se prueban. 'fixed' = como siempre (default)
    const SLTP = {
        fixed: ['SL y TP en %: 1 % / 2 %, 1,5 % / 3 %…', 'Prueba solo SL y TP fijos, exactamente como hasta ahora.'],
        auto:  ['SL 1,5 a 3 veces el ATR; TP veces el SL, veces el ATR o fijo',
                'Prueba SL automático (topes 0,8 % y 5 %) con los distintos tipos de TP.'],
        both:  ['Mitad fijos y mitad automáticos; gana el que mejor rinda',
                'Reparte la búsqueda entre fijos y automáticos y los ordena juntos con la misma regla de siempre: se ve con números cuál conviene en cada moneda.'],
    };

    const $ = id => document.getElementById(id);
    const short = s => s.replace('USDT', '');
    const union = () => [...new Set(opt.intervals.flatMap(i => opt.symbols[i] || []))].sort();
    const ivsFor = cs => cs.length ? opt.intervals.filter(i => cs.every(c => (opt.symbols[i] || []).includes(c))) : [];
    const maxSym = () => mode === 'symbol' ? opt.limits.max_symbols_symbol_mode : Infinity;
    const available = () => mode === 'interval' ? (iv ? (opt.symbols[iv] || []) : []) : union();

    function render() {
        document.querySelectorAll('#sbModes button').forEach(b => {
            b.classList.toggle('on', b.dataset.mode === mode); b.setAttribute('aria-pressed', b.dataset.mode === mode); });
        // p140: la regla real de la búsqueda por etapas (tres tramos de los 24 meses)
        $('sbRule').innerHTML = `Una configuración entra a la lista solo si <b>gana al Elegir (meses 1–14)</b> y <b>también en la Validación
            (meses 15–19)</b>, que nunca se usa para elegir, con <b>${opt.limits.min_trades ?? 45} o más operaciones</b>`
            + (mode === 'interval' ? ', en al menos <b>¾ de las monedas</b> elegidas (las métricas son de todas),' : ', en cada moneda por separado,')
            + ` y con <b>+{{ \App\Services\ParamSearchService::MIN_TOTAL_RETURN_PCT }} % o más en los 24 meses</b>. La <b>Prueba final</b> (meses 20–24) se muestra, pero no descarta.`;
        const avail = available();
        [...coins].forEach(c => { if (!avail.includes(c)) coins.delete(c); });

        if (mode === 'interval') {
            $('sbIvTitle').textContent = 'Temporalidad';
            $('sbIntervals').innerHTML = opt.intervals.map(i => {
                const n = (opt.symbols[i] || []).length, locked = !n || (iv && i !== iv);
                return `<button type="button" class="sb-opt${i === iv ? ' on' : ''}${iv && i !== iv ? ' dis' : ''}" data-iv="${i}" ${locked ? 'disabled' : ''}>
                          <b>${SB.LABEL[i] || i}</b><small>${n ? n + ' monedas' : 'sin datos'}</small></button>`;
            }).join('');
            $('sbIvHelp').textContent = iv ? `${SB.LABEL[iv] || iv} elegida: las demás quedan bloqueadas. Tócala de nuevo para cambiar.` : 'Elige una temporalidad.';
        } else {
            const inc = ivsFor([...coins]);
            $('sbIvTitle').textContent = 'Temporalidades que se probarán';
            $('sbIntervals').innerHTML = opt.intervals.map(i => `<span class="sb-opt ${inc.includes(i) ? 'inc' : 'dis'}"><b>${SB.LABEL[i] || i}</b>
                <small>${inc.includes(i) ? '✓ incluida' : (coins.size ? 'sin datos' : '—')}</small></span>`).join('');
            $('sbIvHelp').textContent = !coins.size ? `Elige de 1 a ${maxSym()} monedas.` : (inc.length
                ? 'Se prueban todas las temporalidades donde las monedas elegidas tienen datos.'
                : 'Esas monedas no tienen datos en ninguna temporalidad común.');
        }

        const full = coins.size >= maxSym();
        $('sbCoins').innerHTML = !avail.length ? '<span class="sb-muted" style="font-size:11px">Elige una temporalidad.</span>'
            : avail.map(s => `<button type="button" class="sb-coin${coins.has(s) ? ' on' : ''}" data-c="${s}" ${!coins.has(s) && full ? 'disabled' : ''}>${SB.esc(short(s))}</button>`).join('');
        $('sbLimits').textContent = mode === 'interval' ? `(${coins.size} de ${avail.length})` : `(${coins.size} de máx. ${opt.limits.max_symbols_symbol_mode})`;
        $('sbAllNone').style.display = mode === 'interval' && avail.length ? '' : 'none';
        $('sbCoinHelp').textContent = mode === 'symbol' ? `Al llegar a ${maxSym()}, las demás se bloquean.` : '';
        $('sbIvBox').style.order = mode === 'symbol' ? 2 : 1;
        $('sbCoinBox').style.order = mode === 'symbol' ? 1 : 2;

        const ok = coins.size > 0 && (mode === 'interval' ? !!iv : ivsFor([...coins]).length > 0);
        const nIv = mode === 'interval' ? (iv ? 1 : 0) : ivsFor([...coins]).length;
        // p140: estimación por moneda y temporalidad (rango amplio); es aproximada
        const ivList = mode === 'interval' ? (iv ? [iv] : []) : ivsFor([...coins]);
        const bt = coins.size * nIv * (opt.tests_per_unit || 1000);
        const mins = Math.max(1, Math.ceil(coins.size * ivList.reduce((a, i) => a + ((opt.minutes_per_coin || {})[i] ?? 1), 0)));
        $('sbEst').style.display = bt ? '' : 'none';
        $('sbEst').innerHTML = `<span>${coins.size} moneda(s) × ${nIv} temporalidad(es) × ≈ ${(opt.tests_per_unit || 1000).toLocaleString('es-CO')} pruebas = ≈ ${bt.toLocaleString('es-CO')} backtests</span>
            <b>≈ ${mins < 60 ? mins + ' min' : Math.floor(mins / 60) + ' h ' + (mins % 60) + ' min'}</b>`;
        $('sbStart').disabled = !!(opt.active && !target.all) || !ok;

        document.querySelectorAll('#sbIntervals button.sb-opt:not([disabled])').forEach(b => b.onclick = () => {
            iv = iv === b.dataset.iv ? null : b.dataset.iv; render(); });
        document.querySelectorAll('#sbCoins .sb-coin:not([disabled])').forEach(b => b.onclick = () => {
            const c = b.dataset.c; coins.has(c) ? coins.delete(c) : coins.add(c); render(); });
    }

    document.querySelectorAll('#sbModes button').forEach(b => b.onclick = () => {
        if (!opt || mode === b.dataset.mode) return;
        mode = b.dataset.mode;
        if (mode === 'symbol') coins = new Set([...coins].slice(0, opt.limits.max_symbols_symbol_mode));
        else if (!iv) iv = opt.intervals.find(i => (opt.symbols[i] || []).length) || null;
        render();
    });
    document.querySelectorAll('#sbAllNone [data-all]').forEach(b => b.onclick = () => {
        coins = new Set(b.dataset.all === '1' ? available() : []); render(); });

    async function open(t, optionsId) {
        target = t; opt = null; mode = 'interval'; iv = '240'; coins = new Set();
        $('sbTitle').textContent = t.all ? '🔍 Buscar en todas las estrategias' : '🔍 Buscar configuración';
        $('sbSub').textContent = 'Cargando opciones…';
        $('sbStart').textContent = $('sbStart').dataset.label = t.all ? `Buscar en las ${t.all} estrategias` : 'Iniciar búsqueda';
        $('sbStart').disabled = true;
        $('sbModal').classList.add('on');
        try { opt = await SB.api(URL_OPTIONS.replace('__ID__', optionsId)); }
        catch (e) { $('sbSub').textContent = 'No se pudieron cargar las opciones: ' + e.message; return; }

        const what = `una sola búsqueda por etapas (≈ ${(opt.tests_per_unit || 1000).toLocaleString('es-CO')} pruebas por moneda y temporalidad) que te muestra solo las que ganan, con sus etiquetas. No crea nada hasta que tú elijas.`;
        $('sbSub').textContent = t.all ? `Una búsqueda por estrategia activa (${t.all}); quedan en cola y corren una tras otra · ${what}` : `${t.name} · ${what}`;
        $('sbFixed').innerHTML = `<div><span>Periodo</span>${opt.limits.months} meses</div><div><span>Comisión</span>${opt.fixed.commission_pct}% por lado</div>
            <div><span>Slippage</span>${opt.fixed.slippage_pct}% por lado</div><div><span>Riesgo</span>${opt.fixed.risk_pct}% por operación</div>`;
        const a = t.all ? null : opt.active;
        $('sbActive').style.display = a ? 'block' : 'none';
        if (a) $('sbActive').innerHTML = `Esta estrategia ya tiene una búsqueda ${a.status === 'queued' ? 'en cola' : 'en curso'}.
            <a href="${URL_SHOW.replace('__RUN__', a.id)}" style="color:#fff;text-decoration:underline">Ver progreso</a>`;
        if (!(opt.symbols[iv] || []).length) iv = opt.intervals.find(i => (opt.symbols[i] || []).length) || null;
        (opt.symbols[iv] || []).filter(s => PREFERRED.includes(s)).forEach(s => coins.add(s));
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
        const base = { mode, intervals: mode === 'interval' ? [iv] : [], symbols: [...coins] };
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
