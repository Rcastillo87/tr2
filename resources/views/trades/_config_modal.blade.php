{{-- p173 (dueño 20-dic, D-104): ventana «Configuración usada al abrir» (solo admin). Datos: App\Services\TradeConfigView::load
     (trade, module, snapshot, snapshot_missing, config, card = tarjeta del Historial del backtest de origen, backtest_id, diff). --}}
@php
    $isReal = $module === 'real';
    $isOpen = in_array($trade->status ?? 'open', ['open', 'pending_open', 'orphaned', 'pending_close'], true);
    $lbs = ['60'=>'H1','120'=>'H2','240'=>'H4','D'=>'D1','1'=>'1m','5'=>'5m','15'=>'15m'];
    $rating = $card['rating'] ?? null;
    $stars = $rating === null ? 0 : (int) round($rating);
    $starColor = $rating === null ? 'var(--color-text-muted)' : \App\Helpers\RatingHelper::getColor($rating);
    $labels = $card['labels'] ?? [];
    $edge = $card['edge']['pct'] ?? null;
    $edgeLevel = $card['edge']['level'] ?? null;
    $lossAlert = (bool) ($card['loss_alert'] ?? false);
    $lossStreak = (int) ($card['summary']['loss_streak'] ?? 0);
    $preferred = (bool) ($config?->preferred ?? false);
    $fmtVal = fn ($v) => \App\Services\TradeConfigView::fmt($v);
    $fmtPct = fn ($v) => $v === null ? '—' : $fmtVal($v) . ' %';
    $fmtTime = fn ($t) => $t ? \Carbon\Carbon::parse($t, 'UTC')->timezone('America/Bogota')->format('d-m-Y H:i') : '—';
    $fmtMoney = fn ($v) => $v === null ? '—' : number_format((float) $v, 2, '.', ',');
    $edgeColor = $edgeLevel === 'high' ? '#4ADE80' : ($edgeLevel === 'mid' ? '#F59E0B' : '#F87171');
    $edgeBorder = $edgeLevel === 'high' ? '#166534' : ($edgeLevel === 'mid' ? '#92400E' : '#7F1D1D');
@endphp

<style>
    .trade-config-modal { font-size: 12px; color: var(--color-text-primary); text-align: left; max-height: 78vh; overflow-y: auto; padding-right: 4px; }
    .trade-config-modal .tcm-sec { font-size: 10px; font-weight: 600; letter-spacing: .04em; color: var(--color-text-muted); text-transform: uppercase; margin: 10px 0 4px; padding-top: 8px; border-top: 1px solid var(--color-border-soft); }
    .trade-config-modal .tcm-grid { display: grid; grid-template-columns: auto 1fr; gap: 2px 12px; font-size: 11px; }
    .trade-config-modal .tcm-grid .tcm-k { color: var(--color-text-muted); }
    .trade-config-modal .tcm-grid .tcm-v { font-family: ui-monospace, monospace; color: var(--color-text-primary); text-align: right; }
    .trade-config-modal .tcm-pill { display: inline-flex; align-items: center; gap: 4px; font-size: 10.5px; padding: 2px 8px; border: 1px solid var(--color-border-strong); border-radius: 999px; color: var(--color-text-secondary); background: var(--color-surface); margin: 0 4px 4px 0; white-space: nowrap; }
    .trade-config-modal .tcm-diff-old { color: var(--color-text-muted); text-decoration: line-through; }
    .trade-config-modal .tcm-diff-new { color: var(--color-info); font-weight: 600; }
    .trade-config-modal .tcm-diff-box { border-left: 2px solid #F59E0B; padding: 6px 10px; background: rgba(245, 158, 11, .07); border-radius: 0 6px 6px 0; margin: 6px 0; }
    @media (max-width: 640px) {
        .trade-config-modal .tcm-grid { grid-template-columns: 1fr; }
        .trade-config-modal .tcm-grid .tcm-v { text-align: left; padding-bottom: 4px; }
    }
</style>

<div class="trade-config-modal">
    <div style="display:flex;align-items:center;gap:8px;padding-bottom:8px;margin-bottom:8px;border-bottom:1px solid var(--color-border-soft);">
        <span style="font-size:15px;">⚙</span>
        <b style="font-size:14px;flex:1;">Configuración usada al abrir</b>
        <span style="font-size:9.5px;padding:2px 7px;border-radius:999px;background:#2D1B69;color:#8B5CF6;border:1px solid #4C1D95;white-space:nowrap;">🛡️ Solo admin</span>
    </div>

    <div style="display:flex;flex-wrap:wrap;align-items:center;gap:6px 10px;margin-bottom:2px;">
        <b style="font-size:13px;color:var(--color-text-primary);">{{ $trade->strategy }}</b>
        @if($rating !== null)
            <span style="color:{{ $starColor }};font-size:12px;white-space:nowrap;">{{ str_repeat('★', $stars) . str_repeat('☆', 5 - $stars) }} <b>{{ number_format($rating, 1) }}</b></span>
        @endif
    </div>
    <div style="font-size:11px;color:var(--color-text-muted);margin-bottom:6px;">
        {{ $trade->symbol }} · {{ $lbs[$trade->interval] ?? $trade->interval }} ·
        <b style="color:{{ ($trade->side ?? 'long') === 'long' ? 'var(--color-profit)' : 'var(--color-loss)' }}">{{ strtoupper((string) ($trade->side ?? '—')) }}</b>
        · abierta {{ $fmtTime($trade->entry_time ?? null) }} · #{{ $trade->id }}
    </div>

    <div>
        @if($preferred)<span class="tcm-pill" style="border-color:#4C1D95;color:#C4B5FD;">★ Preferida para Real</span>@endif
        @if($edge !== null)
            <span class="tcm-pill" style="border-color:{{ $edgeBorder }};color:{{ $edgeColor }};">🎯 Edge {{ $edgeLevel === 'high' ? 'alto' : ($edgeLevel === 'mid' ? 'medio' : 'bajo') }} · {{ number_format($edge, 2) }} %</span>
        @endif
        @foreach($labels as $k)
            @if($k !== 'edge' && isset(\App\Support\SearchLabels::LABELS[$k]))   {{-- Edge ya va arriba con su valor --}}
                <span class="tcm-pill">{{ \App\Support\SearchLabels::LABELS[$k][0] }} {{ \App\Support\SearchLabels::LABELS[$k][1] }}</span>
            @endif
        @endforeach
        @if($lossAlert)<span class="tcm-pill" style="border-color:#7F1D1D;color:#F87171;">⚠️ {{ $lossStreak }} meses seguidos perdiendo</span>@endif
    </div>

    <div class="tcm-sec">Operación</div>
    @php
        $gross = $trade->pnl ?? null;
        $net = $isReal ? ($trade->net_pnl ?? $trade->pnl ?? null) : ($trade->pnl ?? null);
        $commission = $trade->commission ?? null;
        $funding = $trade->funding ?? null;
        $reason = $trade->exit_reason ?? null;
        $regime = $trade->regime ?? null;
    @endphp
    <div class="tcm-grid">
        <span class="tcm-k">Abierta</span><span class="tcm-v">{{ $fmtTime($trade->entry_time ?? null) }}</span>
        <span class="tcm-k">Cerrada</span><span class="tcm-v">{{ $isOpen ? '— (abierta)' : $fmtTime($trade->exit_time ?? null) }}</span>
        <span class="tcm-k">Entrada</span><span class="tcm-v">{{ $fmtVal($trade->entry_price ?? null) }}</span>
        <span class="tcm-k">Salida</span><span class="tcm-v">{{ $isOpen ? '—' : $fmtVal($trade->exit_price ?? null) }}</span>
        <span class="tcm-k">Tamaño</span><span class="tcm-v">{{ $fmtVal($trade->size ?? null) }}</span>
        @if($isReal && isset($trade->leverage))
            <span class="tcm-k">Apalancamiento</span><span class="tcm-v">{{ $fmtVal($trade->leverage) }}×</span>
        @endif
        <span class="tcm-k">Régimen</span><span class="tcm-v">{{ $regime ?: '—' }}</span>
        <span class="tcm-k">PnL bruto</span><span class="tcm-v" style="color:{{ ($gross ?? 0) >= 0 ? 'var(--color-profit)' : 'var(--color-loss)' }}">{{ $fmtMoney($gross) }}</span>
        <span class="tcm-k">Comisión</span><span class="tcm-v">{{ $fmtMoney($commission) }}</span>
        <span class="tcm-k">Funding</span><span class="tcm-v">{{ $fmtMoney($funding) }}</span>
        <span class="tcm-k">PnL neto</span><span class="tcm-v" style="font-weight:600;color:{{ ($net ?? 0) >= 0 ? 'var(--color-profit)' : 'var(--color-loss)' }}">{{ $fmtMoney($net) }}</span>
        @if(isset($trade->pnl_pct))
            <span class="tcm-k">PnL %</span><span class="tcm-v" style="color:{{ ($trade->pnl_pct ?? 0) >= 0 ? 'var(--color-profit)' : 'var(--color-loss)' }}">{{ $fmtVal($trade->pnl_pct) }} %</span>
        @endif
        <span class="tcm-k">Motivo</span><span class="tcm-v">{{ $reason ?: '—' }}</span>
    </div>

    <div class="tcm-sec">Niveles al abrir <span style="text-transform:none;font-weight:400;letter-spacing:0;color:var(--color-text-muted);">· {{ $snapshot_missing ? 'sin copia congelada: config actual del Historial' : 'copia congelada' }}</span></div>
    <div class="tcm-grid">
        <span class="tcm-k">SL</span><span class="tcm-v">{{ $fmtPct($snapshot['sl_pct'] ?? null) }}</span>
        <span class="tcm-k">TP</span><span class="tcm-v">{{ $fmtPct($snapshot['tp_pct'] ?? null) }}</span>
        <span class="tcm-k">BE</span><span class="tcm-v">{{ $fmtPct($snapshot['be_pct'] ?? null) }}</span>
        <span class="tcm-k">Trailing</span><span class="tcm-v">{{ ($snapshot['trailing_mode'] ?? '—') }} @if(!empty($snapshot['trailing_atr_mult'])) · ATR × {{ $fmtVal($snapshot['trailing_atr_mult']) }} @endif @if(!empty($snapshot['trailing_distance_pct'])) · {{ $fmtVal($snapshot['trailing_distance_pct']) }} % @endif</span>
        <span class="tcm-k">TP1 cierre parcial</span><span class="tcm-v">{{ $fmtPct($snapshot['tp1_close_pct'] ?? null) }}</span>
        <span class="tcm-k">Duración máx</span><span class="tcm-v">{{ isset($snapshot['max_duration']) ? ((int) $snapshot['max_duration'] > 0 ? $fmtVal($snapshot['max_duration']) . ' velas' : 'sin límite') : '—' }}</span>
        <span class="tcm-k">Riesgo/trade</span><span class="tcm-v">{{ $fmtPct($snapshot['risk_per_trade_pct'] ?? null) }}</span>
    </div>

    <div class="tcm-sec">Parámetros de la estrategia</div>
    <div class="tcm-grid">
        @php $sc = (array) ($snapshot['strategy_config'] ?? []); @endphp
        @forelse($sc as $pk => $pv)
            <span class="tcm-k">{{ $pk }}</span><span class="tcm-v">{{ $fmtVal($pv) }}</span>
        @empty
            <span class="tcm-k">—</span><span class="tcm-v">sin parámetros de estrategia</span>
        @endforelse
        <span class="tcm-k">Filtros</span><span class="tcm-v">
            régimen {{ !empty($snapshot['regime_filter']) ? 'ON' : 'OFF' }}
            · volumen {{ !empty($snapshot['volume_filter']) ? 'ON' : 'OFF' }}
            · BTC {{ !empty($snapshot['btc_trend_filter']) ? 'ON' : 'OFF' }}
            · macro {{ !empty($snapshot['macro_trend_filter']) ? 'ON' : 'OFF' }}
        </span>
    </div>

    @if(!empty($diff))
        <div class="tcm-sec" style="color:#F59E0B;">⚠️ Cambios desde el Historial</div>
        <div class="tcm-diff-box">
            <div style="font-size:11px;color:var(--color-text-secondary);margin-bottom:4px;">La config del Historial cambió después de la apertura:</div>
            @foreach($diff as $k => $d)
                <div style="font-size:11px;font-family:ui-monospace,monospace;">
                    <span class="tcm-k">{{ $k }}</span>
                    <span class="tcm-diff-old">{{ $fmtVal($d['old'] ?? null) }}</span>
                    →
                    <span class="tcm-diff-new">{{ $fmtVal($d['new'] ?? null) }}</span>
                </div>
            @endforeach
            <div style="font-size:10.5px;color:var(--color-text-muted);margin-top:5px;">Esta operación NO se ve afectada (muestra la config congelada al abrir).</div>
        </div>
    @endif

    <div class="tcm-sec" style="display:flex;justify-content:space-between;align-items:center;">
        <span>Origen</span>
        <span style="text-transform:none;letter-spacing:0;font-weight:400;color:var(--color-text-muted);font-family:ui-monospace,monospace;">
            @if($backtest_id)
                <a href="{{ route('backtesting.history') }}#bt-{{ $backtest_id }}" style="color:var(--color-info);text-decoration:underline;">Historial #{{ $backtest_id }} ↗</a>
            @else
                —
            @endif
            @if(!empty($trade->strategy_code_md5)) · md5 {{ substr($trade->strategy_code_md5, 0, 8) }}… @endif
        </span>
    </div>

    <div style="font-size:10.5px;color:var(--color-text-muted);margin-top:10px;padding-top:6px;border-top:1px solid var(--color-border-soft);">
        ⓘ Esta es la configuración vigente cuando se abrió la operación. Si la del Historial se edita después, esta operación no cambia.
    </div>
</div>
