<?php
/**
 * p213 (D-139): textos de las operaciones (App\Support\TradeText).
 * X1 cada motivo de cierre que produce el motor tiene su texto para el inversionista; uno desconocido no enseña el código
 * X2 decimales de los precios: PEPE se distingue; lo de 10 o más, igual que antes; la misma regla en JS
 * X3 las tablas de Trading y Paper usan esa regla; la leyenda del semáforo y el motivo en palabras, solo para el inversionista
 * PHP puro, sin base. Uso: php tests/Forensic/trade_text_test.php (desde la raíz)
 */
declare(strict_types=1);

require getcwd() . '/app/Support/TradeText.php';
use App\Support\TradeText as X;

$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' && ! $ok ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
$read = fn (string $f) => (string) file_get_contents(getcwd() . '/' . $f);

preg_match_all("/= '([a-z_]+)', '([a-z_]+)', '([a-z_]+)'/", $read('python-engine/backtesting/exit_reasons.py'), $c);
$reasons = array_merge($c[1], $c[2], $c[3]);
preg_match_all('/close_trade\((?:trade|row|open_row), ["\']([a-z_0-9]+)["\']/', $read('python-engine/trading/real_trader.py'), $c);
$reasons = array_unique(array_merge($reasons, $c[1], ['take_profit_1', 'time_exit', 'time_exit_profit', 'closed_other', 'manual_close']));
$missing = array_values(array_filter($reasons, fn ($r) => ! isset(X::EXITS[$r])));
$check('X1 todos los motivos del motor tienen texto', count($reasons) >= 10 && $missing === [], $missing);
$check('X1 sin motivo «—»; desconocido «Cerrada»; ninguno enseña el código', X::exit(null) === '—' && X::exit('') === '—' && X::exit('raro_x') === 'Cerrada'
    && ! preg_grep('/_/', X::EXITS));

$check('X2 PEPE se distingue; de 10 en adelante, dos decimales como antes; sin precio «—»', X::price('0.0121') === '0.012100' && X::price(0.0116) !== X::price(0.0123)
    && X::price('3400.5') === '3,400.50' && X::price(10) === '10.00' && X::price(1.5823) === '1.5823' && X::price(0.1) === '0.1000' && X::price(null) === '—');
$js = $read('resources/views/trades/_chart_js.blade.php');
$check('X2 la misma regla en JS', str_contains($js, 'return a >= 10 ? 2 : (a >= 0.1 ? 4 : 6);') && str_contains($read('app/Support/TradeText.php'), 'abs($price) >= 10 ? 2 : (abs($price) >= 0.1 ? 4 : 6)'));

foreach (['trading', 'paper-trading'] as $v) {
    $t = $read("resources/views/{$v}/index.blade.php");
    $check("X3 {$v}: seis precios con la regla y ninguno con 2 fijos; el precio en vivo también", substr_count($t, 'TradeText::price($trade->') === 6
        && ! preg_match('/number_format\(\$trade->(entry_price|exit_price|current_price|sl|tp),/', $t) && str_contains($t, 'minimumFractionDigits: pxDecimals(current)')
        && str_contains($t, "@include('trades._chart_js')"));
}
$t = $read('resources/views/trading/index.blade.php');
$legend = $read('resources/views/trading/partials/_size_light_legend.blade.php');
$check('X3 leyenda y motivo en palabras, solo para el inversionista', substr_count($t, "@include('trading.partials._size_light_legend'") === 2
    && str_contains($legend, "@if ((\$hideStrategy ?? false) && (\$sizeLights ?? []) !== [])") && str_contains($t, '($hideStrategy ?? false) ? \App\Support\TradeText::exit($trade->exit_reason)'));

echo $fails ? "\n{$fails} FALLARON\n" : "\nTODO OK\n";
exit($fails ? 1 : 0);
