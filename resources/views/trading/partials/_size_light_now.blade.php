{{-- p195 (D-120): semáforo de tamaño de ahora (con el que abre la próxima), una etiqueta por cuenta. $sizeLights llega vacío
     si quien mira no es administración ni inversionista (TradingController). --}}
@if (($sizeLights ?? []) !== [])
<span style="display:inline-flex; flex-wrap:wrap; gap:4px 8px; margin-right:auto;">
    @foreach ($sizeLights as $sl)
        @php
            [$slIcon, $slText, $slTone] = \App\Support\SizeLight::chip($sl['light'], $sl['cfg']);
            if ($sl['black']) { [$slIcon, $slText, $slTone] = ['⚫', 'Semáforo negro · no abre', 'loss']; }   // p209 (D-136)
        @endphp
        <span title="{{ $sl['black'] ? $sl['black'] . '. Lo abierto sigue con su SL y su TP.' : 'Con este semáforo abre la próxima operación de la cuenta.' }} Se ajusta en Gestionar cuentas › Editar plan."
              style="display:inline-block; padding:1px 8px; border-radius:999px; border:1px solid var(--color-border-strong); font-size:11px; white-space:nowrap; color:{{ ['profit' => 'var(--color-profit)', 'loss' => 'var(--color-loss)', 'neutral' => 'var(--color-text-primary)', 'muted' => 'var(--color-text-muted)'][$slTone] }};">{{ $slIcon }} {{ count($sizeLights) > 1 ? $sl['label'] . ' · ' : '' }}{{ $slText }}</span>
    @endforeach
</span>
@endif
