<?php
/**
 * D-58 (p103, C5-03) y D-89 (p153): resultados de la búsqueda de configuraciones.
 * A. Puro: solo se muestran (y se pueden crear) las configuraciones con retorno total ≥ +16 % en los 24 meses (D-89;
 *    antes +5 %) y cada moneda ganadora con 45 operaciones o más (antes 30), medido
 *    con summarize() igual que el historial (suma mensual de las monedas; por moneda en el modo por moneda).
 * B. Cableado (estático): results() filtra todas las búsquedas (también las ya hechas) sin aviso; creatable() rechaza
 *    lo que no se muestra; el texto de «Resultados de búsqueda» (p145) dice lo cierto
 *    (la prueba final cuenta en el total y no se le exige ganar) y ya no dice que «no eligió ni aceptó».
 * PHP puro, sin Laravel. Uso: cd <raíz del proyecto> && php tests/Forensic/search_min_return_test.php
 */
declare(strict_types=1);

$root = getcwd();
$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};

require "{$root}/app/Helpers/RatingHelper.php";
require "{$root}/app/Support/SearchLabels.php";   // p139: summarize() da la racha de meses en negativo
require "{$root}/app/Support/SearchFocuses.php";   // p185 (D-114): Win rate y Drawdown bajo sin el +16 %
require "{$root}/app/Services/ParamSearchService.php";
$S = 'App\Services\ParamSearchService';
$ok = defined("{$S}::MIN_TOTAL_RETURN_PCT") && defined("{$S}::MIN_TRADES") && method_exists($S, 'passesMinReturn')
    && method_exists($S, 'passesMinTrades') && method_exists($S, 'meetsMinimums') && method_exists($S, 'belowMinimums');
$check('A0: existen MIN_TOTAL_RETURN_PCT, MIN_TRADES, passesMinReturn, passesMinTrades, meetsMinimums y belowMinimums', $ok);
if ($ok) {
    $check('A1: los mínimos son +16 % y 45 operaciones (D-89)', $S::MIN_TOTAL_RETURN_PCT === 16.0 && $S::MIN_TRADES === 45,
        [$S::MIN_TOTAL_RETURN_PCT, $S::MIN_TRADES]);
    foreach ([[16.0, true], [16.01, true], [38.2, true], [15.99, false], [5.0, false], [0.0, false], [-12.0, false]] as [$ret, $want]) {
        $check("A2: retorno 24 m {$ret} % -> " . ($want ? 'se muestra' : 'no se muestra'),
            $S::passesMinReturn(['total_return_pct' => $ret]) === $want);
    }
    $check('A3: sin dato de retorno: no se muestra', $S::passesMinReturn([]) === false);
    // con summarize(): la suma mensual de las monedas sobrevivientes, como el historial
    $svc = (new ReflectionClass($S))->newInstanceWithoutConstructor();
    $row = ['survivors' => ['BTCUSDT', 'ETHUSDT'], 'symbols' => [
        'BTCUSDT' => ['m' => [6.0, 6.5, 2.5], 'n' => 45, 'wins' => 20, 'gp' => 10, 'gl' => 5, 'wr' => 50, 'sharpe' => 1, 'pf' => 2, 'dd' => 4],
        'ETHUSDT' => ['m' => [0.5, 0.5, -0.1], 'n' => 52, 'wins' => 15, 'gp' => 8, 'gl' => 6, 'wr' => 43, 'sharpe' => 1, 'pf' => 1.3, 'dd' => 6],
        'SOLUSDT' => ['m' => [-9.0, -9.0, -9.0], 'n' => 30, 'wins' => 5, 'gp' => 1, 'gl' => 9, 'wr' => 17, 'sharpe' => -1, 'pf' => 0.1, 'dd' => 20],
    ]];
    $sum = $svc->summarize($row, ['BTCUSDT', 'ETHUSDT']);
    $check('A4: summarize suma los meses de las monedas que quedan (+15,9 %): no llega a +16 %',
        abs($sum['total_return_pct'] - 15.9) < 1e-9 && $S::passesMinReturn($sum) === false, $sum['total_return_pct']);
    $row['symbols']['ETHUSDT']['m'][2] = 0.0;
    $check('A5: con +16,0 % justo sí se muestra', $S::passesMinReturn($svc->summarize($row, ['BTCUSDT', 'ETHUSDT'])));
    // D-89: operaciones de cada moneda ganadora (SOL no ganó: sus 30 no cuentan)
    $check('A6: ganadoras con 45 y 52 operaciones: llega', $S::passesMinTrades($row));
    $row44 = $row; $row44['symbols']['BTCUSDT']['n'] = 44;
    $check('A7: una ganadora con 44 operaciones (búsqueda anterior, mínimo 30): no llega', ! $S::passesMinTrades($row44));
    $check('A8: sin ganadoras no se exige (no se puede crear igual)', $S::passesMinTrades(['survivors' => [], 'symbols' => []]));
    // por temporalidad la fila se resume con TODAS sus monedas (rowSymbols): sin SOL para medir solo los mínimos
    unset($row['symbols']['SOLUSDT'], $row44['symbols']['SOLUSDT']);
    $row44['id'] = 'b'; $row['id'] = 'a'; $low = $row; $low['id'] = 'c'; $low['symbols']['BTCUSDT']['m'] = [1.0, 1.0, 1.0];
    $check('A9: belowMinimums: las filas bajo cualquiera de los dos mínimos (y solo esas)',
        $svc->belowMinimums(['rows' => [$row, $row44, $low]]) === ['b', 'c'], $svc->belowMinimums(['rows' => [$row, $row44, $low]]));
    $check('A10: meetsMinimums = retorno y operaciones', $svc->meetsMinimums($row) && ! $svc->meetsMinimums($row44) && ! $svc->meetsMinimums($low));
}

// B. Cableado
$svcSrc = (string) file_get_contents("{$root}/app/Services/ParamSearchService.php");
$ctl = (string) file_get_contents("{$root}/app/Http/Controllers/ParamSearchController.php");
$view = (string) file_get_contents("{$root}/resources/views/param-search/board.blade.php");   // p145 (D-86)
$check('B1: las filas por debajo del mínimo se saltan (todas las búsquedas, sin aviso; ParamSearchService::displayRows)',
    str_contains($svcSrc, "\$summary = \$this->summarize(\$row, self::rowSymbols(\$row));\n            // D-89: bajo los mínimos: no se muestra. p185 (D-114): Win rate y Drawdown bajo, sin el +16 % y con PF ≥ 1,2\n            if (! (self::passesMinReturn(\$summary) || SearchFocuses::relaxed(\$summary, \$row)) || ! self::passesMinTrades(\$row)) {\n                continue;"));
$check('B2: creatable() rechaza lo que no se muestra (no se crea por un id directo)',
    str_contains($svcSrc, "public function creatable(ParamSearchRun \$run, array \$row): bool\n    {\n        return \$this->meetsMinimums(\$row) && self::creatableRule(\$row);"));
$check('B3: meetsMinimums usa las monedas de la fila, summarize() y las operaciones de las ganadoras',
    str_contains($svcSrc, "return (self::passesMinReturn(\$summary) || SearchFocuses::relaxed(\$summary, \$row)) && self::passesMinTrades(\$row);"));   // p185
$check('B6: el texto ya no dice que la prueba final «no eligió ni aceptó»',
    ! str_contains($view, 'no eligió ni aceptó') && ! str_contains($view, 'que no eligieron ni aceptaron')
    && ! str_contains($view, 'la prueba final solo se muestra.'));
$check('B7: el texto dice qué se evalúa: ganar al elegir y en la validación, el total, y la prueba final sin exigirle ganar',
    str_contains($view, 'Solo se guardan y aparecen las que ganan al elegir y en la validación') && str_contains($view, 'o más</b> en el total de 24 meses')
    && str_contains($view, 'prueba final (que cuenta en el total, pero no se le exige ganar)'));
$check('B8: los mínimos de la pantalla salen de las mismas constantes del servidor',
    str_contains($view, '+{{ \App\Services\ParamSearchService::MIN_TOTAL_RETURN_PCT }} % o más</b>')
    && str_contains($view, '{{ \App\Services\ParamSearchService::MIN_TRADES }} o más operaciones</b> en cada moneda ganadora'));
$modal = (string) file_get_contents("{$root}/resources/views/param-search/_modal.blade.php");
$sum = (string) file_get_contents("{$root}/app/Support/SearchResultSummary.php");
$py = (string) file_get_contents("{$root}/python-engine/cli/param_search.py");
$stg = (string) file_get_contents("{$root}/python-engine/cli/staged_search.py");
$check('B9: el mismo mínimo en todos lados: motor (guardar), resumen del aviso, modal y etapa 1 (60 % de 45)',
    str_contains($py, 'MIN_TRADES = 45 ') && str_contains($py, 'MIN_TOTAL_RETURN_PCT = 16.0 ')
    && str_contains($sum, 'public const MIN_TRADES = 45;') && str_contains($stg, 'STAGE_MIN_TRADES = 27 ')
    && str_contains($ctl, "'min_trades' => ParamSearchService::MIN_TRADES]")
    && str_contains($modal, '+{{ \App\Services\ParamSearchService::MIN_TOTAL_RETURN_PCT }} % o más en los 24 meses')
    && ! str_contains($modal, '+5 %') && str_contains($sum, 'ninguna llega a +16 % en 24 meses'));

echo "\nRESULTADO: " . ($fails === 0 ? 'TODO OK' : "{$fails} FALLO(S)") . "\n";
exit($fails === 0 ? 0 : 1);
