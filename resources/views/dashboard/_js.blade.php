{{-- p199 (D-126): curvas y precios en vivo de la Vista general. Canal público de Bybit, sin claves; si no conecta, los precios del
     servidor cada minuto. Se corta con la pestaña oculta. --}}
(() => {
    const fmt = (v, d) => Math.abs(v).toLocaleString('es-CO', { minimumFractionDigits: d, maximumFractionDigits: d });
    const sign = (v, d) => { const r = +v.toFixed(d); return (r < 0 ? '−' : r > 0 ? '+' : '') + fmt(r, d); };
    const usd = v => { const d = Math.abs(v) >= 1000 ? 0 : 2, r = +v.toFixed(d); return (r < 0 ? '−$' : r > 0 ? '+$' : '$') + fmt(r, d); };
    const tone = (el, v) => { el.classList.remove('p', 'l'); if (v > 0) el.classList.add('p'); else if (v < 0) el.classList.add('l'); };

    // ── curvas ──
    const NS = 'http://www.w3.org/2000/svg', css = n => getComputedStyle(document.documentElement).getPropertyValue(n).trim();
    const svg = (tag, a, text) => { const e = document.createElementNS(NS, tag); Object.entries(a).forEach(([k, v]) => e.setAttribute(k, v)); if (text !== undefined) e.textContent = text; return e; };
    const label = (v, u) => u === '$' ? '$' + fmt(v, 0) : sign(v, 1) + ' ' + u;
    function curve(box, days) {
        const d = JSON.parse(box.dataset.ovCurve), W = Math.max(260, box.clientWidth), H = 170, note = box.parentElement.querySelector('[data-ov-note]');
        const end = Math.max(Math.floor(Date.now() / 1000), d.p[d.p.length - 1][0]), from = days ? end - days * 86400 : d.p[0][0];
        const cut = a => { const i = a.findIndex(p => p[0] >= from); if (i < 0) return a.length ? [[from, a[a.length - 1][1]]] : []; return i > 0 ? [[from, a[i - 1][1]], ...a.slice(i)] : a; };
        let peak = d.base; const low = d.p.map(p => { peak = Math.max(peak, p[1]); return [p[0], peak - p[1], peak]; });   // caída con el máximo de siempre
        const main = [...cut(d.p)]; main.push([end, main[main.length - 1][1]]);
        const btc = d.btc.length > 1 ? cut(d.btc) : [], vals = [...main, ...btc].map(p => p[1]);
        let lo = Math.min(...vals), hi = Math.max(...vals); if (hi - lo < 1e-9) { hi += 1; lo -= 1; }
        const x = t => (t - from) / Math.max(1, end - from) * (W - 4) + 2, y = v => 14 + (hi - v) / (hi - lo) * (btc.length ? 138 : 92);
        const path = a => a.map((p, i) => (i ? 'L' : 'M') + x(p[0]).toFixed(1) + ' ' + y(p[1]).toFixed(1)).join('');
        const s = svg('svg', { viewBox: `0 0 ${W} ${H}`, width: '100%', height: H, 'aria-hidden': 'true' }), muted = css('--color-text-muted');
        [hi, lo].forEach(v => s.append(svg('line', { x1: 0, x2: W, y1: y(v), y2: y(v), stroke: css('--color-border-soft') })));
        s.append(svg('text', { x: 2, y: y(hi) - 3, 'font-size': 11, fill: muted }, label(hi, d.unit)), svg('text', { x: 2, y: y(lo) + 12, 'font-size': 11, fill: muted }, label(lo, d.unit)));
        if (btc.length) s.append(svg('path', { d: path(btc), fill: 'none', stroke: muted, 'stroke-width': 1.5 }));
        s.append(svg('path', { d: path(main), fill: 'none', stroke: css(btc.length ? '--color-profit' : '--color-info'), 'stroke-width': 2, 'stroke-linejoin': 'round' }));
        note.replaceChildren(); const say = (t, c) => { const e = document.createElement('span'); e.textContent = t; if (c) e.style.color = c; note.append(e); };
        if (!btc.length) {
            const dd = cut(low); dd.push([end, dd[dd.length - 1][1]]); const max = Math.max(...dd.map(p => p[1]), 1e-9), top = 122, yd = v => top + v / max * 44;
            s.append(svg('path', { d: `M${x(dd[0][0])} ${top}` + dd.map(p => `L${x(p[0]).toFixed(1)} ${yd(p[1]).toFixed(1)}`).join('') + `L${x(end)} ${top}Z`, fill: css('--color-loss'), opacity: .35 }));
            say('rojo: caída desde el máximo'); say('la mayor aquí: ' + (d.unit === '$' ? '−$' + fmt(max < 1e-6 ? 0 : max, 0) : '−' + fmt(max, 1) + ' ' + d.unit));
        } else {
            const ch = a => a[a.length - 1][1] - a[0][1];
            if (days) { say('Tu cuenta ' + sign(ch(main), 1) + ' puntos', css('--color-profit')); say('BTC ' + sign(ch(btc), 1) + ' puntos'); }
            else { say('Tu cuenta ' + sign(main[main.length - 1][1], 1) + ' %', css('--color-profit')); say('BTC ' + sign(btc[btc.length - 1][1], 1) + ' %'); }
        }
        box.replaceChildren(s);
    }
    document.querySelectorAll('[data-ov-curve]').forEach(box => {
        let days = 0; const btns = box.parentElement.querySelectorAll('[data-ov-range]');
        btns.forEach(b => b.onclick = () => { days = +b.dataset.ovRange; btns.forEach(o => o.setAttribute('aria-pressed', o === b)); curve(box, days); });
        curve(box, 0); let w = box.clientWidth; new ResizeObserver(() => { if (Math.abs(box.clientWidth - w) > 4) { w = box.clientWidth; curve(box, days); } }).observe(box);
    });

    // ── en vivo ──
    const pos = [...document.querySelectorAll('[data-ov-pos]')].map(el => ({ el, ...JSON.parse(el.dataset.ovPos) })), chg = new Map([...document.querySelectorAll('[data-ov-chg]')].map(e => [e.dataset.ovChg, e]));
    const pairs = [...new Set([...pos.map(p => p.pair), ...chg.keys()])], price = {}, state = document.querySelector('[data-ov-live]'), total = document.querySelector('[data-ov=open-usd]');
    if (!pairs.length) return;
    let raf = 0; const dirty = new Set();
    const paint = () => {
        raf = 0;
        pos.forEach(p => {
            const v = price[p.pair]; if (!v || !dirty.has(p.pair)) return;
            const move = p.dir * (v - p.entry), res = p.el.querySelector('[data-ov-res]'), bar = p.el.querySelector('[data-ov-bar]');
            p.usd = move * (p.size || 0); res.textContent = (p.r ? sign(move / p.r, 1) + ' R' : sign(move / p.entry * 100, 1) + ' %') + (p.size ? ' · ' + usd(p.usd) : ''); tone(res, move);
            if (bar && p.tp !== p.sl) { bar.style.display = ''; bar.style.left = Math.min(100, Math.max(0, (v - p.sl) / (p.tp - p.sl) * 100)) + '%'; bar.style.background = move >= 0 ? 'var(--color-profit)' : 'var(--color-loss)'; }
        });
        dirty.clear();
        if (total && pos.length && pos.every(p => p.usd !== undefined)) { const s = pos.reduce((a, p) => a + p.usd, 0); total.textContent = 'abierto: ' + usd(s); tone(total, s); }
    };
    const got = (pair, v) => { if (v > 0) { price[pair] = v; dirty.add(pair); if (!raf) raf = requestAnimationFrame(paint); } };
    const say = on => { if (state) { state.textContent = on ? '● en vivo' : '○ cada minuto'; state.style.color = on ? 'var(--color-profit)' : ''; } };
    const backup = async () => {
        if (on || document.hidden) return;
        try { const j = await (await fetch(@json(route('dashboard.live-prices')), { headers: { 'Accept': 'application/json' } })).json(); Object.entries(j.prices || {}).forEach(([k, v]) => got(k, parseFloat(v))); } catch (e) { /* se reintenta */ }
    };
    let ws = null, on = false, tries = 0, timer = 0, ping = 0, seen = 0;
    const close = () => { clearTimeout(timer); clearInterval(ping); if (ws) { ws.onopen = ws.onmessage = ws.onclose = ws.onerror = null; try { ws.close(); } catch (e) { /* ya cerrado */ } } ws = null; on = false; say(false); };
    const open = () => {
        close(); if (document.hidden || !('WebSocket' in window)) return;
        const retry = () => { close(); timer = setTimeout(open, [1000, 2000, 5000, 10000, 30000][Math.min(tries++, 4)]); };
        try { ws = new WebSocket('wss://stream.bybit.com/v5/public/linear'); } catch (e) { return; }
        ws.onopen = () => { seen = Date.now(); ws.send(JSON.stringify({ op: 'subscribe', args: pairs.map(p => 'tickers.' + p) })); ping = setInterval(() => Date.now() - seen > 30000 ? retry() : ws.send('{"op":"ping"}'), 20000); };
        ws.onmessage = e => {
            let m; try { m = JSON.parse(e.data); } catch (x) { return; }
            seen = Date.now(); if (!m.topic || !m.data) return;
            const pair = m.topic.slice(8); if (!on) { on = true; tries = 0; say(true); }
            got(pair, parseFloat(m.data.lastPrice));
            const c = parseFloat(m.data.price24hPcnt), el = chg.get(pair); if (el && Number.isFinite(c)) { el.textContent = sign(c * 100, 1) + ' %'; tone(el, c); }
        };
        ws.onclose = ws.onerror = retry;
    };
    document.addEventListener('visibilitychange', () => document.hidden ? close() : open());
    say(false); open(); setTimeout(backup, 2500); setInterval(backup, 60000);
})();
