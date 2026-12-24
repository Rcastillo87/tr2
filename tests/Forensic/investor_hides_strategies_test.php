<?php
/**
 * D-71 (dueño, 25-nov): el perfil inversionista no ve nombres de estrategias.
 * - Vista general (p199, D-126): su propia versión, sin estrategias, SL, TP, R, riesgo ni semáforo.
 * - Trading Real: sin el filtro de estrategia ni la columna «Estrategia» (abiertas y cerradas); el filtro por URL no se
 *   aplica. Admin y consultor: sin cambios.
 * PHP puro. Uso: cd <raíz del proyecto> && php tests/Forensic/investor_hides_strategies_test.php
 */
declare(strict_types=1);

$root = getenv('TR2_TEST_ROOT') ?: getcwd();
$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
$read = fn (string $f) => (string) @file_get_contents("{$root}/{$f}");
$dash = $read('resources/views/dashboard/index.blade.php');
$ctl = $read('app/Http/Controllers/TradingController.php');
$tr = $read('resources/views/trading/index.blade.php');

$ov = $read('app/Services/Overview.php');
$a = (int) strpos($ov, 'private static function investor(');
$inv = substr($ov, $a, strpos($ov, 'private static function consultant(') - $a);
$check('D1: Vista general (p199): al inversionista no se le envía estrategia, tipo de salida, R, riesgo ni semáforo',
    $a > 0 && ! preg_match("/'(strats|strat|reason|reasons|sl|tp|r|risk|open_risk|light|if_all|pairs|attention|cfg)' =>/", $inv)
    && str_contains($inv, 'self::openRow($p, false)'));
$check('D2: su pantalla no nombra estrategias, SL, TP ni R', ! preg_match('/strat|Estrategia|\bSL\b|\bTP\b|sem[aá]foro|arriesgado|\\\'R\\\'/iu', $read('resources/views/dashboard/_investor.blade.php')));
$check('D3: cada perfil carga solo su pantalla', str_contains($dash, "@include('dashboard._' . \$o['role'])") && substr_count($dash, '@include(') === 3);
$check('C1: el controlador ignora el filtro de estrategia del inversionista y avisa a la vista',
    str_contains($ctl, '$hideStrategy = (bool) $request->user()?->isInversionista();')
    && str_contains($ctl, "\$filterStrategy = \$hideStrategy ? 'all' : \$request->query('strategy', 'all');")
    && str_contains($ctl, "'hideStrategy'    => \$hideStrategy,"));
$check('T1: el filtro de estrategia no se muestra al inversionista', (bool) preg_match(
    '/@unless \(\$hideStrategy \?\? false\)\s*<select name="strategy".*?<\/select>\s*@endunless/s', $tr));
$check('T2: la columna «Estrategia» no se muestra al inversionista en las dos tablas (encabezado y celda)',
    substr_count($tr, '@unless ($hideStrategy ?? false)<th class="py-2 px-3 text-left font-normal">Estrategia</th>@endunless') === 2
    // p173 (D-104): la celda lleva el ⚙ de admin (trades._config_button), dentro del mismo @unless
    && substr_count($tr, "@unless (\$hideStrategy ?? false)<td class=\"py-2 px-3\" style=\"color:var(--color-text-primary);\">{{ trim(explode('—', \$trade->strategy)[0]) }} @include('trades._config_button', ['id' => \$trade->id, 'module' => 'real'])</td>@endunless") === 2);
$user = $read('app/Models/User.php');
$check('U1: el rol existe y es el de «inversionista»', str_contains($user, "return \$this->role === 'inversionista';"));

echo $fails === 0 ? "TODO OK\n" : "{$fails} FALLOS\n";
exit($fails === 0 ? 0 : 1);
