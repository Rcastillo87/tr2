{{-- p209 (D-136): semáforo negro (opcional) de la cuenta $account; $black = App\Services\BlackLight::state(). --}}
@php
    use App\Services\BlackLight as BL;
    $bNow = BL::nowText($account, $black);
    // p218 (D-142): el inversionista no sabe qué es Paper
    $say = fn (string $t) => ($anon ?? false) ? preg_replace(['/^Paper\b/u', '/\bPaper\b/u', '/ del motor\b/u'], ['El sistema', 'el sistema', ''], $t) : $t;
    $bBox = 'border-radius:6px; background:var(--color-surface-raised); padding:8px 10px;';
@endphp
<div class="black-light" style="flex-basis:100%; padding:10px; border-radius:6px; border:1px solid var(--color-border-strong); font-size:11px; line-height:1.55; color:var(--color-text-secondary);">
    <label style="display:flex; align-items:center; flex-wrap:wrap; gap:6px; color:var(--color-text-primary);">
        <input type="hidden" name="black_enabled" value="0">
        <input type="checkbox" name="black_enabled" value="1" @checked($account->black_enabled)
               onchange="this.closest('.black-light').querySelector('.black-opts').hidden = !this.checked">
        <b>⚫ Semáforo negro</b>
        <span style="padding:0 8px; border-radius:999px; border:1px solid var(--color-border-strong); font-size:10px; color:var(--color-text-secondary);">Opcional</span>
        <span style="color:var(--color-text-muted); font-size:10px;">Deja de abrir cuando las cosas van muy mal</span>
    </label>
    <div style="margin:8px 0 6px; color:var(--color-text-primary);">¿Qué pasa si lo activas?</div>
    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:8px;">
        @foreach (['1. ' . $say('Paper') . ' vigila' => 'Sigue operando siempre, con todas tus configuraciones.', '2. Si va muy mal, para' => 'Esta cuenta no abre operaciones nuevas.',
                   '3. Lo abierto sigue' => 'Con su SL y su TP. No se cierra nada de golpe.', '4. Vuelve sola' => $say('Cuando Paper mejora.') . ' No tienes que hacer nada.'] as $t => $d)
            <div style="{{ $bBox }}"><b style="color:var(--color-text-primary);">{{ $t }}</b><br>{{ $d }}</div>
        @endforeach
    </div>
    <div style="display:flex; flex-wrap:wrap; gap:2px 24px; margin-top:8px;">
        <span><b style="color:var(--color-profit);">Lo bueno:</b> en un mes malo pierdes menos.</span>
        <span><b style="color:var(--color-neutral);">Lo malo:</b> puedes perderte el comienzo de la recuperación.</span>
    </div>
    <div class="black-opts" @if (! $account->black_enabled) hidden @endif role="radiogroup" aria-label="Cuándo para y cuándo vuelve"
         style="margin-top:8px; padding-top:8px; border-top:1px solid var(--color-border-soft);">
        <label style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
            <input type="radio" name="black_auto" value="1" @checked($account->black_auto)> <b style="color:var(--color-text-primary);">Automático:</b> {{ $say(BL::autoText($black)) }}
        </label>
        <label style="display:flex; align-items:center; gap:6px; flex-wrap:wrap; margin-top:5px;">
            <input type="radio" name="black_auto" value="0" @checked(! $account->black_auto)> <b style="color:var(--color-text-primary);">Manual:</b> para en
            @foreach (['stop' => 'y vuelve en', 'back' => ''] as $k => $after)
                <input type="number" name="black_{{ $k }}" value="{{ (float) $account->{'black_' . $k} }}" min="{{ BL::LIMITS[$k][0] }}" max="{{ BL::LIMITS[$k][1] }}" step="0.5"
                       class="font-mono" style="width:72px; {{ $inputStyle }}" onfocus="this.form.querySelector('input[name=black_auto][value=\'0\']').checked = true"> {{ $after }}
            @endforeach
        </label>
        <div style="margin-top:5px; font-size:10px; color:var(--color-text-muted);">Los números son veces lo arriesgado: −10 es haber perdido diez veces lo que arriesga una operación.</div>
    </div>
    @if ($bNow)
        <div style="margin-top:8px;">{{ $say($bNow[0]) }}: esta cuenta <b style="color:{{ $bNow[1] ? 'var(--color-loss)' : 'var(--color-profit)' }};">{{ $bNow[1] ? ($account->black_enabled ? 'no abre' : 'no abriría') : 'sí abriría' }}</b>.</div>
    @endif
</div>
