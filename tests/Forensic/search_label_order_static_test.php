<?php
/**
 * p172: orden por etiqueta en «Resultados de búsqueda» (orden de clic). p187 (D-116): con los valores del servidor.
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

// p187 (D-116): los valores de orden vienen del servidor (SearchLabels::sortValues, en cada fila 'sortv'); dd va en
// negativo (menor caída primero) y la comparación es «mayor primero». La cobertura de todas las etiquetas y el orden
// se prueban con valores reales en label_sort_test.php.
ok(str_contains($board, 'cmpByLabels'), 'cmpByLabels existe en board.blade.php');
ok(str_contains($board, 'if (labOn.size) shown.sort(cmpByLabels)'), 'render() aplica sort cuando hay etiquetas');
ok(str_contains($board, 'const va = a.sortv?.[k] ?? null, vb = b.sortv?.[k] ?? null;') && str_contains($board, 'return vb - va;'),
   'ordena con los valores del servidor, mayor primero');
ok(str_contains($labels, "'dd'     => \$trades > 0 && is_numeric(\$dd) ? round(-(float) \$dd / \$risk, 4) : null,"),
   'dd en negativo: menor caída primero');
preg_match('/public const LABELS = \[(.*?)\];/s', $labels, $m);
preg_match_all("/\'([a-z_]+)\'\s*=>/", $m[1] ?? '', $km);
preg_match('/function sortValues.*?return \[(.*?)\];/s', $labels, $sm);
preg_match_all("/\'([a-z_]+)\'\s*=>/", $sm[1] ?? '', $sk);
$missing = array_diff($km[1] ?? [], $sk[1] ?? []);
ok(count($km[1] ?? []) > 0 && $missing === [], 'Todas las etiquetas tienen valor de orden' . ($missing ? ' (faltan: ' . implode(',', $missing) . ')' : ''));

echo PHP_EOL . ($fails === 0 ? 'TODO OK' : "FALLOS: $fails") . PHP_EOL;
exit($fails === 0 ? 0 : 1);
