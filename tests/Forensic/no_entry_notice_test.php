<?php
/**
 * p214 (D-140): por qué una cuenta no está abriendo, en palabras (App\Support\NoEntryNotice).
 * N1 un texto por cada estado que produce RiskLimits::evaluate; con «ok», nada
 * N2 cuenta pausada o sin suscripciones manda sobre el estado; textos sin jerga (Paper, R, motor, trades)
 * N3 con la regla de verdad (evaluate): tope, tope con pausa, en pausa, abiertas, negro, saldo y sin confirmar
 * N4 la pantalla: solo el inversionista, con sus cuentas; la leyenda dice si el negro está encendido
 * PHP puro, sin base. Uso: php tests/Forensic/no_entry_notice_test.php (desde la raíz)
 */
declare(strict_types=1);

foreach (['Support/RealRisk', 'Support/SizeLight', 'Support/NoEntryNotice', 'Services/RiskLimits'] as $f) {
    require getcwd() . "/app/{$f}.php";
}
use App\Services\RiskLimits as L;
use App\Support\NoEntryNotice as N;

$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' && ! $ok ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
$read = fn (string $f) => (string) file_get_contents(getcwd() . '/' . $f);

$src = $read('app/Services/RiskLimits.php');
preg_match_all("/=> \\['([a-z_]+)', /", substr($src, (int) strpos($src, '[$state, $note] = match')), $m);
$states = array_values(array_unique($m[1]));
$r = ['max_loss' => 8.0, 'open' => 3, 'max_open' => 3, 'pause_days' => null, 'paused_text' => null];
$text = fn (string $s, array $x = [], bool $on = true, int $subs = 10) => N::text($on, $subs, ['state' => $s] + $x + $r, '1 de enero');
$missing = array_values(array_filter($states, fn ($s) => ($text($s) === null) !== ($s === 'ok')));
$check('N1 los siete estados del motor tienen texto; «ok», nada', count($states) === 7 && in_array('ok', $states, true) && $missing === [], [$states, $missing]);

$all = implode(' ', array_map(fn ($s) => $text($s)[1] ?? '', $states)) . ' ' . $text('ok', [], false)[1] . ' ' . $text('ok', [], true, 0)[1];
$check('N2 pausada y sin suscripciones mandan; sin jerga', str_contains($text('blocked', [], false)[1], 'pausada') && str_contains($text('black', [], true, 0)[1], 'no tiene suscripciones')
    && ! preg_match('/\bPaper\b|\bR\b|\bmotor\b|\btrades?\b/u', $all), $all);

$a = ['max_loss' => 8, 'max_open' => 3, 'month_at' => '2026-12-01', 'month_balance' => 1000.0, 'loss_enabled' => true, 'open_enabled' => true, 'pause_days' => null,
      'paused_until' => null, 'paused_until_text' => null, 'period_start' => null, 'period_start_text' => null, 'period_balance' => null];
$go = fn (array $x = [], float $pnl = 0.0, int $open = 0, ?array $un = null, ?string $black = null) => N::text(true, 5, L::evaluate($x + $a, $pnl, $open, '2026-12-01', 1000, 5000, true, '1 de enero', $un, $black), '1 de enero');
$got = ['ok' => $go(), 'tope' => $go([], -80.0), 'tope con pausa' => $go(['pause_days' => 7], -80.0), 'en pausa' => $go(['paused_until' => 9000, 'paused_until_text' => '3 de enero, 10:00']),
        'abiertas' => $go([], 0.0, 3), 'negro' => $go([], 0.0, 0, null, 'Paper va mal'), 'saldo' => $go(['month_balance' => null]), 'sin confirmar' => $go([], 0.0, 0, ['id' => 9, 'symbol' => 'SOL', 'status' => 'orphaned'])];
$check('N3 con la regla de verdad', $got['ok'] === null && str_contains($got['tope'][1], '(8 %)') && str_ends_with($got['tope'][1], 'el 1 de enero.')
    && str_ends_with($got['tope con pausa'][1], 'por 7 días.') && str_contains($got['en pausa'][1], 'hasta el 3 de enero, 10:00') && str_contains($got['abiertas'][1], '3 de 3')
    && $got['negro'][0] === '⚫' && str_contains($got['negro'][1], 'Vuelve sola') && str_contains($got['saldo'][1], 'saldo') && str_contains($got['sin confirmar'][1], 'confirmando'), $got);

$c = $read('app/Http/Controllers/TradingController.php');
$v = $read('resources/views/trading/partials/_no_entry_notice.blade.php');
$l = $read('resources/views/trading/partials/_size_light_legend.blade.php');
$check('N4 solo el inversionista y sus cuentas; el texto va escapado; la leyenda explica el negro', str_contains($c, '$noEntry = $hideStrategy ? $this->noEntry($user->id, $filterAccount) : [];')
    && str_contains($c, "BrokerAccount::where('user_id', \$userId)") && ! str_contains($v, '{!!') && str_contains($read('resources/views/trading/index.blade.php'), "@include('trading.partials._no_entry_notice')")
    && str_contains($l, 'lo tienes apagado') && str_contains($l, 'lo tienes encendido') && str_contains($l, 'es el único que no deja abrir'));

echo $fails ? "\n{$fails} FALLARON\n" : "\nTODO OK\n";
exit($fails ? 1 : 0);
