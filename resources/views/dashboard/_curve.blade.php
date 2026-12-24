{{-- Curva acumulada con la caída debajo. $title, $curve (OverviewStats::curve), $unit ('$' | 'R' | '%'), $base, $btc (opcional: segunda línea en %) --}}
<div class="ov-c">
    <h3>{{ $title }}
        <span class="ov-x" role="group" aria-label="Periodo">
            @foreach (['30' => '30 d', '90' => '90 d', '0' => 'Todo'] as $k => $t)<button type="button" data-ov-range="{{ $k }}" aria-pressed="{{ $k == '0' ? 'true' : 'false' }}">{{ $t }}</button> @endforeach
        </span>
    </h3>
    @if (count($curve['points']) < 2)
        <p class="ov-m" style="margin:0;">La curva aparece con la primera operación cerrada.</p>
    @else
        <div data-ov-curve="{{ json_encode(['p' => $curve['points'], 'unit' => $unit, 'base' => $base ?? 0, 'btc' => $btc ?? []]) }}" role="img" aria-label="{{ $title }}" style="height:170px;"></div>
        <div class="ov-m" data-ov-note style="display:flex; flex-wrap:wrap; gap:2px 14px; justify-content:space-between; margin-top:4px;"></div>
    @endif
</div>
