<?php
/**
 * p219 (D-143): tarjeta del inversionista en «Gestionar cuentas» y en el paso 2 del plan.
 * R1 el pasado llevado al riesgo de la cuenta (App\Support\AtRisk): compuesto, sin pasar de −100 %, y el del backtest si es el mismo
 * R2 la ventana del plan usa la misma cuenta al mover el riesgo
 * L1 cómo va en su cuenta: varias suscripciones suman; sin precio de lo abierto no se inventa
 * V1 cada rol con su tarjeta, en las dos pantallas; sin nombre de estrategia ni configuración
 * V2 nada de lo que tenía la tarjeta de antes se pierde; dice que el pasado no garantiza
 * V3 consultas: una pasada por pantalla, sin esperar al motor
 * PHP puro, sin base. Uso: php tests/Forensic/investor_card_test.php (desde la raíz)
 */
declare(strict_types=1);

foreach (['Support/AtRisk', 'Support/StrategyLabel', 'Services/SubscriptionLive'] as $f) {
    if (! is_file(getcwd() . "/app/{$f}.php")) {
        echo "FAIL  falta app/{$f}.php\n1 FALLOS\n";
        exit(1);
    }
    require getcwd() . "/app/{$f}.php";
}
use App\Services\SubscriptionLive as L;
use App\Support\AtRisk as A;
use App\Support\StrategyLabel as S;

$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' && ! $ok ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
$read = fn (string $f) => (string) file_get_contents(getcwd() . '/' . $f);
$near = fn (?float $a, float $b, float $e = 0.05) => $a !== null && abs($a - $b) < $e;

$card = ['summary' => ['total_return_pct' => 62.1, 'max_drawdown_floating_pct' => 5.2, 'max_drawdown_pct' => 4.6, 'risk_pct' => 1.0], 'ret_month' => 2.05,
         'tramos' => ['is' => ['ret' => 32.1], 'oos' => ['ret' => -5.0], 'test' => ['ret' => 11.4]]];
$f = A::figures($card, 0.55);
$check('R1a: +62,1 % y caída 5,2 % al 1 % → +30,4 % y 2,9 % al 0,55 %', $near($f['ret'], 30.4) && $near($f['dd'], 2.9) && $near($f['month'], 1.13) && $near($f['tramos']['is'], 16.5)
    && $f['tramos']['oos'] < 0 && $f['tramos']['oos'] > -5, $f);
$same = A::figures($card, 1.0);
$check('R1b: con el mismo riesgo, los del backtest', $near($same['ret'], 62.1, 1e-6) && $near($same['dd'], 5.2, 1e-6) && $near($same['month'], 2.05, 1e-6));
$half = A::figures(['summary' => ['risk_pct' => 0.5] + $card['summary']] + $card, 0.5);
$check('R1c: backtest corrido al 0,5 %: no se escala dos veces', $near($half['ret'], 62.1, 1e-6) && $half['from'] === 0.5);
$check('R1d: nunca pierde más de 100 % y sin datos queda en null', A::grow(-90, 5) >= -100 && A::grow(-150, 2) === -100.0 && A::grow(0, 3) === 0.0
    && A::figures(['summary' => []], 0.5) === ['from' => 1.0, 'ret' => null, 'dd' => null, 'month' => null, 'tramos' => null]);
$js = $read('public/js/risk-plan.js');
$check('R2: el plan recalcula con la misma cuenta', str_contains($js, 'const grow = (v, k) => (Math.max(0, 1 + v / 100) ** k - 1) * 100;') && str_contains($js, 'drawPast(card, u.risk);')
    && str_contains($js, 'k = risk / at.from'));

$live = [1 => ['n' => 2, 'won' => 1, 'pnl' => 19.1, 'open' => 1, 'float' => 8.0], 2 => ['n' => 1, 'won' => 0, 'pnl' => -5.1, 'open' => 1, 'float' => null], 3 => ['n' => 9, 'won' => 9, 'pnl' => 99.0, 'open' => 0, 'float' => null]];
$check('L1: suma solo las de la tarjeta; lo abierto sin precio no se inventa', array_map(fn ($x) => round((float) $x, 2), L::sum($live, [1, 2])) === ['n' => 3.0, 'won' => 1.0, 'pnl' => 14.0, 'open' => 2.0, 'float' => 8.0]
    && L::sum($live, [3])['float'] === null && L::sum($live, [7]) === ['n' => 0, 'won' => 0, 'pnl' => 0.0, 'open' => 0, 'float' => null], L::sum($live, [1, 2]));
$check('L2: temporalidad en palabras', array_map([S::class, 'intervalText'], ['15', '60', '120', '240', 'D']) === ['15 minutos', '1 hora', '2 horas', '4 horas', '1 día']);

$v = 'resources/views/trading/partials/';
$inv = $read($v . '_investor_card.blade.php');
$adm = $read($v . '_config_card.blade.php');
$list = $read($v . 'subscriptions_list.blade.php');
$modal = $read($v . 'plan_modal.blade.php');
$pick = "@include(\$anon ? 'trading.partials._investor_card' : 'trading.partials._config_card', [";
$check('V1a: cada rol con su tarjeta en la lista y en el plan', str_contains($list, $pick) && str_contains($modal, $pick));
$check('V1b: la del inversionista no toca el nombre ni la configuración', ! preg_match('/\$title|\$subtitle|\'cfg\'|\[\'params\'\]|->strategy|data-cfg/', $inv) && ! str_contains($adm, '$anon'));
$need = ['$starColor', "'Elegir'", "'Prueba final'", 'Sharpe', 'Edge', "\$r['labels']", "\$m['loss_streak']", "\$m['win_rate']", "\$m['profit_factor']", "\$m['total_trades']", "\$at['month']", "\$at['dd']", '$wins[0]', "\$now['float']"];
$gone = array_values(array_filter($need, fn ($x) => ! str_contains($inv, $x)));
$check('V2a: conserva estrellas, retorno, promedio al mes, métricas, tramos y etiquetas; suma cómo va y los meses', $gone === [], $gone);
$check('V2b: el pasado no garantiza, en las dos pantallas; sin Paper', str_contains($list, 'No garantiza lo que viene.') && str_contains($modal, 'No garantiza lo que viene.')
    && ! str_contains((string) preg_replace('/\{\{--.*?--\}\}/s', '', $inv), 'Paper'));
$src = $read('app/Services/SubscriptionLive.php');
$check('V3: cómo van, en una pasada por pantalla y sin preguntar al motor', substr_count($read('app/Http/Controllers/TradingController.php'), 'SubscriptionLive::of(') === 1
    && substr_count($read('app/Http/Controllers/RiskPlanController.php'), 'SubscriptionLive::of(') === 1 && ! str_contains($list . $modal . $inv, 'SubscriptionLive::of(') && ! str_contains($src, 'LivePrices::'));

echo $fails === 0 ? "TODO OK\n" : "{$fails} FALLOS\n";
exit($fails === 0 ? 0 : 1);
