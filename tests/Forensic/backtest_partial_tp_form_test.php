<?php
/**
 * D-73 (p131): «Cierre en el TP» en el backtest manual.
 * A. BacktestPayload::partialTp (puro): 100 % o sin el campo = payload de siempre (mismo hash); menos = el % y, si se
 *    marcó, trailing solo para el resto; un valor fuera de rango lo rechaza validate con el mensaje de request_rules.
 * B. Cableado (estático): el controlador lo suma al payload; el formulario tiene la lista 100/70/50/30 y la casilla, y
 *    carga lo guardado; un backtest creado desde la búsqueda lleva el % de la configuración encontrada.
 * PHP puro, sin Laravel. Uso: cd <raíz del proyecto> && php tests/Forensic/backtest_partial_tp_form_test.php
 */
declare(strict_types=1);

$root = getcwd();
$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
require "{$root}/app/Services/BacktestPayload.php";
require "{$root}/app/Services/BacktestFromSearch.php";
use App\Services\BacktestPayload as P;

$check('A1: sin el campo o con 100 %: nada (payload y hash de siempre)', P::partialTp([]) === [] && P::partialTp(['tp1_close_pct' => '100']) === []);
$check('A2: 50 %: solo el %', P::partialTp(['tp1_close_pct' => '50']) === ['tp1_close_pct' => 50.0], P::partialTp(['tp1_close_pct' => '50']));
$check('A3: con la casilla: también trailing solo para el resto', P::partialTp(['tp1_close_pct' => '30', 'trailing_after_tp1' => '1'])
       === ['tp1_close_pct' => 30.0, 'trailing_after_tp1' => true]);
$check('A4: la casilla sin cierre parcial no hace nada', P::partialTp(['tp1_close_pct' => '100', 'trailing_after_tp1' => '1']) === []);
$err = P::validate(P::partialTp(['tp1_close_pct' => '0']), "{$root}/python-engine/backtesting/request_rules.json");
$check('A5: 0 % lo rechaza validate con el mensaje de las reglas', is_string($err) && str_contains($err, 'Cierre parcial en el TP'), $err);
$check('A6: las opciones del formulario son 100/70/50/30', P::TP1_CLOSE_OPTIONS === [100, 70, 50, 30]);

$read = fn (string $p) => (string) file_get_contents("{$root}/{$p}");
$ctl = $read('app/Http/Controllers/BacktestingController.php');
$check('B1: el controlador suma partialTp al payload de cada moneda', str_contains($ctl, '$payloads[$sym] += \\App\\Services\\BacktestPayload::partialTp($request->all());'));
$run = $read('resources/views/backtesting/run.blade.php');
$check('B2: formulario: lista, casilla y carga de lo guardado', str_contains($run, 'name="tp1_close_pct"') && str_contains($run, 'name="trailing_after_tp1"')
       && str_contains($run, "\$backtestToLoad->config_params['tp1_close_pct'] ?? 100") && str_contains($run, 'function togglePartialTp()'));
$cfg = ['sl_pct' => 1, 'tp_pct' => 2, 'be_pct' => 99, 'max_duration' => 0, 'trailing_mode' => 'atr', 'trailing_distance_pct' => 1,
        'trailing_activation_buffer_pct' => 0.5, 'trailing_atr_mult' => 2, 'regime_adx_trending' => 25, 'regime_adx_ranging' => 20,
        'volume_filter_period' => 20, 'volume_filter_mult' => 1.2];
$f = \App\Services\BacktestFromSearch::formFields($cfg + ['tp1_close_pct' => 50, 'trailing_after_tp1' => true], 1, '60', ['BTCUSDT'], 24);
$f0 = \App\Services\BacktestFromSearch::formFields($cfg, 1, '60', ['BTCUSDT'], 24);
$check('B3: desde la búsqueda: lleva el % y la casilla; sin ellos, como antes', ($f['tp1_close_pct'] ?? null) === '50'
       && ($f['trailing_after_tp1'] ?? null) === 'on' && ! isset($f0['tp1_close_pct']) && ! isset($f0['trailing_after_tp1']));
$check('B4: y el payload que sale de esos campos lleva el cierre parcial', P::partialTp($f) === ['tp1_close_pct' => 50.0, 'trailing_after_tp1' => true]);

echo $fails === 0 ? "RESULTADO: TODO OK\n" : "RESULTADO: {$fails} FALLA(N)\n";
exit($fails ? 1 : 0);
