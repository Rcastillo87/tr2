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
@forelse ($accounts as $account)
    <div class="rounded-lg border mb-4" style="background:var(--color-surface); border-color:var(--color-border-soft);">
        {{-- Header --}}
        <div class="flex items-center justify-between px-4 py-3 border-b" style="border-color:var(--color-border-soft);">
            <div class="flex items-center gap-2">
                <span class="font-medium text-sm" style="color:var(--color-text-primary);">{{ $account->label }}</span>
                <span class="px-2 py-0.5 rounded text-[10px] font-medium" style="background:{{ $account->status === 'active' ? '#16331F' : '#33221B' }}; color:{{ $account->status === 'active' ? 'var(--color-profit)' : '#F59E0B' }};">
                    {{ $account->status === 'active' ? 'Activa' : 'Pausada' }}
                </span>
                <span class="text-[10px]" style="color:var(--color-text-muted);">
                    ({{ ucfirst($account->broker) }} {{ strtoupper($account->account_type) }})
                </span>
            </div>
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
        <div class="p-4">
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
                                · en el orden del Historial (gana la prueba final → retorno → estrellas)
                            </span>
                            <form method="POST" action="{{ route('trading.subscriptions.store-all', $account) }}" id="addAllForm_{{ $account->id }}" onsubmit="submitAddAllForm(event, this, {{ $account->id }})">
                                @csrf
                                <button type="submit" class="text-[11px] px-3 py-1.5 rounded font-medium transition-colors" style="background:#16331F; color:var(--color-profit); border:1px solid #1E4A2E;">
                                    + Añadir todas las disponibles (<span id="addAllCount_{{ $account->id }}">{{ $availableConfigsByAccount[$account->id]->count() }}</span>)
                                </button>
                            </form>
                        </div>
                        {{-- p161 (D-96): tarjetas del Historial; D-72: el inversionista no ve el nombre ni la configuración (sí el riesgo) --}}
                        <div class="hb-grid acc-grid hb-head"><span>Configuración</span><span>Retorno ↓</span><span>Métricas</span><span>Tramos</span><span style="text-align:right">Agregar</span></div>
                        <div id="configsList_{{ $account->id }}">
                            @foreach ($availableConfigsByAccount[$account->id] as $group)
                                @php
                                    $r = $cards[$group['backtest']?->id ?? 0] ?? null;
                                    $title = auth()->user()?->isInversionista() ? \App\Support\StrategyLabel::anon($group['config_ids'], $group['symbols'], (string) $group['interval']) : $group['display_name'];
                                @endphp
                                @include('trading.partials._config_card', [
                                    'r' => $r, 'title' => $title, 'anon' => $anonModal,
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

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
// p161 (D-96): configuración como etiquetas de color del Historial (SB.cfgTags). Solo existen para el admin:
// al inversionista el servidor no le escribe el JSON de parámetros (D-72).
function renderCfgTags(root) {
    (root || document).querySelectorAll('.hb-cfg[data-cfg]').forEach(el => {
        try { el.outerHTML = SB.cfgTags(JSON.parse(el.dataset.cfg || '{}')); } catch (e) { el.remove(); /* sin configuración legible */ }
    });
}
document.addEventListener('DOMContentLoaded', () => renderCfgTags());

const ADD_SWAL = { confirmButtonColor: '#3b82f6', cancelButtonColor: '#374151', background: '#1f2937', color: '#f3f4f6' };

// Refresca la tarjeta del broker (lista y contador) con la respuesta del servidor
function refreshAccountSubs(accountId, data) {
    const subsContainer = document.getElementById('account-subs-' + accountId);
    if (subsContainer && data.html) { subsContainer.innerHTML = data.html; renderCfgTags(subsContainer); }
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

function submitAddForm(event, form, groupId, accountId) {
    event.preventDefault();
    const btn = form.querySelector('.acc-add');
    if (btn && btn.disabled) return;   // ya se está agregando o ya quedó agregada
    Swal.fire({
        ...ADD_SWAL,
        title: '¿Agregar configuración?',
        text: "Se agregará esta configuración a la cuenta.",
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: 'Sí, agregar',
        cancelButtonText: 'Cancelar',
    }).then((result) => {
        if (!result.isConfirmed) return;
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
    Swal.fire({
        ...ADD_SWAL,
        title: '¿Agregar todas las configuraciones?',
        text: "Se agregarán todas las configuraciones disponibles.",
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Sí, agregar todas',
        cancelButtonText: 'Cancelar',
    }).then((result) => {
        if (!result.isConfirmed) return;
        const container = document.getElementById('configsList_' + accountId);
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
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
let currentAccountId = null;

function openSubscribeModal(accountId, accountLabel) {
    currentAccountId = accountId;
    document.getElementById('modalAccountLabel').textContent = accountLabel;

    // Mostrar solo los configs de esta cuenta
    document.querySelectorAll('[id^="configsFor_"]').forEach(el => el.classList.add('hidden'));
    const el = document.getElementById(`configsFor_${accountId}`);
    if (el) el.classList.remove('hidden');

    document.getElementById('subscribeModalOverlay').classList.remove('hidden');
}

function closeSubscribeModal() {
    document.getElementById('subscribeModalOverlay').classList.add('hidden');
    // p161: al cerrar, las agregadas salen del modal (como antes); sin disponibles queda el aviso de siempre
    document.querySelectorAll('[id^="configsList_"]').forEach(container => {
        container.querySelectorAll('.hb-row.acc-added').forEach(row => row.remove());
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
