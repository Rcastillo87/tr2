<?php
/**
 * p218 (D-142): lo que el inversionista ve de cada configuración en «Gestionar cuentas» (App\Support\PlainPast).
 * P1 el pasado con el riesgo de la cuenta, no con el del backtest; la caída se escala encadenando pérdidas
 * P2 sin datos no inventa nada; sin ganancia prometida ni palabras técnicas
 * P3 la pantalla: el inversionista recibe eso; administración, la tarjeta de siempre
 * P4 textos sin Paper, sin orden por métricas y las de una moneda juntas
 * PHP puro, sin base. Uso: php tests/Forensic/plain_past_test.php (desde la raíz)
 */
declare(strict_types=1);

foreach (['Support/RealRisk', 'Support/PlainPast'] as $f) {
    if (! is_file(getcwd() . "/app/{$f}.php")) {
        echo "FAIL  falta app/{$f}.php\n1 FALLOS\n";
        exit(1);
    }
    require getcwd() . "/app/{$f}.php";
}
use App\Support\PlainPast as P;

$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' && ! $ok ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
$read = fn (string $f) => (string) file_get_contents(getcwd() . '/' . $f);

$m = ['total_trades' => 120, 'win_rate' => 42.3, 'profit_factor' => 1.94, 'max_drawdown_floating_pct' => 16.0, 'max_drawdown_pct' => 12.0, 'risk_pct' => 1.0,
      'positive_active_months' => 19, 'active_months' => 24, 'positive_months' => 19, 'months_count' => 26, 'total_return_pct' => 163.4];
$p = P::of($m, 0.5, 5.2);
$check('P1a: meses ganados y peor caída con el riesgo de la cuenta (16 % al 1 % → 8,3 % al 0,5 %)',
    $p['lines'][0] === 'Ganó en 19 de 24 meses' && str_starts_with($p['lines'][1], 'Peor caída: cerca de 8,3 % arriesgando 0,5'), $p);
$check('P1b: con el mismo riesgo es la del backtest; con más riesgo cae más, sin pasar de 100 %',
    abs(P::drop(16, 1, 1) - 16) < 1e-9 && P::drop(16, 1, 2) > 29 && P::drop(16, 1, 2) < 32 && P::drop(90, 1, 5) < 100 && P::drop(0, 1, 5) == 0.0);
$check('P1c: backtest corrido con otro riesgo (0,5 %): no se escala dos veces', str_contains(P::of(['risk_pct' => 0.5] + $m, 0.5)['lines'][1], 'cerca de 16,0 %'));
$check('P2a: sin backtest o sin operaciones, nada', P::of(null, 0.5) === null && P::of(['total_trades' => 0] + $m, 0.5) === null);
$all = implode(' ', [...$p['lines'], ...$p['more']]);
$check('P2b: sin la ganancia del backtest ni palabras técnicas', ! str_contains($all, '163') && ! preg_match('/\b(PF|DD|Sharpe|Edge|Paper|[Bb]acktest|[Tt]rades?|Win rate)\b/u', $all), $all);
$check('P2c: el detalle en palabras', $p['more'] === ['Abre unas 5 operaciones al mes', 'De cada 100 operaciones, gana 42: pierde más veces, pero las que gana son más grandes', 'Por cada $1 que perdió, ganó $1,94'], $p['more']);
$check('P2d: si no llegó a ganar en total, no dice que las ganadoras son más grandes', P::of(['profit_factor' => 0.9] + $m, 0.5)['more'][0] === 'De cada 100 operaciones, gana 42');

$v = 'resources/views/trading/partials/';
$card = $read($v . '_config_card.blade.php');
$list = $read($v . 'subscriptions_list.blade.php');
$modal = $read($v . 'plan_modal.blade.php');
$acc = $read('resources/views/trading/accounts.blade.php');
$past = strpos($card, "@include('trading.partials._plain_past')");
$check('P3a: el inversionista recibe el resumen en palabras; retorno, métricas y tramos quedan para administración',
    $past !== false && (bool) preg_match('/@if\(\$anon\)\s*@include\(\'trading\.partials\._plain_past\'\)\s*@else/', $card)
    && strpos($card, "\$m['total_return_pct']") > $past && strpos($card, '<span>Win rate</span>') > $past && str_contains($card, '@if($r && ! $anon)'));
$check('P3b: con el riesgo de cada suscripción (lista) o del plan (ventana)', str_contains($list, "'cardRisk' => \$riskOf(\$first)") && str_contains($modal, "'cardRisk' => \$u['risk'] ?? \$planRisk"));
$check('P3c: las dos pantallas dicen que el pasado no garantiza', str_contains($list, 'No garantiza lo que viene.') && str_contains($modal, 'No garantiza lo que viene.'));
$check('P4a: sin «Paper» para el inversionista', str_contains($list, "\$anon ? 'una operación por moneda a la vez'") && str_contains($acc, "(\$anon ? '' : ' Paper sigue igual.')")
    && str_contains($read('resources/views/partials/_black_light_fields.blade.php'), "['El sistema', 'el sistema', '']") && str_contains($modal, "['black' => \$r['black'], 'anon' => \$anon]"));
$check('P4b: sin orden por métricas: las de una moneda siguen juntas', str_contains($acc, 'if (cards.length && !ACC_PLAIN) accSort(cards, f);') && str_contains($acc, 'ACC_PLAIN ? [] : [labs]'));
$check('P4c: el aviso amarillo de misma moneda es de administración; al inversionista, en una línea', str_contains($read($v . '_sub_coins.blade.php'), 'solo una abre a la vez.</div>'));

echo $fails === 0 ? "TODO OK\n" : "{$fails} FALLOS\n";
exit($fails === 0 ? 0 : 1);
