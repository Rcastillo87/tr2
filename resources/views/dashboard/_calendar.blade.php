{{-- Resultado de cada día del mes. $cal (OverviewStats::calendar), $unit ('$' | 'R') --}}
<div class="ov-c">
    <h3>Calendario de {{ now('America/Bogota')->locale('es')->isoFormat('MMMM') }} <span>{{ $unit === 'R' ? 'veces lo arriesgado' : 'dinero' }} por día de cierre</span></h3>
    <div class="ov-cal">
        @foreach (['L', 'M', 'M', 'J', 'V', 'S', 'D'] as $d)<span>{{ $d }}</span>@endforeach
        @for ($i = 1; $i < $cal['first']; $i++)<span></span>@endfor
        @foreach ($cal['days'] as $n => $d)
            @php
                $v = $d['v'];
                $txt = $v === null ? '·' : ($unit === 'R' ? $S::num($v, 1) : ($v < 0 ? '−' : ($v > 0 ? '+' : '')) . (abs($v) >= 1000 ? number_format(abs($v) / 1000, 1, ',', '') . 'k' : number_format(abs($v), 0, ',', '')));
            @endphp
            <div class="{{ $v === null ? '' : ($v > 0 ? 'up' : ($v < 0 ? 'dn' : '')) }} {{ $n === $cal['today'] ? 'now' : '' }}" @if ($d['n']) title="{{ $d['n'] }} {{ $d['n'] === 1 ? 'operación cerrada' : 'operaciones cerradas' }}" @endif>{{ $n }}<br>{{ $txt }}</div>
        @endforeach
    </div>
</div>
