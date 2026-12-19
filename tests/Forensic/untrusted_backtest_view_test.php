<?php
/**
 * p166 (dueño 19-dic, D-100): un backtest simulado con vela grande (sin velas de 1 minuto) no se bloquea: el «Log de
 * Errores» lo dice y el botón avisa «resultado NO CONFIABLE»; decide el dueño. El resto de la pantalla no cambia.
 * U1 el botón cambia solo si hay un aviso que empieza con «NO CONFIABLE» (mismo texto que escribe el motor)
 * U2 nada bloquea: implementar en Paper y la sincronización siguen como antes (liveBlockReason sin cambios)
 * U3 los avisos del motor llegan al Log de Errores (mismo camino de siempre)
 * Uso: php tests/Forensic/untrusted_backtest_view_test.php (desde la raíz)
 */
$root = dirname(__DIR__, 2);
$read = fn (string $p) => (string) @file_get_contents("{$root}/{$p}");
$fails = 0;
$check = function (string $name, bool $ok) use (&$fails) {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $name . "\n";
    if (! $ok) { $fails++; }
};
$view = $read('resources/views/backtesting/partials/results.blade.php');
$engine = $read('python-engine/api/v1/backtest.py');
$ctl = $read('app/Http/Controllers/BacktestingController.php');

$check('U1 el botón dice «resultado NO CONFIABLE» solo con el aviso del motor que empieza así',
    str_contains($view, "collect(\$warnings)->contains(fn (\$w) => str_starts_with((string) \$w, 'NO CONFIABLE'))")
    && str_contains($view, "⚠️ Ver Log de Errores{{ \$untrusted ? ' · resultado NO CONFIABLE' : '' }}")
    && str_contains($engine, 'f"NO CONFIABLE: velas de 1 minuto de {symbol} insuficientes para "'));
$block = substr($ctl, strpos($ctl, 'private function liveBlockReason('), 260);
$check('U2 nada se bloquea: implementar y sincronizar siguen exigiendo solo operaciones', str_contains($block, "if (\$totalTrades <= 0) {")
    && substr_count($block, 'return ') === 2 && ! str_contains($ctl, 'coarse') && ! str_contains($ctl, 'NO CONFIABLE'));
$check('U3 los avisos del motor llegan al Log de Errores', str_contains($ctl, "\$warnings = array_merge(\$warnings ?? [], \$response->json('warnings') ?? []);")
    && str_contains($view, 'onclick="window.showBacktestLog()"'));

echo $fails === 0 ? "TODO OK\n" : "{$fails} FALLOS\n";
exit($fails === 0 ? 0 : 1);
