<?php
/**
 * p146 (D-86, dueño 05-dic): borrar resultados de búsqueda sin perder la trazabilidad.
 * P puras (sin base): monedas de una fila, «la búsqueda nueva la vuelve a probar», quitar filas del JSON (con su
 *   estado de crear), registro de auditoría, agrupado para el aviso.
 * O el backtest creado guarda la foto de lo que mostraba la búsqueda y el Historial la describe; «resultado borrado».
 * C controlador: borrar seleccionadas; aviso antes de ejecutar; «Sí, borrar y ejecutar» borra DESPUÉS de encolar y
 *   solo lo de esa estrategia; «Buscar en todas» solo de las encoladas; borrar una búsqueda entera también registra.
 * V pantallas: seleccionar las del filtro, «Borrar seleccionadas», confirmación; ventana de 3 botones al ejecutar.
 * Uso: cd <raíz del proyecto> && php tests/Forensic/search_cleaner_test.php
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

$file = "{$root}/app/Services/SearchResultsCleaner.php";
if (is_file($file)) {
    require_once $file;
    $C = \App\Services\SearchResultsCleaner::class;
    $one = ['id' => 'a', 'interval' => '60', 'symbol' => 'ETHUSDT', 'survivors' => ['ETHUSDT'], 'cfg' => ['sl_pct' => 1.5]];
    $many = ['id' => 'b', 'interval' => '240', 'symbol' => null, 'survivors' => ['BTCUSDT', 'ETHUSDT'], 'cfg' => []];
    $check('P1: monedas de la fila: la suya (por moneda) o las que quedan (varias)', $C::coins($one) === ['ETHUSDT'] && $C::coins($many) === ['BTCUSDT', 'ETHUSDT']);
    $check('P2: la búsqueda nueva la vuelve a probar: misma temporalidad y al menos una de sus monedas',
        $C::matches($one, ['ETHUSDT', 'SOLUSDT'], ['60', '240']) && ! $C::matches($one, ['ETHUSDT'], ['240'])
        && ! $C::matches($one, ['BTCUSDT'], ['60']) && $C::matches($many, ['ETHUSDT'], ['240']));
    $results = ['version' => 4, 'rows' => [$one, $many, ['id' => 'c', 'interval' => '60']], 'created' => ['a' => ['status' => 'done', 'backtest_id' => 812], 'c' => ['status' => 'error']],
                'months' => [1, 2]];
    [$new, $removed] = $C::removeRows($results, ['a', 'zz']);
    $check('P3: quita solo esas filas (las que no existen se ignoran); el resto de la búsqueda queda igual',
        array_column($new['rows'], 'id') === ['b', 'c'] && array_column($removed, 'id') === ['a'] && $new['months'] === [1, 2] && $new['version'] === 4);
    $check('P4: su estado de «crear» sale de created y queda como pista en removed_created',
        ! isset($new['created']['a']) && $new['removed_created']['a']['backtest_id'] === 812 && isset($new['created']['c']));
    $shown = ['id' => 'a', 'symbol' => 'ETHUSDT', 'survivors' => ['ETHUSDT'], 'labels' => ['gain'], 'created' => ['status' => 'done', 'backtest_id' => 812],
              'summary' => ['total_return_pct' => 48.2, 'consist_pct' => 83.0, 'profit_factor' => 1.62, 'max_drawdown_floating_pct' => 14.1,
                            'total_trades' => 212, 'rating' => 4.2, 'monthly' => [1, 2, 3]]];
    $e = $C::auditEntry(['id' => 41, 'strategy_id' => 7, 'strategy' => 'FSupertrend', 'at' => '2026-12-05T10:00:00+00:00'], $one, $shown, 3, 'selection');
    $m = json_decode($e['metrics'], true);
    $check('P5: el registro guarda quién, por qué, búsqueda, fila, estrategia, temporalidad, monedas, métricas, etiquetas, configuración y su backtest',
        $e['user_id'] === 3 && $e['reason'] === 'selection' && $e['run_id'] === 41 && $e['row_id'] === 'a' && $e['strategy_id'] === 7
        && $e['strategy_name'] === 'FSupertrend' && $e['interval'] === '60' && json_decode($e['symbols'], true) === ['ETHUSDT']
        && $m['total_return_pct'] === 48.2 && $m['labels'] === ['gain'] && ! isset($m['monthly'])
        && json_decode($e['cfg'], true) === ['sl_pct' => 1.5] && $e['backtest_id'] === 812 && $e['run_at'] === '2026-12-05T10:00:00+00:00', $e);
    $e2 = $C::auditEntry(['id' => 41], $many, null, null, 'before_run');
    $check('P6: fila que no se mostraba: igual queda registrada (sin métricas ni backtest)', $e2['metrics'] === null && $e2['backtest_id'] === null
        && json_decode($e2['symbols'], true) === ['BTCUSDT', 'ETHUSDT'] && $e2['reason'] === 'before_run');
    $threw = false;
    try {
        (new ReflectionClass($C))->newInstanceWithoutConstructor()->deleteRows([], 1, 'porque sí');
    } catch (InvalidArgumentException $x) {
        $threw = true;
    }
    $check('P7: solo motivos conocidos (selección, antes de ejecutar, rebuscar; p149: tapada, pausada; p153: bajo_minimo)', $threw && $C::REASONS === ['selection', 'before_run', 'rebuscar', 'tapada', 'pausada', 'bajo_minimo']);
    $g = $C::groupPrevious([
        ['run' => 41, 'row' => 'a', 'strategy' => 'FS', 'interval' => '60', 'coins' => ['ETHUSDT'], 'run_at' => 'x'],
        ['run' => 41, 'row' => 'b', 'strategy' => 'FS', 'interval' => '60', 'coins' => ['ETHUSDT'], 'run_at' => 'x'],
        ['run' => 30, 'row' => 'c', 'strategy' => 'FS', 'interval' => '60', 'coins' => ['ETHUSDT'], 'run_at' => 'y'],
        ['run' => 30, 'row' => 'd', 'strategy' => 'FS', 'interval' => '60', 'coins' => ['BTCUSDT'], 'run_at' => 'y']]);
    $check('P8: aviso agrupado por estrategia, monedas y temporalidad, con sus búsquedas y cuántos resultados',
        count($g) === 2 && $g[0]['rows'] === 3 && $g[0]['runs'] === [41, 30] && $g[1]['coins'] === 'BTCUSDT', $g);
    $src = $read('app/Services/SearchResultsCleaner.php');
    $check('P9: borra dentro de una transacción con la búsqueda bloqueada; no toca búsquedas en curso; registra ANTES de guardar',
        str_contains($src, '->whereKey($runId)->lockForUpdate()->first();') && str_contains($src, 'if (! $run || $run->isActive()) {')
        && strpos($src, "DB::table('param_search_deletions')->insert(") < strpos($src, '$run->save();'));
    $check('P10: búsqueda sin nada que mostrar: se borra entera', str_contains($src, "\$left = array_filter(\$this->service->displayRows(\$run), fn (\$r) => ! empty(\$r['creatable']));")
        && str_contains($src, "if (\$left === []) {\n                    \$run->delete();"));
    $check('P11: no toca backtests, Paper ni Real', ! preg_match('/backtests|paper_strategy_configs|real_|Backtest::/', preg_replace('/\/\*.*?\*\/|\/\/[^\n]*/s', '', $src)));
} else {
    $check('P0: existe App\Services\SearchResultsCleaner', false);
}

require_once "{$root}/app/Support/BacktestOrigin.php";
$O = \App\Support\BacktestOrigin::class;
if (method_exists($O, 'snapshot')) {
    $snap = $O::snapshot('FSupertrend', '60', ['ETHUSDT'], ['total_return_pct' => 48.2, 'consist_pct' => 83.0, 'profit_factor' => 1.62,
        'max_drawdown_floating_pct' => 14.1, 'total_trades' => 212, 'monthly' => [1]], ['gain']);
    $meta = $O::forNewBacktest($O::fromSearch(41, 'a', 'symbol', '2026-12-05T10:00:00+00:00', $snap))['origin_meta'];
    $check('O1: la foto del backtest guarda estrategia, temporalidad, monedas, métricas (sin la serie mensual) y etiquetas',
        $meta['snapshot']['strategy'] === 'FSupertrend' && $meta['snapshot']['symbols'] === ['ETHUSDT'] && $meta['snapshot']['labels'] === ['gain']
        && $meta['snapshot']['metrics']['total_return_pct'] === 48.2 && ! isset($meta['snapshot']['metrics']['monthly']), $meta);
    $d = $O::describe('search', $meta);
    $check('O2: el Historial describe el origen con lo que mostraba la búsqueda', str_contains($d, 'Búsqueda #41 · fila a')
        && str_contains($d, 'al crearlo: retorno 48,2 % · consistencia 83 % · PF 1,62 · DD 14,1 % · 212 op.'), $d);
    $check('O3: backtests anteriores (sin foto): igual que antes', $O::describe('search', ['run_id' => 9, 'row_id' => 'x']) === 'Búsqueda #9 · fila x');
} else {
    $check('O0: existe BacktestOrigin::snapshot', false);
}
$job = $read('app/Jobs/CreateBacktestsFromSearchJob.php');
$check('O4: el job guarda la foto con las métricas y etiquetas de esa fila', str_contains($job, '$summary = $service->summarize($row, $symbols);')
    && str_contains($job, "BacktestOrigin::snapshot(\$run->strategy?->name, (string) \$row['interval'], \$symbols, \$summary,"));
$sv = $read('app/Services/SavedBacktests.php');
$hv = $read('resources/views/backtesting/history.blade.php');
$check('O5: Historial: si el resultado (o la búsqueda) se borró, «resultado borrado» y sin enlace',
    str_contains($sv, "DB::table('param_search_deletions')->whereIn('run_id', \$runIds)->get(['run_id', 'row_id'])")
    && str_contains($sv, "'row_deleted' =>") && str_contains($hv, "@if(\$r['run_exists'] && ! (\$r['row_deleted'] ?? false) && \$canSearch)")
    && str_contains($hv, "' · resultado borrado'"));

$ctl = $read('app/Http/Controllers/ParamSearchController.php');
$routes = $read('routes/web.php');
preg_match('/public function start\(Request.*?\n    \}\n/s', $ctl, $m);
$start = $m[0] ?? '';
$check('C1: «Sí, borrar y ejecutar»: borra solo DESPUÉS de encolar, solo esa estrategia, en lo que va a probar la búsqueda',
    strpos($start, '$this->service->start(') < strpos($start, "\$data['delete_previous'] ? \$this->deletePrevious(\$cleaner, [\$strategy->id], \$run, \$request)")
    && str_contains($ctl, "\$cleaner->previous(\$strategyIds, (array) \$run->search_symbols, (array) \$run->intervals);")
    && str_contains($ctl, "\$request->user()?->id, 'before_run');"));
$check('C2: «Buscar en todas»: solo de las estrategias cuya búsqueda se encoló',
    str_contains($ctl, "foreach (ParamSearchRun::whereIn('id', array_keys(\$out['created']))->get() as \$run) {"));
$check('C3: aviso: mismas temporalidades que va a probar (por moneda: las que tienen datos)',
    str_contains($ctl, "\$intervals = \$this->service->plannedIntervals(\$data['mode'], \$data['intervals'] ?? [], \$data['symbols']);")
    && str_contains($read('app/Services/ParamSearchService.php'), '$intervals = $this->plannedIntervals($mode, $intervals, $symbols);'));
$check('C4: borrar seleccionadas: validado (hasta 5000) y con motivo «selección»', str_contains($ctl, "'items'       => ['required', 'array', 'min:1', 'max:5000'],")
    && str_contains($ctl, "\$out = \$cleaner->deleteRows(\$data['items'], \$request->user()?->id, 'selection');"));
$check('C5: rutas en Estrategias (solo administración)', str_contains($routes, "Route::post('/resultados/borrar', [\\App\\Http\\Controllers\\ParamSearchController::class, 'deleteRows'])->name('search.board.delete');")
    && str_contains($routes, "Route::post('/busquedas/previas', [\\App\\Http\\Controllers\\ParamSearchController::class, 'previous'])->name('search.previous');"));
$check('C6: p149: ya no se borra una búsqueda entera sin registro (sin endpoint; la pantalla borra por filas)', ! str_contains($ctl, 'public function destroy('));

$v = $read('resources/views/param-search/board.blade.php');
$check('V1: «Seleccionar las N del filtro» (todas las páginas) y «🗑 Borrar seleccionadas (N)»',
    str_contains($v, 'const shown = rows.filter(passes);') && str_contains($v, "shown.forEach(r => all ? selected.delete(key(r)) : selected.set(key(r), r));")
    && str_contains($v, '`Seleccionar las ${shown.length} del filtro`') && str_contains($v, '`🗑 Borrar seleccionadas (${selected.size})`'));
$check('V2: confirmación con el resumen (resultados, estrategias, monedas, backtests que quedan; Paper y Real no se tocan)',
    str_contains($v, '${picked.length} resultado(s) de ${strategies} estrategia(s) en ${coins} moneda(s).') && str_contains($v, 'el backtest no se borra y sigue en el Historial')
    && str_contains($v, 'Paper y Real no se tocan.') && str_contains($v, "items: picked.map(x => ({ run: x.run_id, row: String(x.id) }))"));
$check('V3: toda fila se puede seleccionar (para borrar); «Crear» solo cuenta las que se pueden crear',
    ! str_contains($v, "\${pick ? '' : 'disabled'}") && str_contains($v, 'const creatable = [...selected.values()].filter(canPick).length;')
    && str_contains($v, 'const picked = [...selected.values()].filter(canPick);'));
$mod = $read('resources/views/param-search/_modal.blade.php');
$check('V4: al ejecutar con resultados anteriores: «Sí, borrar y ejecutar» / «No, solo ejecutar» / «Cancelar» (no ejecuta)',
    str_contains($mod, "confirmButtonText: 'Sí, borrar y ejecutar', denyButtonText: 'No, solo ejecutar',") && str_contains($mod, "cancelButtonText: 'Cancelar'")
    && str_contains($mod, 'return r.isConfirmed ? true : (r.isDenied ? false : null);')
    && str_contains($mod, "if (del === null) { busy(null); return; }") && str_contains($mod, '...base, delete_previous: del'));
$check('V5: sin resultados anteriores: ejecuta directo, sin borrar (p149: si no se puede consultar, pregunta)', str_contains($mod, 'if (!prev.total) return false;')
    && ! str_contains($mod, 'catch (e) { return false; }'));

echo "\nRESULTADO: " . ($fails === 0 ? 'TODO OK' : "{$fails} FALLA(N)") . "\n";
exit($fails === 0 ? 0 : 1);
