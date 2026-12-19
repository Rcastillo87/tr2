<?php
/**
 * p163 (dueño 19-dic, D-98): filtros en Trading › Cuentas (uno afuera para las suscripciones de todas las cuentas y otro
 * dentro del modal «Agregar configuración»), orden por moneda y luego prioridad (★) y acordeón por cuenta.
 *
 * F1 CoinPriorityOrder: moneda A → Z, luego la ★ de esa moneda, luego id; grupos de varias monedas por la primera
 * F2 el modal y la lista usan ese orden (la lista con las monedas suscritas en la cuenta)
 * F3 cada tarjeta lleva los datos del filtro; el de estrategia solo para el admin (D-72: al inversionista no le llega)
 * F4 un filtro afuera para todas las cuentas (con filtro de cuenta) y uno por modal; Estado solo en la lista
 * F5 no se recuerda nada: sin localStorage/sessionStorage; las cuentas arrancan desplegadas; el modal arranca limpio
 * F6 Estado junto con Moneda mira esa moneda; etiquetas con su umbral (todas a la vez); «Quitar filtros»; aviso sin resultados
 * F7 tras agregar por AJAX y al cerrar el modal el filtro se rearma con lo que hay en la página
 * F8 «★ prioridad» junto a la moneda preferida (lista y modal)
 * F9 «Añadir todas» sigue agregando todas (el formulario no lleva las filtradas)
 * F10 el resumen del encabezado de la cuenta usa las mismas unidades que «Configuraciones suscritas (N)»
 * Uso: php tests/Forensic/accounts_filters_test.php (desde la raíz)
 */
$root = dirname(__DIR__, 2);
$read = fn (string $p) => (string) @file_get_contents("{$root}/{$p}");
$fails = 0;
$check = function (string $name, bool $ok, $detail = null) use (&$fails) {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $name . ($ok || $detail === null ? '' : ' → ' . json_encode($detail, JSON_UNESCAPED_UNICODE)) . "\n";
    if (! $ok) { $fails++; }
};
$fn = function (string $src, string $name): string {
    $p = strpos($src, "function {$name}(");
    if ($p === false) { return ''; }
    $b = strpos($src, '{', $p); $d = 0;
    for ($i = $b, $n = strlen($src); $i < $n; $i++) {
        if ($src[$i] === '{') { $d++; } elseif ($src[$i] === '}' && --$d === 0) { return substr($src, $p, $i - $p + 1); }
    }
    return '';
};

// ── F1: el orden, con datos ──
$hasOrder = is_file("{$root}/app/Support/CoinPriorityOrder.php");
if ($hasOrder) { require_once "{$root}/app/Support/CoinPriorityOrder.php"; }
$O = '\App\Support\CoinPriorityOrder';
$g = fn (int $id, array $sym, array $pref = []) => ['id' => $id, 'symbols' => $sym, 'preferred' => $pref];
$rows = [$g(5, ['SOLUSDT']), $g(1, ['DOGEUSDT']), $g(9, ['ETHUSDT', 'BNBUSDT']), $g(2, ['DOGEUSDT'], ['DOGEUSDT']), $g(3, ['1000PEPEUSDT']),
         $g(4, ['ADAUSDT'], ['XRPUSDT']), $g(7, ['ADAUSDT'])];
if ($hasOrder) { usort($rows, [$O, 'compare']); }
$order = array_map(fn ($r) => $r['id'], $rows);
$check('F1: moneda A → Z, la ★ de esa moneda primero, después id; varias monedas por la primera', $hasOrder && $order === [3, 4, 7, 9, 2, 1, 5], $order);
$check('F1b: la ★ en otra moneda no adelanta (ADA con ★ en XRP queda por id) y la clave ignora vacíos', $hasOrder
    && $O::key($g(4, ['ADAUSDT'], ['XRPUSDT'])) === ['ADAUSDT', false] && $O::key($g(1, ['', 'ETHUSDT', 'BNBUSDT'], ['BNBUSDT'])) === ['BNBUSDT', true]
    && $O::key($g(1, [])) === ['', false]);

$ctl = $read('app/Http/Controllers/TradingController.php');
$acts = $fn($ctl, 'accounts');
$acc = $read('resources/views/trading/accounts.blade.php');
$list = $read('resources/views/trading/partials/subscriptions_list.blade.php');
$card = $read('resources/views/trading/partials/_config_card.blade.php');
$coins = $read('resources/views/trading/partials/_sub_coins.blade.php');
$add = $read('resources/views/trading/partials/_add_config_button.blade.php');

$check('F2: el modal y la lista se ordenan por moneda y prioridad', str_contains($acts, '$groupedConfigs->sort(fn ($a, $b) => \App\Support\CoinPriorityOrder::compare($a, $b))')
    && str_contains($acts, "'preferred' => \$group->filter(fn (\$c) => (bool) \$c->preferred)->pluck('symbol')")
    && ! str_contains($acts, 'BacktestBoard::compare') && str_contains($list, '->sort(fn ($a, $b) => \App\Support\CoinPriorityOrder::compare(')
    && str_contains($list, "['symbols' => \$a->pluck('symbol')->all(), 'preferred' => \$a->filter(fn (\$s) => (bool) \$s->paperStrategyConfig?->preferred)->pluck('symbol')->all()"));
$check('F3: datos del filtro en cada tarjeta; estrategia solo para el admin',
    str_contains($card, 'data-f-coins="{{ json_encode(array_values($filter[\'coins\'])) }}"') && str_contains($card, 'data-f-iv="{{ $filter[\'iv\'] }}"')
    && str_contains($card, 'data-f-labels=') && str_contains($card, "@if(! \$anon && (\$filter['sid'] ?? null) !== null) data-f-sid=")
    && str_contains($list, "'sid' => \$anon ? null : \$baseName") && str_contains($acc, "'sid' => \$anonModal ? null : \$group['display_name']")
    && str_contains($list, "'acc' => \$account->id") && str_contains($coins, 'data-coin="{{ $sub->symbol }}" data-state="{{ $row[\'state\'] }}"'));
$build = $fn($acc, 'accBuildBar');
$check('F4: un filtro afuera (todas las cuentas, con Cuenta y Estado) y uno por modal (sin Estado); estrategia solo si hay datos',
    strpos($acc, 'id="subsFilter" data-kind="subs"') < strpos($acc, '@forelse ($accounts as $account)')
    && str_contains($acc, 'data-kind="avail" data-scope="configsList_{{ $account->id }}"')
    && str_contains($build, "if (subs) bar.append(accSelect('acc', 'Cuenta',") && str_contains($build, "if (subs) bar.append(accSelect('st', 'Estado',")
    && str_contains($build, "if (sids.length) bar.append(accSelect('sid', 'Estrategia',") && str_contains($fn($acc, 'accCards'), "'[id^=\"account-subs-\"] .acc-card'"));
$open = $fn($acc, 'openSubscribeModal');
$check('F5: nada se recuerda; cuentas desplegadas al cargar; el modal arranca limpio',
    ! preg_match('/localStorage|sessionStorage|document\.cookie/', $acc) && str_contains($acc, 'aria-expanded="true" aria-controls="acc-body-{{ $account->id }}"')
    && str_contains($acc, 'id="acc-body-{{ $account->id }}"') && ! str_contains($acc, 'id="acc-body-{{ $account->id }}" hidden')
    && str_contains($acc, 'const accFilterState = new WeakMap();') && str_contains($open, 'accResetModalFilter(accountId);')
    && str_contains($fn($acc, 'accResetModalFilter'), 'accFilterState.set(bar, accBlank());'));
$passes = $fn($acc, 'accPasses');
$apply = $fn($acc, 'accApply');
$check('F6: Estado mira la moneda elegida; todas las etiquetas a la vez; quitar filtros; aviso sin resultados',
    str_contains($passes, "c.dataset.state === f.st && (!f.coin || c.dataset.coin === f.coin)") && str_contains($passes, 'return f.labs.every(k => d.labels.includes(k));')
    && str_contains($acc, 'const ACC_LABELS = @json(\App\Support\SearchLabels::defs());') && str_contains($build, '`${icon} ${name} (${threshold})`')
    && str_contains($acc, "e.target.closest('.acc-flt-clear')") && str_contains($apply, "'Ninguna suscripción de esta cuenta cumple los filtros.'")
    && str_contains($apply, "'Ninguna configuración cumple los filtros.'") && str_contains($apply, "acc.classList.toggle('acc-hide', !visible);"));
$check('F7: tras agregar por AJAX y al cerrar el modal se rearma el filtro',
    str_contains($fn($acc, 'refreshAccountSubs'), 'renderCfgTags(subsContainer); accRefreshSubs();')
    && str_contains($fn($acc, 'closeSubscribeModal'), 'if (bar && container.querySelector(\'.hb-row\')) accBuildBar(bar);'));
$check('F8: «★ prioridad» junto a la moneda preferida en la lista y en el modal',
    str_contains($coins, '$isPref = (bool) $sub->paperStrategyConfig?->preferred;') && substr_count($coins, '@if($isPref) <span class="acc-pref"') === 2
    && str_contains($add, "@if(! empty(\$group['preferred']))") && str_contains($add, '★ prioridad</span>'));
$storeAll = substr($acc, strpos($acc, "route('trading.subscriptions.store-all', \$account)"), 600);
$check('F9: «Añadir todas» sigue agregando todas (sin ids filtrados en su formulario)',
    ! str_contains($storeAll, 'paper_strategy_config_ids') && str_contains($storeAll, '+ Añadir todas las disponibles')
    && ! str_contains($fn($acc, 'submitAddAllForm'), 'acc-hide'));
$check('F10: el resumen de la cuenta cuenta suscripciones (como «Configuraciones suscritas (N)»)',
    str_contains($fn($acc, 'accSummary'), "el.append(`\${coins} suscripciones · `, b(act), ' activas');")
    && str_contains($acc, 'id="acc-sum-{{ $account->id }}"'));

echo $fails === 0 ? "TODO OK\n" : "{$fails} FALLOS\n";
exit($fails === 0 ? 0 : 1);
