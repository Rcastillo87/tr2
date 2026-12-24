@php
    $m = $o['month'];
    $R = fn ($v) => $S::num($v, 1, 'R');
    $closed = fn ($x) => $x['n'] . ($x['n'] === 1 ? ' cerrada' : ' cerradas');
    $c = $o['curve'];
@endphp
<div><span class="ov-t">Paper Trading: operaciones simuladas</span><span class="ov-t">R = veces lo arriesgado: −1 R es perder lo que se arriesgó</span></div>
<div class="ov-g ov-k">
    @include('dashboard._kpi', ['label' => 'Hoy', 'value' => $R($o['today']['r']), 'tone' => $S::tone($o['today']['r']), 'sub' => $closed($o['today'])])
    @include('dashboard._kpi', ['label' => 'Esta semana', 'value' => $R($o['week']['r']), 'tone' => $S::tone($o['week']['r']), 'sub' => $closed($o['week'])])
    @include('dashboard._kpi', ['label' => 'Este mes', 'value' => $R($m['r']), 'tone' => $S::tone($m['r']), 'sub' => 'mes anterior: ' . ($o['prev']['n'] ? $R($o['prev']['r']) : '—')])
    @include('dashboard._kpi', ['label' => 'Aciertos del mes', 'value' => $m['n'] ? round($m['wr']) . ' %' : '—', 'sub' => $m['n'] ? $m['wins'] . ' de ' . $m['n'] : ''])
    @include('dashboard._kpi', ['label' => 'Ganado ÷ perdido', 'value' => $m['pf_r'] === null ? '—' : number_format($m['pf_r'], 2, ',', ''), 'tone' => $m['pf_r'] === null ? '' : ($m['pf_r'] >= 1 ? 'p' : 'l'), 'sub' => 'más de 1 = gana'])
    @include('dashboard._kpi', ['label' => 'Peor caída', 'value' => $c['points'] === [] ? '—' : $R(-$c['max_dd']), 'sub' => $c['points'] === [] ? '' : 'hoy: ' . $R(-$c['dd']) . ' del máximo'])
</div>
<div class="ov-g ov-2">
    @include('dashboard._curve', ['title' => 'Resultado acumulado en Paper', 'curve' => $c, 'unit' => 'R', 'base' => 0])
    <div class="ov-c">
        <h3>Estrategias este mes <span>R · operaciones · aciertos</span></h3>
        @forelse ($o['strats'] as $name => $x)
            <div class="ov-r"><span>{{ $name }}</span><span><b class="{{ $S::tone($x['r']) }}">{{ $R($x['r']) }}</b> · {{ $x['n'] }} · {{ round($x['wr']) }} %</span></div>
        @empty
            <div class="ov-m">Sin operaciones cerradas este mes.</div>
        @endforelse
    </div>
</div>
<div style="margin-bottom:10px;">@include('dashboard._positions', ['open' => $o['open'], 'title' => 'Abiertas en Paper', 'full' => true])</div>
<div class="ov-g ov-2">
    @include('dashboard._calendar', ['cal' => $o['calendar'], 'unit' => 'R'])
    <div class="ov-c">
        <h3>Por moneda este mes</h3>
        @forelse (array_slice($o['coins'], 0, 10, true) as $sym => $x)
            <div class="ov-r"><span><b>{{ $sym }}</b> · {{ $closed($x) }}</span><b class="{{ $S::tone($x['r']) }}">{{ $R($x['r']) }}</b></div>
        @empty
            <div class="ov-m">Sin operaciones cerradas este mes.</div>
        @endforelse
    </div>
</div>
<div class="ov-g ov-2">
    <div class="ov-c">
        <h3>Compras, ventas y cómo cerraron <span>este mes</span></h3>
        @foreach ($o['sides'] as $k => $x)
            <div class="ov-r"><span>{{ $k === 'Compra' ? 'Compras' : 'Ventas' }}</span><span>{{ $x['n'] }} · <b class="{{ $S::tone($x['r']) }}">{{ $R($x['r']) }}</b></span></div>
        @endforeach
        @foreach ($o['reasons'] as $why => $x)
            <div class="ov-r"><span>{{ ucfirst($why) }}</span><span>{{ $x['n'] }} · <b class="{{ $S::tone($x['r']) }}">{{ $R($x['r']) }}</b></span></div>
        @endforeach
    </div>
    <div class="ov-c">
        <h3>Últimas cerradas <span><a href="{{ route('paper-trading.index') }}" style="color:var(--color-info);">Ver todas →</a></span></h3>
        @forelse ($o['last'] as $x)
            <div class="ov-r"><span><b>{{ $x['sym'] }}</b> · {{ $x['strat'] }} · {{ $x['reason'] }}</span><b class="{{ $S::tone($x['r']) }}">{{ $x['r'] === null ? '—' : $R($x['r']) }}</b></div>
        @empty
            <div class="ov-m">Todavía no hay operaciones cerradas.</div>
        @endforelse
    </div>
</div>
