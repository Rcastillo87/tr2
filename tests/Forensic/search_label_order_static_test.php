<?php
/**
 * p172: orden por etiqueta en «Resultados de búsqueda» (orden de clic).
 * Prueba estática: SORT_FIELD en board.blade.php cubre todas las etiquetas de SearchLabels::LABELS,
 * render() aplica el sort cuando hay etiquetas activas y dd ordena ascendente.
 * Uso: cd <raíz> && php tests/Forensic/search_label_order_static_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__, 2);
$board  = file_get_contents($root . '/resources/views/param-search/board.blade.php');
$labels = file_get_contents($root . '/app/Support/SearchLabels.php');

$fails = 0;
function ok(bool $cond, string $msg): void {
    global $fails;
    echo ($cond ? 'PASS' : 'FAIL') . ' ' . $msg . PHP_EOL;
    if (!$cond) $fails++;
}

ok(str_contains($board, 'SORT_FIELD'), 'SORT_FIELD existe en board.blade.php');
ok(str_contains($board, 'cmpByLabels'), 'cmpByLabels existe en board.blade.php');
ok(str_contains($board, 'if (labOn.size) shown.sort(cmpByLabels)'), 'render() aplica sort cuando hay etiquetas');
ok(str_contains($board, 'dd:1'), 'dd ordena ascendente (menor caída primero)');

// Extraer claves de LABELS en SearchLabels.php
preg_match('/public const LABELS = \[(.*?)\];/s', $labels, $m);
$labelKeys = [];
if (isset($m[1])) {
    preg_match_all("/\'([a-z_]+)\'\s*=>/", $m[1], $km);
    $labelKeys = $km[1] ?? [];
}
ok(count($labelKeys) > 0, 'LABELS keys extraídas (' . count($labelKeys) . ')');

// Extraer claves de SORT_FIELD en board.blade.php
preg_match('/const SORT_FIELD = \{(.*?)\};/s', $board, $sm);
$sortKeys = [];
if (isset($sm[1])) {
    preg_match_all('/^\s*([a-z_]+):/m', $sm[1], $sk);
    $sortKeys = $sk[1] ?? [];
}
ok(count($sortKeys) > 0, 'SORT_FIELD keys extraídas (' . count($sortKeys) . ')');

$missing = array_diff($labelKeys, $sortKeys);
ok($missing === [], 'Todas las etiquetas tienen campo de orden' . ($missing ? ' (faltan: ' . implode(',', $missing) . ')' : ''));

echo PHP_EOL . ($fails === 0 ? 'TODO OK' : "FALLOS: $fails") . PHP_EOL;
exit($fails === 0 ? 0 : 1);
