{{-- p173 (D-104) · p174 (D-106): ventana «Configuración usada al abrir» (solo admin). Datos: App\Services\TradeConfigView::load
     (trade, module, snapshot, snapshot_missing, config, card, backtest_id, diff, is_open, account, live, original_sl, duration).
     Abierta y cerrada se ven distintas: abierta = precio actual, PnL flotante y niveles de ahora; cerrada = resultado neto,
     recorrido y dinero final. Maqueta aprobada por el dueño el 22-dic. --}}
@php
    $V = \App\Services\TradeConfigView::class;
    $t = $trade;
    $isReal = $module === 'real';
    $open = $is_open;
    $side = (string) ($t->side ?? 'long');
    $entry = (float) $t->entry_price;
    $num = fn ($v) => is_numeric($v) ? (float) $v : null;
    $sl = $num($t->sl ?? null);
    $tp = $num($t->tp ?? null);
    $lbs = ['60'=>'H1','120'=>'H2','240'=>'H4','D'=>'D1','1'=>'1m','5'=>'5m','15'=>'15m'];
    $rating = $card['rating'] ?? null;
    $stars = $rating === null ? 0 : (int) round($rating);
    $edge = $card['edge']['pct'] ?? null;
    $edgeLevel = $card['edge']['level'] ?? null;
    // precio: 2 decimales desde 1000, 4 desde 1, 6 abajo de 1; sin ceros de sobra
    $px = function ($v) {
        if ($v === null) return '—';
        $a = abs((float) $v);
        $s = number_format((float) $v, $a >= 1000 ? 2 : ($a >= 1 ? 4 : 6), '.', ' ');
        return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    };
    $money = fn ($v) => $v === null ? '—' : (($v > 0 ? '+' : '') . number_format((float) $v, 2, '.', ' '));
    $pct = fn ($v, $d = 2) => $v === null ? '—' : (($v > 0 ? '+' : '') . number_format((float) $v, $d, '.', '') . ' %');
    $cls = fn ($v) => $v === null ? '' : ((float) $v >= 0 ? 'pos' : 'neg');
    $time = fn ($v) => $v ? \Carbon\Carbon::parse($v, 'UTC')->timezone('America/Bogota')->format('d-m H:i') : '—';
    $levelPct = fn ($p) => $p === null || $entry <= 0 ? null : ($side === 'short' ? -1 : 1) * ($p - $entry) / $entry * 100;
    // Barra SL → TP: entrada, ahora o salida y (solo Paper, la base no lo guarda en Real) el mejor y el peor punto
    $best = $isReal ? null : $num($t->max_profit_pct ?? null);
    $worst = $isReal ? null : $num($t->max_loss_pct ?? null);
    $markPrice = $open ? ($live['price'] ?? null) : $num($t->exit_price ?? null);
    $edgeCls = fn (?float $p) => $p === null ? '' : ($p < 12 ? ' edge0' : ($p > 88 ? ' edge1' : ''));
    $pos = [
        'entry' => $V::trackPos($sl, $tp, $entry),
        'mark'  => $V::trackPos($sl, $tp, $markPrice),
        'best'  => $best !== null && $best > 0 ? $V::trackPos($sl, $tp, $V::priceAt($side, $entry, $best)) : null,
        'worst' => $worst !== null && $worst < 0 ? $V::trackPos($sl, $tp, $V::priceAt($side, $entry, $worst)) : null,
    ];
    // TP1 parcial (cierra parte al tocar el TP; el resto sigue con el trailing)
    $tp1Cfg = $num($snapshot['tp1_close_pct'] ?? null);
    $tp1Done = $num($t->tp1_partial_price ?? null) !== null;
    $tp1Net = $isReal ? $num($t->realized_pnl_partial ?? null) : $num($t->tp1_partial_net ?? null);
    // Dinero. Paper: el cierre y el TP1 se registran por separado (cada uno neto); Real: pnl / net_pnl ya son del total
    $comm = (float) ($t->commission ?? 0) + ($isReal ? 0 : (float) ($t->tp1_partial_commission ?? 0));
    $fund = (float) ($t->funding ?? 0) + ($isReal ? 0 : (float) ($t->tp1_partial_funding ?? 0));
    $netTotal = $isReal ? $num($t->net_pnl ?? $t->pnl ?? null) : ($num($t->pnl ?? null) === null ? null : (float) $t->pnl + (float) ($tp1Net ?? 0));
    $gross = $isReal ? $num($t->pnl ?? null) : ($netTotal === null ? null : $netTotal + $comm + $fund);
    $size = $num($t->size ?? null);
    $sizeFull = $isReal ? $num($t->original_size ?? null) : ($tp1Done ? ($size ?? 0) + (float) ($t->tp1_partial_size ?? 0) : null);
    $cfgTags = [
        ['SL', $V::fmt($snapshot['sl_pct'] ?? null) . ' %'], ['TP', $V::fmt($snapshot['tp_pct'] ?? null) . ' %'],
        ['BE', is_numeric($snapshot['be_pct'] ?? null) && (float) $snapshot['be_pct'] < 99 ? $V::fmt($snapshot['be_pct']) . ' %' : 'no'],
        ['Trailing', match ($snapshot['trailing_mode'] ?? null) {
            'atr' => 'ATR × ' . $V::fmt($snapshot['trailing_atr_mult'] ?? null),
            'fixed' => $V::fmt($snapshot['trailing_distance_pct'] ?? null) . ' %' . (! empty($snapshot['trailing_activation_buffer_pct']) ? ' · act. ' . $V::fmt($snapshot['trailing_activation_buffer_pct']) . ' %' : ''),
            null, '', 'none', 'off' => 'no', default => (string) $snapshot['trailing_mode'] }],
        ['TP1', $tp1Cfg ? $V::fmt($tp1Cfg) . ' % al TP' : 'no'],
        ['Duración máx', ((int) ($snapshot['max_duration'] ?? 0)) > 0 ? $V::fmt($snapshot['max_duration']) . ' velas' : 'sin límite'],
        ['Riesgo', $V::fmt($snapshot['risk_per_trade_pct'] ?? null) . ' %'],
        ['Régimen', ! empty($snapshot['regime_filter']) ? (implode(' + ', array_map(fn ($r) => ['TRENDING' => 'tendencia', 'VOLATILE' => 'volátil', 'RANGING' => 'lateral'][$r] ?? strtolower($r), (array) ($snapshot['allowed_regimes'] ?? []))) ?: 'ON') : 'OFF'],
        ['Volumen', ! empty($snapshot['volume_filter']) ? 'ON' : 'OFF'],
        ['BTC', ! empty($snapshot['btc_trend_filter']) ? 'ON' : 'OFF'],
        ['Macro', ! empty($snapshot['macro_trend_filter']) ? 'ON' : 'OFF'],
    ];
    $params = (array) ($snapshot['strategy_config'] ?? []);
    $reason = ['tp' => 'TP', 'sl' => 'SL', 'trailing_stop' => 'trailing stop', 'be' => 'break-even', 'break_even' => 'break-even',
               'max_duration' => 'duración máxima', 'manual' => 'cierre manual', 'signal' => 'señal contraria'][$t->exit_reason ?? ''] ?? ($t->exit_reason ?? '—');
@endphp

<style>
    .tcm { text-align: left; font-size: 12.5px; color: var(--color-text-primary); max-height: 80vh; overflow-y: auto; }
    .tcm .hd { display: flex; flex-wrap: wrap; gap: 6px 8px; align-items: flex-start; padding-bottom: 10px; border-bottom: 1px solid var(--color-border-soft); padding-right: 22px; }
    .tcm .hd .t { flex: 1 1 260px; min-width: 0; }
    .tcm .hd b.n { font-size: 14.5px; }
    .tcm .stars { font-size: 12.5px; margin-left: 6px; white-space: nowrap; }
    .tcm .sub { color: var(--color-text-secondary); font-size: 11.5px; margin-top: 2px; }
    .tcm .st { display: inline-flex; align-items: center; gap: 6px; font-size: 11px; font-weight: 600; padding: 3px 9px; border-radius: 999px; white-space: nowrap; }
    .tcm .st.open { background: #0E2A1A; color: #22C55E; border: 1px solid #14532D; }
    .tcm .st.open i { width: 7px; height: 7px; border-radius: 50%; background: #22C55E; animation: tcmPulse 1.6s infinite; }
    @keyframes tcmPulse { 0% { box-shadow: 0 0 0 0 #22C55E88; } 70% { box-shadow: 0 0 0 7px #22C55E00; } 100% { box-shadow: 0 0 0 0 #22C55E00; } }
    .tcm .st.closed { background: #1A1F2A; color: var(--color-text-secondary); border: 1px solid var(--color-border-strong); }
    .tcm .adm { font-size: 10px; padding: 2px 7px; border-radius: 999px; background: #2D1B69; color: #A78BFA; border: 1px solid #4C1D95; white-space: nowrap; }
    .tcm .pills { display: flex; flex-wrap: wrap; gap: 5px; margin-top: 9px; }
    .tcm .pl { font-size: 10.5px; padding: 2px 8px; border: 1px solid var(--color-border-strong); border-radius: 999px; color: var(--color-text-secondary); white-space: nowrap; }
    .tcm .pl.pref { border-color: #4C1D95; color: #C4B5FD; } .tcm .pl.high { border-color: #166534; color: #4ADE80; }
    .tcm .pl.mid { border-color: #92400E; color: #F59E0B; } .tcm .pl.low, .tcm .pl.warn { border-color: #7F1D1D; color: #F87171; }
    .tcm .hero { display: grid; grid-template-columns: minmax(0, 1.1fr) minmax(0, 2fr); margin-top: 10px; border: 1px solid var(--color-border-soft); border-radius: 10px; overflow: hidden; }
    .tcm .hero .big { padding: 10px 12px; background: var(--color-surface-raised, #161D29); border-right: 1px solid var(--color-border-soft); }
    .tcm .lbl { font-size: 10.5px; color: var(--color-text-muted); }
    .tcm .hero .v { font-size: 24px; font-weight: 700; line-height: 1.1; margin: 2px 0; font-family: ui-monospace, monospace; }
    .tcm .hero .s { font-size: 11.5px; color: var(--color-text-secondary); }
    .tcm .trk { padding: 10px 12px 8px; }
    .tcm .trk .lbl { display: flex; justify-content: space-between; gap: 8px; margin-bottom: 22px; }
    .tcm .bar { position: relative; height: 8px; border-radius: 4px; margin: 0 4px; background: linear-gradient(90deg, #4A1C20 0 var(--e), #123524 var(--e) 100%); }
    .tcm .mk { position: absolute; top: -4px; width: 2px; height: 16px; margin-left: -1px; background: var(--color-text-secondary); }
    .tcm .mk.now { background: var(--color-info); width: 3px; }
    .tcm .mk span { position: absolute; top: 18px; left: 50%; transform: translateX(-50%); font-size: 10px; white-space: nowrap; color: var(--color-text-secondary); font-family: ui-monospace, monospace; }
    .tcm .mk.up span { top: -16px; }
    .tcm .mk.now span { color: var(--color-info); font-weight: 600; }
    .tcm .mk.edge0 span { left: 0; transform: none; } .tcm .mk.edge1 span { left: auto; right: 0; transform: none; }   /* etiqueta pegada al borde: no se corta */
    .tcm .trk .ft { display: flex; justify-content: space-between; gap: 8px; font-size: 10.5px; color: var(--color-text-muted); margin-top: 24px; }
    .tcm .g3 { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; margin-top: 10px; }
    .tcm .box { border: 1px solid var(--color-border-soft); border-radius: 10px; padding: 8px 10px; }
    .tcm h4 { margin: 0 0 5px; font-size: 10.5px; font-weight: 600; color: var(--color-text-muted); }
    .tcm .kv { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 2px 8px; font-size: 11.5px; }
    .tcm .kv > span:nth-child(odd) { color: var(--color-text-secondary); white-space: nowrap; }
    .tcm .kv > span:nth-child(even) { text-align: right; font-family: ui-monospace, monospace; font-size: 11px; overflow-wrap: anywhere; }
    .tcm .pos { color: var(--color-profit); } .tcm .neg { color: var(--color-loss); } .tcm .amb { color: #F59E0B; } .tcm .mut { color: var(--color-text-muted); }
    .tcm .sec { margin-top: 10px; }
    .tcm .tags { display: flex; flex-wrap: wrap; gap: 4px; }
    .tcm .tg { font-size: 10.5px; padding: 2px 7px; border-radius: 5px; background: var(--color-surface-raised, #161D29); border: 1px solid var(--color-border-strong); color: var(--color-text-secondary); white-space: nowrap; }
    .tcm .tg b { color: var(--color-text-primary); font-weight: 600; }
    .tcm .diff { margin-top: 10px; border-left: 3px solid #F59E0B; background: rgba(245, 158, 11, .07); border-radius: 0 8px 8px 0; padding: 7px 10px; font-size: 11.5px; }
    .tcm .diff .o { color: var(--color-text-muted); text-decoration: line-through; } .tcm .diff .n { color: var(--color-info); font-weight: 600; }
    .tcm .err { margin-top: 10px; border-left: 3px solid var(--color-loss); background: rgba(242, 84, 91, .08); border-radius: 0 8px 8px 0; padding: 7px 10px; font-size: 11.5px; }
    .tcm .foot { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 6px; margin-top: 10px; padding-top: 8px; border-top: 1px solid var(--color-border-soft); font-size: 11px; color: var(--color-text-muted); }
    .tcm .foot a { color: var(--color-info); }
    @media (max-width: 640px) {
        .tcm .hero { grid-template-columns: 1fr; } .tcm .hero .big { border-right: 0; border-bottom: 1px solid var(--color-border-soft); }
        .tcm .g3 { grid-template-columns: 1fr; }
    }
    @media (prefers-reduced-motion: reduce) { .tcm .st.open i { animation: none; } }
</style>

<div class="tcm">
    {{-- Encabezado: estrategia, estrellas, moneda, lado, cuenta; insignia abierta (late) o cerrada (con su duración) --}}
    <div class="hd">
        <div class="t">
            <div><b class="n">{{ $t->strategy }}</b>@if($rating !== null)<span class="stars" style="color:{{ \App\Helpers\RatingHelper::getColor($rating) }}">{{ str_repeat('★', $stars) . str_repeat('☆', 5 - $stars) }} {{ number_format($rating, 1) }}</span>@endif</div>
            <div class="sub">{{ $t->symbol }} · {{ $lbs[$t->interval] ?? $t->interval }} · <b class="{{ $side === 'long' ? 'pos' : 'neg' }}">{{ strtoupper($side) }}</b> · #{{ $t->id }} ·
                @if($isReal) Real · {{ ucfirst((string) ($account->broker ?? $t->broker ?? 'broker')) }}@if($account) · {{ $account->label ?: 'cuenta ' . $account->id }} ({{ $account->account_type === 'demo' ? 'Demo' : 'Real' }})@endif
                @else Paper @endif</div>
        </div>
        @if($open)
            <span class="st open"><i></i>{{ ($t->status ?? 'open') === 'open' ? 'ABIERTA' : strtoupper(str_replace('_', ' ', $t->status)) }}{{ $duration ? ' · ' . $duration : '' }}</span>
        @else
            <span class="st closed">CERRADA{{ $duration ? ' · duró ' . $duration : '' }}</span>
        @endif
        <span class="adm">Solo admin</span>
    </div>
    <div class="pills">
        @if($config?->preferred ?? false)<span class="pl pref">★ Preferida para Real</span>@endif
        @if($edge !== null)<span class="pl {{ $edgeLevel }}">Edge {{ ['high' => 'alto', 'mid' => 'medio', 'low' => 'bajo'][$edgeLevel] ?? '' }} · {{ number_format($edge, 2) }} %@if(($card['summary']['risk_pct'] ?? 1) != 1) por 1 % de riesgo @endif</span>@endif
        @foreach($card['labels'] ?? [] as $k)
            @if($k !== 'edge' && isset(\App\Support\SearchLabels::LABELS[$k]))<span class="pl">{{ \App\Support\SearchLabels::LABELS[$k][1] }}</span>@endif
        @endforeach
        @if($card['loss_alert'] ?? false)<span class="pl warn">{{ (int) ($card['summary']['loss_streak'] ?? 0) }} meses seguidos perdiendo</span>@endif
    </div>

    {{-- Lo principal: abierta = PnL flotante al precio actual; cerrada = resultado neto y motivo. Barra del SL al TP. --}}
    <div class="hero">
        <div class="big">
            @if($open)
                <div class="lbl">PnL flotante (precio actual, sin costos)</div>
                @if($live)
                    <div class="v {{ $cls($live['pct']) }}">{{ $pct($live['pct']) }}</div>
                    <div class="s">{{ $money($live['usdt']) }} USDT · precio {{ $px($live['price']) }}</div>
                @else
                    <div class="v mut">—</div><div class="s">sin precio en vivo ahora</div>
                @endif
            @else
                <div class="lbl">Resultado neto</div>
                <div class="v {{ $cls($netTotal) }}">{{ $money($netTotal) }} <span style="font-size:13px;font-weight:500">USDT</span></div>
                <div class="s">{{ $pct($num($t->pnl_pct ?? null)) }} · cerró por <b>{{ $reason }}</b></div>
            @endif
        </div>
        <div class="trk">
            <div class="lbl"><span>{{ $open ? 'Dónde va entre el SL y el TP' : 'Recorrido de la operación' }}</span>
                <span>{{ implode(' · ', array_filter([! empty($t->be_activated) ? 'BE activado' : null, ! empty($t->trailing_applied) ? 'trailing ' . ($open ? 'activo' : 'actuó') : null])) ?: ($open ? 'SL y TP originales' : '') }}</span></div>
            @if($pos['entry'] !== null)
                <div class="bar" style="--e:{{ $pos['entry'] }}%">
                    <div class="mk edge0" style="left:0"><span>SL {{ $px($sl) }}</span></div>
                    @if($pos['worst'] !== null)<div class="mk up{{ $edgeCls($pos['worst']) }}" style="left:{{ $pos['worst'] }}%"><span class="neg">peor {{ $pct($worst, 1) }}</span></div>@endif
                    @if($pos['best'] !== null)<div class="mk up{{ $edgeCls($pos['best']) }}" style="left:{{ $pos['best'] }}%"><span class="pos">mejor {{ $pct($best, 1) }}</span></div>@endif
                    @if($pos['mark'] !== null)<div class="mk now{{ $edgeCls($pos['mark']) }}" style="left:{{ $pos['mark'] }}%"><span>{{ $open ? 'ahora' : 'salida' }} {{ $px($markPrice) }}</span></div>@endif
                    <div class="mk edge1" style="left:100%"><span>TP {{ $px($tp) }}</span></div>
                </div>
                <div class="ft"><span>entrada {{ $px($entry) }}</span>
                    <span>@if($tp1Done)TP1 {{ $V::fmt($tp1Cfg) }} % en {{ $px($num($t->tp1_partial_price)) }} · {{ $time($t->tp1_partial_time ?? null) }}@elseif(! $open && $best !== null && $levelPct($markPrice) !== null)devolvió {{ number_format(max(0, $best - $levelPct($markPrice)), 1) }} % desde el mejor punto @endif</span></div>
            @else
                <div class="mut" style="font-size:11.5px">Sin SL / TP registrados.</div>
            @endif
        </div>
    </div>

    {{-- Tres cajas: niveles, ejecución, dinero --}}
    <div class="g3">
        <div class="box"><h4>{{ $open ? 'Niveles ahora' : 'Niveles' }}</h4><div class="kv">
            <span>SL</span><span>{{ $px($sl) }} <span class="mut">{{ $pct($levelPct($sl), 1) }}</span>@if($original_sl !== null)<br><span class="mut">era {{ $px($original_sl) }}</span>@endif</span>
            <span>TP</span><span>{{ $px($tp) }} <span class="mut">{{ $pct($levelPct($tp), 1) }}</span></span>
            <span>BE</span><span class="{{ ! empty($t->be_activated) ? 'pos' : '' }}">{{ ! empty($t->be_activated) ? 'activado' : ($num($t->be_level ?? null) !== null ? 'en ' . $px($num($t->be_level)) : 'no') }}</span>
            <span>Trailing</span><span>{{ ! empty($t->trailing_applied) ? ($open ? 'activo' : 'actuó') : (($snapshot['trailing_mode'] ?? 'none') && ! in_array($snapshot['trailing_mode'] ?? 'none', ['none', 'off', ''], true) ? 'esperando' : 'no') }}</span>
            <span>TP1 parcial</span><span class="{{ $tp1Done ? 'pos' : '' }}">{{ $tp1Done ? $V::fmt($num($t->tp1_partial_size)) . ' · ' . ($tp1Net !== null ? $money($tp1Net) . ' USDT' : 'hecho') : ($tp1Cfg ? 'pendiente' : 'no') }}</span>
        </div></div>
        <div class="box"><h4>Ejecución</h4><div class="kv">
            @if($isReal && $num($t->entry_price_signal ?? null) !== null)
                <span>Señal → entrada</span><span>{{ $px($num($t->entry_price_signal)) }} → {{ $px($entry) }}</span>
                <span>Deslizamiento</span><span class="{{ abs((float) ($t->slippage_pct ?? 0)) >= 0.1 ? 'amb' : '' }}">{{ $num($t->slippage_pct ?? null) === null ? '—' : number_format((float) $t->slippage_pct, 3) . ' %' }}</span>
            @else
                <span>Entrada</span><span>{{ $px($entry) }}</span>
            @endif
            <span>Abrió</span><span>{{ $time($t->entry_time ?? null) }}</span>
            @unless($open)<span>Salida</span><span>{{ $px($num($t->exit_price ?? null)) }} · {{ $time($t->exit_time ?? null) }}</span>@endunless
            <span>Tamaño</span><span>{{ $V::fmt($size) }}@if($open && $sizeFull !== null && $sizeFull > ($size ?? 0)) <span class="mut">de {{ $V::fmt($sizeFull) }}</span>@endif</span>
            @if($isReal)<span>Apalancamiento</span><span>{{ $V::fmt($num($t->leverage ?? null)) }}×</span>
                @if(! empty($t->order_id))<span>Orden</span><span title="{{ $t->order_id }}">{{ \Illuminate\Support\Str::limit((string) $t->order_id, 10, '…') }}</span>@endif
            @endif
            <span>Régimen</span><span>{{ $t->regime ?: '—' }}</span>
        </div></div>
        <div class="box"><h4>{{ $open ? 'Dinero hasta ahora' : 'Dinero' }}</h4><div class="kv">
            @if($open)
                <span>Comisión</span><span>{{ $money(-$comm) }}</span>
                <span>Funding</span><span>{{ $money(-$fund) }}</span>
                <span>Cobrado (TP1)</span><span class="{{ $cls($tp1Net) }}">{{ $money($tp1Net) }}</span>
                @if($isReal)<span>Saldo al abrir</span><span>{{ $num($t->balance_before ?? null) === null ? '—' : number_format((float) $t->balance_before, 2, '.', ' ') }}</span>@endif
            @else
                <span>Bruto</span><span class="{{ $cls($gross) }}">{{ $money($gross) }}</span>
                <span>Comisión</span><span>{{ $money(-$comm) }}</span>
                <span>Funding</span><span>{{ $money(-$fund) }}</span>
                @if(! $isReal && $tp1Net !== null)<span>de ellos TP1</span><span class="{{ $cls($tp1Net) }}">{{ $money($tp1Net) }}</span>@endif
                <span>Neto</span><span class="{{ $cls($netTotal) }}" style="font-weight:700">{{ $money($netTotal) }}</span>
                @if($isReal && $num($t->balance_before ?? null) !== null)<span>Saldo</span><span>{{ number_format((float) $t->balance_before, 2, '.', ' ') }} → {{ $num($t->balance_after ?? null) === null ? '—' : number_format((float) $t->balance_after, 2, '.', ' ') }}</span>@endif
            @endif
        </div></div>
    </div>

    {{-- Configuración congelada al abrir y parámetros, como etiquetas --}}
    <div class="sec"><h4>{{ $snapshot_missing ? 'Configuración (sin copia congelada: la actual del Historial)' : 'Configuración congelada al abrir' }}</h4>
        <div class="tags">@foreach($cfgTags as [$k, $v])<span class="tg">{{ $k }} <b>{{ $v }}</b></span>@endforeach</div></div>
    @if($params !== [])
        <div class="sec"><h4>Parámetros de la estrategia</h4>
            <div class="tags">@foreach($params as $k => $v)<span class="tg">{{ $k }} <b>{{ $V::fmt($v) }}</b></span>@endforeach</div></div>
    @endif

    @if(! empty($diff))
        <div class="diff"><b class="amb">El Historial cambió después de abrir</b> (esta operación sigue con lo de arriba):
            @foreach($diff as $k => $d)<span style="font-family:ui-monospace,monospace;white-space:nowrap">{{ str_replace('strategy_config.', '', $k) }} <span class="o">{{ $V::fmt($d['old'] ?? null) }}</span> → <span class="n">{{ $V::fmt($d['new'] ?? null) }}</span></span>@if(! $loop->last) · @endif @endforeach
        </div>
    @endif
    @if($isReal && ! empty($t->error_message))
        <div class="err"><b class="neg">Error de la orden:</b> {{ \Illuminate\Support\Str::limit((string) $t->error_message, 300) }}</div>
    @endif

    <div class="foot">
        <span>Origen: @if($backtest_id)<a href="{{ route('backtesting.history') }}#bt-{{ $backtest_id }}">Historial #{{ $backtest_id }} ↗</a>@else — @endif
            @if(! empty($t->strategy_code_md5)) · md5 {{ substr($t->strategy_code_md5, 0, 8) }}@endif</span>
        <span>Horas de Bogotá · lo de arriba no cambia si se edita el Historial</span>
    </div>
</div>
