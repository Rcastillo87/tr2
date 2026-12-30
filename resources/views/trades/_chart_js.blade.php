{{-- p192 (D-117): ventana con la gráfica de velas de una operación (Paper y Real). Se incluye dentro de un <script> de
     paper-trading/index y de trading/index. Los datos y el recorte por rol son del servidor (App\Services\TradeChart). La
     librería (lightweight-charts 4.2.3, Apache-2.0) se baja solo al abrir la primera gráfica, con su huella verificada. --}}
const TRADE_CHART_URL = {
    paper: @json(route('paper-trading.trade-chart', ['trade' => '__ID__'])),
    real: @json(route('trading.trade-chart', ['trade' => '__ID__'])),
};
{{-- p198 (D-123): indicadores de la estrategia; la ruta solo responde a administración --}}
const TRADE_IND_URL = @can('viewAnalysisTools') {
    paper: @json(route('paper-trading.trade-indicators', ['trade' => '__ID__'])),
    real: @json(route('trading.trade-indicators', ['trade' => '__ID__'])),
} @else null @endcan;
const TC_IND = ['#E879B9', '#A78BFA', '#5DCAA5', '#F2C84B', '#6CC7E8', '#C9A27E', '#9FB3C8', '#D98CFF', '#7FD67F', '#FFB3A7', '#8FA8FF', '#D6D66B'];
const TC_LIB = { path: 'lightweight-charts@4.2.3/dist/lightweight-charts.standalone.production.js',
    sri: 'sha384-stKllnUqA9AD0gsKCuUtf5XlqAW7PwIgDagoNsTWkjkBmJ/GZ/uHTgEBxdLV2VSK',
    hosts: ['https://cdn.jsdelivr.net/npm/', 'https://unpkg.com/'] };
const TC_REFRESH_MS = 30000;
const TC_COLOR = { up: '#26A17B', down: '#E05252', upSoft: 'rgba(38,161,123,.32)', downSoft: 'rgba(224,82,82,.32)', entry: '#4D8FE8', be: '#EF9F27',
    btc: 'rgba(170,176,190,.65)', text: '#AAB3C2', grid: '#1B2330', border: '#2A3444', bg: '#11161F' };
const tc = { list: [], i: 0, tf: null, showAfter: true, showBtc: true, chart: null, timer: null, seq: 0, data: null, s: null, live: null, ind: null, off: new Set() };
// p197 (D-122): canal público de Bybit (sin claves), solo con una operación abierta en pantalla. El navegador se conecta directo.
const TC_LIVE = { url: 'wss://stream.bybit.com/v5/public/linear', ping: 20000, stale: 30000, retry: [1000, 2000, 5000, 10000, 30000] };

function tcLoadLib() {
    if (window.LightweightCharts) return Promise.resolve();
    const load = url => new Promise((ok, no) => {
        const s = document.createElement('script');
        s.src = url; s.integrity = TC_LIB.sri; s.crossOrigin = 'anonymous';
        s.onload = () => window.LightweightCharts ? ok() : no(new Error('lib')); s.onerror = () => { s.remove(); no(new Error('lib')); };
        document.head.append(s);
    });
    return TC_LIB.hosts.reduce((p, h) => p.catch(() => load(h + TC_LIB.path)), Promise.reject())
        .catch(() => { throw new Error('No se pudo bajar la librería de gráficas. Revisa la conexión e intenta de nuevo.'); });
}
/** Decimales de un precio en las tablas (App\Support\TradeText::priceDecimals). */
function pxDecimals(v) { const a = Math.abs(v); return a >= 10 ? 2 : (a >= 0.1 ? 4 : 6); }
const tcEl = (tag, css, text) => { const e = document.createElement(tag); if (css) e.style.cssText = css; if (text !== undefined) e.textContent = text; return e; };
const tcTone = t => ({ profit: 'var(--color-profit)', loss: 'var(--color-loss)' }[t] || 'var(--color-text-primary)');

function showTradeChart(btn) {
    // ◀ ▶ recorren las operaciones que se ven en la página, en su orden (abiertas y luego cerradas)
    const all = [...document.querySelectorAll('.trade-chart-btn')];
    tc.list = all.map(b => ({ id: b.dataset.chart, module: b.dataset.chartModule }));
    tc.i = Math.max(0, all.indexOf(btn)); tc.tf = null; tc.ind = null; tc.off = new Set();
    Swal.fire({
        background: TC_COLOR.bg, color: '#E5E9F0', showConfirmButton: false, showCloseButton: true, width: 'min(1100px, 97vw)', padding: '0.75rem',
        customClass: { popup: 'rounded-xl', htmlContainer: 'text-left' },
        html: '<div style="font-size:12px;text-align:left"><div id="tcHead" style="display:flex;flex-wrap:wrap;gap:6px 12px;align-items:center;padding-right:34px"></div>'
            + '<div id="tcBar" style="display:flex;flex-wrap:wrap;gap:6px 14px;align-items:center;margin:8px 0;color:var(--color-text-secondary)"></div>'
            + '<div id="tcIndBar" style="display:none;flex-wrap:wrap;gap:5px 12px;align-items:center;margin:0 0 8px;color:var(--color-text-secondary)"></div>'
            + '<div id="tcNow" style="display:none;flex-wrap:wrap;gap:3px 12px;align-items:baseline;margin:0 0 8px"></div>'
            + '<div style="position:relative"><div id="tcLegend" style="position:absolute;z-index:3;left:8px;top:4px;font-size:11px;color:#AAB3C2;pointer-events:none"></div>'
            + '<div id="tcChart" style="height:min(46vh,420px);min-height:260px"></div>'
            + '<div id="tcMsg" role="status" style="position:absolute;inset:0;display:none;align-items:center;justify-content:center;text-align:center;padding:16px;background:rgba(17,22,31,.85);z-index:4"></div></div>'
            + '<div id="tcSum" style="display:none;margin-top:8px;padding:8px 11px;border-radius:8px;background:rgba(77,143,232,.13);color:#BFD6F6;line-height:1.5"></div>'
            + '<div id="tcInd" style="display:none;margin-top:8px;padding:8px 11px;border-radius:8px;border:1px solid var(--color-border-strong)"></div>'
            + '<div id="tcVals" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(118px,1fr));gap:9px 14px;margin-top:10px"></div></div>',
        didOpen: () => { document.addEventListener('keydown', tcKeys); tcLoad(true); },
        willClose: () => { document.removeEventListener('keydown', tcKeys); tcStop(); },
    });
}
function tcStop() { tcLiveStop(); tc.seq++; clearTimeout(tc.timer); if (tc.chart) { tc.chart.remove(); tc.chart = null; } tc.data = null; }
function tcKeys(e) { if (e.key === 'ArrowLeft') tcGo(-1); else if (e.key === 'ArrowRight') tcGo(1); }
function tcGo(step) { const n = tc.i + step; if (n < 0 || n >= tc.list.length) return; tc.i = n; tc.tf = null; tc.ind = null; tcLoad(true); }
function tcMsg(text) { const m = document.getElementById('tcMsg'); if (!m) return; m.textContent = text || ''; m.style.display = text ? 'flex' : 'none'; }

async function tcLoad(fresh) {
    const seq = ++tc.seq, it = tc.list[tc.i];
    clearTimeout(tc.timer);
    if (fresh) { tcLiveStop(); tcMsg('Cargando velas…'); }
    try {
        const url = TRADE_CHART_URL[it.module].replace('__ID__', encodeURIComponent(it.id)) + (tc.tf ? '?tf=' + encodeURIComponent(tc.tf) : '');
        const [res] = await Promise.all([fetch(url, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } }), tcLoadLib()]);
        if (seq !== tc.seq) return;   // ya pidió otra operación o cerró la ventana
        if (!res.ok) throw new Error(res.status === 404 ? 'No se encontró la operación.' : 'No se pudo cargar la gráfica (HTTP ' + res.status + ').');
        const d = await res.json();
        if (seq !== tc.seq) return;
        tc.data = d; tc.tf = d.tf; tcMsg('');
        if (fresh || !tcSoft(d)) tcDraw(d, fresh);
        if (d.open && d.candles.length) tcLiveStart(d); else tcLiveStop();
    } catch (e) {
        if (seq !== tc.seq) return;
        if (fresh) {   // al refrescar una abierta, un fallo suelto no borra lo que ya se ve; al cambiar de operación no queda la anterior
            tc.data = null; if (tc.chart) { tc.chart.remove(); tc.chart = null; }
            tcHead(null); ['tcBar', 'tcVals', 'tcLegend', 'tcNow', 'tcIndBar', 'tcInd'].forEach(id => document.getElementById(id).replaceChildren());
            document.getElementById('tcSum').style.display = 'none'; tcMsg(e.message);
        }
    }
    if (seq === tc.seq && tc.data && tc.data.open) tc.timer = setTimeout(() => document.hidden ? tcWait() : tcLoad(false), TC_REFRESH_MS);
}
function tcWait() { tc.timer = setTimeout(() => document.hidden ? tcWait() : tcLoad(false), 3000); }   // pestaña oculta: no consulta

function tcDraw(d, fresh) {
    tcHead(d); tcBar(d); tcVals(d); tc.s = null;
    const box = document.getElementById('tcChart'), keep = !fresh && tc.chart ? tc.chart.timeScale().getVisibleLogicalRange() : null;
    if (tc.chart) { tc.chart.remove(); tc.chart = null; }
    if (!d.candles.length) { tcMsg('No hay velas guardadas de esas fechas.'); return; }
    const LC = window.LightweightCharts, off = d.tf === 'D' ? 0 : -18000;   // hora de Colombia; en 1D, la fecha de la vela
    const price = v => v.toLocaleString('es-CO', { minimumFractionDigits: d.decimals, maximumFractionDigits: d.decimals });
    const bars = d.candles.filter(c => tc.showAfter || d.exit_bar === null || c[0] <= d.exit_bar);
    const soft = c => d.exit_bar !== null && c[0] > d.exit_bar;
    const chart = tc.chart = LC.createChart(box, {
        autoSize: true, layout: { background: { color: TC_COLOR.bg }, textColor: TC_COLOR.text, fontSize: 11 },
        grid: { vertLines: { color: TC_COLOR.grid }, horzLines: { color: TC_COLOR.grid } }, crosshair: { mode: LC.CrosshairMode.Normal },
        rightPriceScale: { borderColor: TC_COLOR.border, scaleMargins: { top: 0.1, bottom: 0.22 } },
        timeScale: { borderColor: TC_COLOR.border, timeVisible: d.tf !== 'D', secondsVisible: false }, localization: { locale: 'es-CO', priceFormatter: price },
    });
    const vol = chart.addHistogramSeries({ priceScaleId: 'vol', priceFormat: { type: 'volume' }, priceLineVisible: false, lastValueVisible: false });
    chart.priceScale('vol').applyOptions({ scaleMargins: { top: 0.86, bottom: 0 } });
    vol.setData(bars.map(c => ({ time: c[0] + off, value: c[5], color: c[4] >= c[1] ? TC_COLOR.upSoft : TC_COLOR.downSoft })));
    let btc = null; const lines = [];
    if (tc.showBtc && d.btc.length) {
        const last = bars[bars.length - 1][0], times = new Set(bars.map(c => c[0]));
        btc = chart.addLineSeries({ priceScaleId: 'btc', color: TC_COLOR.btc, lineWidth: 1, priceLineVisible: false, lastValueVisible: false, crosshairMarkerVisible: false });
        chart.priceScale('btc').applyOptions({ scaleMargins: { top: 0.25, bottom: 0.3 } });
        btc.setData(d.btc.filter(b => b[0] <= last && times.has(b[0])).map(b => ({ time: b[0] + off, value: b[1] })));
    }
    const candle = chart.addCandlestickSeries({ priceLineVisible: d.open, lastValueVisible: d.open, priceFormat: { type: 'price', precision: d.decimals, minMove: 10 ** -d.decimals } });
    candle.setData(bars.map(c => { const up = c[4] >= c[1], k = soft(c) ? (up ? TC_COLOR.upSoft : TC_COLOR.downSoft) : (up ? TC_COLOR.up : TC_COLOR.down);
        return { time: c[0] + off, open: c[1], high: c[2], low: c[3], close: c[4], color: k, wickColor: k, borderColor: k }; }));
    // niveles: solo mientras estuvo abierta. Uno muy lejano no aplasta las velas (su valor está abajo)
    const hi = Math.max(...bars.map(c => c[2])), lo = Math.min(...bars.map(c => c[3])), span = (hi - lo) || hi * 0.01;
    const inside = bars.filter(c => c[0] >= d.entry_bar && (d.exit_bar === null || c[0] <= d.exit_bar)).map(c => c[0]);
    let a = inside[0] ?? d.entry_bar, b = inside[inside.length - 1] ?? d.entry_bar;
    if (a === b) { const i = bars.findIndex(c => c[0] === a); if (bars[i + 1]) b = bars[i + 1][0]; else if (bars[i - 1]) a = bars[i - 1][0]; }
    const LV = { entry: [TC_COLOR.entry, 0], tp: [TC_COLOR.up, 2], be: [TC_COLOR.be, 2], sl0: [TC_COLOR.down, 2], sl: [TC_COLOR.down, 0] };
    box.parentElement.querySelectorAll('.tc-far').forEach(e => e.remove());
    d.levels.forEach(l => {
        const near = l.price <= hi + 1.5 * span && l.price >= lo - 1.5 * span, [color, style] = LV[l.key];
        const s = chart.addLineSeries({ color, lineStyle: style, lineWidth: 2, title: l.label, priceLineVisible: false, crosshairMarkerVisible: false, lastValueVisible: near,
            ...(near ? {} : { autoscaleInfoProvider: () => null }) });
        if (!near && (l.key === 'tp' || l.key === 'sl')) {   // p213: fuera del encuadre, un aviso en ese borde
            const up = l.price > hi, e = tcEl('span', `position:absolute;right:92px;${up ? 'top:6px' : 'bottom:34px'};z-index:3;padding:2px 8px;border-radius:4px;font-size:11px;color:#fff;background:${color};pointer-events:none`,
                `${up ? '▲' : '▼'} ${l.label} ${price(l.price)} (${tcSign((l.price / d.levels[0].price - 1) * 100, 1)} %)`);
            e.className = 'tc-far'; box.parentElement.append(e);
        }
        if (d.exit_bar === null) lines.push([s, l.price]);   // abiertas: la línea avanza con cada vela nueva
        // el SL, en escalera con cada movimiento guardado (p193); sin movimientos, una línea
        const steps = l.key === 'sl' && d.sl_steps.length ? d.sl_steps.filter(p => p[0] >= a && p[0] <= b) : [];
        if (steps.length) {
            s.applyOptions({ lineType: LC.LineType.WithSteps });
            s.setData([...steps, ...(steps[steps.length - 1][0] < b ? [[b, l.price]] : [])].map(p => ({ time: p[0] + off, value: p[1] })));
        } else s.setData([{ time: a + off, value: l.price }, { time: b + off, value: l.price }]);
    });
    const MK = { entry: [d.long ? 'belowBar' : 'aboveBar', d.long ? 'arrowUp' : 'arrowDown', TC_COLOR.entry], exit: [d.long ? 'aboveBar' : 'belowBar', 'circle', TC_COLOR.entry],
        best: [d.long ? 'aboveBar' : 'belowBar', 'circle', TC_COLOR.up], worst: [d.long ? 'belowBar' : 'aboveBar', 'circle', TC_COLOR.down],
        partial: [d.long ? 'aboveBar' : 'belowBar', 'square', TC_COLOR.up], after: [d.long ? 'aboveBar' : 'belowBar', d.long ? 'arrowDown' : 'arrowUp', TC_COLOR.up] };
    const lastBar = bars[bars.length - 1][0];
    const marks = d.marks.filter(m => m.time <= lastBar).map(m => ({ time: m.time + off, position: MK[m.kind][0], shape: MK[m.kind][1], color: MK[m.kind][2], text: m.text }));
    candle.setMarkers(marks);
    const byTime = new Map(bars.map(c => [c[0] + off, c])), legend = document.getElementById('tcLegend');
    const slAt = t => t >= d.entry_bar && (d.exit_bar === null || t <= d.exit_bar) ? d.sl_steps.filter(p => p[0] <= t).pop() : undefined;
    const show = c => { const sl = c && slAt(c[0]);
        legend.textContent = c ? `Abre ${price(c[1])} · Máx ${price(c[2])} · Mín ${price(c[3])} · Cierra ${price(c[4])}` + (sl ? ` · SL ${price(sl[1])}` : '')
            + (tc.s ? tc.s.inds : []).map(x => x.at.has(c[0]) ? ` · ${x.label} ${x.fmt(x.at.get(c[0]))}` : '').join('') : ''; };
    chart.subscribeCrosshairMove(p => show(p.time !== undefined ? byTime.get(p.time) : null)); show(null);
    tc.s = { bars, off, candle, vol, btc, lines, byTime, marks, inds: [], sig: tcSig(d) };
    tcIndicators(d);
    if (keep) chart.timeScale().setVisibleLogicalRange(keep);
    else if (bars.length > 220) {   // temporalidad fina: se abre cerca de la salida (o de ahora); el resto, moviendo
        const i = d.exit_bar === null ? bars.length - 1 : bars.findIndex(c => c[0] >= d.exit_bar);
        chart.timeScale().setVisibleLogicalRange({ from: i - 160, to: Math.min(bars.length + 4, i + 40) });
    } else chart.timeScale().setVisibleLogicalRange({ from: -1, to: bars.length + 3 });
}
function tcHead(d) {
    const h = document.getElementById('tcHead'); h.replaceChildren();
    if (d) h.append(tcEl('b', 'font-size:15px;font-weight:500;color:var(--color-text-primary)', `${d.symbol} ${d.own} · ${d.side}`),
        tcEl('span', 'color:var(--color-text-secondary)', (d.strategy ? d.strategy + ' · ' : '') + d.module + ' · #' + d.id),
        Object.assign(tcEl('span', `padding:2px 9px;border-radius:999px;border:1px solid var(--color-border-strong);color:${tcTone(d.badge.tone)}`, d.badge.text), { id: 'tcBadge' }));
    const nav = tcEl('span', 'margin-left:auto;display:flex;gap:8px;align-items:center;color:var(--color-text-secondary)');
    const arrow = (t, step, label) => { const b = tcEl('button', 'padding:3px 11px;border-radius:6px;border:1px solid var(--color-border-strong);background:transparent;color:inherit;cursor:pointer', t);
        b.type = 'button'; b.setAttribute('aria-label', label); b.disabled = tc.i + step < 0 || tc.i + step >= tc.list.length; if (b.disabled) b.style.opacity = '.35'; b.onclick = () => tcGo(step); return b; };
    nav.append(arrow('◀', -1, 'Operación anterior'), tcEl('span', '', `${tc.i + 1} de ${tc.list.length}`), arrow('▶', 1, 'Operación siguiente'));
    h.append(nav);
}
function tcBar(d) {
    const bar = document.getElementById('tcBar'), tfs = tcEl('span', 'display:flex;gap:4px;flex-wrap:wrap'); bar.replaceChildren(tfs);
    Object.entries(d.tfs).sort((x, y) => (parseInt(x[0]) || 9999) - (parseInt(y[0]) || 9999)).forEach(([k, label]) => {
        const on = k === d.tf, b = tcEl('button', `padding:3px 9px;border-radius:6px;cursor:pointer;border:1px solid ${on ? 'var(--color-info)' : 'var(--color-border-strong)'};background:${on ? 'rgba(77,143,232,.15)' : 'transparent'};color:${on ? '#BFD6F6' : 'inherit'}`, label);
        b.type = 'button'; b.setAttribute('aria-pressed', on); b.onclick = () => { tc.tf = k; tcLoad(true); }; tfs.append(b);
    });
    const check = (label, key) => { const l = tcEl('label', 'display:flex;gap:5px;align-items:center;cursor:pointer'), c = document.createElement('input');
        c.type = 'checkbox'; c.checked = tc[key]; c.onchange = () => { tc[key] = c.checked; tcDraw(tc.data, true); }; l.append(c, label); bar.append(l); };
    if (!d.open) check('Después de salir', 'showAfter');
    if (d.btc.length) check('BTC (línea gris)', 'showBtc');
    if (d.open) { const s = tcEl('span', 'font-size:11px'); s.id = 'tcLive'; s.setAttribute('role', 'status'); bar.append(s); tcLiveState(); }
    if (d.uses_r) bar.append(tcEl('span', 'color:var(--color-text-muted);font-size:11px', 'R = veces lo arriesgado'));
}
function tcVals(d) {
    const s = document.getElementById('tcSum'), v = document.getElementById('tcVals');
    s.textContent = d.summary.join(' '); s.style.display = d.summary.length ? '' : 'none';
    v.replaceChildren(...d.values.map(([k, val, tone]) => { const b = tcEl('div', ''); b.append(tcEl('div', 'color:var(--color-text-muted);font-size:11px', k), tcEl('div', `color:${tcTone(tone)}`, val)); return b; }));
    tcNow(d);
}

// ── Indicadores. Para todos (D-139, D-140): media de 20 y RSI 14, iguales para toda operación, calculados aquí con las velas.
// Administración, además: los de la estrategia (p198, D-123), en la temporalidad de la operación, pedidos al motor una vez ──
function tcRefInds(c) {
    const ma = [], rsi = []; let sum = 0, up = 0, down = 0;
    c.forEach((x, i) => {
        sum += x[4] - (i >= 20 ? c[i - 20][4] : 0); if (i >= 19) ma.push([x[0], sum / 20]);
        if (!i) return;
        const m = x[4] - c[i - 1][4], w = Math.min(i, 14);   // Wilder: promedio simple de los primeros 14 cambios y luego suavizado
        up += (Math.max(m, 0) - up) / w; down += (Math.max(-m, 0) - down) / w;
        if (i >= 14) rsi.push([x[0], up + down ? 100 * up / (up + down) : 50]);
    });
    return [{ key: 'ref_ma', label: 'Media de 20 velas', pane: 'price', values: ma }, { key: 'ref_rsi', label: 'RSI 14', pane: 'sub', values: rsi }];
}
/** Pinta la fila de casillas, las líneas prendidas y, en administración, los valores de la vela de la señal. */
function tcIndicators(d) {
    const bar = document.getElementById('tcIndBar'), box = document.getElementById('tcInd');
    if (!bar) return;
    const it = tc.list[tc.i], key = it.module + ':' + it.id, muted = t => tcEl('span', 'color:var(--color-text-muted);font-size:11px', t);
    bar.style.display = 'flex'; bar.replaceChildren(muted('Indicadores:'));
    const cols = tcRefInds(d.candles), notes = []; let data = null;
    if (TRADE_IND_URL && d.tf !== d.own_tf) {   // en otra temporalidad los de la estrategia darían otros números
        const b = tcEl('button', 'padding:2px 9px;border-radius:6px;border:1px solid var(--color-border-strong);background:transparent;color:inherit;cursor:pointer', 'Ver en ' + d.own);
        b.type = 'button'; b.onclick = () => { tc.tf = d.own_tf; tcLoad(true); }; notes.push(muted('los de la estrategia se calculan en ' + d.own), b);
    } else if (TRADE_IND_URL) {
        const last = d.candles.length > 1 ? d.candles[d.candles.length - 2][0] : 0;   // última vela cerrada
        if (!tc.ind || tc.ind.key !== key) { tc.ind = { key, last, data: null, error: null }; tcIndLoad(it, key); }
        else if (d.open && tc.ind.data && last > tc.ind.last) { tc.ind.last = last; tcIndLoad(it, key); }   // cerró otra vela
        data = tc.ind.data;
        if (tc.ind.error) notes.push(muted('los de la estrategia no están disponibles: ' + tc.ind.error));
        else if (!data) notes.push(muted('calculando los de la estrategia…'));
        else if (!data.cols.length) notes.push(muted('esta estrategia no guarda ninguno'));
        else cols.push(...data.cols);
    }
    const s = tc.s, chart = tc.chart; let subs = 0;
    s.inds.forEach(x => chart.removeSeries(x.line)); s.inds = [];
    const times = new Set(s.bars.map(c => c[0]));
    cols.forEach((c, n) => {
        if (n === 2) bar.append(muted('De la estrategia (solo administración):'));
        const color = TC_IND[n % TC_IND.length], id = c.key, dflt = c.pane === 'price' || n < 2;
        const on = tc.off.has('+' + id) || (dflt && !tc.off.has('-' + id));
        const l = tcEl('label', 'display:flex;gap:5px;align-items:center;cursor:pointer'), i = document.createElement('input');
        i.type = 'checkbox'; i.checked = on;
        i.onchange = () => { tc.off.delete('+' + id); tc.off.delete('-' + id); tc.off.add((i.checked ? '+' : '-') + id); tcIndicators(tc.data); };
        l.append(i, tcEl('span', `width:14px;height:3px;border-radius:2px;background:${color}`), c.label + (c.pane === 'sub' ? ' (abajo)' : '')); bar.append(l);
        if (n === 1) bar.append(muted('De referencia, iguales para todas las operaciones; no son la razón de la entrada.'));
        if (!on) return;
        const line = chart.addLineSeries({ color, lineWidth: 1.5, priceLineVisible: false, lastValueVisible: false, crosshairMarkerVisible: false, ...(c.pane === 'sub' ? { priceScaleId: 'ind' + n } : {}) });
        if (c.pane === 'sub') { subs++; chart.priceScale('ind' + n).applyOptions({ scaleMargins: { top: 0.74, bottom: 0.15 } }); }
        const vals = c.values.filter(v => times.has(v[0]));
        line.setData(vals.map(v => ({ time: v[0] + s.off, value: v[1] })));
        s.inds.push({ line, label: c.label, at: new Map(vals), fmt: v => tcIndFmt(d, c.pane, v) });
    });
    bar.append(...notes);
    chart.priceScale('right').applyOptions({ scaleMargins: { top: 0.1, bottom: subs ? 0.3 : 0.22 } });
    const g = data ? data.signal : null;
    if (g && g.found && times.has(g.time)) s.candle.setMarkers([...s.marks, { time: g.time + s.off, position: d.long ? 'aboveBar' : 'belowBar', shape: 'circle', color: TC_COLOR.be, text: 'señal' }].sort((x, y) => x.time - y.time));
    box.replaceChildren(); box.style.display = g ? '' : 'none'; if (!g) return;
    const when = new Date((g.time + (d.own_tf === 'D' ? 0 : -18000)) * 1000).toLocaleString('es-CO', { timeZone: 'UTC', day: '2-digit', month: '2-digit', ...(d.own_tf === 'D' ? {} : { hour: '2-digit', minute: '2-digit', hour12: false }) });
    box.append(tcEl('div', 'color:var(--color-text-primary)', (g.found ? 'Lo que vio la estrategia al dar la señal' : 'Valores al entrar (la señal exacta no se repite con las velas guardadas)') + ' · vela del ' + when));
    const grid = tcEl('div', 'display:grid;grid-template-columns:repeat(auto-fit,minmax(118px,1fr));gap:7px 14px;margin-top:6px');
    const cell = (k, v, css) => { const b = tcEl('div', ''); b.append(tcEl('div', 'color:var(--color-text-muted);font-size:11px', k), tcEl('div', css || '', v)); grid.append(b); };
    if (g.found) cell('Señal', d.side, `color:${d.long ? 'var(--color-profit)' : 'var(--color-loss)'}`);
    cell('Precio de cierre', tcNum(g.close, d.decimals));
    g.values.forEach(([k, pane, v]) => cell(k, v === null ? '—' : tcIndFmt(d, pane, v) + (pane === 'price' ? (g.close >= v ? ' · precio arriba' : ' · precio abajo') : '')));
    box.append(grid);
}
const TC_HELPER = /^(typical|tpv|cum_\w+|\w+_std_dev)$/;
const tcIndFmt = (d, pane, v) => (v < 0 ? '−' : '') + (pane === 'price' ? tcNum(v, d.decimals) : Math.abs(v) >= 1000 ? tcNum(v, 0) : Math.abs(v) >= 1 || v === 0 ? tcNum(v, 2) : Math.abs(v).toLocaleString('es-CO', { maximumSignificantDigits: 3 }));
async function tcIndLoad(it, key) {
    let data = null, error = null;
    try {
        const r = await fetch(TRADE_IND_URL[it.module].replace('__ID__', encodeURIComponent(it.id)), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
        const j = await r.json().catch(() => ({})); if (r.ok && Array.isArray(j.cols)) data = j; else error = j.message || 'HTTP ' + r.status;
    } catch (e) { error = 'sin conexión'; }
    if (data) {   // p199: las cuentas internas del VWAP no son indicadores (`signal.values` va en el mismo orden que `cols`)
        const keep = data.cols.map(c => !TC_HELPER.test(c.key));
        data.cols = data.cols.filter((c, n) => keep[n]); if (data.signal) data.signal.values = data.signal.values.filter((v, n) => keep[n]);
    }
    if (!tc.ind || tc.ind.key !== key || !document.getElementById('tcIndBar')) return;   // pasó a otra operación o cerró
    if (data || !tc.ind.data) { tc.ind.data = data; tc.ind.error = error; }              // un fallo al refrescar no borra lo que ya se ve
    if (tc.data && tc.chart && tc.s) tcIndicators(tc.data);
}

// ── En vivo (p197, D-122): la vela, el volumen, BTC, el precio y el resultado se mueven con cada dato de Bybit ──
const tcNum = (v, n) => Math.abs(v).toLocaleString('es-CO', { minimumFractionDigits: n, maximumFractionDigits: n });
const tcSign = (v, n) => { const r = +v.toFixed(n); return (r < 0 ? '−' : (r > 0 ? '+' : '')) + tcNum(r, n); };
/** Lo que obliga a dibujar de nuevo (un SL movido, una marca nueva, el cierre); si no cambia, el refresco no toca la gráfica. */
const tcSig = d => JSON.stringify([d.id, d.tf, d.open, d.entry_bar, d.levels, d.sl_steps, d.marks]);

/** Resultado al precio p: [texto en R y %, texto solo de la insignia, dinero]. Bruto: comisión y funding se saben al cerrar. */
function tcResult(d, p) {
    const l = d.live, move = l.dir * (p - l.entry), pct = tcSign(move / l.entry * 100, 2) + ' %', r = l.r ? tcSign(move / l.r, 1) + ' R' : null, usd = move * l.size;
    return { pct, r, usd: (usd < 0 ? '−$' : '+$') + tcNum(usd, 2), tone: move > 0 ? 'profit' : (move < 0 ? 'loss' : 'neutral') };
}
/** Renglón grande del precio (solo abiertas). dirTick: 1 subió, −1 bajó, 0 sin dato. */
function tcNow(d) {
    const box = document.getElementById('tcNow'); if (!box) return;
    const p = tc.live && tc.live.price !== null ? tc.live.price : d.candles.length ? d.candles[d.candles.length - 1][4] : null;
    if (!d.open || !d.live || p === null) { box.style.display = 'none'; box.replaceChildren(); return; }
    const t = tcResult(d, p), up = tc.live ? tc.live.tick : 0;
    box.style.display = 'flex';
    box.replaceChildren(tcEl('span', 'color:var(--color-text-secondary)', 'Precio ahora'),
        tcEl('b', `font-size:19px;font-weight:500;font-variant-numeric:tabular-nums;color:${up > 0 ? 'var(--color-profit)' : up < 0 ? 'var(--color-loss)' : 'var(--color-text-primary)'}`, tcNum(p, d.decimals) + (up > 0 ? ' ▲' : up < 0 ? ' ▼' : '')),
        tcEl('span', `font-variant-numeric:tabular-nums;color:${tcTone(t.tone)}`, t.pct + ' · ' + t.usd + (t.r ? ' · ' + t.r : '')),
        tcEl('span', 'color:var(--color-text-muted);font-size:11px', 'antes de costos'));
    const b = document.getElementById('tcBadge'); if (b) { b.textContent = 'Abierta · ' + t.pct + (t.r ? ' · ' + t.r : ''); b.style.color = tcTone(t.tone); }
    const v = [...document.querySelectorAll('#tcVals > div')].find(x => x.firstChild.textContent === 'Precio ahora');
    if (v) { v.lastChild.textContent = tcNum(p, d.decimals) + ' (' + t.pct + ')'; v.lastChild.style.color = tcTone(t.tone); }
}
/** Refresco de 30 s sin redibujar: textos y velas ya cerradas. false = hay que dibujar de nuevo. */
function tcSoft(d) {
    const s = tc.s; if (!s || !tc.chart || s.sig !== tcSig(d) || !tc.live || !tc.live.on || !d.candles.length) return false;
    const last = s.bars[s.bars.length - 1], got = d.candles[d.candles.length - 1];
    if (got[0] > last[0]) return false;
    // una vela que cerró con la pestaña dormida pudo quedar a medias: se compara con la guardada (pasado minuto y medio)
    const prev = s.bars[s.bars.length - 2], saved = prev && d.candles.find(c => c[0] === prev[0]);
    if (saved && Date.now() / 1000 > last[0] + 90 && [2, 3, 4].some(i => saved[i] !== prev[i])) return false;
    tcVals(d); return true;
}
function tcLiveState() {
    const e = document.getElementById('tcLive'); if (!e) return;
    const on = !!(tc.live && tc.live.on);
    e.textContent = on ? '● En vivo' : '○ Cada 30 s'; e.style.color = on ? 'var(--color-profit)' : 'var(--color-text-muted)';
}
function tcLiveStart(d) {
    if (tc.live && tc.live.pair === d.live.pair && tc.live.tf === d.tf) return;   // el refresco no reconecta
    tcLiveStop();
    if (!('WebSocket' in window)) return;
    tc.live = { pair: d.live.pair, tf: d.tf, ws: null, on: false, price: null, tick: 0, tries: 0, ping: 0, retry: 0, raf: 0, seen: 0, bar: null, btc: null };
    tcLiveOpen(tc.live);
}
function tcLiveStop() {
    const L = tc.live; if (!L) return;
    tc.live = null; clearInterval(L.ping); clearTimeout(L.retry); cancelAnimationFrame(L.raf);
    if (L.ws) { L.ws.onopen = L.ws.onmessage = L.ws.onclose = L.ws.onerror = null; try { L.ws.close(); } catch (e) { /* ya cerrado */ } }
}
function tcLiveOpen(L) {
    let ws; try { ws = L.ws = new WebSocket(TC_LIVE.url); } catch (e) { return; }
    const again = () => {
        if (tc.live !== L || L.ws !== ws) return;
        ws.onclose = ws.onerror = ws.onmessage = null; try { ws.close(); } catch (e) { /* ya cerrado */ }
        clearInterval(L.ping); L.ws = null; L.on = false; L.tick = 0; tcLiveState();
        L.retry = setTimeout(() => { if (tc.live === L) tcLiveOpen(L); }, TC_LIVE.retry[Math.min(L.tries++, TC_LIVE.retry.length - 1)]);
    };
    ws.onopen = () => {
        const topics = ['tickers.' + L.pair, `kline.${L.tf}.${L.pair}`]; if (L.pair !== 'BTCUSDT') topics.push(`kline.${L.tf}.BTCUSDT`);
        ws.send(JSON.stringify({ op: 'subscribe', args: topics })); L.seen = Date.now();
        L.ping = setInterval(() => { if (Date.now() - L.seen > TC_LIVE.stale) return again(); ws.send('{"op":"ping"}'); }, TC_LIVE.ping);   // sin datos: conexión muerta
    };
    ws.onmessage = e => {
        let m; try { m = JSON.parse(e.data); } catch (x) { return; }
        L.seen = Date.now(); if (!m.topic || !m.data) return;
        if (m.topic === 'tickers.' + L.pair) { const p = parseFloat(m.data.lastPrice); if (p > 0) tcLivePrice(L, p, m.ts); }
        else { const k = m.data[m.data.length - 1], c = [k.start / 1000, ...[k.open, k.high, k.low, k.close, k.volume].map(Number)];
            if (c.every(Number.isFinite)) { if (m.topic.endsWith('.' + L.pair)) { L.bar = c; tcLivePrice(L, c[4], m.ts); } else L.btc = [c[0], c[4]]; } }
        if (!L.on) { L.on = true; L.tries = 0; tcLiveState(); }
        if (!L.raf) L.raf = requestAnimationFrame(() => { L.raf = 0; if (tc.live === L) tcLivePaint(L); });   // un dibujo por cuadro, aunque lleguen muchos
    };
    ws.onclose = ws.onerror = again;
}
function tcLivePrice(L, p, ts) { if (L.ts && ts < L.ts) return; L.ts = ts; if (L.price !== null && p !== L.price) L.tick = p > L.price ? 1 : -1; L.price = p; }
function tcLivePaint(L) {
    const s = tc.s, d = tc.data; if (!s || !d || !d.open || !tc.chart || d.live.pair !== L.pair || d.tf !== L.tf) return;
    const secs = d.live.secs, k = L.bar; let c = s.bars[s.bars.length - 1];
    if (k && k[0] > c[0]) {
        if (k[0] - c[0] > secs) { L.bar = null; clearTimeout(tc.timer); s.sig = ''; tcLoad(false); return; }   // faltan velas (pestaña dormida o sin conexión): se piden
        c = [...k]; s.bars.push(c); s.byTime.set(c[0] + s.off, c);
        s.lines.forEach(([line, price]) => line.update({ time: c[0] + s.off, value: price }));
    } else if (k && k[0] === c[0]) { for (let i = 1; i < 6; i++) c[i] = k[i]; }
    L.bar = null;
    if (L.price !== null && L.ts / 1000 < c[0] + secs && L.ts / 1000 >= c[0]) { c[4] = L.price; c[2] = Math.max(c[2], L.price); c[3] = Math.min(c[3], L.price); }
    const up = c[4] >= c[1], color = up ? TC_COLOR.up : TC_COLOR.down, time = c[0] + s.off;
    s.candle.update({ time, open: c[1], high: c[2], low: c[3], close: c[4], color, wickColor: color, borderColor: color });
    s.vol.update({ time, value: c[5], color: up ? TC_COLOR.upSoft : TC_COLOR.downSoft });
    if (s.btc && L.btc && L.btc[0] === c[0]) s.btc.update({ time, value: L.btc[1] });
    tcNow(d);
}
