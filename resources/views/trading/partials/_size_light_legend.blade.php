{{-- p213 (D-139): qué significa cada color del semáforo, para el inversionista. $flat: dentro de una fila, sin su propio borde. --}}
@if (($hideStrategy ?? false) && ($sizeLights ?? []) !== [])
@php
    $lit = array_values(array_filter(array_column($sizeLights, 'cfg'), fn ($c) => $c['enabled']));
    $black = count(array_filter(array_column($sizeLights, 'black_enabled')));
    $mult = fn (string $k) => count(array_unique(array_column($lit, $k))) === 1 ? ' (×' . \App\Support\SizeLight::num($lit[0][$k]) . ')' : '';   // cuentas con ajustes distintos: sin número
@endphp
@if ($lit !== [])
<div class="{{ ($flat ?? false) ? '' : 'px-4 py-3 border-b ' }}text-[11px]" style="border-color:var(--color-border-soft); color:var(--color-text-muted); line-height:1.7;{{ ($flat ?? false) ? ' width:100%;' : '' }}">
    <div style="display:flex; flex-wrap:wrap; gap:2px 22px; color:var(--color-text-primary);">
        <span>🟢 Van ganando: la próxima arriesga más{{ $mult('up_mult') }}</span>
        <span>⚪ Normal: arriesga lo que elegiste</span>
        <span>🔴 Van perdiendo: arriesga menos{{ $mult('down_mult') }}</span>
        <span>⚫ Van muy mal: no abre ({{ $black === 0 ? 'lo tienes apagado' : ($black === count($sizeLights) ? 'lo tienes encendido' : 'encendido en ' . $black . ' de ' . count($sizeLights) . ' cuentas') }})</span>
    </div>
    El semáforo mira cómo cerraron las últimas operaciones de toda la cuenta, no de una moneda. 🟢, ⚪ y 🔴 solo cambian cuánto se arriesga; el ⚫ es el único que no deja abrir, es opcional y se activa en Gestionar cuentas › Editar plan. Junto a cada operación está el color con que abrió.
</div>
@endif
@endif
