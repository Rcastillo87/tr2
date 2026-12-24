<?php
/**
 * D-80 (p139, dueño 04-dic): etiquetas de los resultados de búsqueda, alerta de pérdidas prolongadas y filtros.
 * E etiquetas (SearchLabels, PHP puro): umbrales fijos en sus bordes, varias a la vez, robustez = prueba final + zona.
 * L alerta: racha de 3 o más meses SEGUIDOS en negativo (un mes en 0 la corta), independiente de las etiquetas.
 * S servidor (lee el código): summarize() da la racha en orden de mes; resultados con etiquetas y alerta de la MISMA
 *   summary; historial cuenta etiquetas con lo que muestra la pantalla (se pueden crear, «mismo resultado» una vez).
 * V pantalla: filtros (moneda, etiquetas = cumple todas, alerta) combinables; chips en filas y tarjetas; historial con
 *   «Destacadas» en vez de «Enfoque». La lógica de los filtros se probó en node aparte (6 combinaciones).
 * Uso: cd <raíz del proyecto> && php tests/Forensic/search_labels_test.php
 */
declare(strict_types=1);

$root = getcwd();
require_once "{$root}/app/Support/SearchLabels.php";
use App\Support\SearchLabels as L;

$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
$base = ['total_return_pct' => 10.0, 'win_rate' => 40.0, 'consist_pct' => 50.0, 'max_drawdown_pct' => 20.0, 'profit_factor' => 1.2, 'total_trades' => 100];   // p158: 100 operaciones para que el Edge (retorno ÷ operaciones) no llegue a «alto» en estos casos
$lab = fn (array $chg, array $row = []) => L::for(array_merge($base, $chg), $row);

$check('E0: etiquetas y orden de la pantalla (sin «Muestra suficiente» ni «Equilibrada»)', array_keys(L::LABELS) === ['gain', 'wr', 'cons', 'dd', 'pf', 'robust', 'edge']);   // p158 (D-94): + Edge alto
$check('E1: una configuración normal no tiene etiquetas', $lab([]) === []);
$check('E2: Ganancia alta solo por encima de 30 % (30 no; 30,01 sí)', $lab(['total_return_pct' => 30.0]) === [] && $lab(['total_return_pct' => 30.01]) === ['gain']);
$check('E3: Win Rate alto desde 55 % (54,99 no; 55 sí)', $lab(['win_rate' => 54.99]) === [] && $lab(['win_rate' => 55.0]) === ['wr']);
$check('E4: Consistencia alta solo por encima de 70 % (70 no; 70,1 sí)', $lab(['consist_pct' => 70.0]) === [] && $lab(['consist_pct' => 70.1]) === ['cons']);
$check('E5: Drawdown bajo hasta 10 % (10 sí; 10,01 no; sin operaciones no)', $lab(['max_drawdown_pct' => 10.0]) === ['dd']
    && $lab(['max_drawdown_pct' => 10.01]) === [] && $lab(['max_drawdown_pct' => 0.0, 'total_trades' => 0]) === []);
$check('E6: Profit Factor alto desde 1,5 (1,49 no; 1,5 sí)', $lab(['profit_factor' => 1.49]) === [] && $lab(['profit_factor' => 1.5]) === ['pf']);
$rob = ['test' => ['ret' => 2.5], 'meta' => ['zona' => ['vecinos' => 3, 'ganan' => 3]]];
$check('E7: Robustez = gana en la prueba final Y todos sus vecinos de zona ganan', $lab([], $rob) === ['robust']
    && $lab([], array_replace_recursive($rob, ['test' => ['ret' => 0.0]])) === []
    && $lab([], array_replace_recursive($rob, ['meta' => ['zona' => ['ganan' => 2]]])) === []
    && $lab([], ['test' => ['ret' => 2.5]]) === [] && $lab([], array_replace_recursive($rob, ['meta' => ['zona' => ['vecinos' => 0, 'ganan' => 0]]])) === []);
$all = $lab(['total_return_pct' => 45, 'win_rate' => 60, 'consist_pct' => 75, 'max_drawdown_pct' => 6, 'profit_factor' => 2.1], $rob);
$check('E8: varias a la vez (no excluyentes), en el orden de la pantalla', $all === ['gain', 'wr', 'cons', 'dd', 'pf', 'robust'], $all);

$check('L1: racha más larga de meses seguidos en negativo', L::lossStreak([1, -1, -2, -3, 2, -1, -1]) === 3 && L::lossStreak([]) === 0
    && L::lossStreak([2, 3]) === 0);
$check('L2: un mes en 0 (sin operaciones) corta la racha', L::lossStreak([-1, -2, 0, -1, -2]) === 2);
$check('L3: alerta con 3 o más (2 no; 3 sí) — «más de 2 meses»', ! L::lossAlert(['loss_streak' => 2]) && L::lossAlert(['loss_streak' => 3]) && L::LOSS_STREAK_MONTHS === 3);
$check('L4: alerta independiente: una configuración puede tener etiquetas y alerta a la vez',
    L::lossAlert(['loss_streak' => 4] + $base) && L::for(['total_return_pct' => 50] + $base + ['loss_streak' => 4], []) === ['gain']);

$svc = (string) file_get_contents("{$root}/app/Services/ParamSearchService.php");
$ctl = (string) file_get_contents("{$root}/app/Http/Controllers/ParamSearchController.php");
$check('S1: summarize() ordena los meses y da la racha de la suma de las monedas', str_contains($svc, "ksort(\$monthly);")
    && strpos($svc, 'ksort($monthly);') < strpos($svc, "'loss_streak'      => SearchLabels::lossStreak(\$monthly),"));
$check('S2: resultados: etiquetas y alerta de la MISMA summary que la fila muestra (p145: en ParamSearchService::displayRows)',
    str_contains($svc, '$summary = $this->summarize($row, self::rowSymbols($row));')
    && str_contains($svc, "'labels'     => SearchLabels::for(\$summary, \$row),") && str_contains($svc, "'loss_alert' => SearchLabels::lossAlert(\$summary),")
    && str_contains($svc, "'summary'    => \$summary,"));
$check('S3: p145 (D-86): la tabla de búsquedas con «Destacadas» se reemplazó por «Resultados de búsqueda»',
    ! str_contains($ctl, 'labelCounts') && ! is_file("{$root}/resources/views/param-search/show.blade.php"));

$v = (string) file_get_contents("{$root}/resources/views/param-search/board.blade.php");
// p187 (D-116): las etiquetas ya no filtran, ordenan (ver label_sort_test); solo el enfoque filtra en el cliente
$check('V2: filtros: el enfoque filtra; las etiquetas ordenan (moneda, estrategia y temporalidad van en la dirección)',
    str_contains($v, "const passes = r => !focOn || (r.focuses || []).includes(focOn);")
    && str_contains($v, 'Ordenar por puntaje (el primero que marques pesa un poco más):'));
$check('V3: las tarjetas muestran lo filtrado, con sus etiquetas y la alerta (p159: una sola vista)', str_contains($v, "const shown = rows.filter(passes);")
    && str_contains($v, "\$('sbBoardRows').innerHTML = list.map(r => {") && ! str_contains($v, 'sbBoardCards')
    && substr_count($v, '${labChips(r)}') === 1 && str_contains($v, 'meses seguidos perdiendo'));
$check('V4: «Mostrando X de Y» y aviso si los filtros no dejan nada', str_contains($v, 'Mostrando ${shown.length} de ${rows.length}')
    && str_contains($v, 'Ninguna configuración cumple los filtros elegidos.'));   // p187 (D-116)
$check('V6: los nombres llegan escapados', str_contains($v, '${LABELS[k][0]} ${SB.esc(LABELS[k][1])}') && str_contains($v, 'SB.esc(SB.sortButton(k, [...labOn], SORTS))'));   // p188: botones de orden, sin umbral

echo $fails === 0 ? "RESULTADO: TODO OK\n" : "RESULTADO: {$fails} FALLO(S)\n";
exit($fails === 0 ? 0 : 1);
