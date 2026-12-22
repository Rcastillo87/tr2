<?php
/**
 * p145 (D-86, dueño 05-dic): «Resultados de búsqueda»: los resultados de todas las búsquedas juntos, para comparar por
 * estrategia, moneda y temporalidad y decidir cuál usar. Reemplaza la página de cada búsqueda y «Búsquedas de esta
 * estrategia».
 * O orden único (también en la lista de cada búsqueda): retorno ↓, consistencia ↓, PF ↓, menor caída ↑, estrellas ↓.
 * A armado (puro, sin base): la búsqueda más reciente de cada estrategia + temporalidad + moneda manda; filas de varias
 *   monedas enteras; filtros por estrategia, moneda y temporalidad; sin repetidas; solo lo que se puede crear;
 *   antigüedad (< 1 mes, 1–3 meses, > 3 meses); listas de los selectores.
 * W cableado: rutas, la página vieja redirige filtrada, Estrategias enlaza filtrada, «Volver», pantalla.
 * Uso: cd <raíz del proyecto> && php tests/Forensic/search_board_test.php
 * Antes del parche: FALLAN todas.
 */
declare(strict_types=1);

$root = getcwd();
$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
$read = fn (string $p) => (string) @file_get_contents("{$root}/{$p}");

require_once "{$root}/app/Support/SearchResultSummary.php";
$S = \App\Support\SearchResultSummary::class;
if (method_exists($S, 'compareRows')) {
    $r = fn ($id, $ret, $cons, $pf, $dd, $rt = 3.0) => ['id' => $id, 'summary' => ['total_return_pct' => $ret, 'consist_pct' => $cons,
        'profit_factor' => $pf, 'max_drawdown_floating_pct' => $dd, 'rating' => $rt]];
    $t = fn (array $row, float $test) => $row + ['test' => ['ret' => $test]];
    // p176 (D-107): más ganancia en la prueba final ↓ → retorno ↓ → estrellas ↓ → consistencia ↓ → menor caída
    $list = [$t($r('a', 20, 70, 1.3, 10), 2), $t($r('b', 30, 95, 1.1, 20, 3.0), 1), $t($r('c', 30, 80, 1.1, 20, 4.0), 1),
             $t($r('d', 30, 90, 1.5, 20, 4.0), 1), $t($r('e', 30, 90, 1.5, 12, 4.0), 1), $t($r('g', 90, 90, 3.0, 5, 5.0), -4)];
    usort($list, [$S, 'compareRows']);
    $check('O1: la que más ganó en la prueba final primero (a: +2 aunque su retorno total sea menor); empates: retorno ↓, estrellas ↓, consistencia ↓, menor caída ↑',
        array_column($list, 'id') === ['a', 'e', 'd', 'c', 'b', 'g'], array_column($list, 'id'));
    $noTest = [['id' => 'sin', 'summary' => ['total_return_pct' => 99, 'rating' => 5]] , $t($r('neg', 10, 50, 1.0, 9), -0.5)];
    usort($noTest, [$S, 'compareRows']);
    $check('O1b: sin prueba final va al final, incluso detrás de una que perdió en ella', array_column($noTest, 'id') === ['neg', 'sin'], array_column($noTest, 'id'));
    $old = [['id' => 'x', 'summary' => ['total_return_pct' => 10, 'consist_pct' => 50, 'profit_factor' => 1.2, 'max_drawdown_pct' => 5, 'rating' => 3]],
            ['id' => 'y', 'summary' => ['total_return_pct' => 10, 'consist_pct' => 50, 'profit_factor' => 1.2, 'max_drawdown_pct' => 9, 'rating' => 3]]];
    usort($old, [$S, 'compareRows']);
    $check('O2: búsquedas anteriores a p141 (sin caída flotante): la de cierres', array_column($old, 'id') === ['x', 'y']);
} else {
    $check('O0: existe SearchResultSummary::compareRows', false);
}
$ctl = $read('app/Http/Controllers/ParamSearchController.php');
$check('O3: un solo orden (p149: la lista de cada búsqueda ya no existe; solo «Resultados de búsqueda»)',
    ! str_contains($ctl, 'public function results(') && ! str_contains($ctl, 'FOCUS_SORT'));

$file = "{$root}/app/Services/SearchResultsBoard.php";
if (is_file($file)) {
    require_once "{$root}/app/Support/SearchPeriodLabels.php";
    require_once $file;
    $B = \App\Services\SearchResultsBoard::class;
    $now = new DateTimeImmutable('2026-12-05T12:00:00Z');
    $row = fn ($id, $iv, $sym, $ret, $surv = null, $creatable = true, $cons = 70) => ['id' => $id, 'interval' => $iv, 'symbol' => $sym,
        'survivors' => $surv ?? [$sym], 'creatable' => $creatable, 'cfg' => [],
        'summary' => ['total_return_pct' => $ret, 'consist_pct' => $cons, 'profit_factor' => 1.3, 'max_drawdown_floating_pct' => 10,
                      'rating' => 3, 'total_trades' => 100, 'max_drawdown_pct' => 8]];
    $run = fn ($id, $sid, $name, $ivs, $syms, $at, $rows, $mode = 'symbol') => ['id' => $id, 'strategy_id' => $sid, 'strategy' => $name,
        'intervals' => $ivs, 'search_symbols' => $syms, 'at' => $at, 'mode' => $mode, 'outdated' => false, 'months' => 24, 'version' => 4,
        'period' => null, 'changed' => [], 'rows' => $rows];
    // de la más nueva a la más vieja
    $runs = [
        $run(41, 1, 'FSupertrend', ['60'], ['ETHUSDT', 'BTCUSDT'], '2026-12-05T10:00:00Z',
             [$row('r1', '60', 'ETHUSDT', 48.2), $row('r2', '60', 'BTCUSDT', 22.5), $row('r3', '60', 'ETHUSDT', 48.2), $row('r4', '60', 'BTCUSDT', 3, null, false)]),
        $run(30, 1, 'FSupertrend', ['60', '240'], ['ETHUSDT', 'SOLUSDT'], '2026-10-20T10:00:00Z',
             [$row('o1', '60', 'ETHUSDT', 90), $row('o2', '60', 'SOLUSDT', 18), $row('o3', '240', 'ETHUSDT', 12),
              $row('m1', '240', null, 31, ['ETHUSDT', 'SOLUSDT'])], 'interval'),
        $run(22, 2, 'Cruce', ['240'], ['ETHUSDT', 'BTCUSDT'], '2026-08-01T10:00:00Z',
             [$row('c1', '240', null, 35.7, ['ETHUSDT', 'BTCUSDT'])], 'interval'),
    ];
    $all = $B::assemble($runs, [], $now);
    $ids = array_column($all['rows'], 'id');
    $check('A1: la búsqueda más reciente manda: la #41 reemplaza a la #30 en ETHUSDT 1h (o1 no sale aunque rinda más)',
        in_array('r1', $ids, true) && ! in_array('o1', $ids, true), $ids);
    $check('A2: lo que la búsqueda nueva no volvió a probar sigue: SOLUSDT 1h y ETHUSDT 4h de la #30',
        in_array('o2', $ids, true) && in_array('o3', $ids, true), $ids);
    $check('A3: fila de varias monedas entera, con sus monedas', in_array('m1', $ids, true)
        && $all['rows'][array_search('m1', $ids, true)]['coins'] === ['ETHUSDT', 'SOLUSDT']);
    $check('A4: solo lo que se puede crear (r4 no) y sin repetidas (r3 = r1: una vez, anotada)', ! in_array('r4', $ids, true)
        && ! in_array('r3', $ids, true) && $all['rows'][array_search('r1', $ids, true)]['dups'] === ['r3']);
    $check('A5: en el orden único (retorno ↓)', $ids === ['r1', 'c1', 'm1', 'r2', 'o2', 'o3'], $ids);
    $ages = array_column($all['rows'], 'age', 'id');
    $check('A6: antigüedad: hoy = vigente, 46 días = 1 a 3 meses, 126 días = más de 3 meses',
        $ages['r1'] === 'fresh' && $ages['o2'] === 'aging' && $ages['c1'] === 'stale'
        && $all['rows'][array_search('c1', $ids, true)]['age_days'] === 126, $ages);
    $f = $B::assemble($runs, ['strategy' => 1], $now);
    $check('A7: filtro por estrategia (la lista de estrategias del selector sigue completa)',
        ! in_array('c1', array_column($f['rows'], 'id'), true) && $f['strategies'] === [2 => 'Cruce', 1 => 'FSupertrend'], $f['strategies']);
    $g = $B::assemble($runs, ['symbol' => 'SOLUSDT'], $now);
    $check('A8: filtro por moneda: las de una moneda y las de varias que la incluyen', array_column($g['rows'], 'id') === ['m1', 'o2'],
        array_column($g['rows'], 'id'));
    $h = $B::assemble($runs, ['interval' => '240', 'symbol' => 'ETHUSDT'], $now);
    $check('A9: filtros combinados (temporalidad + moneda)', array_column($h['rows'], 'id') === ['c1', 'm1', 'o3'], array_column($h['rows'], 'id'));
    $check('A10: selectores: monedas y temporalidades de lo que se muestra', $all['symbols'] === ['BTCUSDT', 'ETHUSDT', 'SOLUSDT']
        && array_values(array_unique($all['intervals'])) === $all['intervals'] && count($all['intervals']) === 2, [$all['symbols'], $all['intervals']]);
    $bsrc = $read('app/Services/SearchResultsBoard.php');
    $check('A11: estrategias pausadas fuera; solo búsquedas terminadas', str_contains($bsrc, "->whereHas('strategy', fn (\$q) => \$q->where('active', true))")
        && str_contains($bsrc, "->where('status', 'done')"));
} else {
    $check('A0: existe App\Services\SearchResultsBoard', false);
}

$routes = $read('routes/web.php');
$check('W1: rutas de la pantalla y sus datos (en Estrategias: solo administración)',
    str_contains($routes, "Route::get('/resultados', [\\App\\Http\\Controllers\\ParamSearchController::class, 'board'])->name('search.board');")
    && str_contains($routes, "Route::get('/resultados/datos', [\\App\\Http\\Controllers\\ParamSearchController::class, 'boardData'])->name('search.board.data');"));
$check('W2: la página vieja de una búsqueda lleva a «Resultados» filtrada por su estrategia',
    str_contains($ctl, "return redirect()->route('strategies.search.board', ['strategy' => \$run->strategy_id]);")
    && ! is_file("{$root}/resources/views/param-search/show.blade.php"));
$check('W3: filtros validados (estrategia número, moneda en mayúsculas, temporalidad conocida)',
    str_contains($ctl, "'symbol'   => 'nullable|string|max:20|regex:/^[A-Z0-9]+$/',")
    && str_contains($ctl, "'interval' => 'nullable|string|in:' . implode(',', ParamSearchService::INTERVALS),"));
$chip = $read('resources/views/param-search/_chip.blade.php');
$idx = $read('resources/views/strategies/index.blade.php');
$check('W4: Estrategias: el estado de la búsqueda abre «Resultados» filtrada por esa estrategia; botón general arriba',
    str_contains($chip, "route('strategies.search.board', ['strategy' => \$sbRun->strategy_id])")
    && str_contains($idx, "route('strategies.search.board') }}\"") && str_contains($idx, '📊 Resultados de búsqueda'));
$check('W5: «← Volver» desde el backtest regresa a «Resultados»', str_contains($read('app/Support/ReturnLink.php'), "'/strategies/resultados' => '← Volver a Resultados',"));
$v = $read('resources/views/param-search/board.blade.php');
$check('W6: filtros estrategia / moneda / temporalidad en la dirección', str_contains($v, 'id="fStrategy"') && str_contains($v, 'id="fSymbol"')
    && str_contains($v, 'id="fInterval"') && str_contains($v, "\$('fStrategy').onchange = e => go({ strategy: e.target.value });"));
$check('W7: bandera de antigüedad (punto y borde de la fila naranja / rojo) y su leyenda',
    // p159: tarjeta del Historial: borde izquierdo de color (param-search._cards) y punto en la columna «Búsqueda»
    str_contains($v, '<div class="hb-row ${r.age || \'fresh\'}') && str_contains($v, '<span class="hb-dot" style="background:${AGE_COLOR[r.age] || AGE_COLOR.fresh}">')
    && str_contains($read('resources/views/param-search/_cards.blade.php'), '.hb-row.aging { border-left-color: #F59E0B; }') && str_contains($v, 'más de 3 meses.'));
$check('W8: búsquedas en cola o en curso arriba, con avance y «Cancelar»', str_contains($v, '<div id="sbActive" class="mb-3"></div>')
    && str_contains($v, "data-cancel=\"\${s.id}\"") && str_contains($v, "URL_CANCEL.replace('__RUN__', id)"));
$check('W9: crear en el historial: una petición por búsqueda con sus filas', str_contains($v, "picked.forEach(r => (byRun[r.run_id] ??= []).push(r));")
    && str_contains($v, "URL_CREATE.replace('__RUN__', run)") && str_contains($v, 'rows: list.map(r => r.id)'));
$check('W10: fila de varias monedas: detalle por moneda desplegable', str_contains($v, '▸') && str_contains($v, 'detalle por moneda')
    && str_contains($v, "Object.entries(r.detail || {}).filter(([s]) => r.coins.includes(s))"));
$check('W11: el orden se explica en la pantalla', str_contains($v, 'Orden: primero las que <b>más ganaron en la prueba final</b> (los meses más recientes) · luego retorno total · estrellas · consistencia · menor caída.'));

echo "\nRESULTADO: " . ($fails === 0 ? 'TODO OK' : "{$fails} FALLA(N)") . "\n";
exit($fails === 0 ? 0 : 1);
