<?php
/**
 * p138 (dueño 04-dic): las búsquedas NO se borran solas y el historial se pagina para ver las más viejas.
 * Antes: ParamSearchService::start() llamaba prune() y quedaban solo las últimas 10 por estrategia (sin avisar).
 * PHP puro (lee el código).
 * N no se borran solas: sin prune ni límite; las únicas bajas son «Eliminar» (una, no activa) y borrar la estrategia.
 * G historial: todas las de la estrategia, más nueva primero, de 20 en 20, conservando la URL.
 * V pantalla: total, «Anterior · Página X de Y · Siguiente» solo si hay más de una página, sin «(últimas N)».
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
$view = $read('resources/views/param-search/show.blade.php');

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

preg_match('/public function show\(ParamSearchRun \$run\).*?\n    \}\n/s', $ctl, $m2);
$show = $m2[0] ?? '';
$check('G1: historial de la estrategia, más nueva primero, sin límite', str_contains($show, "ParamSearchRun::where('strategy_id', \$run->strategy_id)->orderByDesc('id')")
    && ! str_contains($show, '->limit(') && ! str_contains($show, '->get();'));
$check('G2: de 20 en 20 y conservando la URL', str_contains($svc, 'public const HISTORY_PER_PAGE = 20;')
    && str_contains($show, '->paginate(ParamSearchService::HISTORY_PER_PAGE)->withQueryString();'));
$check('G3: la vista ya no recibe $keep', ! str_contains($show, "'keep'") && ! str_contains($view, '$keep'));

$check('V1: título con el total, sin «(últimas N)»', str_contains($view, 'Búsquedas de esta estrategia ({{ $history->total() }} en total)')
    && ! str_contains($view, 'últimas'));
$pag = substr($view, (int) strpos($view, '@if($history->hasPages())'), 1100);
$check('V2: páginas solo si hay más de una', str_contains($view, '@if($history->hasPages())'));
$check('V3: «Anterior» (apagado en la primera) · «Página X de Y» · «Siguiente» (apagado en la última)',
    str_contains($pag, '@if($history->onFirstPage())<span class="sb-muted">« Anterior</span>')
    && str_contains($pag, '<a href="{{ $history->previousPageUrl() }}"') && str_contains($pag, 'Página {{ $history->currentPage() }} de {{ $history->lastPage() }}')
    && str_contains($pag, '@if($history->hasMorePages())<a href="{{ $history->nextPageUrl() }}"') && str_contains($pag, '<span class="sb-muted">Siguiente »</span>'));
$check('V4: el aviso dice que solo «Eliminar» borra', str_contains($view, 'Solo «Eliminar» borra una búsqueda'));
$check('V5: sin el paginador por defecto de Laravel (otro estilo)', ! str_contains($view, '->links()'));

echo $fails === 0 ? "RESULTADO: TODO OK\n" : "RESULTADO: {$fails} FALLO(S)\n";
exit($fails === 0 ? 0 : 1);
