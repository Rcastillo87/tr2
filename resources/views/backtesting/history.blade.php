@extends('layouts.app')
@section('title', 'Historial de Backtests')
@section('header', 'Historial de backtests')

@section('content')
@include('param-search._styles')
@include('param-search._helpers')
@php
    // Una sola vista para todas las estrategias (p55). Datos: App\Services\SavedBacktests.
    // p155 (dueño 09-dic): diseño, orden, banderas y etiquetas de «Resultados de búsqueda»; cada backtest en dos líneas:
    // arriba los números, abajo la configuración y las etiquetas. Mismas funciones que antes (Paper, prioridad en Real,
    // probar de nuevo, eliminar, filtros, enlace a la búsqueda de origen, #bt-ID desde Estrategias).
    $sel = 'rounded-lg px-3 py-1.5 text-xs border focus:outline-none';
    $selStyle = 'background:var(--color-surface-raised); border-color:var(--color-border-strong); color:var(--color-text-primary);';
    $pill = [
        'active'  => ['#16331F', 'var(--color-profit)', '#1E4A2E'],
        'stopped' => ['#2A2213', '#E8C77A', '#4A3D1A'],
        'none'    => ['var(--color-surface-raised)', 'var(--color-text-muted)', 'var(--color-border-strong)'],
    ];
    $fmtTpm = function (array $tpm): string {
        if (count($tpm) <= 1) {
            $v = reset($tpm);
            return ($v === null || $v === false) ? 'N/D' : number_format($v, 2);
        }
        return collect($tpm)->map(fn ($v, $s) => str_replace('USDT', '', $s) . ' ' . ($v === null ? 'N/D' : number_format($v, 2)))->implode(' · ');
    };
    $pct = fn ($v, int $d = 1) => $v === null ? '—' : (($v > 0 ? '+' : '') . number_format($v, $d) . '%');
    $cls = fn ($v) => $v === null ? '' : ($v > 0 ? 'sb-pos' : ($v < 0 ? 'sb-neg' : ''));
    $short = fn (array $syms) => implode(', ', array_map(fn ($x) => str_replace('USDT', '', $x), $syms));
    $ivl = ['15' => '15m', '60' => '1h', '120' => '2h', '240' => '4h', 'D' => '1D'];
    $ageColor = ['fresh' => 'var(--color-profit)', 'aging' => '#F59E0B', 'stale' => 'var(--color-loss)'];
    $ageTxt = ['fresh' => 'menos de 1 mes', 'aging' => 'de 1 a 3 meses', 'stale' => 'más de 3 meses'];
    $filtered = collect($filters)->except(['labels', 'loss'])->filter(fn ($v) => $v !== null)->isNotEmpty() || $filters['labels'] || $filters['loss'];
    // Etiquetas: enlaces que agregan o quitan una (se conservan los demás filtros; vuelve a la página 1)
    $labelUrl = function (?string $key, bool $loss = false) use ($filters) {
        $q = request()->except(['page', 'labels', 'loss']);
        $labels = $filters['labels'];
        $onlyLoss = $filters['loss'];
        if ($key !== null) {
            $labels = in_array($key, $labels, true) ? array_values(array_diff($labels, [$key])) : array_merge($labels, [$key]);
        }
        if ($loss) {
            $onlyLoss = ! $onlyLoss;
        }
        if ($labels) { $q['labels'] = $labels; }
        if ($onlyLoss) { $q['loss'] = '1'; }
        return url()->current() . ($q ? '?' . http_build_query($q) : '');
    };
@endphp
<style>
    button, a[href] { cursor: pointer; }
    .hb-row { background: var(--color-surface); border: 1px solid var(--color-border-soft); border-left-width: 3px; border-radius: 0 10px 10px 0;
              margin-bottom: 8px; overflow: hidden; scroll-margin-top: 80px; }
    .hb-row:target { border-color: var(--color-info) !important; box-shadow: 0 0 0 3px rgba(77, 143, 232, .18); }
    .hb-row.fresh { border-left-color: var(--color-profit); } .hb-row.aging { border-left-color: #F59E0B; } .hb-row.stale { border-left-color: var(--color-loss); }
    .hb-grid { display: grid; grid-template-columns: minmax(0, 2.1fr) minmax(0, 1fr) minmax(0, 1.6fr) minmax(0, 1.3fr) minmax(0, 1.4fr) minmax(0, 1.2fr);
               gap: 12px; padding: 10px 14px; align-items: start; }
    .hb-head { padding: 0 14px 6px 17px; font-size: 11px; color: var(--color-text-muted); }
    .hb-bot { display: flex; flex-wrap: wrap; gap: 4px 6px; align-items: center; padding: 7px 14px; background: var(--color-base);
              border-top: 1px solid var(--color-border-soft); }
    .hb-kv { display: grid; grid-template-columns: auto auto; gap: 1px 10px; font-size: 11px; }
    .hb-kv span:nth-child(odd) { color: var(--color-text-muted); } .hb-kv span:nth-child(even) { text-align: right; font-family: ui-monospace, monospace; }
    .hb-bar { display: grid; grid-template-columns: 64px 1fr 52px; align-items: center; gap: 6px; font-size: 11px; }
    .hb-bar i { display: block; height: 6px; border-radius: 3px; min-width: 2px; }
    .hb-dot { display: inline-block; width: 8px; height: 8px; border-radius: 50%; margin-right: 4px; }
    .hb-lab { font-size: 11px; border: 1px solid var(--color-border-strong); border-radius: 999px; padding: 2px 8px; color: var(--color-text-secondary);
              background: var(--color-surface); white-space: nowrap; text-decoration: none; }
    .hb-lab.on { border-color: var(--color-info); background: rgba(77, 143, 232, .15); color: #BFD6F6; }
    .hb-lab.warn { color: #F87171; border-color: #7F1D1D; }
    .hb-btn { font-size: 11px; padding: 4px 9px; border-radius: 6px; border: 1px solid; white-space: nowrap; display: inline-block; }
    @media (max-width: 1100px) { .hb-grid { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); } .hb-head { display: none !important; } }
</style>

<div class="flex flex-wrap justify-between items-end gap-3 mb-3">
    <div>
        <h2 style="margin:0;font-size:18px;font-weight:600;color:var(--color-text-primary)">Historial de backtests</h2>
        <p class="sb-muted" style="margin:3px 0 0;font-size:12px">Los backtests guardados. Implementa en Paper el que quieras operar.</p>
    </div>
    <div class="flex gap-2">
        <a href="{{ route('strategies.index') }}" class="sb-btn gray">← Volver a Estrategias</a>
        <a href="{{ route('backtesting.run') }}{{ $filters['strategy'] ? '?strategy_id=' . $filters['strategy'] : '' }}" class="sb-btn" style="background:#3b82f6;">+ Nuevo Backtest</a>
    </div>
</div>

@if (session('status'))
    <div class="rounded-lg border p-3 mb-3 text-sm" style="background:#16331F; border-color:#1E4A2E; color:var(--color-profit);">{{ session('status') }}</div>
@endif

<form method="GET" action="{{ url()->current() }}" class="flex items-end gap-2 flex-wrap mb-2">
    @foreach($filters['labels'] as $lab)<input type="hidden" name="labels[]" value="{{ $lab }}">@endforeach
    @if($filters['loss'])<input type="hidden" name="loss" value="1">@endif
    <label class="flex flex-col gap-1 text-[10px]" style="color:var(--color-text-muted);">Estrategia
        <select name="strategy" class="{{ $sel }}" style="{{ $selStyle }}" onchange="this.form.submit()">
            <option value="">Todas</option>
            @foreach($strategies as $s)
                <option value="{{ $s->id }}" @selected($filters['strategy'] === $s->id)>{{ $s->name }}</option>
            @endforeach
        </select>
    </label>
    <label class="flex flex-col gap-1 text-[10px]" style="color:var(--color-text-muted);">Moneda
        <select name="symbol" class="{{ $sel }}" style="{{ $selStyle }}" onchange="this.form.submit()">
            <option value="">Todas</option>
            @foreach($symbols as $sym)
                <option value="{{ $sym }}" @selected($filters['symbol'] === $sym)>{{ $sym }}</option>
            @endforeach
        </select>
    </label>
    <label class="flex flex-col gap-1 text-[10px]" style="color:var(--color-text-muted);">Temporalidad
        <select name="interval" class="{{ $sel }}" style="{{ $selStyle }}" onchange="this.form.submit()">
            <option value="">Todas</option>
            @foreach($intervals as $iv)
                <option value="{{ $iv }}" @selected($filters['interval'] === $iv)>{{ $ivl[$iv] ?? $iv }}</option>
            @endforeach
        </select>
    </label>
    <label class="flex flex-col gap-1 text-[10px]" style="color:var(--color-text-muted);">Estado en Paper
        <select name="paper" class="{{ $sel }}" style="{{ $selStyle }}" onchange="this.form.submit()">
            <option value="">Todos</option>
            @foreach(\App\Services\SavedBacktests::PAPER as $k => $label)
                <option value="{{ $k }}" @selected($filters['paper'] === $k)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <label class="flex flex-col gap-1 text-[10px]" style="color:var(--color-text-muted);">Origen
        <select name="origin" class="{{ $sel }}" style="{{ $selStyle }}" onchange="this.form.submit()">
            <option value="">Todos</option>
            @foreach(\App\Services\SavedBacktests::ORIGINS as $k => $label)
                <option value="{{ $k }}" @selected($filters['origin'] === $k)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <noscript><button type="submit" class="{{ $sel }}" style="{{ $selStyle }}">Filtrar</button></noscript>
    @if($filtered)
        <a href="{{ url()->current() }}" class="text-[11px] pb-1.5" style="color:var(--color-text-muted);">Quitar filtros</a>
    @endif
</form>

{{-- Etiquetas (cumple todas) y alerta de pérdidas prolongadas: las mismas de «Resultados de búsqueda» --}}
<div class="sb-card mb-3" style="padding:9px 12px;display:flex;flex-wrap:wrap;gap:6px 8px;align-items:center;font-size:12px">
    <span class="sb-muted">Etiquetas (cumple todas):</span>
    @foreach($labelDefs as $k => [$icon, $name])
        <a href="{{ $labelUrl($k) }}" class="hb-lab{{ in_array($k, $filters['labels'], true) ? ' on' : '' }}">{{ $icon }} {{ $name }}</a>
    @endforeach
    <a href="{{ $labelUrl(null, true) }}" class="hb-lab warn{{ $filters['loss'] ? ' on' : '' }}">⚠️ Solo con pérdidas prolongadas ({{ \App\Support\SearchLabels::LOSS_STREAK_MONTHS }}+ meses)</a>
    <span class="sb-muted" style="margin-left:auto">Mostrando {{ $rows->total() }} de {{ $totals->total }} · {{ $totals->active }} operando en Paper · {{ $totals->stopped }} detenidos</span>
</div>

<div class="hb-grid hb-head" style="padding-top:0;padding-bottom:6px">
    <span>Backtest</span><span>Retorno ↓</span><span>Métricas</span><span>Tramos</span><span>Paper · prioridad en Real</span><span style="text-align:right">Acciones</span>
</div>

@forelse($rows as $r)
    @php
        [$bg, $fg, $bd] = $pill[$r['paper']];
        $m = $r['summary'];
        $starColor = \App\Helpers\RatingHelper::getColor($r['rating']);
        $stars = (int) round($r['rating']);
        $originShort = implode(' · ', array_slice(explode(' · ', $r['origin_text']), 0, 2));   // «Búsqueda #77 · fila X»; el resto en el title
        $t = $r['tramos'];
        $tMax = $t ? max(0.01, abs($t['is']['ret']), abs($t['oos']['ret']), abs($t['test']['ret'])) : 1;
        $dd = $m['max_drawdown_floating_pct'] ?? $m['max_drawdown_pct'];
        $p = $r['params'];
    @endphp
    <div id="bt-{{ $r['id'] }}" class="hb-row bt-card {{ $r['age'] ?? '' }}">
        <div class="hb-grid">
            {{-- Backtest: identidad, monedas, origen con su bandera y estrellas --}}
            <div style="font-size:12px">
                <b style="color:var(--color-text-primary)">#{{ $r['id'] }} {{ $r['strategy'] }}</b>
                <span class="sb-sub">{{ $short($r['symbols']) }} · {{ $ivl[$r['interval']] ?? $r['interval'] }} · {{ $r['months'] }} m · {{ $r['date']?->timezone('America/Bogota')->format('Y-m-d H:i') }}</span>
                @if(count($r['detail']) > 1)
                    <details class="sb-sub"><summary style="color:#9DC0F2;cursor:pointer">detalle por moneda</summary>
                        @foreach($r['detail'] as $sym => $d)
                            <span class="sb-sub">{{ str_replace('USDT', '', $sym) }}: <b class="{{ $cls($d['ret']) }}">{{ $pct($d['ret']) }}</b> · PF {{ number_format($d['pf'], 2) }} · {{ $d['n'] }} op. · DD {{ $d['dd'] === null ? '—' : number_format($d['dd'], 1) . '%' }}</span>
                        @endforeach
                    </details>
                @endif
                <span class="sb-sub" title="{{ $r['origin_text'] }}{{ $r['age'] ? ' · bandera: ' . $ageTxt[$r['age']] : '' }}">
                    @if($r['age'])<span class="hb-dot" style="background:{{ $ageColor[$r['age']] }}"></span>@endif
                    @if($r['run_exists'] && ! ($r['row_deleted'] ?? false) && $canSearch)
                        <a href="{{ route('strategies.search.show', $r['run_id']) }}" class="hover:underline" style="color:var(--color-info);">{{ $originShort }}</a>
                    @else
                        {{-- p146 (D-86): el resultado o la búsqueda se borraron; el origen (y sus métricas, en el title) queda --}}
                        {{ $originShort }}{{ ($r['row_deleted'] ?? false) ? ' · resultado borrado' : '' }}
                    @endif
                    @if($r['age_days'] !== null) · {{ $r['age_days'] === 0 ? 'hoy' : 'hace ' . $r['age_days'] . ' d' }}@endif
                </span>
                <span class="sb-stars" style="color:{{ $starColor }};">{{ str_repeat('★', $stars) . str_repeat('☆', 5 - $stars) }}</span>
                <b style="color:{{ $starColor }};">{{ number_format($r['rating'], 1) }}</b>
            </div>
            {{-- Retorno total (orden) y ganancia promedio al mes --}}
            <div>
                <b class="{{ $cls($m['total_return_pct']) }}" style="font-size:17px" @if($m['ret_approx']) title="Aproximado: este backtest no guardó su retorno total (anterior a D-70)" @endif>{{ $m['ret_approx'] ? '≈ ' : '' }}{{ $pct($m['total_return_pct']) }}</b>
                <span class="sb-sub">{{ $pct($r['ret_month'], 2) }} / mes · {{ $r['months'] }} meses</span>
            </div>
            {{-- Métricas --}}
            <div class="hb-kv">
                <span>Consistencia</span><span>{{ number_format($m['consist_pct'], 0) }}%@if($m['months_count']) · {{ $m['positive_months'] }}/{{ $m['months_count'] }}@endif</span>
                <span>PF</span><span class="{{ $m['profit_factor'] >= 1 ? 'sb-pos' : 'sb-neg' }}">{{ number_format($m['profit_factor'], 2) }}</span>
                <span>DD máx</span><span>{{ $dd === null ? '—' : number_format($dd, 1) . '%' }}</span>
                <span>Trades</span><span>{{ number_format($m['total_trades']) }} · {{ $fmtTpm($r['tpm']) }}/mes</span>
                <span>Win rate</span><span>{{ number_format($m['win_rate'], 0) }}%</span>
                <span>Sharpe</span><span>{{ number_format($r['sharpe'], 2) }}</span>
            </div>
            {{-- Tramos: Elegir · Validación · Prueba final (suma de sus meses) --}}
            <div>
                @if($t)
                    @foreach(['is' => 'Elegir', 'oos' => 'Validación', 'test' => 'Prueba final'] as $k => $name)
                        <div class="hb-bar" title="Meses {{ $t[$k]['from'] }}–{{ $t[$k]['to'] }}">
                            <span class="sb-muted">{{ $name }}</span>
                            <span><i style="width:{{ max(2, round(abs($t[$k]['ret']) / $tMax * 100)) }}%;background:{{ $t[$k]['ret'] >= 0 ? 'var(--color-profit)' : 'var(--color-loss)' }}"></i></span>
                            <b class="{{ $cls($t[$k]['ret']) }}" style="text-align:right">{{ $pct($t[$k]['ret']) }}</b>
                        </div>
                    @endforeach
                @else
                    <span class="sb-muted" style="font-size:11px">—</span>
                    <span class="sb-sub">guardado sin sus meses: vuelve a guardarlo para verlos</span>
                @endif
            </div>
            {{-- Paper y prioridad en Real (p144, D-85) --}}
            <div style="font-size:11px">
                <span class="sb-badge" style="background:{{ $bg }}; color:{{ $fg }}; border:1px solid {{ $bd }};">{{ \App\Services\SavedBacktests::PAPER[$r['paper']] }}</span>
                @if($r['config_ids'])<span class="sb-sub">config #{{ implode(', #', $r['config_ids']) }}</span>@endif
                @if($r['paper'] !== 'none')
                    <span class="sb-sub">{{ $r['paper_n'] }} cerrados · <span class="{{ $cls($r['paper_pnl']) }}">{{ ($r['paper_pnl'] >= 0 ? '+' : '') . number_format($r['paper_pnl'], 2) }}%</span></span>
                @endif
                @if(!empty($r['preferred']))
                    <span class="sb-sub" title="Si dos estrategias de la misma moneda dan señal a la vez, Real abre la preferida">Prioridad en Real:</span>
                    @foreach($r['preferred'] as $sym => $isPref)
                        <form method="POST" action="{{ route('backtesting.toggle-preferred', $r['id']) }}" id="pref-form-{{ $r['id'] }}-{{ $sym }}" class="inline">
                            @csrf
                            <input type="hidden" name="symbol" value="{{ $sym }}">
                            <button type="button" onclick="confirmPreferred({{ $r['id'] }}, @js($sym), {{ $isPref ? 'true' : 'false' }}, @js($r['strategy']))"
                                    class="px-2 py-0.5 mt-1 rounded border font-mono text-[11px]"
                                    style="{{ $isPref ? 'background:#3A2E12; color:#F5C451; border-color:#5A4A1E;' : 'background:var(--color-surface-raised); color:var(--color-text-muted); border-color:var(--color-border-strong);' }}"
                                    title="{{ $isPref ? 'Preferida de ' . $sym . ' en Real (clic para quitarla)' : 'Marcar como preferida de ' . $sym . ' en Real' }}">{{ $isPref ? '★' : '☆' }} {{ str_replace('USDT', '', $sym) }}</button>
                        </form>
                    @endforeach
                @endif
            </div>
            {{-- Acciones --}}
            <div class="flex flex-col items-end gap-1.5">
                @if($r['paper'] === 'active')
                    <form method="POST" action="{{ route('backtesting.stop-paper', $r['id']) }}" id="stop-form-{{ $r['id'] }}" style="display:inline;">
                        @csrf
                        <button type="button" onclick="confirmStop({{ $r['id'] }})" class="hb-btn" style="background:#3A1A1C; color:var(--color-loss); border-color:#5A2226;">Detener</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('backtesting.implement-paper', $r['id']) }}" id="impl-form-{{ $r['id'] }}" style="display:inline;">
                        @csrf
                        <button type="button" onclick="confirmImplement({{ $r['id'] }})" class="hb-btn font-medium" style="background:#3b82f6; color:#fff; border-color:#3b82f6;">Implementar en Paper</button>
                    </form>
                @endif
                <a href="{{ route('backtesting.run') }}?backtest_id={{ $r['id'] }}" class="hb-btn" style="background:#374151; color:#e5e7eb; border-color:#374151;">Probar de nuevo</a>
                @if($r['paper'] !== 'active')
                    <form method="POST" action="{{ route('backtesting.destroy-backtest', $r['id']) }}" id="del-form-{{ $r['id'] }}" style="display:inline;">
                        @csrf @method('DELETE')
                        <button type="button" onclick="confirmDelete({{ $r['id'] }})" class="hb-btn" style="background:#3A1A1C; color:var(--color-loss); border-color:#5A2226;">Eliminar</button>
                    </form>
                @endif
            </div>
        </div>
        {{-- Configuración (etiquetas de color de «Resultados de búsqueda») y etiquetas del backtest --}}
        <div class="hb-bot">
            <span class="hb-cfg" data-cfg="{{ json_encode($r['cfg']) }}"></span>
            @if($p['risk'] !== null && $p['risk'] !== '')<span class="sb-tag">Riesgo {{ $p['risk'] }}%</span>@endif
            <span style="flex:1"></span>
            @foreach($r['labels'] as $k)
                @if(isset($labelDefs[$k]))<span class="hb-lab">{{ $labelDefs[$k][0] }} {{ $labelDefs[$k][1] }}</span>@endif
            @endforeach
            @if($r['loss_alert'])<span class="hb-lab warn">⚠️ {{ $m['loss_streak'] }} meses seguidos perdiendo</span>@endif
        </div>
    </div>
@empty
    <div class="sb-card p-8 text-center">
        <p class="text-sm" style="color:var(--color-text-muted);">No hay backtests guardados con estos filtros.</p>
    </div>
@endforelse

@if($rows->hasPages())
    <div class="mt-4">{{ $rows->links() }}</div>
@endif
<p class="sb-muted" style="font-size:11px;margin:10px 0 0">
    Orden: primero los que <b>ganan en la prueba final</b> · luego <b>retorno total ↓</b> · estrellas · consistencia · menor caída (como «Resultados de búsqueda»).
    Bandera: <span class="hb-dot" style="background:var(--color-profit)"></span>menos de 1 mes · <span class="hb-dot" style="background:#F59E0B"></span>de 1 a 3 meses · <span class="hb-dot" style="background:var(--color-loss)"></span>más de 3 meses, desde la búsqueda de origen (manual: desde el backtest).
    «Tramos»: suma de los meses 1–60 %, 60–80 % y 80–100 % del periodo (con 24 meses: 1–14 Elegir, 15–19 Validación, 20–24 Prueba final).
</p>
@endsection

@if ($errors->any())
<script>
    document.addEventListener('DOMContentLoaded', function() {
        if (window.Swal) {
            Swal.fire({
                title: 'Atención',
                text: @json($errors->first()),
                icon: 'error',
                background: '#11161F', color: '#E5E9F0',
                confirmButtonColor: '#F2545B',
            });
        } else {
            alert(@json($errors->first()));
        }
    });
</script>
@endif

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    // p155: configuración con las mismas etiquetas de color que «Resultados de búsqueda» (SB.cfgTags)
    document.querySelectorAll('.hb-cfg[data-cfg]').forEach(el => {
        try { el.outerHTML = SB.cfgTags(JSON.parse(el.dataset.cfg || '{}')); } catch (e) { /* sin configuración legible: queda vacío */ }
    });
    window.confirmImplement = function(id) {
        Swal.fire({
            title: '¿Enviar a Paper Trading?', text: 'La estrategia empezará a operar en el simulador con esta configuración.',
            icon: 'question', showCancelButton: true, confirmButtonText: 'Sí, implementar', cancelButtonText: 'Cancelar',
            background: '#11161F', color: '#E5E9F0', confirmButtonColor: '#4D8FE8', cancelButtonColor: '#232B38',
        }).then((result) => { if (result.isConfirmed) document.getElementById('impl-form-' + id).submit(); });
    };
    window.confirmStop = function(id) {
        Swal.fire({
            title: '¿Detener en Paper Trading?', text: 'La estrategia dejará de operar en el simulador inmediatamente.',
            icon: 'warning', showCancelButton: true, confirmButtonText: 'Sí, detener', cancelButtonText: 'Cancelar',
            background: '#11161F', color: '#E5E9F0', confirmButtonColor: '#F2545B', cancelButtonColor: '#232B38',
        }).then((result) => { if (result.isConfirmed) document.getElementById('stop-form-' + id).submit(); });
    };
    // p144 (D-85): preferida de la moneda para Real; una sola por moneda
    const PREF_HOLDERS = @json($preferredHolders ?? []);
    window.confirmPreferred = function(id, sym, isPref, strategy) {
        const me = strategy + ' (#' + id + ')';
        const holder = PREF_HOLDERS[sym];
        const text = isPref
            ? sym + ' queda sin estrategia preferida: Real usa el orden de siempre.'
            : (holder ? 'La preferida de ' + sym + ' pasa de ' + holder + ' a ' + me + '.'
                      : me + ' será la preferida de ' + sym + ' en Real.')
              + ' Si dos estrategias de ' + sym + ' dan señal a la vez, Real abre la preferida; si ya hay una posición abierta de otra, espera a que se cierre.';
        Swal.fire({
            title: isPref ? '¿Quitar la preferida de ' + sym + '?' : '¿Preferida de ' + sym + ' en Real?', text: text,
            icon: 'question', showCancelButton: true, confirmButtonText: isPref ? 'Sí, quitar' : 'Sí, preferida', cancelButtonText: 'Cancelar',
            background: '#11161F', color: '#E5E9F0', confirmButtonColor: '#B8860B', cancelButtonColor: '#232B38',
        }).then((result) => { if (result.isConfirmed) document.getElementById('pref-form-' + id + '-' + sym).submit(); });
    };
    window.confirmDelete = function(id) {
        Swal.fire({
            title: '¿Eliminar Backtest?', text: 'Esta acción no se puede deshacer.',
            icon: 'warning', showCancelButton: true, confirmButtonText: 'Sí, eliminar', cancelButtonText: 'Cancelar',
            background: '#11161F', color: '#E5E9F0', confirmButtonColor: '#F2545B', cancelButtonColor: '#232B38',
        }).then((result) => { if (result.isConfirmed) document.getElementById('del-form-' + id).submit(); });
    };
});
</script>
@endpush
