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
$base = ['total_return_pct' => 10.0, 'win_rate' => 40.0, 'consist_pct' => 50.0, 'max_drawdown_pct' => 20.0, 'profit_factor' => 1.2, 'total_trades' => 40];
$lab = fn (array $chg, array $row = []) => L::for(array_merge($base, $chg), $row);

$check('E0: etiquetas y orden de la pantalla (sin «Muestra suficiente» ni «Equilibrada»)', array_keys(L::LABELS) === ['gain', 'wr', 'cons', 'dd', 'pf', 'robust']);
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
$check('S2: resultados: etiquetas y alerta de la MISMA summary que la fila muestra', str_contains($ctl, '$summary = $this->service->summarize($row, $this->service->symbolsFor($run, $row, $mode));')
    && str_contains($ctl, "'labels'     => SearchLabels::for(\$summary, \$row),") && str_contains($ctl, "'loss_alert' => SearchLabels::lossAlert(\$summary),")
    && str_contains($ctl, '+ $summary,'));
preg_match('/private function labelCounts\(.*?\n    \}\n/s', $ctl, $m);
$lc = $m[0] ?? '';
$check('S3: historial: cuenta solo lo que se puede crear y las de «mismo resultado» una vez', $lc !== ''
    && str_contains($lc, '! $this->service->creatable($h, $row)') && str_contains($lc, 'SearchResultSummary::sameResultKey($row, $sum)')
    && str_contains($lc, "symbolsFor(\$h, \$row, 'survivors')") && str_contains($lc, "\$out['loss'] = (\$out['loss'] ?? 0) + 1;")
    && str_contains($ctl, '$labelled[$h->id] = $this->labelCounts($h, $rows);'));

$v = (string) file_get_contents("{$root}/resources/views/param-search/show.blade.php");
$check('V1: historial: «Destacadas» (iconos y cantidades) en vez de «Enfoque»', str_contains($v, '<th>Fecha</th><th>Destacadas</th>')
    && ! str_contains($v, '<th>Enfoque</th>') && str_contains($v, "@foreach(\$labelDefs as \$lk => [\$icon, \$lname])") && str_contains($v, "⚠️ {{ \$lab['loss'] }}"));
$check('V2: filtros combinables: etiquetas = cumple TODAS, alerta y moneda', str_contains($v, "const passes = r => [...labOn].every(k => (r.labels || []).includes(k)) && (!onlyLoss || r.loss_alert)")
    && str_contains($v, "&& (!coinF || (r.survivors || []).includes(coinF));") && str_contains($v, 'Etiquetas (cumple todas):'));
$check('V3: la tabla y las tarjetas muestran lo filtrado, con sus etiquetas y la alerta', str_contains($v, "const shown = list.filter(passes);")
    && str_contains($v, "\$('sbRows3').innerHTML = shown.map(r => {") && str_contains($v, "\$('sbCards3').innerHTML = shown.map(r => {")
    && substr_count($v, '${labChips(r)}') === 2 && str_contains($v, 'meses seguidos perdiendo'));
$check('V4: «Mostrando X de Y» y aviso si los filtros no dejan nada', str_contains($v, 'Mostrando ${shown.length} de ${list.length}')
    && str_contains($v, 'Ninguna configuración cumple los filtros elegidos.'));
$check('V5: en «por moneda» las pestañas ya filtran la moneda (sin selector repetido)', str_contains($v, "\${symMode ? '' : `<label>Moneda <select id=\"sbCoinF\""));
$check('V6: los nombres llegan escapados', str_contains($v, '${LABELS[k][0]} ${SB.esc(LABELS[k][1])}') && str_contains($v, '`${ic} ${SB.esc(nm)}`'));

echo $fails === 0 ? "RESULTADO: TODO OK\n" : "RESULTADO: {$fails} FALLO(S)\n";
exit($fails === 0 ? 0 : 1);
