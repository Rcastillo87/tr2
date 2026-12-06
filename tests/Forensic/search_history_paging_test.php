<?php
/**
 * p138 (dueño 04-dic): las búsquedas NO se borran solas y el historial se pagina para ver las más viejas.
 * Antes: ParamSearchService::start() llamaba prune() y quedaban solo las últimas 10 por estrategia (sin avisar).
 * PHP puro (lee el código).
 * N no se borran solas: sin prune ni límite; las únicas bajas son «Eliminar» (una, no activa) y borrar la estrategia.
 * G p145 (D-86): la tabla de búsquedas se reemplazó por «Resultados de búsqueda» (de 50 en 50, filtros en la dirección).
 * Uso: cd <raíz del proyecto> && php tests/Forensic/search_history_paging_test.php
 */
declare(strict_types=1);

$root = getcwd();
$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
$read = fn (string $p) => (string) file_get_contents("{$root}/{$p}");
$svc = $read('app/Services/ParamSearchService.php');
$ctl = $read('app/Http/Controllers/ParamSearchController.php');
$view = $read('resources/views/param-search/board.blade.php');   // p145 (D-86): «Resultados de búsqueda»

preg_match('/public function start\(Strategy \$strategy.*?\n    \}\n/s', $svc, $m);
$start = $m[0] ?? '';
$check('N1: lanzar una búsqueda no borra ninguna (start sin prune ni delete)', $start !== '' && ! str_contains($start, 'prune')
    && ! str_contains($start, '->delete()'));
$check('N2: ya no existe el borrado automático ni el límite de 10', ! str_contains($svc, 'function prune(') && ! str_contains($svc, 'KEEP_PER_STRATEGY')
    && ! str_contains($ctl, 'KEEP_PER_STRATEGY'));
$check('N3: en el servicio, la única baja es «Eliminar» (una búsqueda, no activa)', substr_count($svc, '->delete()') === 1
    && str_contains($svc, "throw new DomainException('La búsqueda está en cola o en curso: cancélala antes de eliminarla.');"));
$all = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/app")) as $f) {
    if (str_ends_with((string) $f, '.php') && preg_match('/ParamSearchRun::[^;]*->delete\(\)/s', (string) file_get_contents((string) $f))) {
        $all[] = str_replace("{$root}/", '', (string) $f);
    }
}
sort($all);
$check('N4: fuera del servicio solo se borran al borrar la estrategia (StrategyConfigSync)', $all === ['app/Services/StrategyConfigSync.php'], $all);

// p145 (D-86): «Búsquedas de esta estrategia» se reemplazó por «Resultados de búsqueda»: todas las búsquedas cuentan
// (la más reciente de cada estrategia, moneda y temporalidad), de 50 en 50, con los filtros en la dirección.
$check('G1: ya no hay tabla de búsquedas paginada ni su constante', ! str_contains($svc, 'HISTORY_PER_PAGE') && ! str_contains($ctl, 'HISTORY_PER_PAGE'));
$check('G2: «Resultados de búsqueda» de 50 en 50, con «Anterior · Página X de Y · Siguiente» solo si hay más de una',
    str_contains($view, 'const PER_PAGE = 50;') && str_contains($view, "pages > 1 ? `<button type=\"button\" class=\"sb-btn gray sm\" data-pg=\"\${page - 1}\"")
    && str_contains($view, 'Página ${page} de ${pages}') && str_contains($view, '>Siguiente »</button>'));
$check('G3: los filtros viven en la dirección (se conservan al volver)', str_contains($view, 'window.location.href = URL_BOARD + (q.toString() ? \'?\' + q : \'\');'));

echo $fails === 0 ? "RESULTADO: TODO OK\n" : "RESULTADO: {$fails} FALLO(S)\n";
exit($fails === 0 ? 0 : 1);
