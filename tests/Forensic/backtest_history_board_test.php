<?php
/**
 * p155 (dueño 09-dic): Historial de backtests con el diseño, el orden, las banderas y las etiquetas de «Resultados de
 * búsqueda», cada backtest en dos líneas, sin perder nada de lo que hacía.
 * A. Puro (App\Support\BacktestBoard): meses desde lo guardado (D-70), tramos 60/20/20, resumen, etiquetas, antigüedad,
 *    orden de la búsqueda y filtro de etiquetas.
 * B. SavedBacktests: filtros nuevos (temporalidad, etiquetas, pérdidas prolongadas) y orden/filtro sobre todo el conjunto.
 * C. Vista: todo lo de antes sigue (Paper, prioridad en Real, probar de nuevo, eliminar, origen, #bt-ID) y lo nuevo.
 * PHP puro, sin Laravel ni base. Uso: cd <raíz del proyecto> && php tests/Forensic/backtest_history_board_test.php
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
foreach (['app/Support/BacktestMonths.php', 'app/Support/SearchLabels.php', 'app/Support/SearchResultSummary.php', 'app/Support/BacktestBoard.php',
          'app/Helpers/RatingHelper.php', 'app/Services/SavedBacktests.php'] as $f) {
    if (is_file("{$root}/{$f}")) {
        require_once "{$root}/{$f}";
    }
}
$B = 'App\\Support\\BacktestBoard';
$ok = class_exists($B);
$check('A0: existe App\\Support\\BacktestBoard', $ok);

if ($ok) {
    // Dos monedas, 24 meses: la consolidada suma las dos mes a mes (como la consistencia guardada, D-70)
    $mk = function (array $pcts) {
        $out = [];
        foreach ($pcts as $i => $p) {
            $out[] = ['month' => sprintf('2025-%02d', $i + 1 > 12 ? $i - 11 : $i + 1) . ($i >= 12 ? 'b' : ''), 'total_pnl_pct' => $p];
        }
        return $out;
    };
    $a = array_fill(0, 24, 1.0);                 // +1 % cada mes
    $b = array_merge(array_fill(0, 14, 0.5), array_fill(0, 5, -1.0), array_fill(0, 5, 2.0));
    $months = fn ($x) => array_map(fn ($i) => sprintf('%04d-%02d', 2024 + intdiv($i, 12), $i % 12 + 1), array_keys($x));
    $mb = fn ($x) => array_map(fn ($k, $p) => ['month' => $k, 'total_pnl_pct' => $p], $months($x), $x);
    $m = ['total_return_pct' => 40.0, 'profit_factor' => 1.6, 'max_drawdown_pct' => 6.0, 'max_drawdown_floating_pct' => 9.0,
          'total_trades' => 120, 'win_rate' => 56.0, 'consist_pct' => 100.0, 'avg_monthly_pnl' => 1.5,
          'individual_results' => [
              ['symbol' => 'BTCUSDT', 'aggregate_metrics' => ['initial_balance' => 10000, 'total_return_pct' => 26.0, 'profit_factor' => 1.7,
                                                             'total_trades' => 70, 'max_drawdown_floating_pct' => 5.0, 'win_rate' => 58],
               'monthly_breakdown' => $mb($a)],
              ['symbol' => 'ETHUSDT', 'aggregate_metrics' => ['initial_balance' => 10000, 'total_return_pct' => 14.0, 'profit_factor' => 1.4,
                                                             'total_trades' => 50, 'max_drawdown_pct' => 9.0, 'win_rate' => 52],
               'monthly_breakdown' => $mb($b)],
          ]];
    $mo = $B::months($m);
    $check('A1: meses consolidados = suma de las monedas mes a mes, en orden (24)', count($mo) === 24
        && abs(array_values($mo)[0] - 1.5) < 1e-9 && abs(array_values($mo)[16] - 0.0) < 1e-9 && array_keys($mo) === array_values(array_unique(array_keys($mo))), array_slice($mo, 0, 3));
    // una moneda que empezó antes (listada segunda): sus meses primeros quedan al principio, no al final
    $late = ['individual_results' => [
        ['symbol' => 'A', 'aggregate_metrics' => ['initial_balance' => 10000], 'monthly_breakdown' => [['month' => '2025-02', 'total_pnl_pct' => 1], ['month' => '2025-03', 'total_pnl_pct' => 1]]],
        ['symbol' => 'B', 'aggregate_metrics' => ['initial_balance' => 10000], 'monthly_breakdown' => [['month' => '2025-01', 'total_pnl_pct' => -5], ['month' => '2025-02', 'total_pnl_pct' => 1]]]]];
    $check('A1b: los meses quedan en orden de calendario aunque las monedas empiecen en meses distintos',
        array_keys($B::months($late)) === ['2025-01', '2025-02', '2025-03'], array_keys($B::months($late)));
    $t = $B::tramos($mo);
    $check('A2: tramos 24 meses = 1–14 Elegir, 15–19 Validación, 20–24 Prueba final (suma de sus meses)',
        $t !== null && $t['is']['from'] === 1 && $t['is']['to'] === 14 && $t['oos']['to'] === 19 && $t['test']['to'] === 24
        && abs($t['is']['ret'] - 21.0) < 1e-9 && abs($t['oos']['ret'] - 0.0) < 1e-9 && abs($t['test']['ret'] - 15.0) < 1e-9, $t);
    $check('A3: sin meses (guardado antes de D-70) o con menos de 3: sin tramos', $B::tramos([]) === null && $B::tramos(['a' => 1, 'b' => 2]) === null);
    $det = $B::bySymbol($m, ['BTCUSDT', 'ETHUSDT']);
    $check('A4: detalle por moneda (retorno, PF, operaciones, caída flotante o la de cierres, win rate)',
        $det['BTCUSDT'] === ['ret' => 26.0, 'pf' => 1.7, 'n' => 70, 'dd' => 5.0, 'wr' => 58.0] && $det['ETHUSDT']['dd'] === 9.0
        && $B::bySymbol($m, ['BTCUSDT']) === ['BTCUSDT' => $det['BTCUSDT']], $det);
    $n = \App\Services\SavedBacktests::normalized($m);
    $s = $B::summary($m, $n, 4.2, $mo, 24);
    $check('A5: resumen con las claves de la búsqueda: retorno guardado, caída flotante, racha de pérdidas, meses positivos',
        $s['total_return_pct'] === 40.0 && $s['ret_approx'] === false && $s['max_drawdown_floating_pct'] === 9.0 && $s['rating'] === 4.2
        && $s['loss_streak'] === 0 && $s['positive_months'] === 19 && $s['months_count'] === 24, $s);
    $old = ['profit_factor' => 1.2, 'total_trades' => 40, 'win_rate' => 0.5, 'consist_pct' => 0.6, 'avg_monthly_pnl' => 0.5];
    $so = $B::summary($old, \App\Services\SavedBacktests::normalized($old), 2.0, [], 24);
    $check('A6: backtest viejo sin retorno ni meses: ≈ promedio × meses, sin racha (no se inventa)',
        $so['ret_approx'] === true && abs($so['total_return_pct'] - 12.0) < 1e-9 && $so['loss_streak'] === null && $so['win_rate'] === 50.0, $so);
    $lossy = array_merge(array_fill(0, 10, 1.0), [-1.0, -2.0, -0.5], array_fill(0, 11, 1.0));
    $check('A7: racha de pérdidas: 3 meses seguidos en negativo → alerta (SearchLabels)',
        \App\Support\SearchLabels::lossAlert($B::summary($m, $n, 4.2, array_combine($months($lossy), $lossy), 24)));
    $labs = $B::labels($s, $t, null);
    $check('A8: etiquetas de la búsqueda con el resumen (ganancia >30, WR ≥55, consistencia >70, DD ≤10, PF ≥1,5), en su orden',
        $labs === ['gain', 'wr', 'cons', 'dd', 'pf'], $labs);
    $check('A9: «Robustez» solo si la foto de su búsqueda la tenía (p146)',
        $B::labels($s, $t, ['snapshot' => ['labels' => ['gain', 'robust']]]) === ['gain', 'wr', 'cons', 'dd', 'pf', 'robust']
        && ! in_array('robust', $B::labels($s, $t, ['snapshot' => ['labels' => ['gain']]]), true));
    $now = new DateTimeImmutable('2026-12-09T12:00:00Z');
    $check('A10: bandera como la búsqueda: <30 d fresca, 30–90 d, >90 d vencida; sin fecha: sin bandera',
        $B::age('2026-12-01T00:00:00Z', $now) === ['days' => 8, 'age' => 'fresh'] && $B::age('2026-10-01T00:00:00Z', $now)['age'] === 'aging'
        && $B::age('2026-08-01T00:00:00Z', $now)['age'] === 'stale' && $B::age(null, $now) === ['days' => null, 'age' => null]
        && $B::age('2026-11-09T12:00:00Z', $now)['age'] === 'aging');
    $row = fn (float $test, float $ret, float $rating) => ['tramos' => ['test' => ['ret' => $test]], 'summary' => ['total_return_pct' => $ret, 'rating' => $rating, 'consist_pct' => 50, 'max_drawdown_pct' => 5]];
    $list = ['a' => $row(-1, 90, 5), 'b' => $row(2, 20, 3), 'c' => $row(3, 40, 2), 'd' => ['tramos' => null, 'summary' => ['total_return_pct' => 95, 'rating' => 5]]];
    uasort($list, [$B, 'compare']);
    $check('A11: orden de «Resultados de búsqueda» (p176, D-107): más ganancia en la prueba final ↓ (c +3, b +2, a −1); sin tramos, al final',
        array_keys($list) === ['c', 'b', 'a', 'd'], array_keys($list));
    $r1 = ['labels' => ['gain', 'pf'], 'loss_alert' => false];
    $check('A12: filtro: cumple TODAS las etiquetas elegidas (p158, D-94: sin filtro de pérdidas prolongadas)',
        $B::passes($r1, ['gain', 'pf']) && ! $B::passes($r1, ['gain', 'wr']) && $B::passes($r1, []));
}

// ── B. SavedBacktests ──
$S = 'App\\Services\\SavedBacktests';
$f = class_exists($S) ? $S::filters(['interval' => '240', 'labels' => ['gain', 'xx', 'pf'], 'loss' => '1', 'sort' => 'rating']) : [];
$check('B1: filtros: temporalidad y etiquetas conocidas (las otras se ignoran); sin selector de orden; p158: «loss» se ignora',
    ($f['interval'] ?? null) === '240' && ($f['labels'] ?? null) === ['gain', 'pf'] && ! array_key_exists('loss', $f)
    && ! array_key_exists('sort', $f) && class_exists($S) && $S::filters([])['labels'] === [], $f);
$sv = $read('app/Services/SavedBacktests.php');
$check('B2: orden y filtro de etiquetas sobre TODO el conjunto filtrado (tope MAX_SORTED) y después la página',
    str_contains($sv, "\$all = \$this->enrich(\$this->query(\$f)->limit(self::MAX_SORTED)->get())\n            ->filter(fn (array \$r) => BacktestBoard::passes(\$r, \$f['labels']))\n            ->sort(fn (array \$a, array \$b) => BacktestBoard::compare(\$a, \$b))->values();")
    && str_contains($sv, "\$q->where('interval', \$f['interval']);"));
$check('B3: la bandera usa la fecha de la búsqueda de origen; manual: la del backtest',
    str_contains($sv, "\$age = BacktestBoard::age(\$b->origin === BacktestOrigin::SEARCH && ! empty(\$meta['search_at'])\n                ? (string) \$meta['search_at'] : \$b->updated_at?->toIso8601String(), \$now);"));

// ── C. Vista ──
$v = $read('resources/views/backtesting/history.blade.php');
$ctl = $read('app/Http/Controllers/BacktestingController.php');
$check('C1: se mantiene: Implementar/Detener/Eliminar con confirmación, Probar de nuevo, prioridad en Real ★/☆ por moneda',
    str_contains($v, "onclick=\"confirmImplement({{ \$r['id'] }})\"") && str_contains($v, "onclick=\"confirmStop({{ \$r['id'] }})\"")
    && str_contains($v, "onclick=\"confirmDelete({{ \$r['id'] }})\"") && str_contains($v, "route('backtesting.run') }}?backtest_id={{ \$r['id'] }}")
    && str_contains($v, "route('backtesting.toggle-preferred', \$r['id'])") && str_contains($v, "onclick=\"confirmPreferred(")
    && str_contains($v, 'Prioridad en Real:') && str_contains($v, "window.confirmPreferred = function"));
$check('C2: se mantiene: enlace a la búsqueda de origen o «resultado borrado», config #, trades de Paper, #bt-ID resaltado',
    str_contains($v, "route('strategies.search.show', \$r['run_id'])") && str_contains($v, "' · resultado borrado'")
    && str_contains($v, "config #{{ implode(', #', \$r['config_ids']) }}") && str_contains($v, "<div id=\"bt-{{ \$r['id'] }}\" class=\"hb-row bt-card")
    && str_contains($v, "@include('param-search._cards')") && str_contains($read('resources/views/param-search/_cards.blade.php'), '.hb-row:target'));   // p159: estilos en el parcial compartido
$check('C3: lo de «Resultados de búsqueda»: etiquetas que filtran (todas) + pérdidas prolongadas, banderas, configuración de color',
    // p158 (D-94): cada etiqueta con su umbral; sin el filtro de pérdidas prolongadas (la alerta sigue en la tarjeta)
    str_contains($v, "@foreach(\$labelDefs as \$k => [\$icon, \$name, \$threshold])") && str_contains($v, '{{ $icon }} {{ $name }} ({{ $threshold }})')
    && ! str_contains($v, 'Solo con pérdidas prolongadas') && str_contains($v, "class=\"hb-row bt-card {{ \$r['age'] ?? '' }}\"")
    && str_contains($v, "SB.cfgTags(JSON.parse(el.dataset.cfg || '{}'))") && str_contains($v, "@include('param-search._helpers')")
    && str_contains($ctl, "\$labelDefs = \\App\\Support\\SearchLabels::defs();"));
$check('C4: dos líneas: retorno + ganancia/mes, métricas (consistencia, PF, DD, trades + trades/mes, WR), tramos en barras, Paper, acciones; abajo configuración y etiquetas',
    str_contains($v, '<span>Backtest</span><span>Retorno ↓</span><span>Métricas</span><span>Tramos</span><span>Paper · prioridad en Real</span>')
    && str_contains($v, "{{ \$pct(\$r['ret_month'], 2) }} / mes") && str_contains($v, "{{ \$fmtTpm(\$r['tpm']) }}/mes")
    && str_contains($v, "@foreach(['is' => 'Elegir', 'oos' => 'Validación', 'test' => 'Prueba final'] as \$k => \$name)")
    && str_contains($v, '<div class="hb-bot">'));
$check('C5: sin meses guardados no se inventan tramos; retorno aproximado marcado con ≈',
    str_contains($v, 'guardado sin sus meses: vuelve a guardarlo para verlos') && str_contains($v, "{{ \$m['ret_approx'] ? '≈ ' : '' }}"));
$check('C6: sin selector de orden (el orden es el de la búsqueda) y con filtro de temporalidad',
    ! str_contains($v, 'name="sort"') && str_contains($v, '<select name="interval"') && str_contains($ctl, "\$intervals = \$saved->intervals();"));

echo "\nRESULTADO: " . ($fails === 0 ? 'TODO OK' : "{$fails} FALLO(S)") . "\n";
exit($fails === 0 ? 0 : 1);
