<?php
/**
 * p209 (dueño 28-dic, D-136): semáforo negro por cuenta de Real, lado Laravel (el motor decide, aquí se muestra y se ajusta).
 * N1 el estado del motor en palabras: automático, juntando operaciones, sin backtests, sin ciclo reciente; ¿la cuenta está en negro?
 * N2 formulario: apagado por defecto, a mano exige los dos números, vuelve > para, rangos; sin números conserva los de la cuenta
 * N3 «Límites de riesgo»: en negro, estado y motivo; los límites de siempre van antes
 * N4 r_stats del backtest por moneda: se guarda si es creíble; si no, null
 * N5 panel: opcional, qué pasa si se activa, opciones solo si está encendido; Trading muestra ⚫; migración y su reverso
 * Sin base. Uso: cd <raíz del proyecto> && php tests/Forensic/black_light_laravel_test.php · Antes del parche: FALLA todo.
 */
declare(strict_types=1);

require getcwd() . '/vendor/autoload.php';
$app = require getcwd() . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\BrokerAccount;
use App\Services\BlackLight as BL;
use App\Services\RiskLimits;
use App\Services\StrategyConfigSync;
use Illuminate\Support\Facades\Validator;

$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' && ! $ok ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
$read = fn (string $p): string => (string) @file_get_contents(getcwd() . "/{$p}");
if (! class_exists(BL::class)) {
    $check('N0: existe App\Services\BlackLight', false);
    exit(1);
}
$acc = fn (array $x = []) => (new BrokerAccount)->forceFill($x + ['id' => 7, 'black_enabled' => true, 'black_auto' => true, 'black_stop' => -10, 'black_back' => -5]);
$st = ['window' => 34, 'have' => 34, 'ready' => true, 'sum' => -11.25, 'stop' => -8.1, 'back' => 12.7, 'accounts' => ['7' => ['on' => true, 'since' => 'x']]];

// N1
$t = [BL::autoText($st), BL::autoText(null), BL::autoText(['have' => 20, 'stop' => null] + $st), BL::autoText(['stop' => null] + $st)];
$check('N1 automático con sus números, y por qué cuando aún no se sabe', $t[0] === 'para en −8,1 y vuelve en +12,7' && str_contains($t[1], 'próximo ciclo')
    && str_contains($t[2], '20 de 34') && str_contains($t[3], 'backtests'), $t);
$check('N1 cómo va Paper y qué haría la cuenta', BL::nowText($acc(), $st) === ['Paper hoy va en −11,25 en sus últimas 34 operaciones', true]
    && BL::nowText($acc(), ['sum' => null] + $st) === null && BL::nowText($acc(), null) === null);
$check('N1 en negro: encendido y activado por Paper; otra cuenta o apagado, no', BL::isOn($acc(), $st) && ! BL::isOn($acc(['black_enabled' => false]), $st)
    && ! BL::isOn($acc(['id' => 8]), $st) && ! BL::isOn($acc(), null));

// N2
$v = fn (array $d) => Validator::make($d, BL::rules());
$ok = fn (array $d) => ! $v($d)->fails();
$check('N2 automático sin números: vale; a mano sin ellos: no', $ok(['black_auto' => '1', 'black_stop' => null, 'black_back' => null]) && ! $ok(['black_auto' => '0', 'black_stop' => '-8']));
$check('N2 vuelve tiene que ser mayor que para; rangos', $ok(['black_auto' => '0', 'black_stop' => '-10', 'black_back' => '-5']) && ! $ok(['black_auto' => '0', 'black_stop' => '-5', 'black_back' => '-5'])
    && ! $ok(['black_auto' => '0', 'black_stop' => '0', 'black_back' => '5']) && ! $ok(['black_auto' => '0', 'black_stop' => '-101', 'black_back' => '5']) && ! $ok(['black_auto' => '0', 'black_stop' => '-10', 'black_back' => '51']));
$f = BL::fromForm(['black_enabled' => '1', 'black_auto' => '0', 'black_stop' => '-8.5', 'black_back' => '2']);
$check('N2 listo para guardar', $f === ['black_enabled' => true, 'black_auto' => false, 'black_stop' => -8.5, 'black_back' => 2.0], $f);
$check('N2 sin casilla: apagado, y sin números conserva los de la cuenta', BL::fromForm(['black_auto' => '1']) === ['black_enabled' => false, 'black_auto' => true]);
$check('N2 el mensaje dice cómo quedó', BL::savedText($acc(['black_enabled' => false])) === 'negro apagado' && BL::savedText($acc()) === 'negro encendido (automático)'
    && BL::savedText($acc(['black_auto' => false])) === 'negro encendido (para en −10, vuelve en −5)');
$ctl = $read('app/Http/Controllers/RiskPlanController.php');
$check('N2 se guarda con los límites de la cuenta', str_contains($ctl, 'SizeLight::rules() + BlackLight::rules()') && str_contains($ctl, '$light + BlackLight::fromForm($v)')
    && array_diff(['black_enabled', 'black_auto', 'black_stop', 'black_back'], (new BrokerAccount)->getFillable()) === []);

// N3
$a = ['max_loss' => 5.0, 'max_open' => 3, 'month_at' => '2026-12-01', 'month_balance' => 1000.0, 'loss_enabled' => true, 'open_enabled' => true, 'pause_days' => null,
    'paused_until' => null, 'paused_until_text' => null, 'period_start' => null, 'period_start_text' => null, 'period_balance' => null];
$ev = fn (float $pnl, int $open, ?string $b) => RiskLimits::evaluate($a, $pnl, $open, '2026-12-01', 0, 100, true, '1 de enero', null, $b);
$r = $ev(-10, 1, 'Paper hoy va en −11');
$check('N3 en negro: estado, y el motivo dice que lo abierto sigue', $r['state'] === 'black' && str_contains($r['note'], 'Paper hoy va en −11.') && str_contains($r['note'], 'las abiertas siguen'), $r);
$check('N3 la pérdida máxima y los abiertos van antes; sin negro, normal', $ev(-60, 1, 'x')['state'] === 'blocked' && $ev(0, 3, 'x')['state'] === 'full' && $ev(0, 1, null)['state'] === 'ok');

// N4
$s = ['n' => 113, 'avg' => 0.61, 'sd' => 2.9, 'flat' => 1.7];
$rs = fn ($x) => StrategyConfigSync::rStats(['r_stats' => ['BTCUSDT' => $x]], 'BTCUSDT');
$check('N4 creíble: se guarda igual', $rs(['n' => '113'] + $s) === $s, $rs($s));
$check('N4 falta un dato, otra moneda, o un número imposible: null', $rs(array_diff_key($s, ['sd' => 1])) === null && StrategyConfigSync::rStats(['r_stats' => ['X' => $s]], 'BTCUSDT') === null
    && $rs(['avg' => 900] + $s) === null && $rs(['sd' => -1] + $s) === null && $rs(['n' => 0] + $s) === null && StrategyConfigSync::rStats([], 'BTCUSDT') === null);
$bt = $read('app/Http/Controllers/BacktestingController.php');
$check('N4 el backtest lo guarda y la configuración lo recibe', str_contains($bt, "'r_stats' => array_filter(\$rStats)") && str_contains($read('app/Services/StrategyConfigSync.php'), "'r_stats' => self::rStats(")
    && in_array('r_stats', (new App\Models\PaperStrategyConfig)->getFillable(), true));

// N5
$html = fn (array $x, ?array $b) => view('partials._black_light_fields', ['account' => $acc($x), 'black' => $b, 'inputStyle' => ''])->render();
$off = $html(['black_enabled' => false], $st);
$on = $html([], $st);
$check('N5 opcional y explica qué pasa', str_contains($off, 'Opcional') && str_contains($off, '¿Qué pasa si lo activas?') && str_contains($off, 'Lo malo:') && str_contains($off, 'No se cierra nada de golpe'));
$check('N5 apagado: sin marcar, opciones ocultas, y dice qué haría', preg_match('/name="black_enabled" value="1"\s+onchange/', $off) === 1 && preg_match('/class="black-opts"\s+hidden/', $off) === 1 && str_contains($off, 'no abriría'));
$check('N5 encendido: marcado, opciones a la vista, y dice que no abre', preg_match('/name="black_enabled" value="1"\s+checked/', $on) === 1 && preg_match('/class="black-opts"\s+hidden/', $on) === 0 && str_contains($on, '>no abre<'));
$check('N5 sin estado del motor no se rompe', str_contains($html([], null), 'próximo ciclo del motor'));
$chip = view('trading.partials._size_light_now', ['sizeLights' => [['light' => ['level' => 'up', 'mult' => 1.5, 'total' => 3.0, 'n' => 5, 'have' => 25], 'cfg' => App\Support\SizeLight::DEFAULTS, 'label' => 'X', 'black' => 'Paper hoy va en −11']]])->render();
$check('N5 en Trading: ⚫ en vez del color del tamaño', str_contains($chip, '⚫ Semáforo negro · no abre') && ! str_contains($chip, '×1,5'));
$up = $read('database/sql-migrations/2026_12_28_01_black_light.up.sql');
$down = $read('database/sql-migrations/2026_12_28_01_black_light.down.sql');
$check('N5 migración: apagado por defecto y reversible', str_contains($up, 'black_enabled boolean NOT NULL DEFAULT false') && substr_count($up, 'ADD COLUMN IF NOT EXISTS') === 5 && substr_count($down, 'DROP COLUMN IF EXISTS') === 5);

echo "\nRESULTADO: " . ($fails ? "{$fails} FALLO(S)" : 'TODO OK') . "\n";
exit($fails ? 1 : 0);
