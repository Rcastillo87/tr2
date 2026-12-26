@extends('layouts.app')
@section('title', 'Trading — Cuentas')
@section('header', 'Trading — Cuentas')

@section('content')
<div class="mb-4">
    <a href="{{ route('trading.index') }}" class="text-[11px] transition-colors" style="color:var(--color-text-muted);">
        ← Volver a Trading
    </a>
</div>

<style>button, a[href] { cursor: pointer; }</style>
{{-- p161 (D-96): tarjetas del Historial en «Configuraciones suscritas» y en el modal «Agregar configuración» --}}
@include('param-search._styles')
@include('param-search._helpers')
@include('param-search._cards')
@include('trading.partials._account_cards_css')

@if (session('status'))
    <div class="rounded-lg border p-3 mb-4 text-sm" style="background:#16331F; border-color:#1E4A2E; color:var(--color-profit);">
        {{ session('status') }}
    </div>
@endif
@if ($errors->any())
    <div class="rounded-lg border p-3 mb-4 text-sm" style="background:#3A1A1C; border-color:#5A2226; color:var(--color-loss);">
        {{ $errors->first() }}
    </div>
@endif

@include('partials._help_note', ['title' => '¿Qué controla cada suscripción?', 'items' => [
    'Pausarla solo afecta a <b style="color:var(--color-text-primary); font-weight:500;">esa cuenta</b>. Paper sigue igual.',
    'Lo abierto termina su ciclo normal, con su SL y su TP.',
    'Si le pones un riesgo propio, <b style="color:var(--color-text-primary); font-weight:500;">manda sobre el de la configuración</b>.',
    'Los cambios se aplican en la siguiente revisión del sistema, no al instante.',
]])

@include('trading.partials.risk_limits', ['accounts' => $accounts, 'risk' => $risk])

{{-- Formulario crear cuenta --}}
<div class="rounded-lg border p-4 mb-6" style="background:var(--color-surface); border-color:var(--color-border-soft);">
    <h3 class="text-sm font-medium mb-4" style="color:var(--color-text-secondary);">Agregar cuenta de broker</h3>
    <form method="POST" action="{{ route('trading.accounts.store') }}" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3" onsubmit="showSaving()">
        @csrf
        <div>
            <label class="block text-[11px] mb-1" style="color:var(--color-text-muted);">Broker</label>
            <select name="broker" id="brokerSelect" class="w-full rounded-lg px-3 py-2 text-sm border focus:outline-none"
                    style="background:var(--color-surface-raised); border-color:var(--color-border-strong); color:var(--color-text-primary);">
                <option value="bybit">Bybit</option>
            </select>
        </div>
        <div>
            <label class="block text-[11px] mb-1" style="color:var(--color-text-muted);">Tipo</label>
            <select name="account_type" class="w-full rounded-lg px-3 py-2 text-sm border focus:outline-none"
                    style="background:var(--color-surface-raised); border-color:var(--color-border-strong); color:var(--color-text-primary);">
                <option value="real">Real</option>
                @if ($canCreateDemo)
                    <option value="demo">Demo</option>
                @endif
            </select>
        </div>
        <div>
            <label class="block text-[11px] mb-1" style="color:var(--color-text-muted);">API Key</label>
            <input type="text" name="api_key" placeholder="Clave API del broker" autocomplete="off"
                   class="w-full rounded-lg px-3 py-2 text-sm border focus:outline-none font-mono"
                   style="background:var(--color-surface-raised); border-color:var(--color-border-strong); color:var(--color-text-primary);">
        </div>
        <div id="apiSecretField">
            <label class="block text-[11px] mb-1" style="color:var(--color-text-muted);">API Secret</label>
            <input type="password" name="api_secret" id="apiSecretInput" placeholder="Secreto API" autocomplete="off" required
                   class="w-full rounded-lg px-3 py-2 text-sm border focus:outline-none font-mono"
                   style="background:var(--color-surface-raised); border-color:var(--color-border-strong); color:var(--color-text-primary);">
        </div>
        <div class="sm:col-span-2 lg:col-span-4 flex justify-end">
            <button type="submit" class="text-sm font-medium px-6 py-2 rounded-lg transition-colors"
                    style="background:var(--color-info); color:#fff;">
                Guardar cuenta
            </button>
        </div>
    </form>
    <p class="text-[10px] mt-2" style="color:var(--color-text-muted);">Las credenciales se almacenan cifradas. El nombre se genera automáticamente (ej. "Bybit Real").</p>
</div>

{{-- Lista de cuentas --}}
{{-- p163 (D-98): un solo filtro para las suscripciones de todas las cuentas (lo arma accFilter() con los datos de las tarjetas) --}}
@if ($accounts->contains(fn ($a) => $a->subscriptions->isNotEmpty()))
    <div class="acc-flt" id="subsFilter" data-kind="subs" aria-label="Filtros de las suscripciones de todas las cuentas"></div>
@endif
@forelse ($accounts as $account)
    <div class="rounded-lg border mb-4 acc-account" data-acc="{{ $account->id }}" data-label="{{ $account->label }}" style="background:var(--color-surface); border-color:var(--color-border-soft);">
        {{-- Header (p163: acordeón; arranca desplegada y no se recuerda) --}}
        <div class="flex items-center justify-between flex-wrap gap-2 px-4 py-3 border-b" style="border-color:var(--color-border-soft);">
            <button type="button" class="acc-t flex items-center gap-2" aria-expanded="true" aria-controls="acc-body-{{ $account->id }}" onclick="toggleAccountBody(this)">
                <span class="acc-chev" aria-hidden="true">▸</span>
                <span class="font-medium text-sm" style="color:var(--color-text-primary);">{{ $account->label }}</span>
                <span class="px-2 py-0.5 rounded text-[10px] font-medium" style="background:{{ $account->status === 'active' ? '#16331F' : '#33221B' }}; color:{{ $account->status === 'active' ? 'var(--color-profit)' : '#F59E0B' }};">
                    {{ $account->status === 'active' ? 'Activa' : 'Pausada' }}
                </span>
                <span class="text-[10px]" style="color:var(--color-text-muted);">
                    ({{ ucfirst($account->broker) }} {{ strtoupper($account->account_type) }})
                </span>
            </button>
            <span class="acc-sum" id="acc-sum-{{ $account->id }}"></span>
            <div class="flex items-center gap-2">
                <form method="POST" action="{{ route('trading.accounts.toggle-status', $account) }}">
                    @csrf @method('PATCH')
                    <button type="submit" class="text-[11px] px-2 py-1 rounded border" style="background:transparent; border-color:var(--color-border-strong); color:var(--color-text-primary);">
                        {{ $account->status === 'active' ? '⏸️ Pausar Cuenta' : '▶️ Reanudar Cuenta' }}
                    </button>
                </form>
                <form method="POST" action="{{ route('trading.accounts.destroy', $account) }}" onsubmit="return confirm('¿Eliminar esta cuenta?');">
                    @csrf @method('DELETE')
                    <button type="submit" class="text-[11px] px-2 py-1 rounded border text-red-400" style="background:transparent; border-color:#7F1D1D;">
                        🗑️
                    </button>
                </form>
            </div>
        </div>

        {{-- Body: Suscripciones --}}
        <div class="p-4" id="acc-body-{{ $account->id }}">
            <div class="flex items-center justify-between mb-3">
                <h4 class="text-[11px] font-medium" style="color:var(--color-text-secondary);">
                    Configuraciones suscritas (<span id="account-count-{{ $account->id }}">{{ $account->subscriptions->count() }}</span>)
                </h4>
                @if (!empty($availableConfigsByAccount[$account->id]) && $availableConfigsByAccount[$account->id]->isNotEmpty())
                    <button type="button" onclick="openSubscribeModal({{ $account->id }}, '{{ $account->label }}')"
                            class="text-[11px] px-3 py-1 rounded transition-colors"
                            style="background:#13233D; color:var(--color-info); border:1px solid #1E3A5F;">
                        + Agregar Configuración
                    </button>
                @endif
            </div>

            <div id="account-subs-{{ $account->id }}">
                    @include('trading.partials.subscriptions_list', ['account' => $account, 'cards' => $cards])
                </div>
        </div>
    </div>
@empty
    <div class="rounded-lg border p-8 text-center" style="background:var(--color-surface); border-color:var(--color-border-soft);">
        <p class="text-sm" style="color:var(--color-text-muted);">Aún no tienes cuentas configuradas. Usa el formulario de arriba para agregar la primera.</p>
    </div>
@endforelse
{{-- Modal suscribir estrategia --}}
<div id="subscribeModalOverlay" class="hidden fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4" style="background:rgba(0,0,0,0.7);">
    <div class="rounded-lg border w-full max-w-5xl my-8" style="background:var(--color-surface); border-color:var(--color-border-soft);">
        <div class="flex items-center justify-between p-4 border-b" style="border-color:var(--color-border-soft);">
            <h3 class="text-sm font-medium" style="color:var(--color-text-secondary);">
                Agregar configuración a <span id="modalAccountLabel" class="font-semibold"></span>
            </h3>
            <button type="button" onclick="closeSubscribeModal()" class="text-xl" style="color:var(--color-text-muted);">✕</button>
        </div>
        <div class="p-4 space-y-4">
            @foreach ($accounts as $account)
                <div id="configsFor_{{ $account->id }}" class="hidden">
                    @if (($availableConfigsByAccount[$account->id] ?? collect())->isEmpty())
                        <p class="text-sm text-center py-4" style="color:var(--color-profit);">
                            ✓ Todas las configuraciones activas ya están suscritas a esta cuenta.
                        </p>
                    @else
                        @php $anonModal = (bool) auth()->user()?->isInversionista(); @endphp
                        <div class="flex items-center justify-between flex-wrap gap-2 mb-3">
                            <span class="text-[11px]" style="color:var(--color-text-muted);">
                                Disponibles: <b id="availCount_{{ $account->id }}" style="color:var(--color-text-primary);">{{ $availableConfigsByAccount[$account->id]->count() }}</b>
                                · por defecto, primero la mejor Prueba final
                            </span>
                            <form method="POST" action="{{ route('trading.subscriptions.store-all', $account) }}" id="addAllForm_{{ $account->id }}" onsubmit="submitAddAllForm(event, this, {{ $account->id }})">
                                @csrf
                                <input type="hidden" name="risk_pct" value="">
                                <button type="submit" class="text-[11px] px-3 py-1.5 rounded font-medium transition-colors" style="background:#16331F; color:var(--color-profit); border:1px solid #1E4A2E;">
                                    + Añadir todas las disponibles (<span id="addAllCount_{{ $account->id }}">{{ $availableConfigsByAccount[$account->id]->count() }}</span>)
                                </button>
                            </form>
                        </div>
                        {{-- p161 (D-96): tarjetas del Historial; D-72: el inversionista no ve el nombre ni la configuración (sí el riesgo) --}}
                        {{-- p163 (D-98): filtros del modal (solo de esta cuenta; se limpian al abrirlo) --}}
                        <div class="acc-flt" data-kind="avail" data-scope="configsList_{{ $account->id }}"></div>
                        <div class="hb-grid acc-grid hb-head"><span>Configuración</span><span>Retorno</span><span>Métricas</span><span>Tramos</span><span style="text-align:right">Agregar</span></div>
                        <div id="configsList_{{ $account->id }}">
                            @foreach ($availableConfigsByAccount[$account->id] as $group)
                                @php
                                    $r = $cards[$group['backtest']?->id ?? 0] ?? null;
                                    $title = auth()->user()?->isInversionista() ? \App\Support\StrategyLabel::anon($group['config_ids'], $group['symbols'], (string) $group['interval']) : $group['display_name'];
                                @endphp
                                @include('trading.partials._config_card', [
                                    'r' => $r, 'title' => $title, 'anon' => $anonModal,
                                    'filter' => ['coins' => $group['symbols'], 'iv' => (string) $group['interval'], 'labels' => $r['labels'] ?? [],
                                                 'sid' => $anonModal ? null : $group['display_name'], 'sort' => $r['sortv'] ?? []],
                                    'subtitle' => $anonModal
                                        ? ($group['months'] ? $group['months'] . ' meses de backtest' : '')
                                        : implode(', ', array_map(fn ($x) => str_replace('USDT', '', $x), $group['symbols'])) . ' · '
                                          . (\App\Support\StrategyLabel::INTERVAL_LABELS[$group['interval']] ?? $group['interval'])
                                          . ($group['months'] ? ' · ' . $group['months'] . ' m' : ''),
                                    'rowId' => 'group_' . $account->id . '_' . $group['id'],
                                    'side' => 'trading.partials._add_config_button',
                                    'sideData' => ['account' => $account, 'group' => $group, 'anon' => $anonModal],
                                ])
                            @endforeach
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
    </div>
</div>

<script>
// p161 (D-96): configuración como etiquetas de color del Historial (SB.cfgTags). Solo existen para el admin:
// al inversionista el servidor no le escribe el JSON de parámetros (D-72).
function renderCfgTags(root) {
    (root || document).querySelectorAll('.hb-cfg[data-cfg]').forEach(el => {
        try { el.outerHTML = SB.cfgTags(JSON.parse(el.dataset.cfg || '{}')); } catch (e) { el.remove(); /* sin configuración legible */ }
    });
}
document.addEventListener('DOMContentLoaded', () => renderCfgTags());

// ── p163 (D-98): filtros de Trading › Cuentas (en la página, sin recargar ni guardar nada) y acordeón de cada cuenta ──
// Los datos salen de las tarjetas (data-f-*). El de estrategia solo existe para el admin: al inversionista el servidor
// no le escribe data-f-sid (D-72), así que aquí no hay nada que mostrar.
const ACC_LABELS = @json(\App\Support\SearchLabels::sortDefs());   // p188 (D-116): botones de orden, sin umbral
const ACC_SCORE_HELP = @json(\App\Support\SearchLabels::SCORE_HELP);   // p189
const ACC_IVL = @json(\App\Support\StrategyLabel::INTERVAL_LABELS);
const ACC_STATES = { active: 'Activa', paused: 'Pausada', retiring: 'Terminando su operación' };
const accFilterState = new WeakMap();   // estado de cada barra; al recargar la página arranca limpio
const accBlank = () => ({ acc: '', coin: '', iv: '', st: '', sid: '', labs: [] });

function accCardData(card) {
    if (!card._accF) {
        const json = v => { try { return JSON.parse(v || '[]'); } catch (e) { return []; } };
        card._accF = { coins: json(card.dataset.fCoins), labels: json(card.dataset.fLabels), iv: card.dataset.fIv || '',
                       sid: card.dataset.fSid || '', acc: card.dataset.fAcc || '',
                       sort: (() => { try { return JSON.parse(card.dataset.fSort || '{}') || {}; } catch (e) { return {}; } })() };
    }
    return card._accF;
}
function accCards(bar) {
    return bar.dataset.kind === 'subs'
        ? [...document.querySelectorAll('[id^="account-subs-"] .acc-card')]
        : [...document.querySelectorAll('#' + bar.dataset.scope + ' .acc-card')];
}
function accActive(f) { return !!(f.acc || f.coin || f.iv || f.st || f.sid || f.labs.length); }
function accPasses(card, f) {
    const d = accCardData(card);
    if (f.coin && !d.coins.includes(f.coin)) return false;
    if (f.iv && d.iv !== f.iv) return false;
    if (f.sid && d.sid !== f.sid) return false;
    if (f.st && ![...card.querySelectorAll('.acc-coin')].some(c => c.dataset.state === f.st && (!f.coin || c.dataset.coin === f.coin))) return false;
    return true;   // p187 (D-116): las etiquetas ya no filtran: ordenan (accSort)
}
// p189 (D-116): ordena las tarjetas de cada lista por puntaje (SB.scores con SearchLabels::sortValues) entre las que pasan
// los filtros; empates: Prueba final y luego el orden con que llegaron (moneda y ★). Las ocultas, al final. p190: la Prueba
// final cuenta siempre de última y es el orden por defecto también aquí (antes: por moneda). Cada tarjeta muestra su puntaje.
function accSort(cards, f) {
    cards.forEach((c, i) => { if (c.dataset.order === undefined) c.dataset.order = i; });
    const byParent = new Map();
    cards.forEach(c => { if (!byParent.has(c.parentElement)) byParent.set(c.parentElement, []); byParent.get(c.parentElement).push(c); });
    byParent.forEach((list, parent) => {
        const anchor = list[list.length - 1].nextSibling;   // antes de ordenar: lo que sigue a la última tarjeta
        const vis = list.filter(c => accPasses(c, f)), sc = new Map();
        if (f.labs.length) SB.scores(vis.map(c => accCardData(c).sort), SB.withFinal(f.labs)).forEach((s, i) => sc.set(vis[i], s));
        const val = c => sc.get(c)?.score ?? -1, fin = c => accCardData(c).sort._final ?? -Infinity;
        list.sort((a, b) => {
            const d = f.labs.length ? val(b) - val(a) : 0; if (d) return d;
            if (fin(a) !== fin(b)) return fin(b) > fin(a) ? 1 : -1;
            return a.dataset.order - b.dataset.order;
        });
        list.forEach(c => { accScoreTag(c, SB.scoreText(sc.get(c), ACC_LABELS)); parent.insertBefore(c, anchor); });   // en su mismo lugar
    });
}
function accScoreTag(card, text) {
    const old = card.querySelector('.acc-score');
    if (!text) { if (old) old.remove(); return; }
    const el = old || document.createElement('span');
    el.className = 'hb-lab on acc-score'; el.title = ACC_SCORE_HELP; el.textContent = text;
    if (!old) { const bot = card.querySelector('.hb-bot'); if (bot) bot.append(el); }
}
function accSelect(name, label, options, value) {
    const wrap = document.createElement('label'); wrap.append(label);
    const sel = document.createElement('select'); sel.dataset.f = name;
    sel.add(new Option(name === 'acc' ? 'Todas las cuentas' : 'Todas', ''));
    options.forEach(([v, t]) => sel.add(new Option(t, v, false, v === value)));
    if (value && !options.some(([v]) => v === value)) sel.add(new Option(value, value, false, true));
    wrap.append(sel); return wrap;
}
function accBuildBar(bar) {
    const f = accFilterState.get(bar) || accBlank(); accFilterState.set(bar, f);
    const cards = accCards(bar), subs = bar.dataset.kind === 'subs';
    const uniq = a => [...new Set(a)].sort();
    const coins = uniq(cards.flatMap(c => accCardData(c).coins));
    const ivs = uniq(cards.map(c => accCardData(c).iv).filter(Boolean)).sort((a, b) => (parseInt(a) || 9999) - (parseInt(b) || 9999));
    const sids = uniq(cards.map(c => accCardData(c).sid).filter(Boolean));
    bar.replaceChildren();
    if (subs) bar.append(accSelect('acc', 'Cuenta', [...document.querySelectorAll('.acc-account')].map(a => [a.dataset.acc, a.dataset.label]), f.acc));
    bar.append(accSelect('coin', 'Moneda', coins.map(c => [c, c.replace(/USDT$/, '')]), f.coin));
    bar.append(accSelect('iv', 'Temporalidad', ivs.map(v => [v, ACC_IVL[v] || v]), f.iv));
    if (subs) bar.append(accSelect('st', 'Estado', Object.entries(ACC_STATES), f.st));
    if (sids.length) bar.append(accSelect('sid', 'Estrategia', sids.map(s => [s, s]), f.sid));
    const labs = document.createElement('div'); labs.className = 'acc-flt-labs';
    const title = document.createElement('span'); title.className = 'acc-flt-labs-t';
    title.textContent = 'Ordenar por puntaje (el primero que marques pesa un poco más):';
    title.title = ACC_SCORE_HELP;
    labs.append(title);
    Object.entries(ACC_LABELS).forEach(([k, [, , dir]]) => {
        const pos = f.labs.indexOf(k);
        const b = document.createElement('button'); b.type = 'button'; b.className = 'hb-lab' + (pos >= 0 ? ' on' : '');
        b.dataset.lab = k; b.setAttribute('aria-pressed', pos >= 0); b.title = (dir === 'menor' ? 'Menor' : 'Mayor') + ' primero';
        b.textContent = SB.sortButton(k, f.labs, ACC_LABELS); labs.append(b);
    });
    const foot = document.createElement('div'); foot.className = 'acc-flt-foot';
    bar.append(labs, foot);
    accApply(bar);
}
function accApply(bar) {
    const f = accFilterState.get(bar) || accBlank(), on = accActive(f), cards = accCards(bar);
    let shown = 0;
    if (cards.length) accSort(cards, f);   // p189 (D-116)
    if (bar.dataset.kind === 'subs') {
        document.querySelectorAll('.acc-account').forEach(acc => {
            const id = acc.dataset.acc, visible = !f.acc || f.acc === id;
            acc.classList.toggle('acc-hide', !visible);
            const list = document.getElementById('account-subs-' + id);
            const mine = list ? [...list.querySelectorAll('.acc-card')] : [];
            let n = 0;
            mine.forEach(c => { const ok = accPasses(c, f); c.classList.toggle('acc-hide', !ok); if (ok) n++; });
            if (visible) shown += n;
            accEmpty(list, mine.length > 0 && n === 0, 'Ninguna suscripción de esta cuenta cumple los filtros.');
            accSummary(id, mine.length, accActive({ ...f, labs: [] }) ? n : null);   // p189: ordenar no es filtrar
        });
    } else {
        cards.forEach(c => { const ok = accPasses(c, f); c.classList.toggle('acc-hide', !ok); if (ok) shown++; });
        accEmpty(document.getElementById(bar.dataset.scope), cards.length > 0 && shown === 0, 'Ninguna configuración cumple los filtros.');
    }
    const foot = bar.querySelector('.acc-flt-foot');
    if (foot) {
        foot.replaceChildren();
        const total = bar.dataset.kind === 'subs'
            ? [...document.querySelectorAll('.acc-account:not(.acc-hide) [id^="account-subs-"] .acc-card')].length : cards.length;
        const b = document.createElement('b'); b.textContent = shown;
        foot.append((bar.dataset.kind === 'subs' ? 'Suscripciones de todas las cuentas · ' : '') + 'Mostrando ', b, ` de ${total}`);
        if (on) {
            const clear = document.createElement('button'); clear.type = 'button'; clear.className = 'acc-flt-clear'; clear.textContent = 'Quitar filtros';
            foot.append(' · ', clear);
        }
    }
}
function accEmpty(container, show, text) {
    if (!container) return;
    let el = container.querySelector(':scope > .acc-empty');
    if (show && !el) { el = document.createElement('div'); el.className = 'acc-empty'; el.textContent = text; container.append(el); }
    if (el) el.classList.toggle('acc-hide', !show);
}
// Resumen en el encabezado de la cuenta (se ve aunque esté plegada)
function accSummary(id, nCards, nMatch) {
    const el = document.getElementById('acc-sum-' + id); if (!el) return;
    const list = document.getElementById('account-subs-' + id);
    const coins = list ? list.querySelectorAll('.acc-coin').length : 0;
    const act = list ? list.querySelectorAll('.acc-coin.active').length : 0;
    el.replaceChildren();
    const b = t => { const x = document.createElement('b'); x.textContent = t; return x; };
    // mismas unidades que «Configuraciones suscritas (N)»: cada moneda suscrita es una suscripción
    el.append(`${coins} suscripciones · `, b(act), ' activas');
    if (nMatch !== null) el.append(' · ', b(nMatch), nMatch === 1 ? ' configuración cumple el filtro' : ' configuraciones cumplen el filtro');
}
function accRefreshSubs() {
    const bar = document.getElementById('subsFilter');
    if (bar) accBuildBar(bar);
    else document.querySelectorAll('.acc-account').forEach(a => {
        const list = document.getElementById('account-subs-' + a.dataset.acc);
        accSummary(a.dataset.acc, list ? list.querySelectorAll('.acc-card').length : 0, null);
    });
}
function accResetModalFilter(accountId) {
    const bar = document.querySelector(`.acc-flt[data-scope="configsList_${accountId}"]`);
    if (bar) { accFilterState.set(bar, accBlank()); accBuildBar(bar); }
}
function toggleAccountBody(btn) {
    const open = btn.getAttribute('aria-expanded') !== 'true';
    btn.setAttribute('aria-expanded', open);
    const body = document.getElementById(btn.getAttribute('aria-controls'));
    if (body) body.classList.toggle('acc-hide', !open);
}
document.addEventListener('change', e => {
    const sel = e.target.closest('.acc-flt select[data-f]'); if (!sel) return;
    const bar = sel.closest('.acc-flt'); accFilterState.get(bar)[sel.dataset.f] = sel.value; accApply(bar);
});
document.addEventListener('click', e => {
    const bar = e.target.closest('.acc-flt'); if (!bar) return;
    const lab = e.target.closest('[data-lab]'), f = accFilterState.get(bar);
    if (lab) {
        const i = f.labs.indexOf(lab.dataset.lab); i < 0 ? f.labs.push(lab.dataset.lab) : f.labs.splice(i, 1);
        accBuildBar(bar);   // p187: redibuja la barra para numerar el orden (①, ②…) y reordena
    } else if (e.target.closest('.acc-flt-clear')) {
        accFilterState.set(bar, accBlank()); accBuildBar(bar);
    }
});
document.addEventListener('DOMContentLoaded', () => {
    accRefreshSubs();
    document.querySelectorAll('.acc-flt[data-kind="avail"]').forEach(accBuildBar);
});

const ADD_SWAL = { confirmButtonColor: '#3b82f6', cancelButtonColor: '#374151', background: '#1f2937', color: '#f3f4f6' };

// Refresca la tarjeta del broker (lista y contador) con la respuesta del servidor
function refreshAccountSubs(accountId, data) {
    const subsContainer = document.getElementById('account-subs-' + accountId);
    if (subsContainer && data.html) { subsContainer.innerHTML = data.html; renderCfgTags(subsContainer); accRefreshSubs(); }
    const countEl = document.getElementById('account-count-' + accountId);
    if (countEl && data.count !== undefined) countEl.textContent = data.count;
}

// p161: una tarjeta agregada queda en gris con «✓ Agregada a la cuenta» hasta cerrar el modal
function markAdded(row) {
    if (!row) return;
    row.classList.add('acc-added');
    const btn = row.querySelector('.acc-add');
    if (btn) { btn.disabled = true; btn.classList.add('done'); btn.textContent = '✓ Agregada a la cuenta'; }
    const hint = row.querySelector('.acc-add-hint');
    if (hint) hint.textContent = 'Ya opera en esta cuenta';
}

// Disponibles que quedan; sin ninguna, se oculta «Añadir todas»
function refreshAvailable(accountId) {
    const container = document.getElementById('configsList_' + accountId);
    if (!container) return;
    const left = container.querySelectorAll('.hb-row:not(.acc-added)').length;
    ['availCount_', 'addAllCount_'].forEach(id => { const el = document.getElementById(id + accountId); if (el) el.textContent = left; });
    const addAll = document.getElementById('addAllForm_' + accountId);
    if (addAll) addAll.style.display = left === 0 ? 'none' : '';
}

function postAddForm(form) {
    return fetch(form.action, {
        method: 'POST',
        body: new FormData(form),
        headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' }
    }).then(res => res.json());
}

// p206 (D-134): riesgo de lo que se agrega (0,3 % si no se cambia) y cuánto arriesgaría la cuenta si todas sus monedas abren a la
// vez: una posición por moneda, la de mayor riesgo, por el semáforo (la cuenta de RealRisk::byCoin)
function askAddRisk(form, accountId, forms, title, text, icon, confirmText) {
    const bar = document.querySelector('#account-subs-' + accountId + ' .acc-risk-bar');
    const now = JSON.parse(bar?.dataset.byCoin || '{}'), mult = parseFloat(bar?.dataset.mult || '1');
    const coins = forms.flatMap(f => JSON.parse(f.dataset.coins || '[]'));
    const fmt = n => String(Math.round(n * 100) / 100).replace('.', ',') + ' %';
    const show = () => {
        const v = riskParse(Swal.getInput().value), pct = v === '' ? RISK_DEFAULT : v, out = document.getElementById('addRiskAll');
        if (pct === null) { out.textContent = ''; return; }
        const by = { ...now };
        coins.forEach(c => { by[c] = Math.max(by[c] || 0, pct); });
        const total = Object.values(by).reduce((a, b) => a + b, 0);
        out.innerHTML = `Si todas tus monedas abren a la vez: <b>${fmt(total * mult)}</b> de la cuenta`
            + (mult !== 1 ? `<br>(${fmt(total)} × ${String(mult).replace('.', ',')} del semáforo ${mult > 1 ? '🟢' : '🔴'})` : '');
    };
    return Swal.fire({
        ...ADD_SWAL,
        title: title, icon: icon,
        html: `${text}<br><small>Cuánto de la cuenta arriesga cada operación (0,05 – 2 %). Después lo puedes cambiar con «Riesgo».</small>`,
        input: 'text', inputLabel: 'Riesgo por operación (%)', inputValue: String(RISK_DEFAULT).replace('.', ','),
        inputAttributes: { inputmode: 'decimal' }, footer: '<small id="addRiskAll" style="text-align:center"></small>',
        customClass: { footer: 'acc-foot' },
        didOpen: () => { Swal.getInput().addEventListener('input', show); show(); },
        inputValidator: v => riskParse(v) === null ? 'Escribe un número entre 0,05 y 2.' : undefined,
        showCancelButton: true, confirmButtonText: confirmText, cancelButtonText: 'Cancelar',
    }).then(r => {
        if (r.isConfirmed) form.querySelector('input[name=risk_pct]').value = String(riskParse(r.value));
        return r.isConfirmed;
    });
}

function submitAddForm(event, form, groupId, accountId) {
    event.preventDefault();
    const btn = form.querySelector('.acc-add');
    if (btn && btn.disabled) return;   // ya se está agregando o ya quedó agregada
    askAddRisk(form, accountId, [form], '¿Agregar configuración?', 'Se agregará esta configuración a la cuenta.', 'question', 'Sí, agregar').then(ok => {
        if (!ok) return;
        const label = btn ? btn.innerHTML : '';
        if (btn) { btn.disabled = true; btn.innerHTML = '<span class="acc-spin"></span>Agregando…'; }
        const restore = () => { if (btn) { btn.disabled = false; btn.innerHTML = label; } };
        postAddForm(form).then(data => {
            if (data.success) {
                markAdded(document.getElementById(groupId));
                refreshAvailable(accountId);
                refreshAccountSubs(accountId, data);
                Swal.fire({ title: '¡Agregado!', text: data.message, icon: 'success', timer: 1500, showConfirmButton: false, background: '#1f2937', color: '#f3f4f6' });
            } else {
                restore();
                Swal.fire('Error', data.message || 'Error al agregar', 'error');
            }
        }).catch(() => { restore(); Swal.fire('Error', 'Error de conexión', 'error'); });
    });
}

function submitAddAllForm(event, form, accountId) {
    event.preventDefault();
    const container = document.getElementById('configsList_' + accountId);
    const forms = container ? [...container.querySelectorAll('.hb-row:not(.acc-added) .acc-add-form')] : [];
    askAddRisk(form, accountId, forms, '¿Agregar todas las configuraciones?', forms.length === 1 ? 'Se agregará la única disponible.'
        : `Se agregarán <b>${forms.length}</b> configuraciones, todas con este riesgo.`, 'warning', 'Sí, agregar todas').then(ok => {
        if (!ok) return;
        const pending = container ? [...container.querySelectorAll('.hb-row:not(.acc-added) .acc-add')] : [];
        pending.forEach(b => { b.disabled = true; b.innerHTML = '<span class="acc-spin"></span>Agregando…'; });
        const restore = () => pending.forEach(b => { b.disabled = false; b.textContent = '+ Agregar a la cuenta'; });
        postAddForm(form).then(data => {
            if (data.success) {
                if (container) container.querySelectorAll('.hb-row').forEach(markAdded);
                refreshAvailable(accountId);
                refreshAccountSubs(accountId, data);
                Swal.fire({ title: '¡Agregado!', text: data.message, icon: 'success', timer: 1500, showConfirmButton: false, background: '#1f2937', color: '#f3f4f6' });
            } else {
                restore();
                Swal.fire('Error', data.message || 'Error al agregar', 'error');
            }
        }).catch(() => { restore(); Swal.fire('Error', 'Error de conexión', 'error'); });
    });
}
</script>
@endsection


@push('scripts')
<script>
let currentAccountId = null;

function openSubscribeModal(accountId, accountLabel) {
    currentAccountId = accountId;
    document.getElementById('modalAccountLabel').textContent = accountLabel;

    // Mostrar solo los configs de esta cuenta
    document.querySelectorAll('[id^="configsFor_"]').forEach(el => el.classList.add('hidden'));
    const el = document.getElementById(`configsFor_${accountId}`);
    if (el) el.classList.remove('hidden');
    accResetModalFilter(accountId);   // p163 (D-98): el filtro del modal arranca limpio cada vez

    document.getElementById('subscribeModalOverlay').classList.remove('hidden');
}

function closeSubscribeModal() {
    document.getElementById('subscribeModalOverlay').classList.add('hidden');
    // p161: al cerrar, las agregadas salen del modal (como antes); sin disponibles queda el aviso de siempre
    document.querySelectorAll('[id^="configsList_"]').forEach(container => {
        container.querySelectorAll('.hb-row.acc-added').forEach(row => row.remove());
        const bar = document.querySelector(`.acc-flt[data-scope="${container.id}"]`);
        if (bar && container.querySelector('.hb-row')) accBuildBar(bar);
        if (container.querySelector('.hb-row') === null) {
            const box = container.closest('[id^="configsFor_"]');
            if (box) box.innerHTML = '<p class="text-sm text-center py-4" style="color:var(--color-profit);">✓ Todas las configuraciones activas ya están suscritas a esta cuenta.</p>';
        }
    });
}

function showConfigModal(params, title) {
    document.getElementById('configModalTitle').textContent = title;
    const labels = {
        sl_pct: 'Stop Loss %', tp_pct: 'Take Profit 1 %', tp2_pct: 'Take Profit 2 %',
        tp3_pct: 'Take Profit 3 %', tp4_pct: 'Take Profit 4 %', be_pct: 'Break-even %',
        max_duration: 'Máx. duración (velas)', risk_per_trade_pct: 'Riesgo/trade %',
        sl_level_mode: 'Stop Loss: modo', tp_level_mode: 'Take Profit: modo', sl_atr_mult: 'SL: veces el ATR', sl_min_pct: 'SL mínimo %',
        sl_max_pct: 'SL máximo %', be_r_mult: 'Break-even: veces el SL', tp_r_mult: 'TP: veces el SL', tp_atr_mult: 'TP: veces el ATR',
        mode: 'Modo', regime_filter: 'Filtro régimen', allowed_regimes: 'Regímenes permitidos', macro_trend_filter: 'Filtro macro H4',
        btc_trend_filter: 'Filtro tendencia BTC',
        trailing_mode: 'Trailing Stop', volatility_protection_mode: 'Protección volatilidad',
    };
    let html = '';
    for (const [key, label] of Object.entries(labels)) {
        if (params[key] !== undefined && params[key] !== null && params[key] !== '') {
            let val = params[key];
            if (typeof val === 'boolean') val = val ? 'Sí' : 'No';
            html += `<div class="flex justify-between border-b pb-1" style="border-color:var(--color-border-soft);">
                        <span style="color:var(--color-text-secondary);">${label}</span>
                        <span style="color:var(--color-text-primary);">${val}</span>
                     </div>`;
        }
    }
    document.getElementById('configModalBody').innerHTML = html || '<p>Sin parámetros.</p>';
    document.getElementById('configModalOverlay').classList.remove('hidden');
}

function closeConfigModal() {
    document.getElementById('configModalOverlay').classList.add('hidden');
}

function showMetricsGuideModal() {
    document.getElementById('metricsGuideModalOverlay').classList.remove('hidden');
}

function closeMetricsGuideModal() {
    document.getElementById('metricsGuideModalOverlay').classList.add('hidden');
}

function showSaving() {
    Swal.fire({ title: 'Guardando...', allowOutsideClick: false, background: '#11161F', color: '#E5E9F0', didOpen: () => Swal.showLoading(), timer: 4000 });
}

function confirmAccountToggle(event, label, isActive) {
    event.preventDefault();
    const form = event.target;
    Swal.fire({
        title: isActive ? 'Pausar cuenta' : 'Activar cuenta',
        html: isActive ? `¿Pausar <b>${label}</b>? Sus suscripciones también se pausarán.` : `¿Activar <b>${label}</b>?`,
        icon: 'warning', showCancelButton: true,
        confirmButtonText: isActive ? 'Pausar' : 'Activar', cancelButtonText: 'Cancelar',
        background: '#11161F', color: '#E5E9F0',
        confirmButtonColor: isActive ? '#F2545B' : '#3DD68C', cancelButtonColor: '#232B38',
    }).then(r => { if (r.isConfirmed) form.submit(); });
    return false;
}

function confirmDelete(event, label) {
    event.preventDefault();
    const form = event.target;
    Swal.fire({
        title: 'Eliminar cuenta', html: `¿Eliminar <b>${label}</b>? No se puede deshacer.`,
        icon: 'warning', showCancelButton: true,
        confirmButtonText: 'Eliminar', cancelButtonText: 'Cancelar',
        background: '#11161F', color: '#E5E9F0',
        confirmButtonColor: '#F2545B', cancelButtonColor: '#232B38',
    }).then(r => { if (r.isConfirmed) form.submit(); });
    return false;
}

function confirmSubscribe(event, name) {
    event.preventDefault();
    const form = event.target;
    Swal.fire({
        title: 'Suscribir estrategia',
        html: `¿Suscribir <b>${name}</b>?<br><small>El bot comenzará a operar con esta estrategia en cuanto haya una señal válida.</small>`,
        icon: 'question', showCancelButton: true,
        confirmButtonText: 'Suscribir', cancelButtonText: 'Cancelar',
        background: '#11161F', color: '#E5E9F0',
        confirmButtonColor: '#4D8FE8', cancelButtonColor: '#232B38',
    }).then(r => {
        if (r.isConfirmed) {
            Swal.fire({ title: 'Suscribiendo...', allowOutsideClick: false, background: '#11161F', color: '#E5E9F0', didOpen: () => Swal.showLoading() });
            form.submit();
        }
    });
    return false;
}

function confirmAddAll(event, accountLabel, count) {
    event.preventDefault();
    const form = event.target;
    Swal.fire({
        title: 'Añadir todas las estrategias',
        html: `¿Añadir las <b>${count}</b> estrategias disponibles a <b>${accountLabel}</b>?`,
        icon: 'question', showCancelButton: true,
        confirmButtonText: 'Añadir todas', cancelButtonText: 'Cancelar',
        background: '#11161F', color: '#E5E9F0',
        confirmButtonColor: '#3DD68C', cancelButtonColor: '#232B38',
    }).then(r => {
        if (r.isConfirmed) {
            Swal.fire({ title: 'Añadiendo...', allowOutsideClick: false, background: '#11161F', color: '#E5E9F0', didOpen: () => Swal.showLoading() });
            form.submit();
        }
    });
    return false;
}

function confirmSubToggle(event, name, isActive, sharedWith) {
    event.preventDefault();
    const form = event.target;
    const esc = s => String(s).replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    let html;
    if (isActive) {
        html = `¿Pausar <b>${esc(name)}</b>?`;
    } else if (sharedWith) {
        html = `¿Activar <b>${esc(name)}</b>?<br><small>${esc(sharedWith)} opera la misma moneda: las dos quedan activas y solo una abre a la vez (la que dé señal primero).</small>`;
    } else {
        html = `¿Activar <b>${esc(name)}</b>?`;
    }
    Swal.fire({
        title: isActive ? 'Pausar estrategia' : 'Activar estrategia',
        html: html,
        icon: 'warning', showCancelButton: true,
        confirmButtonText: isActive ? 'Pausar' : 'Activar', cancelButtonText: 'Cancelar',
        background: '#11161F', color: '#E5E9F0',
        confirmButtonColor: isActive ? '#F2545B' : '#3DD68C', cancelButtonColor: '#232B38',
    }).then(r => { if (r.isConfirmed) form.submit(); });
    return false;
}

// p178 (D-109): riesgo por operación en Real. Misma regla que App\Support\RealRisk::parse (el servidor vuelve a validar).
const RISK_MIN = {{ \App\Support\RealRisk::MIN }}, RISK_MAX = {{ \App\Support\RealRisk::MAX }}, RISK_DEFAULT = {{ \App\Support\RealRisk::DEFAULT }};
function riskParse(v) {
    const s = String(v ?? '').replace(/[%\s]/g, '').replace(',', '.');
    if (s === '') return '';
    if (!/^\d+(\.\d+)?$/.test(s)) return null;
    const n = Math.round(parseFloat(s) * 100) / 100;
    return n >= RISK_MIN && n <= RISK_MAX ? n : null;
}
function riskDialog(form, title, html, current, placeholder, confirmText) {
    Swal.fire({
        title: title, html: html, input: 'text', inputValue: current, inputPlaceholder: placeholder,
        inputAttributes: { inputmode: 'decimal', 'aria-label': 'Riesgo por operación en %' },
        showCancelButton: true, confirmButtonText: confirmText, cancelButtonText: 'Cancelar',
        background: '#11161F', color: '#E5E9F0', confirmButtonColor: '#4C8DF6', cancelButtonColor: '#232B38',
        inputValidator: v => riskParse(v) === null ? 'Escribe un número entre 0,05 y 2 (o déjalo vacío).' : undefined,
    }).then(r => {
        if (!r.isConfirmed) return;
        const v = riskParse(r.value);
        form.querySelector('input[name=risk_pct]').value = v === '' ? '' : String(v);
        form.submit();
    });
}
function confirmSubRisk(event, form, name, coin, current) {
    event.preventDefault();
    const esc = s => String(s).replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    riskDialog(form, `Riesgo en Real · ${esc(coin)}`,
        `<b>${esc(name)}</b><br><small>Cuánto de la cuenta arriesga cada operación nueva (0,05 – 2 %). Vacío = 0,3 %. El semáforo lo sube o lo baja al abrir.<br>Solo Real · las operaciones abiertas no cambian · Paper sigue igual.</small>`,
        current, 'vacío = 0,3 %', 'Guardar');
    return false;
}
function confirmRiskAll(event, form, label, n) {
    event.preventDefault();
    const esc = s => String(s).replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    riskDialog(form, 'Riesgo de todas',
        `Se aplica a las <b>${n}</b> estrategias de <b>${esc(label)}</b> (0,05 – 2 %). Vacío = 0,3 % en todas.<br><small>Solo Real · las operaciones abiertas no cambian · Paper sigue igual. Después puedes cambiar una sola tocando su «Riesgo».</small>`,
        '', 'ej. 0,3', 'Aplicar a todas');
    return false;
}

function confirmSubDelete(event, name) {
    event.preventDefault();
    const form = event.target;
    Swal.fire({
        title: 'Eliminar suscripción',
        html: `¿Eliminar <b>${String(name).replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]))}</b> de esta cuenta?<br><small>Deja de operar aquí. Puedes agregarla de nuevo desde «Agregar configuración».</small>`,
        icon: 'warning', showCancelButton: true,
        confirmButtonText: 'Eliminar', cancelButtonText: 'Cancelar',
        background: '#11161F', color: '#E5E9F0',
        confirmButtonColor: '#F2545B', cancelButtonColor: '#232B38',
    }).then(r => { if (r.isConfirmed) form.submit(); });
    return false;
}
</script>
@endpush
