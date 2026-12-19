<?php
/**
 * p168 (dueño 19-dic, D-101): el resultado del backtest se muestra con la tarjeta del Historial y, si se edita un backtest
 * guardado, con la comparación «guardado / ahora / cambio» de lo más relevante.
 * R1 cardFor (PHP puro) es la MISMA tarjeta del Historial: enrich() la usa; cifras de un caso conocido
 * R2 compare(): 11 filas en orden; más es mejor salvo la caída (menos es mejor) y operaciones/mes (sin «mejor»)
 * R3 compare(): igual = «same» sin «-0»; si falta un lado, «neutral» y sin cambio; redondeo a los decimales de la fila
 * R4 la pantalla usa la tarjeta con la columna de comparación; las métricas guardadas y las de la tarjeta son las mismas;
 *    la línea «Configuración» y las filas CONSOLIDADO / GUARDADO / COMPARATIVO ya no existen (p168b)
 * R5 las etiquetas se dibujan tras insertar el HTML (SB.cfgTags) y un trailing fijo de 1 % o menos se resalta
 * Uso: php tests/Forensic/backtest_result_card_test.php (desde la raíz)
 */
declare(strict_types=1);

namespace {
    $root = getcwd();
    // PHP puro: solo clases de app/ (sin Laravel ni base); si cardFor/compare llegaran a pedir el framework, la prueba falla
    spl_autoload_register(function (string $c) use ($root): void {
        $f = $root . '/app/' . str_replace('\\', '/', substr($c, 4)) . '.php';
        if (str_starts_with($c, 'App\\') && is_file($f)) {
            require $f;
        }
    });
    $read = fn (string $p) => (string) @file_get_contents("{$root}/{$p}");
    $fails = 0;
    $check = function (string $name, bool $ok, $d = '') use (&$fails): void {
        $fails += $ok ? 0 : 1;
        printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' && ! $ok ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
    };
    $S = 'App\Services\SavedBacktests';

    // Caso conocido: 24 meses, 12 de +2 % y 12 de -1 % alternados (retorno compuesto calculado aquí, no copiado del código)
    $monthly = [];
    for ($i = 0; $i < 24; $i++) {
        $monthly[] = ['month' => sprintf('%d-%02d', 2025 + intdiv($i, 12), $i % 12 + 1), 'total_pnl_pct' => $i % 2 ? -1.0 : 2.0, 'total_trades' => 10];
    }
    $agg = ['total_trades' => 240, 'win_rate' => 55.0, 'sharpe_ratio' => 1.2, 'profit_factor' => 1.4, 'total_return_pct' => 12.0,
            'max_drawdown_pct' => 6.0, 'initial_balance' => 10000];
    $m = $agg + ['avg_monthly_pnl' => 0.5, 'consist_pct' => 50.0, 'trades_by_symbol' => ['ENAUSDT' => 240],
         'individual_results' => [['symbol' => 'ENAUSDT', 'aggregate_metrics' => $agg, 'monthly_breakdown' => $monthly]]];
    $cp = ['start_date' => '2025-01-01', 'end_date' => '2026-12-31', 'trailing_mode' => 'fixed', 'trailing_distance_pct' => 1, 'risk_per_trade_pct' => 1];
    $c = $S::cardFor($m, $cp, ['ENAUSDT'], 24);
    $svc = $read('app/Services/SavedBacktests.php');
    $check('R1 cardFor = tarjeta del Historial (enrich la usa) con cifras correctas',
        str_contains($svc, '$card = self::cardFor($m, (array) ($b->config_params ?? []), (array) ($b->symbols ?? []), (int) $b->months, $meta);')
        && str_contains($svc, 'return $card + [')
        && $c['trades'] === 240 && $c['months'] === 24 && $c['pf'] === 1.4 && $c['wr'] === 55.0 && $c['cfg'] === $cp
        && abs($c['tpm']['ENAUSDT'] - round(240 / ((strtotime('2026-12-31') - strtotime('2025-01-01')) / 86400 / 30.4375), 2)) < 1e-9
        && count($c['tramos']) === 3 && $c['rating'] === \App\Helpers\RatingHelper::fromMetrics($m), $c);

    $worse = $m;
    $worse['profit_factor'] = 0.9; $worse['max_drawdown_pct'] = 9.0; $worse['total_trades'] = 300; $worse['win_rate'] = 55.0;
    $worse['trades_by_symbol'] = ['ENAUSDT' => 300];
    $rows = $S::compare($c, $S::cardFor($worse, $cp, ['ENAUSDT'], 24));
    $check('R2 11 filas en orden; PF que baja = peor; caída que sube = peor; operaciones/mes sin «mejor»',
        array_keys($rows) === ['ret_total', 'ret_month', 'consist', 'pf', 'wr', 'sharpe', 'dd', 'ops_month', 'edge', 'rating', 'test']
        && $rows['pf']['state'] === 'worse' && abs($rows['pf']['delta'] + 0.5) < 1e-9
        && $rows['dd']['state'] === 'worse' && abs($rows['dd']['delta'] - 3.0) < 1e-9
        && $rows['ops_month']['state'] === 'neutral' && abs($rows['ops_month']['delta'] - 2.5) < 1e-9
        && $rows['test']['prev'] === (float) $c['tramos']['test']['ret'] && $rows['edge']['prev'] === (float) $c['edge']['pct']
        && $rows['rating']['prev'] === (float) $c['rating'], $rows);
    $back = $S::compare($S::cardFor($worse, $cp, ['ENAUSDT'], 24), $c);
    $check('R2b al revés: PF que sube y caída que baja = mejor', $back['pf']['state'] === 'better' && $back['dd']['state'] === 'better', $back);

    $same = $S::compare($c, $c);
    $noPrev = $c; unset($noPrev['summary']['max_drawdown_pct'], $noPrev['summary']['max_drawdown_floating_pct']);
    $miss = $S::compare($noPrev, $c);
    $tiny = $c; $tiny['pf'] = 1.4 + 0.004;   // cambio por debajo de los 2 decimales del PF
    $r = $S::compare($tiny, $c);   // -0,004 redondea a «-0»: debe quedar 0
    $check('R3 igual = «same» sin «-0»; sin dato = «neutral» sin cambio; redondeo a los decimales de la fila',
        $same['wr']['state'] === 'same' && $same['wr']['delta'] === 0.0 && (string) $same['wr']['delta'] === '0'
        && $miss['dd']['state'] === 'neutral' && $miss['dd']['delta'] === null && $miss['dd']['prev'] === null
        && $r['pf']['state'] === 'same' && $r['pf']['delta'] === 0.0 && (string) $r['pf']['delta'] === '0', [$same['wr'], $miss['dd'], $r['pf']]);

    $res = $read('resources/views/backtesting/partials/results.blade.php');
    $cmp = $read('resources/views/backtesting/partials/_result_compare.blade.php');
    $check('R4 tarjeta + columna de comparación; mismas métricas al guardar y en la tarjeta; sin la línea «Configuración»',
        str_contains($res, "@include('trading.partials._config_card', [") && str_contains($res, "'side' => 'backtesting.partials._result_compare',")
        && str_contains($res, "'sideData' => ['cur' => \$card, 'prev' => \$prevCard, 'prevBacktest' => \$prevBacktest],")
        && str_contains($res, '$card = \App\Services\SavedBacktests::cardFor($saveMetrics, $runCfg, $symbolsList, $runMonths);')
        && str_contains($res, "\$payload['metrics'] = \$saveMetrics;")
        && str_contains($res, '$prevCard = $prevBacktest ? \App\Services\SavedBacktests::cardFor((array) ($prevBacktest->metrics ?? []),')
        && ! str_contains($res, '$cfgParts') && ! str_contains($res, 'Configuración:')
        && str_contains($cmp, '@foreach(\App\Services\SavedBacktests::compare($prev, $cur) as $row)')
        && str_contains($cmp, "\$stateCls = ['better' => 'sb-pos', 'worse' => 'sb-neg', 'same' => 'sb-muted', 'neutral' => 'sb-muted'];")
        // p168b: el dueño pidió quitar las filas CONSOLIDADO / GUARDADO (PREVIO) / COMPARATIVO (las reemplaza la tarjeta)
        && ! str_contains($res, 'GUARDADO (PREVIO)') && ! str_contains($res, '>COMPARATIVO<') && ! str_contains($res, '>CONSOLIDADO</td>')
        && ! str_contains($res, '$prevM'));

    $run = $read('resources/views/backtesting/run.blade.php');
    $check('R5 etiquetas tras insertar el HTML (SB.cfgTags) y trailing fijo de 1 % o menos resaltado',
        str_contains($run, "@include('param-search._helpers')")
        && (bool) preg_match("/innerHTML = data\.html;\s*\n\s*renderResultCfg\(document\.getElementById\('results-container'\)\);/", $run)
        && str_contains($run, "const tight = cfg.trailing_mode === 'fixed' && parseFloat(cfg.trailing_distance_pct) <= 1;")
        && str_contains($run, "if (tight && t.textContent.startsWith('Trailing fijo')) {")
        && str_contains($read('resources/views/param-search/_helpers.blade.php'), "['Trailing fijo ' + c.trailing_distance_pct + '%")
        && str_contains($read('resources/views/backtesting/partials/_result_card_css.blade.php'), '.sb-tag.bt-tight'));

    echo $fails === 0 ? "TODO OK\n" : "{$fails} FALLOS\n";
    exit($fails === 0 ? 0 : 1);
}
