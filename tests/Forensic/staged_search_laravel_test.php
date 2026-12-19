<?php
/**
 * p132: búsqueda por etapas, lado Laravel (estático).
 * T tiempos: tope de la búsqueda < timeout del job = timeout de Horizon < retry_after de su cola; «crear» colgado después.
 * V ventana sin selector de SL/TP (siempre «both»); resultados con cierre en el TP y etapa/zona/filtro de cada fila.
 * PHP puro, sin Laravel. Uso: cd <raíz del proyecto> && php tests/Forensic/staged_search_laravel_test.php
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
preg_match('/const MAX_MINUTES = (\d+);/', $svc, $m1);
preg_match('/const CREATE_STALE_AFTER_S = (\d+) \* 3600;/', $svc, $m2);
preg_match('/public int \$timeout = (\d+);/', $read('app/Jobs/RunParamSearchJob.php'), $m3);
preg_match("/'supervisor-research' => \[.*?'timeout' => (\d+),/s", $read('config/horizon.php'), $m4);
preg_match("/'redis-research' => \[.*?'retry_after' => (\d+),/s", $read('config/queue.php'), $m5);
[$max, $stale, $job, $hz, $retry] = [(int) ($m1[1] ?? 0), (int) ($m2[1] ?? 0) * 3600, (int) ($m3[1] ?? 0), (int) ($m4[1] ?? 0), (int) ($m5[1] ?? 0)];
$check('T1: tope 420 min (≈ 2,5× por etapas)', $max === 420, $max);
$check('T2: tope < job = Horizon < retry_after', $max * 60 < $job && $job === $hz && $job < $retry, [$max * 60, $job, $hz, $retry]);
$check('T3: «crear» colgado solo después de la búsqueda más larga + el job de crear (3900 s)', $stale > $max * 60 + 3900, $stale);
$check('T4: estimación por moneda y temporalidad (p150: ~1.000 pruebas, ×1,75; p141: 15m con 1m)', str_contains($svc, "MINUTES_PER_COIN = ['15' => 9.0, '60' => 2.1, '120' => 1.4, '240' => 1.05, 'D' => 0.55]")
    && str_contains($svc, 'public const TESTS_PER_UNIT = 1000;'));

$ctl = $read('app/Http/Controllers/ParamSearchController.php');
$modal = $read('resources/views/param-search/_modal.blade.php');
$check('V1: siempre «both» (fijos y automáticos) y la ventana no tiene selector de SL/TP', str_contains($ctl, "\$data['sltp'] = 'both'")
       && ! str_contains($modal, 'id="sbSltp"') && ! str_contains($modal, "\$('sbSltp')") && str_contains($modal, 'Una sola búsqueda, por etapas'));   // p140
$check('V2: los resultados llevan etapa/zona/filtro de cada fila (p145: ParamSearchService::displayRows)', str_contains($read('app/Services/ParamSearchService.php'), "'meta'       => \$row['meta'] ?? null"));
$help = $read('resources/views/param-search/_helpers.blade.php');
$check('V3: etiquetas: cierre en el TP (solo < 100) y zona/filtro/etapa; metaTags exportada',
       str_contains($help, "Number(c.tp1_close_pct) < 100) t.push(['Cierre en el TP '") && str_contains($help, 'function metaTags(r)')
       && str_contains($help, "'Zona SL/TP: ' + m.zona.ganan + ' de ' + m.zona.vecinos") && str_contains($help, 'cfgTags, metaTags, ago'));
$check('V4: la tarjeta de «Resultados de búsqueda» muestra etapa/zona/filtro (p145; p159: una sola vista)', substr_count($read('resources/views/param-search/board.blade.php'), '${SB.cfgTags(r.cfg)}${SB.metaTags(r)}') === 1);

echo $fails === 0 ? "RESULTADO: TODO OK\n" : "RESULTADO: {$fails} FALLA(N)\n";
exit($fails ? 1 : 0);
