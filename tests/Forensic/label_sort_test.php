<?php
/**
 * p187 (dueño 24-dic, D-116): las ETIQUETAS ORDENAN, no filtran, en «Resultados de búsqueda», el Historial y Trading › Cuentas.
 * O1 SearchLabels::sortValues: qué mide cada etiqueta (mayor = mejor; caída en negativo; por cada 1 % de riesgo; sin dato, null)
 *    p188: en tramos (SORT_STEP) para que actúe el siguiente orden; '_final' = Prueba final exacta, último desempate
 * O7 p188: los botones ya no muestran umbral (nombre y sentido); ⚡ para el Edge
 * O2 compareBy: el ejemplo del dueño (A, B, C): por win rate, por win rate y caída, por caída y win rate; sin valor al final
 * O3 Historial: las etiquetas llegan en el orden marcado y ordenan todo el conjunto; la Prueba final desempata; ya no filtran
 * O4 «Resultados de búsqueda»: el enfoque filtra, las etiquetas ordenan con los valores del servidor; número de orden (①, ②…)
 * O5 Trading › Cuentas: las tarjetas se reordenan dentro de su lista (sin ocultarse); sin etiquetas, el orden con que llegaron
 * O6 los valores de orden viajan en cada fila de las tres pantallas
 * PHP puro, sin Laravel. Uso: cd <raíz del proyecto> && php tests/Forensic/label_sort_test.php
 */
declare(strict_types=1);

$root = getcwd();
$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' && ! $ok ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
$read = fn (string $p): string => (string) @file_get_contents("{$root}/{$p}");

require "{$root}/app/Support/SearchLabels.php";
$L = 'App\Support\SearchLabels';

if (! method_exists($L, 'sortValues') || ! method_exists($L, 'compareBy')) {
    $check('O0: SearchLabels::sortValues y compareBy existen', false);
} else {
    // ── O1
    $s = ['total_return_pct' => 12.0, 'win_rate' => 61.0, 'consist_pct' => 70.0, 'max_drawdown_floating_pct' => 1.2,
          'max_drawdown_pct' => 0.9, 'profit_factor' => 1.6, 'total_trades' => 60, 'risk_pct' => 0.3];
    $v = $L::sortValues($s, 4.5);
    $check('O1: ganancia y caída por cada 1 % de riesgo (12 ÷ 0,3 = 40; −1,2 ÷ 0,3 = −4, la flotante) en tramos: ganancia 40, win rate 61 → 60, consistencia 70, PF 1,6, prueba final 4,5 → 4, y la Prueba final exacta al final',
        $v === ['gain' => 40.0, 'wr' => 60.0, 'cons' => 70.0, 'dd' => -4.0, 'pf' => 1.6, 'robust' => 4.0,
                'edge' => floor($L::edge($s) / 0.05 + 1e-9) * 0.05, '_final' => 4.5]
        && array_keys($L::SORTS) === array_keys($L::LABELS), $v);
    // p188: dos con ganancia casi igual (34,27 y 34,31: mismo tramo de 5) → decide el segundo orden (edge)
    $x = $L::sortValues(['total_return_pct' => 34.27, 'total_trades' => 100, 'max_drawdown_pct' => 5, 'profit_factor' => 1.3], 1.0);
    $y = $L::sortValues(['total_return_pct' => 34.31, 'total_trades' => 40, 'max_drawdown_pct' => 5, 'profit_factor' => 1.3], 9.0);
    $check('O1: ganancia 34,27 y 34,31 caen en el mismo tramo; con ① Ganancia ② Edge decide el edge (0,86 contra 0,34)',
        $x['gain'] === $y['gain'] && $L::compareBy($y, $x, ['gain', 'edge']) === -1 && $L::compareBy($x, $y, ['gain', 'edge']) === 1);
    $check('O1: con ① Ganancia sola, empatadas en el tramo, decide la Prueba final exacta (+9 contra +1)',
        $L::compareBy($y, $x, ['gain']) === -1);
    $z = $L::sortValues(['total_return_pct' => 0, 'total_trades' => 0, 'max_drawdown_pct' => 0, 'profit_factor' => 0], null);
    $check('O1: sin operaciones: caída, PF y edge sin valor (van al final); sin prueba final, robustez sin valor',
        $z['dd'] === null && $z['pf'] === null && $z['edge'] === null && $z['robust'] === null && $z['gain'] === 0.0, $z);

    // ── O2: el ejemplo del dueño
    $row = fn (float $wr, float $dd) => $L::sortValues(['total_return_pct' => 10, 'win_rate' => $wr, 'max_drawdown_pct' => $dd,
        'total_trades' => 50, 'profit_factor' => 1.3], null);
    $rows = ['A' => $row(48, 6), 'B' => $row(61, 9), 'C' => $row(61, 4)];
    $default = ['A', 'C', 'B'];   // orden de siempre: Prueba final (A +12, C +8, B +4)
    $order = function (array $labels) use ($rows, $default, $L) {
        $ids = $default;
        usort($ids, fn ($a, $b) => $L::compareBy($rows[$a], $rows[$b], $labels) ?: array_search($a, $default) <=> array_search($b, $default));

        return $ids;
    };
    $check('O2: sin etiquetas: el orden de siempre (A, C, B)', $order([]) === ['A', 'C', 'B'], $order([]));
    $check('O2: 🎯 Win rate: C, B, A (B y C empatan y desempata la Prueba final); A no desaparece', $order(['wr']) === ['C', 'B', 'A'], $order(['wr']));
    $check('O2: ① Win rate ② Drawdown: C (4 %) antes que B (9 %)', $order(['wr', 'dd']) === ['C', 'B', 'A'], $order(['wr', 'dd']));
    $check('O2: ① Drawdown ② Win rate: manda la caída, de menor a mayor: C, A, B', $order(['dd', 'wr']) === ['C', 'A', 'B'], $order(['dd', 'wr']));
    $check('O2: sin valor va al final aunque las demás sean peores', $L::compareBy(['pf' => null], ['pf' => 0.4], ['pf']) === 1
        && $L::compareBy(['pf' => 0.4], ['pf' => null], ['pf']) === -1 && $L::compareBy(['pf' => 2.0], ['pf' => 2.0], ['pf']) === 0);
}

// ── O3
$sv = $read('app/Services/SavedBacktests.php');
$hv = $read('resources/views/backtesting/history.blade.php');
$check('O3: Historial: las etiquetas en el orden marcado (sin repetir) ordenan TODO el conjunto; la Prueba final desempata; ya no filtran',
    str_contains($sv, "\$labels = array_values(array_unique(array_filter(array_map('strval', (array) (\$in['labels'] ?? [])),")
    && str_contains($sv, "->sort(fn (array \$a, array \$b) => (\$f['labels'] ? SearchLabels::compareBy(\$a['sortv'], \$b['sortv'], \$f['labels']) : 0) ?: BacktestBoard::compare(\$a, \$b))")
    && str_contains($read('app/Support/SearchLabels.php'), "foreach ([...\$labels, '_final'] as \$k) {")
    && ! str_contains($sv, 'BacktestBoard::passes') && ! str_contains($read('app/Support/BacktestBoard.php'), 'function passes('));
$check('O3: Historial: «Ordenar por (en el orden que marques)» con el número de cada una', str_contains($hv, 'Ordenar por (en el orden que marques):')
    && ! str_contains($hv, '<span class="sb-muted">Etiquetas (cumple todas):</span>') && str_contains($hv, "['①', '②', '③', '④', '⑤', '⑥', '⑦'][\$pos]"));

// ── O4
$bv = $read('resources/views/param-search/board.blade.php');
$check('O4: «Resultados de búsqueda»: solo el enfoque filtra; las etiquetas ordenan con los valores del servidor (mayor primero, sin valor al final)',
    str_contains($bv, 'const passes = r => !focOn || (r.focuses || []).includes(focOn);') && ! str_contains($bv, '[...labOn].every(')
    && str_contains($bv, 'const va = a.sortv?.[k] ?? null, vb = b.sortv?.[k] ?? null;') && str_contains($bv, 'if (va === null) return 1;')
    && str_contains($bv, 'return vb - va;') && str_contains($bv, 'if (labOn.size) shown.sort(cmpByLabels)') && ! str_contains($bv, 'SORT_FIELD'));
$check('O4: con su número de orden (①, ②…)', str_contains($bv, "'①②③④⑤⑥⑦'[pos]") && str_contains($bv, 'Ordenar por (en el orden que marques):'));

// ── O5
$av = $read('resources/views/trading/accounts.blade.php');
$check('O5: Cuentas: las etiquetas no ocultan tarjetas; se reordenan dentro de su lista; sin etiquetas vuelven al orden con que llegaron',
    str_contains($av, 'return true;   // p187 (D-116)') && ! str_contains($av, 'f.labs.every(') && str_contains($av, 'if (cards.length) accSort(cards, f.labs);')
    && str_contains($av, 'return a.dataset.order - b.dataset.order;') && str_contains($av, 'list.forEach(c => parent.insertBefore(c, anchor));')
    // p188: el lugar donde quedan se toma ANTES de ordenar (después, la última tarjeta ya es otra y quedaban mal puestas)
    && preg_match('/const anchor = list\[list\.length - 1\]\.nextSibling;[^\n]*\n\s+list\.sort\(/', $av) === 1
    && str_contains($av, "title.textContent = 'Ordenar por (en el orden que marques):';") && str_contains($av, "'①②③④⑤⑥⑦'[pos]"));

// ── O6
$card = $read('resources/views/trading/partials/_config_card.blade.php');
$check('O6: los valores de orden viajan en las filas de las tres pantallas',
    str_contains($sv, "'sortv'       => SearchLabels::sortValues(\$summary, \$tramos['test']['ret'] ?? null),")
    && str_contains($read('app/Services/ParamSearchService.php'), "'sortv'      => SearchLabels::sortValues(\$summary, \$row['test']['ret'] ?? null),")
    && str_contains($card, 'data-f-sort="{{ json_encode((object) ($filter[\'sort\'] ?? [])) }}"')
    && str_contains($av, "'sort' => \$r['sortv'] ?? []]") && str_contains($read('resources/views/trading/partials/subscriptions_list.blade.php'), "'sort' => \$r['sortv'] ?? []]"));

// ── O7
$check('O7: botones sin umbral (nombre y sentido) en las tres; ⚡ para el Edge; las tres terminan en la Prueba final',
    str_contains($hv, '{{ $icon }} {{ $name }} ({{ $dir }})') && str_contains($bv, '${ic} ${SB.esc(nm)} (${dir})`')
    && str_contains($av, '${icon} ${name} (${dir})`') && str_contains($av, "const ACC_LABELS = @json(\\App\\Support\\SearchLabels::sortDefs());")
    && str_contains($bv, "for (const k of [...labOn, '_final'])") && str_contains($av, "for (const k of labs.length ? [...labs, '_final'] : [])")
    && (class_exists($L) && $L::SORTS['edge'][0] === '⚡' && $L::SORTS['dd'][2] === 'menor'));

echo $fails === 0 ? "RESULTADO: TODO OK\n" : "RESULTADO: {$fails} FALLO(S)\n";
exit($fails === 0 ? 0 : 1);
