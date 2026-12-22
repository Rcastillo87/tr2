<?php
/**
 * p173 (dueño 20-dic, D-105): la consistencia cuenta solo los meses con operaciones (24 meses con 3 sin operar = 21).
 * C1 BacktestMonths: un mes sin operaciones no cuenta; uno sin el dato (guardado viejo) sí; varias monedas: cuenta si
 *    operó alguna y es positivo si la suma es > 0
 * C2 estrellas (RatingHelper): la nota de «meses positivos» usa la regla nueva; sin el dato, igual que antes
 * C3 Historial / tarjetas (BacktestBoard::summary, SavedBacktests::cardFor): recalculada desde los meses guardados
 *    (un backtest guardado con la regla vieja muestra la nueva), con «positivos/activos»
 * C4 búsqueda (ParamSearchService): con las operaciones por mes ('mn') exacta; sin ellas, retorno 0 = sin operar
 * C5 todos los lugares usan la misma función (controlador, resultado, tarjeta, Historial, búsqueda)
 * PHP puro. Uso: php tests/Forensic/consistency_active_months_test.php (desde la raíz)
 */
declare(strict_types=1);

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
use App\Support\BacktestMonths as BM;

// 6 meses: +, −, sin operar, +, sin operar, +  → activos 4, positivos 3 → 75 % (antes 3/6 = 50 %)
$raw = [];
foreach ([[1.0, 5], [-2.0, 4], [0.0, 0], [3.0, 6], [0.0, 0], [0.5, 2]] as $i => [$pct, $n]) {
    $raw[] = ['month' => sprintf('2026-%02d', $i + 1), 'total_trades' => $n, 'total_pnl_pct' => $pct];
}
$built = BM::build($raw, 10000);
$st = BM::stats($built);
$old = array_map(fn ($r) => array_diff_key($r, ['total_trades' => 1]), $raw);   // guardado viejo sin el dato
$two = BM::activeConsistency([BM::build($raw, 10000), BM::build([
    ['month' => '2026-03', 'total_trades' => 2, 'total_pnl_pct' => -1.0],   // B opera el mes en que A no: activo y negativo
    ['month' => '2026-05', 'total_trades' => 1, 'total_pnl_pct' => 0.4],    // activo y positivo
], 10000)], ['2026-01' => 1.0, '2026-02' => -2.0, '2026-03' => -1.0, '2026-04' => 3.0, '2026-05' => 0.4, '2026-06' => 0.5]);
$check('C1 un mes sin operaciones no cuenta (3/4 = 75 %, no 3/6); sin el dato cuenta; varias monedas: activo si operó alguna',
    $st['consist'] === 75.0 && abs($st['avg'] - 2.5 / 6) < 1e-9
    && BM::isActive(['total_trades' => 0]) === false && BM::isActive(['total_trades' => 3]) === true && BM::isActive([]) === true
    && BM::stats(BM::build($old, 10000))['consist'] === 50.0
    && $two === ['pct' => 66.7, 'active' => 6, 'positive' => 4]
    && BM::activeConsistency([], []) === ['pct' => 0.0, 'active' => 0, 'positive' => 0], [$st, $two]);

$agg = ['total_trades' => 60, 'profit_factor' => 1.6, 'total_return_pct' => 2.5, 'max_drawdown_pct' => 3.0];
$in = App\Helpers\RatingHelper::inputs($agg, $raw);
$inOld = App\Helpers\RatingHelper::inputs($agg, $old);
$check('C2 estrellas: «meses positivos» con la regla nueva (75 %); sin el dato, como antes (50 %)',
    abs($in['consist'] - 75.0) < 1e-9 && abs($inOld['consist'] - 50.0) < 1e-9
    && App\Helpers\RatingHelper::forMetrics($agg, $raw)['parts']['consist'] === 5
    && App\Helpers\RatingHelper::forMetrics($agg, $old)['parts']['consist'] === 3, [$in, $inOld]);

// Backtest guardado con la regla vieja: consist_pct = 50 guardado; los meses dicen 75 %
$m = $agg + ['win_rate' => 55, 'consist_pct' => 50.0, 'avg_monthly_pnl' => 0.42, 'trades_by_symbol' => ['ENAUSDT' => 60],
    'individual_results' => [['symbol' => 'ENAUSDT', 'aggregate_metrics' => $agg + ['initial_balance' => 10000], 'monthly_breakdown' => $raw]]];
$card = App\Services\SavedBacktests::cardFor($m, ['start_date' => '2026-01-01', 'end_date' => '2026-06-30'], ['ENAUSDT'], 6);
$noMonths = App\Services\SavedBacktests::cardFor(array_diff_key($m, ['individual_results' => 1]), [], ['ENAUSDT'], 6);
$check('C3 Historial y tarjetas: recalculada desde los meses (75 % · 3/4) aunque se guardó 50 %; sin meses, la guardada',
    $card['summary']['consist_pct'] === 75.0 && $card['consist'] === 75.0
    && $card['summary']['active_months'] === 4 && $card['summary']['positive_active_months'] === 3
    && $noMonths['consist'] === 50.0 && $noMonths['summary']['active_months'] === 0, [$card['summary'], $noMonths['summary']]);

$PS = App\Services\ParamSearchService::class;
$mPct = [1.0, -2.0, 0.0, 3.0, 0.0, 0.5];
$exact = $PS::activeMonths(['m' => $mPct, 'mn' => [5, 4, 0, 6, 2, 2]], $mPct);   // mes 5: operó y quedó en 0 exacto
$approx = $PS::activeMonths(['m' => $mPct], $mPct);
$check('C4 búsqueda: con operaciones por mes, exacta (un mes que operó y quedó en 0 cuenta); sin ellas, retorno 0 = sin operar',
    $PS::consistency($mPct, $exact) === 60.0 && $PS::consistency($mPct, $approx) === 75.0
    && $PS::consistency([], []) === 0.0, [$exact, $approx]);

$ctrl = $read('app/Http/Controllers/BacktestingController.php');
$res = $read('resources/views/backtesting/partials/results.blade.php');
$ps = $read('app/Services/ParamSearchService.php');
$cardV = $read('resources/views/trading/partials/_config_card.blade.php');
$check('C5 una sola regla: controlador y resultado con activeConsistency; búsqueda con mn; tarjeta e Historial muestran positivos/activos',
    str_contains($ctrl, '$consistGlobal = \App\Support\BacktestMonths::activeConsistency($builtList, $monthlyTotals)[\'pct\'];')
    && str_contains($res, "\$consistGlobal = \\App\\Support\\BacktestMonths::activeConsistency(array_column(\$bySymbol, 'months'), \$monthlyTotals)['pct'];")
    && str_contains($ps, '$active = self::activeMonths($s, $months);') && str_contains($ps, "'consist_pct'      => \$activeMonthsCount ? round(\$positive / \$activeMonthsCount * 100, 1) : 0.0,")
    && str_contains($cardV, "{{ \$m['positive_active_months'] ?? 0 }}/{{ \$m['active_months'] }}")
    && str_contains($read('resources/views/backtesting/history.blade.php'), "{{ \$m['positive_active_months'] ?? 0 }}/{{ \$m['active_months'] }}")
    && str_contains($read('resources/views/param-search/board.blade.php'), '${m.positive_active_months ?? 0}/${m.active_months}')
    && str_contains($read('app/Helpers/RatingHelper.php'), "fn (\$x) => ! array_key_exists('total_trades', (array) \$x) || (int) \$x['total_trades'] > 0));"));

echo $fails === 0 ? "TODO OK\n" : "{$fails} FALLOS\n";
exit($fails === 0 ? 0 : 1);
