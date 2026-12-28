<?php
/**
 * p210 (D-137): el plan de riesgo contra una base: ver y guardar por la ruta real. Dentro de una transacción que se revierte.
 * Solo corre en una base cuyo nombre termine en «test» (D-56). Uso: cd <raíz del proyecto> && php tests/Forensic/risk_plan_db_test.php
 */
declare(strict_types=1);

require getcwd() . '/vendor/autoload.php';
$app = require getcwd() . '/bootstrap/app.php';
$http = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['session.driver' => 'array']);

use App\Models\User;
use App\Services\RiskPlan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

if (! str_ends_with((string) DB::connection()->getDatabaseName(), 'test')) {
    echo "OMITIDA: la base no termina en «test» (D-56)\n";
    exit(0);
}
$app['env'] = 'testing';   // sin CSRF: aquí se prueban el controlador, los permisos y la base
$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' && ! $ok ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
DB::beginTransaction();
try {
    foreach (['users', 'broker_accounts', 'real_strategy_subscriptions', 'real_trades'] as $t) {
        DB::statement("SELECT setval(pg_get_serial_sequence('{$t}', 'id'), (SELECT coalesce(max(id), 1) FROM {$t}))");
    }
    $mk = fn (string $role) => User::find(DB::table('users')->insertGetId(['name' => $role, 'email' => $role . uniqid() . '@prueba.test', 'password' => 'x', 'role' => $role, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]));
    $me = $mk('admin');
    $other = $mk('inversionista');
    $acc = DB::table('broker_accounts')->insertGetId(['user_id' => $me->id, 'broker' => 'bybit', 'account_type' => 'demo', 'label' => 'Prueba', 'status' => 'active', 'max_monthly_loss_pct' => 5, 'max_open_trades' => 3,
        'monthly_loss_enabled' => false, 'created_at' => now(), 'updated_at' => now()]);
    $cfg = DB::table('paper_strategy_configs')->where('active', true)->orderBy('id')->limit(5)->get();
    DB::table('paper_strategy_configs')->update(['r_stats' => json_encode(['n' => 100, 'avg' => 0.5, 'sd' => 2, 'flat' => 1.2]), 'avg_monthly_trades' => 4]);
    [$a, $b, $c, $d, $e] = $cfg->pluck('id')->map(fn ($i) => (int) $i)->all();
    $cost = RiskPlan::allCosts()[$a];
    $go = function (User $u, string $method, array $data = []) use ($http, $acc) {
        Illuminate\Support\Facades\Auth::setUser($u);
        $r = Request::create(rtrim((string) config('app.url'), '/') . "/trading/accounts/{$acc}/plan", $method, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $data ? json_encode($data) : null);
        $res = $http->handle($r);

        return [$res->getStatusCode(), $method === 'GET' ? (string) $res->getContent() : json_decode((string) $res->getContent(), true)];
    };
    $form = fn (array $subs, float $cap = 8, array $x = []) => $x + ['max_monthly_loss_pct' => $cap, 'loss_pause_days' => null, 'max_open_trades' => 9, 'subs' => array_map(fn ($i, $r) => ['id' => $i, 'risk' => $r], array_keys($subs), $subs),
        'size_light_enabled' => '1', 'size_light_auto' => '1', 'size_light_window' => 25, 'size_light_up_r' => 2, 'size_light_up_mult' => 1.5, 'size_light_down_mult' => 0.5, 'black_enabled' => '0', 'black_auto' => '1'];
    $state = fn () => DB::table('real_strategy_subscriptions')->where('broker_account_id', $acc)->orderBy('paper_strategy_config_id')->get()
        ->mapWithKeys(fn ($s) => [(int) $s->paper_strategy_config_id => (float) $s->risk_override_pct . '|' . $s->status . ($s->retire_on_close ? '|sale' : '')])->all();

    [$st] = $go($me, 'PATCH', $form([$a => 0.3, $b => 0.6]));
    $row = DB::table('broker_accounts')->find($acc);
    $check('crear: agrega las dos con su riesgo, enciende el tope y guarda lo demás', $st === 200 && $state() === [$a => '0.3|active', $b => '0.6|active'] && $row->monthly_loss_enabled && (float) $row->max_monthly_loss_pct === 8.0
        && (int) $row->max_open_trades === 9 && $row->open_trades_limit_enabled && ! $row->black_enabled, [$st, $state(), $row]);
    [$st, $h] = $go($me, 'GET');
    $check('ver: trae las tarjetas y el gasto; al dueño, con nombres', $st === 200 && str_contains($h, 'data-plan=') && substr_count($h, 'id="plan-u') >= 5 && str_contains($h, 'data-cfg'), $st);

    $fit = floor(8 / $cost * 100) / 100;
    [$st, $r] = $go($me, 'PATCH', $form([$a => 2.0, $b => 2.0, $c => 2.0, $d => 2.0]));
    $check('pasarse del tope: no guarda nada y lo dice', $st === 422 && str_contains($r['message'], 'tu tope es 8 %') && $state() === [$a => '0.3|active', $b => '0.6|active'], [$st, $r]);
    [$st] = $go($me, 'PATCH', $form([$a => 0.5], ceil($cost * 0.5 * 2) / 2));
    $check('justo dentro del tope: guarda, y la que no viene sale', $st === 200 && $state() === [$a => '0.5|active'], [$st, $state()]);

    $go($me, 'PATCH', $form([$a => 0.3, $b => 0.3, $c => 0.3]));
    DB::table('real_strategy_subscriptions')->where('broker_account_id', $acc)->where('paper_strategy_config_id', $b)->update(['status' => 'paused']);
    $sid = DB::table('real_strategy_subscriptions')->where('broker_account_id', $acc)->where('paper_strategy_config_id', $c)->value('id');
    DB::table('real_trades')->insert(['user_id' => $me->id, 'broker_account_id' => $acc, 'subscription_id' => $sid, 'strategy' => 'T', 'symbol' => 'BTCUSDT', 'interval' => '60', 'side' => 'long', 'entry_price' => 1, 'sl' => 1, 'tp' => 1,
        'be_level' => 1, 'size' => 1, 'entry_time' => now(), 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
    [$st] = $go($me, 'PATCH', $form([$a => 0.3, $b => 0.4]));
    $check('la pausada sigue pausada (cambia su riesgo); la que tiene operación abierta sale al cerrarla', $st === 200 && $state() === [$a => '0.3|active', $b => '0.4|paused', $c => '0.3|paused|sale'], $state());
    [$st, $r] = $go($me, 'PATCH', $form([$a => 0.3, $c => 0.3]));
    $check('volver a agregar la que está saliendo: no, y nada cambia', $st === 422 && str_contains($r['message'], 'está saliendo') && count($state()) === 3 && $state()[$b] === '0.4|paused', [$st, $r]);

    DB::table('paper_strategy_configs')->where('id', $d)->update(['active' => false]);
    [$st, $r] = $go($me, 'PATCH', $form([$a => 0.3, $d => 0.3]));
    $check('una que salió de Paper: no', $st === 422 && str_contains($r['message'], 'ya no está en Paper'), [$st, $r]);
    [$st, $r] = $go($me, 'PATCH', $form([$a => 5.0]));
    $check('riesgo fuera de rango: no, en español', $st === 422 && str_contains(json_encode($r, JSON_UNESCAPED_UNICODE), 'El riesgo por operación va entre 0,05 % – 2 %'), $r);
    [$st, $r] = $go($me, 'PATCH', $form([$a => 0.3], 8.3));
    $check('tope que no va de medio en medio: no', $st === 422 && str_contains(json_encode($r, JSON_UNESCAPED_UNICODE), 'de medio en medio punto'), $r);
    [$st] = $go($me, 'PATCH', $form([$a => 0.3], 8, ['open_trades_unlimited' => '1', 'loss_pause_days' => 5, 'black_enabled' => '1', 'black_auto' => '0', 'black_stop' => -8, 'black_back' => 0]));
    $row = DB::table('broker_accounts')->find($acc);
    $check('más opciones y negro a mano', $st === 200 && ! $row->open_trades_limit_enabled && (int) $row->loss_pause_days === 5 && $row->black_enabled && ! $row->black_auto && (float) $row->black_stop === -8.0 && (float) $row->black_back === 0.0, $row);
    [$st] = $go($me, 'PATCH', $form([]));
    $check('quitar todas: la cuenta queda sin plan (la que tiene operación, saliendo)', $st === 200 && $state() === [$c => '0.3|paused|sale'], $state());

    $check('otro usuario: ni ver ni guardar', $go($other, 'GET')[0] === 403 && $go($other, 'PATCH', $form([$a => 0.3]))[0] === 403);
    DB::table('broker_accounts')->where('id', $acc)->update(['user_id' => $other->id]);
    [$st, $h] = $go($other->fresh(), 'GET');
    $names = $cfg->map(fn ($x) => trim(explode(' — ', $x->display_name)[0]))->unique();
    $check('inversionista: sin nombres de estrategias ni configuración (D-72)', $st === 200 && ! str_contains($h, 'data-cfg') && ! str_contains($h, 'data-f-sid') && ! $names->contains(fn ($n) => str_contains($h, e($n))), $st);
} finally {
    DB::rollBack();
}
echo "\nRESULTADO: " . ($fails ? "{$fails} FALLO(S)" : 'TODO OK') . "\n";
exit($fails ? 1 : 0);
