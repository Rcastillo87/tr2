{{-- p192 (D-117): ventana con la gráfica de velas de una operación (Paper y Real). Se incluye dentro de un <script> de
     paper-trading/index y de trading/index. Los datos y el recorte por rol son del servidor (App\Services\TradeChart). La
     librería (lightweight-charts 4.2.3, Apache-2.0) se baja solo al abrir la primera gráfica, con su huella verificada. --}}
const TRADE_CHART_URL = {
    paper: @json(route('paper-trading.trade-chart', ['trade' => '__ID__'])),
    real: @json(route('trading.trade-chart', ['trade' => '__ID__'])),
};
const TC_LIB = { path: 'lightweight-charts@4.2.3/dist/lightweight-charts.standalone.production.js',
    sri: 'sha384-stKllnUqA9AD0gsKCuUtf5XlqAW7PwIgDagoNsTWkjkBmJ/GZ/uHTgEBxdLV2VSK',
    hosts: ['https://cdn.jsdelivr.net/npm/', 'https://unpkg.com/'] };
const TC_REFRESH_MS = 30000;
const TC_COLOR = { up: '#26A17B', down: '#E05252', upSoft: 'rgba(38,161,123,.32)', downSoft: 'rgba(224,82,82,.32)', entry: '#4D8FE8', be: '#EF9F27',
    btc: 'rgba(170,176,190,.65)', text: '#AAB3C2', grid: '#1B2330', border: '#2A3444', bg: '#11161F' };
const tc = { list: [], i: 0, tf: null, showAfter: true, showBtc: true, chart: null, timer: null, seq: 0, data: null };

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
const tcEl = (tag, css, text) => { const e = document.createElement(tag); if (css) e.style.cssText = css; if (text !== undefined) e.textContent = text; return e; };
const tcTone = t => ({ profit: 'var(--color-profit)', loss: 'var(--color-loss)' }[t] || 'var(--color-text-primary)');

function showTradeChart(btn) {
    // ◀ ▶ recorren las operaciones que se ven en la página, en su orden (abiertas y luego cerradas)
    const all = [...document.querySelectorAll('.trade-chart-btn')];
    tc.list = all.map(b => ({ id: b.dataset.chart, module: b.dataset.chartModule }));
    tc.i = Math.max(0, all.indexOf(btn)); tc.tf = null;
    Swal.fire({
        background: TC_COLOR.bg, color: '#E5E9F0', showConfirmButton: false, showCloseButton: true, width: 'min(1100px, 97vw)', padding: '0.75rem',
        customClass: { popup: 'rounded-xl', htmlContainer: 'text-left' },
        html: '<div style="font-size:12px;text-align:left"><div id="tcHead" style="display:flex;flex-wrap:wrap;gap:6px 12px;align-items:center;padding-right:34px"></div>'
            + '<div id="tcBar" style="display:flex;flex-wrap:wrap;gap:6px 14px;align-items:center;margin:8px 0;color:var(--color-text-secondary)"></div>'
            + '<div style="position:relative"><div id="tcLegend" style="position:absolute;z-index:3;left:8px;top:4px;font-size:11px;color:#AAB3C2;pointer-events:none"></div>'
            + '<div id="tcChart" style="height:min(46vh,420px);min-height:260px"></div>'
            + '<div id="tcMsg" role="status" style="position:absolute;inset:0;display:none;align-items:center;justify-content:center;text-align:center;padding:16px;background:rgba(17,22,31,.85);z-index:4"></div></div>'
            + '<div id="tcSum" style="display:none;margin-top:8px;padding:8px 11px;border-radius:8px;background:rgba(77,143,232,.13);color:#BFD6F6;line-height:1.5"></div>'
            + '<div id="tcVals" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(118px,1fr));gap:9px 14px;margin-top:10px"></div></div>',
        didOpen: () => { document.addEventListener('keydown', tcKeys); tcLoad(true); },
        willClose: () => { document.removeEventListener('keydown', tcKeys); tcStop(); },
    });
}
function tcStop() { tc.seq++; clearTimeout(tc.timer); if (tc.chart) { tc.chart.remove(); tc.chart = null; } tc.data = null; }
function tcKeys(e) { if (e.key === 'ArrowLeft') tcGo(-1); else if (e.key === 'ArrowRight') tcGo(1); }
function tcGo(step) { const n = tc.i + step; if (n < 0 || n >= tc.list.length) return; tc.i = n; tc.tf = null; tcLoad(true); }
function tcMsg(text) { const m = document.getElementById('tcMsg'); if (!m) return; m.textContent = text || ''; m.style.display = text ? 'flex' : 'none'; }

async function tcLoad(fresh) {
    const seq = ++tc.seq, it = tc.list[tc.i];
    clearTimeout(tc.timer);
    if (fresh) tcMsg('Cargando velas…');
    try {
        const url = TRADE_CHART_URL[it.module].replace('__ID__', encodeURIComponent(it.id)) + (tc.tf ? '?tf=' + encodeURIComponent(tc.tf) : '');
        const [res] = await Promise.all([fetch(url, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } }), tcLoadLib()]);
        if (seq !== tc.seq) return;   // ya pidió otra operación o cerró la ventana
        if (!res.ok) throw new Error(res.status === 404 ? 'No se encontró la operación.' : 'No se pudo cargar la gráfica (HTTP ' + res.status + ').');
        const d = await res.json();
        if (seq !== tc.seq) return;
        tc.data = d; tc.tf = d.tf; tcMsg(''); tcDraw(d, fresh);
    } catch (e) {
        if (seq !== tc.seq) return;
        if (fresh) {   // al refrescar una abierta, un fallo suelto no borra lo que ya se ve; al cambiar de operación no queda la anterior
            tc.data = null; if (tc.chart) { tc.chart.remove(); tc.chart = null; }
            tcHead(null); ['tcBar', 'tcVals', 'tcLegend'].forEach(id => document.getElementById(id).replaceChildren());
            document.getElementById('tcSum').style.display = 'none'; tcMsg(e.message);
        }
    }
    if (seq === tc.seq && tc.data && tc.data.open) tc.timer = setTimeout(() => document.hidden ? tcWait() : tcLoad(false), TC_REFRESH_MS);
}
function tcWait() { tc.timer = setTimeout(() => document.hidden ? tcWait() : tcLoad(false), 3000); }   // pestaña oculta: no consulta

function tcDraw(d, fresh) {
    tcHead(d); tcBar(d); tcVals(d);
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
    if (tc.showBtc && d.btc.length) {
        const last = bars[bars.length - 1][0], times = new Set(bars.map(c => c[0]));
        const btc = chart.addLineSeries({ priceScaleId: 'btc', color: TC_COLOR.btc, lineWidth: 1, priceLineVisible: false, lastValueVisible: false, crosshairMarkerVisible: false });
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
    d.levels.forEach(l => {
        const near = l.price <= hi + 1.5 * span && l.price >= lo - 1.5 * span, [color, style] = LV[l.key];
        const s = chart.addLineSeries({ color, lineStyle: style, lineWidth: 2, title: l.label, priceLineVisible: false, crosshairMarkerVisible: false, lastValueVisible: near,
            ...(near ? {} : { autoscaleInfoProvider: () => null }) });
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
    candle.setMarkers(d.marks.filter(m => m.time <= lastBar).map(m => ({ time: m.time + off, position: MK[m.kind][0], shape: MK[m.kind][1], color: MK[m.kind][2], text: m.text })));
    const byTime = new Map(bars.map(c => [c[0] + off, c])), legend = document.getElementById('tcLegend');
    const slAt = t => t >= d.entry_bar && (d.exit_bar === null || t <= d.exit_bar) ? d.sl_steps.filter(p => p[0] <= t).pop() : undefined;
    const show = c => { const sl = c && slAt(c[0]);
        legend.textContent = c ? `Abre ${price(c[1])} · Máx ${price(c[2])} · Mín ${price(c[3])} · Cierra ${price(c[4])}` + (sl ? ` · SL ${price(sl[1])}` : '') : ''; };
    chart.subscribeCrosshairMove(p => show(p.time !== undefined ? byTime.get(p.time) : null)); show(null);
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
        tcEl('span', `padding:2px 9px;border-radius:999px;border:1px solid var(--color-border-strong);color:${tcTone(d.badge.tone)}`, d.badge.text));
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
    if (d.open) bar.append(tcEl('span', 'color:var(--color-text-muted);font-size:11px', 'Se actualiza sola cada 30 s'));
    if (d.uses_r) bar.append(tcEl('span', 'color:var(--color-text-muted);font-size:11px', 'R = veces lo arriesgado'));
}
function tcVals(d) {
    const s = document.getElementById('tcSum'), v = document.getElementById('tcVals');
    s.textContent = d.summary.join(' '); s.style.display = d.summary.length ? '' : 'none';
    v.replaceChildren(...d.values.map(([k, val, tone]) => { const b = tcEl('div', ''); b.append(tcEl('div', 'color:var(--color-text-muted);font-size:11px', k), tcEl('div', `color:${tcTone(tone)}`, val)); return b; }));
}
