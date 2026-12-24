<?php
/**
 * p158 (D-94, dueño 19-dic): Edge por operación, etiquetas con su umbral y sin filtro de pérdidas prolongadas, en
 * «Resultados de búsqueda» y en el Historial de backtests.
 *
 * E Edge = retorno total ÷ operaciones, 2 decimales; sin operaciones «—» (null); nivel con el valor ya redondeado:
 *   alto ≥ 0,70 · medio 0,30–0,69 · bajo < 0,30 (también negativo)
 * T «🎯 Edge alto» es una etiqueta más (filtra con «cumple todas») solo con Edge alto; medio y bajo no la tienen
 * U cada etiqueta lleva el umbral que la define, sacado de las mismas constantes que la deciden
 * F el filtro de pérdidas prolongadas ya no existe (servidor y pantallas); la alerta sigue en la tarjeta
 * V las dos pantallas muestran el Edge en «Métricas» con el color de su nivel, y los botones de filtro con su umbral
 * K no toca estrellas ni orden
 * Uso: php tests/Forensic/search_edge_labels_test.php (desde la raíz)
 */
declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once "{$root}/app/Support/SearchLabels.php";
use App\Support\SearchLabels as L;

$read = fn (string $p) => (string) @file_get_contents("{$root}/{$p}");
$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
$s = fn (float $ret, int $n) => ['total_return_pct' => $ret, 'total_trades' => $n];

// ── E. cálculo y niveles ──
$check('E1: Edge = retorno ÷ operaciones con 2 decimales (61,2 % en 88 op. = 0,70; 32,4 en 165 = 0,20)',
    L::edge($s(61.2, 88)) === 0.70 && L::edge($s(32.4, 165)) === 0.20 && L::edge($s(100.0, 3)) === 33.33, [L::edge($s(61.2, 88)), L::edge($s(32.4, 165))]);
$check('E2: sin operaciones = null («—»), también sin datos', L::edge($s(12.0, 0)) === null && L::edge([]) === null && L::edgeLevel(null) === null);
$lv = fn (float $e) => L::edgeLevel($e);
$check('E3: bordes: 0,70 alto · 0,69 medio · 0,30 medio · 0,29 bajo', $lv(0.70) === 'high' && $lv(0.69) === 'mid' && $lv(0.30) === 'mid' && $lv(0.29) === 'low');
$check('E4: decide con el valor que se ve (redondeado): 0,695 → 0,70 alto · 0,2949 → 0,29 bajo · 0,2951 → 0,30 medio',
    $lv(0.695) === 'high' && $lv(0.2949) === 'low' && $lv(0.2951) === 'mid');
$check('E5: Edge negativo = bajo; Edge muy alto = alto', $lv(-0.5) === 'low' && $lv(5.0) === 'high');
$check('E6: los umbrales son los del requerimiento', L::EDGE_HIGH_PCT === 0.70 && L::EDGE_MID_PCT === 0.30);

// ── T. etiqueta «Edge alto» ──
$base = ['win_rate' => 40.0, 'consist_pct' => 50.0, 'max_drawdown_pct' => 20.0, 'profit_factor' => 1.2];
$check('T1: Edge alto → etiqueta «edge»; medio y bajo → sin etiqueta',
    L::for($base + $s(14.0, 20), []) === ['edge'] && L::for($base + $s(13.8, 20), []) === [] && L::for($base + $s(2.0, 20), []) === [],
    [L::for($base + $s(14.0, 20), []), L::for($base + $s(13.8, 20), [])]);
$check('T2: sin operaciones no hay etiqueta de Edge', ! in_array('edge', L::for($base + $s(50.0, 0), []), true));
$check('T3: «⚡ Edge alto» al final de las etiquetas (p188: ⚡, el 🎯 es del win rate)', array_key_last(L::LABELS) === 'edge' && L::LABELS['edge'] === ['⚡', 'Edge alto']);

// ── U. umbral en cada etiqueta ──
$d = L::defs();
$check('U1: cada etiqueta con su umbral (mismo orden que LABELS)', array_keys($d) === array_keys(L::LABELS)
    && $d['gain'] === ['💰', 'Ganancia alta', '> 30 %'] && $d['wr'][2] === '≥ 55 %' && $d['cons'][2] === '> 70 %'
    && $d['dd'][2] === '≤ 10 %' && $d['pf'][2] === '≥ 1.5' && $d['edge'] === ['⚡', 'Edge alto', '≥ 0.70 %'] && $d['robust'][2] !== '', $d);
$src = $read('app/Support/SearchLabels.php');
$check('U2: los umbrales del texto salen de las constantes que deciden (un solo lugar)', str_contains($src, "'> ' . \$n(self::MIN_GAIN_PCT) . ' %'")
    && str_contains($src, "'≥ ' . \$n(self::EDGE_HIGH_PCT, 2) . ' %'") && str_contains($src, "'≥ ' . \$n(self::MIN_PF, 1)"));

// ── F. sin filtro de pérdidas prolongadas ──
$sv = $read('app/Services/SavedBacktests.php');
$bb = $read('app/Support/BacktestBoard.php');
$hv = $read('resources/views/backtesting/history.blade.php');
$bv = $read('resources/views/param-search/board.blade.php');
$check('F1: servidor: el Historial ya no filtra por pérdidas («loss» en la dirección se ignora)', ! str_contains($sv, "'loss'")
    && str_contains($sv, "SearchLabels::scores(\$all->pluck('sortv')->all(), SearchLabels::withFinal(\$f['labels']))"));   // p187 (D-116): las etiquetas ordenan
$check('F2: pantallas sin el botón de pérdidas prolongadas', ! str_contains($hv, 'Solo con pérdidas prolongadas') && ! str_contains($bv, 'Solo con pérdidas prolongadas')
    && ! str_contains($bv, 'onlyLoss') && ! str_contains($bv, 'data-loss') && ! str_contains($hv, 'name="loss"'));
$check('F3: la alerta sigue visible en las tarjetas de las dos pantallas', str_contains($hv, "meses seguidos perdiendo") && str_contains($bv, 'meses seguidos perdiendo')
    && str_contains($bv, 'r.loss_alert ?'));

// ── V. pantallas ──
$check('V1: las dos pantallas reciben las etiquetas con su umbral', str_contains($read('app/Http/Controllers/ParamSearchController.php'), "'labelDefs' => SearchLabels::defs(),")
    && str_contains($read('app/Http/Controllers/BacktestingController.php'), '$labelDefs = \App\Support\SearchLabels::defs();'));
// p188 (D-116): los botones ya no son filtros: nombre y sentido (mayor / menor), sin umbral
$check('V2: botones de orden sin umbral en las dos', str_contains($bv, 'SB.esc(SB.sortButton(k, [...labOn], SORTS))')
    && str_contains($hv, "SearchLabels::sortButton(\$k, \$filters['labels'])") && ! str_contains($hv, '({{ $threshold }})'));
$check('V3: Edge en «Métricas» con el color de su nivel en las dos',
    str_contains($bv, '<span class="hb-edge ${r.edge?.level || \'\'}">${r.edge?.pct == null ? \'—\' : SB.num(r.edge.pct) + \' %\'}</span>')
    && str_contains($hv, "<span class=\"hb-edge {{ \$r['edge']['level'] ?? '' }}\">")
    && str_contains($read('resources/views/param-search/_cards.blade.php'), '.hb-edge.high { color: var(--color-profit); } .hb-edge.mid { color: #F59E0B; } .hb-edge.low { color: var(--color-loss); }'));
$svc = $read('app/Services/ParamSearchService.php');
$check('V4: el servidor entrega Edge y nivel en cada fila de las dos pantallas',
    str_contains($svc, "'edge'       => ['pct' => SearchLabels::edge(\$summary), 'level' => SearchLabels::edgeLevel(SearchLabels::edge(\$summary))],")
    && str_contains($sv, "'edge'        => ['pct' => SearchLabels::edge(\$summary), 'level' => SearchLabels::edgeLevel(SearchLabels::edge(\$summary))],"));

// ── K. estrellas y orden intactos ──
$rh = $read('app/Helpers/RatingHelper.php');
$sr = $read('app/Support/SearchResultSummary.php');
$check('K1: ni las estrellas ni el orden usan el Edge', ! str_contains(strtolower($rh), 'edge') && ! str_contains(strtolower($sr), 'edge'));

echo $fails === 0 ? "\nRESULTADO: TODO OK\n" : "\nRESULTADO: {$fails} FALLO(S)\n";
exit($fails ? 1 : 0);
