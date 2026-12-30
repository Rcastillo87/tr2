{{-- p218 (D-142): segunda columna de la tarjeta para el inversionista: el pasado en palabras y con el riesgo de su cuenta (App\Support\PlainPast) --}}
@php
    $tpmOne = array_filter((array) ($r['tpm'] ?? []), 'is_numeric');
    $past = \App\Support\PlainPast::of($r['summary'] ?? null, (float) $cardRisk, $tpmOne ? (float) array_sum($tpmOne) : null);
@endphp
<div class="acc-past">
    @if($past)
        <span class="sb-sub">En el pasado</span>
        @foreach($past['lines'] as $line)<div>{{ $line }}</div>@endforeach
        @if($r['loss_alert'] ?? false)<div style="color:var(--color-loss);">⚠️ Lleva {{ $r['summary']['loss_streak'] }} meses seguidos perdiendo</div>@endif
        @if($past['more'] !== [])
            <details><summary>Ver detalle</summary>@foreach($past['more'] as $line)<div>{{ $line }}</div>@endforeach</details>
        @endif
    @else
        <span class="sb-sub">Sin datos del pasado guardados</span>
    @endif
</div>
