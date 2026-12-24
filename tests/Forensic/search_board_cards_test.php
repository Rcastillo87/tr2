<?php
/**
 * p159 (dueño 18-dic): «Resultados de búsqueda» con las tarjetas del Historial de backtests, sin quitar funciones, y con
 * las dos estadísticas que le faltaban: Win rate (antes solo como texto chico bajo «Trades») y Sharpe (no se mostraba).
 *
 * K1 la pantalla usa el parcial de tarjetas y ya no tiene tabla ni tarjetas de celular aparte
 * K2 cada configuración es una tarjeta de dos líneas (números arriba, configuración y etiquetas abajo) con su bandera
 * K3 «Métricas» con consistencia, PF, DD, Trades, Win rate y Sharpe; cabecera de las 6 columnas
 * K4 los datos ya vienen del servidor: summarize() da win_rate, sharpe_ratio y avg_monthly_pnl; displayRows los entrega
 * K5 se conservan las funciones: elegir, crear, borrar, seleccionar las del filtro, detalle por moneda, ↻ Rebuscar,
 *    estado en el historial, etiquetas y alerta, «mismo resultado», paginación, búsquedas en curso
 * K6 un solo lugar para el diseño: el Historial y la búsqueda incluyen param-search._cards y no lo copian
 * K7 tarjeta elegida marcada sin perder la bandera de color
 * Uso: php tests/Forensic/search_board_cards_test.php (desde la raíz)
 */
$root = dirname(__DIR__, 2);
$read = fn (string $p) => (string) @file_get_contents("{$root}/{$p}");
$fails = 0;
$check = function (string $name, bool $ok) use (&$fails) {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $name . "\n";
    if (! $ok) { $fails++; }
};

$v = $read('resources/views/param-search/board.blade.php');
$h = $read('resources/views/backtesting/history.blade.php');
$c = $read('resources/views/param-search/_cards.blade.php');
$svc = $read('app/Services/ParamSearchService.php');

$check('K1: tarjetas del parcial; sin tabla ni tarjetas de celular aparte', str_contains($v, "@include('param-search._cards')")
    && ! str_contains($v, '<table') && ! str_contains($v, 'sbBoardTable') && ! str_contains($v, 'sbBoardCards') && ! str_contains($v, 'sb-rc')
    && str_contains($v, '<div id="sbBoardList" style="display:none">') && str_contains($v, "\$('sbBoardList').style.display = list.length ? '' : 'none';"));

$check('K2: una tarjeta de dos líneas por configuración, con su bandera', str_contains($v, '<div class="hb-row ${r.age || \'fresh\'}${on ? \' sel\' : \'\'}">')
    && str_contains($v, '<div class="hb-grid">') && str_contains($v, '<div class="hb-bot">${SB.cfgTags(r.cfg)}${SB.metaTags(r)}${dupNote(r)}<span style="flex:1"></span>${scoreChip(r)}${focChips(r)}${labChips(r)}</div>'));   // p185 (D-114): «Encontrada por»

$kvStart = strpos($v, '<div class="hb-kv">');
$kv = $kvStart === false ? '' : substr($v, $kvStart, (int) strpos($v, '</div>', $kvStart) - $kvStart);
$check('K3: «Métricas» con Win rate y Sharpe (las dos que faltaban) además de consistencia, PF, DD y Trades',
    str_contains($kv, '<span>Win rate</span><span>${SB.num(m.win_rate, 0)}%</span>') && str_contains($kv, '<span>Sharpe</span><span>${SB.num(m.sharpe_ratio)}</span>')
    && str_contains($kv, '<span>Consistencia</span>') && str_contains($kv, '<span>PF</span>') && str_contains($kv, '>DD máx</span>') && str_contains($kv, '<span>Trades</span>')
    && str_contains($v, '<span>Configuración</span><span>Retorno ↓</span><span>Métricas</span><span>Tramos</span><span>Búsqueda</span><span style="text-align:right">Historial</span>')
    && str_contains($v, '${SB.pct(m.avg_monthly_pnl, 2)} / mes'));

$check('K4: los datos vienen del servidor (win_rate, sharpe_ratio y avg_monthly_pnl en summarize; displayRows entrega el resumen)',
    str_contains($svc, "'win_rate'         => \$trades ? round(\$wins / \$trades * 100, 2) : 0.0,")
    && str_contains($svc, "'sharpe_ratio'     => \$n ? round(array_sum(\$sharpes) / \$n, 2) : 0.0,")
    && str_contains($svc, "'avg_monthly_pnl'") && str_contains($svc, "'summary'    => \$summary,"));

$keep = [
    'elegir' => 'class="sb-chk" data-k="${k}"', 'crear' => 'window.sbBoardCreate = async function', 'borrar' => 'window.sbBoardDelete = async function',
    'del filtro' => 'window.sbBoardSelectAll = function', 'detalle' => '${coinsCell(r)}', 'rebuscar' => '${createdBadge(r)}${rerunBtn(r)}',
    'tramos' => '<div>${segs(r)}</div>', 'búsqueda' => '<div style="font-size:11px">${runCell(r)}</div>', 'estrellas' => '${stars(m)}',
    'paginación' => "\$('sbBoardPager').innerHTML", 'en curso' => '<div id="sbActive" class="mb-3"></div>', 'barra' => 'id="sbBoardFoot"',
    'filtros' => "\$('fStrategy').onchange", 'etiquetas' => 'const passes = r =>',
];
$missing = array_keys(array_filter($keep, fn ($s) => ! str_contains($v, $s)));
$check('K5: se conservan todas las funciones' . ($missing ? ' (faltan: ' . implode(', ', $missing) . ')' : ''), $missing === []);

$check('K6: un solo lugar para el diseño de tarjetas (Historial y búsqueda incluyen el parcial, ninguno lo copia)',
    str_contains($h, "@include('param-search._cards')") && str_contains($c, '.hb-row {') && str_contains($c, '.hb-grid {') && str_contains($c, '.hb-bot {')
    && ! str_contains($h, '.hb-row {') && ! str_contains($v, '.hb-row {') && ! str_contains($h, '.hb-grid {') && ! str_contains($v, '.hb-grid {'));

$check('K7: tarjeta elegida marcada sin tapar la bandera de la izquierda', str_contains($c, '.hb-row.sel { border-top-color: #8B5CF6; border-right-color: #8B5CF6; border-bottom-color: #8B5CF6;')
    && ! preg_match('/\.hb-row\.sel[^{]*\{[^}]*border-left/', $c) && str_contains($c, '.hb-pick {'));

echo $fails === 0 ? "\nRESULTADO: TODO OK\n" : "\nRESULTADO: {$fails} FALLO(S)\n";
exit($fails ? 1 : 0);
