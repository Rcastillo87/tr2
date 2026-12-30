{{-- p161 (D-96): monedas de una suscripción con su estado (activa / pausada / terminando su operación) y sus acciones.
     Mismas acciones y confirmaciones de antes (24-nov, D-72); solo cambia cómo se ve. Lo incluye trading.partials._config_card. --}}
@foreach($subs as $sub)
    @php
        $row = $rows[$sub->id];
        $note = \App\Support\SubscriptionRows::sharedNote($row['shares']);
        $coin = str_replace('USDT', '', $sub->symbol);
        // p163 (D-98): la ★ preferida de su moneda para Real (D-85) explica el orden de la lista
        $isPref = (bool) $sub->paperStrategyConfig?->preferred;
        // p178 (D-109), p206 (D-134): riesgo por operación en Real, el de la suscripción
        $risk = $riskOf($sub);
        $riskTxt = \App\Support\RealRisk::fmt($risk);
    @endphp
    <div class="acc-coin {{ $row['state'] }}" data-sub-row="{{ $sub->id }}" data-coin="{{ $sub->symbol }}" data-state="{{ $row['state'] }}">
        @if ($row['state'] === 'retiring')
            <span class="acc-coin-name"><b>{{ $coin }}</b> <span class="acc-st retiring">{{ $row['label'] }}</span>@if($isPref) <span class="acc-pref" title="Si las dos de esta moneda dan señal a la vez, abre esta">★ prioridad</span>@endif
                <span class="sb-sub">No abre más · su operación sigue hasta el SL/TP</span></span>
        @else
            <span class="acc-coin-name"><b>{{ $coin }}</b> <span class="acc-st {{ $row['state'] }}">{{ $row['label'] }}</span>@if($isPref) <span class="acc-pref" title="Si las dos de esta moneda dan señal a la vez, abre esta">★ prioridad</span>@endif</span>
            <span class="acc-coin-actions">
                <span class="acc-mini acc-risk{{ $risk != \App\Support\RealRisk::DEFAULT ? ' own' : '' }}" title="Riesgo por operación: se cambia en «Editar plan»">Riesgo {{ $riskTxt }}</span>
                <form method="POST" action="{{ route('trading.subscriptions.toggle', [$account, $sub]) }}" class="inline"
                      onsubmit="return confirmSubToggle(event, @js($subName($sub)), {{ $row['state'] === 'active' ? 'true' : 'false' }}, @js(implode(', ', $row['shares'])))">
                    @csrf @method('PATCH')
                    <button type="submit" class="acc-mini">{{ $row['state'] === 'active' ? '⏸️ Pausar ' . $coin : '▶️ Reanudar ' . $coin }}</button>
                </form>
                @if (isset($liveSubs[(int) $sub->id]))
                    {{-- p162 (D-97): con operación viva no se elimina (el servidor también lo bloquea, R-04) --}}
                    <button type="button" disabled class="acc-mini del" aria-label="No se puede eliminar {{ $sub->symbol }}: tiene una operación abierta"
                            title="Tiene una operación abierta: podrás eliminarla cuando cierre">🗑️</button>
                @else
                    <form method="POST" action="{{ route('trading.subscriptions.destroy', [$account, $sub]) }}" class="inline"
                          onsubmit="return confirmSubDelete(event, @js($subName($sub)))">
                        @csrf @method('DELETE')
                        <button type="submit" aria-label="Eliminar {{ $sub->symbol }}" class="acc-mini del">🗑️</button>
                    </form>
                @endif
            </span>
        @endif
    </div>
    @if ($note && $anon)
        <div class="acc-turns">Se turna con {{ count($row['shares']) > 1 ? 'las otras' : 'la otra' }} de {{ $coin }}: solo una abre a la vez.</div>
    @elseif ($note)
        <div class="acc-note">ⓘ {{ $note }}</div>
    @endif
@endforeach
