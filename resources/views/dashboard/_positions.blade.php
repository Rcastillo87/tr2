{{-- Posiciones abiertas, en vivo. $open, $title, $full (administración y consultor: SL, TP, R) --}}
<div class="ov-c">
    <h3>{{ $title }} ({{ count($open) }}) <span><span data-ov-live></span>{{ $full ? ' · SL a la izquierda, TP a la derecha' : '' }}</span></h3>
    @if ($open === [])
        <p class="ov-m" style="margin:0;">No hay operaciones abiertas.</p>
    @endif
    <div style="display:grid; grid-template-columns:repeat(auto-fill,minmax(min(100%,235px),1fr)); gap:12px 24px;">
        @foreach ($open as $p)
            <div data-ov-pos="{{ json_encode(array_intersect_key($p, array_flip(['pair', 'dir', 'entry', 'size', 'sl', 'tp', 'r']))) }}">
                <div style="display:flex; justify-content:space-between; gap:8px;">
                    <span><b>{{ $p['sym'] }}</b> · <span class="{{ $p['dir'] > 0 ? 'p' : 'l' }}">{{ $p['dir'] > 0 ? 'Compra' : 'Venta' }}</span></span>
                    <b data-ov-res>—</b>
                </div>
                @if ($full)<div class="ov-b"><i data-ov-bar style="left:50%; background:var(--color-text-muted); display:none;"></i></div>@endif
                <div class="ov-m" style="display:flex; justify-content:space-between; gap:8px;">
                    <span>{{ $full ? $p['strat'] : 'hace' }} {{ $full ? '·' : '' }} {{ \App\Services\TradeConfigView::duration('@' . $p['in']) }}</span>
                    @if ($full && ! empty($showRisk))<span>{{ $p['risk'] > 0 ? 'riesgo ' . $S::usd($p['risk'], false, 0) : 'sin riesgo' }}</span>@endif
                </div>
            </div>
        @endforeach
    </div>
</div>
