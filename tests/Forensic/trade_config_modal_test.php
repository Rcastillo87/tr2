<?php
/**
 * p173 (dueño 20-dic, D-104): ventana «Configuración usada al abrir» en Paper y Trading (solo admin).
 * T1 qué cambió desde la apertura (TradeConfigView::diff): claves en las dos; números iguales con distinto tipo no
 *    cuentan; null ≠ 0; parámetros de la estrategia uno a uno; sin config viva, nada
 * T2 formato (fmt): números sin ceros de sobra, listas en una línea, listas anidadas sin error («Array to string»)
 * T3 solo admin en el servidor (Gate en los dos controladores, con su import) y los dos usan TradeConfigView
 * T4 un botón ⚙ por operación, abiertas y cerradas, en Paper y en Trading (antes: dos en abiertas de Trading, ninguno
 *    en cerradas); solo con @can; un solo JavaScript para las dos páginas
 * T5 sin copia congelada se muestra la config viva y se dice; la tarjeta (estrellas, etiquetas, Edge) es la del Historial
 * T6 p174 (D-106): PnL flotante, lugar en la barra SL → TP (largos y cortos), precio del mejor / peor punto, duración y
 *    SL original (Real lo guarda; Paper lo calcula, salvo SL ensanchado por volatilidad)
 * T7 p174: abierta y cerrada se ven distintas (insignia, PnL flotante / resultado neto, «hasta ahora» / dinero final);
 *    las cuentas se leen sin sus claves; el mejor / peor punto solo en Paper; el error de la orden en Real
 * PHP puro. Uso: php tests/Forensic/trade_config_modal_test.php (desde la raíz)
 */
declare(strict_types=1);

$root = getcwd();
spl_autoload_register(function (string $c) use ($root): void {
    $f = $root . '/app/' . str_replace('\\', '/', substr($c, 4)) . '.php';
    if (str_starts_with($c, 'App\\') && is_file($f)) {
        require $f;
    }
});
$read = fn (string $p) => (string) @file_get_contents("{$root}/{$p}");
$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' && ! $ok ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
$V = App\Services\TradeConfigView::class;

$snap = ['sl_pct' => '2', 'tp_pct' => 6, 'be_pct' => null, 'trailing_mode' => 'atr', 'allowed_regimes' => ['TRENDING'],
         'strategy_code' => 'x', 'signal_sl_pct' => 1, 'only_snapshot' => 1,
         'strategy_config' => ['fast' => 9, 'slow' => 21]];
$cur = ['sl_pct' => 2.0, 'tp_pct' => 7, 'be_pct' => 0, 'trailing_mode' => 'atr', 'allowed_regimes' => ['TRENDING', 'VOLATILE'],
        'strategy_code' => 'y', 'signal_sl_pct' => 2,
        'strategy_config' => ['fast' => 9.0, 'slow' => 34, 'atr' => 14]];
$d = $V::diff($snap, $cur);
$check('T1 cambios: TP, BE (null → 0), regímenes y parámetros; no SL «2» = 2.0, ni código/señal, ni claves de un solo lado',
    array_keys($d) === ['tp_pct', 'be_pct', 'allowed_regimes', 'strategy_config.slow', 'strategy_config.atr']
    && $d['be_pct'] === ['old' => null, 'new' => 0] && $d['strategy_config.atr'] === ['old' => null, 'new' => 14]
    && $V::diff($snap, []) === [] && $V::diff($snap, $snap) === [], $d);

$check('T2 formato: 2.5000 → 2.5, 3.0 → 3, listas en una línea, anidadas como JSON, sin error',
    $V::fmt(2.5) === '2.5' && $V::fmt('3.0') === '3' && $V::fmt(null) === '—' && $V::fmt(true) === 'sí'
    && $V::fmt(['TRENDING', 'VOLATILE']) === 'TRENDING, VOLATILE' && $V::fmt([['a' => 1]]) === '[{"a":1}]'
    && $V::fmt(['k' => 'v']) === '{"k":"v"}' && $V::decode('{"a":1}') === ['a' => 1] && $V::decode(null) === []
    && $V::decode('') === [] && $V::decode(['b' => 2]) === ['b' => 2]);

$pc = $read('app/Http/Controllers/PaperTradingController.php');
$tc = $read('app/Http/Controllers/TradingController.php');
$authOk = fn (string $src, string $mod) => str_contains($src, 'use Illuminate\Support\Facades\Gate;')
    && (bool) preg_match('/public function tradeConfig\(int \$trade\)\s*\{\s*Gate::authorize\(\'viewAnalysisTools\'\);\s*\$data = \\\\App\\\\Services\\\\TradeConfigView::load\(\'' . $mod . '\', \$trade\);/', $src)
    && ! str_contains($src, 'function diffSnapshot');
$routes = $read('routes/web.php');
$check('T3 solo admin en el servidor (Gate importado en los dos controladores) y una sola lógica (TradeConfigView)',
    $authOk($pc, 'paper') && $authOk($tc, 'real')
    && str_contains($routes, "Route::get('/trades/{trade}/config', [PaperTradingController::class, 'tradeConfig'])->name('trade-config');")
    && str_contains($routes, "Route::get('/trades/{trade}/config',       [TradingController::class, 'tradeConfig'])->name('trade-config');"));

$pv = $read('resources/views/paper-trading/index.blade.php');
$tv = $read('resources/views/trading/index.blade.php');
$btn = $read('resources/views/trades/_config_button.blade.php');
$sec = fn (string $v, string $a, string $b) => ($i = strpos($v, $a)) !== false && ($j = strpos($v, $b, $i)) !== false ? substr($v, $i, $j - $i) : '';
$tOpen = $sec($tv, '@foreach ($openTrades as $trade)', '@endforeach');
$tClosed = $sec($tv, '@foreach ($closedTrades as $trade)', '@endforeach');
$check('T4 un ⚙ por operación (abiertas y cerradas, Paper y Trading), solo con @can; un solo JavaScript',
    substr_count($pv, "@include('trades._config_button', ['id' => \$trade->id, 'module' => 'paper'])") === 2
    && substr_count($tOpen, "@include('trades._config_button'") === 1 && substr_count($tClosed, "@include('trades._config_button'") === 1
    && ! str_contains($tv . $pv, 'onclick="showTradeConfig(')
    && str_starts_with(trim(preg_replace('/\{\{--.*?--\}\}/s', '', $btn)), "@can('viewAnalysisTools')") && str_contains($btn, '@endcan')
    && substr_count($pv, "@include('trades._config_modal_js')") === 1 && substr_count($tv, "@include('trades._config_modal_js')") === 1
    && ! str_contains($pv . $tv, 'async function showTradeConfig')
    && str_contains($read('resources/views/trades/_config_modal_js.blade.php'), "TRADE_CONFIG_URL[module].replace('__ID__', encodeURIComponent(id))"));

$svc = $read('app/Services/TradeConfigView.php');
$modal = $read('resources/views/trades/_config_modal.blade.php');
$check('T5 sin copia: config viva y se avisa; tarjeta del Historial (cardFor); responsive',
    str_contains($svc, '$missing = $snapshot === [];') && str_contains($svc, "'diff' => \$missing ? [] : self::diff(\$snapshot, \$current),")
    && str_contains($svc, '$card = SavedBacktests::cardFor(')
    && str_contains($modal, "{{ \$snapshot_missing ? 'Configuración (sin copia congelada: la actual del Historial)' : 'Configuración congelada al abrir' }}")
    && str_contains($modal, "\$rating = \$card['rating'] ?? null;") && str_contains($modal, '@media (max-width: 640px)')
    && ! str_contains($modal, 'implode(\', \', $v)'));

$f = $V::floating('long', 100.0, 103.0, 2.0);
$fs = $V::floating('short', 100.0, 103.0, 2.0);
$o = fn (array $a) => (object) $a;
$check('T6 flotante, barra (largo y corto), mejor/peor, duración y SL original',
    $f === ['price' => 103.0, 'pct' => 3.0, 'usdt' => 6.0] && $fs === ['price' => 103.0, 'pct' => -3.0, 'usdt' => -6.0]
    && $V::floating('long', 100.0, null, 2.0) === null
    && $V::trackPos(97.0, 109.0, 100.0) === 25.0 && $V::trackPos(103.0, 91.0, 100.0) === 25.0   // corto: SL arriba, TP abajo
    && $V::trackPos(97.0, 109.0, 120.0) === 100.0 && $V::trackPos(97.0, 109.0, 90.0) === 0.0 && $V::trackPos(null, 109.0, 100.0) === null
    && abs($V::priceAt('long', 100.0, 7.4) - 107.4) < 1e-9 && abs($V::priceAt('short', 100.0, -0.9) - 100.9) < 1e-9
    && $V::duration('2026-12-20 14:00:00', '2026-12-21 02:05:00') === '12 h 05 m' && $V::duration('2026-12-20 14:00:00', '2026-12-22 17:30:00') === '2 d 3 h'
    && $V::duration('2026-12-20 14:00:00', '2026-12-20 14:45:59') === '45 m' && $V::duration(null) === null
    && $V::originalSl('real', $o(['sl' => 100.0, 'original_sl' => 97.0]), []) === 97.0
    && $V::originalSl('real', $o(['sl' => 97.0, 'original_sl' => 97.0]), []) === null
    && abs($V::originalSl('paper', $o(['sl' => 100.0, 'entry_price' => 100.0, 'side' => 'long']), ['sl_pct' => 3]) - 97.0) < 1e-9
    && abs($V::originalSl('paper', $o(['sl' => 100.0, 'entry_price' => 100.0, 'side' => 'short']), ['sl_pct' => 3]) - 103.0) < 1e-9
    && $V::originalSl('paper', $o(['sl' => 100.0, 'entry_price' => 100.0, 'side' => 'long', 'vol_widened' => true]), ['sl_pct' => 3]) === null
    && $V::originalSl('paper', $o(['sl' => 97.0, 'entry_price' => 100.0, 'side' => 'long']), ['sl_pct' => 3]) === null,
    [$f, $fs, $V::duration('2026-12-20 14:00:00', '2026-12-21 02:05:00')]);

$check('T7 abierta y cerrada distintas; cuentas sin claves; mejor/peor solo Paper; error de la orden en Real',
    str_contains($modal, '<span class="st open"><i></i>') && str_contains($modal, '<span class="st closed">CERRADA{{ $duration ? \' · duró \' . $duration : \'\' }}</span>')
    && str_contains($modal, 'PnL flotante (precio actual, sin costos)') && str_contains($modal, '<div class="lbl">Resultado neto</div>')
    && str_contains($modal, "{{ \$open ? 'Dinero hasta ahora' : 'Dinero' }}") && str_contains($modal, "{{ \$open ? 'Niveles ahora' : 'Niveles' }}")
    && str_contains($svc, "->first(['id', 'broker', 'account_type', 'label'])") && ! preg_match('/->api_(key|secret)\b|[\'"]api_(key|secret)[\'"]/', $svc . $modal)
    && str_contains($modal, '$best = $isReal ? null : $num($t->max_profit_pct ?? null);')
    && str_contains($modal, "@if(\$isReal && ! empty(\$t->error_message))")
    && str_contains($svc, "'live' => self::floating((string) \$trade->side, (float) \$trade->entry_price, \$price, (float) (\$trade->size ?? 0)),")
    && str_contains($svc, '$price = $isOpen ? self::livePrice((string) $trade->symbol) : null;'));

echo $fails === 0 ? "TODO OK\n" : "{$fails} FALLOS\n";
exit($fails === 0 ? 0 : 1);
