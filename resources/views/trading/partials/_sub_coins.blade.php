{{-- p161 (D-96): monedas de una suscripción con su estado (activa / pausada / terminando su operación) y sus acciones.
     Mismas acciones y confirmaciones de antes (24-nov, D-72); solo cambia cómo se ve. Lo incluye trading.partials._config_card. --}}
@foreach($subs as $sub)
    @php
        $row = $rows[$sub->id];
        $note = \App\Support\SubscriptionRows::sharedNote($row['shares']);
        $coin = str_replace('USDT', '', $sub->symbol);
    @endphp
    <div class="acc-coin {{ $row['state'] }}" data-sub-row="{{ $sub->id }}">
        @if ($row['state'] === 'retiring')
            <span class="acc-coin-name"><b>{{ $coin }}</b> <span class="acc-st retiring">{{ $row['label'] }}</span>
                <span class="sb-sub">Quitada de Paper · su operación sigue hasta el SL/TP</span></span>
        @else
            <span class="acc-coin-name"><b>{{ $coin }}</b> <span class="acc-st {{ $row['state'] }}">{{ $row['label'] }}</span></span>
            <span class="acc-coin-actions">
                <form method="POST" action="{{ route('trading.subscriptions.toggle', [$account, $sub]) }}" class="inline"
                      onsubmit="return confirmSubToggle(event, @js($subName($sub)), {{ $row['state'] === 'active' ? 'true' : 'false' }}, @js(implode(', ', $row['shares'])))">
                    @csrf @method('PATCH')
                    <button type="submit" class="acc-mini">{{ $row['state'] === 'active' ? '⏸️ Pausar ' . $coin : '▶️ Reanudar ' . $coin }}</button>
                </form>
                <form method="POST" action="{{ route('trading.subscriptions.destroy', [$account, $sub]) }}" class="inline"
                      onsubmit="return confirmSubDelete(event, @js($subName($sub)))">
                    @csrf @method('DELETE')
                    <button type="submit" aria-label="Eliminar {{ $sub->symbol }}" class="acc-mini del">🗑️</button>
                </form>
            </span>
        @endif
    </div>
    @if ($note)
        <div class="acc-note">ⓘ {{ $note }}</div>
    @endif
@endforeach
