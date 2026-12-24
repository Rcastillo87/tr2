<?php
/**
 * R-03 (p63) y R-15 (p66): precios del dashboard. Las velas de 1m se leen con límite de tiempo (usa el índice; antes
 * ROW_NUMBER recorría toda la serie: ~0,39 s por moneda en producción). Desde p199 (D-126) es una sola consulta para
 * todas las monedas. PHP puro.
 * Uso: cd <raíz del proyecto> && php tests/Forensic/dashboard_prices_static_test.php
 */
declare(strict_types=1);

$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};

$code = (string) @file_get_contents(getcwd() . '/app/Http/Controllers/DashboardController.php');
$check('D0 el controlador existe', $code !== '');
// R-03 desde p199: el precio de cada moneda sale de una sola consulta (Overview::market), una fila por moneda y con límite de tiempo
$ov = (string) @file_get_contents(getcwd() . '/app/Services/Overview.php');
$a = strpos($ov, 'private static function market(');
$mk = $a === false ? '' : substr($ov, $a, strpos($ov, "\n    private static function ", $a + 10) - $a);
$check('D1 una consulta para todas las monedas: LATERAL con LIMIT 1 y límite de tiempo en las dos búsquedas de velas de 1m',
    substr_count($mk, 'DB::select') === 1 && substr_count($mk, 'JOIN LATERAL') === 2 && substr_count($mk, 'LIMIT 1') === 2
    && str_contains($mk, "time > now() - interval '2 days'") && str_contains($mk, "time > a.time - interval '2 days'"));
$check('D2 ya no queda la consulta ROW_NUMBER sobre toda la serie', !preg_match('/ROW_NUMBER\(\)\s+OVER/i', $code . $ov));
// R-15 (p66): precios en vivo del dashboard. Una falla del motor NO se guarda en caché (antes quedaba un minuto sin precios)
$lp = strpos($code, 'public function livePrices(');
$lpBody = $lp === false ? '' : substr($code, $lp, strlen($code) - $lp);
$check('L1 livePrices: ya no usa Cache::remember (guardaba también la respuesta vacía de una falla)',
    $lpBody !== '' && !str_contains($lpBody, 'Cache::remember('), $lpBody === '' ? 'sin método' : '');
$pPut = strpos($lpBody, 'Cache::put($cacheKey, $prices, 60)');
$pGuard = strpos($lpBody, 'if ($prices !== [])');
$check('L2 livePrices: guarda 60 s solo si hay precios', $pPut !== false && $pGuard !== false && $pGuard < $pPut);
$check('L3 livePrices: con caché vacía o sin precios vuelve a pedir; mantiene el límite de 3 s',
    str_contains($lpBody, 'Cache::get($cacheKey)') && str_contains($lpBody, "! is_array(\$prices) || \$prices === []")
    && str_contains($lpBody, 'timeout(3)'));

echo 'RESULTADO: ' . ($fails === 0 ? 'TODO OK' : "{$fails} FALLO(S)") . "\n";
exit($fails === 0 ? 0 : 1);
