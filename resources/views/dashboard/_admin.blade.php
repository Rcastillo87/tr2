@if (! $o['has_account'])
    <div class="ov-c" style="margin-bottom:10px;">Todavía no hay una cuenta de broker. <a href="{{ route('trading.accounts') }}" style="color:var(--color-info);">Agregar cuenta →</a></div>
@endif
@php
    $pct = fn ($v) => $o['balance'] && $o['balance'] - $v > 0 ? $S::num($v / ($o['balance'] - $v) * 100, 1, '%') : null;
    $closed = fn ($x) => $x['n'] . ($x['n'] === 1 ? ' cerrada' : ' cerradas');
    $c = $o['curve'];
    $dd = fn ($v, $peak) => $peak > 0 ? $S::num(-$v / $peak * 100, 1, '%') : '—';
    $urgent = count(array_filter($o['attention'], fn ($x) => $x[2] === 'l'));
    $m = $o['month'];
@endphp
{{-- 1. Estado en una línea --}}
<div>
    <span class="ov-t {{ $urgent ? 'l' : 'p' }}">{{ $urgent ? 'Hay algo por atender' : 'Sistema operando' }}</span>
    <span class="ov-t">{{ $o['data_age'] === null ? 'Sin datos de precio' : ($o['data_age'] <= 180 ? 'Datos al día' : 'Último dato hace ' . intdiv($o['data_age'], 60) . ' min') }}</span>
    @if ($o['light'])<a class="ov-t {{ ['profit' => 'p', 'loss' => 'l'][$o['light'][2]] ?? '' }}" href="{{ route('trading.accounts') }}">{{ $o['light'][0] }} {{ $o['light'][1] }}</a>@endif
    @if ($o['searches'] !== [])
        @php $run = collect($o['searches'])->firstWhere('status', 'running'); @endphp
        <span class="ov-t">{{ count($o['searches']) }} {{ count($o['searches']) === 1 ? 'búsqueda' : 'búsquedas' }}{{ $run && $run['total'] > 0 ? ' · ' . round($run['done'] / $run['total'] * 100) . ' %' : ' en cola' }}</span>
    @endif
</div>
{{-- 2. Dinero --}}
<div class="ov-g ov-k">
    @include('dashboard._kpi', ['label' => 'Hoy', 'value' => $S::usd($o['today']['net']), 'tone' => $S::tone($o['today']['net']), 'sub' => $closed($o['today'])])
    @include('dashboard._kpi', ['label' => 'Esta semana', 'value' => $S::usd($o['week']['net']), 'tone' => $S::tone($o['week']['net']), 'sub' => $closed($o['week'])])
    @include('dashboard._kpi', ['label' => 'Este mes', 'value' => $S::usd($m['net']), 'tone' => $S::tone($m['net']), 'sub' => ($pct($m['net']) ?? $closed($m)) . ' · mes anterior ' . ($o['prev']['n'] ? $S::usd($o['prev']['net']) : '—')])
    @include('dashboard._kpi', ['label' => 'Saldo', 'value' => $o['balance'] === null ? '—' : $S::usd($o['balance'], false), 'sub' => 'sin lo abierto', 'live' => 'open-usd'])
    @include('dashboard._kpi', ['label' => 'Lejos del máximo', 'value' => $c['points'] === [] ? '—' : $dd($c['dd'], $c['peak']), 'tone' => $c['dd'] > 0 ? 'l' : '', 'sub' => $c['points'] === [] ? '' : 'peor caída: ' . $dd($c['max_dd'], $c['max_dd_base'])])
</div>
{{-- 3. Curva y atención --}}
<div class="ov-g ov-2">
    @include('dashboard._curve', ['title' => 'Saldo y caída', 'curve' => $c, 'unit' => '$', 'base' => $o['base']])
    <div class="ov-c">
        <h3>Requiere tu atención <span class="{{ $urgent ? 'l' : '' }}">{{ count($o['attention']) ?: '' }}</span></h3>
        @forelse ($o['attention'] as [$who, $what, $tone])
            <div class="ov-r"><span><b class="{{ $tone }}">{{ $who }}</b> {{ $what }}</span></div>
        @empty
            <div class="p">Nada por atender: motor, datos y órdenes en orden.</div>
        @endforelse
    </div>
</div>
{{-- 4. Riesgo y calidad --}}
<div class="ov-g ov-2">
    <div class="ov-c">
        <h3>Riesgo en juego</h3>
        <div class="ov-r"><span>Si todo lo abierto toca su SL</span><b class="{{ $o['open_risk']['risk'] > 0 ? 'w' : '' }}">{{ $S::usd(-$o['open_risk']['risk']) }}{{ $o['balance'] ? ' · ' . $S::num(-$o['open_risk']['risk'] / $o['balance'] * 100, 1, '%') : '' }}</b></div>
        <div class="ov-r"><span>Ganancia ya asegurada por el SL</span><b class="{{ $S::tone($o['open_risk']['locked']) }}">{{ $S::usd($o['open_risk']['locked']) }}</b></div>
        <div class="ov-r"><span>Compras / ventas abiertas</span><b>{{ $o['longs'] }} / {{ count($o['open']) - $o['longs'] }}</b></div>
        <div class="ov-r"><span>Si todas las suscripciones abren a la vez</span><b>{{ \App\Support\RealRisk::fmt($o['if_all']) }}</b></div>
    </div>
    <div class="ov-c">
        <h3>Calidad del mes <span>R = veces lo arriesgado</span></h3>
        <div class="ov-r"><span>Aciertos</span><b>{{ $m['n'] ? round($m['wr']) . ' % · ' . $m['wins'] . ' de ' . $m['n'] : '—' }}</b></div>
        <div class="ov-r"><span>Cuando gana / cuando pierde</span><span><b class="p">{{ $m['avg_win_r'] === null ? '—' : $S::num($m['avg_win_r'], 1, 'R') }}</b> / <b class="l">{{ $m['avg_loss_r'] === null ? '—' : $S::num($m['avg_loss_r'], 1, 'R') }}</b></span></div>
        <div class="ov-r"><span>Ganado ÷ perdido (más de 1 = gana)</span><b class="{{ $m['pf'] === null ? '' : ($m['pf'] >= 1 ? 'p' : 'l') }}">{{ $m['pf'] === null ? '—' : number_format($m['pf'], 2, ',', '') }}</b></div>
        <div class="ov-r"><span>Racha actual</span><b class="{{ $o['streak']['n'] ? ($o['streak']['win'] ? 'p' : 'l') : '' }}">{{ $o['streak']['n'] ? $o['streak']['n'] . ' ' . ($o['streak']['win'] ? 'ganada' : 'perdida') . ($o['streak']['n'] === 1 ? '' : 's') . ($o['streak']['n'] === 1 ? '' : ' seguidas') : '—' }}</b></div>
    </div>
</div>
{{-- 5. Posiciones --}}
<div style="margin-bottom:10px;">@include('dashboard._positions', ['open' => $o['open'], 'title' => 'Posiciones abiertas en Real', 'full' => true, 'showRisk' => true])</div>
{{-- 6. Dónde se gana y se pierde --}}
<div class="ov-g ov-2">
    @include('dashboard._calendar', ['cal' => $o['calendar'], 'unit' => '$'])
    <div class="ov-c">
        <h3>Por moneda este mes <span>Real</span></h3>
        @forelse (array_slice($o['coins'], 0, 10, true) as $sym => $x)
            <div class="ov-r"><span><b>{{ $sym }}</b> · {{ $closed($x) }}</span><b class="{{ $S::tone($x['net']) }}">{{ $S::usd($x['net']) }}</b></div>
        @empty
            <div class="ov-m">Sin operaciones cerradas este mes.</div>
        @endforelse
    </div>
</div>
<div class="ov-g ov-2">
    <div class="ov-c">
        <h3>Estrategias este mes <span>Paper · Real</span></h3>
        @forelse ($o['strats'] as $name => $x)
            @php $cell = fn ($y) => $y ? $S::num($y['r'], 1, 'R') . ' (' . $y['n'] . ')' : '—'; @endphp
            <div class="ov-r"><span>{{ $name }}</span><span><b class="{{ $S::tone($x['paper']['r'] ?? null) }}">{{ $cell($x['paper'] ?? null) }}</b> · <b class="{{ $S::tone($x['real']['r'] ?? null) }}">{{ $cell($x['real'] ?? null) }}</b></span></div>
        @empty
            <div class="ov-m">Sin operaciones cerradas este mes.</div>
        @endforelse
        @if ($o['pairs']['n'])
            <div class="ov-r" title="La misma operación abierta en Paper y en Real con menos de 15 minutos de diferencia, ya cerrada en los dos"><span>¿Real sigue a Paper? {{ $o['pairs']['n'] }} iguales</span><b class="{{ $S::tone($o['pairs']['real'] - $o['pairs']['paper']) }}">{{ $S::num($o['pairs']['real'] - $o['pairs']['paper'], 1, 'R') }} de diferencia</b></div>
        @endif
    </div>
    <div class="ov-c">
        <h3>Cómo cerraron <span>Real, este mes</span></h3>
        @foreach ($o['reasons'] as $why => $x)
            <div class="ov-r"><span>{{ ucfirst($why) }}</span><span><b>{{ $x['n'] }}</b> · <b class="{{ $S::tone($x['net']) }}">{{ $S::usd($x['net']) }}</b></span></div>
        @endforeach
        <div class="ov-r"><span>Comisiones y funding (ya restados)</span><b>{{ $S::usd(-$m['cost']) }}</b></div>
    </div>
</div>
{{-- 7. Mercado --}}
<div class="ov-c" style="margin-bottom:10px;">
    <h3>Mercado <span>cambio de 24 horas · tipo de mercado</span></h3>
    <div style="display:grid; grid-template-columns:repeat(auto-fill,minmax(165px,1fr)); gap:5px 20px;">
        @foreach ($o['market'] as $x)
            <div><b>{{ $x['sym'] }}</b> <span data-ov-chg="{{ $x['pair'] }}" class="{{ $S::tone($x['chg']) }}">{{ $x['chg'] === null ? '—' : $S::num($x['chg'], 1, '%') }}</span>{{ $x['regime'] ? ' · ' . $x['regime'] : '' }}</div>
        @endforeach
    </div>
</div>
