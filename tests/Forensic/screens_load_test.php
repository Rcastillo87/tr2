<?php
/**
 * p204 (D-132, dueño 26-dic): menos carga del servidor y pantallas que no esperan.
 * B «Resultados de búsqueda»: el envío compacto se vuelve a armar igual, y pesa mucho menos; estados de creación aparte.
 * P precios compartidos: una pregunta al motor por moneda cada MAX_AGE; una falla no se guarda; pintar no pregunta.
 * F resultado flotante de Paper: la misma cuenta y el mismo saldo virtual del motor.
 * W cableado: ninguna pantalla espera al motor al abrir; avisos una vez y locales; sin consultas con la pestaña oculta.
 * Sin base: caché en memoria y motor simulado. Uso: cd <raíz del proyecto> && php tests/Forensic/screens_load_test.php
 * Antes del parche: FALLAN todas.
 */
declare(strict_types=1);

use App\Http\Controllers\PaperTradingController;
use App\Models\PaperTrade;
use App\Services\LivePrices;
use App\Services\SearchResultsBoard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

require getcwd() . '/vendor/autoload.php';
(require getcwd() . '/bootstrap/app.php')->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['cache.default' => 'array', 'logging.default' => 'null']);   // nada llega a la base ni al registro

$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $ok || $d === '' ? '' : '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE));
};
$read = fn (string $p) => (string) @file_get_contents(getcwd() . "/{$p}");

// ── B: envío compacto ──
if (method_exists(SearchResultsBoard::class, 'compact')) {
    $row = fn (int $i, int $run, array $x = []) => $x + ['id' => "60-{$i}", 'symbol' => 'ETHUSDT', 'interval' => '60', 'coins' => ['ETHUSDT'],
        'cfg' => ['sl_pct' => 1 + $i / 10, 'tp_pct' => 4, 'leverage' => 3, 'trailing_mode' => 'atr'], 'survivors' => ['ETHUSDT'], 'creatable' => true,
        'is' => ['n' => 30, 'ret' => 10.5 + $i], 'oos' => ['n' => 9, 'ret' => 0.0], 'test' => null, 'cross' => 0, 'meta' => ['stage' => 'sorteo', 'filtro' => null, 'otro' => 9],
        'summary' => array_fill_keys(['rating', 'total_trades', 'win_rate', 'sharpe_ratio', 'profit_factor', 'total_return_pct', 'avg_monthly_pnl',
            'consist_pct', 'active_months', 'positive_active_months', 'max_drawdown_pct', 'max_drawdown_floating_pct', 'loss_streak'], 1.5 + $i) + ['winners' => ['ETHUSDT']],
        'sortv' => ['gain' => 5.0 + $i, 'wr' => 40.0, '_final' => null], 'edge' => ['pct' => 0.5, 'level' => 'mid'], 'labels' => [], 'focuses' => [], 'loss_alert' => false,
        'detail' => ['ETHUSDT' => ['ret' => 1]], 'created' => null, 'dups' => [], 'run_id' => $run, 'run_at' => 'x', 'age_days' => 3, 'age' => 'fresh', 'strategy_id' => 1,
        'strategy' => 'S', 'run_mode' => 'symbol', 'months' => 24, 'version' => 5, 'outdated' => false, 'period' => ['total' => 'p'], 'changed' => [], 'can_rerun' => false, 'rerun_by' => null];
    $rows = [];
    for ($i = 0; $i < 300; $i++) {
        $rows[] = $row($i, 7 + $i % 3);
    }
    $rows[] = $row(900, 7, ['cfg' => ['sl_pct' => 9, 'tp_pct' => 4, 'trailing_mode' => 'none', 'adx' => false]]);   // sin leverage, otro trailing, uno propio
    $rows[] = $row(901, 7, ['coins' => ['BTCUSDT', 'ETHUSDT'], 'test' => ['n' => 3, 'ret' => -2.5], 'cross' => 2, 'labels' => ['pf'], 'focuses' => ['x'], 'loss_alert' => true,
        'created' => ['status' => 'running'], 'dups' => ['60-1']]);
    $data = ['rows' => $rows, 'strategies' => [1 => 'S'], 'symbols' => ['ETHUSDT'], 'intervals' => ['60']];
    $c = json_decode(json_encode(SearchResultsBoard::compact($data)), true);
    // la misma cuenta que unpack() de param-search/board
    $un = array_map(function (array $l) use ($c) {
        [$id, $run, $iv, $coins, $cfg, $seg, $sum, $sort, $edge, $extra] = $l;
        $r = $c['runs'][$run];
        $s = fn ($v) => $v === false ? null : ['ret' => $v];

        return $extra + ['id' => $id, 'run_id' => $run, 'interval' => $iv, 'coins' => $coins, 'cfg' => $cfg + $r['cfg'], 'is' => $s($seg[0]), 'oos' => $s($seg[1]), 'test' => $s($seg[2]),
            'summary' => array_combine($c['cols']['summary'], $sum), 'sortv' => array_combine($c['cols']['sortv'], $sort), 'edge' => ['pct' => $edge[0], 'level' => $edge[1]], 'creatable' => true]
            + array_diff_key($r, ['cfg' => 1]) + ['labels' => [], 'focuses' => [], 'loss_alert' => false, 'cross' => 0, 'created' => null, 'dups' => []];
    }, $c['rows']);
    $bad = [];
    foreach ($rows as $i => $r) {
        $want = $r;
        foreach (['is', 'oos', 'test'] as $k) {
            $want[$k] = $r[$k] === null ? null : ['ret' => $r[$k]['ret']];
        }
        unset($want['summary']['winners'], $want['meta']['otro'], $want['survivors'], $want['symbol'], $want['version']);
        if (count($r['coins']) < 2) {
            unset($want['detail']);   // la pantalla solo lo muestra con varias monedas
        }
        foreach ($want as $k => $v) {
            if (! array_key_exists($k, $un[$i]) || $un[$i][$k] != $v) {
                $bad["{$r['id']}.{$k}"] = [$v, $un[$i][$k] ?? '—'];
            }
        }
        if (count($un[$i]['cfg']) !== count($r['cfg'])) {
            $bad["{$r['id']}.cfg"] = array_keys($un[$i]['cfg']);
        }
    }
    $check('B1: cada fila se vuelve a armar igual (configuración, métricas, tramos, orden, etiquetas, estado, repetidas)', $bad === [], array_slice($bad, 0, 3, true));
    $check('B2: lo común de cada búsqueda viaja una vez; un parámetro que falta en alguna fila no es común',
        count($c['runs']) === 3 && $c['runs'][8]['cfg'] === ['tp_pct' => 4, 'leverage' => 3, 'trailing_mode' => 'atr'] && $c['runs'][7]['cfg'] === ['tp_pct' => 4], $c['runs'][7]['cfg'] ?? null);
    $was = strlen(json_encode($data));
    $now = strlen(json_encode(SearchResultsBoard::compact($data)));
    $check('B3: pesa menos de un tercio', $now * 3 < $was, [$was, $now]);
    $check('B4: sin resultados no falla', SearchResultsBoard::compact(['rows' => []] + $data)['rows'] === []);
} else {
    $check('B0: SearchResultsBoard::compact', false);
}

// ── P: precios compartidos ──
if (class_exists(LivePrices::class)) {
    $asked = [];
    $answer = ['BTCUSDT' => 88200.5, 'ETHUSDT' => '1530', 'MALOUSDT' => null];
    $down = false;
    Http::preventStrayRequests();
    Http::fake(function ($req) use (&$asked, &$answer, &$down) {
        parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);
        $asked[] = $q['symbols'];

        return $down ? Http::response('x', 500) : Http::response(['prices' => array_intersect_key($answer, array_flip(explode(',', $q['symbols'])))]);
    });
    $a = LivePrices::get(['BTCUSDT', 'ETHUSDT', 'BTCUSDT']);
    $b = LivePrices::get(['ETHUSDT']);
    $check('P1: dos pantallas seguidas: una sola pregunta al motor, sin repetir moneda', $asked === ['BTCUSDT,ETHUSDT'] && $a === ['BTCUSDT' => 88200.5, 'ETHUSDT' => 1530.0] && $b === ['ETHUSDT' => 1530.0], [$asked, $a, $b]);
    $answer['SOLUSDT'] = 121;
    $s = LivePrices::get(['SOLUSDT', 'BTCUSDT']);
    $check('P2: solo se pide lo que falta, y lo anterior sigue guardado', $asked[1] === 'SOLUSDT' && count($s) === 2 && count(LivePrices::fresh()) === 3, [$asked, $s]);
    LivePrices::get(['MALOUSDT']);
    LivePrices::get(['MALOUSDT']);
    $check('P3: una moneda sin precio no se guarda: se vuelve a pedir', array_slice($asked, 2) === ['MALOUSDT', 'MALOUSDT'] && ! isset(LivePrices::fresh()['MALOUSDT']), $asked);
    $n = count($asked);
    LivePrices::fresh();
    $check('P4: pintar la pantalla nunca pregunta', count($asked) === $n && LivePrices::get([]) === []);
    Cache::put('live_prices:shared', ['BTCUSDT' => [1.0, time() - LivePrices::MAX_AGE - 1]], 60);
    $check('P5: un precio viejo no se muestra', LivePrices::fresh() === [] && LivePrices::get(['BTCUSDT']) === ['BTCUSDT' => 88200.5]);
    Cache::flush();
    $down = true;
    $check('P6: motor caído: sin precios, sin error y sin guardar la falla', LivePrices::get(['BTCUSDT']) === [] && ($down = false) === false && LivePrices::get(['BTCUSDT']) === ['BTCUSDT' => 88200.5]);
} else {
    $check('P0: LivePrices', false);
}

// ── F: flotante de Paper ──
$py = $read('python-engine/trading/paper_trader.py');
if (method_exists(PaperTradingController::class, 'floatingPct')) {
    $t = fn (string $side) => (new PaperTrade())->forceFill(['side' => $side, 'entry_price' => '100', 'size' => '12.5']);
    $check('F1: compra y venta como el motor: (precio − entrada) × tamaño ÷ saldo × 100',
        PaperTradingController::floatingPct($t('long'), 104.0) === 0.5 && PaperTradingController::floatingPct($t('short'), 104.0) === -0.5 && PaperTradingController::floatingPct($t('long'), null) === null);
    $check('F2: mismo saldo virtual que el motor', preg_match('/^VIRTUAL_BALANCE\s*=\s*([\d.]+)/m', $py, $m) === 1 && (float) $m[1] === PaperTradingController::VIRTUAL_BALANCE);
    $check('F3: la cuenta del motor no cambió', str_contains($py, 'pnl = (current_price - entry_price) * size') && str_contains($py, 'return (pnl / VIRTUAL_BALANCE) * 100'));
} else {
    $check('F0: PaperTradingController::floatingPct', false);
}

// ── W: cableado ──
$body = function (string $src, string $fn): string {
    return preg_match('/public function ' . $fn . '\(.*?\n    }\n/s', $src, $m) ? $m[0] : '';
};
$paper = $read('app/Http/Controllers/PaperTradingController.php');
$real = $read('app/Http/Controllers/TradingController.php');
$coll = $read('app/Http/Controllers/CollectorConfigController.php');
$opens = [$body($paper, 'index'), $body($real, 'index'), $body($real, 'accounts'), $body($coll, 'unified')];
$check('W1: Paper, Trading, Cuentas y Data collector abren sin preguntar al motor', ! in_array('', $opens, true)
    && array_filter($opens, fn ($b) => str_contains($b, 'Http::') || str_contains($b, 'LivePrices::get') || str_contains($b, 'getAccountInfo')) === []);
$check('W2: los datos de Data collector llegan aparte, solo para administración', str_contains($body($coll, 'data'), "Gate::authorize('manageUsers');")
    && str_contains($read('routes/web.php'), "Route::get('/datos', [CollectorConfigController::class, 'data'])->name('data');"));
$layout = $read('resources/views/layouts/app.blade.php');
$all = '';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(getcwd() . '/resources/views', FilesystemIterator::SKIP_DOTS)) as $f) {
    $all .= file_get_contents((string) $f);
}
preg_match('#/js/(sweetalert2-[\d.]+\.all\.min\.js)#', $layout, $m);
$check('W3: SweetAlert una sola vez y desde este servidor', substr_count($all, 'sweetalert2') === 1 && isset($m[1]) && str_contains($read("public/js/{$m[1]}"), 'Swal'));
$check('W4: app.js una sola vez en el diseño', substr_count($layout, 'resources/js/app.js') === 1);
$ui = $read('public/js/ui-loading.js');
$check('W5: aviso y bloqueo en todas las pantallas: enlaces, formularios, «atrás» y se libera solo', str_contains($layout, '/js/ui-loading.js?v=')
    && substr_count($ui, 'if (busy) return e.preventDefault();') === 2 && str_contains($ui, "addEventListener('pageshow'") && str_contains($ui, 'setTimeout(stop, RELEASE_MS)'));
$check('W6: precios cada 20 s solo con la pestaña a la vista', substr_count($all, 'uiEvery(refreshLivePrices, 20000);') === 2 && ! str_contains($all, 'setInterval(refreshLivePrices')
    && str_contains($ui, 'if (!document.hidden && Date.now() - last >= ms * 0.9) run();'));
$board = $read('resources/views/param-search/board.blade.php');
$check('W7: mientras se crean backtests se consulta solo su estado; la tabla entera no se vuelve a pedir', ! preg_match('/setTimeout\(load\b/', $board)
    && str_contains($board, 'timer = setTimeout(pollCreated, ms)') && str_contains($board, 'if (document.hidden) return watchCreated();'));
$svc = $read('app/Services/SearchResultsBoard.php');
$check('W8: la lista de búsquedas no trae la columna results y lo guardado se compara con la versión de la fila',
    str_contains($svc, "selectRaw('xmin::text AS row_version')") && ! str_contains($svc, "'results', 'mode'") && str_contains($svc, "(\$hit['sig'] ?? null) === \$sig"));

echo $fails === 0 ? "\nRESULTADO: TODO OK\n" : "\nRESULTADO: {$fails} FALLO(S)\n";
exit($fails === 0 ? 0 : 1);
