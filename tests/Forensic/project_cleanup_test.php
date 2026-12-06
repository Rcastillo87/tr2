<?php
/**
 * p152 (dueño 06-dic: «no quiero código obsoleto»; «si no lo uso, quítalo»). Lo que no se usaba ya no está, y lo que
 * sigue en uso sigue ahí.
 * L Laravel: vistas, método sin ruta, rutas y métodos viejos, modelo sin uso, exportación a Excel, comandos de una vez.
 * M motor: endpoints sin llamadas (y sus clases de petición); la regla de motivo de salida y el libro siguen.
 * D documentos cerrados fuera; README y PROMPT_MAESTRO sin enlaces rotos.
 * Uso: cd <raíz del proyecto> && php tests/Forensic/project_cleanup_test.php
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
$gone = fn (array $files) => array_values(array_filter($files, fn ($f) => file_exists("{$root}/{$f}")));

$left = $gone(['resources/views/welcome.blade.php', 'resources/views/layouts/navigation.blade.php',
    'resources/views/components/regime-badge.blade.php', 'app/Models/RiskControl.php', 'app/Exports/BacktestMonthlyExport.php',
    'app/Console/Commands/RealCostsSplit.php', 'app/Console/Commands/RealExecutionsBackfill.php',
    'app/Console/Commands/RealReclassifyExits.php']);
$check('L1: fuera vistas, modelo, exportación y comandos sin uso', $left === [], $left);
$web = $read('routes/web.php');
$bt = $read('app/Http/Controllers/BacktestingController.php');
$check('L2: fuera rutas y métodos viejos de backtesting (POST /run, data-range, guardados, export-excel)',
    ! str_contains($web, "->name('execute')") && ! str_contains($web, "'/data-range/") && ! str_contains($web, "'/guardados'")
    && ! str_contains($web, "'/export-excel'") && ! preg_match('/public function (saved|dataRange|exportExcel)\(/', $bt)
    && str_contains($web, "->name('execute-ajax')") && str_contains($web, "Route::get('/run',"));
$check('L3: fuera el método del recolector sin ruta (toggleActive); el de usuarios sigue',
    ! str_contains($read('app/Http/Controllers/CollectorConfigController.php'), 'function toggleActive(')
    && str_contains($read('app/Http/Controllers/UserManagementController.php'), 'function toggleActive('));

$api = $read('python-engine/api/v1/real_trading.py');
$col = $read('python-engine/api/v1/collector.py');
$pap = $read('python-engine/api/v1/paper_trading.py');
$bk = $read('python-engine/api/v1/backtest.py');
$main = $read('python-engine/main.py');
$check('M1: motor: fuera los endpoints de correcciones de una vez y sus peticiones',
    ! preg_match("#@router\\.post\\('/real/(executions/backfill|costs/split|reclassify-exits)'\\)#", $api)
    && ! str_contains($api, 'class ReclassifyRequest') && ! str_contains($api, 'class ExecutionsBackfillRequest'));
$check('M2: motor: fuera los endpoints sin llamadas (collector, paper, period-pnl, data-range)',
    ! preg_match('#@router\.(get|post)\("/collector/(initial-load|status|coverage|symbols)"\)#', $col)
    && ! preg_match("#/paper/(summary|trades/\\{strategy\\})#", $pap) && ! is_file("{$root}/python-engine/api/v1/period_pnl.py")
    && ! str_contains($main, 'period_pnl') && ! str_contains($bk, '/backtest/data-range/'));
$check('M3: lo que sí se usa sigue: tick, abiertas, recolector, libro de ejecuciones y motivo de salida',
    str_contains($pap, '@router.post("/paper/tick")') && str_contains($pap, '/paper/open') && str_contains($col, '"/collector/run"')
    && str_contains($api, 'execution_ledger.process_pending(') && str_contains($read('python-engine/trading/real_trader.py'), 'def close_trigger_reason('));

$left = $gone(['docs/01_GENERAL.md', 'docs/02_TECHNICAL.md', 'docs/03_AI_CONTEXT.md', 'docs/RESULTADOS_CICLO_07NOV.md',
    'docs/VALIDACION_AUDITORIA_13NOV.md', 'docs/VALIDACION_AUDITORIA_CICLO5.md', 'docs/VALIDACION_AUDITORIA_CICLO6.md',
    'docs/PENDIENTES_AUDITORIA.md']);
$check('D1: documentos cerrados fuera', $left === [], $left);
$broken = [];
foreach (['README.md', 'docs/PROMPT_MAESTRO.md', 'docs/CERTIFICACION_AUDITORIA.md'] as $f) {
    preg_match_all('#`?(docs/[A-Za-z0-9_\-]+\.md)`?#', $read($f), $m);
    foreach (array_unique($m[1]) as $ref) {
        if (! is_file("{$root}/{$ref}")) {
            $broken[] = "{$f}: {$ref}";
        }
    }
}
$check('D2: README, PROMPT_MAESTRO y CERTIFICACION sin enlaces a documentos que ya no existen', $broken === [], $broken);

echo "\nRESULTADO: " . ($fails === 0 ? 'TODO OK' : "{$fails} FALLO(S)") . "\n";
exit($fails ? 1 : 0);
