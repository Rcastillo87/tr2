<?php
/**
 * p153: (1) D-89 — limpieza de lo guardado bajo los mínimos nuevos (+16 % y 45 operaciones): con respaldo antes de borrar
 * y registro (motivo «bajo_minimo») con sus métricas; (2) N-03 — la fila de «Resultados de búsqueda» dice cuántas
 * operaciones cruzan un corte entre tramos (no cuentan en ninguno); (3) Paper — «código anterior» en las operaciones
 * abiertas cuya config ya tiene otro código de estrategia (siguen con el código con que abrieron).
 * PHP puro, sin Laravel ni base (estático). Uso: cd <raíz del proyecto> && php tests/Forensic/search_minimums_screens_test.php
 * Antes del parche: FALLAN todas.
 */
declare(strict_types=1);

$root = getcwd();
$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
$read = fn (string $f): string => is_file("{$root}/{$f}") ? (string) file_get_contents("{$root}/{$f}") : '';

// ── 1. Limpieza de lo guardado bajo los mínimos ──
$cl = $read('app/Services/SearchResultsCleaner.php');
$purge = ($i = strpos($cl, 'public function purge(')) !== false ? substr($cl, $i, (int) strpos($cl, 'private function backup(') - $i) : '';
$check('L1: la limpieza busca filas bajo los mínimos solo en búsquedas terminadas que se quedan (cada JSON una vez)',
    str_contains($purge, "if (\$r['status'] !== 'done' || isset(\$gone[\$r['id']])) {")
    && str_contains($purge, "foreach (\$this->service->belowMinimums(is_array(\$res) ? \$res : []) as \$rowId) {"));
$b = strpos($purge, '$out[\'backup\'] = $this->backup($all);');
$d = strpos($purge, "\$this->deleteRows(\$below, \$userId, 'bajo_minimo')");
$check('L2: respaldo completo de esas búsquedas ANTES de borrar nada',
    $b !== false && $d !== false && $b < $d && str_contains($purge, "array_column(\$below, 'run')"));
$check('L3: se cuentan aparte («bajo_minimo») y suman a las filas registradas',
    str_contains($purge, "\$out['bajo_minimo'] = \$n;") && str_contains($purge, "\$out['rows'] += \$n;")
    && str_contains($read('app/Console/Commands/SearchCleanup.php'), "filas bajo los mínimos %d"));
$check('L4: el registro de una fila que ya no se muestra lleva igual sus métricas (summarize con sus monedas)',
    str_contains($cl, "?? ['summary' => \$this->service->summarize(\$raw, \$this->service->symbolsFor(\$raw))]"));

// ── 2. Operaciones que cruzan un corte (N-03) ──
$svc = $read('app/Services/ParamSearchService.php');
$board = $read('resources/views/param-search/board.blade.php');
$check('C1: cada fila trae las operaciones que cruzan un corte (elegir → validación y validación → prueba final)',
    str_contains($svc, "'cross'      => (int) (\$row['is']['cross'] ?? 0) + (int) (\$row['oos']['cross'] ?? 0),"));
$check('C2: la pantalla lo dice solo si hay alguna, con la explicación al pasar el mouse',
    str_contains($board, "(r.cross > 0 ? `<span class=\"sb-sub\" title=\"Abrieron en un tramo y cerraron en el siguiente: no se cuentan en ninguno de los dos para no mezclar tramos.\">\${r.cross} cruza")
    && str_contains($board, "un corte (no cuenta"));

// ── 3. Paper: «código anterior» ──
$ctl = $read('app/Http/Controllers/PaperTradingController.php');
$view = $read('resources/views/paper-trading/index.blade.php');
$check('P1: una consulta para todas las abiertas: md5 del código del snapshot distinto del de la config',
    str_contains($ctl, "->join('paper_strategy_configs as psc', 'psc.id', '=', 'pt.paper_strategy_config_id')")
    && str_contains($ctl, "->whereIn('pt.id', \$openTrades->pluck('id'))")
    && str_contains($ctl, "->whereRaw(\"pt.strategy_code_md5 <> md5(psc.params->>'strategy_code')\")")
    && str_contains($ctl, "->whereRaw(\"coalesce(psc.params->>'strategy_code', '') <> ''\")")
    && str_contains($ctl, "\$trade->code_outdated = isset(\$outdated[(int) \$trade->id]);"));
$check('P2: sin operaciones abiertas no consulta', str_contains($ctl, "\$outdated = \$openTrades->isEmpty() ? [] :"));
$check('P3: la etiqueta solo con código anterior, con la explicación',
    str_contains($view, "@if (\$trade->code_outdated ?? false)")
    && str_contains($view, 'title="Esta operación sigue con el código con que abrió. Las nuevas usan el código actual de la estrategia.">código anterior</span>'));

echo "\nRESULTADO: " . ($fails === 0 ? 'TODO OK' : "{$fails} FALLO(S)") . "\n";
exit($fails === 0 ? 0 : 1);
