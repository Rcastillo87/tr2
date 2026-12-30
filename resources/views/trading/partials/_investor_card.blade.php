{{-- p219 (D-143): tarjeta del inversionista en «Gestionar cuentas» y en el paso 2 del plan. Cómo va en su cuenta y cómo le fue en el pasado, con SU riesgo.
     Recibe: $r (SavedBacktests::cardsByIds o null), $ids (configuraciones), $interval, $cardRisk (% por operación), $now (SubscriptionLive::sum o null si no
     está suscrita), $side y $sideData (en la lista, monedas y botones; en el plan, $planCoins y su estado), $foot, $filter, $rowId.
     D-72: ni el nombre de la estrategia ni su configuración se escriben en el HTML. --}}
@php
    use App\Support\AtRisk;
    $inPlan = isset($planCoins);
    $n = fn (float $v, int $d = 1) => ($v < 0 ? '−' : '') . number_format(abs($v), $d, ',', '.');
    $pct = fn (?float $v, int $d = 1) => $v === null ? '—' : ($v > 0 ? '+' : '') . $n($v, $d) . ' %';
    $cls = fn (?float $v) => $v === null || $v == 0 ? '' : ($v > 0 ? 'sb-pos' : 'sb-neg');
    $cash = fn (float $v) => ($v < 0 ? '−' : ($v > 0 ? '+' : '')) . '$' . number_format(abs($v), abs($v) < 100 ? 2 : 0, ',', '.');
    $m = $r['summary'] ?? null;
    if ($m) {
        $at = AtRisk::figures($r, (float) $cardRisk);
        $one = AtRisk::figures($r, $at['from']);   // como corrió el backtest
        $months = $r['by_month'];
        $wins = $m['active_months'] ? [$m['positive_active_months'], $m['active_months']] : [(int) $m['positive_months'], (int) $m['months_count']];
        $tpm = array_sum(array_filter($r['tpm'], 'is_numeric'));
        $rating = (float) $r['rating'];
        $starColor = \App\Helpers\RatingHelper::getColor($rating);
    }
@endphp
<div @if(!empty($rowId)) id="{{ $rowId }}" @endif class="hb-row acc-card {{ $r['age'] ?? '' }}"
     @include('trading.partials._card_filter')>
    <div class="inv-grid{{ $now ? '' : ' inv-three' }}">
        <div>
            @if($inPlan)<div class="acc-coin"><span class="acc-coin-name"><b>{{ implode(', ', array_map(fn ($s) => str_replace('USDT', '', $s), $planCoins)) }}</b></span></div>
            @else @include($side, $sideData) @endif
            <span class="sb-sub">Config #{{ implode(', #', $ids) }} · {{ \App\Support\StrategyLabel::intervalText($interval) }}</span>
            @if($m)<span class="sb-stars" style="color:{{ $starColor }};">{{ str_repeat('★', (int) round($rating)) . str_repeat('☆', 5 - (int) round($rating)) }}</span> <b style="color:{{ $starColor }};">{{ number_format($rating, 1) }}</b>@endif
            @if($inPlan)<div style="margin-top:8px">@include($side, $sideData)</div>@endif
        </div>
        @if($now)
        <div class="inv-now">
                <div class="inv-t">AHORA, EN TU CUENTA</div>
                @if($now['n'] > 0)<span class="inv-big {{ $cls($now['pnl']) }}">{{ $cash($now['pnl']) }}</span><div>{{ $now['won'] }} {{ $now['won'] === 1 ? 'ganada' : 'ganadas' }} de {{ $now['n'] }} {{ $now['n'] === 1 ? 'cerrada' : 'cerradas' }}</div>
                @elseif($now['open'] === 0)<b style="color:var(--color-text-primary)">Sin operaciones</b><div>Todavía no ha abierto ninguna</div>
                @else<div>Ninguna cerrada todavía</div>@endif
                @if($now['open'] > 0)<div>{{ $now['open'] }} {{ $now['open'] === 1 ? 'abierta' : 'abiertas' }}@if($now['float'] !== null), {{ $now['open'] === 1 ? 'va' : 'van' }} en <b class="{{ $cls($now['float']) }}">{{ $cash($now['float']) }}</b>@endif</div>@endif
        </div>
        @endif
        @if($m)
        <div>
            <div class="inv-t" @if($inPlan) data-past="{{ json_encode(['from' => $at['from'], 'ret' => $one['ret'], 'dd' => $one['dd'], 'month' => $one['month'], 'tramos' => $one['tramos']]) }}" @endif><span>EN EL PASADO, @if($inPlan)CON <span data-p="risk">{{ \App\Support\RealRisk::fmt((float) $cardRisk) }}</span>@else{{ 'CON TU RIESGO' }}@endif</span></div>
            <span class="inv-big {{ $cls($at['ret']) }}" data-p="ret">{{ $pct($at['ret']) }}</span> <span class="sb-muted" style="font-size:11px">({{ $pct($one['ret']) }} al {{ \App\Support\RealRisk::fmt($at['from']) }})</span>
            <span class="sb-sub"><span data-p="month">{{ $pct($at['month'], 2) }}</span> al mes · {{ $r['months'] }} meses</span>
            <div class="hb-kv">
                <span>Peor caída</span><span data-p="dd">{{ $at['dd'] === null ? '—' : $n($at['dd']) . ' %' }}</span>
                <span>Ganadas</span><span>{{ $n($m['win_rate'], 0) }} de cada 100</span>
                <span>Por cada $1 perdido</span><span class="{{ $m['profit_factor'] >= 1 ? 'sb-pos' : 'sb-neg' }}">${{ $n($m['profit_factor'], 2) }}</span>
                <span>Operaciones</span><span>{{ $n($m['total_trades'], 0) }}@if($tpm > 0) · {{ $n($tpm) }} al mes @endif</span>
            </div>
        </div>
        <div>
            <div class="inv-t"><span>MES A MES</span>@if($wins[1] > 0)<b>ganó {{ $wins[0] }} de {{ $wins[1] }}</b>@endif</div>
            @if($months !== [])
                @php
                    $top = max(0.01, max(array_map('abs', $months)));
                    $w = 240 / count($months);
                    $name = fn (string $k) => ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'][(int) substr($k, 5, 2) - 1] . ' ' . substr($k, 2, 2);
                @endphp
                <svg class="inv-bars" viewBox="0 0 240 60" preserveAspectRatio="none" role="img" aria-label="Ganancia de cada mes">
                    <line x1="0" x2="240" y1="30" y2="30"/>
                    @foreach(array_values($months) as $i => $v)<rect x="{{ round($i * $w + $w * .12, 2) }}" y="{{ round($v > 0 ? 29 - abs($v) / $top * 28 : 31, 2) }}" width="{{ round($w * .76, 2) }}" height="{{ round(abs($v) / $top * 28, 2) }}" fill="var(--color-{{ $v > 0 ? 'profit' : 'loss' }})"><title>{{ $name(array_keys($months)[$i]) }}: {{ $v > 0 ? 'ganó' : ($v < 0 ? 'perdió' : 'sin cambio') }}</title></rect>@endforeach
                </svg>
                <div class="inv-ends"><span>{{ $name(array_key_first($months)) }}</span><span>{{ $name(array_key_last($months)) }}</span></div>
            @endif
            @if($at['tramos'])
                @php $tMax = max(0.01, max(array_map('abs', $at['tramos']))); @endphp
                @foreach(['is' => 'Elegir', 'oos' => 'Validación', 'test' => 'Prueba final'] as $k => $name)
                    <div class="hb-bar" title="Meses {{ $r['tramos'][$k]['from'] }}–{{ $r['tramos'][$k]['to'] }}"><span class="sb-muted">{{ $name }}</span>
                        <span><i style="width:{{ max(2, round(abs($at['tramos'][$k]) / $tMax * 100)) }}%;background:var(--color-{{ $at['tramos'][$k] >= 0 ? 'profit' : 'loss' }})"></i></span>
                        <b class="{{ $cls($at['tramos'][$k]) }}" style="text-align:right" data-p="{{ $k }}">{{ $pct($at['tramos'][$k]) }}</b></div>
                @endforeach
            @endif
        </div>
        @else
        <div class="sb-sub">Sin datos del pasado guardados</div>
        @endif
    </div>
    @if($m || $foot !== '')
    <div class="hb-bot">
        <span class="inv-foot">{{ $foot }}</span>
        @foreach($r['labels'] ?? [] as $k)@isset(\App\Support\SearchLabels::LABELS[$k])<span class="hb-lab">{{ \App\Support\SearchLabels::LABELS[$k][0] }} {{ \App\Support\SearchLabels::LABELS[$k][1] }}</span>@endisset @endforeach
        @if($r['loss_alert'] ?? false)<span class="hb-lab warn">⚠️ {{ $m['loss_streak'] }} meses seguidos perdiendo</span>@endif
        @if($m)<details class="inv-more"><summary>Más datos</summary>Sharpe {{ $n($r['sharpe'], 2) }} · Edge {{ $r['edge']['pct'] === null ? '—' : $n($r['edge']['pct'], 2) . ' %' }}</details>@endif
    </div>
    @endif
</div>
