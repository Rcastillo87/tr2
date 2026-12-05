<?php
/**
 * p142 (dueño, 05-dic): navegación sin perder filtros.
 * R «← Volver» de la pantalla de backtest regresa a la página EXACTA de donde se vino (Historial con sus filtros y su
 *   página, la búsqueda, Estrategias); otro sitio, la misma pantalla (recarga) o sin dato: el destino de siempre.
 * I «Implementar en Paper» se queda en la misma página (back()), como «Detener» y «Eliminar»; antes iba a Estrategias.
 * Uso: cd <raíz del proyecto> && php tests/Forensic/return_link_test.php
 * Antes del parche: FALLAN todas (ReturnLink no existe; implementPaper redirige a strategies.index).
 */
declare(strict_types=1);

$root = getcwd();
$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};

$file = "{$root}/app/Support/ReturnLink.php";
if (is_file($file)) {
    require_once $file;
    $H = 'tr2.srv685835.hstgr.cloud';
    $fb = ['https://tr2.srv685835.hstgr.cloud/backtesting/history/3', '← Volver al Historial'];
    $r = fn (?string $prev) => \App\Support\ReturnLink::resolve($prev, $H, $fb[0], $fb[1]);
    $hist = "https://{$H}/backtesting/history?strategy=3&symbol=ETHUSDT&paper=active&page=2";
    $check('R1: desde el Historial con filtros y página: vuelve a ESA dirección', $r($hist) === [$hist, '← Volver al Historial'], $r($hist));
    $check('R2: desde /history/3 con filtros: igual', $r("https://{$H}/backtesting/history/3?symbol=BTCUSDT") === ["https://{$H}/backtesting/history/3?symbol=BTCUSDT", '← Volver al Historial']);
    $check('R3: desde una búsqueda: vuelve a la búsqueda', $r("https://{$H}/strategies/busquedas/41") === ["https://{$H}/strategies/busquedas/41", '← Volver a la búsqueda']);
    $check('R4: desde Estrategias', $r("https://{$H}/strategies") === ["https://{$H}/strategies", '← Volver a Estrategias']);
    $check('R5: desde otra pantalla del sitio: «← Volver» a esa', $r("https://{$H}/paper-trading?x=1") === ["https://{$H}/paper-trading?x=1", '← Volver']);
    $check('R6: otro sitio, la misma pantalla (recarga) o sin dato: el destino de siempre',
        $r('https://evil.example/backtesting/history') === $fb && $r("https://{$H}/backtesting/run?backtest_id=9") === $fb
        && $r(null) === $fb && $r("https://{$H}/") === $fb && $r('javascript:alert(1)') === $fb
        && $r("ftp://{$H}/backtesting/history") === $fb);
} else {
    $check('R0: existe App\\Support\\ReturnLink', false);
}

$view = (string) file_get_contents("{$root}/resources/views/backtesting/run.blade.php");
$check('R7: la pantalla de backtest usa ReturnLink con la dirección anterior y el host de la petición',
    str_contains($view, '[$returnUrl, $returnLabel] = \App\Support\ReturnLink::resolve(url()->previous(), request()->getHost(), $returnUrl, $returnLabel);')
    && str_contains($view, '<a href="{{ $returnUrl }}"'));

$ctl = (string) file_get_contents("{$root}/app/Http/Controllers/BacktestingController.php");
$i = strpos($ctl, 'public function implementPaper(');
$body = $i === false ? '' : substr($ctl, $i, (int) strpos($ctl, "\n    }\n", $i) - $i);
$check('I1: Implementar en Paper vuelve a la misma página con el mensaje (no a Estrategias)',
    str_contains($body, 'return back()->with(\'status\', "Backtest #{$backtest->id} implementado: {$total} moneda(s) activas en Paper.");')
    && ! str_contains($body, "route('strategies.index')"));

echo "\nRESULTADO: " . ($fails === 0 ? 'TODO OK' : "{$fails} FALLA(N)") . "\n";
exit($fails === 0 ? 0 : 1);
