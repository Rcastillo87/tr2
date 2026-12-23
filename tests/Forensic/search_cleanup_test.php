<?php
/**
 * p149 (D-86, dueño 05-dic: «no quiero código obsoleto ni tablas o campos; si lo viejo no sirve no pasa nada»).
 * L limpieza de datos (pura): qué se borra — tapadas (una más nueva de la misma estrategia probó TODAS sus monedas y
 *   temporalidades), de estrategias pausadas (solo a pedido) y fallidas o canceladas de más de un día; respaldo antes
 *   de borrar y registro por fila; cada búsqueda que termina limpia lo tapado de su estrategia.
 * O código obsoleto fuera: enfoque, validación en otras monedas, pid/samples/seed, resultados anteriores a v5,
 *   endpoints de la página vieja, estimateMinutes, countsBySymbol, modos de consola, estilos sin uso.
 * U pantalla: el aviso «Ya hay resultados» ya no falla en silencio; indicador de carga; al terminar sin rentables, por qué.
 * Uso: cd <raíz del proyecto> && php tests/Forensic/search_cleanup_test.php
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

// ── L: plan de limpieza ──
$cl = $read('app/Services/SearchResultsCleaner.php');
if (str_contains($cl, 'function purgePlan(')) {
    require_once "{$root}/app/Services/SearchResultsCleaner.php";
    $C = \App\Services\SearchResultsCleaner::class;
    $now = 1_800_000_000;
    $r = fn (int $id, int $sid, array $ivs, array $syms, string $st = 'done', bool $active = true, int $ago = 3600)
        => ['id' => $id, 'strategy_id' => $sid, 'status' => $st, 'intervals' => $ivs, 'search_symbols' => $syms, 'active' => $active, 'at' => $now - $ago];
    $runs = [   // de la más nueva a la más vieja
        $r(10, 1, ['60', '240'], ['ETHUSDT', 'SOLUSDT']),
        $r(9, 1, ['60'], ['ETHUSDT']),                    // tapada: 10 probó ETH 1h
        $r(8, 1, ['60', '15'], ['ETHUSDT']),              // 15m ETH nadie más la probó: se ve
        $r(7, 2, ['60'], ['ETHUSDT']),                    // otra estrategia: no la tapa la 10
        $r(6, 1, ['240'], ['SOLUSDT', 'BTCUSDT']),        // BTC 4h solo ella: se ve
        $r(5, 3, ['60'], ['ETHUSDT'], 'done', false),     // estrategia pausada
        $r(4, 1, ['60'], ['ETHUSDT'], 'failed', true, 3 * 86400),   // fallida vieja
        $r(3, 1, ['60'], ['ETHUSDT'], 'cancelled', true, 3600),     // cancelada reciente: se queda
    ];
    $p = $C::purgePlan($runs, false, $now);
    $check('L1: tapada = TODAS sus monedas y temporalidades las probó una más nueva de la misma estrategia',
        $p['tapada'] === [9], $p);
    $check('L2: sin --pausadas las de estrategias pausadas se quedan; fallida de más de un día sí, cancelada reciente no',
        $p['pausada'] === [] && $p['failed'] === [4]);
    $pp = $C::purgePlan($runs, true, $now);
    $check('L3: con --pausadas, las de estrategias pausadas (y no cuentan dos veces)', $pp['pausada'] === [5] && $pp['tapada'] === [9]);
    $two = $C::purgePlan([$r(2, 1, ['60'], ['ETHUSDT'], 'failed', true, 10), $r(1, 1, ['60'], ['ETHUSDT'])], false, $now);
    $check('L4: una fallida NO tapa a una terminada (solo terminadas son dueñas)', $two['tapada'] === []);
    $check('L5: motivos nuevos y respaldo (p153: bajo_minimo)', $C::REASONS === ['selection', 'before_run', 'rebuscar', 'tapada', 'pausada', 'bajo_minimo']
        && $C::BACKUP_DIR === 'app/search_backups' && $C::FAILED_KEEP_HOURS === 24);
} else {
    $check('L1: SearchResultsCleaner::purgePlan existe', false);
}
$check('L6: respaldo completo ANTES de borrar; registro por fila con su motivo',
    (bool) preg_match('/\$out\[\'backup\'\] = \$this->backup\(\$all\);.*\$this->deleteRows\(\$items, \$userId, \$reason\)/s', $cl)
    && str_contains($cl, "throw new \\RuntimeException(\"no se pudo escribir el respaldo {\$file}: no se borró nada\");"));
$job = $read('app/Jobs/RunParamSearchJob.php');
$check('L7: cada búsqueda que termina bien limpia lo tapado de SU estrategia',
    str_contains($job, "\$this->supersedeIfRerun();\n        \$this->purgeShadowed();\n        \$this->notifyResult();")
    && str_contains($job, "app(SearchResultsCleaner::class)->purge(\$run->strategy_id, false, \$run->user_id);"));
$cmd = $read('app/Console/Commands/SearchCleanup.php');
$check('L8: comando search:limpiar (--pausadas solo a pedido)', str_contains($cmd, "protected \$signature = 'search:limpiar {--pausadas")
    && str_contains($cmd, "\$cleaner->purge(null, (bool) \$this->option('pausadas'))"));
$up1 = $read('database/sql-migrations/2026_12_06_01_search_cleanup_reasons.up.sql');
$up2 = $read('database/sql-migrations/2026_12_06_02_search_drop_columns.up.sql');
$check('L9: migraciones: guarda (aborta si queda algo de un esquema anterior), motivos nuevos y columnas sin uso fuera',
    str_contains($up1, "RAISE EXCEPTION 'p149:") && ! str_contains($up1, "->>'focus' <> 'all'") && str_contains($up1, "CHECK (reason IN ('selection', 'before_run', 'rebuscar', 'tapada', 'pausada'))")
    && str_contains($up2, 'DROP COLUMN IF EXISTS pid,') && str_contains($up2, 'DROP COLUMN IF EXISTS validation_symbols,')
    && str_contains($up2, 'DROP COLUMN IF EXISTS focus,') && str_contains($up2, 'DROP COLUMN IF EXISTS samples,') && str_contains($up2, 'DROP COLUMN IF EXISTS seed;'));

// ── O: código obsoleto fuera ──
$app = '';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/app")) as $f) {
    if (str_ends_with((string) $f, '.php')) {
        $app .= (string) file_get_contents((string) $f);
    }
}
$views = '';
foreach (glob("{$root}/resources/views/param-search/*.blade.php") as $f) {
    $views .= (string) file_get_contents($f);
}
$svc = $read('app/Services/ParamSearchService.php');
$ctl = $read('app/Http/Controllers/ParamSearchController.php');
$web = $read('routes/web.php');
// p185 (D-114): los enfoques vuelven como «focuses» (App\Support\SearchFocuses); la columna vieja «focus» sigue sin usarse
$check('O1: sin la columna vieja focus ni validación en otras monedas ni pid/samples/seed en Laravel',
    ! preg_match('/FOCUS_SORT|validation_symbols|->focus\b|\'focus\'|\'samples\'|\'seed\'|SAMPLES\b/', $app));
$check('O2: sin compatibilidad con resultados anteriores a v5 (robusta/validada, ramas por versión)',
    ! preg_match("/robusta|validada|\\['version'\\] \\?\\? 1\\) >=|versionOf/", $svc . $ctl));
$check('O3: sin endpoints de la página vieja (resultados de una búsqueda, eliminar búsqueda entera) ni estimateMinutes',
    ! str_contains($web, "'results'])->name('search.results')") && ! str_contains($web, "'destroy'])->name('search.destroy')")
    && ! str_contains($ctl, 'public function results(') && ! str_contains($ctl, 'public function destroy(')
    && ! str_contains($svc, 'function estimateMinutes(') && ! str_contains($svc, 'public function delete('));
$check('O4: sin countsBySymbol (pantalla vieja) ni ops/backtest_from_search.php (modo consola)',
    ! str_contains($read('app/Support/SearchResultSummary.php'), 'countsBySymbol') && ! is_file("{$root}/ops/backtest_from_search.php"));
$check('O5: sin estilos de la pantalla vieja (enfoque, pestañas, historial, KPIs)',
    ! preg_match('/\.sb-(focus|tabs?|hist|hrow|kpis?|near|sltp|accent)\b|sb-badge\.focus/', $read('resources/views/param-search/_styles.blade.php')));
$check('O6: la ventana ya no manda SL/TP ni enfoque; el modo es obligatorio',
    ! str_contains($views, 'sltp') && str_contains($ctl, "'mode'        => ['required', 'in:interval,symbol'],"));
$py = $read('python-engine/cli/param_search.py');
$check('O7: motor: sin modos de consola, enfoques, pid ni compatibilidad v3',
    ! preg_match('/def (validate|console_search|other_symbols|aggregate|sample_configs|with_auto_levels|evaluate)\(|SPACES|WR_MIN_PF|MAX_VALIDATE|pid = \$2|row\[\'focus\'\]|row\[\'samples\'\]|oos_ok=|discarded=|m1=/', $py)
    && str_contains($py, "ap.add_argument('--run-id', type=int, required=True"));

// ── U: pantalla ──
$mod = $read('resources/views/param-search/_modal.blade.php');
$board = $read('resources/views/param-search/board.blade.php');
$check('U1: si no se puede revisar lo anterior, AVISA («Ejecutar sin borrar» / «Cancelar»), nunca en silencio',
    str_contains($mod, "title: 'No se pudo revisar los resultados anteriores'") && str_contains($mod, "return r.isConfirmed ? false : null;")
    && ! str_contains($mod, 'catch (e) { return false; }'));
$check('U2: indicador de carga al entrar y al cambiar un filtro', str_contains($board, 'id="sbBoardLoading"')
    && str_contains($board, "if (!data) \$('sbBoardLoading').style.display = '';") && str_contains($board, "\$('sbBoardLoading').style.display = ''; \$('sbBoardList').style.display = 'none';"));   // p159: tarjetas
$check('U3: al terminar sin rentables dice por qué (las que más se acercaron)', str_contains($ctl, "SearchResultSummary::emptyReason(\$r, count(\$r['rows'] ?? []), 0)")
    && str_contains($board, "○ Terminó sin configuraciones rentables: \${what}\${s.empty_reason ?"));

$check('U4: «Crear en historial» manda de a 5 por pedido (antes, más de 5 de una búsqueda daban error)',
    str_contains($ctl, 'public const CREATE_MAX_ROWS = 5;') && str_contains($ctl, "'rows'    => ['required', 'array', 'min:1', 'max:' . self::CREATE_MAX_ROWS],")
    && str_contains($board, 'for (let i = 0; i < all.length; i += CREATE_MAX) {') && ! str_contains($board, "symbols: 'survivors'"));

echo "\nRESULTADO: " . ($fails === 0 ? 'TODO OK' : "{$fails} FALLO(S)") . "\n";
exit($fails ? 1 : 0);
