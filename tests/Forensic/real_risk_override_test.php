<?php
/**
 * p178 (D-109): riesgo por operación de las suscripciones de Real desde la pantalla de Cuentas. PHP puro, sin base.
 * - A: App\Support\RealRisk: la regla del motor (propio manda; si no, el de la configuración; 1 % si falta), lo que
 *      escribe el usuario (coma o punto, vacío = configuración, 0,05–2 %), el formato y el total si todas abren
 *      (una posición por moneda: cuenta la de mayor riesgo; solo las activas).
 * - B: rutas y controlador (permiso, cuenta propia, suscripción de esa cuenta, validación, todas en una consulta).
 * - C: pantalla (botón por moneda con SweetAlert, «Riesgo de todas…», total) y que el motor y Paper no cambian.
 * Uso: cd <raíz del proyecto> && php tests/Forensic/real_risk_override_test.php
 */
declare(strict_types=1);

$root = getcwd();
$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
$src = fn (string $f) => is_file("{$root}/{$f}") ? file_get_contents("{$root}/{$f}") : '';

if (! is_file("{$root}/app/Support/RealRisk.php")) {
    $check('A0: existe App\Support\RealRisk', false);
    echo "\nRESULTADO: 1 FALLO(S)\n";
    exit(1);
}
require "{$root}/app/Support/RealRisk.php";
$R = App\Support\RealRisk::class;

// A · regla
// p206 (D-134): el riesgo es de la suscripción; sin valor, 0,3 % (nunca el del backtest)
$check('A1: el riesgo de la suscripción, tal como está guardado', $R::of('0.60') === 0.6 && $R::of(1.5) === 1.5);
$check('A2: sin valor -> 0,3 %, sin mirar la configuración', $R::of(null) === 0.3 && $R::of('') === 0.3 && ! method_exists($R, 'effective'));
$check('A5: lo que escribe el usuario: coma, punto, con %', $R::parse('0,6') === 0.6 && $R::parse('0.6') === 0.6 && $R::parse(' 0,3 % ') === 0.3
    && $R::parse('2') === 2.0 && $R::parse('0,05') === 0.05);
$check('A6: vacío = 0,3 %', $R::parse('') === 0.3 && $R::parse(null) === 0.3 && $R::parse('  ') === 0.3);
$check('A7: fuera de 0,05–2 % o ilegible = inválido', $R::parse('0,04') === false && $R::parse('2,01') === false && $R::parse('0') === false
    && $R::parse('-1') === false && $R::parse('abc') === false && $R::parse('1,2,3') === false && $R::parse('1e2') === false);
$check('A7b: un arreglo u otro tipo enviado a mano = inválido (no un error 500)', $R::parse(['0.3']) === false && $R::parse(true) === false);
$check('A8: dos decimales (la columna es numeric(5,2))', $R::parse('0,333') === 0.33);
$check('A9: formato', $R::fmt(0.6) === '0,6 %' && $R::fmt(1.0) === '1 %' && $R::fmt(0.25) === '0,25 %' && $R::fmt(6.9) === '6,9 %');
$subs = [
    ['symbol' => 'ZECUSDT', 'status' => 'active', 'pct' => 0.6],
    ['symbol' => 'ZECUSDT', 'status' => 'active', 'pct' => 0.3],    // misma moneda: solo una abre a la vez
    ['symbol' => 'BTCUSDT', 'status' => 'active', 'pct' => 0.3],
    ['symbol' => 'ETHUSDT', 'status' => 'paused', 'pct' => 1.0],    // pausada: no abre
    ['symbol' => 'SOLUSDT', 'status' => 'retiring', 'pct' => 1.0],  // terminando su ciclo: no abre
];
$check('A10: si todas abren: una por moneda (la de mayor riesgo), solo las activas', $R::ifAllOpen($subs) === 0.9, $R::ifAllOpen($subs));
$check('A10b: por moneda, para sumar las que se van a agregar', $R::byCoin($subs) === ['ZECUSDT' => 0.6, 'BTCUSDT' => 0.3], $R::byCoin($subs));
$check('A11: sin suscripciones activas -> 0', $R::ifAllOpen([]) === 0.0);
$check('A12: rango para los mensajes', $R::rangeText() === '0,05 % – 2 %');

// B · rutas y controlador
$routes = $src('routes/web.php');
$check('B1: rutas PATCH de una y de todas, dentro del grupo de Trading real', str_contains($routes, "Route::patch('/accounts/{account}/subscriptions/risk',")
    && str_contains($routes, "[RealStrategySubscriptionController::class, 'riskAll'])->name('subscriptions.risk-all')")
    && str_contains($routes, "Route::patch('/accounts/{account}/subscriptions/{subscription}/risk',")
    && str_contains($routes, "[RealStrategySubscriptionController::class, 'risk'])->name('subscriptions.risk')")
    && strpos($routes, "'subscriptions.risk'") > strpos($routes, "Route::middleware('can:viewRealTrading')->prefix('trading')"));
$ctl = $src('app/Http/Controllers/RealStrategySubscriptionController.php');
preg_match('/public function risk\(.*?\n    }\n/s', $ctl, $m1);
preg_match('/public function riskAll\(.*?\n    }\n/s', $ctl, $m2);
$one = $m1[0] ?? '';
$all = $m2[0] ?? '';
$check('B2: una: permiso, cuenta propia y suscripción de esa cuenta', str_contains($one, "Gate::authorize('viewRealTrading');")
    && str_contains($one, '$account->user_id !== auth()->id() || $subscription->broker_account_id !== $account->id') && str_contains($one, 'abort(403)'));
$check('B3: una: valida con RealRisk::parse y rechaza lo inválido sin guardar',
    str_contains($one, "\$pct = RealRisk::parse(\$request->input('risk_pct'));") && strpos($one, 'if ($pct === false)') < strpos($one, '->save()')
    && str_contains($one, 'withErrors'));
$check('B4: una: guarda el riesgo propio ', str_contains($one, '$subscription->risk_override_pct = $pct;')
    && str_contains($one, '$subscription->save();'));
$check('B5: todas: permiso y cuenta propia', str_contains($all, "Gate::authorize('viewRealTrading');")
    && str_contains($all, '$account->user_id !== auth()->id()') && str_contains($all, 'abort(403)'));
$check('B6: todas: valida y actualiza las de ESA cuenta en una consulta',
    strpos($all, 'if ($pct === false)') < strpos($all, '->update(')
    && str_contains($all, "RealStrategySubscription::where('broker_account_id', \$account->id)->update(['risk_override_pct' => \$pct]);"));
$check('B7: los mensajes dicen que rige desde la próxima operación', substr_count($one . $all, 'Rige desde la próxima operación') === 2);
$check('B8: risk_override_pct no se recibe al suscribir (no está en $fillable)',
    ! str_contains(explode('protected $casts', $src('app/Models/RealStrategySubscription.php'))[0], "'risk_override_pct'"));

// p206 (D-134): al agregar
preg_match('/private function subscribe\(.*?\n    }\n/s', $ctl, $m3);
$sub = $m3[0] ?? '';
$check('B9: agregar una o todas: mismo camino, valida antes de crear, y el riesgo se guarda en cada una',
    substr_count($ctl, 'return $this->subscribe($request, $account,') === 2 && $sub !== ''
    && strpos($sub, 'if ($pct === false)') < strpos($sub, 'new RealStrategySubscription(') && str_contains($sub, "], 422)")
    && str_contains($sub, '$sub->risk_override_pct = $pct;') && ! str_contains($ctl, 'RealStrategySubscription::create('));
$check('B10: las que ya estaban no se tocan', str_contains($sub, 'if ($have->has($config->id)) {') && ! str_contains($sub, '->update('));

// C · pantalla, motor y Paper
$list = $src('resources/views/trading/partials/subscriptions_list.blade.php');
$coins = $src('resources/views/trading/partials/_sub_coins.blade.php');
$page = $src('resources/views/trading/accounts.blade.php');
$check('C1: el riesgo de cada suscripción sale de la regla del motor (RealRisk::of)',
    str_contains($list, '$riskOf = fn ($s) => \App\Support\RealRisk::of($s->risk_override_pct);')
    && str_contains($list, "'riskOf' => \$riskOf]"));
$check('C2: total «si todas abren» (las que terminan su ciclo no cuentan) y botón «Riesgo de todas…»',
    str_contains($list, "'status' => \$s->retire_on_close ? 'retiring' : (string) \$s->status") && str_contains($list, 'Si todas abren a la vez:')
    && str_contains($list, "route('trading.subscriptions.risk-all', \$account)") && str_contains($list, 'onsubmit="return confirmRiskAll(event, this,')
    && str_contains($list, '>Riesgo de todas…</button>'));
$check('C3: cada moneda: botón «Riesgo …» con su formulario PATCH y SweetAlert',
    str_contains($coins, "route('trading.subscriptions.risk', [\$account, \$sub])") && str_contains($coins, 'onsubmit="return confirmSubRisk(event, this,')
    && str_contains($coins, '<input type="hidden" name="risk_pct" value="">') && str_contains($coins, "@method('PATCH')")
    && ! str_contains($coins, '(config.)'));
$retiring = explode('@else', $coins, 2)[0];
$check('C4: la que termina su ciclo (no abre nada nuevo) no muestra el botón', ! str_contains($retiring, 'confirmSubRisk'));
$check('C5: SweetAlert con campo, validación igual a la del servidor y «Aplicar a todas»',
    str_contains($page, "input: 'text'") && str_contains($page, 'inputValidator: v => riskParse(v) === null')
    && str_contains($page, 'const RISK_MIN = {{ \App\Support\RealRisk::MIN }}, RISK_MAX = {{ \App\Support\RealRisk::MAX }}, ')
    && str_contains($page, "replace(/[%\\s]/g, '').replace(',', '.')") && str_contains($page, "'Aplicar a todas'")
    && str_contains($page, 'Solo Real · las operaciones abiertas no cambian · Paper sigue igual'));
preg_match('/function confirmSubRisk\(.*?\n}\n/s', $page, $j1);
preg_match('/function confirmRiskAll\(.*?\n}\n/s', $page, $j2);
$check('C5b: la ventana de agregar trae el campo con 0,3, el total si todas abren y lo envía',
    str_contains($page, 'RISK_DEFAULT = {{ \App\Support\RealRisk::DEFAULT }};') && str_contains($page, "inputValue: String(RISK_DEFAULT).replace('.', ',')")
    && substr_count($page, 'askAddRisk(form, accountId, ') === 3 && str_contains($page, "form.querySelector('input[name=risk_pct]').value = String(riskParse(r.value));")
    && str_contains($src('resources/views/trading/partials/_add_config_button.blade.php'), 'name="risk_pct"') && str_contains($list, 'data-by-coin="{{ json_encode((object) $byCoin) }}"'));
$check('C6: el nombre, la moneda y la cuenta se escapan en el SweetAlert', str_contains($j1[0] ?? '', '${esc(name)}')
    && str_contains($j1[0] ?? '', '${esc(coin)}') && str_contains($j2[0] ?? '', '${esc(label)}')
    && ! preg_match('/\$\{(name|coin|label)\}/', ($j1[0] ?? '') . ($j2[0] ?? '')));
$job = $src('app/Jobs/RealTradingAccountTickJob.php');
$eng = $src('python-engine/trading/real_trader.py');
$check('C7: el motor ya recibe y aplica el riesgo propio , y siempre le llega un valor',
    str_contains($job, "'risk_override_pct'        => RealRisk::of(\$sub->risk_override_pct),") && str_contains($eng, "override = sub.get('risk_override_pct')")
    && str_contains($eng, "get('risk_per_trade_pct', 1.0)"));
$paper = $src('app/Http/Controllers/PaperTradingController.php') . $src('python-engine/trading/paper_trader.py');
$check('C8: Paper no usa el riesgo propio de Real', $paper !== '' && ! str_contains($paper, 'risk_override_pct'));

echo "\nRESULTADO: " . ($fails === 0 ? 'TODO OK' : "{$fails} FALLO(S)") . "\n";
exit($fails === 0 ? 0 : 1);
