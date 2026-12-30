<?php
/**
 * p217 (D-141): las líneas de la estrategia que recibe el inversionista (App\Services\TradeIndicators::guides).
 * G1 se quitan las cuentas internas del VWAP y nada más, también en los valores de la señal
 * G2 las mismas líneas, puntos, orden y sitio que administración; con otro nombre
 * G3 no sale ningún nombre, valor de la señal ni campo nuevo del motor; los errores tampoco lo cuentan
 * G4 la pantalla: sin título ni números para el inversionista; el filtro ya no está en el navegador
 * PHP puro, sin base. Uso: php tests/Forensic/trade_guides_test.php (desde la raíz)
 */
declare(strict_types=1);

require getcwd() . '/app/Services/TradeIndicators.php';
use App\Services\TradeIndicators as I;

$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' && ! $ok ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
$keys = ['typical', 'vwap', 'tpv', 'cum_tpv', 'vwap_upper', 'cum_vol', 'vwap_std_dev', 'rsi', 'tc_ref', 'ema_fast'];
$cols = array_map(fn ($k, $n) => ['key' => $k, 'label' => "Nombre {$k}", 'pane' => $k === 'rsi' ? 'sub' : 'price', 'values' => [[100, 1.5 + $n], [200, 2.5 + $n]]], $keys, array_keys($keys));
$raw = ['cols' => $cols, 'signal' => ['time' => 100, 'found' => true, 'close' => 77.7, 'values' => array_map(fn ($c) => [$c['label'], $c['pane'], 88.8], $cols)], 'params' => ['periodo' => 21], 'nuevo' => 'secreto'];
$a = I::clean($raw);
$seen = ['vwap', 'vwap_upper', 'rsi', 'tc_ref', 'ema_fast'];
$check('G1 sin las cuentas internas, también en la señal; sin columnas no falla', array_column($a['cols'], 'key') === $seen && array_column($a['signal']['values'], 0) === array_map(fn ($k) => "Nombre {$k}", $seen)
    && I::clean([])['cols'] === [] && I::clean(['cols' => [], 'signal' => null]) === ['cols' => [], 'signal' => null], $a);

$g = I::guides(['status' => 200, 'body' => $a])['body'];
$check('G2 las mismas líneas y puntos, en el mismo orden y sitio', array_column($g['cols'], 'values') === array_column($a['cols'], 'values') && array_column($g['cols'], 'pane') === array_column($a['cols'], 'pane')
    && array_column($g['cols'], 'label') === ['Guía 1', 'Guía 2', 'Guía 3', 'Guía 4', 'Guía 5'], $g);

$json = json_encode($g, JSON_UNESCAPED_UNICODE);
$leak = array_values(array_filter([...$keys, 'Nombre', '77.7', '88.8', 'periodo', 'secreto', 'close', 'found'], fn ($w) => str_contains($json, $w)));
$err = I::guides(['status' => 422, 'body' => ['message' => 'la estrategia no se pudo calcular (KeyError)']]);
$check('G3 nada de la estrategia, ni en los errores', $leak === [] && array_keys($g) === ['cols', 'signal', 'guides'] && $g['signal'] === null && $g['guides'] === true
    && array_unique(array_merge(...array_map('array_keys', $g['cols']))) === ['key', 'label', 'pane', 'values'] && $err === ['status' => 422, 'body' => ['message' => 'no disponibles por ahora']], [$leak, $err]);

$js = (string) file_get_contents(getcwd() . '/resources/views/trades/_chart_js.blade.php');
$check('G4 pantalla', str_contains($js, 'if (n === 2 && !data.guides) bar.append(') && str_contains($js, 'data && data.guides && n > 1 ? [] : vals') && ! str_contains($js, 'TC_HELPER'));

echo $fails ? "\n{$fails} FALLARON\n" : "\nTODO OK\n";
exit($fails ? 1 : 0);
