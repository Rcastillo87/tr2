/**
 * p210 (D-137): ventana del plan de riesgo (Trading › Gestionar cuentas). Los pasos y la barra se calculan aquí con la misma suma del
 * servidor (App\Services\RiskPlan), que vuelve a validar todo al guardar. El contenido se pide al abrir: siempre está al día.
 * RiskPlanMath es puro (sin página ni red).
 */
const RiskPlanMath = (() => {
    'use strict';
    const EPS = 0.005;   // la misma tolerancia del servidor
    const floor2 = v => Math.floor(v * 100 + 1e-6) / 100;
    const round2 = v => Math.round(v * 100) / 100;
    const spend = u => u.on ? u.risk * u.cost : 0;
    const used = units => units.reduce((a, u) => a + spend(u), 0);
    /** Lo que escribe la persona («0,6», «0.6 %»); null si no sirve. */
    function parse(text, min, max) {
        const s = String(text ?? '').replace(/[%\s]/g, '').replace(',', '.');
        if (!/^\d+(\.\d+)?$/.test(s)) return null;
        const v = round2(parseFloat(s));
        return v >= min && v <= max ? v : null;
    }
    /** Mayor riesgo con el que cabe una sola en lo que queda; null si ni con el mínimo. */
    function fitOne(cost, left, min, max) {
        if (!(cost > 0)) return max;
        const v = Math.min(max, floor2(left / cost));
        return v >= min ? v : null;
    }
    /** Riesgo parejo más alto para todas las elegidas; null si ni con el mínimo. */
    const fitAll = (units, cap, min, max) => fitOne(units.reduce((a, u) => a + (u.on ? u.cost : 0), 0), cap, min, max);
    /** Baja todas en la misma proporción hasta que quepan; null si alguna tendría que bajar del mínimo. */
    function shrink(units, cap, min) {
        const now = used(units);
        if (now <= cap + EPS) return units.map(u => u.risk);
        const k = cap / now, out = units.map(u => u.on ? floor2(u.risk * k) : u.risk);
        return units.some((u, i) => u.on && out[i] < min) ? null : out;
    }
    /** Cuántas mira el semáforo en automático (la cuenta de SizeLight::autoWindow). */
    function lightText(units, L) {
        const on = units.filter(u => u.on), monthly = on.reduce((a, u) => a + u.monthly, 0) * L.share;
        if (!(monthly > 0)) return 'sin suscripciones activas con trades al mes: usa el número manual';
        const w = Math.max(L.range[0], Math.min(L.range[1], Math.trunc(monthly * L.days / 30 + 0.5))), d = Math.round(w / monthly * 30), n = on.reduce((a, u) => a + u.ids.length, 0);
        return `${w} operaciones (${n} ${n === 1 ? 'suscripción' : 'suscripciones'} · unas ${Math.max(1, Math.round(monthly))} al mes · cerca de ${d} ${d === 1 ? 'día' : 'días'})`;
    }
    /** Resultado compuesto con otro riesgo: la cuenta de App\Support\AtRisk::grow. */
    const grow = (v, k) => (Math.max(0, 1 + v / 100) ** k - 1) * 100;
    return { EPS, grow, parse, spend, used, fitOne, fitAll, shrink, lightText, round2 };
})();

const RiskPlan = (() => {
    'use strict';
    const M = RiskPlanMath;
    let box, form, P, step, tab, was;
    const $ = (s, r = form) => r.querySelector(s), $$ = (s, r = form) => [...r.querySelectorAll(s)];
    const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const pct = v => String(M.round2(v)).replace('.', ',') + ' %';
    const cash = v => { const x = P.base * v / 100; return '$' + x.toLocaleString('es-CO', { maximumFractionDigits: x < 10 ? 2 : 0 }); };
    const amount = v => P.base ? cash(v) : pct(v);                       // en dinero si se sabe el saldo del mes
    const both = v => P.base ? `${pct(v)} = ${cash(v)}` : pct(v);
    const over = () => M.used(P.units) > P.cap + M.EPS;
    const chosen = () => P.units.filter(u => u.on);
    const count = us => us.reduce((a, u) => a + u.ids.length, 0);
    const many = n => `${n} ${n === 1 ? 'suscripción' : 'suscripciones'}`;

    async function open(account, at) {
        box = document.getElementById('planOverlay');
        document.getElementById('planTitle').textContent = 'Plan de riesgo';
        document.getElementById('planBody').innerHTML = '<p class="plan-load"><span class="acc-spin"></span>Cargando…</p>';
        box.classList.remove('hidden');
        document.body.style.overflow = 'hidden';
        try {
            const res = await fetch(box.dataset.url.replace('__ID__', account), { headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' } });
            if (!res.ok || res.redirected) throw new Error();
            document.getElementById('planBody').innerHTML = await res.text();
        } catch (e) {
            document.getElementById('planBody').innerHTML = '<p class="plan-load">No se pudo abrir el plan. Recarga la página e intenta de nuevo.</p>';
            return;
        }
        form = document.getElementById('planForm');
        P = JSON.parse(form.dataset.plan);
        P.risk = base();
        P.units.forEach(u => { u.own = u.on && u.risk !== P.risk; if (!u.on) u.risk = P.risk; });
        was = { cap: P.wasCap, used: M.used(P.units), units: P.units.map(u => ({ on: u.on, risk: u.risk })), risk: P.risk, set: settings() };
        P.reached = P.editing ? 4 : 1;
        tab = 'all';
        document.getElementById('planTitle').textContent = `${P.editing ? 'Editar plan' : 'Plan de riesgo'} · ${P.label}`;
        renderCfgTags(form);
        $$('.acc-flt').forEach(accBuildBar);
        bind();
        go(at || 1);
    }
    /** El riesgo que más se repite entre las que ya tiene. */
    function base() {
        const n = {};
        chosen().forEach(u => { n[u.risk] = (n[u.risk] || 0) + 1; });
        const top = Object.entries(n).sort((a, b) => b[1] - a[1])[0];
        return top ? parseFloat(top[0]) : P.def;
    }
    const checked = (f, n) => f.querySelector(`input[name=${n}][type=checkbox]`)?.checked;
    const settings = () => ({ light: checked(form, 'size_light_enabled'), black: checked(form, 'black_enabled') });
    const dirty = () => P && (P.cap !== P.start || P.units.some((u, i) => u.on !== was.units[i].on || (u.on && u.risk !== was.units[i].risk)) || form.dataset.touched === '1');

    function close(force) {
        if (!force && form && document.contains(form) && dirty()) {
            Swal.fire({ title: '¿Salir sin guardar?', text: 'Los cambios de este plan se pierden.', icon: 'question', showCancelButton: true, confirmButtonText: 'Salir', cancelButtonText: 'Seguir aquí', background: '#11161F', color: '#E5E9F0' })
                .then(r => { if (r.isConfirmed) close(true); });
            return;
        }
        box.classList.add('hidden');
        document.body.style.overflow = '';
        document.getElementById('planBody').replaceChildren();
        form = P = null;
    }

    function bind() {
        P.start = P.cap;
        form.addEventListener('submit', e => { e.preventDefault(); next(); });
        form.addEventListener('click', e => {
            const b = e.target.closest('button'); if (!b) return;
            const d = b.dataset;
            if (d.step) return +d.step <= P.reached ? go(+d.step) : undefined;
            if (d.cap) { P.cap = +d.cap; $('[name=max_monthly_loss_pct]').value = d.cap; return draw(); }
            if (d.tab) { tab = d.tab; return draw(); }
            if (d.act) act(d.act, P.units.find(u => u.id === +d.id));
        });
        form.addEventListener('input', e => {
            const t = e.target;
            if (t.name === 'max_monthly_loss_pct') { const v = parseFloat(t.value); P.cap = v > 0 ? v : 0; return draw(); }
            if (t.id === 'planSlide') return setBase(M.round2(t.value / 100));
            if (t.id === 'planBase') { const v = M.parse(t.value, P.min, P.max); t.classList.toggle('bad', v === null); if (v !== null) setBase(v, true); return; }
            if (!t.closest('.acc-flt')) form.dataset.touched = '1';
        });
        form.addEventListener('change', e => { if (e.target.dataset.own) own(P.units.find(u => u.id === +e.target.dataset.own), e.target); });
    }
    /** Cambia el riesgo de todas menos las que tienen uno propio. */
    function setBase(v, typing) {
        P.risk = v;
        P.units.forEach(u => { if (!u.own) u.risk = v; });
        draw(typing);
    }
    function own(u, input) {
        const v = M.parse(input.value, P.min, P.max);
        if (v === null) { input.classList.add('bad'); return; }
        u.risk = v; u.own = v !== P.risk;
        draw();
    }
    function act(what, u) {
        if (what === 'next') return next();
        if (what === 'back') return step > 1 ? go(step - 1) : close();
        if (what === 'add') { u.on = true; u.risk = P.risk; u.own = false; }
        if (what === 'addless') { const v = M.fitOne(u.cost, P.cap - M.used(P.units), P.min, P.max); if (v === null) return; u.on = true; u.risk = v; u.own = v !== P.risk; }
        if (what === 'addall') { u.on = true; u.risk = P.risk; u.own = false; if (!lower()) u.on = false; }
        if (what === 'drop') { u.on = false; u.own = false; u.risk = P.risk; }
        if (what === 'lower') lower();
        if (what === 'fit') {
            const v = M.fitAll(P.units, P.cap, P.min, P.max);
            if (!chosen().length || v === null) return fail(chosen().length ? 'Ni con el riesgo mínimo caben todas: quita alguna.' : 'Primero elige las suscripciones.');
            P.units.forEach(x => { x.own = false; });
            setBase(v);
        }
        if (what === 'pick') { tab = 'on'; return go(2); }
        fail('');
        draw();
    }
    function lower() {
        const r = M.shrink(P.units, P.cap, P.min);
        if (!r) { fail('Ni bajando el riesgo al mínimo cabe: quita alguna.'); return false; }
        P.units.forEach((u, i) => { u.risk = r[i]; });
        P.risk = base();
        P.units.forEach(u => { u.own = u.on && u.risk !== P.risk; if (!u.on) u.risk = P.risk; });
        return true;
    }
    function fail(text) { const e = $('.plan-err'); e.textContent = text; e.hidden = !text; if (text) e.scrollIntoView({ block: 'nearest' }); }

    /** Lo que impide pasar del paso n, en palabras; '' si nada. */
    function problem(n) {
        if (n >= 1 && !(P.cap >= P.capMin && P.cap <= P.capMax && P.cap * 2 % 1 === 0)) return `Escribe cuánto aceptas perder: entre ${P.capMin} y ${P.capMax} %, de medio en medio punto.`;
        if (n >= 2 && over()) return 'Te pasas de tu tope: baja el riesgo o quita alguna.';
        if (n >= 2 && !P.editing && !chosen().length) return 'Elige al menos una suscripción.';
        if (n >= 3 && $('input[name=black_auto][value="0"]').checked && checked(form, 'black_enabled') && !(parseFloat($('[name=black_back]').value) > parseFloat($('[name=black_stop]').value))) return 'En el negro, el número para volver tiene que ser mayor que el de parar.';
        return '';
    }
    function next() {
        const p = problem(step);
        if (p) return fail(p);
        fail('');
        if (step === 4) return save();
        go(step + 1);
    }
    function go(n) {
        for (let i = 1; i < n; i++) { const p = problem(i); if (p) { n = i; fail(p); break; } }
        step = n;
        P.reached = Math.max(P.reached, n);
        $$('[data-panel]').forEach(s => { s.hidden = +s.dataset.panel !== n; });
        box.scrollTop = 0;
        draw();
    }

    function barHtml() {
        const by = {};
        chosen().forEach(u => { by[u.coin] = (by[u.coin] || 0) + M.spend(u); });
        const on = Object.entries(by).map(([n, v]) => ({ n, v })).sort((a, b) => b.v - a.v), total = M.used(P.units), bad = over(), max = Math.max(total, P.cap, 0.01);
        const legend = on.slice(0, 12).map((x, i) => `<span><i class="c${i % 7}"></i>${esc(x.n)} <b class="font-mono">${amount(x.v)}</b></span>`).join('');
        const rest = on.slice(12);
        return `<div class="plan-line"><span>En un mes malo podrías perder <b class="font-mono big${bad ? ' neg' : ''}">${amount(total)}</b> de <b class="font-mono">${amount(P.cap)}</b></span>
            <b class="${bad ? 'neg' : 'pos'}">${bad ? 'Te pasas por ' + amount(total - P.cap) : 'Te quedan ' + amount(Math.max(0, P.cap - total))}</b></div>
            <div class="plan-bar${bad ? ' bad' : ''}">${on.map((x, i) => `<i class="c${i % 7}" style="width:${x.v / max * 100}%"></i>`).join('')}${bad ? `<u style="left:${P.cap / max * 100}%"></u>` : ''}</div>
            <div class="plan-leg">${legend}${rest.length ? `<span>y ${rest.length} más <b class="font-mono">${amount(rest.reduce((a, x) => a + x.v, 0))}</b></span>` : ''}</div>`;
    }
    /** Ya no cabe todo (bajó el tope o subió el riesgo): bajar todas o quitar. */
    function choices() {
        const r = M.shrink(P.units, P.cap, P.min), on = chosen(), vals = on.map(u => u.risk), after = r ? P.units.filter(u => u.on).map(u => r[P.units.indexOf(u)]) : [];
        const range = a => { const lo = Math.min(...a), hi = Math.max(...a); return lo === hi ? pct(lo) : `${pct(lo)} a ${pct(hi)}`; };
        return `<p class="plan-q">Con ${amount(P.cap)} no cabe todo. ¿Qué prefieres?</p><div class="plan-opts">
            ${r ? `<button type="button" data-act="lower"><b>Bajar el riesgo de todas</b><br>De ${range(vals)} a <b>${range(after)}</b> · siguen las ${count(on)}</button>` : ''}
            <button type="button" data-act="pick"><b>Quitar suscripciones</b><br>Ver las elegidas y sacar las que quieras</button></div>`;
    }
    function sideHtml(u, left) {
        const v = amount(M.spend({ ...u, on: true }));
        if (u.leaving) return '<div class="plan-st">Sale de la cuenta al cerrar su operación</div><span class="sb-sub">Después podrás agregarla de nuevo.</span>';
        if (u.on) return `<div class="plan-st pos">✓ Elegida · gasta ${v}</div><div class="plan-acts"><label class="acc-mini">Riesgo <input type="text" inputmode="decimal" data-own="${u.id}" value="${String(u.risk).replace('.', ',')}" aria-label="Riesgo de ${esc(u.coin)}"> %</label>
            <button type="button" class="acc-mini" data-act="drop" data-id="${u.id}">Quitar</button></div>${u.live ? '<span class="sb-sub">Tiene una operación abierta: si la quitas, sale al cerrarla.</span>' : ''}`;
        if (u.risk * u.cost <= left + M.EPS) return `<button type="button" class="acc-add" data-act="add" data-id="${u.id}">+ Agregar · gasta ${v}</button><span class="sb-sub acc-add-hint pos">Cabe en tu tope</span>`;
        const one = left > 0 ? M.fitOne(u.cost, left, P.min, P.max) : null, all = M.shrink(P.units.map(x => x === u ? { ...x, on: true } : x), P.cap, P.min);
        return `<button type="button" class="acc-add no" disabled>No cabe con ${pct(u.risk)}</button><span class="sb-sub acc-add-hint">Gastaría ${v} y te quedan ${amount(Math.max(0, left))}</span>
            <div class="plan-acts end">${one !== null ? `<button type="button" class="acc-mini" data-act="addless" data-id="${u.id}">Agregar esta con ${pct(one)}</button>` : ''}
            ${all ? `<button type="button" class="acc-mini" data-act="addall" data-id="${u.id}">Agregarla y bajar todas</button>` : ''}</div>`;
    }
    /** Tarjeta del inversionista: su pasado con el riesgo que tiene en el plan (al 1 % llega del servidor en data-past). */
    function drawPast(card, risk) {
        const el = card.querySelector('[data-past]');
        if (!el || el.dataset.risk === String(risk)) return;
        const at = JSON.parse(el.dataset.past), k = risk / at.from, one = (v, d = 1) => v.toLocaleString('es-CO', { minimumFractionDigits: d, maximumFractionDigits: d }).replace('-', '−') + ' %';
        const put = (key, v, d = 1, sign = true) => card.querySelectorAll(`[data-p="${key}"]`).forEach(x => { x.textContent = (sign && v > 0 ? '+' : '') + one(v, d); });
        el.dataset.risk = risk;
        card.querySelector('[data-p=risk]').textContent = pct(risk);
        if (at.ret !== null) put('ret', M.grow(at.ret, k), 1);
        if (at.dd !== null) put('dd', -M.grow(-at.dd, k), 1, false);
        if (at.month !== null) put('month', at.month * k, 2);
        Object.entries(at.tramos || {}).forEach(([t, v]) => put(t, M.grow(v, k), 1));
    }
    function drawList() {
        const left = P.cap - M.used(P.units), fits = u => !u.on && !u.leaving && u.risk * u.cost <= left + M.EPS, sets = { all: () => true, on: u => u.on, fit: fits };
        P.units.forEach(u => {
            const side = $(`[data-unit="${u.id}"]`), html = sideHtml(u, left);
            if (side.dataset.html !== html) { side.innerHTML = html; side.dataset.html = html; }
            const card = document.getElementById('plan-u' + u.id);
            card.classList.toggle('plan-on', u.on);
            drawPast(card, u.risk);
            card.dataset.out = sets[tab](u) ? '' : '1';
        });
        $$('[data-tab]').forEach(b => { b.classList.toggle('on', b.dataset.tab === tab); b.querySelector('span').textContent = P.units.filter(sets[b.dataset.tab]).length; });
        $$('.acc-flt').forEach(accApply);
    }
    function summary() {
        const now = settings(), on = chosen(), risks = on.map(u => u.risk), n = count(on), lo = Math.min(...risks), hi = Math.max(...risks);
        const riskText = !on.length ? '—' : lo === hi ? both(lo) : `${pct(lo)} a ${pct(hi)}`;
        const light = now.light ? `×${$('[name=size_light_up_mult]').value.replace('.', ',')} bien · ×${$('[name=size_light_down_mult]').value.replace('.', ',')} mal` : 'apagado', black = now.black ? 'activado' : 'apagado';
        const added = P.units.filter((u, i) => u.on && !was.units[i].on), gone = P.units.filter((u, i) => !u.on && was.units[i].on), names = us => {
            const c = {};
            us.forEach(u => { c[u.coin] = (c[u.coin] || 0) + 1; });
            return Object.entries(c).map(([n, k]) => esc(n) + (k > 1 ? ` (${k})` : '')).join(', ');
        };
        const notes = [];
        if (added.length) notes.push(`Se ${count(added) === 1 ? 'agrega' : 'agregan'} ${many(count(added))}: ${names(added)}.`);
        if (gone.length) notes.push(`${count(gone) === 1 ? 'Sale' : 'Salen'} ${many(count(gone))}: ${names(gone)}.${gone.some(u => u.live) ? ' Las que tienen una operación abierta salen al cerrarla.' : ''}`);
        if (n > 0 && n < P.few) notes.push(`Con ${many(n)} dependes mucho de cada una: es más fácil llegar al tope.`);
        notes.push(`Al perder ${amount(P.cap)} en el mes, la cuenta deja de abrir. Lo abierto termina normal: podrías pasarte un poco.`, 'Es un cálculo, no una garantía.');
        const list = `<ul>${notes.map(t => `<li>${t}</li>`).join('')}</ul>`;
        if (!P.editing) return `<div class="plan-two"><table class="plan-t">${[['Tope del mes', both(P.cap)], ['Suscripciones', n], ['Riesgo por operación', riskText], ['Semáforo', light], ['⚫ Negro (opcional)', black]].map(r => `<tr><td>${r[0]}</td><td>${r[1]}</td></tr>`).join('')}</table><div class="plan-card"><b>Qué va a pasar</b>${list}</div></div>`;
        const wr = was.units.filter(u => u.on).map(u => u.risk), a = Math.min(...wr), b = Math.max(...wr);
        const rows = [['Tope del mes', was.cap === null ? 'sin tope' : both(was.cap), both(P.cap)], ['Riesgo por operación', !wr.length ? '—' : a === b ? both(a) : `${pct(a)} a ${pct(b)}`, riskText],
            ['En un mes malo podrías perder', amount(was.used), amount(M.used(P.units))], ['Suscripciones', count(P.units.filter((u, i) => was.units[i].on)), n],
            ['Semáforo', was.set.light ? 'encendido' : 'apagado', now.light ? 'encendido' : 'apagado'], ['⚫ Negro (opcional)', was.set.black ? 'activado' : 'apagado', black]];
        return `<table class="plan-t"><tr><th></th><th>Antes</th><th>Ahora</th></tr>${rows.map(r => `<tr><td>${r[0]}</td><td>${r[1]}</td><td class="${String(r[1]) === String(r[2]) ? 'same' : 'pos'}">${String(r[1]) === String(r[2]) ? 'sin cambio' : r[2]}</td></tr>`).join('')}</table>
            <div class="plan-card" style="margin-top:10px"><b>Vale para las operaciones nuevas.</b>${P.openTrades ? ` ${P.openTrades === 1 ? 'La abierta sigue' : `Las ${P.openTrades} abiertas siguen`} con su tamaño, su SL y su TP.` : ''}${list}</div>`;
    }

    function draw(typing) {
        const bad = over(), html = barHtml();
        $$('[data-step]').forEach(b => { const n = +b.dataset.step; b.classList.toggle('on', n === step); b.classList.toggle('done', n !== step && n <= P.reached); b.disabled = n > P.reached; if (n === step) b.setAttribute('aria-current', 'step'); else b.removeAttribute('aria-current'); });
        if (step === 1) {
            $$('[data-cap]').forEach(b => b.classList.toggle('on', +b.dataset.cap === P.cap));
            $$('[data-money]').forEach(s => { s.textContent = P.base ? '· ' + cash(+s.dataset.money) : ''; });
            $('[data-cap-money]').textContent = P.base ? '= ' + cash(P.cap) : '';
            $('[data-panel="1"] [data-bar]').innerHTML = P.editing ? `<div class="plan-card${bad ? ' bad' : ''}">${html}</div>${bad ? choices() : ''}` : '';
            $('[data-cap-text]').innerHTML = `<b>Con ${pct(P.cap)}${P.base ? ` en una cuenta de ${cash(100)}` : ''}:</b><ul><li>Podrás agregar suscripciones hasta gastar <b>${amount(P.cap)}</b>.</li><li>Si la cuenta pierde <b>${amount(P.cap)}</b> en el mes, no abre nada más${$('[name=loss_pause_days]').value ? ` por ${esc($('[name=loss_pause_days]').value)} día(s)` : ' hasta el mes siguiente'}. Lo abierto termina normal, así que podrías pasarte un poco.</li></ul>`;
        }
        if (step === 2) {
            if (!typing) { $('#planBase').value = String(P.risk).replace('.', ','); $('#planBase').classList.remove('bad'); }
            $('#planSlide').value = P.risk * 100;
            $('[data-panel="2"] [data-bar]').innerHTML = html + (bad ? choices() : '');
            drawList();
        }
        if (step === 3) $('[data-auto-text]').textContent = M.lightText(P.units, P.light);
        if (step === 4) { $('[data-panel="4"] [data-bar]').innerHTML = html; $('[data-summary]').innerHTML = summary(); }
        $('[data-foot]').textContent = step === 2 ? `${many(count(chosen()))} en el plan` : '';
        $('[data-act=back]').textContent = step === 1 ? 'Cancelar' : '← Atrás';
        $('.plan-foot [data-act=next]').textContent = step < 4 ? 'Siguiente →' : P.editing ? 'Guardar cambios' : 'Guardar plan';
    }

    async function save() {
        const btn = $('.plan-foot [data-act=next]');
        if (btn.disabled) return;
        const body = {}, label = btn.textContent;
        new FormData(form).forEach((v, k) => { body[k] = v; });          // casilla marcada: su 1 pisa el 0 oculto
        body.max_monthly_loss_pct = P.cap;
        if (body.loss_pause_days === '') body.loss_pause_days = null;
        body.subs = chosen().flatMap(u => u.ids.map(id => ({ id, risk: u.risk })));
        btn.disabled = true;
        btn.innerHTML = '<span class="acc-spin"></span>Guardando…';
        try {
            const res = await fetch(form.action, { method: 'PATCH', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': body._token }, body: JSON.stringify(body) });
            const data = await res.json().catch(() => ({}));
            if (res.ok && data.ok) return window.location.reload();
            fail(res.redirected || res.status === 419 ? 'La sesión venció: recarga la página.' : data.message || 'No se pudo guardar. Intenta de nuevo.');
        } catch (e) {
            fail('Error de conexión: no se guardó nada. Intenta de nuevo.');
        }
        btn.disabled = false;
        btn.textContent = label;
    }

    document.addEventListener('keydown', e => { if (e.key === 'Escape' && P && !document.querySelector('.swal2-container')) close(); });
    return { open, close };
})();
