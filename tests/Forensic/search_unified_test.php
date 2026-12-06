<?php
/**
 * D-81 (p140, dueño 04-dic): búsqueda unificada y más amplia. PHP puro (lee el código).
 * U una sola búsqueda: sin «¿Qué buscas?»; el servidor guarda siempre focus = 'all' (diga lo que diga la ventana); las
 *   búsquedas de antes conservan su enfoque para mostrarse; migración que admite 'all' (y su bajada).
 * M ventana: textos de la búsqueda real (tres tramos, +5 %, Prueba final no descarta; nada de «40 combinaciones» ni
 *   «16 / 8 meses»); estimación por moneda y temporalidad.
 * C crear backtest desde la búsqueda: lleva los regímenes permitidos (etapa 3c) como los chips del formulario.
 * T etiquetas de configuración: trailing solo para el resto, duración solo en ganancia, ajustes de régimen.
 * Uso: cd <raíz del proyecto> && php tests/Forensic/search_unified_test.php
 */
declare(strict_types=1);

$root = getcwd();
$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
$read = fn (string $p) => (string) file_get_contents("{$root}/{$p}");
$svc = $read('app/Services/ParamSearchService.php');
$ctl = $read('app/Http/Controllers/ParamSearchController.php');
$modal = $read('resources/views/param-search/_modal.blade.php');
$help = $read('resources/views/param-search/_helpers.blade.php');
$show = (string) @file_get_contents("{$root}/resources/views/param-search/show.blade.php");   // p145: ya no existe

$check('U1: enfoques: «all» (unificada) más los de antes, solo para mostrar', str_contains($svc,
    "public const FOCUSES = ['all' => 'Unificada', 'gain' => 'Mayor ganancia', 'wr' => 'Win rate alto', 'cons' => 'Consistencia alta'];")
    && str_contains($svc, "public const FOCUS_SORT = ['all' => 'total_return_pct',"));
$check('U2: el servidor guarda siempre la unificada (no depende de lo que mande la ventana)', str_contains($ctl, "\$data['focus'] = 'all';")
    && ! str_contains($ctl, "\$data['focus'] ??="));
$check('U3: por defecto, unificada (start y startAll)', str_contains($svc, "string \$focus = 'all', string \$sltp = 'fixed', ?int \$replacesRunId = null): ParamSearchRun")
    && str_contains($svc, "?int \$userId, string \$focus = 'all',"));
$check('U4: la ventana no tiene «¿Qué buscas?» ni manda enfoque', ! str_contains($modal, '¿Qué buscas?') && ! str_contains($modal, 'sbFocus')
    && ! str_contains($modal, 'const FOCUS') && str_contains($modal, "const base = { mode, sltp, intervals:") && str_contains($modal, "JSON.stringify({ ...base, delete_previous: del })"));
$up = $read('database/sql-migrations/2026_12_04_01_param_search_focus_all.up.sql');
$down = $read('database/sql-migrations/2026_12_04_01_param_search_focus_all.down.sql');
$check('U5: migración: la restricción admite \'all\' y es el valor por defecto; la bajada pasa \'all\' a \'gain\' antes',
    str_contains($up, "CHECK (focus IN ('all', 'gain', 'wr', 'cons'))") && str_contains($up, "ALTER COLUMN focus SET DEFAULT 'all'")
    && str_contains($up, 'DROP CONSTRAINT IF EXISTS param_search_runs_focus_chk')
    && ($pu = strpos($down, "UPDATE param_search_runs SET focus = 'gain' WHERE focus = 'all';")) !== false
    && ($pc = strpos($down, "CHECK (focus IN ('gain', 'wr', 'cons'))")) !== false && $pu < $pc);
$py = $read('python-engine/cli/param_search.py');
$check('U6: el motor de búsqueda acepta \'all\' y elige con los tres objetivos', str_contains($py, "RUN_FOCUSES = ('all',) + FOCUSES") && str_contains($py, "focus = row['focus'] if row['focus'] in RUN_FOCUSES else 'all'")
    && str_contains($read('python-engine/cli/staged_search.py'), "OBJECTIVES = ('gain', 'wr', 'cons')"));
$check('U7: p145 (D-86): la página de cada búsqueda se reemplazó por «Resultados de búsqueda» (redirige, filtrada por su estrategia)',
    $show === '' && str_contains($read('app/Http/Controllers/ParamSearchController.php'), "return redirect()->route('strategies.search.board', ['strategy' => \$run->strategy_id]);"));

$check('M1: la regla real: Elegir 1–14, Validación 15–19, +5 % en 24 meses, la Prueba final no descarta',
    str_contains($modal, 'gana al Elegir (meses 1–14)') && str_contains($modal, 'también en la Validación')
    && str_contains($modal, '+5 % o más en los 24 meses') && str_contains($modal, 'se muestra, pero no descarta'));
$check('M2: nada de los textos viejos (40 combinaciones al azar, 16 y 8 meses)', ! str_contains($modal, 'primeros 16 meses')
    && ! str_contains($modal, 'últimos 8') && ! str_contains($modal, 'opt.limits.samples'));
$check('M3: estimación por moneda y temporalidad, con las pruebas por unidad del servidor', str_contains($ctl, "'minutes_per_coin'  => ParamSearchService::MINUTES_PER_COIN")
    && str_contains($ctl, "'tests_per_unit'    => ParamSearchService::TESTS_PER_UNIT") && str_contains($modal, '(opt.minutes_per_coin || {})[i]')
    && str_contains($svc, 'return (int) ceil(max(1, $coins) * array_sum(array_map(fn ($iv) => self::MINUTES_PER_COIN[$iv] ?? 1.0, $intervals)));'));
$check('M4: la ventana explica qué se prueba (todas las herramientas del formulario, etapas 1–3)', str_contains($modal, 'con todas las herramientas del formulario de backtest')
    && str_contains($modal, 'por <b>ganancia</b>, por <b>win rate</b> y por <b>consistencia</b>, sin repetir'));

$bfs = $read('app/Services/BacktestFromSearch.php');
$check('C1: crear desde la búsqueda lleva los regímenes permitidos como el formulario (presencia + lista)',
    str_contains($bfs, "\$f['allowed_regimes_present'] = '1';") && str_contains($bfs, "\$f['allowed_regimes'] = array_values(\$cfg['allowed_regimes']);"));
$check('C2: y trailing solo para el resto / cierre solo en ganancia (ya los llevaba)', str_contains($bfs, "\$f['trailing_after_tp1'] = 'on';")
    && str_contains($bfs, "'max_duration_profit', 'close_on_opposite'"));

$check('T1: etiquetas de configuración: trailing solo para el resto, cierre solo en ganancia, ajustes de régimen',
    str_contains($help, "(c.trailing_after_tp1 ? ' · trailing solo para el resto' : '')") && str_contains($help, "(c.max_duration_profit ? ' (cierra solo en ganancia)' : '')")
    && str_contains($help, "d.push('ADX ' + c.regime_adx_trending)") && str_contains($help, "d.push('ambiguo = tendencia')")
    && str_contains($help, "d.push('solo ' + c.allowed_regimes.map(r => RG[r] || r).join(' + '))"));

echo $fails === 0 ? "RESULTADO: TODO OK\n" : "RESULTADO: {$fails} FALLO(S)\n";
exit($fails === 0 ? 0 : 1);
