<?php
/**
 * p180 (D-111): Edge, etiquetas y estrellas «por cada 1 % de riesgo». PHP puro (solo clases de app/, sin Laravel ni base).
 * El mismo backtest con 0,3 % de riesgo (retorno y caída ×0,3; mismas operaciones, PF, win rate y meses positivos) debe
 * dar el MISMO Edge, las MISMAS etiquetas y las MISMAS estrellas que con 1 %; la ganancia y la caída reales no cambian.
 * Con el código anterior, 0,3 % bajaba el Edge a un tercio, quitaba «Ganancia alta», daba «Drawdown bajo» de regalo y
 * subía la nota de la caída.
 * Uso: cd <raíz del proyecto> && php tests/Forensic/risk_normalized_metrics_test.php
 */
declare(strict_types=1);

namespace {
    $root = getcwd();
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
    $RH = 'App\Helpers\RatingHelper';
    $SL = 'App\Support\SearchLabels';
    $S = 'App\Services\SavedBacktests';

    // Un backtest a 1 % y el mismo a k × riesgo: lo que crece con el riesgo (retornos, caídas) × k; el resto igual
    $make = function (float $k): array {
        $monthly = [];
        for ($i = 0; $i < 24; $i++) {
            $monthly[] = ['month' => sprintf('%d-%02d', 2025 + intdiv($i, 12), $i % 12 + 1), 'total_pnl_pct' => ($i % 4 === 3 ? -1.0 : 2.5) * $k, 'total_trades' => 3];
        }
        $agg = ['total_trades' => 72, 'win_rate' => 56.0, 'sharpe_ratio' => 1.3, 'profit_factor' => 1.6, 'total_return_pct' => 54.0 * $k,
                'max_drawdown_pct' => 9.0 * $k, 'max_drawdown_floating_pct' => 12.0 * $k, 'initial_balance' => 10000];
        $m = $agg + ['avg_monthly_pnl' => 2.25 * $k, 'consist_pct' => 75.0, 'trades_by_symbol' => ['SOLUSDT' => 72],
             'individual_results' => [['symbol' => 'SOLUSDT', 'aggregate_metrics' => $agg, 'monthly_breakdown' => $monthly]]];
        $cp = ['start_date' => '2025-01-01', 'end_date' => '2026-12-31', 'risk_per_trade_pct' => $k];

        return [$m, $cp];
    };
    [$m1, $cp1] = $make(1.0);
    [$m3, $cp3] = $make(0.3);
    $c1 = $S::cardFor($m1, $cp1, ['SOLUSDT'], 24);
    $c3 = $S::cardFor($m3, $cp3, ['SOLUSDT'], 24);

    // A · riesgo leído
    $check('A1: riesgo de la configuración; 1 % si falta, es 0, negativo o texto', $RH::riskOf(['risk_per_trade_pct' => '0.3']) === 0.3
        && $RH::riskOf([]) === 1.0 && $RH::riskOf(['risk_per_trade_pct' => 0]) === 1.0 && $RH::riskOf(['risk_per_trade_pct' => -1]) === 1.0
        && $RH::riskOf(['risk_per_trade_pct' => 'x']) === 1.0);
    $check('A2: el resumen lleva el riesgo y las búsquedas (sin riesgo) cuentan 1 %', $c3['summary']['risk_pct'] === 0.3
        && $c1['summary']['risk_pct'] === 1.0 && $SL::riskOf([]) === 1.0 && $SL::riskOf(['risk_pct' => 0.6]) === 0.6);

    // B · Edge
    $check('B1: Edge a 1 % = retorno ÷ operaciones (como siempre)', $c1['edge']['pct'] === round(54.0 / 72, 2), $c1['edge']);
    $check('B2: Edge a 0,3 % = el mismo que a 1 % (÷ riesgo) y mismo color', $c3['edge'] === $c1['edge'], [$c1['edge'], $c3['edge']]);
    $check('B3: Edge con 0,6 %: retorno 18 / 30 operaciones / 0,6 = 1', $SL::edge(['total_trades' => 30, 'total_return_pct' => 18.0, 'risk_pct' => 0.6]) === 1.0);

    // C · etiquetas
    $check('C1: mismas etiquetas a 1 % y a 0,3 %', $c1['labels'] === $c3['labels'], [$c1['labels'], $c3['labels']]);
    $check('C2: «Ganancia alta» se mantiene a 0,3 % (16,2 % real = 54 % por 1 %)', in_array('gain', $c3['labels'], true));
    $check('C3: «Drawdown bajo» no se regala a 0,3 % (3,6 % real = 12 % por 1 % > 10 %)', ! in_array('dd', $c3['labels'], true)
        && ! in_array('dd', $c1['labels'], true));
    $check('C4: «Edge alto» igual a 1 % y a 0,3 %', in_array('edge', $c1['labels'], true) && in_array('edge', $c3['labels'], true));

    // D · estrellas
    $check('D1: mismas estrellas a 1 % y a 0,3 %', $c1['rating'] === $c3['rating'], [$c1['rating'], $c3['rating']]);
    $d1 = $RH::detail(1.6, 54.0, 9.0, 75.0, 72);
    $d3 = $RH::detail(1.6, 16.2, 2.7, 75.0, 72, 0.3);
    $check('D2: la nota de la caída se mide por 1 % de riesgo (2,7 % a 0,3 % = 9 % a 1 %)', $d1['parts'] === $d3['parts']);
    $check('D3: «retorno ÷ caída» no depende del riesgo', $d1['recovery'] === $d3['recovery']);
    $check('D4: sin el riesgo (como antes) la caída de 2,7 % sacaba más nota: la corrección cambia algo',
        $RH::detail(1.6, 16.2, 2.7, 75.0, 72)['parts']['dd'] > $d3['parts']['dd']);
    $check('D5: cada moneda hereda el riesgo del backtest (fromMetrics)', $RH::fromMetrics($m3 + ['risk_per_trade_pct' => 0.3]) === $RH::fromMetrics($m1));
    $check('D6: sin riesgo en las métricas = 1 % (búsquedas y backtests a 1 %: igual que antes)', $RH::fromMetrics($m1) === $RH::fromMetrics($m1 + ['risk_per_trade_pct' => 1]));

    // E · lo real no cambia
    $check('E1: la ganancia y la caída reales se muestran tal cual', $c3['summary']['total_return_pct'] === round(54.0 * 0.3, 2)
        && $c3['summary']['max_drawdown_floating_pct'] === 12.0 * 0.3);

    // F · todos los lugares usan el riesgo
    $check('F1: tarjeta (Historial, Cuentas, ventana ⚙, comparación): estrellas y resumen con el riesgo de config_params',
        str_contains($read('app/Services/SavedBacktests.php'), "\$rating = self::rating(\$m + ['risk_per_trade_pct' => \$risk]);")
        && str_contains($read('app/Services/SavedBacktests.php'), 'BacktestBoard::summary($m, $n, $rating, $months, $monthsCount, $risk);'));
    $check('F2: config de Paper/Real (star_rating), Estrategias y resultado del backtest (también al abrir uno guardado)',
        str_contains($read('app/Services/StrategyConfigSync.php'), "RatingHelper::fromMetrics(\$m + ['risk_per_trade_pct' => RatingHelper::riskOf((array) \$runParams)])")
        && str_contains($read('resources/views/strategies/index.blade.php'), "RatingHelper::riskOf((array) (\$bt_obj->config_params ?? []))")
        && str_contains($read('resources/views/backtesting/partials/results.blade.php'), "\$runRisk = \\App\\Helpers\\RatingHelper::riskOf((array) (\$result['save_payload']['config_params'] ?? (\$implementParams ?? [])));")
        && str_contains($read('resources/views/backtesting/partials/results.blade.php'), "forMetrics(\$ia + ['risk_per_trade_pct' => \$runRisk], \$monthly)"));
    $hist = $read('resources/views/backtesting/history.blade.php');
    $cardV = $read('resources/views/trading/partials/_config_card.blade.php');
    $modal = $read('resources/views/trades/_config_modal.blade.php');
    $check('F3: nota «por 1 % de riesgo» junto al Edge solo si el riesgo no es 1 % (Historial, Cuentas, ventana ⚙)',
        substr_count($hist . $cardV, "@if((\$m['risk_pct'] ?? 1) != 1)<small class=\"hb-edge-note\"") === 2
        && str_contains($modal, "@if((\$card['summary']['risk_pct'] ?? 1) != 1) por 1 % de riesgo @endif")
        && str_contains($read('resources/views/param-search/_cards.blade.php'), '.hb-edge-note {'));
    $check('F4: la explicación del Edge dice «por cada 1 % de riesgo» (también en la búsqueda)',
        substr_count($hist . $cardV . $read('resources/views/param-search/board.blade.php'), 'Edge por operación, por cada 1 % de riesgo') === 3);

    echo "\nRESULTADO: " . ($fails === 0 ? 'TODO OK' : "{$fails} FALLO(S)") . "\n";
    exit($fails === 0 ? 0 : 1);
}
