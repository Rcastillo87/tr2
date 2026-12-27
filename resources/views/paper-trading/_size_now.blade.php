{{-- p207 (D-135): semáforo de Paper de ahora, el riesgo (abre el panel) y con cuánto abre la próxima. Solo administración ($size). --}}
@if ($size)
@php
    [$slIcon, $slText, $slTone] = \App\Support\SizeLight::chip($size['light'], $size['cfg']);
    $pct = fn (float $v) => rtrim(rtrim(number_format($v, 3, ',', ''), '0'), ',') . ' %';
@endphp
<span class="flex items-center gap-2 flex-wrap">
    <span title="Suma de las últimas operaciones cerradas de Paper, en veces lo arriesgado. Con este semáforo abre la próxima."
          style="display:inline-block; padding:3px 10px; border-radius:999px; border:1px solid var(--color-border-strong); font-size:11px; white-space:nowrap; color:{{ ['profit' => 'var(--color-profit)', 'loss' => 'var(--color-loss)', 'neutral' => 'var(--color-text-primary)', 'muted' => 'var(--color-text-muted)'][$slTone] }};">{{ $slIcon }} {{ $slText }}</span>
    <button type="button" onclick="togglePaperSize()" aria-controls="paperSizeForm" class="text-xs px-3 py-1.5 rounded border font-medium"
            style="border-color:var(--color-border-strong); color:var(--color-text-primary);">Riesgo {{ $pct($size['risk']) }} ✎</button>
    <span style="font-size:11px; color:var(--color-text-muted);">la próxima abre con {{ $pct($size['next']) }}</span>
</span>
@endif
