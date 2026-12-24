<?php
/**
 * p187–p189 (dueño 24-dic, D-116): los botones de «Ordenar por» ORDENAN, no filtran, en «Resultados de búsqueda», el Historial
 * y Trading › Cuentas; p189: por PUNTAJE, para que cuenten todos los marcados y no solo el primero.
 * O1 SearchLabels::sortValues: qué mide cada botón (mayor = mejor; caída en negativo; por cada 1 % de riesgo; sin dato, null)
 * O2 scores: el ejemplo del dueño (A–E): notas por puesto y promedio 56/44; orden B, C, A, D, E
 * O3 scores: uno solo, tres, iguales, sin dato, una sola fila, nada marcado; el orden en que se marcan cambia el peso
 * O4 Historial: puntaje sobre todo el conjunto filtrado (no la página); empates, la Prueba final; se ve en la tarjeta
 * O5 «Resultados de búsqueda»: el enfoque filtra, los botones ordenan por puntaje entre lo que se ve
 * O6 Trading › Cuentas: puntaje entre las que pasan los filtros, sin ocultar; ordenar no cuenta como filtro en el resumen
 * O7 la cuenta del navegador (SB.scores) es la del servidor; los valores viajan en las tres; botones sin umbral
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


if (! method_exists($L, 'scores') || ! method_exists($L, 'scoreText')) {
    $check('O0: SearchLabels::scores y scoreText existen', false);
} else {
    // ── O1
    $s = ['total_return_pct' => 12.0, 'win_rate' => 61.0, 'consist_pct' => 70.0, 'max_drawdown_floating_pct' => 1.2,
          'max_drawdown_pct' => 0.9, 'profit_factor' => 1.6, 'total_trades' => 60, 'risk_pct' => 0.3];
    $v = $L::sortValues($s, 4.5);
    $check('O1: ganancia y caída (la flotante) por cada 1 % de riesgo (12 ÷ 0,3 = 40; −1,2 ÷ 0,3 = −4); el resto, exactos',
        $v === ['gain' => 40.0, 'wr' => 61.0, 'cons' => 70.0, 'dd' => -4.0, 'pf' => 1.6, 'robust' => 4.5, 'edge' => $L::edge($s), '_final' => 4.5]
        && array_keys($L::SORTS) === array_keys($L::LABELS), $v);
    $z = $L::sortValues(['total_return_pct' => 0, 'total_trades' => 0, 'max_drawdown_pct' => 0, 'profit_factor' => 0], null);
    $check('O1: sin operaciones: caída, PF y edge sin dato; sin prueba final, sin dato',
        $z['dd'] === null && $z['pf'] === null && $z['edge'] === null && $z['robust'] === null && $z['_final'] === null && $z['gain'] === 0.0, $z);

    // ── O2: el ejemplo que aprobó el dueño
    $rows = ['A' => ['gain' => 60.0, 'edge' => 0.20], 'B' => ['gain' => 48.0, 'edge' => 0.75], 'C' => ['gain' => 40.0, 'edge' => 0.90],
             'D' => ['gain' => 33.0, 'edge' => 0.50], 'E' => ['gain' => 20.0, 'edge' => 0.35]];
    $order = function (array $rows, array $labels) use ($L) {
        $sc = $L::scores($rows, $labels);
        $ids = array_keys($rows);
        usort($ids, fn ($a, $b) => $sc[$b]['score'] <=> $sc[$a]['score']);

        return $ids;
    };
    $sc = $L::scores($rows, ['gain', 'edge']);
    $pts = array_map(fn ($x) => (int) round($x['score']), $sc);
    $check('O2: ① Ganancia ② Edge: puntajes A 56, B 75, C 72, D 36, E 11', $pts === ['A' => 56, 'B' => 75, 'C' => 72, 'D' => 36, 'E' => 11], $pts);
    $check('O2: y el orden es B, C, A, D, E (las buenas en las dos, arriba)', $order($rows, ['gain', 'edge']) === ['B', 'C', 'A', 'D', 'E']);
    $check('O2: la tarjeta dice «Puntaje 75 · 💰 75 · ⚡ 75»', $L::scoreText($sc['B']) === 'Puntaje 75 · 💰 75 · ⚡ 75', $L::scoreText($sc['B']));
    $check('O2: marcadas al revés (① Edge ② Ganancia) pesa más el edge: C, B, A, D, E (C 78, B 75)', $order($rows, ['edge', 'gain']) === ['C', 'B', 'A', 'D', 'E'], $order($rows, ['edge', 'gain']));

    // ── O3
    $check('O3: uno solo: ordena por ese y no muestra puntaje', $order($rows, ['gain']) === ['A', 'B', 'C', 'D', 'E']
        && $order($rows, ['edge']) === ['C', 'B', 'D', 'E', 'A'] && $L::scoreText($L::scores($rows, ['gain'])['A']) === '');
    $w3 = array_map(fn ($x) => (int) round($x['score']), $L::scores(['a' => ['gain' => 1.0], 'b' => ['wr' => 1.0], 'c' => ['pf' => 1.0]], ['gain', 'wr', 'pf']));
    $check('O3: tres marcados pesan 41, 33 y 26 %', $w3 === ['a' => 41, 'b' => 33, 'c' => 26], $w3);
    $t = $L::scores(['a' => ['wr' => 61.0], 'b' => ['wr' => 61.0], 'c' => ['wr' => 48.0], 'd' => ['wr' => null], 'e' => []], ['wr']);
    $check('O3: iguales, la misma nota (100 y 100); sin dato, 0, sin desaparecer', $t['a']['score'] === 100.0 && $t['b']['score'] === 100.0
        && $t['c']['score'] === 50.0 && $t['d']['score'] === 0.0 && $t['e']['score'] === 0.0 && count($t) === 5, $t);
    $check('O3: −0 y 0 son iguales; una sola fila = 100; lista vacía o nada marcado no falla',
        $L::scores([['dd' => -0.0], ['dd' => 0.0]], ['dd'])[0]['score'] === 100.0 && $L::scores([['dd' => -0.0], ['dd' => 0.0]], ['dd'])[1]['score'] === 100.0
        && $L::scores([['wr' => 5.0]], ['wr'])[0]['score'] === 100.0 && $L::scores([], ['wr']) === [] && $L::scores([['wr' => 5.0]], [])[0]['score'] === 0.0);
}

// ── O4
$sv = $read('app/Services/SavedBacktests.php');
$hv = $read('resources/views/backtesting/history.blade.php');
$iScore = strpos($sv, "\$scores = \$f['labels'] ? SearchLabels::scores(\$all->pluck('sortv')->all(), \$f['labels']) : [];");
$check('O4: Historial: en el orden marcado (sin repetir), puntaje de TODO el conjunto antes de paginar; empates, la Prueba final',
    str_contains($sv, "\$labels = array_values(array_unique(array_filter(array_map('strval', (array) (\$in['labels'] ?? [])),")
    && $iScore !== false && $iScore < strpos($sv, '->forPage($page, self::PER_PAGE)')
    && str_contains($sv, "(\$b['score']['score'] ?? 0) <=> (\$a['score']['score'] ?? 0) ?: BacktestBoard::compare(\$a, \$b)")
    && ! str_contains($sv, 'BacktestBoard::passes'));
$check('O4: la tarjeta muestra su puntaje y los botones su número (①, ②…)', str_contains($hv, "SearchLabels::scoreText(\$r['score'])")
    && str_contains($hv, "['①', '②', '③', '④', '⑤', '⑥', '⑦'][\$pos]"));

// ── O5
$bv = $read('resources/views/param-search/board.blade.php');
$check('O5: «Resultados de búsqueda»: solo el enfoque filtra; se ordena por puntaje entre lo que se ve; sin marcar, el orden de siempre',
    str_contains($bv, 'const passes = r => !focOn || (r.focuses || []).includes(focOn);') && str_contains($bv, "const shown = rows.filter(passes);\n        sortByScore(shown);")
    && str_contains($bv, 'SB.scores(shown.map(r => r.sortv), labs)') && str_contains($bv, 'shown.sort((a, b) => scoreOf.get(b).score - scoreOf.get(a).score);')
    && str_contains($bv, 'if (!labs.length) return;') && str_contains($bv, '${scoreChip(r)}') && str_contains($bv, "'①②③④⑤⑥⑦'[pos]"));

// ── O6
$av = $read('resources/views/trading/accounts.blade.php');
$check('O6: Cuentas: puntaje entre las que pasan los filtros; empates, Prueba final y el orden con que llegaron; no oculta',
    str_contains($av, 'const vis = list.filter(c => accPasses(c, f)), sc = new Map();') && str_contains($av, 'SB.scores(vis.map(c => accCardData(c).sort), f.labs)')
    && str_contains($av, 'accSort(cards, f);') && str_contains($av, 'return a.dataset.order - b.dataset.order;') && str_contains($av, 'return true;   // p187 (D-116)')
    // p188: el lugar donde quedan se toma ANTES de ordenar (después, la última tarjeta ya es otra)
    && preg_match('/const anchor = list\[list\.length - 1\]\.nextSibling;.*?list\.sort\(/s', $av) === 1 && str_contains($av, "'①②③④⑤⑥⑦'[pos]"));
$check('O6: ordenar no cuenta como filtro en el resumen de la cuenta', str_contains($av, 'accActive({ ...f, labs: [] }) ? n : null'));

// ── O7
$js = $read('resources/views/param-search/_helpers.blade.php');
$check('O7: el navegador usa la misma cuenta: peso de SCORE_DECAY, nota por puesto, sin dato 0', str_contains($js, 'decay = {{ \App\Support\SearchLabels::SCORE_DECAY }}')
    && str_contains($js, '(n > 1 ? (n - 1 - better.get(v)) / (n - 1) * 100 : 100)') && str_contains($js, 'v === null ? 0 :') && str_contains($js, 'SWAL, scores, scoreText };'));
$card = $read('resources/views/trading/partials/_config_card.blade.php');
$check('O7: los valores viajan en las filas de las tres pantallas; botones sin umbral; el mismo texto y ayuda',
    str_contains($sv, "'sortv'       => SearchLabels::sortValues(\$summary, \$tramos['test']['ret'] ?? null),")
    && str_contains($read('app/Services/ParamSearchService.php'), "'sortv'      => SearchLabels::sortValues(\$summary, \$row['test']['ret'] ?? null),")
    && str_contains($card, 'data-f-sort="{{ json_encode((object) ($filter[\'sort\'] ?? [])) }}"')
    && str_contains($hv, '{{ $icon }} {{ $name }} ({{ $dir }})') && str_contains($bv, '${ic} ${SB.esc(nm)} (${dir})`') && str_contains($av, '${icon} ${name} (${dir})`')
    && count(array_filter([$hv, $bv, $av], fn ($x) => str_contains($x, 'Ordenar por puntaje (el primero que marques pesa un poco más):') && str_contains($x, 'SearchLabels::SCORE_HELP'))) === 3);

echo $fails === 0 ? "RESULTADO: TODO OK\n" : "RESULTADO: {$fails} FALLO(S)\n";
exit($fails === 0 ? 0 : 1);
