@if (! $o['has_account'])
    <div class="ov-c">Todavía no tienes una cuenta conectada. <a href="{{ route('trading.accounts') }}" style="color:var(--color-info);">Conectar mi cuenta →</a></div>
@else
@php
    $pct = fn ($v) => $o['balance'] && $o['balance'] - $v > 0 ? $S::num($v / ($o['balance'] - $v) * 100, 1, '%') : '';
    $c = $o['curve'];
    $all = $o['all'];
    $gain = $o['base'] ? $all['net'] / $o['base'] * 100 : null;
    $since = $o['since'] ? \Illuminate\Support\Carbon::createFromTimestamp($o['since'], 'America/Bogota')->locale('es')->isoFormat('D [de] MMMM') : null;
    $dd = fn ($v, $peak) => $peak > 0 ? $S::num(-$v / $peak * 100, 1, '%') : '—';
    // BTC en la misma escala: cambio en % desde el mismo día
    $pts = $o['base'] ? array_map(fn ($p) => [$p[0], round(($p[1] / $o['base'] - 1) * 100, 3)], $c['points']) : [];
@endphp
<div><span class="ov-t {{ $o['running'] ? 'p' : 'w' }}">{{ $o['running'] ? 'Tu cuenta está operando' : 'Tu cuenta está en pausa: no abre operaciones nuevas' }}</span></div>
<div class="ov-g ov-k">
    @include('dashboard._kpi', ['label' => 'Saldo', 'value' => $o['balance'] === null ? '—' : $S::usd($o['balance'], false), 'sub' => 'sin lo abierto', 'live' => 'open-usd'])
    @include('dashboard._kpi', ['label' => 'Hoy', 'value' => $S::usd($o['today']['net']), 'tone' => $S::tone($o['today']['net']), 'sub' => $pct($o['today']['net'])])
    @include('dashboard._kpi', ['label' => 'Este mes', 'value' => $S::usd($o['month']['net']), 'tone' => $S::tone($o['month']['net']), 'sub' => $pct($o['month']['net'])])
    @include('dashboard._kpi', ['label' => 'Desde el inicio', 'value' => $S::usd($all['net']), 'tone' => $S::tone($all['net']), 'sub' => ($gain === null ? '' : $S::num($gain, 1, '%')) . ($since ? " · desde el {$since}" : '')])
    @include('dashboard._kpi', ['label' => 'Peor caída', 'value' => $c['points'] === [] ? '—' : $dd($c['max_dd'], $c['max_dd_base']), 'sub' => $c['points'] === [] ? '' : 'hoy: ' . $dd($c['dd'], $c['peak']) . ' del máximo'])
</div>
<div class="ov-g ov-2">
    @include('dashboard._curve', ['title' => 'Tu cuenta contra solo comprar BTC', 'curve' => ['points' => $pts], 'unit' => '%', 'base' => 0, 'btc' => $o['btc']])
    @include('dashboard._calendar', ['cal' => $o['calendar'], 'unit' => '$'])
</div>
<div class="ov-g ov-2">
    <div class="ov-c">
        <h3>Mes a mes</h3>
        @forelse ($o['months'] as $k => $x)
            <div class="ov-r"><span>{{ ucfirst(\Illuminate\Support\Carbon::parse($k . '-01')->locale('es')->isoFormat('MMMM YYYY')) }}</span><b class="{{ $S::tone($x['net']) }}">{{ $S::usd($x['net']) }}{{ $x['pct'] === null ? '' : ' · ' . $S::num($x['pct'], 1, '%') }}</b></div>
        @empty
            <div class="ov-m">Aparece con la primera operación cerrada.</div>
        @endforelse
    </div>
    <div class="ov-c">
        <h3>Cómo se gana y se pierde <span>desde el inicio</span></h3>
        <div class="ov-r"><span>Operaciones ganadas</span><b>{{ $all['wins'] }} de {{ $all['n'] }}</b></div>
        <div class="ov-r"><span>Ganancia promedio</span><b class="p">{{ $all['avg_win'] === null ? '—' : $S::usd($all['avg_win']) }}</b></div>
        <div class="ov-r"><span>Pérdida promedio</span><b class="l">{{ $all['avg_loss'] === null ? '—' : $S::usd($all['avg_loss']) }}</b></div>
        <div class="ov-r"><span>Comisiones de este mes (ya restadas)</span><b>{{ $S::usd(-$o['month']['cost']) }}</b></div>
    </div>
</div>
<div class="ov-g ov-2">
    @include('dashboard._positions', ['open' => $o['open'], 'title' => 'Operaciones abiertas', 'full' => false])
    <div class="ov-c">
        <h3>Últimas cerradas <span><a href="{{ route('trading.index') }}" style="color:var(--color-info);">Ver todas →</a></span></h3>
        @forelse ($o['last'] as $x)
            <div class="ov-r"><span><b>{{ $x['sym'] }}</b> · {{ \Illuminate\Support\Carbon::createFromTimestamp($x['ts'], 'America/Bogota')->locale('es')->isoFormat('D MMM') }}</span><b class="{{ $S::tone($x['net']) }}">{{ $S::usd($x['net']) }}</b></div>
        @empty
            <div class="ov-m">Todavía no hay operaciones cerradas.</div>
        @endforelse
    </div>
</div>
@endif
