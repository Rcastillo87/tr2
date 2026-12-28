<?php
/**
 * p210 (dueño 28-dic, D-137): plan de riesgo de una cuenta de Real. PHP puro, sin base.
 * L1 cuánto gasta cada configuración: riesgo × 0,5 × √(operaciones al mes × flat²); con pocas operaciones se acerca al promedio; sin datos
 * L2 panel: suma por moneda; las que salen no cuentan, las pausadas sí
 * L3 la ventana usa la misma cuenta y la misma tolerancia que el servidor, y manda todo junto
 * L4 un solo camino para agregar, quitar y cambiar el riesgo: rutas, permiso, cuenta propia, validación, tope y transacción
 * L5 lo viejo se quitó (ventana de agregar, «Riesgo de todas…», formulario de límites y sus rutas)
 * L6 RealRisk: el riesgo de la suscripción (0,3 % sin valor), formato y total si todas abren; el motor lo recibe y Paper no lo usa
 * Uso: cd <raíz del proyecto> && php tests/Forensic/risk_plan_test.php · Antes del parche: FALLA todo.
 */
declare(strict_types=1);

$root = getcwd();
$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' && ! $ok ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
$read = fn (string $p): string => (string) @file_get_contents("{$root}/{$p}");
if (! is_file("{$root}/app/Services/RiskPlan.php")) {
    $check('L0: existe App\Services\RiskPlan', false);
    exit(1);
}
require "{$root}/vendor/autoload.php";
use App\Models\BrokerAccount;
use App\Models\RealStrategySubscription;
use App\Services\RiskPlan as P;
use App\Support\RealRisk as R;

// L1
$c = fn (int $id, ?float $m, $s) => (object) ['id' => $id, 'avg_monthly_trades' => $m, 'r_stats' => $s];
$near = fn (float $a, float $b) => abs($a - $b) < 1e-3;
$k = P::costs([$c(1, 4.0, ['n' => 270, 'avg' => 1, 'sd' => 2, 'flat' => 1.0]), $c(2, 9.0, json_encode(['n' => 30, 'avg' => 1, 'sd' => 2, 'flat' => 2.0])), $c(3, null, null)]);
$all = (270 * 1 + 30 * 4) / 300;
$check('L1: con muchas operaciones, casi lo suyo; con 30, a mitad de camino del promedio; el JSON de la base también se lee',
    $near($k[1], .5 * sqrt(4 * (.9 * 1 + .1 * $all))) && $near($k[2], .5 * sqrt(9 * (.5 * 4 + .5 * $all))), $k);
$check('L1: sin datos: el promedio de operaciones al mes y de movimiento de las demás', $near($k[3], .5 * sqrt(6.5 * $all)), $k);
$check('L1: ninguna con datos: no se rompe ni da cero', $near(P::costs([$c(1, null, null)])[1], .5 * sqrt(4 * 1.5 ** 2)) && P::costs([]) === []);
$check('L1: total del plan', $near(P::total([1 => .3, 2 => .6, 99 => 1.0], [1 => 2.0, 2 => 1.0]), 1.2));

// L2
$sub = fn (int $cfg, string $sym, $risk, bool $leaving = false, string $st = 'active') => (new RealStrategySubscription)->forceFill(['paper_strategy_config_id' => $cfg, 'symbol' => $sym,
    'risk_override_pct' => $risk, 'retire_on_close' => $leaving, 'status' => $st]);
$a = (new BrokerAccount)->forceFill(['id' => 1, 'max_monthly_loss_pct' => 12]);
$a->setRelation('subscriptions', collect([$sub(1, 'ZECUSDT', '0.60'), $sub(2, 'ZECUSDT', null), $sub(3, 'BTCUSDT', '0.30', false, 'paused'), $sub(4, 'ETHUSDT', '2.00', true)]));
$p = P::panel($a, [1 => 2.0, 2 => 1.0, 3 => 1.0, 4 => 5.0]);
$check('L2: por moneda de mayor a menor; la que sale no cuenta, la pausada sí; rango de riesgos', array_keys($p['parts']) === ['ZEC', 'BTC'] && $near($p['parts']['ZEC'], 1.5) && $near($p['used'], 1.8)
    && $p['cap'] === 12.0 && $p['n'] === 3 && $p['risk'] === [0.3, 0.6], $p);
$a->setRelation('subscriptions', collect());
$check('L2: sin suscripciones', P::panel($a, []) === ['cap' => 12.0, 'used' => 0, 'parts' => [], 'n' => 0, 'risk' => null], P::panel($a, []));

// L3
$js = $read('public/js/risk-plan.js');
$svc = $read('app/Services/RiskPlan.php');
$ctl = $read('app/Http/Controllers/RiskPlanController.php');
$modal = $read('resources/views/trading/partials/plan_modal.blade.php');
$check('L3: misma suma y tolerancia que el servidor, con el gasto que manda el servidor', str_contains($js, 'const EPS = 0.005;') && str_contains($svc, '$used > $cap + 0.005')
    && str_contains($js, 'u.on ? u.risk * u.cost : 0') && str_contains($modal, "'cost' => \$u['cost']"));
$check('L3: tope, riesgos y semáforos se guardan juntos, en una sola petición', str_contains($js, 'body.subs = chosen().flatMap(u => u.ids.map(id => ({ id, risk: u.risk })));') && substr_count($js, "method: 'PATCH'") === 1
    && str_contains($modal, "partials._size_light_fields") && str_contains($modal, 'partials._black_light_fields'));
$check('L3: los nombres que escribe la ventana van escapados', ! str_contains($js, '${u.coin}') && ! str_contains($js, '${x.n}') && str_contains($js, 'esc(u.coin)') && str_contains($js, 'esc(x.n)'));

// L4
$routes = $read('routes/web.php');
$check('L4: ver y guardar, dentro de Trading real', str_contains($routes, "Route::get('/accounts/{account}/plan',") && str_contains($routes, "Route::patch('/accounts/{account}/plan',")
    && strpos($routes, "'accounts.plan.save'") > strpos($routes, "Route::middleware('can:viewRealTrading')->prefix('trading')"));
$check('L4: permiso y cuenta propia en los dos', substr_count($ctl, '$this->own($account);') === 2 && str_contains($ctl, "Gate::authorize('viewRealTrading');") && str_contains($ctl, 'abort_if($account->user_id !== auth()->id(), 403);'));
$check('L4: riesgo entre los límites de RealRisk, sin repetidas', str_contains($ctl, "'subs.*.risk'           => ['required', 'numeric', 'min:' . RealRisk::MIN, 'max:' . RealRisk::MAX]") && str_contains($ctl, "'subs.*.id'             => ['required', 'integer', 'distinct']"));
$check('L4: todo o nada, y el tope se revisa antes de escribir', str_contains($svc, 'DB::transaction(function () use ($account, $subs, $settings): ?string {') && strpos($svc, '$used > $cap + 0.005') < strpos($svc, '$s->save();')
    && strpos($svc, '$used > $cap + 0.005') < strpos($svc, '$account->update($settings);') && str_contains($svc, 'SubscriptionRetirement::split('));
$check('L4: el riesgo no se recibe en masa ($fillable)', ! str_contains(explode('protected $casts', $read('app/Models/RealStrategySubscription.php'))[0], "'risk_override_pct'"));

// L5
$page = $read('resources/views/trading/accounts.blade.php') . $read('resources/views/trading/partials/subscriptions_list.blade.php') . $read('resources/views/trading/partials/_sub_coins.blade.php');
$old = array_filter(['subscribeModalOverlay', 'askAddRisk', 'confirmRiskAll', 'confirmSubRisk', 'submitAddAllForm', 'showConfigModal', 'subscriptions.store', 'subscriptions.risk', 'accounts.limits', 'updateLimits', 'storeAll'],
    fn ($w) => str_contains($page . $routes . $read('app/Http/Controllers/RealStrategySubscriptionController.php') . $read('app/Http/Controllers/BrokerAccountController.php'), $w));
$check('L5: sin restos de la ventana ni de los formularios de antes', $old === [] && ! is_file("{$root}/resources/views/trading/partials/risk_limits.blade.php")
    && ! is_file("{$root}/resources/views/trading/partials/_add_config_button.blade.php") && ! method_exists(R::class, 'parse'), $old);

// L6
$check('L6: el de la suscripción; sin valor, 0,3 % (nunca el del backtest)', R::of('0.60') === 0.6 && R::of(null) === 0.3 && R::of('') === 0.3);
$check('L6: formato y rango', R::fmt(0.6) === '0,6 %' && R::fmt(1.0) === '1 %' && R::fmt(0.25) === '0,25 %' && R::rangeText() === '0,05 % – 2 %');
$subs = [['symbol' => 'ZECUSDT', 'status' => 'active', 'pct' => 0.6], ['symbol' => 'ZECUSDT', 'status' => 'active', 'pct' => 0.3], ['symbol' => 'BTCUSDT', 'status' => 'active', 'pct' => 0.3],
    ['symbol' => 'ETHUSDT', 'status' => 'paused', 'pct' => 1.0], ['symbol' => 'SOLUSDT', 'status' => 'retiring', 'pct' => 1.0]];
$check('L6: si todas abren: una por moneda (la de mayor riesgo), solo las activas', R::ifAllOpen($subs) === 0.9 && R::ifAllOpen([]) === 0.0, R::ifAllOpen($subs));
$check('L6: al motor siempre le llega un valor, y Paper no lo usa', str_contains($read('app/Jobs/RealTradingAccountTickJob.php'), "'risk_override_pct'        => RealRisk::of(\$sub->risk_override_pct),")
    && str_contains($read('python-engine/trading/real_trader.py'), "override = sub.get('risk_override_pct')")
    && ! str_contains($read('app/Http/Controllers/PaperTradingController.php') . $read('python-engine/trading/paper_trader.py'), 'risk_override_pct'));

echo "\nRESULTADO: " . ($fails ? "{$fails} FALLO(S)" : 'TODO OK') . "\n";
exit($fails ? 1 : 0);
