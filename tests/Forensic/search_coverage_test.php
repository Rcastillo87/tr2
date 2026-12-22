<?php
/**
 * p150 (dueño 06-dic: el backtest #162, de la búsqueda vieja, gana a todo lo de la nueva; «que abarque al menos lo que
 * hacía bien la búsqueda vieja, y más»; «prioriza ganancia»).
 * E motor (estático; el comportamiento lo prueba staged_search_test): etapa 1 también con trailing, historial, sorteo
 *   de configuraciones completas y refinamiento, en ese orden, y el historial sale de los backtests de la estrategia.
 * O orden de la tabla: gana la prueba final → retorno → estrellas → consistencia → menor caída.
 * V pantalla: la ventana explica qué se prueba y estima ~1.000 pruebas; cada fila dice si salió del historial, del
 *   sorteo o del refinamiento.
 * Uso: cd <raíz del proyecto> && php tests/Forensic/search_coverage_test.php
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

$ss = $read('python-engine/cli/staged_search.py');
$ps = $read('python-engine/cli/param_search.py');
$check('E1: etapa 1 con y sin trailing (ATR ×3), familias aparte para las zonas',
    str_contains($ss, "TRAIL_PROBE = ('atr', 3.0)") && str_contains($ss, "_grid=(c['_grid'][0] + '+tr',) + c['_grid'][1:]")
    && str_contains($ps, "if ss.key(c) in z and not c['_grid'][0].endswith('+tr'):"));
$check('E2: sorteo de 200 configuraciones completas y 2 rondas de refinamiento; historial de hasta 30 por unidad',
    str_contains($ss, 'SORTEO = 200') && str_contains($ss, 'REFINE = 2') && str_contains($ss, 'SEEDS_MAX = 30')
    && str_contains($ss, "STAGES = ('1', '2a', '2b', '2c', '3a', '3b', '3c', 'historial', 'sorteo', 'refinamiento')"));
$i3c = strpos($ps, "run('3c',");
$ih = strpos($ps, "run('historial', hist)");
$is = strpos($ps, "run('sorteo',");
$ir = strpos($ps, "run('refinamiento', cs)");
$check('E3: después de las etapas: historial, sorteo y refinamiento de las mejores de TODO lo probado',
    $i3c !== false && $ih > $i3c && $is > $ih && $ir > $is
    && str_contains($ps, 'finals = {u: ss.best_union(tried[u], stats_fn(u, tried[u])) for u in units}'));
$check('E4: el historial sale de los backtests de esa estrategia y temporalidades (con alguna de las monedas)',
    str_contains($ps, 'WHERE strategy_id = $1 AND "interval" = ANY($2::text[]) ORDER BY id DESC LIMIT 500')
    && str_contains($ps, "if str(hiv) != str(iv) or not (hsyms & set(syms)):") && str_contains($ps, "c = ss.seed(cfg, f'historial #{bid}')"));
$check('E5: sorteo reproducible por búsqueda y unidad', str_contains($ps, 'int(hashlib.md5(f"{salt}|{u}".encode()).hexdigest()[:8], 16)')
    && str_contains($ps, 'salt=run_id'));

$sum = $read('app/Support/SearchResultSummary.php');
$check('O1b: la auditoría de cobertura (cli/search_audit.py) ordena igual que la pantalla',
    str_contains($read('python-engine/cli/search_audit.py'), "key=lambda r: (r['final'], r['total']), reverse=True)"));
$check('O1: orden (p176, D-107): más ganancia en la prueba final, retorno, estrellas, consistencia, menor caída',
    str_contains($sum, "is_numeric(\$r['test']['ret'] ?? null) ? (float) \$r['test']['ret'] : -INF,\n            (float) (\$r['summary']['total_return_pct'] ?? -INF),\n            (float) (\$r['summary']['rating'] ?? -INF),\n            (float) (\$r['summary']['consist_pct'] ?? -INF),"));

$svc = $read('app/Services/ParamSearchService.php');
$mod = $read('resources/views/param-search/_modal.blade.php');
$help = $read('resources/views/param-search/_helpers.blade.php');
$check('V1: ~1.000 pruebas por moneda y temporalidad, tiempo ×1,75 y el progreso con la misma cuenta',
    str_contains($svc, 'public const TESTS_PER_UNIT = 1000;') && str_contains($ps, 'per_unit = 1000 ')
    && substr_count($mod, '(opt.tests_per_unit || 1000)') === 3);
$check('V2: la ventana explica historial, sorteo y refinamiento', str_contains($mod, '<b>historial</b> compiten como una más')
    && str_contains($mod, 'un <b>sorteo</b> de 200 configuraciones completas') && str_contains($mod, 'un <b>refinamiento</b> de las mejores'));
$check('V3: cada fila dice de dónde salió (del historial #N, sorteo, refinamiento)',
    str_contains($help, "historial: 'Del historial', sorteo: 'Sorteo (configuración completa al azar)'")
    && str_contains($help, "m.stage === 'historial' && m.filtro ? 'Del ' + String(m.filtro)"));

echo "\nRESULTADO: " . ($fails === 0 ? 'TODO OK' : "{$fails} FALLO(S)") . "\n";
exit($fails ? 1 : 0);
