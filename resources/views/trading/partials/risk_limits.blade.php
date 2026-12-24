{{-- Límites de riesgo por cuenta (App\Services\RiskLimits). Estilos en línea: Tailwind está compilado.
     p186 (D-115): y el semáforo de tamaño de cada cuenta (App\Support\SizeLight): etiqueta con el escalón y sus ajustes. --}}
@if ($accounts->isNotEmpty())
@php
    $rl = config('trading.risk_limits');
    $stateStyle = ['ok' => ['Opera normal', 'var(--color-profit)'], 'full' => ['Sin entradas nuevas', 'var(--color-neutral)'], 'blocked' => ['Bloqueada', 'var(--color-loss)'], 'paused' => ['En pausa', 'var(--color-neutral)'],
                   'waiting_baseline' => ['Esperando saldo base · sin entradas nuevas', 'var(--color-neutral)'],   // C6-02 (D-51)
                   'unresolved' => ['Operación sin confirmar · sin entradas nuevas', 'var(--color-neutral)']];   // C6-02 (D-50)
    $inputStyle = 'padding:5px 8px; border-radius:6px; border:1px solid var(--color-border-strong); background:var(--color-surface-raised); color:var(--color-text-primary); font-size:12px;';
@endphp
<div style="background:var(--color-surface); border:1px solid var(--color-border-soft); border-radius:8px; margin-bottom:16px;">
    <div style="display:flex; flex-wrap:wrap; align-items:baseline; justify-content:space-between; gap:4px 12px; padding:8px 14px; border-bottom:1px solid var(--color-border-soft);">
        <span style="font-size:11px; font-weight:600; color:var(--color-text-secondary);">Límites de riesgo</span>
        <span style="font-size:10px; color:var(--color-text-muted);">Pérdida neta (cerrados, % del saldo inicial) · trades abiertos · solo bloquean entradas · semáforo de tamaño</span>
    </div>
    @foreach ($accounts as $account)
        @php
            $r = $risk[$account->id];
            [$stateLabel, $stateColor] = $stateStyle[$r['state']];
            if ($r['paused_text']) { $stateLabel = 'En pausa hasta ' . $r['paused_text']; }
            $lossColor = $r['state'] === 'blocked' ? 'var(--color-loss)' : ($r['loss_use'] >= 80 ? 'var(--color-neutral)' : 'var(--color-profit)');
            $openColor = $r['open_use'] >= 100 ? 'var(--color-neutral)' : 'var(--color-profit)';
            // p186 (D-115): semáforo de tamaño
            $lc = $r['light_cfg'] ?? \App\Support\SizeLight::DEFAULTS;
            [$lIcon, $lText, $lTone] = \App\Support\SizeLight::chip($r['light'] ?? ['level' => 'off', 'mult' => 1.0, 'total' => null, 'n' => 0], $lc);
            $lColor = ['profit' => 'var(--color-profit)', 'loss' => 'var(--color-loss)', 'neutral' => 'var(--color-text-primary)', 'muted' => 'var(--color-text-muted)'][$lTone];
        @endphp
        <div style="padding:8px 14px; {{ $loop->last ? '' : 'border-bottom:1px solid var(--color-border-soft);' }}">
            <div style="display:flex; flex-wrap:wrap; align-items:center; gap:6px 18px; font-size:11px; color:var(--color-text-secondary);">
                <span style="font-weight:600; color:var(--color-text-primary); min-width:86px;">{{ $account->label }}</span>
                <span style="display:inline-flex; align-items:center; gap:6px;">
                    {{ $r['label'] }} <span class="font-mono" style="color:{{ $r['pct'] !== null && $r['pct'] > 0 ? 'var(--color-profit)' : (in_array($r['state'], ['blocked', 'paused'], true) ? 'var(--color-loss)' : 'var(--color-text-primary)') }};">{{ $r['pct_text'] }}</span>
                    @if ($r['loss_on'])
                    <span style="color:var(--color-text-muted);">/ −{{ rtrim(rtrim(number_format($r['max_loss'], 2, ',', ''), '0'), ',') }} %</span>
                    <span role="img" aria-label="Uso del límite de pérdida {{ round($r['loss_use']) }} %" style="display:inline-block; width:48px; height:4px; border-radius:2px; background:var(--color-border-strong); overflow:hidden;"><span style="display:block; height:4px; width:{{ max(2, round($r['loss_use'])) }}%; background:{{ $lossColor }};"></span></span>
                    @else
                    <span style="color:var(--color-text-muted);">/ sin límite</span>
                    @endif
                </span>
                <span style="display:inline-flex; align-items:center; gap:6px;">
                    Abiertos <span class="font-mono" style="color:var(--color-text-primary);">{{ $r['open'] }}</span>
                    @if ($r['open_on'])
                    <span style="color:var(--color-text-muted);">/ {{ $r['max_open'] }}</span>
                    <span role="img" aria-label="{{ $r['open'] }} de {{ $r['max_open'] }} trades abiertos" style="display:inline-block; width:48px; height:4px; border-radius:2px; background:var(--color-border-strong); overflow:hidden;"><span style="display:block; height:4px; width:{{ max(2, round($r['open_use'])) }}%; background:{{ $openColor }};"></span></span>
                    @else
                    <span style="color:var(--color-text-muted);">/ sin límite</span>
                    @endif
                </span>
                <span title="Semáforo de tamaño ({{ $lc['auto'] ? 'automático' : 'manual' }}): suma de las últimas {{ $lc['window'] }} operaciones cerradas en veces lo arriesgado. ≥ +{{ \App\Support\SizeLight::num($lc['up_r']) }} → riesgo ×{{ \App\Support\SizeLight::num($lc['up_mult']) }}; en negativo → ×{{ \App\Support\SizeLight::num($lc['down_mult']) }}; si no, ×1. Mientras junta {{ $lc['window'] }}, mira las últimas {{ min($lc['window'], \App\Support\SizeLight::WARMUP) }}. Solo las órdenes nuevas."
                      style="padding:1px 8px; border-radius:999px; border:1px solid var(--color-border-strong); color:{{ $lColor }};">{{ $lIcon }} {{ $lText }}</span>
                <span style="display:inline-flex; align-items:center; gap:5px; color:{{ $stateColor }};"><span style="width:6px; height:6px; border-radius:50%; background:{{ $stateColor }};"></span>{{ $stateLabel }}</span>
                <button type="button" onclick="toggleRiskEdit({{ $account->id }})" style="margin-left:auto; font-size:10px; padding:3px 10px; border-radius:4px; border:1px solid var(--color-border-strong); background:transparent; color:var(--color-text-secondary);">Editar</button>
            </div>
            @if ($r['note'] !== '')
                <div style="font-size:10px; margin-top:3px; color:{{ str_starts_with($r['note'], 'Protecciones desactivadas') ? 'var(--color-neutral)' : 'var(--color-text-muted)' }};">{{ $r['note'] }}</div>
            @endif
            <form id="risk-edit-{{ $account->id }}" method="POST" action="{{ route('trading.accounts.limits', $account) }}" onsubmit="return confirmSizeLight(event, this)"
                  style="display:none; flex-wrap:wrap; align-items:flex-end; gap:8px 12px; margin-top:8px;">
                @csrf @method('PATCH')
                <div style="display:flex; flex-direction:column; gap:3px; font-size:10px; color:var(--color-text-muted);">
                    Pérdida máx. del mes ({{ $rl['monthly_loss_min'] }}–{{ $rl['monthly_loss_max'] }} %)
                    <span style="display:flex; align-items:center; gap:8px;">
                        <input type="number" name="max_monthly_loss_pct" value="{{ $r['max_loss'] + 0 }}" min="{{ $rl['monthly_loss_min'] }}" max="{{ $rl['monthly_loss_max'] }}" step="0.5" required
                               class="font-mono" style="width:80px; {{ $inputStyle }}">
                        <label style="display:flex; align-items:center; gap:4px; color:var(--color-text-secondary);">
                            <input type="hidden" name="monthly_loss_unlimited" value="0">
                            <input type="checkbox" name="monthly_loss_unlimited" value="1" @checked(! $r['loss_enabled'])> Sin límite
                        </label>
                    </span>
                </div>
                <label style="display:flex; flex-direction:column; gap:3px; font-size:10px; color:var(--color-text-muted);">
                    Pausa al llegar al límite (1–30 días)
                    <input type="number" name="loss_pause_days" value="{{ $r['pause_days'] }}" min="1" max="30" step="1" placeholder="hasta fin de mes"
                           class="font-mono" style="width:140px; {{ $inputStyle }}">
                </label>
                <div style="display:flex; flex-direction:column; gap:3px; font-size:10px; color:var(--color-text-muted);">
                    Trades abiertos máx. ({{ $rl['open_trades_min'] }}–{{ $rl['open_trades_max'] }})
                    <span style="display:flex; align-items:center; gap:8px;">
                        <input type="number" name="max_open_trades" value="{{ $r['max_open'] }}" min="{{ $rl['open_trades_min'] }}" max="{{ $rl['open_trades_max'] }}" step="1" required
                               class="font-mono" style="width:80px; {{ $inputStyle }}">
                        <label style="display:flex; align-items:center; gap:4px; color:var(--color-text-secondary);">
                            <input type="hidden" name="open_trades_unlimited" value="0">
                            <input type="checkbox" name="open_trades_unlimited" value="1" @checked(! $r['open_enabled'])> Sin límite
                        </label>
                    </span>
                </div>
                {{-- p186 (D-115): semáforo de tamaño (encendido por defecto con los valores de la prueba del 23-dic) --}}
                <div style="flex-basis:100%; display:flex; flex-direction:column; gap:6px; padding:8px 10px; border-radius:6px; border:1px solid var(--color-border-strong);">
                    <label style="display:flex; align-items:center; gap:6px; font-size:11px; color:var(--color-text-primary);">
                        <input type="hidden" name="size_light_enabled" value="0">
                        <input type="checkbox" name="size_light_enabled" value="1" data-was="{{ $lc['enabled'] ? '1' : '0' }}" @checked($lc['enabled'])>
                        <b>Semáforo de tamaño</b>
                        <span style="color:var(--color-text-muted); font-size:10px;">· sube o baja el riesgo según cómo van las últimas operaciones de la cuenta</span>
                    </label>
                    <div style="display:flex; flex-wrap:wrap; gap:8px 14px;">
                        {{-- p196 (D-121): automático según las suscripciones activas, o el número a mano (el servidor calcula y guarda) --}}
                        <div role="radiogroup" aria-label="Cuántas operaciones mira el semáforo" style="flex-basis:100%; display:flex; flex-direction:column; gap:5px; font-size:11px; color:var(--color-text-secondary);">
                            <span style="font-size:10px; color:var(--color-text-muted);">Mirar las últimas</span>
                            <label style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                                <input type="radio" name="size_light_auto" value="1" @checked($lc['auto'])> <b style="color:var(--color-text-primary);">Automático:</b> {{ \App\Support\SizeLight::autoText($r['light_pace'] ?? null) }}
                            </label>
                            <label style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                                <input type="radio" name="size_light_auto" value="0" @checked(! $lc['auto'])> <b style="color:var(--color-text-primary);">Manual:</b>
                                <input type="number" name="size_light_window" value="{{ $account->size_light_window ?? \App\Support\SizeLight::DEFAULTS['window'] }}" min="5" max="100" step="1" required class="font-mono" style="width:70px; {{ $inputStyle }}"
                                       onfocus="this.form.querySelector('input[name=size_light_auto][value=\'0\']').checked = true"> operaciones ({{ implode('–', \App\Support\SizeLight::LIMITS['window']) }})
                            </label>
                        </div>
                        <label style="display:flex; flex-direction:column; gap:3px; font-size:10px; color:var(--color-text-muted);">
                            Subir si suman ≥ (0–20)
                            <span><input type="number" name="size_light_up_r" value="{{ $lc['up_r'] + 0 }}" min="0" max="20" step="0.5" required class="font-mono" style="width:70px; {{ $inputStyle }}"> veces lo arriesgado</span>
                        </label>
                        <label style="display:flex; flex-direction:column; gap:3px; font-size:10px; color:var(--color-text-muted);">
                            Riesgo cuando van bien (1–3)
                            <span>× <input type="number" name="size_light_up_mult" value="{{ $lc['up_mult'] + 0 }}" min="1" max="3" step="0.05" required class="font-mono" style="width:70px; {{ $inputStyle }}"></span>
                        </label>
                        <label style="display:flex; flex-direction:column; gap:3px; font-size:10px; color:var(--color-text-muted);">
                            Riesgo cuando van en negativo (0,1–1)
                            <span>× <input type="number" name="size_light_down_mult" value="{{ $lc['down_mult'] + 0 }}" min="0.1" max="1" step="0.05" required class="font-mono" style="width:70px; {{ $inputStyle }}"></span>
                        </label>
                    </div>
                    <div style="font-size:10px; color:var(--color-text-muted);">Ejemplo con 0,3 % por operación: van bien → {{ \App\Support\SizeLight::num(0.3 * $lc['up_mult']) }} % · normal → 0,3 % · en negativo → {{ \App\Support\SizeLight::num(0.3 * $lc['down_mult']) }} %. Mientras junta las cerradas que mira, decide con las últimas {{ \App\Support\SizeLight::WARMUP }}; con menos de {{ \App\Support\SizeLight::WARMUP }}: riesgo normal. Solo cambia el tamaño de las nuevas; las abiertas siguen igual.</div>
                </div>
                <button type="submit" style="font-size:11px; font-weight:600; padding:6px 14px; border-radius:6px; border:none; background:var(--color-info); color:#fff;">Guardar</button>
                <button type="button" onclick="toggleRiskEdit({{ $account->id }})" style="font-size:11px; padding:6px 12px; border-radius:6px; border:1px solid var(--color-border-strong); background:transparent; color:var(--color-text-secondary);">Cancelar</button>
                <div style="flex-basis:100%; font-size:10px; color:var(--color-text-muted);">Pausa vacía = sin entradas nuevas hasta fin de mes. Con «Sin límite» marcado, el número y la pausa se ignoran (se guardan para cuando lo vuelvas a activar).</div>
            </form>
        </div>
    @endforeach
</div>
<script>
// p186 (D-115): encender o apagar el semáforo pide confirmación; cambiar solo los números, no
function confirmSizeLight(e, f) {
    const cb = f.querySelector('input[type=checkbox][name=size_light_enabled]');
    if (!cb || f.dataset.ok === '1' || cb.checked === (cb.dataset.was === '1') || typeof Swal === 'undefined') {
        if (typeof showSaving === 'function') showSaving();
        return true;
    }
    e.preventDefault();
    Swal.fire({
        title: cb.checked ? '¿Encender el semáforo de tamaño?' : '¿Apagar el semáforo de tamaño?',
        html: cb.checked ? 'Desde la próxima orden, el riesgo sube o baja según cómo van las últimas operaciones de la cuenta.'
            : 'Desde la próxima orden, todas usan el riesgo normal de su configuración o suscripción.',
        icon: 'question', showCancelButton: true, confirmButtonText: cb.checked ? 'Sí, encender' : 'Sí, apagar',
        cancelButtonText: 'Cancelar', background: '#1f2937', color: '#f3f4f6',
    }).then(r => {
        if (!r.isConfirmed) return;
        f.dataset.ok = '1';
        if (typeof showSaving === 'function') showSaving();
        f.submit();
    });
    return false;
}
function toggleRiskEdit(id) {
    const f = document.getElementById('risk-edit-' + id);
    if (f) f.style.display = f.style.display === 'flex' ? 'none' : 'flex';
}
</script>
@endif
