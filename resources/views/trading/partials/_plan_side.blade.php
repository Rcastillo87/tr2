{{-- p210 (D-137): última columna de cada tarjeta del paso 2; el estado (elegida, cabe, no cabe) lo pinta risk-plan.js. $u: unidad de RiskPlan::units --}}
<div data-unit="{{ $u['id'] }}"></div>
@if ($u['preferred'] !== [])
    <span class="sb-sub acc-add-hint"><span class="acc-pref" title="Preferida de su moneda en Real: si dos dan señal a la vez, abre esta">★ prioridad</span> {{ implode(', ', array_map(fn ($s) => str_replace('USDT', '', $s), $u['preferred'])) }}</span>
@endif
