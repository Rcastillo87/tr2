{{-- p161 (D-96): «+ Agregar a la cuenta» del modal. Mismo formulario y ruta de antes; el estado (agregando / agregada)
     lo pinta submitAddForm en trading/accounts. Lo incluye trading.partials._config_card. --}}
<form method="POST" action="{{ route('trading.subscriptions.store', $account) }}" class="acc-add-form" data-coins="{{ json_encode($group['coins']) }}"
      onsubmit="submitAddForm(event, this, 'group_{{ $account->id }}_{{ $group['id'] }}', {{ $account->id }})">
    @csrf
    <input type="hidden" name="risk_pct" value="">
    @foreach($group['config_ids'] as $configId)
        <input type="hidden" name="paper_strategy_config_ids[]" value="{{ $configId }}">
    @endforeach
    <button type="submit" class="acc-add">+ Agregar a la cuenta</button>
</form>
<span class="sb-sub acc-add-hint">@unless($anon)config #{{ implode(', #', $group['config_ids']) }}@endunless</span>
@if(! empty($group['preferred']))
    {{-- p163 (D-98): ★ preferida de su moneda para Real (D-85) --}}
    <span class="sb-sub acc-add-hint"><span class="acc-pref" title="Preferida de su moneda en Real: si dos dan señal a la vez, abre esta">★ prioridad</span> {{ implode(', ', array_map(fn ($s) => str_replace('USDT', '', $s), $group['preferred'])) }}</span>
@endif
