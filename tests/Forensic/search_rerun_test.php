<?php
/**
 * p147 (D-86 3 de 3, dueño 05-dic): ↻ Rebuscar una búsqueda.
 * P puras (sin base): se habilita al cumplir 1 mes (y solo terminada); comparar anterior vs rebúsqueda (se mantiene /
 *   ya no cumple / nueva); el registro dice qué búsqueda la reemplazó; la pantalla marca ↻ y «rebuscando».
 * S servicio y tarea: relanza la configuración COMPLETA (modo, monedas, temporalidades, enfoque, SL/TP) recordando cuál
 *   reemplaza; no dos a la vez; al terminar BIEN reemplaza (motivo «rebuscar»), si falla o se cancela no toca nada;
 *   nunca toca backtests, Paper ni Real.
 * V pantalla y ruta: botón ↻ (deshabilitado antes de 1 mes), confirmación, barra «Rebúsqueda de #N».
 * Uso: cd <raíz del proyecto> && php tests/Forensic/search_rerun_test.php
 * Antes del parche: FALLAN todas menos S5 (garantía negativa: que no toque backtests, Paper ni Real).
 */
declare(strict_types=1);

$root = getcwd();
$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
$read = fn (string $p) => (string) @file_get_contents("{$root}/{$p}");

$svcSrc = $read('app/Services/ParamSearchService.php');
$cleanSrc = $read('app/Services/SearchResultsCleaner.php');
$now = new DateTimeImmutable('2026-12-05T12:00:00+00:00');

// ── P: puras ──
if (str_contains($svcSrc, 'function rerunBlock(')) {
    require_once "{$root}/app/Services/ParamSearchService.php";
    $S = \App\Services\ParamSearchService::class;
    $b29 = $S::rerunBlock('done', '2026-11-06T13:00:00+00:00', $now);   // 28 días y algo
    $b30 = $S::rerunBlock('done', '2026-11-05T12:00:00+00:00', $now);   // 30 días justos
    $check('P1: se habilita al cumplir 1 mes (30 días); antes dice cuántos días faltan',
        $S::RERUN_AFTER_DAYS === 30 && $b30 === null && $b29 !== null && str_contains($b29, 'faltan 2 días'), [$b29, $b30]);
    $check('P2: falta 1 día (singular); sin fecha no se habilita; solo una búsqueda terminada',
        str_contains((string) $S::rerunBlock('done', '2026-11-06T11:00:00+00:00', $now), 'falta 1 día')
        && $S::rerunBlock('done', null, $now) !== null
        && str_contains((string) $S::rerunBlock('failed', '2026-01-01T00:00:00+00:00', $now), 'terminada')
        && $S::rerunBlock('running', '2026-01-01T00:00:00+00:00', $now) !== null);
} else {
    $check('P1: ParamSearchService::rerunBlock existe', false);
}
if (str_contains($cleanSrc, 'function compareRerun(')) {
    require_once "{$root}/app/Services/SearchResultsCleaner.php";
    $C = \App\Services\SearchResultsCleaner::class;
    $old = [['id' => 'a', 'interval' => '60', 'symbol' => 'ETHUSDT'], ['id' => 'b', 'interval' => '60', 'symbol' => 'SOLUSDT'],
            ['id' => 'c', 'interval' => '240', 'symbol' => null, 'survivors' => ['ETHUSDT', 'BTCUSDT']]];
    $new = [['id' => 'x', 'interval' => '60', 'symbol' => 'ETHUSDT'], ['id' => 'y', 'interval' => '240', 'symbol' => null, 'survivors' => ['BTCUSDT', 'ETHUSDT']],
            ['id' => 'z', 'interval' => '60', 'symbol' => 'XRPUSDT'], ['id' => 'w', 'interval' => '15', 'symbol' => 'ETHUSDT']];
    $c = $C::compareRerun($old, $new);
    $check('P3: compara por temporalidad y monedas (el orden de las monedas no importa): se mantienen / ya no cumplen / nuevas',
        $c === ['kept' => 2, 'dropped' => 1, 'added' => 2], $c);
    $check('P4: sin resultados nuevos todo «ya no cumple»; sin anteriores todo es nuevo',
        $C::compareRerun($old, []) === ['kept' => 0, 'dropped' => 3, 'added' => 0] && $C::compareRerun([], $new) === ['kept' => 0, 'dropped' => 0, 'added' => 4]);
    $e = $C::auditEntry(['id' => 41], ['id' => 'a', 'interval' => '60', 'symbol' => 'ETHUSDT'], null, 3, 'rebuscar', 97);
    $e0 = $C::auditEntry(['id' => 41], ['id' => 'a', 'interval' => '60', 'symbol' => 'ETHUSDT'], null, 3, 'selection');
    $check('P5: el registro dice qué búsqueda la reemplazó (solo al rebuscar)', $e['reason'] === 'rebuscar' && $e['replaced_by_run_id'] === 97
        && array_key_exists('replaced_by_run_id', $e0) && $e0['replaced_by_run_id'] === null);
} else {
    $check('P3: SearchResultsCleaner::compareRerun existe', false);
}
$boardSrc = $read('app/Services/SearchResultsBoard.php');
if (str_contains($boardSrc, "'can_rerun'")) {
    require_once "{$root}/app/Support/SearchResultSummary.php";
    require_once "{$root}/app/Services/SearchResultsBoard.php";
    $B = \App\Services\SearchResultsBoard::class;
    $row = fn (string $id, string $sym) => ['id' => $id, 'interval' => '60', 'symbol' => $sym, 'survivors' => [$sym], 'creatable' => true,
        'summary' => ['total_return_pct' => 20.0, 'consist_pct' => 70.0, 'profit_factor' => 1.5, 'max_drawdown_floating_pct' => 10.0,
                      'max_drawdown_pct' => 9.0, 'rating' => 3.0, 'total_trades' => 50, 'win_rate' => 50.0], 'cfg' => ['k' => $id], 'labels' => []];
    $run = fn (int $id, string $at, string $sym, ?int $by) => ['id' => $id, 'strategy_id' => 1, 'strategy' => 'S', 'intervals' => ['60'],
        'search_symbols' => [$sym], 'at' => $at, 'mode' => 'interval', 'outdated' => false, 'months' => 24, 'version' => 4,
        'rerun_by' => $by, 'rows' => [$row("r{$id}", $sym)]];
    $out = $B::assemble([$run(3, '2026-11-20T12:00:00+00:00', 'ETHUSDT', null), $run(2, '2026-11-05T12:00:00+00:00', 'SOLUSDT', 9)], [], $now);
    $by = array_column($out['rows'], null, 'run_id');
    $check('P6: pantalla: ↻ habilitado desde 1 mes; «rebuscando» con la rebúsqueda en curso',
        $by[3]['can_rerun'] === false && $by[2]['can_rerun'] === true && $by[2]['rerun_by'] === 9 && $by[3]['rerun_by'] === null, $by);
} else {
    $check('P6: la pantalla marca can_rerun y rerun_by', false);
}

// ── S: servicio, tarea, controlador ──
$job = $read('app/Jobs/RunParamSearchJob.php');
$ctl = $read('app/Http/Controllers/ParamSearchController.php');
$model = $read('app/Models/ParamSearchRun.php');
$check('S1: relanza la configuración completa (modo, monedas, temporalidades, SL/TP) y recuerda cuál reemplaza',
    str_contains($svcSrc, "return \$this->start(\$old->strategy, (string) \$old->mode, (array) \$old->intervals, (array) \$old->search_symbols, \$userId,")
    && str_contains($svcSrc, "(string) (\$old->sltp ?: 'fixed'), \$old->id, (array) (\$old->focuses ?: SearchFocuses::DEFAULT));")   // p185 (D-114)
    && str_contains($svcSrc, "'replaces_run_id'    => \$replacesRunId,") && str_contains($model, "'replaces_run_id',"));
$check('S2: no se rebusca dos veces a la vez, ni antes de 1 mes',
    str_contains($svcSrc, "ParamSearchRun::where('replaces_run_id', \$old->id)->whereIn('status', ParamSearchRun::ACTIVE)->exists()")
    && str_contains($svcSrc, '$block = self::rerunBlock($old->status,'));
$check('S3: la tarea reemplaza SOLO si terminó bien (antes del aviso); si falla, la anterior queda',
    str_contains($job, "\$this->supersedeIfRerun();\n        \$this->purgeShadowed();\n        \$this->notifyResult();")
    && str_contains($job, "if (! \$run || ! \$run->replaces_run_id || \$run->status !== 'done') {")
    && ! str_contains(substr($job, (int) strpos($job, 'public function failed(')), 'supersede')
    && str_contains($cleanSrc, "if (! \$new->replaces_run_id || \$new->status !== 'done') {"));
$check('S4: reemplazar = borrar TODAS las filas de la anterior con motivo «rebuscar» y la que la reemplazó; aviso con las cuentas',
    str_contains($cleanSrc, "\$this->deleteRows(\$all, \$new->user_id, 'rebuscar', \$new->id);")
    && str_contains($cleanSrc, "} else {\n            \$old->delete();   // no tenía filas")
    && str_contains($job, "se mantienen (actualizadas) · {\$c['dropped']} ya no cumplen (borradas, con registro) · {\$c['added']} nueva(s)."));
$sup = substr($cleanSrc, (int) strpos($cleanSrc, 'function supersede('), 2500);
$check('S5: nunca toca backtests, Paper ni Real', ! preg_match('/paper_|real_|backtests|PaperStrategyConfig|Backtest::/', $sup)
    && ! preg_match('/paper_|real_|Backtest::/', substr($svcSrc, (int) strpos($svcSrc, 'function rerun('), 1800)));
$check('S6: error al reemplazar: se avisa y quedan las dos (no rompe la tarea)', str_contains($job, 'no se pudo reemplazar la búsqueda #')
    && str_contains($job, '(quedan las dos)'));
$check('S7: controlador: 422 con el motivo si no se puede', str_contains($ctl, "public function rerun(Request \$request, ParamSearchRun \$run): JsonResponse")
    && str_contains($ctl, "return response()->json(['success' => false, 'message' => \$e->getMessage()], 422);")
    && str_contains($ctl, "'replaces_run_id' => \$run->replaces_run_id,"));

// ── V: ruta y pantalla ──
$web = $read('routes/web.php');
$view = $read('resources/views/param-search/board.blade.php');
$check('V1: ruta POST /busquedas/{run}/rebuscar', str_contains($web, "Route::post('/busquedas/{run}/rebuscar', [\\App\\Http\\Controllers\\ParamSearchController::class, 'rerun'])->name('search.rerun');"));
$check('V2: botón ↻ Rebuscar (deshabilitado antes de 1 mes con los días que faltan) y «rebuscando»',
    str_contains($view, 'data-rerun="${r.run_id}"') && str_contains($view, '↻ en ${left} d</button>') && str_contains($view, '↻ rebuscando (#${r.rerun_by})…')
    && str_contains($view, "document.querySelectorAll('[data-rerun]').forEach(b => b.onclick = () => rerun(+b.dataset.rerun));"));
$check('V3: confirmación explica qué pasa (se mantiene / ya no cumple / nueva; si falla queda igual; no toca Paper ni Real)',
    str_contains($view, "URL_RERUN = @json(route('strategies.search.rerun', '__RUN__'))") && str_contains($view, 'Si falla o la cancelas, la búsqueda anterior queda igual.')
    && str_contains($view, 'Backtests, Paper y Real no se tocan.'));
$check('V4: barra de arriba: «↻ Rebúsqueda de #N»', str_contains($view, '(↻ rebúsqueda de #${s.replaces_run_id})'));

echo "\nRESULTADO: " . ($fails === 0 ? 'TODO OK' : "{$fails} FALLO(S)") . "\n";
exit($fails ? 1 : 0);
