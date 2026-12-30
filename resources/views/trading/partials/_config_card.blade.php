{{-- p161 (D-96): tarjeta de dos líneas del Historial / «Resultados de búsqueda» (estilos en param-search._cards) para
     Trading › Cuentas: la lista «Configuraciones suscritas» y el modal «Agregar configuración».
     Recibe: $r (fila de App\Services\SavedBacktests::cardsByIds o null si la config no tiene backtest guardado),
     $title, $subtitle, $anon (inversionista), $side (vista de la última columna) y $sideData; opcionales $rowId y $rowClass.
     D-72: al inversionista no le llega ni el nombre (lo arma quien incluye) ni la configuración: el JSON de parámetros
     no se escribe en el HTML. p218 (D-142): en vez de métricas, estrellas y etiquetas ve _plain_past con $cardRisk, el riesgo de su cuenta. --}}
@php
    $pct = fn ($v, int $d = 1) => $v === null ? '—' : (($v > 0 ? '+' : '') . number_format((float) $v, $d) . '%');
    $cls = fn ($v) => $v === null ? '' : ($v > 0 ? 'sb-pos' : ($v < 0 ? 'sb-neg' : ''));
    $m = $r['summary'] ?? null;
    $t = $r['tramos'] ?? null;
    $tMax = $t ? max(0.01, abs($t['is']['ret']), abs($t['oos']['ret']), abs($t['test']['ret'])) : 1;
    $dd = $m ? ($m['max_drawdown_floating_pct'] ?? $m['max_drawdown_pct']) : null;
    $tpm = $r['tpm'] ?? [];
    $tpmTxt = count($tpm) <= 1
        ? ((($v = reset($tpm)) === null || $v === false) ? 'N/D' : number_format($v, 2))
        : collect($tpm)->map(fn ($v, $s) => str_replace('USDT', '', $s) . ' ' . ($v === null ? 'N/D' : number_format($v, 2)))->implode(' · ');
    $edge = $r['edge']['pct'] ?? null;
    $risk = $r['params']['risk'] ?? null;
    $rating = (float) ($r['rating'] ?? 0);
    $starColor = \App\Helpers\RatingHelper::getColor($rating);
    $stars = (int) round($rating);
@endphp
{{-- p163 (D-98): $filter = datos para los filtros de la página (moneda, temporalidad, etiquetas, cuenta y, solo admin, estrategia) --}}
<div @if(!empty($rowId)) id="{{ $rowId }}" @endif class="hb-row acc-card {{ $r['age'] ?? '' }} {{ $rowClass ?? '' }}"
     @isset($filter) data-f-coins="{{ json_encode(array_values($filter['coins'])) }}" data-f-iv="{{ $filter['iv'] }}"
     data-f-labels="{{ json_encode(array_values($filter['labels'])) }}" data-f-sort="{{ json_encode((object) ($filter['sort'] ?? [])) }}"@isset($filter['acc']) data-f-acc="{{ $filter['acc'] }}"@endisset
     @if(! $anon && ($filter['sid'] ?? null) !== null) data-f-sid="{{ $filter['sid'] }}"@endif @endisset>
    <div class="hb-grid acc-grid{{ $anon ? ' acc-plain' : '' }}">
        {{-- Configuración: nombre (anónimo para el inversionista) y estrellas --}}
        <div style="font-size:12px">
            <b style="color:var(--color-text-primary)">{{ $title }}</b>
            @if($subtitle !== '')<span class="sb-sub">{{ $subtitle }}</span>@endif
            @if($anon)
            @elseif($r)
                <span class="sb-stars" style="color:{{ $starColor }};">{{ str_repeat('★', $stars) . str_repeat('☆', 5 - $stars) }}</span>
                <b style="color:{{ $starColor }};">{{ number_format($rating, 1) }}</b>
            @else
                <span class="sb-sub">Sin backtest guardado: no hay métricas para mostrar</span>
            @endif
        </div>
        @if($anon)
        @include('trading.partials._plain_past')
        @else
        {{-- Retorno total y promedio al mes --}}
        <div>
            @if($m)
                <b class="{{ $cls($m['total_return_pct']) }}" style="font-size:17px" @if($m['ret_approx']) title="Aproximado: este backtest no guardó su retorno total (anterior a D-70)" @endif>{{ $m['ret_approx'] ? '≈ ' : '' }}{{ $pct($m['total_return_pct']) }}</b>
                <span class="sb-sub">{{ $pct($r['ret_month'], 2) }} / mes · {{ $r['months'] }} meses</span>
            @else
                <span class="sb-muted">—</span>
            @endif
        </div>
        {{-- Métricas (las del Historial, con Win rate, Sharpe y Edge de color, D-94) --}}
        <div class="hb-kv">
            @if($m)
                <span>Consistencia</span><span>{{ number_format($m['consist_pct'], 0) }}%@if($m['active_months'] ?? null) · {{ $m['positive_active_months'] ?? 0 }}/{{ $m['active_months'] }}@elseif($m['months_count']) · {{ $m['positive_months'] }}/{{ $m['months_count'] }}@endif</span>
                <span>PF</span><span class="{{ $m['profit_factor'] >= 1 ? 'sb-pos' : 'sb-neg' }}">{{ number_format($m['profit_factor'], 2) }}</span>
                <span>DD máx</span><span>{{ $dd === null ? '—' : number_format($dd, 1) . '%' }}</span>
                <span>Trades</span><span>{{ number_format($m['total_trades']) }} · {{ $tpmTxt }}/mes</span>
                <span>Win rate</span><span>{{ number_format($m['win_rate'], 0) }}%</span>
                <span>Sharpe</span><span>{{ number_format($r['sharpe'], 2) }}</span>
                <span title="Edge por operación, por cada 1 % de riesgo: retorno total ÷ operaciones ÷ riesgo por operación (con 1 % es el mismo número). Verde ≥ 0.70 % (etiqueta «Edge alto»), ámbar 0.30–0.69 %, rojo &lt; 0.30 %">Edge</span><span class="hb-edge {{ $r['edge']['level'] ?? '' }}">{{ $m['ret_approx'] && $edge !== null ? '≈ ' : '' }}{{ $edge === null ? '—' : number_format($edge, 2, '.', '') . ' %' }}@if(($m['risk_pct'] ?? 1) != 1)<small class="hb-edge-note" title="El backtest corrió con {{ rtrim(rtrim(number_format($m['risk_pct'], 2, ',', ''), '0'), ',') }} % de riesgo por operación"> por 1 % de riesgo</small>@endif</span>
            @endif
        </div>
        {{-- Tramos: Elegir · Validación · Prueba final --}}
        <div>
            @if($t)
                @foreach(['is' => 'Elegir', 'oos' => 'Validación', 'test' => 'Prueba final'] as $k => $name)
                    <div class="hb-bar" title="Meses {{ $t[$k]['from'] }}–{{ $t[$k]['to'] }}">
                        <span class="sb-muted">{{ $name }}</span>
                        <span><i style="width:{{ max(2, round(abs($t[$k]['ret']) / $tMax * 100)) }}%;background:{{ $t[$k]['ret'] >= 0 ? 'var(--color-profit)' : 'var(--color-loss)' }}"></i></span>
                        <b class="{{ $cls($t[$k]['ret']) }}" style="text-align:right">{{ $pct($t[$k]['ret']) }}</b>
                    </div>
                @endforeach
            @elseif($r)
                <span class="sb-muted" style="font-size:11px">—</span>
                <span class="sb-sub">guardado sin sus meses</span>
            @endif
        </div>
        @endif
        {{-- Última columna: monedas de la suscripción o botón de agregar --}}
        <div>@include($side, $sideData)</div>
    </div>
    {{-- Solo administración: configuración, riesgo del backtest y etiquetas; sin backtest guardado no hay nada que mostrar --}}
    @if($r && ! $anon)
    <div class="hb-bot">
        <span class="hb-cfg" data-cfg="{{ json_encode($r['cfg']) }}"></span>
        @if($risk !== null && $risk !== '')<span class="sb-tag acc-risk">Backtest al {{ $risk }}% por operación</span>@endif
        <span style="flex:1"></span>
        @foreach($r['labels'] ?? [] as $k)
            @if(isset(\App\Support\SearchLabels::LABELS[$k]))<span class="hb-lab">{{ \App\Support\SearchLabels::LABELS[$k][0] }} {{ \App\Support\SearchLabels::LABELS[$k][1] }}</span>@endif
        @endforeach
        @if($r['loss_alert'] ?? false)<span class="hb-lab warn">⚠️ {{ $m['loss_streak'] }} meses seguidos perdiendo</span>@endif
    </div>
    @endif
</div>
