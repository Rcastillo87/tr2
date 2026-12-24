<?php
/**
 * p199 (D-126): Vista general por perfil. PHP puro, sin base.
 * O1–O7 cuentas (App\Support\OverviewStats): fechas de Colombia, sumas, racha, curva y caída, calendario, meses, riesgo, Paper contra Real
 * O8 lo que se envía de una posición abierta según el perfil
 * O9 lo guardado en caché son arreglos (Laravel no devuelve objetos de la caché)
 * O10 pantalla: canal público de Bybit, sin claves, se cierra con la pestaña oculta; la gráfica oculta las cuentas internas del VWAP
 * Uso: php tests/Forensic/overview_test.php (desde la raíz)
 */
declare(strict_types=1);

require getcwd() . '/app/Support/OverviewStats.php';
require getcwd() . '/app/Services/Overview.php';

use App\Support\OverviewStats as S;

$fails = 0;
$check = function (string $name, bool $ok, $d = null) use (&$fails): void {
    $fails += $ok ? 0 : 1;
    echo($ok ? 'PASS  ' : 'FAIL  ') . $name . ($ok || $d === null ? '' : '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE)) . "\n";
};
$eq = fn (float $a, ?float $b) => $b !== null && abs($a - $b) < 1e-6;
$at = fn (string $utc) => (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->getTimestamp();
$t = fn (string $utc, float $net, ?float $r = null, array $x = []) => $x + ['ts' => $at($utc), 'in' => $at($utc) - 3600, 'net' => $net, 'r' => $r, 'cost' => 1.0,
    'sym' => 'BTC', 'strat' => 'A', 'side' => 'Compra', 'cfg' => 7, 'reason' => 'stop loss'];

$now = $at('2026-12-24 21:00');   // jueves, 16:00 en Bogotá
$s = S::starts($now);
$check('O1 hoy, semana (lunes), mes y mes anterior empiezan a medianoche de Colombia', $s === ['today' => $at('2026-12-24 05:00'), 'week' => $at('2026-12-21 05:00'),
    'month' => $at('2026-12-01 05:00'), 'prev' => $at('2026-11-01 05:00')], $s);
$check('O1b en enero, el mes anterior es diciembre del otro año; el último día del mes no se corre', S::starts($at('2027-01-31 12:00'))['prev'] === $at('2026-12-01 05:00')
    && S::starts($at('2026-03-31 12:00'))['prev'] === $at('2026-02-01 05:00'));

$rows = [$t('2026-11-30 12:00', 100, 1.0), $t('2026-12-01 03:00', -40, -1.0), $t('2026-12-05 12:00', 60, 2.0), $t('2026-12-06 12:00', -90, null), $t('2026-12-24 12:00', 0.0, 0.0)];
$check('O2 una operación cerrada a las 22:00 del 30 de noviembre (hora de Colombia) es de noviembre', count(S::between($rows, $s['month'])) === 3 && count(S::between($rows, $s['prev'], $s['month'])) === 2);
$m = S::sum($rows);
$check('O3 suma: ganada solo si el neto es mayor que 0; ganado ÷ perdido en dinero y en R; sin R no entra al promedio', $m['n'] === 5 && $m['wins'] === 2 && $m['losses'] === 3
    && $eq(30, $m['net']) && $eq(160 / 130, $m['pf']) && $eq(3.0, $m['pf_r']) && $eq(1.5, $m['avg_win_r']) && $eq(-0.5, $m['avg_loss_r']) && $m['nr'] === 4 && $eq(5, $m['cost']), $m);
$e = S::sum([]);
$check('O3b sin operaciones: nada se divide por cero', $e['n'] === 0 && $e['wr'] === null && $e['pf'] === null && $e['pf_r'] === null && $e['avg_win'] === null);
$check('O4 racha: desde la más nueva', S::streak([$t('2026-12-01 1:00', 5), $t('2026-12-03 1:00', -5), $t('2026-12-02 1:00', -1)]) === ['n' => 2, 'win' => false] && S::streak([])['n'] === 0);

$c = S::curve([$t('2026-12-03 1:00', -300), $t('2026-12-01 1:00', 1000), $t('2026-12-04 1:00', 500), $t('2026-12-05 1:00', -200)], 10000);
$check('O5 curva en orden de cierre; caída de ahora y la peor, sobre su propio máximo', array_column($c['points'], 1) == [10000, 11000, 10700, 11200, 11000]
    && $eq(200, $c['dd']) && $eq(300, $c['max_dd']) && $eq(11000, $c['max_dd_base']) && $eq(11200, $c['peak']), $c);
$cal = S::calendar($rows, $now);
$check('O6 calendario: diciembre empieza en martes, 31 días, hoy 24; sin operaciones = vacío, no 0', $cal['first'] === 2 && count($cal['days']) === 31 && $cal['today'] === 24
    && $cal['days'][1]['v'] === null && $eq(60, $cal['days'][5]['v']) && $cal['days'][24]['v'] === 0.0 && $cal['days'][24]['n'] === 1, $cal['days'][1]);
$mm = S::months($rows, 1000);
$check('O6b mes a mes: el más nuevo primero, % sobre el saldo con que empezó ese mes', array_keys($mm) === ['2026-12', '2026-11'] && $eq(-30 / 1060 * 100, $mm['2026-12']['pct']) && $eq(6, $mm['2026-11']['pct']), $mm);
$o = S::openRisk([['dir' => 1, 'entry' => 100, 'sl' => 95, 'size' => 2], ['dir' => -1, 'entry' => 100, 'sl' => 90, 'size' => 1], ['dir' => -1, 'entry' => 10, 'sl' => 11, 'size' => 3]]);
$check('O7 riesgo abierto: suma solo lo que se perdería; lo asegurado va aparte y no lo tapa', $eq(13, $o['risk']) && $eq(10, $o['locked']) && $o['free'] === 1, $o);
$p = S::pairs([$t('2026-12-05 12:00', 1, 1.0), $t('2026-12-06 12:00', 1, 2.0)], [$t('2026-12-05 12:01', 1, 5.0, ['side' => 'Venta']), $t('2026-12-05 12:05', 1, 1.5), $t('2026-12-06 13:00', 1, 9.0)]);
$check('O7b Paper contra Real: solo la misma operación (misma dirección y abierta casi a la vez)', $p['n'] === 1 && $eq(1.5, $p['paper']) && $eq(1.0, $p['real']), $p);
$check('O7c textos', S::usd(-1234.4) === '−$1.234' && S::usd(5) === '+$5,00' && S::usd(5, false) === '$5,00' && S::num(-0.04) === '0,0' && S::num(2.25, 1, 'R') === '+2,3 R');

$row = new ReflectionMethod(App\Services\Overview::class, 'openRow');
$pos = ['id' => 1, 'pair' => 'BTCUSDT', 'sym' => 'BTC', 'dir' => 1, 'strat' => 'Secreta', 'entry' => 100.0, 'sl' => 95.0, 'tp' => 120.0, 'size' => 2.0, 'r' => 5.0, 'in' => 9, 'risk_base' => '1', 'sub' => 3];
$inv = $row->invoke(null, $pos, false);
$adm = $row->invoke(null, $pos, true);
$check('O8 posición abierta: el inversionista recibe solo moneda, dirección, entrada, tamaño y hora; administración, además SL, TP y riesgo',
    array_keys($inv) === ['id', 'pair', 'sym', 'dir', 'entry', 'size', 'in'] && $eq(10, $adm['risk']) && $adm['sl'] === 95.0, $inv);
$ov = (string) file_get_contents(getcwd() . '/app/Services/Overview.php');
$a = (int) strpos($ov, 'private static function consultant(');
$con = substr($ov, $a, strpos($ov, '// ── operaciones', $a) - $a);
$check('O8b el consultor no recibe nada de Real ni el tamaño en dinero', $a > 0 && ! preg_match('/closedReal|openReal|RealTrade|balance/', $con) && str_contains($con, "['size' => 1, 'risk' => 1]"));
$check('O9 las búsquedas en curso se guardan como arreglos (un objeto en caché daba error 500 a la segunda visita)',
    (bool) preg_match('/\'searches\' => array_map\(fn \(\$r\) => \(array\) \$r, DB::select/', $ov));

$js = (string) file_get_contents(getcwd() . '/resources/views/dashboard/_js.blade.php');
$check('O10 en vivo: canal público, sin claves ni órdenes, sin insertar HTML, y se corta con la pestaña oculta', str_contains($js, 'wss://stream.bybit.com/v5/public/linear')
    && ! preg_match('/api_key|secret|innerHTML|order\.create/i', $js) && str_contains($js, "document.hidden ? close() : open()"));
$tc = (string) file_get_contents(getcwd() . '/resources/views/trades/_chart_js.blade.php');
$ok = preg_match('/const TC_HELPER = (\/.+\/);/', $tc, $h) === 1;
$hid = $ok ? array_values(array_filter(['typical', 'tpv', 'cum_tpv', 'cum_vol', 'vwap_std_dev', 'vwap', 'vwap_upper', 'rsi', 'bnf_dev_pct', 'ema_fast'], fn ($k) => preg_match($h[1], $k) === 1)) : [];
$check('O11 gráfica: se ocultan las cuentas internas del VWAP y nada más', $hid === ['typical', 'tpv', 'cum_tpv', 'cum_vol', 'vwap_std_dev'] && str_contains($tc, 'data.signal.values.filter((v, n) => keep[n])'), $hid);

echo "\nRESULTADO: " . ($fails === 0 ? 'TODO OK' : "{$fails} FALLO(S)") . "\n";
exit($fails === 0 ? 0 : 1);
