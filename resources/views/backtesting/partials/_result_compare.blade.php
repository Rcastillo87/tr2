{{-- p168 (D-101): última columna de la tarjeta del resultado del backtest. Editando un backtest guardado: lo guardado,
     lo de ahora y el cambio en lo más relevante (verde = mejoró, rojo = empeoró; en la caída, menos es mejor; las
     operaciones por mes no tienen «mejor»; las filas y colores salen de SavedBacktests::compare). Backtest nuevo: sus
     operaciones por mes. Lo incluye trading.partials._config_card. --}}
@php
    $fmt = fn (?float $v, int $d, string $suf) => $v === null ? '—' : number_format($v, $d, ',', '.') . $suf;
    $stateCls = ['better' => 'sb-pos', 'worse' => 'sb-neg', 'same' => 'sb-muted', 'neutral' => 'sb-muted'];
@endphp
@if($prev)
    <div class="bt-cmp">
        <span class="h"></span><span class="h">guardado</span><span class="h">ahora</span><span class="h">cambio</span>
        @foreach(\App\Services\SavedBacktests::compare($prev, $cur) as $row)
            <span class="l">{{ $row['label'] }}</span>
            <span>{{ $fmt($row['prev'], $row['dec'], $row['suf']) }}</span>
            <span>{{ $fmt($row['cur'], $row['dec'], $row['suf']) }}</span>
            <span class="{{ $stateCls[$row['state']] }}">{{ $row['delta'] === null ? '—'
                : ($row['delta'] == 0.0 ? '= ' : ($row['delta'] > 0 ? '+' : '')) . $fmt($row['delta'], $row['dec'], $row['suf']) }}</span>
        @endforeach
    </div>
    <span class="sb-sub" style="margin-top:4px">Guardado el {{ $prevBacktest?->updated_at?->format('d-m-Y') ?? '—' }} · backtest #{{ $prevBacktest?->id }}</span>
@else
    <div class="hb-kv">
        <span>Operaciones</span><span>{{ number_format($cur['trades']) }}</span>
        @foreach($cur['tpm'] as $sym => $v)
            <span>{{ str_replace('USDT', '', $sym) }} / mes</span><span>{{ $v === null ? 'N/D' : number_format($v, 1, ',', '.') }}</span>
        @endforeach
    </div>
    <span class="sb-sub" style="margin-top:4px">Backtest nuevo: todavía no está en el Historial.</span>
@endif
