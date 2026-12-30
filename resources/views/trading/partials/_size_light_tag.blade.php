{{-- p195 (D-120): semáforo con que abrió la operación (no cambia después); nada si abrió antes de p186. En Real, también el inversionista (p213). --}}
@if ($showLight ?? false)
@php $slTag = \App\Support\SizeLight::tradeTag(\App\Services\TradeConfigView::decode($trade->config_snapshot ?? null)); @endphp
@if ($slTag)
<span title="{{ $slTag[3] }}" style="display:inline-block; padding:0 6px; border-radius:999px; border:1px solid var(--color-border-strong); font-size:10px; white-space:nowrap; color:{{ ['profit' => 'var(--color-profit)', 'loss' => 'var(--color-loss)', 'neutral' => 'var(--color-text-primary)'][$slTag[2]] }};">{{ $slTag[0] }} {{ $slTag[1] }}</span>
@endif
@endif
