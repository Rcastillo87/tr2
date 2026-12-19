<?php
/**
 * Fase 12 · 1A (D-38): resultados de la búsqueda con tres tramos (maqueta aprobada el 19-nov). p145 (D-86): ahora en
 * «Resultados de búsqueda», con el retorno de cada tramo por fila (la barra por búsqueda ya no aplica).
 * - Barra «Elegir · Validar · Prueba final» con los meses de cada tramo, solo en búsquedas v4.
 * - Columnas «Elegir N m», «Validación N m», «Prueba final N m» (tabla y tarjetas); la prueba final en verde/rojo y
 *   «—» si la fila no la trae. KPI «También ganan en la prueba final».
 * - Búsquedas anteriores (v3, dos tramos): se ven como siempre («Primeros 16 m / Últimos 8 m», sin barra).
 * - El controlador entrega la prueba final de cada fila.
 * PHP puro, sin Laravel. Uso: cd <raíz del proyecto> && php tests/Forensic/search_three_segments_static_test.php
 */
declare(strict_types=1);

$root = getcwd();
$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};

// p145 (D-86): la página de cada búsqueda (barra de tramos por búsqueda) se reemplazó por «Resultados de búsqueda»,
// que junta búsquedas con períodos distintos: cada fila muestra el retorno de sus tramos y sus fechas en el rótulo.
$v = (string) file_get_contents($root . '/resources/views/param-search/board.blade.php');
$c = (string) file_get_contents($root . '/app/Services/ParamSearchService.php');

$check('servicio: cada fila lleva la prueba final (null en búsquedas anteriores)', str_contains($c, "'test'       => \$row['test'] ?? null,"));
// p159: tarjetas del Historial: barras por tramo (mismo dato: retorno al elegir, en la validación y en la prueba final)
$check('vista: columna «Tramos» con el retorno al elegir y en la validación',
    str_contains($v, '<span>Tramos</span>') && str_contains($v, "const SEGS = [['is', 'Elegir'], ['oos', 'Validación'], ['test', 'Prueba final']];")
    && str_contains($v, '<b class="${SB.cls(r[k].ret)}" style="text-align:right">${SB.pct(r[k].ret)}</b>'));
$check('vista: la prueba final en verde/rojo solo si la búsqueda la trae (v4)',
    str_contains($v, 'SEGS.filter(([k]) => r[k])') && str_contains($v, "(r[k].ret ?? 0) >= 0 ? 'var(--color-profit)' : 'var(--color-loss)'"));
$check('vista: la prueba final no filtra la lista (solo se muestra)', ! preg_match('/rows\s*=\s*[^;]*\.test\b/', $v)
    && str_contains($v, 'prueba final (que cuenta en el total, pero no se le exige ganar)'));

echo $fails === 0 ? "TODO OK\n" : "FALLAS: $fails\n";
exit($fails === 0 ? 0 : 1);
