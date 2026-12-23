<?php
/**
 * p185 (dueño 23-dic, D-114): enfoques de la búsqueda en Laravel.
 * L1 SearchFocuses: los cinco enfoques en orden, los marcados por defecto, limpieza y la regla que se muestra
 * L2 mínimos: Win rate y Drawdown bajo se muestran sin el +16 % si PF ≥ 1,2; los demás y las de antes, con el +16 %;
 *    las operaciones mínimas se exigen siempre
 * L3 temporalidades: una o varias en los dos modos; en «separadas», solo las elegidas donde todas las monedas tienen datos
 * L4 cableado: validación (al menos un enfoque, solo los cinco), start/startAll/rerun los guardan, columna y modelo
 * L5 ventana: enfoques a marcar, «Monedas: en grupo / separadas», varias temporalidades, manda los enfoques
 * L6 «Resultados de búsqueda»: filtro por enfoque y «Encontrada por»
 * PHP puro, sin Laravel. Uso: cd <raíz del proyecto> && php tests/Forensic/search_focuses_laravel_test.php
 */
declare(strict_types=1);

$root = getcwd();
$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' && ! $ok ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
$read = fn (string $p): string => (string) @file_get_contents("{$root}/{$p}");

$F = 'App\Support\SearchFocuses';
$S = 'App\Services\ParamSearchService';
if (! is_file("{$root}/app/Support/SearchFocuses.php")) {
    $check('L0: existe App\Support\SearchFocuses', false);
} else {
    require "{$root}/app/Helpers/RatingHelper.php";
    require "{$root}/app/Support/SearchLabels.php";
    require "{$root}/app/Support/SearchFocuses.php";
    require "{$root}/app/Services/ParamSearchService.php";

    // ── L1
    $check('L1: cinco enfoques en orden (Edge, Consistencia, Ganancia, Win rate, Drawdown bajo); marcados Edge, Consistencia, Ganancia',
        array_keys($F::DEFS) === ['edge', 'cons', 'gain', 'wr', 'dd'] && $F::DEFAULT === ['edge', 'cons', 'gain']
        && $F::RELAXED === ['wr', 'dd'] && $F::MIN_PF === 1.2 && $F::TOP === 10);
    $check('L1: clean deja solo los válidos, sin repetir y en orden', $F::clean(['dd', 'nada', 'gain', 'dd', 'edge']) === ['edge', 'gain', 'dd']
        && $F::clean([]) === []);
    $v = $F::forView(16.0);
    $check('L1: la regla que se muestra: +16 % para Edge/Consistencia/Ganancia; sin el +16 % y PF ≥ 1,2 para Win rate/Drawdown bajo',
        $v['edge'][3] === 'pide +16 % en 24 meses' && $v['wr'][3] === 'sin el +16 %, con PF ≥ 1,2' && $v['dd'][3] === 'sin el +16 %, con PF ≥ 1,2'
        && $v['cons'][0] === '📅' && $v['dd'][1] === 'Drawdown bajo', $v);

    // ── L2
    $svc = (new ReflectionClass($S))->newInstanceWithoutConstructor();
    $mk = fn (array $focos, float $gp, float $gl, array $m, int $n = 50) => ['id' => 'x', 'survivors' => ['BTCUSDT'], 'symbol' => 'BTCUSDT',
        'focos' => $focos, 'symbols' => ['BTCUSDT' => ['m' => $m, 'n' => $n, 'wins' => 30, 'gp' => $gp, 'gl' => $gl, 'pf' => $gl ? $gp / $gl : 99,
            'wr' => 60, 'sharpe' => 1, 'dd' => 2, 'ret' => array_sum($m)]]];
    $low = [2.0, 2.0, 1.0];   // +5 % en 24 meses
    $check('L2: Win rate con +5 % y PF 1,25: se muestra; Drawdown bajo igual', $svc->meetsMinimums($mk(['wr'], 125, 100, $low))
        && $svc->meetsMinimums($mk(['dd'], 125, 100, $low)) && $svc->meetsMinimums($mk(['gain', 'wr'], 125, 100, $low)));
    $check('L2: con PF 1,15, o escogida solo por Ganancia/Edge/Consistencia, o de antes (sin enfoques): +5 % no se muestra',
        ! $svc->meetsMinimums($mk(['wr'], 115, 100, $low)) && ! $svc->meetsMinimums($mk(['gain', 'edge', 'cons'], 300, 100, $low))
        && ! $svc->meetsMinimums($mk([], 300, 100, $low)));
    $check('L2: +16 % se muestra con cualquier enfoque y sin enfoques; 44 operaciones no, aunque sea Win rate',
        $svc->meetsMinimums($mk(['gain'], 300, 100, [6.0, 6.0, 4.0])) && $svc->meetsMinimums($mk([], 300, 100, [6.0, 6.0, 4.0]))
        && ! $svc->meetsMinimums($mk(['wr'], 125, 100, $low, 44)));

    // ── L3
    $avail = ['15' => ['BTCUSDT'], '60' => ['BTCUSDT', 'ETHUSDT'], '120' => ['BTCUSDT', 'ETHUSDT'], '240' => ['BTCUSDT', 'ETHUSDT'], 'D' => ['BTCUSDT']];
    $p = new class ($avail) extends \App\Services\ParamSearchService {
        public function __construct(private array $av) {}
        public function availableSymbols(array $intervals): array
        {
            $sets = array_map(fn ($i) => $this->av[$i] ?? [], $intervals);

            return $sets ? array_values(array_intersect(...$sets)) : [];
        }
    };
    $check('L3: en grupo: las temporalidades elegidas, una o varias', $p->plannedIntervals('interval', ['240', '120', '240'], ['BTCUSDT']) === ['240', '120']);
    $check('L3: separadas: solo las elegidas donde todas las monedas tienen datos (1D sin ETH queda fuera)',
        $p->plannedIntervals('symbol', ['240', 'D'], ['BTCUSDT', 'ETHUSDT']) === ['240']
        && $p->plannedIntervals('symbol', ['D', '15'], ['BTCUSDT']) === ['15', 'D']);
    $check('L3: separadas sin elegir ninguna (llamadas viejas): todas las que tienen datos, como antes',
        $p->plannedIntervals('symbol', [], ['BTCUSDT', 'ETHUSDT']) === ['60', '120', '240']);
}

// ── L4
$svcSrc = $read('app/Services/ParamSearchService.php');
$ctl = $read('app/Http/Controllers/ParamSearchController.php');
$model = $read('app/Models/ParamSearchRun.php');
$check('L4: la validación pide al menos un enfoque y solo de los cinco', str_contains($ctl, "'focuses'     => ['required', 'array', 'min:1', 'max:' . count(SearchFocuses::DEFS)],")
    && str_contains($ctl, "'focuses.*'   => ['string', 'in:' . implode(',', array_keys(SearchFocuses::DEFS))],"));
$check('L4: start y startAll reciben los enfoques de la ventana', str_contains($ctl, "\$data['sltp'], null, \$data['focuses']);")
    && str_contains($ctl, "\$data['sltp'], \$data['focuses']);") && str_contains($svcSrc, "\$this->start(\$s, \$mode, \$intervals, \$symbols, \$userId, \$sltp, null, \$focuses)"));
$check('L4: start limpia y exige enfoques, acepta varias temporalidades en grupo y guarda los enfoques',
    str_contains($svcSrc, "\$clean = SearchFocuses::clean(\$focuses);\n        if (\$clean === [] || count(\$clean) !== count(array_unique(\$focuses))) {")
    && str_contains($svcSrc, "'focuses'            => \$focuses,") && ! str_contains($svcSrc, 'count($intervals) !== 1')
    && str_contains($svcSrc, "Elige al menos una temporalidad (15m, 1h, 2h, 4h o 1D)."));
$check('L4: ↻ Rebuscar con sus enfoques; las de antes con Edge, Consistencia y Ganancia',
    str_contains($svcSrc, "\$old->id, (array) (\$old->focuses ?: SearchFocuses::DEFAULT));"));
$up = $read('database/sql-migrations/2026_12_23_01_search_focuses.up.sql');
$down = $read('database/sql-migrations/2026_12_23_01_search_focuses.down.sql');
$check('L4: columna focuses (jsonb, nula = de antes), migración idempotente y esquema al día',
    str_contains($up, 'ADD COLUMN IF NOT EXISTS focuses jsonb NULL') && str_contains($down, 'DROP COLUMN IF EXISTS focuses')
    && str_contains($read('database/schema/pgsql-schema.sql'), "    replaces_run_id bigint,\n    focuses jsonb,")
    && str_contains($model, "'replaces_run_id', 'focuses',") && str_contains($model, "'focuses'            => 'array',"));
$check('L4: cada fila mostrada lleva los enfoques que la escogieron',
    str_contains($svcSrc, "'focuses'    => SearchFocuses::clean((array) (\$row['focos'] ?? [])),"));

// ── L5
$m = $read('resources/views/param-search/_modal.blade.php');
$check('L5: enfoques a marcar con lo que escoge cada uno y su regla; marcados por defecto al abrir',
    str_contains($m, '¿Qué quieres guardar?') && str_contains($m, '<input type="checkbox" data-f="${k}"')
    && str_contains($m, 'focuses = new Set(opt.focus_default || []);') && str_contains($ctl, "'focus_default'     => SearchFocuses::DEFAULT,"));
$check('L5: «Monedas: en grupo / separadas» en lugar de «¿Cómo quieres buscar?»', ! str_contains($m, '¿Cómo quieres buscar?')
    && str_contains($m, '<b>En grupo</b>') && str_contains($m, '<b>Separadas</b>') && ! str_contains($m, 'Por temporalidad</b>'));
$check('L5: una o varias temporalidades en los dos modos (sin bloquear las demás)', str_contains($m, 'ivs.has(b.dataset.iv) ? ivs.delete(b.dataset.iv) : ivs.add(b.dataset.iv)')
    && ! str_contains($m, 'las demás quedan bloqueadas') && str_contains($m, 'Temporalidades (una o varias)')
    && str_contains($m, "const available = () => mode === 'interval' ? inter(picked()) : union();"));
$check('L5: manda los enfoques; sin enfoques no se puede iniciar; el tiempo no cambia con los enfoques',
    str_contains($m, 'focuses: [...focuses] };') && str_contains($m, 'focuses.size > 0;') && str_contains($m, '(no cambia con los enfoques)'));
$check('L5: sin código viejo en la ventana (selector de SL/TP sin uso, una sola temporalidad)', ! str_contains($m, 'const SLTP') && ! preg_match('/\blet [^;]*\biv = /', $m));

// ── L6
$b = $read('resources/views/param-search/board.blade.php');
$check('L6: filtro por enfoque (Todos o uno) y «Encontrada por» en la tarjeta', str_contains($b, 'const FOCUS = @json($focusDefs);')
    && str_contains($b, "btn(!focOn, 'data-foc=\"\"', 'Todos')") && str_contains($b, '${focChips(r)}${labChips(r)}')
    && str_contains($b, 'Encontrada por:') && str_contains($ctl, "'focusDefs' => SearchFocuses::forView(ParamSearchService::MIN_TOTAL_RETURN_PCT),"));

echo $fails === 0 ? "RESULTADO: TODO OK\n" : "RESULTADO: {$fails} FALLO(S)\n";
exit($fails === 0 ? 0 : 1);
