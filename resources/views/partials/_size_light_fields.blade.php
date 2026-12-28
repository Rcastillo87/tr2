{{-- p207: campos del semáforo de tamaño (p186, D-115; p196, D-121), los mismos en Real (plan de riesgo) y en Paper.
     $lc ajustes, $who «la cuenta» | «Paper», $autoText, $window número a mano, $inputStyle, $base riesgo del ejemplo (0,3). --}}
@php $sn = fn ($v) => rtrim(rtrim(number_format((float) $v, 3, ',', ''), '0'), ','); @endphp
<div style="flex-basis:100%; display:flex; flex-direction:column; gap:6px; padding:8px 10px; border-radius:6px; border:1px solid var(--color-border-strong);">
    <label style="display:flex; align-items:center; gap:6px; font-size:11px; color:var(--color-text-primary);">
        <input type="hidden" name="size_light_enabled" value="0">
        <input type="checkbox" name="size_light_enabled" value="1" data-was="{{ $lc['enabled'] ? '1' : '0' }}" @checked($lc['enabled'])>
        <b>Semáforo de tamaño</b>
        <span style="color:var(--color-text-muted); font-size:10px;">· sube o baja el riesgo según cómo van las últimas operaciones de {{ $who }}</span>
    </label>
    <div style="display:flex; flex-wrap:wrap; gap:8px 14px;">
        {{-- p196 (D-121): automático según las suscripciones (o configuraciones) activas, o el número a mano (el servidor calcula) --}}
        <div role="radiogroup" aria-label="Cuántas operaciones mira el semáforo" style="flex-basis:100%; display:flex; flex-direction:column; gap:5px; font-size:11px; color:var(--color-text-secondary);">
            <span style="font-size:10px; color:var(--color-text-muted);">Mirar las últimas</span>
            <label style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                <input type="radio" name="size_light_auto" value="1" @checked($lc['auto'])> <b style="color:var(--color-text-primary);">Automático:</b> <span data-auto-text>{{ $autoText }}</span>
            </label>
            <label style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                <input type="radio" name="size_light_auto" value="0" @checked(! $lc['auto'])> <b style="color:var(--color-text-primary);">Manual:</b>
                <input type="number" name="size_light_window" value="{{ $window }}" min="5" max="100" step="1" required class="font-mono" style="width:70px; {{ $inputStyle }}"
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
    <div style="font-size:10px; color:var(--color-text-muted);">Ejemplo con {{ $sn($base ?? 0.3) }} % por operación: van bien → {{ $sn(($base ?? 0.3) * $lc['up_mult']) }} % · normal → {{ $sn($base ?? 0.3) }} % · en negativo → {{ $sn(($base ?? 0.3) * $lc['down_mult']) }} %. Mientras junta las cerradas que mira, decide con las últimas {{ \App\Support\SizeLight::WARMUP }}; con menos de {{ \App\Support\SizeLight::WARMUP }}: riesgo normal. Solo cambia el tamaño de las nuevas; las abiertas siguen igual.</div>
</div>
