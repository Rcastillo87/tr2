<?php
/**
 * p141 (D-2, auditoría 05-dic): «Drawdown bajo» y la columna «DD máx» de la búsqueda usan la caída FLOTANTE (la peor,
 * con la operación abierta), no solo la de cierres, que la subestima.
 * F1 summarize(): la flotante es la mayor de las monedas mostradas · F2 búsquedas anteriores (sin ddf): la de cierres
 * F3 etiqueta con la flotante (cierres 6 % y flotante 14 %: sin etiqueta) · F4 sin flotante guardada: la de cierres
 * F5 la pantalla muestra la flotante (con la de cierres de respaldo) y explica la columna · F6 tiempo estimado de 15m (S-3).
 * Uso: cd <raíz del proyecto> && php tests/Forensic/search_floating_dd_test.php
 * Antes del parche: FALLAN F1, F2, F3, F5 y F6.
 */
declare(strict_types=1);

$root = getcwd();
require_once "{$root}/app/Helpers/RatingHelper.php";
require_once "{$root}/app/Support/SearchLabels.php";
require_once "{$root}/app/Services/ParamSearchService.php";
use App\Services\ParamSearchService;
use App\Support\SearchLabels as L;

$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};

$svc = (new ReflectionClass(ParamSearchService::class))->newInstanceWithoutConstructor();
$sym = fn (float $dd, ?float $ddf) => ['n' => 40, 'wins' => 20, 'ret' => 12.0, 'pf' => 1.4, 'dd' => $dd, 'gp' => 100.0, 'gl' => 70.0,
    'sharpe' => 1.0, 'm' => [2.0, -1.0, 3.0]] + ($ddf === null ? [] : ['ddf' => $ddf]);

$s = $svc->summarize(['symbols' => ['BTCUSDT' => $sym(6.0, 14.0), 'ETHUSDT' => $sym(8.0, 11.0)]], ['BTCUSDT', 'ETHUSDT']);
$check('F1: summarize(): caída flotante = la mayor de las monedas mostradas (14); la de cierres sigue (8)',
    ($s['max_drawdown_floating_pct'] ?? null) === 14.0 && $s['max_drawdown_pct'] === 8.0, $s);
$old = $svc->summarize(['symbols' => ['BTCUSDT' => $sym(6.0, null)]], ['BTCUSDT']);
$check('F2: búsquedas anteriores (sin ddf): la flotante cae a la de cierres', ($old['max_drawdown_floating_pct'] ?? null) === 6.0, $old);

$base = ['total_return_pct' => 10.0, 'win_rate' => 40.0, 'consist_pct' => 50.0, 'profit_factor' => 1.2, 'total_trades' => 40];
$check('F3: etiqueta con la flotante: cierres 6 % pero flotante 14 % → sin «Drawdown bajo»; flotante 9 % → sí',
    L::for($base + ['max_drawdown_pct' => 6.0, 'max_drawdown_floating_pct' => 14.0], []) === []
    && L::for($base + ['max_drawdown_pct' => 6.0, 'max_drawdown_floating_pct' => 9.0], []) === ['dd']);
$check('F4: sin flotante guardada: la de cierres (6 % → sí; 12 % → no); sin operaciones, nunca',
    L::for($base + ['max_drawdown_pct' => 6.0], []) === ['dd'] && L::for($base + ['max_drawdown_pct' => 12.0], []) === []
    && L::for(['total_trades' => 0, 'max_drawdown_floating_pct' => 0.0] + $base, []) === []);

$view = (string) file_get_contents("{$root}/resources/views/param-search/board.blade.php");   // p145: «Resultados de búsqueda»
$check('F5: la pantalla muestra la flotante (respaldo: la de cierres) en tabla y tarjetas y explica la columna',
    substr_count($view, 'SB.num(m.max_drawdown_floating_pct ?? m.max_drawdown_pct, 1)') === 2
    && substr_count($view, 'SB.num(m.max_drawdown_pct, 1)') === 0
    && substr_count($view, 'title="Caída máxima con la operación abierta (la peor del periodo)">DD máx') === 1);

$check('F6: S-3: la estimación de tiempo de 15m (velas de 1m) es ≈ 4 veces la de 1h (p150: las dos ×1,75)',
    ParamSearchService::MINUTES_PER_COIN['15'] >= 4 * ParamSearchService::MINUTES_PER_COIN['60']);

echo "\nRESULTADO: " . ($fails === 0 ? 'TODO OK' : "{$fails} FALLA(N)") . "\n";
exit($fails === 0 ? 0 : 1);
