@extends('layouts.app')
@section('title', 'Trading')
@section('header', 'Trading')

@section('content')
<style>button, a[href] { cursor: pointer; }</style>

{{-- Filtros + link cuentas --}}
<div class="flex items-center justify-between mb-3 flex-wrap gap-2">
    <a href="{{ route('trading.accounts') }}"
       class="text-[11px] px-3 py-1.5 rounded transition-colors"
       style="background:var(--color-surface-raised); color:var(--color-info); border:1px solid var(--color-border-soft);">
        ⚙ Gestionar cuentas
    </a>
</div>

<form method="GET" action="{{ route('trading.index') }}" id="filterForm">
    <div class="flex items-center gap-2 mb-4 flex-wrap">

        {{-- Mes --}}
        <select name="month" onchange="document.getElementById('filterForm').submit()"
                class="rounded-lg px-3 py-1.5 text-xs border focus:outline-none"
                style="background:var(--color-surface-raised); border-color:var(--color-border-strong); color:var(--color-text-primary);">
            @foreach ($availableMonths as $m)
                <option value="{{ $m['value'] }}" {{ $month->format('Y-m') === $m['value'] ? 'selected' : '' }}>
                    {{ $m['label'] }}
                </option>
            @endforeach
        </select>

        {{-- Estrategia (el inversionista no la ve: D-71) --}}
        @unless ($hideStrategy ?? false)
        <select name="strategy" onchange="document.getElementById('filterForm').submit()"
                class="rounded-lg px-3 py-1.5 text-xs border focus:outline-none"
                style="background:var(--color-surface-raised); border-color:var(--color-border-strong); color:var(--color-text-primary);">
            <option value="all" {{ $filterStrategy === 'all' ? 'selected' : '' }}>Todas las estrategias</option>
            @foreach ($filterOptions['strategies'] as $s)
                <option value="{{ $s }}" {{ $filterStrategy === $s ? 'selected' : '' }}>{{ $s }}</option>
            @endforeach
        </select>
        @endunless

        {{-- Símbolo --}}
        <select name="symbol" onchange="document.getElementById('filterForm').submit()"
                class="rounded-lg px-3 py-1.5 text-xs border focus:outline-none"
                style="background:var(--color-surface-raised); border-color:var(--color-border-strong); color:var(--color-text-primary);">
            <option value="all" {{ $filterSymbol === 'all' ? 'selected' : '' }}>Todos los símbolos</option>
            @foreach ($filterOptions['symbols'] as $sym)
                <option value="{{ $sym }}" {{ $filterSymbol === $sym ? 'selected' : '' }}>{{ $sym }}</option>
            @endforeach
        </select>

        {{-- Intervalo --}}
        @php $iLabels = ['60'=>'H1','120'=>'H2','240'=>'H4','D'=>'D1','1'=>'1m','5'=>'5m','15'=>'15m']; @endphp
        <select name="interval" onchange="document.getElementById('filterForm').submit()"
                class="rounded-lg px-3 py-1.5 text-xs border focus:outline-none"
                style="background:var(--color-surface-raised); border-color:var(--color-border-strong); color:var(--color-text-primary);">
            <option value="all" {{ $filterInterval === 'all' ? 'selected' : '' }}>Todos los intervalos</option>
            @foreach ($filterOptions['intervals'] as $iv)
                <option value="{{ $iv }}" {{ $filterInterval === $iv ? 'selected' : '' }}>{{ $iLabels[$iv] ?? $iv }}</option>
            @endforeach
        </select>

        {{-- Resultado --}}
        <select name="result" onchange="document.getElementById('filterForm').submit()"
                class="rounded-lg px-3 py-1.5 text-xs border focus:outline-none"
                style="background:var(--color-surface-raised); border-color:var(--color-border-strong); color:var(--color-text-primary);">
            <option value="all"  {{ $filterResult === 'all'  ? 'selected' : '' }}>Todos los resultados</option>
            <option value="win"  {{ $filterResult === 'win'  ? 'selected' : '' }}>Ganadoras</option>
            <option value="loss" {{ $filterResult === 'loss' ? 'selected' : '' }}>Perdedoras</option>
        </select>

        {{-- Cuenta --}}
        <select name="account" onchange="document.getElementById('filterForm').submit()"
                class="rounded-lg px-3 py-1.5 text-xs border focus:outline-none"
                style="background:var(--color-surface-raised); border-color:var(--color-border-strong); color:var(--color-text-primary);">
            <option value="all" {{ $filterAccount === 'all' ? 'selected' : '' }}>Todas las cuentas</option>
            @foreach ($filterOptions['accounts'] as $acc)
                <option value="{{ $acc->id }}" {{ $filterAccount == $acc->id ? 'selected' : '' }}>
                    {{ ucfirst($acc->broker) }} {{ strtoupper($acc->account_type) }} — {{ $acc->label }}
                </option>
            @endforeach
        </select>
    </div>
</form>

{{-- KPIs --}}
<div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-4">
    <div class="rounded-lg border p-3" style="background:var(--color-surface); border-color:var(--color-border-soft);">
        <p class="text-[11px] mb-1.5" style="color:var(--color-text-muted);">P&L neto del mes</p>
        <p class="font-mono text-xl font-medium" style="color: {{ $totalNetPnl >= 0 ? 'var(--color-profit)' : 'var(--color-loss)' }};">
            {{ $totalNetPnl >= 0 ? '+' : '' }}{{ number_format($totalNetPnl, 2) }} USDT
        </p>
    </div>
    <div class="rounded-lg border p-3" style="background:var(--color-surface); border-color:var(--color-border-soft);">
        <p class="text-[11px] mb-1.5" style="color:var(--color-text-muted);">Win rate</p>
        <p class="font-mono text-xl font-medium" style="color:var(--color-text-primary);">{{ $winRate }}%</p>
    </div>
    <div class="rounded-lg border p-3" style="background:var(--color-surface); border-color:var(--color-border-soft);">
        <p class="text-[11px] mb-1.5" style="color:var(--color-text-muted);">Profit factor</p>
        <p class="font-mono text-xl font-medium" style="color:var(--color-text-primary);">{{ $profitFactor ?? '—' }}</p>
    </div>
    <div class="rounded-lg border p-3" style="background:var(--color-surface); border-color:var(--color-border-soft);">
        <p class="text-[11px] mb-1.5" style="color:var(--color-text-muted);">Trades cerrados</p>
        <p class="font-mono text-xl font-medium" style="color:var(--color-text-primary);">
            {{ $totalClosed }} <span class="text-sm font-normal" style="color:var(--color-text-muted);">({{ $wins }}G / {{ $totalClosed - $wins }}P)</span>
        </p>
    </div>
</div>

{{-- Curva de equity --}}
@if (count($equityCurve) > 1)
<div class="rounded-lg border p-4 mb-4" style="background:var(--color-surface); border-color:var(--color-border-soft);">
    <p class="text-xs font-medium mb-3" style="color:var(--color-text-secondary);">Curva de equity (USDT)</p>
    <canvas id="equityChart" height="80"></canvas>
</div>
@endif

{{-- Guia de estados --}}
<div class="rounded-lg border mb-4" style="background:var(--color-surface); border-color:var(--color-border-soft);">
    <button type="button" onclick="toggleTradingGuide()"
            class="w-full flex items-center justify-between px-4 py-3 text-left"
            style="color:var(--color-text-secondary);">
        <span class="text-xs font-medium">📖 Guía de estados y columnas</span>
        <span id="tradingGuideChevron" class="text-[11px]" style="color:var(--color-text-muted);">▼ Mostrar</span>
    </button>
    <div id="tradingGuideContent" class="hidden px-4 pb-4">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 text-[11px]" style="color:var(--color-text-muted);">
            <div class="space-y-2">
                <p class="text-[10px] font-medium uppercase tracking-wide" style="color:var(--color-info);">Estados de operación</p>
                <div><span class="inline-block w-2 h-2 rounded-full mr-1" style="background:#EF9F27;"></span><span class="font-medium" style="color:var(--color-text-primary);">pending_open</span> — Orden enviada a Bybit, esperando confirmación de ejecución.</div>
                <div><span class="inline-block w-2 h-2 rounded-full mr-1" style="background:#1D9E75;"></span><span class="font-medium" style="color:var(--color-text-primary);">open</span> — Posición confirmada y activa en Bybit. El monitor la vigila cada 5 min.</div>
                <div><span class="inline-block w-2 h-2 rounded-full mr-1" style="background:#6B7280;"></span><span class="font-medium" style="color:var(--color-text-primary);">closed</span> — Cerrada correctamente. PnL, comisión y balance calculados.</div>
                <div><span class="inline-block w-2 h-2 rounded-full mr-1" style="background:#8B5CF6;"></span><span class="font-medium" style="color:var(--color-text-primary);">orphaned</span> — No confirmada en 38s. El reconciliador la adopta si existe en Bybit.</div>
                <div><span class="inline-block w-2 h-2 rounded-full mr-1" style="background:#E24B4A;"></span><span class="font-medium" style="color:var(--color-text-primary);">failed</span> — No se pudo abrir. Señal expiró o Bybit rechazó la orden.</div>
                <div><span class="inline-block w-2 h-2 rounded-full mr-1" style="background:#374151;"></span><span class="font-medium" style="color:var(--color-text-primary);">error</span> — Error técnico durante la apertura.</div>
            </div>
            <div class="space-y-2">
                <p class="text-[10px] font-medium uppercase tracking-wide" style="color:var(--color-info);">Columnas — Posiciones abiertas</p>
                <div><span class="font-medium" style="color:var(--color-text-primary);">Precio actual</span> — Precio en tiempo real del mercado. ▲ verde = precio a favor · ▼ rojo = en contra.</div>
                <div><span class="font-medium" style="color:var(--color-text-primary);">SL</span> — Stop Loss: precio al que Bybit cierra automáticamente para limitar la pérdida.</div>
                <div><span class="font-medium" style="color:var(--color-text-primary);">TP</span> — Take Profit: precio al que Bybit cierra automáticamente para capturar la ganancia.</div>
                <div><span class="font-medium" style="color:var(--color-text-primary);">P&L flotante</span> — Ganancia/pérdida no realizada en % sobre el capital. Se actualiza cada 20s.</div>
                <div><span class="font-medium" style="color:var(--color-text-primary);">Estado</span> — Badge de color indicando el estado actual de la operación.</div>
            </div>
            <div class="space-y-2">
                <p class="text-[10px] font-medium uppercase tracking-wide" style="color:var(--color-info);">Columnas — Historial</p>
                @unless ($hideStrategy ?? false){{-- p213: el inversionista ya lo lee en palabras (TradeText::exit) --}}
                <div><span class="font-medium" style="color:var(--color-text-primary);">Razón de cierre</span> — <b class="font-medium" style="color:var(--color-text-primary);">stop loss</b>: tocó el stop original ·
                    <b class="font-medium" style="color:var(--color-text-primary);">break even</b>: el stop ya estaba en la entrada (se pierden solo comisiones) ·
                    <b class="font-medium" style="color:var(--color-text-primary);">trailing stop</b>: el stop que fue siguiendo la ganancia ·
                    <b class="font-medium" style="color:var(--color-text-primary);">take profit 1</b>: llegó al objetivo ·
                    <b class="font-medium" style="color:var(--color-text-primary);">time exit</b> / <b class="font-medium" style="color:var(--color-text-primary);">time exit profit</b>: tiempo máximo ·
                    <b class="font-medium" style="color:var(--color-text-primary);">opposite signal</b>: señal contraria ·
                    <b class="font-medium" style="color:var(--color-text-primary);">volatility protection</b>: volatilidad excesiva ·
                    <b class="font-medium" style="color:var(--color-text-primary);">circuit breaker max loss</b>: pérdida máxima ·
                    <b class="font-medium" style="color:var(--color-text-primary);">liquidation risk</b>: riesgo de liquidación ·
                    <b class="font-medium" style="color:var(--color-text-primary);">manual close</b>: la cerraste tú con «Cerrar» ·
                    <b class="font-medium" style="color:var(--color-text-primary);">closed other</b>: Bybit no dijo el motivo.</div>
                @endunless
                <div><span class="font-medium" style="color:var(--color-text-primary);">Comisión</span> — Costo de la operación (taker fee Bybit ~0.055%).</div>
                <div><span class="font-medium" style="color:var(--color-text-primary);">P&L neto</span> — Ganancia/pérdida real en USDT después de comisiones.</div>
                <div><span class="font-medium" style="color:var(--color-text-primary);">Bal. antes/después</span> — Balance de la cuenta antes y después de la operación.</div>
                <div><span class="font-medium" style="color:var(--color-text-primary);">DEMO/REAL</span> — Indica si la cuenta es de Demo Trading de Bybit (precios reales, dinero ficticio) o real.</div>
            </div>
        </div>
    </div>
</div>

@include('trading.partials._no_entry_notice')

{{-- Posiciones abiertas --}}
@if ($openTrades->isNotEmpty())
<div class="rounded-lg border mb-4" style="background:var(--color-surface); border-color:var(--color-border-soft);">
    <div class="px-4 py-3 border-b flex items-center justify-between" style="border-color:var(--color-border-soft); flex-wrap:wrap; gap:6px 14px;">
        <h3 class="text-xs font-medium" style="color:var(--color-text-secondary);">
            Posiciones abiertas ({{ $openTrades->count() }})
        </h3>
        @include('trading.partials._size_light_now')
        <span class="text-[10px]" style="color:var(--color-text-muted);">Precio actualizado cada 20s</span>
    </div>
    @include('trading.partials._size_light_legend')
    <div class="overflow-x-auto">
        <table class="w-full font-mono text-[11px]" style="color:var(--color-text-muted);">
            <thead>
                <tr class="border-b" style="border-color:var(--color-border-soft);">
                    @unless ($hideStrategy ?? false)<th class="py-2 px-3 text-left font-normal">Estrategia</th>@endunless
                    <th class="py-2 px-3 text-left font-normal">Símbolo</th>
                    <th class="py-2 px-3 text-left font-normal">Int.</th>
                    <th class="py-2 px-3 text-left font-normal">Dir.</th>
                    <th class="py-2 px-3 text-left font-normal">Entrada</th>
                    <th class="py-2 px-3 text-left font-normal">Precio actual</th>
                    <th class="py-2 px-3 text-left font-normal">SL</th>
                    <th class="py-2 px-3 text-left font-normal">TP</th>
                    <th class="py-2 px-3 text-left font-normal">P&L flotante</th>
                    <th class="py-2 px-3 text-left font-normal">Hora entrada</th>
                    <th class="py-2 px-3 text-left font-normal">Estado</th>
                    <th class="py-2 px-3 text-left font-normal">Cuenta</th>
                    <th class="py-2 px-3 text-right font-normal">Acción</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($openTrades as $trade)
                    @php $lbs = ['60'=>'H1','120'=>'H2','240'=>'H4','D'=>'D1','1'=>'1m','5'=>'5m','15'=>'15m']; @endphp
                    <tr class="border-b" style="border-color:var(--color-border-soft);">
                        @unless ($hideStrategy ?? false)<td class="py-2 px-3" style="color:var(--color-text-primary);">{{ trim(explode('—', $trade->strategy)[0]) }} @include('trades._config_button', ['id' => $trade->id, 'module' => 'real'])</td>@endunless
                        <td class="py-2 px-3" style="white-space:nowrap;">{{ $trade->symbol }} @include('trades._chart_button', ['id' => $trade->id, 'module' => 'real']) @include('trading.partials._size_light_tag')</td>
                        <td class="py-2 px-3">{{ $lbs[$trade->interval] ?? $trade->interval }}</td>
                        <td class="py-2 px-3">
                            <span style="color: {{ $trade->side === 'long' ? 'var(--color-profit)' : 'var(--color-loss)' }};">
                                {{ strtoupper($trade->side) }}
                            </span>
                        </td>
                        <td class="py-2 px-3">{{ \App\Support\TradeText::price($trade->entry_price) }}</td>
                        <td class="py-2 px-3 font-mono" id="price_{{ $trade->id }}"
                            data-entry="{{ $trade->entry_price }}"
                            data-side="{{ $trade->side }}"
                            style="color:var(--color-text-muted);">
                            {{ $trade->current_price ? \App\Support\TradeText::price($trade->current_price) : '—' }}
                        </td>
                        <td class="py-2 px-3" style="color:var(--color-loss);">{{ \App\Support\TradeText::price($trade->sl) }}</td>
                        <td class="py-2 px-3" style="color:var(--color-profit);">{{ \App\Support\TradeText::price($trade->tp) }}</td>
                        <td class="py-2 px-3" id="pnl_{{ $trade->id }}"
                            style="color: {{ ($trade->floating_pnl_pct ?? 0) >= 0 ? 'var(--color-profit)' : 'var(--color-loss)' }};">
                            {{ $trade->floating_pnl_pct !== null ? ($trade->floating_pnl_pct >= 0 ? '+' : '') . number_format($trade->floating_pnl_pct, 3) . '%' : '—' }}
                        </td>
                        <td class="py-2 px-3">
                            {{ \Carbon\Carbon::parse($trade->entry_time)->timezone('America/Bogota')->format('d/m H:i') }}
                        </td>
                        <td class="py-2 px-3">
                            @php
                                $statusColors = [
                                    'pending_open'  => ['bg'=>'#3A2E0E','color'=>'#EF9F27'],
                                    'open'          => ['bg'=>'#16331F','color'=>'#1D9E75'],
                                    'orphaned'      => ['bg'=>'#2D1B69','color'=>'#8B5CF6'],
                                    'pending_close' => ['bg'=>'#1A2B3C','color'=>'var(--color-info)'],
                                    'failed'        => ['bg'=>'#3A1A1C','color'=>'#E24B4A'],
                                    'error'         => ['bg'=>'#1F2937','color'=>'#374151'],
                                ];
                                $sc = $statusColors[$trade->status] ?? ['bg'=>'#1F2937','color'=>'#374151'];
                            @endphp
                            <span class="text-[10px] px-1.5 py-0.5 rounded font-medium"
                                  style="background:{{ $sc['bg'] }}; color:{{ $sc['color'] }};">
                                {{ str_replace('_', ' ', $trade->status) }}
                            </span>
                        </td>
                        <td class="py-2 px-3">
                            @php
                                $acct = $filterOptions['accounts']->firstWhere('id', $trade->broker_account_id);
                            @endphp
                            <span class="text-[10px] px-1.5 py-0.5 rounded font-medium"
                                  style="background: {{ ($acct?->account_type ?? '') === 'demo' ? '#3A2E0E' : '#16331F' }};
                                         color: {{ ($acct?->account_type ?? '') === 'demo' ? 'var(--color-neutral)' : 'var(--color-profit)' }};">
                                {{ strtoupper($acct?->account_type ?? 'real') }}
                            </span>
                            <span class="text-[10px] ml-1" style="color:var(--color-text-muted);">{{ ucfirst($trade->broker ?? 'bybit') }}</span>
                        </td>
                        {{-- p160 (D-95): cierre manual de TODA la posición; solo en 'open' (en los demás estados ya hay algo en curso) --}}
                        <td class="py-2 px-3 text-right">
                            @if ($trade->status === 'open')
                                <button type="button" class="text-[11px] px-2.5 py-1 rounded border"
                                        style="background:#3A1A1C; color:var(--color-loss); border-color:#5A2226; cursor:pointer;"
                                        data-close-trade="{{ $trade->id }}"
                                        data-symbol="{{ $trade->symbol }}" data-side="{{ $trade->side }}" data-size="{{ $trade->size }}"
                                        data-entry="{{ $trade->entry_price }}" data-interval="{{ $lbs[$trade->interval] ?? $trade->interval }}"
                                        data-account="{{ strtoupper($acct?->account_type ?? 'real') }}"
                                        @unless ($hideStrategy ?? false) data-strategy="{{ trim(explode('—', $trade->strategy)[0]) }}" @endunless>Cerrar</button>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@elseif (($sizeLights ?? []) !== [])
{{-- p195 (D-120): sin posiciones abiertas también se ve con qué semáforo abre la próxima --}}
<div class="rounded-lg border mb-4 px-4 py-3" style="background:var(--color-surface); border-color:var(--color-border-soft); display:flex; flex-wrap:wrap; align-items:center; gap:6px 14px;">
    <span class="text-xs font-medium" style="color:var(--color-text-secondary);">Sin posiciones abiertas</span>
    @include('trading.partials._size_light_now')
    @include('trading.partials._size_light_legend', ['flat' => true])
</div>
@endif

{{-- Historial --}}
<div class="rounded-lg border" style="background:var(--color-surface); border-color:var(--color-border-soft);">
    <div class="px-4 py-3 border-b" style="border-color:var(--color-border-soft);">
        <h3 class="text-xs font-medium" style="color:var(--color-text-secondary);">
            Historial de operaciones — {{ ucfirst(now()->translatedFormat('F Y')) }}
            @if ($filterStrategy !== 'all' || 'all' !== 'all' || 'all' !== 'all' || 'all' !== 'all' || 'all' !== 'all')
                <span class="text-[10px] ml-2" style="color:var(--color-info);">(filtrado)</span>
            @endif
        </h3>
    </div>

    @if ($closedTrades->isEmpty())
        <div class="p-6 text-center">
            <p class="text-sm" style="color:var(--color-text-muted);">Sin operaciones cerradas en este período.</p>
        </div>
    @else
        <div class="overflow-x-auto">
            <table class="w-full font-mono text-[11px]" style="color:var(--color-text-muted);">
                <thead>
                    <tr class="border-b" style="border-color:var(--color-border-soft); background:var(--color-surface-raised);">
                        @unless ($hideStrategy ?? false)<th class="py-2 px-3 text-left font-normal">Estrategia</th>@endunless
                        <th class="py-2 px-3 text-left font-normal">Símbolo</th>
                        <th class="py-2 px-3 text-left font-normal">Int.</th>
                        <th class="py-2 px-3 text-left font-normal">Dir.</th>
                        <th class="py-2 px-3 text-left font-normal">Entrada</th>
                        <th class="py-2 px-3 text-left font-normal">Salida</th>
                        <th class="py-2 px-3 text-left font-normal">Estado</th>
                        <th class="py-2 px-3 text-left font-normal">Razón</th>
                        <th class="py-2 px-3 text-left font-normal">Comisión</th>
                        <th class="py-2 px-3 text-left font-normal">P&L neto</th>
                        <th class="py-2 px-3 text-left font-normal">Bal. antes</th>
                        <th class="py-2 px-3 text-left font-normal">Bal. después</th>
                        <th class="py-2 px-3 text-left font-normal">Duración</th>
                        <th class="py-2 px-3 text-left font-normal">Cuenta</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($closedTrades as $trade)
                        @php $lbs = ['60'=>'H1','120'=>'H2','240'=>'H4','D'=>'D1','1'=>'1m','5'=>'5m','15'=>'15m']; @endphp
                        <tr class="border-b" style="border-color:var(--color-border-soft);">
                            @unless ($hideStrategy ?? false)<td class="py-2 px-3" style="color:var(--color-text-primary);">{{ trim(explode('—', $trade->strategy)[0]) }} @include('trades._config_button', ['id' => $trade->id, 'module' => 'real'])</td>@endunless
                            <td class="py-2 px-3" style="white-space:nowrap;">{{ $trade->symbol }} @include('trades._chart_button', ['id' => $trade->id, 'module' => 'real']) @include('trading.partials._size_light_tag')</td>
                            <td class="py-2 px-3">{{ $lbs[$trade->interval] ?? ($trade->interval ?? '—') }}</td>
                            <td class="py-2 px-3">
                                <span style="color: {{ $trade->side === 'long' ? 'var(--color-profit)' : 'var(--color-loss)' }};">
                                    {{ strtoupper($trade->side) }}
                                </span>
                            </td>
                            <td class="py-2 px-3">
                                {{ \App\Support\TradeText::price($trade->entry_price) }}<br>
                                <span style="color:var(--color-text-muted);">
                                    {{ \Carbon\Carbon::parse($trade->entry_time)->timezone('America/Bogota')->format('d/m H:i') }}
                                </span>
                            </td>
                            <td class="py-2 px-3">
                                {{ \App\Support\TradeText::price($trade->exit_price) }}<br>
                                <span style="color:var(--color-text-muted);">
                                    {{ $trade->exit_time ? \Carbon\Carbon::parse($trade->exit_time)->timezone('America/Bogota')->format('d/m H:i') : '—' }}
                                </span>
                            </td>
                            <td class="py-2 px-3">
                                @php
                                    $histStatusColors = [
                                        'closed'   => ['bg'=>'#1F2937','color'=>'#6B7280'],
                                        'failed'   => ['bg'=>'#3A1A1C','color'=>'#E24B4A'],
                                        'error'    => ['bg'=>'#1F2937','color'=>'#374151'],
                                        'orphaned' => ['bg'=>'#2D1B69','color'=>'#8B5CF6'],
                                        'ignored'  => ['bg'=>'#1F2937','color'=>'#374151'],
                                    ];
                                    $hsc = $histStatusColors[$trade->status ?? 'closed'] ?? ['bg'=>'#1F2937','color'=>'#6B7280'];
                                @endphp
                                <span class="text-[10px] px-1.5 py-0.5 rounded font-medium"
                                      style="background:{{ $hsc['bg'] }}; color:{{ $hsc['color'] }};">
                                    {{ str_replace('_', ' ', $trade->status ?? 'closed') }}
                                </span>
                            </td>
                            <td class="py-2 px-3">{{ ($hideStrategy ?? false) ? \App\Support\TradeText::exit($trade->exit_reason) : str_replace('_', ' ', $trade->exit_reason ?? '—') }}</td>
                            <td class="py-2 px-3">{{ $trade->commission ? number_format($trade->commission, 4) : '—' }}</td>
                            <td class="py-2 px-3 font-medium"
                                style="color: {{ ($trade->net_pnl ?? $trade->pnl) >= 0 ? 'var(--color-profit)' : 'var(--color-loss)' }};">
                                {{ ($trade->net_pnl ?? $trade->pnl) >= 0 ? '+' : '' }}{{ number_format($trade->net_pnl ?? $trade->pnl, 2) }} USDT
                                <br><span class="text-[10px]">{{ $trade->pnl_pct >= 0 ? '+' : '' }}{{ $trade->pnl_pct }}%</span>
                            </td>
                            <td class="py-2 px-3">{{ $trade->balance_before ? number_format($trade->balance_before, 2) : '—' }}</td>
                            <td class="py-2 px-3">{{ $trade->balance_after ? number_format($trade->balance_after, 2) : '—' }}</td>
                            <td class="py-2 px-3">
                                @if ($trade->exit_time && $trade->entry_time)
                                    @php
                                        $mins = \Carbon\Carbon::parse($trade->entry_time)->diffInMinutes(\Carbon\Carbon::parse($trade->exit_time));
                                        $h = intdiv($mins, 60);
                                        $m = $mins % 60;
                                    @endphp
                                    {{ $h > 0 ? $h . 'h ' : '' }}{{ $m }}m
                                @else
                                    —
                                @endif
                            </td>
                            <td class="py-2 px-3">
                                @php
                                    $acct2 = $filterOptions['accounts']->firstWhere('id', $trade->broker_account_id);
                                @endphp
                                <span class="text-[10px] px-1.5 py-0.5 rounded font-medium"
                                      style="background: {{ ($acct2?->account_type ?? '') === 'demo' ? '#3A2E0E' : '#16331F' }};
                                             color: {{ ($acct2?->account_type ?? '') === 'demo' ? 'var(--color-neutral)' : 'var(--color-profit)' }};">
                                    {{ strtoupper($acct2?->account_type ?? 'real') }}
                                </span>
                                <span class="text-[10px] ml-1" style="color:var(--color-text-muted);">{{ ucfirst($trade->broker ?? 'bybit') }}</span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

@endsection

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
const equityData = {!! json_encode($equityCurve) !!};
const totalNetPnl = {{ $totalNetPnl }};

// Curva de equity
@if (count($equityCurve) > 1)
const ctx = document.getElementById('equityChart').getContext('2d');
const color = equityData[equityData.length - 1] >= 0 ? 'rgba(61,214,140,1)' : 'rgba(242,84,91,1)';
const colorAlpha = equityData[equityData.length - 1] >= 0 ? 'rgba(61,214,140,0.1)' : 'rgba(242,84,91,0.1)';
new Chart(ctx, {
    type: 'line',
    data: {
        labels: equityData.map((_, i) => i),
        datasets: [{
            data: equityData,
            borderColor: color,
            backgroundColor: colorAlpha,
            borderWidth: 1.5,
            pointRadius: 0,
            fill: true,
            tension: 0.3,
        }]
    },
    options: {
        responsive: true,
        plugins: { legend: { display: false } },
        scales: {
            x: { display: false },
            y: {
                grid: { color: 'rgba(255,255,255,0.05)' },
                ticks: { color: '#6B7280', font: { size: 10 }, callback: v => v + ' USDT' }
            }
        }
    }
});
@endif

// Precio en tiempo real (cada 30s)
function toggleTradingGuide() {
    const content = document.getElementById('tradingGuideContent');
    const chevron = document.getElementById('tradingGuideChevron');
    const isHidden = content.classList.contains('hidden');
    content.classList.toggle('hidden', !isHidden);
    chevron.textContent = isHidden ? '▲ Ocultar' : '▼ Mostrar';
    localStorage.setItem('tradingGuideOpen', isHidden ? '1' : '0');
}

document.addEventListener('DOMContentLoaded', () => {
    if (localStorage.getItem('tradingGuideOpen') === '1') {
        document.getElementById('tradingGuideContent')?.classList.remove('hidden');
        const chevron = document.getElementById('tradingGuideChevron');
        if (chevron) chevron.textContent = '▲ Ocultar';
    }
});

</script>
<script>   {{-- aparte: si la gráfica de la curva no carga, los precios sí --}}
async function refreshLivePrices() {
    try {
        const res = await fetch('{{ route("trading.live-prices") }}', {
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
        });
        const data = await res.json();

        data.forEach(trade => {
            const priceEl = document.getElementById('price_' + trade.id);
            const pnlEl   = document.getElementById('pnl_' + trade.id);

            if (priceEl && trade.current_price) {
                const current = parseFloat(trade.current_price);
                const entry   = parseFloat(priceEl.dataset.entry);
                const side    = priceEl.dataset.side;
                const up      = current >= entry;
                const isGood  = side === 'long' ? up : !up;
                const arrow   = up ? '▲ ' : '▼ ';
                priceEl.textContent = arrow + current.toLocaleString('es-CO', {
                    minimumFractionDigits: pxDecimals(current), maximumFractionDigits: pxDecimals(current)
                });
                priceEl.style.color = isGood ? 'var(--color-profit)' : 'var(--color-loss)';
            }
            if (pnlEl && trade.floating_pnl_pct !== null) {
                const pct = parseFloat(trade.floating_pnl_pct);
                pnlEl.textContent = (pct >= 0 ? '+' : '') + pct.toFixed(3) + '%';
                pnlEl.style.color = pct >= 0 ? 'var(--color-profit)' : 'var(--color-loss)';
            }
        });
    } catch (e) {
        console.warn('Error actualizando precios:', e);
    }
}

@if ($openTrades->isNotEmpty())
uiEvery(refreshLivePrices, 20000);   // p204: se detiene con la pestaña oculta
@endif

// p160 (D-95): cierre manual. Confirmación → el motor toma el turno de la cuenta y cierra → se consulta el estado.
const CLOSE_URL  = @json(route('trading.trades.close', '__ID__'));
const STATUS_URL = @json(route('trading.trades.close-status', '__ID__'));
@include('trades._config_modal_js')
@include('trades._chart_js')
const SWAL_BASE  = { background: '#11161F', color: '#E5E9F0', confirmButtonColor: '#4D8FE8', cancelButtonColor: '#232B38' };
const escHtml = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
async function closeTradeFlow(btn) {
    const d = btn.dataset, id = d.closeTrade;
    const priceTxt = (document.getElementById('price_' + id)?.textContent || '—').replace(/[▲▼]\s*/, '').trim();
    const pnlEl = document.getElementById('pnl_' + id);
    const ok = await Swal.fire({ ...SWAL_BASE, icon: 'warning', confirmButtonColor: '#F2545B', focusCancel: true,
        title: `¿Cerrar ${escHtml(d.symbol)} ${escHtml(d.side.toUpperCase())}?`,
        html: `<div style="text-align:left;font-size:13px;line-height:1.7">${d.strategy ? escHtml(d.strategy) + ' · ' : ''}${escHtml(d.interval)} · cuenta ${escHtml(d.account)}<br>`
            + `Tamaño: <b>${escHtml(d.size)}</b> · Entrada ${escHtml(d.entry)}<br>Precio actual: <b>${escHtml(priceTxt)}</b>`
            + (pnlEl ? ` · P&amp;L flotante <b style="color:${pnlEl.style.color}">${escHtml(pnlEl.textContent.trim())}</b>` : '')
            + `<br><br>Se cierra <b>toda</b> la posición en Bybit a precio de mercado. El resultado final es el que liquide Bybit (puede variar un poco del precio actual).</div>`,
        showCancelButton: true, confirmButtonText: 'Sí, cerrar', cancelButtonText: 'Cancelar' });
    if (!ok.isConfirmed) return;
    btn.disabled = true;
    Swal.fire({ ...SWAL_BASE, title: 'Cerrando en Bybit…', html: 'Enviando la orden y esperando la confirmación (hasta 1 minuto). No cierres esta página.',
        allowOutsideClick: false, didOpen: () => Swal.showLoading() });
    let res, body = {};
    try {
        res = await fetch(CLOSE_URL.replace('__ID__', id), { method: 'POST',
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'X-Requested-With': 'XMLHttpRequest' } });
        try { body = await res.json(); } catch (e) { /* sin cuerpo JSON */ }
    } catch (e) { res = null; }
    if (!res || res.status !== 202) {
        btn.disabled = false;
        return Swal.fire({ ...SWAL_BASE, icon: 'error', title: 'No se envió el cierre',
            html: escHtml(body.message || 'No hubo respuesta del servidor.') + '<br>La operación <b>sigue abierta</b>.' });
    }
    const t0 = Date.now();
    while (Date.now() - t0 < 90000) {
        await new Promise(r => setTimeout(r, 3000));
        let st = {};
        try { st = await (await fetch(STATUS_URL.replace('__ID__', id), { headers: { 'Accept': 'application/json' } })).json(); } catch (e) { continue; }
        if (st.state === 'closed') {
            const net = Number(st.net_pnl || 0);
            await Swal.fire({ ...SWAL_BASE, icon: 'success', title: `${escHtml(d.symbol)} cerrada`,
                html: `Salida <b>${st.exit_price ?? '—'}</b> · resultado neto <b style="color:${net >= 0 ? '#3DD68C' : '#F2545B'}">${net >= 0 ? '+' : ''}${net.toFixed(2)} USDT</b> (con comisiones de Bybit)<br>Motivo: ${escHtml(String(st.exit_reason || '').replace(/_/g, ' '))}.` });
            return location.reload();
        }
        if (st.state === 'rejected') {
            await Swal.fire({ ...SWAL_BASE, icon: 'error', title: 'Bybit no cerró la posición',
                html: `Motivo: <code>${escHtml(st.message)}</code><br>La operación <b>sigue abierta</b> y el bot la sigue gestionando (SL, TP, trailing).` });
            return location.reload();
        }
        if (st.state === 'unconfirmed' || st.state === 'other') break;
    }
    await Swal.fire({ ...SWAL_BASE, icon: 'info', title: 'Cierre enviado, sin confirmar',
        html: 'Bybit no confirmó todavía. La operación queda en «pending close» y el bot lo resuelve solo en el próximo minuto: si la posición sigue viva, vuelve a «open»; si ya cerró, se liquida con los números de Bybit. <b>No hace falta volver a pulsar Cerrar.</b>' });
    location.reload();
}
document.addEventListener('click', e => { const b = e.target.closest('[data-close-trade]'); if (b && !b.disabled) closeTradeFlow(b); });
</script>
@endpush
