<?php
/**
 * p186 (dueño 23-dic, D-115): semáforo de tamaño por cuenta de Real, lado Laravel.
 * W1 SizeLight: la misma regla que el motor (resultado en R, escalón, ventana, apagado) con los mismos casos
 * W2 SizeLight: ajustes de la cuenta (por defecto, fuera de rango, apagado) y la etiqueta del panel
 * W3 RiskLimits: lee las últimas cerradas de todas las cuentas en una consulta (la misma lectura del motor) y da el escalón
 * W4 «Límites de riesgo»: guardar valida los rangos y guarda los cinco ajustes; el mensaje dice cómo quedó
 * W5 panel: etiqueta en cada cuenta, cuadro «Semáforo de tamaño» en Editar, confirmación al encender o apagar
 * W6 modelo y migración
 * W7 p195 (D-120): en Trading, el semáforo de ahora arriba y el de cada operación junto a la moneda; solo administración
 * W8 p196 (D-121): ventana automática según las suscripciones activas, o manual; mismos casos que el motor
 * PHP puro, sin Laravel. Uso: cd <raíz del proyecto> && php tests/Forensic/size_light_laravel_test.php
 */
declare(strict_types=1);

$root = getcwd();
$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' && ! $ok ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
$read = fn (string $p): string => (string) @file_get_contents("{$root}/{$p}");

$L = 'App\Support\SizeLight';
if (! is_file("{$root}/app/Support/SizeLight.php")) {
    $check('W0: existe App\Support\SizeLight', false);
} else {
    require "{$root}/app/Support/SizeLight.php";
    $D = $L::DEFAULTS;
    $fifteen = fn (array $v) => array_merge($v, array_fill(0, 25 - count($v), 0.0));   // completa la ventana

    // ── W1 (los mismos casos de size_light_test.py)
    $check('W1: SL tocado = −1; +2; sin distancia, sin tamaño o datos malos = null', $L::tradeR(-10, 2, 100, 95) === -1.0
        && $L::tradeR(20, 2, 100, 105) === 2.0 && $L::tradeR(5, 2, 100, 100) === null && $L::tradeR(5, 0, 100, 95) === null
        && $L::tradeR(null, 1, 100, 95) === null && $L::tradeR('x', 1, 100, 95) === null);
    $down = $L::level($fifteen([-1.0]), $D);
    $up = $L::level($fifteen([1.0, 1.5]), $D);
    $mid = $L::level($fifteen([1.0, 0.5]), $D);
    $check('W1: en negativo ×0,5; ≥ +2 ×1,5; +1,5 ×1; justo +2 sube; suma 0 normal',
        [$down['mult'], $down['level'], $down['total']] === [0.5, 'down', -1.0] && [$up['mult'], $up['level'], $up['total']] === [1.5, 'up', 2.5]
        && [$mid['mult'], $mid['level']] === [1.0, 'normal'] && $L::level($fifteen([2.0]), $D)['level'] === 'up'
        && $L::level($fifteen([]), $D)['level'] === 'normal', [$down, $up, $mid]);
    $warm = $L::level(array_fill(0, 4, 2.0), $D);
    $none = $L::level(array_merge(array_fill(0, 5, null), array_fill(0, 4, 1.0)), $D);
    $acc11 = $L::level([1.76, -1.09, -1.06, -1.06, -1.02, -1.02, -1.05, -1.03, -1.12, -1.06, -1.04], $D);
    $b24 = $L::level(array_merge(array_fill(0, 5, 1.0), array_fill(0, 19, -1.0)), $D);
    $b25 = $L::level(array_merge(array_fill(0, 5, 1.0), array_fill(0, 20, -1.0)), $D);
    $check('W1: p194: mientras junta 25 decide con las últimas 5 (cuenta 11: −2,47 → ×0,5); con la 25.ª, con las 25',
        $acc11 === ['mult' => 0.5, 'level' => 'down', 'total' => -2.47, 'n' => 5, 'have' => 11]
        && [$b24['level'], $b24['n'], $b24['have']] === ['up', 5, 24] && [$b25['level'], $b25['n'], $b25['total']] === ['down', 25, -15.0], [$acc11, $b24, $b25]);
    $check('W1: últimas 25 primero; con menos de 5 medibles ×1; los null no cuentan; apagado ×1',
        $L::level(array_merge(array_fill(0, 25, -1.0), array_fill(0, 10, 9.0)), $D)['total'] === -25.0
        && [$warm['level'], $warm['n']] === ['warmup', 4] && [$none['level'], $none['n']] === ['warmup', 4]
        && $L::level($fifteen([-5.0]), ['enabled' => false] + $D)['level'] === 'off');
    $check('W1: ventana y umbral cambiables (5 que suman +5: sube con +5, no con +6)',
        $L::level(array_fill(0, 5, 1.0), ['window' => 5, 'up_r' => 5.0] + $D)['level'] === 'up'
        && $L::level(array_fill(0, 5, 1.0), ['window' => 5, 'up_r' => 6.0] + $D)['level'] === 'normal');

    // ── W2
    $s2 = $L::settings(['size_light_enabled' => false, 'size_light_window' => 20, 'size_light_up_r' => '4', 'size_light_up_mult' => 9,
        'size_light_down_mult' => 0.0]);
    $check('W2: por defecto encendido 25 / +2 / ×1,5 / ×0,5; fuera de rango queda en el de por defecto; lee «f» de la base',
        $L::settings([]) === $D && $s2 === ['enabled' => false, 'auto' => true, 'window' => 20, 'up_r' => 4.0, 'up_mult' => 1.5, 'down_mult' => 0.5]
        && $L::settings(['size_light_enabled' => 'f'])['enabled'] === false && $L::settings(['size_light_enabled' => 't'])['enabled'] === true && $L::settings((object) ['size_light_window' => 30])['window'] === 30, $s2);
    $c1 = $L::chip($down, $D);
    $c2 = $L::chip($up, $D);
    $c3 = $L::chip($warm, $D);
    $c4 = $L::chip(['level' => 'off', 'mult' => 1.0, 'total' => null, 'n' => 0], $D);
    $check('W2: etiqueta «🔴 Semáforo ×0,5 · últimas 25: −1», «🟢 ×1,5 … +2,5», «4 de 25 cerradas», «últimas 5: −2,47 · 11 de 25», «apagado»',
        $c1 === ['🔴', 'Semáforo ×0,5 · últimas 25: −1', 'loss'] && $c2 === ['🟢', 'Semáforo ×1,5 · últimas 25: +2,5', 'profit']
        && $c3 === ['⚪', 'Semáforo ×1 · 4 de 25 cerradas', 'neutral'] && $L::chip($acc11, $D) === ['🔴', 'Semáforo ×0,5 · últimas 5: −2,47 · 11 de 25 cerradas', 'loss'] && $c4 === ['⏸', 'Semáforo apagado', 'muted'], [$c1, $c2, $c3, $c4]);
}

// ── W8 (p196)
if (class_exists($L, false) && method_exists($L, 'autoWindow')) {
    $acc = ['size_light_auto' => true, 'size_light_window' => 30];
    $check('W8: 83,6 → 25; 41,8 → 13; 5 → 5; 500 → 40; sin dato null (los mismos casos del motor)',
        array_map([$L, 'autoWindow'], [83.6, 41.8, 5, 500, null, 0, 'x']) === [25, 13, 5, 40, null, null, null]);
    $check('W8: automático usa el cálculo; manual («f» de la base) el número; automático sin dato, el número',
        $L::settings($acc, 41.8)['window'] === 13 && $L::settings(['size_light_auto' => 'f'] + $acc, 41.8)['window'] === 30
        && $L::settings(['size_light_auto' => false] + $acc, 41.8)['auto'] === false && $L::settings($acc, null)['window'] === 30);
    $check('W8: el texto dice de dónde sale',
        $L::autoText(['subs' => 22, 'monthly' => 83.6]) === '25 operaciones (22 suscripciones · unas 69 al mes · cerca de 11 días)'
        && str_contains($L::autoText(null), 'usa el número manual') && str_contains($L::autoText(['subs' => 1, 'monthly' => 4.0]), '5 operaciones (1 suscripción · unas 3 al mes'),
        [$L::autoText(['subs' => 22, 'monthly' => 83.6]), $L::autoText(['subs' => 1, 'monthly' => 4.0])]);
} else {
    $check('W8: existe SizeLight::autoWindow', false);
}
// p207: los campos y su confirmación son partials compartidos con Paper; el controlador usa rules() y fromForm()
$form = $read('resources/views/trading/partials/plan_modal.blade.php') . $read('resources/views/trading/partials/plan_panel.blade.php') . $read('resources/views/paper-trading/_size_form.blade.php') . $read('resources/views/partials/_size_light_fields.blade.php') . $read('resources/views/partials/_size_light_js.blade.php');
$v8 = $form;
$m8 = $read('database/sql-migrations/2026_12_24_03_size_light_auto.up.sql');
$check('W8: Editar con automático / manual (escribir el número pasa a manual); se valida y se guarda',
    substr_count($v8, 'type="radio" name="size_light_auto"') === 2 && str_contains($v8, '<span data-auto-text>{{ $autoText }}</span>') && str_contains($v8, "SizeLight::autoText(\$r['light_pace'] ?? null)")
    && str_contains($v8, "'window' => \$account->size_light_window ??") && str_contains($v8, 'value="{{ $window }}"')
    && $L::rules()['size_light_auto'] === ['required', 'boolean'] && $L::fromForm(['size_light_auto' => '0', 'size_light_window' => '30', 'size_light_up_r' => '2', 'size_light_up_mult' => '1.555', 'size_light_down_mult' => 0.5])
        === ['size_light_enabled' => false, 'size_light_auto' => false, 'size_light_window' => 30, 'size_light_up_r' => 2.0, 'size_light_up_mult' => 1.56, 'size_light_down_mult' => 0.5]);
$check('W8: migración: automático por defecto; una cuenta con otro número a mano sigue en manual; una sola vez',
    str_contains($m8, 'size_light_auto boolean NOT NULL DEFAULT true') && str_contains($m8, 'SET size_light_auto = false WHERE size_light_window <> 25')
    && str_contains($m8, "column_name = 'size_light_auto') THEN") && str_contains($read('database/schema/pgsql-schema.sql'), 'size_light_auto boolean DEFAULT true NOT NULL'));

// ── W7 (p195)
if (class_exists($L, false) && method_exists($L, 'tradeTag')) {
    $check('W7: etiqueta de la operación: 🔴 ×0,5, ⚪ ×1, 🟢 ×1,5 con la cuenta del riesgo; antes del semáforo, nada',
        $L::tradeTag(['size_light_mult' => 0.5, 'risk_base_pct' => 0.3, 'risk_per_trade_pct' => 0.15]) === ['🔴', '×0,5', 'loss', 'Semáforo al abrir: riesgo 0,3 % × 0,5 = 0,15 %']
        && $L::tradeTag(['size_light_mult' => 1.0, 'risk_base_pct' => 0.3, 'risk_per_trade_pct' => 0.3])[1] === '×1' && $L::tradeTag(['size_light_mult' => '1.0'])[0] === '⚪'
        && array_slice($L::tradeTag(['size_light_mult' => 1.5, 'risk_base_pct' => 0.15, 'risk_per_trade_pct' => 0.225]), 0, 3) === ['🟢', '×1,5', 'profit']
        && str_ends_with($L::tradeTag(['size_light_mult' => 1.5, 'risk_base_pct' => 0.15, 'risk_per_trade_pct' => 0.225])[3], '= 0,225 %')
        && $L::tradeTag(['risk_per_trade_pct' => 0.3]) === null && $L::tradeTag([]) === null);
} else {
    $check('W7: existe SizeLight::tradeTag', false);
}
$tci = $read('app/Http/Controllers/TradingController.php');
$tix = $read('resources/views/trading/index.blade.php');
$tag = $read('resources/views/trading/partials/_size_light_tag.blade.php');
$now = $read('resources/views/trading/partials/_size_light_now.blade.php');
$check('W7: administración y, desde p213, el inversionista (no el consultor), decidido en el servidor; solo cuentas propias activas; respeta el filtro de cuenta',
    str_contains($tci, "\$hideStrategy = (bool) \$request->user()?->isInversionista();") && str_contains($tci, "\$showLight = \$hideStrategy || Gate::allows('viewAnalysisTools');") && str_contains($tci, "\$sizeLights = \$showLight ? \\App\\Services\\RiskLimits::lights(BrokerAccount::where('user_id', \$user->id)->where('status', 'active')")
    && str_contains($tci, "->when(\$filterAccount !== 'all', fn (\$q) => \$q->where('id', (int) \$filterAccount))") && str_starts_with(trim((string) preg_replace('/\{\{--.*?--\}\}/s', '', $tag)), '@if ($showLight ?? false)')
    && str_contains($now, "@if ((\$sizeLights ?? []) !== [])"));
$check('W7: la etiqueta en abiertas y cerradas, y el semáforo de ahora también sin posiciones abiertas; en Paper, la etiqueta (p207)',
    substr_count($tix, "@include('trading.partials._size_light_tag')") === 2 && substr_count($tix, "@include('trading.partials._size_light_now')") === 2
    && substr_count($read('resources/views/paper-trading/index.blade.php'), "@include('trading.partials._size_light_tag')") === 2);

// ── W3
$rl = $read('app/Services/RiskLimits.php');
$check('W3: una consulta para todas las cuentas, con la misma lectura del motor (cerradas con SL inicial, más nuevas primero)',
    str_contains($rl, "\$lights = self::lights(\$accounts, \$black);") && str_contains($rl, "\$recent = self::recentResults(\$ids);") && str_contains($rl, 'row_number() OVER (PARTITION BY broker_account_id ORDER BY exit_time DESC, id DESC) AS rn')
    && str_contains($rl, "AND status = 'closed' AND exit_time IS NOT NULL AND original_sl IS NOT NULL) x WHERE rn <= ?")
    && str_contains($rl, 'COALESCE(net_pnl, pnl, 0) AS net, COALESCE(original_size, size) AS size, entry_price,')
    && str_contains($rl, "\$out[\$a->id]['light'] = \$l['light'];") && str_contains($rl, 'SizeLight::level($recent[(int) $a->id] ?? [], $cfg)'));

// ── W3b (p194)
$list = $read('resources/views/trading/partials/subscriptions_list.blade.php');
$check('W3b: «Si todas abren a la vez» lleva el semáforo de la cuenta ',
    str_contains($list, "\$light = \$risk[\$account->id]['light'];")
    && str_contains($list, "\$ifAllNow = round(\$ifAll * \$light['mult'], 2);") && str_contains($list, 'RealRisk::fmt($ifAllNow) }}</b> de la cuenta'));

// ── W4
$ctl = $read('app/Http/Controllers/RiskPlanController.php');
$check('W4: guardar valida los rangos de SizeLight::LIMITS y guarda los cinco ajustes',
    $L::rules()['size_light_window'] === ['required', 'integer', 'min:5', 'max:100'] && $L::rules()['size_light_down_mult'] === ['required', 'numeric', 'min:0.1', 'max:1']
    && str_contains($ctl, '] + SizeLight::rules() + BlackLight::rules(), BlackLight::MESSAGES + [') && str_contains($ctl, '$light = SizeLight::fromForm($v);') && str_contains($ctl, '] + $light + BlackLight::fromForm($v));'));
$check('W4: el mensaje dice si quedó encendido (con sus valores) o apagado', str_contains($ctl, 'SizeLight::savedText($light, $looks)')
    && $L::savedText(['size_light_enabled' => true, 'size_light_auto' => true, 'size_light_up_r' => 2.0, 'size_light_up_mult' => 1.5, 'size_light_down_mult' => 0.5], 25)
        === 'semáforo encendido (automático, últimas 25: ≥ +2 → ×1,5, en negativo → ×0,5)' && $L::savedText(['size_light_enabled' => false], 25) === 'semáforo apagado (riesgo normal)');

// ── W5
$v = $form;
$check('W5: etiqueta del semáforo en cada cuenta', str_contains($v, '[$lIcon, $lText, $lTone] = \App\Support\SizeLight::chip(') && str_contains($v, '{{ $lIcon }} {{ $lText }}'));
$check('W5: cuadro «Semáforo de tamaño» en Editar con casilla y los cuatro valores', str_contains($v, '<b>Semáforo de tamaño</b>')
    && str_contains($v, '<input type="hidden" name="size_light_enabled" value="0">')
    && str_contains($v, 'name="size_light_enabled" value="1" data-was="{{ $lc[\'enabled\'] ? \'1\' : \'0\' }}" @checked($lc[\'enabled\'])')
    && str_contains($v, 'name="size_light_window"') && str_contains($v, 'name="size_light_up_r"') && str_contains($v, 'name="size_light_up_mult"')
    && str_contains($v, 'name="size_light_down_mult"'));
$check('W5: en Paper, encender o apagar pide confirmación (cambiar solo números, no); en Real lo muestra el resumen del plan', str_contains($v, 'onsubmit="return confirmSizeLight(event, this)"')
    && str_contains($v, "cb.checked === (cb.dataset.was === '1')") && str_contains($v, "'¿Encender el semáforo de tamaño?' : '¿Apagar el semáforo de tamaño?'")
    && str_contains($v, "f.dataset.ok = '1';"));

// ── W6
$m = $read('app/Models/BrokerAccount.php');
$mig = $read('database/sql-migrations/2026_12_23_02_size_light.up.sql');
$down = $read('database/sql-migrations/2026_12_23_02_size_light.down.sql');
$check('W6: modelo, migración idempotente con su reversa y esquema al día',
    str_contains($m, "'size_light_enabled', 'size_light_auto', 'size_light_window', 'size_light_up_r', 'size_light_up_mult', 'size_light_down_mult',")
    && str_contains($m, "'size_light_enabled' => 'boolean',") && str_contains($mig, 'ADD COLUMN IF NOT EXISTS size_light_enabled boolean NOT NULL DEFAULT true')
    && str_contains($mig, "WHERE conname = 'broker_accounts_size_light_chk'") && str_contains($down, 'DROP COLUMN IF EXISTS size_light_down_mult')
    && str_contains($read('database/schema/pgsql-schema.sql'), 'size_light_window smallint DEFAULT 25 NOT NULL')
    && str_contains($read('database/schema/pgsql-schema.sql'), "    size_light_down_mult numeric(4,2) DEFAULT 0.5 NOT NULL,"));

echo $fails === 0 ? "RESULTADO: TODO OK\n" : "RESULTADO: {$fails} FALLO(S)\n";
exit($fails === 0 ? 0 : 1);
