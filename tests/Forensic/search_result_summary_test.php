<?php
/**
 * p130 (30-nov): historial de la búsqueda y avisos.
 * A. SearchResultSummary (puro): «Resultado» por moneda contando solo lo que se muestra (+5 %), motivo cuando no hay
 *    nada (mínimo de 30 operaciones en diario, validación, primeros meses, monedas), parámetros de la estrategia
 *    cambiados desde la búsqueda.
 * B. DailySessionHint (puro): VWAP (agrupa por fecha) no opera en diario.
 * C. Cableado (estático): la búsqueda guarda sus parámetros (Python + migración + modelo), el backtest creado desde ella
 *    los usa (BacktestFromSearch + job), el historial y los resultados muestran conteo, motivo y aviso, el formulario y
 *    el resultado del backtest avisan.
 * PHP puro, sin Laravel. Uso: cd <raíz del proyecto> && php tests/Forensic/search_result_summary_test.php
 */
declare(strict_types=1);

$root = getcwd();
$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
require "{$root}/app/Support/SearchResultSummary.php";
require "{$root}/app/Support/DailySessionHint.php";
require "{$root}/app/Services/BacktestPayload.php";
use App\Support\DailySessionHint as H;
use App\Support\SearchResultSummary as S;

// ── A. conteo por moneda ──
$rows = [['id' => 1, 'symbol' => 'BTCUSDT', 'ret' => 9], ['id' => 2, 'symbol' => 'DOGEUSDT', 'ret' => 7],
         ['id' => 3, 'symbol' => 'DOGEUSDT', 'ret' => 3], ['id' => 4, 'symbol' => 'DOGEUSDT', 'ret' => 12],
         ['id' => 5, 'symbol' => 'BTCUSDT', 'ret' => 6], ['id' => 6, 'symbol' => 'DOGEUSDT', 'ret' => 8]];
$shown = fn (array $r) => $r['ret'] >= 5;
$c = S::countsBySymbol($rows, $shown);
$check('A1: solo lo que se muestra (+5 %), por moneda y de más a menos: DOGE 3 · BTC 2', $c === ['DOGE' => 3, 'BTC' => 2], $c);
$c = S::countsBySymbol([['survivors' => ['ETHUSDT', 'SOLUSDT'], 'ret' => 9], ['survivors' => ['ETHUSDT'], 'ret' => 9]], $shown);
$check('A2: por temporalidad cuenta las monedas que quedan (ETH 2 · SOL 1)', $c === ['ETH' => 2, 'SOL' => 1], $c);
$check('A3: sin nada que mostrar: vacío', S::countsBySymbol($rows, fn () => false) === []);
// p136 (dueño 02-dic, búsqueda #230: historial «DOGE 65 · ENA 7 · 1000PEPE 6», pestañas 27 · 6 · 3): las de «mismo
// resultado» se cuentan una vez, como las junta la pantalla
$sum = fn (float $ret, int $n) => ['total_return_pct' => $ret, 'total_trades' => $n, 'consist_pct' => 42.0, 'profit_factor' => 1.48, 'max_drawdown_pct' => 5.5];
$pepe = [['id' => 'a', 'symbol' => '1000PEPEUSDT', 'interval' => 'D', 'survivors' => ['1000PEPEUSDT'], 's' => $sum(14.1, 47)],
         ['id' => 'b', 'symbol' => '1000PEPEUSDT', 'interval' => 'D', 'survivors' => ['1000PEPEUSDT'], 's' => $sum(14.1, 47)],
         ['id' => 'c', 'symbol' => '1000PEPEUSDT', 'interval' => 'D', 'survivors' => ['1000PEPEUSDT'], 's' => $sum(10.6, 47)],
         ['id' => 'd', 'symbol' => '1000PEPEUSDT', 'interval' => '240', 'survivors' => ['1000PEPEUSDT'], 's' => $sum(10.6, 47)],
         ['id' => 'e', 'symbol' => 'ENAUSDT', 'interval' => 'D', 'survivors' => ['ENAUSDT'], 's' => $sum(14.1, 47)]];
$key = fn (array $r) => S::sameResultKey($r, $r['s']);
$c = S::countsBySymbol($pepe, fn () => true, $key);
$check('A4: «mismo resultado» cuenta una vez (misma temporalidad y métricas); otra temporalidad u otra moneda cuentan aparte',
       $c === ['1000PEPE' => 3, 'ENA' => 1], $c);
$check('A5: sin clave, cuenta todas (como antes)', S::countsBySymbol($pepe, fn () => true) === ['1000PEPE' => 4, 'ENA' => 1]);
$k = fn (array $chg) => S::sameResultKey(['interval' => 'D', 'survivors' => ['X']], array_merge($sum(1, 2), $chg));
$check('A6: la clave cambia con cada métrica que usa la pantalla (retorno, operaciones, consistencia, PF, caída)',
       count(array_unique([$k([]), $k(['total_return_pct' => 1.01]), $k(['total_trades' => 3]), $k(['consist_pct' => 43.0]),
                           $k(['profit_factor' => 1.49]), $k(['max_drawdown_pct' => 5.6])])) === 6
       && S::sameResultKey(['interval' => 'D', 'survivors' => ['X']], $sum(1, 2)) !== S::sameResultKey(['interval' => 'D', 'survivors' => ['Y']], $sum(1, 2)));

// ── A. motivo sin resultados ──
$few = ['near' => ['BTCUSDT' => [['why' => 'solo 5 operaciones (< 30)', 'n' => 5], ['why' => 'solo 9 operaciones (< 30)', 'n' => 9]],
                   'DOGEUSDT' => [['why' => 'solo 7 operaciones (< 30)', 'n' => 7], ['why' => 'pierde en los primeros meses (-2.0%)', 'n' => 40]]]];
$r = S::emptyReason($few, 0, 0);
$check('A4: mayoría con pocas operaciones: lo dice con la media (7) y el mínimo de 30', is_string($r)
       && str_contains($r, '30 operaciones') && str_contains($r, 'media 7'), $r);
$check('A5: con algo que mostrar: sin motivo', S::emptyReason($few, 3, 2) === null);
$check('A6: ganaron en los dos tramos pero ninguna con +5 %: lo dice', str_contains((string) S::emptyReason($few, 4, 0), '4 ganan en los dos tramos'));
$val = ['near' => ['X' => [['why' => 'gana al principio (+3.0%) pero pierde en la validación (-1.0%)', 'n' => 40],
                           ['why' => 'gana al principio (+2.0%) pero pierde en la validación (-4.0%)', 'n' => 50],
                           ['why' => 'pierde en los primeros meses (-1.0%)', 'n' => 60]]]];
$check('A7: mayoría pierde en la validación', str_contains((string) S::emptyReason($val, 0, 0), 'validación'), S::emptyReason($val, 0, 0));
$lose = ['near' => ['X' => [['why' => 'pierde en los primeros meses (-1.0%)', 'n' => 40]]]];
$check('A8: pierde en los primeros meses', str_contains((string) S::emptyReason($lose, 0, 0), 'primeros meses'));
$iv = ['near' => [['why' => 'gana en 2 de 5 monedas (necesita 4)', 'n' => 80]]];
$check('A9: por temporalidad (lista): la que más se acercó, con su motivo', S::emptyReason($iv, 0, 0) === 'La que más se acercó: gana en 2 de 5 monedas (necesita 4)', S::emptyReason($iv, 0, 0));

// ── A. parámetros cambiados ──
$check('A10: búsqueda anterior a p130 (sin parámetros): nada', S::changedParams(null, ['slow_period' => 21]) === []);
$check('A11: 21 y "21" y 21.0 son iguales', S::changedParams(['slow_period' => 21, 'x' => 1.0], ['slow_period' => '21', 'x' => 1]) === []);
$ch = S::changedParams(['slow_period' => 22.2, 'fast' => 9, 'strategy_code' => 'a'], ['slow_period' => 21, 'fast' => 9, 'strategy_code' => 'b', 'new' => true]);
$check('A12: lista lo cambiado, incluso claves nuevas; ignora el código', $ch === ['new — → sí', 'slow_period 22.2 → 21'], $ch);
$many = S::changedParams(['a' => 1, 'b' => 1, 'c' => 1, 'd' => 1, 'e' => 1], ['a' => 2, 'b' => 2, 'c' => 2, 'd' => 2, 'e' => 2]);
$check('A13: más de 3: los 3 primeros y «y N más»', count($many) === 4 && $many[3] === 'y 2 más', $many);

// ── B. VWAP en diario ──
$vwap = "df['date'] = df['time'].dt.date\n        df['vwap_std_dev'] = df.groupby('date')['typical'].transform(lambda s: s.expanding().std())";
$check('B1: VWAP (agrupa por fecha) en diario: avisa', H::applies($vwap, 'D'));
$check('B2: en 4h no avisa; sin agrupar por fecha no avisa', ! H::applies($vwap, '240') && ! H::applies("df['ema'] = 1", 'D'));
$check('B3: también con comillas dobles y espacios', H::applies('x.groupby( "date" )', 'D'));

// ── C. cableado ──
$read = fn (string $p) => (string) file_get_contents("{$root}/{$p}");
$code = fn (string $p) => implode("\n", array_filter(explode("\n", $read($p)), fn ($l) => ! preg_match('~^\s*(//|#|\*|/\*)~', $l)));
$py = $code('python-engine/cli/param_search.py');
$check('C1: la búsqueda guarda sus parámetros al empezar (Python)', str_contains($py, 'strategy_config = $6::jsonb')
       && str_contains($py, 'json.dumps(scfg or {}'));
$check('C2: migración idempotente (columna NULL) con bajada', str_contains($read('database/sql-migrations/2026_11_30_02_search_strategy_config.up.sql'), 'ADD COLUMN IF NOT EXISTS strategy_config jsonb NULL')
       && str_contains($read('database/sql-migrations/2026_11_30_02_search_strategy_config.down.sql'), 'DROP COLUMN IF EXISTS strategy_config'));
$check('C3: modelo: strategy_config como arreglo', str_contains($code('app/Models/ParamSearchRun.php'), "'strategy_config'    => 'array'"));
require "{$root}/app/Services/BacktestFromSearch.php";
$cfg = ['sl_pct' => 1, 'tp_pct' => 2, 'be_pct' => 99, 'max_duration' => 0, 'trailing_mode' => null, 'trailing_distance_pct' => 1,
        'trailing_activation_buffer_pct' => 0, 'trailing_atr_mult' => 2, 'regime_adx_trending' => 25, 'regime_adx_ranging' => 20,
        'volume_filter_period' => 20, 'volume_filter_mult' => 1.2];
$f1 = \App\Services\BacktestFromSearch::formFields($cfg, 1, '60', ['BTCUSDT'], 24, ['slow_period' => 22.2]);
$f0 = \App\Services\BacktestFromSearch::formFields($cfg, 1, '60', ['BTCUSDT'], 24);
$check('C4: el backtest creado lleva los parámetros de la búsqueda como el cuadro del formulario; sin ellos, como antes',
       json_decode($f1['strategy_config_override'] ?? 'null', true) === ['slow_period' => 22.2] && ! isset($f0['strategy_config_override']), $f1['strategy_config_override'] ?? null);
$check('C5: el job pasa los parámetros de la búsqueda', str_contains($code('app/Jobs/CreateBacktestsFromSearchJob.php'), '$origin, $run->strategy_config)'));
$ctl = $code('app/Http/Controllers/ParamSearchController.php');
$check('C6: el historial cuenta lo que se muestra (se puede crear, «mismo resultado» una vez; p136) y calcula motivo y cambios',
       str_contains($ctl, 'SearchResultSummary::countsBySymbol($rows, fn (array $row) => $this->service->creatable($h, $row),')
       && str_contains($ctl, "fn (array \$row) => SearchResultSummary::sameResultKey(\$row, \$this->service->summarize(\$row, \$this->service->symbolsFor(\$h, \$row, 'survivors'))))")
       && str_contains($ctl, "SearchResultSummary::emptyReason((array) (\$h->results ?? []), (int) (\$h->results['passed_both'] ?? count(\$rows)),")
       && str_contains($ctl, 'SearchResultSummary::changedParams(')
       && str_contains($ctl, "'found'   => \$found") && str_contains($ctl, "'changed' => \$changed"));
$view = $read('resources/views/param-search/show.blade.php');
$check('C9: la clave del historial usa los mismos campos que dedupe() de la pantalla (si cambia uno, cambiar el otro)',
       str_contains($view, "const key = [r.interval, m.total_return_pct, m.total_trades, m.consist_pct, m.profit_factor, m.max_drawdown_pct, (r.survivors || []).join()].join('|');")
       && str_contains($view, 'rows = dedupe(data.rows.filter(r => r.creatable));')
       && str_contains($code('app/Support/SearchResultSummary.php'), "\$summary['consist_pct'] ?? null, \$summary['profit_factor'] ?? null, \$summary['max_drawdown_pct'] ?? null"));
$check('C7: «Resultado» muestra monedas, «Ninguna con +5 %» con motivo, y ya no el conteo de la búsqueda',
       str_contains($view, '@foreach($fnd as $coin => $cnt)') && str_contains($view, 'Ninguna con +5 %') && str_contains($view, '$reasons[$h->id]')
       && ! str_contains($view, "{{ (int) \$h->validated }} {{ \$v3 ? 'ganan en los dos tramos'"));
$check('C8: aviso de parámetros cambiados en el historial y en los resultados', substr_count($view, '$changed[') >= 3
       && str_contains($view, 'Los backtests que crees desde aquí usan los de la búsqueda'));
$run = $read('resources/views/backtesting/run.blade.php');
$check('C9: el formulario avisa en diario con VWAP', str_contains($run, 'id="daily_session_hint"') && str_contains($run, 'onchange="toggleDailyHint()"')
       && str_contains($run, "iv.value === 'D'"));
$res = $read('resources/views/backtesting/partials/results.blade.php');
$check('C10: resultado con 0 operaciones: lo dice y explica el diario', str_contains($res, "(int) (\$aggGlobal['total_trades'] ?? 0) === 0")
       && str_contains($res, 'DailySessionHint::applies('));

echo $fails === 0 ? "RESULTADO: TODO OK\n" : "RESULTADO: {$fails} FALLA(N)\n";
exit($fails ? 1 : 0);
