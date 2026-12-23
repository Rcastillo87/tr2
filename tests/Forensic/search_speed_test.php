<?php
/**
 * p148 (dueño 05-dic): «Resultados de búsqueda» tardaba ~60 s y el aviso al ejecutar ~70 s; y no se veía el avance.
 * R rapidez (sin base, con un modelo simulado que cuenta cada lectura de results, como el cast de Eloquent que decodifica
 *   el JSON entero en cada acceso): displayRows decodifica UNA vez por búsqueda y da lo mismo que fila por fila.
 * A aviso al ejecutar: primero solo columnas livianas; el JSON solo de las búsquedas que probaron esas temporalidades
 *   y monedas.
 * P panel de avance: endpoint liviano cada 4 s (sin filas), barra, backtests, tiempo, faltante, etapas, turno, cancelar
 *   y aviso al terminar; la tabla solo se recarga cuando una termina. La ventana dice qué está haciendo.
 * Uso: cd <raíz del proyecto> && php tests/Forensic/search_speed_test.php
 * Antes del parche: FALLAN todas.
 */
declare(strict_types=1);

namespace App\Models {
    class ParamSearchRun
    {
        public static int $reads = 0;
        public array $validation_symbols = [];
        private string $raw;

        public function __construct(array $results)
        {
            $this->raw = json_encode($results);
        }

        public function __get($k)
        {
            if ($k === 'results') {
                self::$reads++;

                return json_decode($this->raw, true);
            }

            return null;
        }
    }
}

namespace {
    $root = getcwd();
    $fails = 0;
    $check = function (string $name, bool $ok, $d = '') use (&$fails): void {
        $fails += $ok ? 0 : 1;
        printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
    };
    $read = fn (string $p) => (string) @file_get_contents("{$root}/{$p}");

    require "{$root}/app/Helpers/RatingHelper.php";
    require "{$root}/app/Support/SearchLabels.php";
    require "{$root}/app/Support/SearchFocuses.php";   // p185 (D-114)
    require "{$root}/app/Services/ParamSearchService.php";
    $S = \App\Services\ParamSearchService::class;
    $svc = (new ReflectionClass($S))->newInstanceWithoutConstructor();

    $mk = function (int $i, ?string $sym, array $syms, float $base) {
        $s = [];
        foreach ($syms as $k => $x) {
            $m = [];
            for ($j = 0; $j < 24; $j++) {
                $m[sprintf('2025-%02d', $j)] = round($base + (($i + $j + $k) % 5) - 1.5, 2);
            }
            $s[$x] = ['m' => $m, 'pf' => 1.4, 'ret' => array_sum($m), 'dd' => 8.0, 'ddf' => 9.5, 'n' => 80, 'wins' => 44, 'gp' => 300, 'gl' => 180, 'sharpe' => 1.1];
        }

        return ['id' => "r{$i}", 'interval' => '60', 'symbol' => $sym, 'cfg' => ['sl_pct' => 1.5], 'survivors' => $syms, 'symbols' => $s,
                'is' => ['ret' => 10], 'oos' => ['ret' => 4], 'test' => ['ret' => 1]];
    };
    $rows = [];
    for ($i = 0; $i < 40; $i++) {
        $rows[] = $i % 2 ? $mk($i, null, ['BTCUSDT', 'ETHUSDT', 'SOLUSDT'], $i % 7 === 0 ? -1.0 : 0.6) : $mk($i, 'ETHUSDT', ['ETHUSDT'], $i % 6 === 0 ? -1.0 : 0.7);
    }
    $run = new \App\Models\ParamSearchRun(['version' => 5, 'rows' => $rows, 'created' => []]);
    \App\Models\ParamSearchRun::$reads = 0;
    $t = microtime(true);
    $out = $svc->displayRows($run, 'survivors');
    $dt = microtime(true) - $t;
    $check('R1: displayRows lee (decodifica) el JSON de la búsqueda UNA sola vez, no varias por fila',
        \App\Models\ParamSearchRun::$reads === 1, \App\Models\ParamSearchRun::$reads);

    $exp = [];
    foreach ($rows as $r) {
        $syms = $r['symbol'] !== null ? [$r['symbol']] : array_keys($r['symbols']);
        $sum = $svc->summarize($r, $syms);
        if ($S::passesMinReturn($sum)) {
            $exp[$r['id']] = $sum['total_return_pct'];
        }
    }
    $got = array_column(array_map(fn ($x) => ['id' => $x['id'], 'ret' => $x['summary']['total_return_pct']], $out), 'ret', 'id');
    $check('R2: mismas filas y métricas que resumiendo fila por fila (las de menos de +5 % fuera)',
        $got === $exp && count($exp) > 0 && count($exp) < count($rows), [count($got), count($exp)]);
    $check('R3: se pueden crear (sobrevivientes) y etiquetas/alerta de la misma summary',
        array_filter($out, fn ($x) => $x['creatable'] !== true) === [] && isset($out[0]['labels'], $out[0]['loss_alert']));
    $check('R4: 40 filas en menos de 0,5 s', $dt < 0.5, round($dt, 3));
    \App\Models\ParamSearchRun::$reads = 0;
    $svc->creatable($run, $rows[0]);
    $check('R5: creatable() de una fila: a lo sumo una lectura (p149: ninguna)', \App\Models\ParamSearchRun::$reads <= 1, \App\Models\ParamSearchRun::$reads);

    // ── A: aviso al ejecutar ──
    require_once "{$root}/app/Services/SearchResultsCleaner.php";
    $C = \App\Services\SearchResultsCleaner::class;
    $cl = $read('app/Services/SearchResultsCleaner.php');
    $check('A1: prefiltro sin leer resultados: alguna temporalidad Y alguna moneda en común',
        method_exists($C, 'mayMatch') && $C::mayMatch(['60', '240'], ['ETHUSDT'], ['240'], ['ETHUSDT', 'SOLUSDT'])
        && ! $C::mayMatch(['60'], ['ETHUSDT'], ['240'], ['ETHUSDT']) && ! $C::mayMatch(['60'], ['BTCUSDT'], ['60'], ['ETHUSDT']));
    $check('A2: previous() pide primero solo columnas livianas y luego el JSON de las que coinciden',
        str_contains($cl, "->get(['id', 'strategy_id', 'intervals', 'search_symbols'])")
        && str_contains($cl, '->filter(fn (ParamSearchRun $r) => self::mayMatch((array) $r->intervals, (array) $r->search_symbols, $ivs, $syms))')
        && str_contains($cl, "ParamSearchRun::with('strategy:id,name,active')->whereIn('id', \$ids)"));
    $board = $read('app/Services/SearchResultsBoard.php');
    $check('A3: la pantalla lee el JSON una vez por búsqueda', str_contains($board, '$res = (array) $run->results;')
        && ! str_contains($board, "\$run->results['"));

    // ── P: panel de avance ──
    $ctl = $read('app/Http/Controllers/ParamSearchController.php');
    $web = $read('routes/web.php');
    $view = $read('resources/views/param-search/board.blade.php');
    $mod = $read('resources/views/param-search/_modal.blade.php');
    $check('P1: endpoint liviano del avance (en orden de turno, con el turno de las que esperan)',
        str_contains($web, "Route::get('/resultados/activas', [\\App\\Http\\Controllers\\ParamSearchController::class, 'boardActive'])->name('search.board.active');")
        && str_contains($ctl, "\$this->state(\$r) + ['turn' => \$r->status === 'queued' ? ++\$turn : 0]"));
    $check('P2: cada 4 s solo el avance; la tabla se recarga solo cuando una termina',
        str_contains($view, "next = (await SB.api(URL_ACTIVE)).active || [];") && substr_count($view, 'activeTimer = setTimeout(pollActive, 4000);') === 2 && ! str_contains($view, 'setTimeout(load, 4000)')
        && str_contains($view, "finished(await SB.api(URL_STATUS.replace('__RUN__', g.id)));") && ! str_contains($view, "if (busy) timer = setTimeout(load, 6000);"));
    $check('P3: barra, backtests hechos de cuántos, tiempo, faltante, etapas ✓ ● ○, turno y cancelar',
        str_contains($view, '<div class="sb-bar"><i style="width:${Math.max(2, Math.round(frac * 100))}%"></i></div>')
        && str_contains($view, " de \${s.progress_total.toLocaleString('es-CO')} backtests")
        && str_contains($view, '<span class="sb-badge run">En curso · ${mmss(el)}</span>') && str_contains($view, 'faltan ~')
        && str_contains($view, "['datos', 'Cargando velas'], ['busqueda', 'Probando combinaciones'], ['fin', 'Quedándose con las rentables']")
        && str_contains($view, ".º en turno") && str_contains($view, 'data-cancel="${s.id}"'));
    $check('P4: aviso al terminar (rentables) o si falló / se canceló', str_contains($view, '✓ Terminó: ${what} · ${s.survivors} configuración(es) rentable(s)')
        && str_contains($view, "s.status === 'cancelled' ? '⏹ Cancelada' : '✗ Falló'"));
    $check('P5: la ventana dice qué está haciendo (revisando / lanzando) y vuelve a su texto si se cancela o falla',
        str_contains($mod, "busy('⏳ Revisando resultados anteriores…');") && str_contains($mod, "busy(del ? '⏳ Borrando anteriores y lanzando…' : '⏳ Lanzando…');")
        && substr_count($mod, 'busy(null);') === 2);

    echo "\nRESULTADO: " . ($fails === 0 ? 'TODO OK' : "{$fails} FALLO(S)") . "\n";
    exit($fails ? 1 : 0);
}
