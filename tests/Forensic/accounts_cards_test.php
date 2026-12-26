<?php
/**
 * p161 (dueño 19-dic, D-96): Trading › Cuentas — «Configuraciones suscritas» y el modal «Agregar configuración» con las
 * tarjetas del Historial / «Resultados de búsqueda», sin cambiar su configuración ni su funcionamiento.
 *
 * A1 los datos salen de una sola pasada (SavedBacktests::cardsByIds) para la lista y el modal; el modal se ordena antes de repartirlo
 * A2 cardsByIds: ids saneados, sin consulta si no hay ids, mismas consultas agregadas de enrich() (sin N+1)
 * A3 la lista usa la tarjeta compartida; al refrescar por AJAX calcula sus tarjetas ella misma
 * A4 tarjeta: estrellas, retorno y promedio al mes, Métricas (con Win rate, Sharpe y Edge de color), tramos, etiquetas y alerta
 * A5 inversionista (D-72): sin nombre de estrategia ni configuración (el JSON no se escribe en el HTML); sí el riesgo
 * A6 mismas funciones: rutas, formularios, confirmaciones, estado «terminando su operación» sin botones, aviso de misma moneda
 * A7 estado visible de cada moneda y del botón del modal (agregando, agregada, error), y salida de las agregadas al cerrar
 * A8 tras agregar, la lista refrescada vuelve a pintar las etiquetas de configuración
 * A9 ya no está la grilla de SL/TP/BE/duración que veía el inversionista ni las cuatro notas de estrellas
 * A10 un solo diseño: se incluyen los parciales del Historial; los ajustes propios van bajo .acc-*
 * Uso: php tests/Forensic/accounts_cards_test.php (desde la raíz)
 */
$root = dirname(__DIR__, 2);
$read = fn (string $p) => (string) @file_get_contents("{$root}/{$p}");
$fails = 0;
$check = function (string $name, bool $ok) use (&$fails) {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $name . "\n";
    if (! $ok) { $fails++; }
};
$fn = function (string $src, string $name): string {   // cuerpo de una función JS o PHP por llaves balanceadas
    $p = strpos($src, "function {$name}(");
    if ($p === false) { return ''; }
    $b = strpos($src, '{', $p); $d = 0;
    for ($i = $b, $n = strlen($src); $i < $n; $i++) {
        if ($src[$i] === '{') { $d++; } elseif ($src[$i] === '}' && --$d === 0) { return substr($src, $p, $i - $p + 1); }
    }
    return '';
};

$ctl = $read('app/Http/Controllers/TradingController.php');
$acts = $fn($ctl, 'accounts');
$svc = $read('app/Services/SavedBacktests.php');
$byIds = $fn($svc, 'cardsByIds');
$acc = $read('resources/views/trading/accounts.blade.php');
$list = $read('resources/views/trading/partials/subscriptions_list.blade.php');
$card = $read('resources/views/trading/partials/_config_card.blade.php');
$coins = $read('resources/views/trading/partials/_sub_coins.blade.php');
$add = $read('resources/views/trading/partials/_add_config_button.blade.php');
$css = $read('resources/views/trading/partials/_account_cards_css.blade.php');
$subCtl = $read('app/Http/Controllers/RealStrategySubscriptionController.php');

// p163 (D-98): el orden del modal pasó a «moneda y luego prioridad» (lo prueba accounts_filters_test)
$check('A1: una pasada de tarjetas para lista y modal, y el modal ordenado antes de repartirlo por cuenta',
    substr_count($acts, '->cardsByIds(') === 1 && str_contains($acts, '$a->subscriptions->map(fn ($s) => $s->paperStrategyConfig?->backtest_id)')
    && str_contains($acts, "->merge(\$groupedConfigs->map(fn (\$g) => \$g['backtest']?->id))")
    && str_contains($acts, '\App\Support\CoinPriorityOrder::compare($a, $b)') && str_contains($acts, "'cards' => \$cards,")
    && strpos($acts, '$groupedConfigs = $groupedConfigs->sort(') < strpos($acts, '$availableConfigsByAccount[$account->id] = $groupedConfigs->filter('));
$check('A2: cardsByIds sanea ids, no consulta sin ids y usa enrich() con whereIn (sin N+1)',
    str_contains($byIds, "fn (int \$id) => \$id > 0") && (bool) preg_match('/if \(\$ids === \[\]\) \{\s*return \[\];\s*\}/', $byIds)
    && str_contains($byIds, "\$this->enrich(\$this->query(self::filters([]))->whereIn('backtests.id', \$ids)")
    && str_contains($byIds, "->keyBy('id')->all()") && strpos($byIds, 'return [];') < strpos($byIds, '$this->enrich('));
$check('A3: la lista usa la tarjeta compartida y calcula sus tarjetas si no se las pasan (respuesta AJAX)',
    str_contains($list, "@include('trading.partials._config_card', [") && str_contains($list, "'side' => 'trading.partials._sub_coins',")
    && str_contains($list, '$cards = $cards ?? app(\App\Services\SavedBacktests::class)->cardsByIds(')
    && str_contains($acc, "@include('trading.partials.subscriptions_list', ['account' => \$account, 'cards' => \$cards])")
    && substr_count($subCtl, "view('trading.partials.subscriptions_list', compact('account'))") === 1   // p206: agregar una o todas, el mismo camino
    && str_contains($acc, "@include('trading.partials._config_card', [") && str_contains($acc, "'side' => 'trading.partials._add_config_button',"));
$check('A4: estrellas, retorno, Métricas con Win rate, Sharpe y Edge de color, tramos, etiquetas y alerta',
    str_contains($card, 'RatingHelper::getColor($rating)') && str_contains($card, "/ mes · {{ \$r['months'] }} meses")
    && str_contains($card, '<span>Win rate</span>') && str_contains($card, "<span>Sharpe</span><span>{{ number_format(\$r['sharpe'], 2) }}</span>")
    && str_contains($card, "class=\"hb-edge {{ \$r['edge']['level'] ?? '' }}\"") && str_contains($card, "['is' => 'Elegir', 'oos' => 'Validación', 'test' => 'Prueba final']")
    && str_contains($card, '\App\Support\SearchLabels::LABELS[$k]') && str_contains($card, 'meses seguidos perdiendo')
    && str_contains($card, 'Sin backtest guardado'));
$check('A5: inversionista sin nombre ni configuración (sin JSON en el HTML); el riesgo sí se muestra',
    str_contains($card, '@if(! $anon)<span class="hb-cfg" data-cfg=') && substr_count($card, 'data-cfg') === 1
    && ! preg_match('/@if\(! \$anon[^)]*\)[^@]*Riesgo/', $card) && str_contains($card, 'Backtest al {{ $risk }}% por operación')
    && str_contains($list, '$title = $anon') && str_contains($list, '\App\Support\StrategyLabel::anon($subs->pluck(\'paper_strategy_config_id\')->all(), $symbols, (string) $interval)')
    && str_contains($acc, "auth()->user()?->isInversionista() ? \\App\\Support\\StrategyLabel::anon(\$group['config_ids'], \$group['symbols'], (string) \$group['interval']) : \$group['display_name']")
    && str_contains($add, '@unless($anon)config #') && str_contains($list, "'anon' => \$anon") && str_contains($acc, "'anon' => \$anonModal")
    && ! str_contains($list . $acc, "'anon' => false"));
$check('A6: mismas funciones (rutas, formularios, confirmaciones, retiro sin botones, aviso de misma moneda)',
    str_contains($add, "route('trading.subscriptions.store', \$account)") && str_contains($add, 'name="paper_strategy_config_ids[]"')
    && str_contains($add, "submitAddForm(event, this, 'group_{{ \$account->id }}_{{ \$group['id'] }}', {{ \$account->id }})")
    && str_contains($acc, "route('trading.subscriptions.store-all', \$account)") && str_contains($acc, 'onsubmit="submitAddAllForm(event, this, {{ $account->id }})"')
    && str_contains($coins, "route('trading.subscriptions.toggle', [\$account, \$sub])") && str_contains($coins, "route('trading.subscriptions.destroy', [\$account, \$sub])")
    && str_contains($coins, 'return confirmSubToggle(event, @js($subName($sub))') && str_contains($coins, 'return confirmSubDelete(event, @js($subName($sub)))')
    && (bool) preg_match("/@if \(\\\$row\['state'\] === 'retiring'\)(?:(?!@else).)*Quitada de Paper(?:(?!@else).)*@else/s", $coins)
    && str_contains($coins, '\App\Support\SubscriptionRows::sharedNote($row[\'shares\'])') && str_contains($coins, 'data-sub-row="{{ $sub->id }}"'));
$mark = $fn($acc, 'markAdded'); $avail = $fn($acc, 'refreshAvailable'); $one = $fn($acc, 'submitAddForm'); $all = $fn($acc, 'submitAddAllForm');
$close = $fn($acc, 'closeSubscribeModal');
$check('A7: estado de cada moneda y del botón del modal (agregando / agregada / error) y salida al cerrar',
    str_contains($coins, '<div class="acc-coin {{ $row[\'state\'] }}"') && str_contains($css, '.acc-coin.active') && str_contains($css, '.acc-coin.paused')
    && str_contains($css, '.acc-coin.retiring') && str_contains($mark, "row.classList.add('acc-added')") && str_contains($mark, '✓ Agregada a la cuenta')
    && str_contains($one, 'if (btn && btn.disabled) return;') && str_contains($one, 'Agregando…') && substr_count($one, 'restore();') === 2
    && strpos($one, 'markAdded(') > strpos($one, 'if (data.success)') && str_contains($all, 'container.querySelectorAll(\'.hb-row\').forEach(markAdded)')
    && substr_count($all, 'restore();') === 2 && str_contains($avail, ".hb-row:not(.acc-added)") && str_contains($avail, "addAll.style.display = left === 0 ? 'none' : ''")
    && str_contains($close, ".hb-row.acc-added').forEach(row => row.remove())") && str_contains($close, '✓ Todas las configuraciones activas ya están suscritas'));
$refresh = $fn($acc, 'refreshAccountSubs');
$check('A8: la lista refrescada por AJAX vuelve a pintar las etiquetas de configuración',
    str_contains($refresh, 'subsContainer.innerHTML = data.html; renderCfgTags(subsContainer);')
    && str_contains($one, 'refreshAccountSubs(accountId, data)') && str_contains($all, 'refreshAccountSubs(accountId, data)')
    && str_contains($acc, "document.addEventListener('DOMContentLoaded', () => renderCfgTags());"));
$check('A9: sin la grilla de SL/TP/BE/duración ni las cuatro notas de estrellas en el modal',
    ! str_contains($acc, 'Stop Loss</p>') && ! str_contains($acc, 'Riesgo/trade</p>') && ! str_contains($acc, 'fromMetricsDetail(')
    && ! str_contains($acc, 'LevelsLabel::'));
$check('A10: un solo diseño (parciales del Historial) y ajustes propios bajo .acc-*',
    str_contains($acc, "@include('param-search._styles')") && str_contains($acc, "@include('param-search._helpers')")
    && str_contains($acc, "@include('param-search._cards')") && str_contains($acc, "@include('trading.partials._account_cards_css')")
    && ! preg_match('/^\s*\.(?!acc-|hb-grid\.acc-grid|hb-row\.acc-added|sb-tag\.acc-risk)[a-z]/m', preg_replace('/@media[^{]*\{|@keyframes[^}]*\}\s*\}/', '', $css)));

echo $fails === 0 ? "TODO OK\n" : "{$fails} FALLOS\n";
exit($fails === 0 ? 0 : 1);
