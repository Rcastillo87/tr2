<?php
/**
 * RQ-01.4 (PHP puro): lista de backtests guardados.
 * - filters(): solo valores conocidos; moneda saneada; orden por defecto «recent».
 * - normalized()/rating(): las mismas cifras que la tarjeta del historial (fracciones antiguas pasadas a %).
 * - Cableado (estático): filtros en SQL, enriquecimiento con dos consultas agregadas (sin N+1), ruta y botón.
 * La prueba contra la base real es saved_backtests_screen_test.php (corre al instalar).
 * Uso: cd <raíz del proyecto> && php tests/Forensic/saved_backtests_test.php
 */
declare(strict_types=1);

namespace App\Helpers {
    // D-70: la calificación real (fórmula única; su prueba es rating_unified_test.php)
    require_once getcwd() . '/app/Helpers/RatingHelper.php';
    require_once getcwd() . '/app/Support/SearchLabels.php';   // p155: etiquetas del filtro
}

namespace {
    $root = getcwd();
    $fails = 0;
    $check = function (string $name, bool $ok, $d = '') use (&$fails): void {
        $fails += $ok ? 0 : 1;
        printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
    };
    $file = "{$root}/app/Services/SavedBacktests.php";
    $check('L0: existe App\Services\SavedBacktests', is_file($file));
    if (is_file($file)) {
        require $file;
        $S = 'App\Services\SavedBacktests';

        $f = $S::filters(['strategy' => '7', 'paper' => 'active', 'origin' => 'unknown', 'symbol' => " ena'; drop", 'interval' => '24 0',
                          'labels' => ['pf', 'gain'], 'loss' => '1']);
        $check('L1: filtros válidos se conservan; la moneda queda en letras y números en mayúsculas; p155: temporalidad, etiquetas y pérdidas',
            $f === ['strategy' => 7, 'paper' => 'active', 'origin' => 'unknown', 'symbol' => 'ENADROP', 'interval' => '240',
                    'labels' => ['gain', 'pf'], 'loss' => true], $f);
        $g = $S::filters(['strategy' => '7x', 'paper' => 'x', 'origin' => 'search ', 'symbol' => '', 'interval' => '', 'labels' => 'gain', 'loss' => 'si']);
        $empty = ['strategy' => null, 'paper' => null, 'origin' => null, 'symbol' => null, 'interval' => null, 'labels' => [], 'loss' => false];
        $check('L2: valores desconocidos = sin filtro (p155: sin selector de orden: el de «Resultados de búsqueda»)', $g === array_merge($empty, ['labels' => ['gain']]), $g);
        $check('L3: filtros vacíos', $S::filters([]) === $empty);

        $n = $S::normalized(['win_rate' => 0.55, 'avg_monthly_pnl' => -0.012, 'consist_pct' => 0.8]);
        $m = $S::normalized(['win_rate' => 55.0, 'avg_monthly_pnl' => 1.6, 'consist_pct' => 80.0]);
        $check('L4: win rate y consistencia en fracción pasan a %; el retorno mensual nunca se escala (0,71 % sigue 0,71 %)',
            abs($n['wr'] - 55) < 1e-9 && $n['ret'] === -0.012 && abs($n['consist'] - 80) < 1e-9
            && $m === ['wr' => 55.0, 'ret' => 1.6, 'consist' => 80.0]
            && $S::normalized(['avg_monthly_pnl' => 0.71])['ret'] === 0.71, [$n, $m]);
        $mm = ['rating' => 4.2, 'profit_factor' => 1.55, 'total_return_pct' => 13.39, 'max_drawdown_pct' => 5.0, 'consist_pct' => 43.5,
               'total_trades' => 53];
        $check('L5: D-70: siempre la fórmula vigente (no la calificación guardada)',
            $S::rating($mm) === \App\Helpers\RatingHelper::fromMetrics($mm) && $S::rating($mm) !== 4.2, $S::rating($mm));
    $hist = (string) @file_get_contents("{$root}/resources/views/backtesting/history.blade.php");
    $check('L7: el historial ya no multiplica por 100 el retorno mensual', ! str_contains($hist, '$ret *= 100'));
        $check('L6: catálogos de estado y origen', array_keys($S::PAPER) === ['active', 'stopped', 'none']
            && array_keys($S::ORIGINS) === ['search', 'manual', 'unknown']);
    }

    $svc = (string) @file_get_contents($file);
    $check('W1: estado en Paper filtrado en SQL con EXISTS (no en PHP)', substr_count($svc, '->whereExists(') >= 2
        && str_contains($svc, '->whereNotExists($configs(true))') && str_contains($svc, "'none'    => \$q->whereNotExists(\$configs())"));
    $check('W2: la página se enriquece con 4 consultas agregadas (configs por backtest, trades cerrados por config, búsquedas existentes, resultados borrados p146)',
        substr_count($svc, "DB::table(") === 4 && str_contains($svc, 'DB::table(\'param_search_deletions\')->whereIn(\'run_id\', $runIds)') && str_contains($svc, "->where('status', 'closed')")
        && str_contains($svc, "->groupBy('paper_strategy_config_id')"));
    $check('W3: moneda exacta (de la lista) con parámetro enlazado', str_contains($svc, "WHERE s = ?)', [\$f['symbol']]")
        && str_contains($svc, 'SELECT DISTINCT s FROM backtests'));
    $check('W4: Trades/mes con la regla de las configs', str_contains($svc, 'StrategyConfigSync::tradesPerMonth('));
    $web = (string) @file_get_contents("{$root}/routes/web.php");
    $ctl = (string) @file_get_contents("{$root}/app/Http/Controllers/BacktestingController.php");
    $idx = (string) @file_get_contents("{$root}/resources/views/strategies/index.blade.php");
    $check('W5: UNA vista: /history/{strategy?} (Gate) usa SavedBacktests; p152: sin la dirección vieja /guardados; botón «Historial de backtests» (todas) en Estrategias; sin vista saved',
        str_contains($web, "Route::get('/history/{strategy?}',")
        && (bool) preg_match('/function history\(Request \$request, \\\\App\\\\Services\\\\SavedBacktests \$saved, \?Strategy \$strategy = null\)\s*\{\s*Gate::authorize\(\'viewAnalysisTools\'\)/', $ctl)
        && ! str_contains($ctl, 'public function saved(') && ! str_contains($web, "'/guardados'")
        && ! str_contains($idx, "route('backtesting.saved')") && str_contains($idx, "<a href=\"{{ route('backtesting.history') }}\"") && ! is_file("{$root}/resources/views/backtesting/saved.blade.php"));
    $check('W6: p155: orden de «Resultados de búsqueda» y filtro de etiquetas sobre TODO el conjunto filtrado (con tope), no solo la página',
        str_contains($svc, '->limit(self::MAX_SORTED)->get())') && str_contains($svc, '->sort(fn (array $a, array $b) => BacktestBoard::compare($a, $b))')
        && str_contains($svc, '->forPage($page, self::PER_PAGE)'));

    echo "\nRESULTADO: " . ($fails === 0 ? 'TODO OK' : "{$fails} FALLO(S)") . "\n";
    exit($fails === 0 ? 0 : 1);
}
