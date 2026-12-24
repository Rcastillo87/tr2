{{-- Número grande. $label, $value, $tone ('' | p | l | w), $sub --}}
<div class="ov-c"><span>{{ $label }}</span><div class="ov-n {{ $tone ?? '' }}">{{ $value }}</div><span class="ov-m" @isset($live) data-ov="{{ $live }}" @endisset>{{ $sub ?? '' }}</span></div>
