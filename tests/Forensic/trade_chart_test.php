<?php
/**
 * p192 (dueño 24-dic, D-117): gráfica de velas de una operación, Paper y Real (App\Services\TradeChart).
 * T1 compra cerrada: insignia y recuadro en R, «velas después», niveles, marcas y dinero
 * T2 venta: el mejor momento es el mínimo; precio que cayó = ganancia
 * T3 abierta: precio de ahora, sin salida ni dinero final; SL movido = «SL inicial» y «SL ahora»
 * T4 consultor en Paper: del servidor NO sale estrategia, SL, TP, BE, riesgo, semáforo, motivo ni nada en R
 * T16 p214 (D-140): la misma gráfica para administración y el inversionista, menos lo de la estrategia
 * T15 p213 (D-139) inversionista en Real: TP, SL, semáforo, riesgo, motivo y ganancia protegida; lo de la estrategia sigue sin salir; RSI y media de referencia
 * T5 TP1 parcial de Paper: el dinero suma las dos partes
 * T6 temporalidades: las que caben, la que se abre (≥ 12 velas dentro) y la ventana de velas
 * T7 load: Real solo con cuentas propias; velas de 1m sin el minuto de la salida; TP y SL en el mismo minuto = SL
 * T8 permisos, rutas, botón en las 4 tablas y librería con versión y huella fijas
 * T9 SL original de Paper: el de la señal manda sobre el fijo
 * T13–T14 p198 (D-123, D-124): indicadores de la estrategia (solo administración) y notas de ayuda
 * T12 p197 (D-122): operación abierta en vivo (datos del servidor y canal público de Bybit)
 * T10 p193 (D-118) escalera del SL: un punto por vela (el último), incompleta si faltan los primeros, solo administración
 * PHP puro, sin base. Uso: php tests/Forensic/trade_chart_test.php (desde la raíz)
 * T11 p194: el trailing que subió y cerró antes de guardarse: el último escalón es el precio de salida
 */
declare(strict_types=1);

namespace Illuminate\Support\Facades {
    /** Doble de DB: anota las consultas y responde con lo que ponga la prueba. */
    final class DB
    {
        public static ?object $trade = null;
        /** @var array<int, array{0: string, 1: array}> */
        public static array $log = [];
        public static ?\Closure $answer = null;

        public static function table(string $t): object
        {
            return new class($t) {
                public array $where = [];
                public function __construct(public string $t) {}
                public function where(string $c, mixed $v): self { $this->where[$c] = [$v]; return $this; }
                public function whereIn(string $c, array $v): self { $this->where[$c] = $v; return $this; }
                public function first(): ?object
                {
                    foreach ($this->where as $c => $v) {
                        if (! DB::$trade || ! in_array(DB::$trade->$c ?? null, $v, true)) {
                            return null;
                        }
                    }

                    return DB::$trade;
                }
            };
        }

        public static function select(string $sql, array $b = []): array { self::$log[] = [$sql, $b]; return (self::$answer)($sql, $b) ?? []; }
        public static function selectOne(string $sql, array $b = []): ?object { return self::select($sql, $b)[0] ?? null; }
    }
}

namespace {
    use App\Services\TradeChart as T;
    use Illuminate\Support\Facades\DB;

    $root = getcwd();
    spl_autoload_register(function (string $c) use ($root): void {
        $f = $root . '/app/' . str_replace('\\', '/', substr($c, 4)) . '.php';
        if (str_starts_with($c, 'App\\') && is_file($f)) {
            require $f;
        }
    });
    $read = fn (string $p) => (string) @file_get_contents("{$root}/{$p}");
    $fails = 0;
    $check = function (string $name, bool $ok, $d = '') use (&$fails): void {
        $fails += $ok ? 0 : 1;
        printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' && ! $ok ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
    };
    if (! class_exists(T::class)) {
        echo "FAIL  no existe App\\Services\\TradeChart\n";
        exit(1);
    }

    $h = 3600;
    $t0 = T::epoch('2026-12-10 00:00:00');
    $bars = fn (int $n, int $s) => array_map(fn ($i) => [$t0 - 5 * $s + $i * $s, '100.10', '101.25', '99.50', '100.75', 10.0], range(0, $n - 1));
    $trade = fn (array $x = []) => (object) array_merge([
        'id' => 7, 'symbol' => 'SOLUSDT', 'interval' => '240', 'side' => 'long', 'strategy' => 'VWAP Secreta — SOL', 'status' => 'closed',
        'entry_price' => '100', 'exit_price' => '104', 'sl' => '98', 'original_sl' => '98', 'tp' => '110', 'be_level' => '103', 'be_activated' => false,
        'trailing_applied' => false, 'vol_widened' => false, 'size' => '10', 'original_size' => '10', 'pnl' => '40', 'net_pnl' => '37.5', 'commission' => '2', 'funding' => '0.5',
        'entry_time' => '2026-12-10 00:00:00', 'exit_time' => '2026-12-10 20:00:00', 'exit_reason' => 'manual_close', 'regime' => 'TRENDING', 'entry_price_signal' => '99.9',
        'broker_account_id' => 11, 'config_snapshot' => json_encode(['risk_per_trade_pct' => 0.45, 'size_light_mult' => 1.5, 'be_pct' => 3, 'sl_pct' => 2, 'strategy_code' => 'x']),
    ], $x);
    $path = ['extremes' => ['high' => [$t0 + 8 * $h, 108.0], 'low' => [$t0 + $h, 99.0]], 'btc' => 1.2, 'price' => null,
             'after' => ['hit' => 'tp', 'time' => $t0 + 30 * $h, 'bars' => 3, 'seen' => 30]];
    $tfs = T::allowed('240', $t0, $t0 + 20 * $h);
    $build = fn (object $t, bool $open, array $p, bool $full, string $m = 'real') => T::build($m, $t, $open, '240', '240', $tfs, $bars(20, 14400), [], $p, $full);
    $val = fn (array $d, string $k) => array_column($d['values'], 1, 0)[$k] ?? null;
    $lvl = fn (array $d) => array_column($d['levels'], 'price', 'label');
    $kinds = fn (array $d) => array_column($d['marks'], 'text', 'kind');

    $d = $build($trade(), false, $path, true);
    $check('T1 compra cerrada: +2,0 R; llegó a +4,0 R; devolvió el 50 %; TP 3 velas de 4h después; dinero y niveles',
        $d['badge'] === ['text' => 'Cerrada · +4,0 % · +2,0 R', 'tone' => 'profit']
        && $d['summary'] === ['Llegó a +8,0 % y cerró en +4,0 %: devolvió el 50 % de lo que llevaba ganado.', '3 velas de 4h después habría tocado el TP.']
        && $lvl($d) === ['Entrada' => 100.0, 'TP' => 110.0, 'BE' => 103.0, 'SL' => 98.0]
        && $kinds($d) === ['entry' => 'Entrada', 'worst' => 'peor −1,0 %', 'best' => 'mejor +8,0 %', 'exit' => 'Salida', 'after' => 'aquí tocaba el TP']
        && $val($d, 'Resultado neto') === '+$37,50' && $val($d, 'Comisión') === '−$2,00' && $val($d, 'Riesgo usado') === '0,45 % de la cuenta' && $val($d, 'Semáforo al abrir') === '🟢 ×1,5' && $val($d, 'Por qué cerró') === 'Cerrada a mano'
        && $val($d, 'Entrada') === '100,00 · 09/12/2026 19:00' && $d['decimals'] === 2 && $d['strategy'] === 'VWAP Secreta' && $d['uses_r'] === true, $d);

    $s = $build($trade(['side' => 'short', 'exit_price' => '96', 'sl' => '102', 'original_sl' => '102', 'tp' => '90']), false,
        ['extremes' => ['high' => [$t0, 101.0], 'low' => [$t0 + 8 * $h, 95.0]], 'btc' => null, 'after' => null], true);
    $check('T2 venta: el mejor momento es el mínimo (+2,5 R), el peor el máximo (−0,5 R); sin BTC no hay fila de BTC',
        $s['side'] === 'Venta' && $kinds($s)['best'] === 'mejor +5,0 %' && $kinds($s)['worst'] === 'peor −1,0 %' && str_ends_with($s['badge']['text'], '+4,0 % · +2,0 R')
        && $val($s, 'Lo mejor que llegó') === '+5,0 %' && $val($s, 'BTC en ese tiempo') === null, $s);

    $o = $build($trade(['status' => 'open', 'exit_price' => null, 'exit_time' => null, 'pnl' => null, 'net_pnl' => null, 'exit_reason' => null, 'sl' => '101', 'be_activated' => true]),
        true, ['extremes' => ['high' => [$t0 + 4 * $h, 103.0], 'low' => [$t0 + $h, 100.0]], 'btc' => null, 'price' => 105.0], true);
    $check('T3 abierta: va en +2,5 R con el precio de ahora; SL inicial y SL ahora; sin salida ni dinero final; «0,0» no se marca',
        $o['badge']['text'] === 'Abierta · +5,0 % · +2,5 R' && $o['exit_bar'] === null && ! isset($kinds($o)['exit']) && ! isset($kinds($o)['worst'])
        && $kinds($o)['best'] === 'mejor +5,0 %' && $lvl($o)['SL inicial'] === 98.0 && $lvl($o)['SL ahora'] === 101.0
        && $val($o, 'Resultado neto') === null && str_starts_with((string) $val($o, 'Precio ahora'), '105,00 (+5,0 %'), $o);

    $leaks = [];
    foreach ([[$trade(['tp1_partial_time' => '2026-12-10 08:00:00']), false, $path], [$trade(['status' => 'open', 'exit_price' => null, 'exit_time' => null]), true, ['price' => 105.0] + $path]] as [$t, $isOpen, $p]) {
        $i = $build($t, $isOpen, $p, false, 'paper');
        $json = json_encode($i, JSON_UNESCAPED_UNICODE);
        foreach (['Secreta', 'VWAP', 'SL', 'TP', 'BE', 'Break', 'Riesgo', 'semáforo', 'trailing', 'manual', 'Tendencia', 'Señal', 'parte', ' R', 'R"', '110', '99.9'] as $w) {
            if (str_contains($json, $w)) {
                $leaks[] = $w;
            }
        }
        if ($i['strategy'] !== null || $i['uses_r'] || count($i['levels']) !== 1 || ! str_contains($i['badge']['text'], '%')) {
            $leaks[] = 'campos';
        }
    }
    $i = $build($trade(), false, $path, false, 'paper');
    $check('T4 consultor en Paper: ni estrategia, SL, TP, BE, riesgo, motivo ni R; sí velas, entrada, salida, % y dinero',
        $leaks === [] && $i['badge']['text'] === 'Cerrada · +4,0 %' && count($i['candles']) === 20 && isset($kinds($i)['exit'])
        && $i['summary'] === ['Llegó a +8,0 % y cerró en +4,0 %: devolvió el 50 % de lo que llevaba ganado.'], [$leaks, $i['badge'], $i['summary']]);

    $v = $build($trade(['tp1_partial_time' => '2026-12-10 08:00:00']), false, $path, false);
    $openI = fn (array $x) => $build($trade(['status' => 'open', 'exit_price' => null, 'exit_time' => null, 'exit_reason' => null] + $x), true, ['price' => 105.0] + $path, false);
    $leaks = [];
    foreach ([$v, $openI(['sl' => '102', 'be_activated' => true])] as $x) {
        $json = json_encode($x, JSON_UNESCAPED_UNICODE);
        foreach (['Secreta', 'VWAP', 'BE"', 'Break', 'break', 'Tendencia', 'Señal', 'parámetro', ' R', 'R"', '99.9', '103'] as $w) {
            if (str_contains($json, $w)) {
                $leaks[] = $w;
            }
        }
        if ($x['strategy'] !== null || $x['uses_r'] || ($x['live']['r'] ?? null) !== null) {
            $leaks[] = 'campos';
        }
    }
    $check('T15 inversionista en Real: TP y SL en la gráfica y abajo, semáforo, riesgo y motivo en palabras; sin estrategia, BE, tipo de mercado, señal ni R',
        $leaks === [] && $lvl($v) === ['Entrada' => 100.0, 'TP' => 110.0, 'SL' => 98.0] && $val($v, 'TP') === '110,00 (+10,0 %)' && $val($v, 'SL inicial') === '98,00 (−2,0 %)'
        && $val($v, 'Semáforo al abrir') === '🟢 ×1,5' && $val($v, 'Riesgo usado') === '0,45 % de la cuenta' && $val($v, 'Por qué cerró') === 'Cerrada a mano'
        && $val($v, 'Resultado neto') === '+$37,50' && ($kinds($v)['partial'] ?? null) === 'cerró una parte' && ($kinds($v)['after'] ?? null) === 'aquí tocaba el TP', [$leaks, $v['values'], $v['levels']]);
    $check('T15b ganancia protegida: solo abierta y si el SL deja más que las comisiones, en compra y en venta',
        $val($openI(['sl' => '102']), 'Ganancia protegida') === 'si se devuelve, cierra cerca de +2,0 %' && $val($openI(['sl' => '100.1']), 'Ganancia protegida') === null
        && $val($openI([]), 'Ganancia protegida') === null && $val($openI(['side' => 'short', 'sl' => '97', 'tp' => '90']), 'Ganancia protegida') === 'si se devuelve, cierra cerca de +3,0 %'
        && $val($openI(['side' => 'short', 'sl' => '102', 'tp' => '90']), 'Ganancia protegida') === null && $val($openI(['sl' => '102']), 'Por qué cerró') === null
        && $val($build($trade(['sl' => '102']), false, $path, false), 'Ganancia protegida') === null);
    $jump = $build($trade(['exit_reason' => 'trailing_stop', 'sl' => '102']), false, $path, false);
    $check('T15c si el SL siguió y cerró antes de guardarse, el SL que se muestra es el de la salida', $lvl($jump)['SL final'] === 104.0 && $lvl($jump)['SL inicial'] === 98.0 && $val($jump, 'Por qué cerró') === 'La cerró el SL que seguía la ganancia', $jump['levels']);
    $js = $read('resources/views/trades/_chart_js.blade.php');
    $check('T15d indicadores de referencia para todos, sin pedir nada al motor; los de la estrategia solo si la página trae su ruta; aviso en el borde si TP o SL no caben',
        str_contains($js, 'const cols = tcRefInds(d.candles)') && preg_match('/function tcIndicators\(d\) \{.*?key = .*?muted = t => /s', $js) === 1 && str_contains($js, '} else if (TRADE_IND_URL && TRADE_IND_URL[it.module]) {')
        && str_contains($js, 'muted(\'Solo de guía\')') && ! str_contains($js, 'los de la estrategia se calculan') && str_contains($js, "if (!near && (l.key === 'tp' || l.key === 'sl'))") && str_contains($js, "querySelectorAll('.tc-far').forEach(e => e.remove())"));

    // p214 (D-140): la misma gráfica para administración y el inversionista; solo cambia lo de la estrategia
    $mv = [['t' => $t0 + 4 * $h, 'old' => 98.0, 'new' => 100.2, 'why' => 'break_even'], ['t' => $t0 + 8 * $h, 'old' => 100.2, 'new' => 103.5, 'why' => 'trailing']];
    $same = [];
    foreach ([[$trade(['sl' => '103.5', 'tp1_partial_time' => '2026-12-10 08:00:00']), false, ['moves' => $mv] + $path],
        [$trade(['sl' => '103.5', 'status' => 'open', 'exit_price' => null, 'exit_time' => null, 'exit_reason' => null]), true, ['price' => 105.0, 'moves' => $mv, 'after' => null] + $path]] as [$tr, $isOpen, $p]) {
        [$a, $b] = [$build($tr, $isOpen, $p, true), $build($tr, $isOpen, $p, false)];
        foreach (['tf', 'tfs', 'decimals', 'candles', 'btc', 'entry_bar', 'exit_bar', 'marks', 'sl_steps', 'summary'] as $k) {
            $same[$k] = ($same[$k] ?? true) && $a[$k] === $b[$k];
        }
        $same['niveles'] = ($same['niveles'] ?? true) && $b['levels'] === array_values(array_filter($a['levels'], fn ($l) => $l['key'] !== 'be')) && count($b['levels']) === 4;
        $extra = array_slice($a['values'], count($b['values']));   // lo de administración, solo al final
        $same['datos de abajo'] = ($same['datos de abajo'] ?? true) && array_slice($a['values'], 0, count($b['values'])) === $b['values'] && array_column($extra, 0) === ['Break-even', 'Mercado al entrar', 'Señal → entrada'];
        $same['escalera'] = ($same['escalera'] ?? true) && count($b['sl_steps']) >= 3;
        $same['sin R'] = ($same['sin R'] ?? true) && str_starts_with($a['badge']['text'], $isOpen ? 'Abierta · +5,0 %' : 'Cerrada') && ! str_contains($b['badge']['text'], ' R') && ($b['live']['r'] ?? null) === null;
    }
    $check('T16 p214: velas, marcas, escalera del SL, niveles, frases y datos de abajo idénticos y en el mismo orden; sin break-even ni R para el inversionista', ! in_array(false, $same, true), $same);

    $m = T::money('paper', (object) ['pnl' => 30, 'commission' => 3, 'funding' => 1, 'size' => 10, 'tp1_partial_net' => 20, 'tp1_partial_commission' => 2, 'tp1_partial_funding' => 0.5, 'tp1_partial_size' => 5]);
    $check('T5 TP1 parcial de Paper (el motor ya guarda el total: no se suma otra vez): neto 30, costos 4, antes de costos 34, tamaño 10; Real: el neto es net_pnl',
        $m === ['gross' => 34.0, 'commission' => 3.0, 'funding' => 1.0, 'net' => 30.0, 'size' => 10.0] && T::money('real', $trade())['net'] === 37.5, $m);

    $k = fn (array $a) => array_map('strval', array_keys($a));
    $check('T6 1m solo si cabe; siempre 1D; se abre en la más grande con 12 velas dentro, nunca por encima de la propia; ventana 45/30',
        $k($tfs) === ['1', '15', '60', '120', '240', 'D'] && $k(T::allowed('240', 0, 2 * 86400)) === ['15', '60', '120', '240', 'D'] && $k(T::allowed('60', 0, 900 * 86400)) === ['D']
        && T::preferred($tfs, '240', 0, 20 * $h) === '60' && T::preferred($tfs, '240', 0, 48 * $h) === '240' && T::preferred($tfs, '240', 0, 60) === '1'
        && T::preferred($tfs, '60', 0, 400 * $h) === '60' && T::window('60', 2 * $h + 5, 3 * $h) === [2 * $h - 45 * $h, 33 * $h],
        [$k($tfs), $k(T::allowed('240', 0, 2 * 86400)), T::preferred($tfs, '240', 0, 20 * $h)]);

    DB::$trade = $trade(['exit_time' => '2026-12-10 20:00:30']);
    DB::$answer = function (string $sql, array $b) use ($bars, $t0, $h) {
        return match (true) {
            str_contains($sql, 'open, high')                                        => array_map(fn ($c) => (object) array_combine(['t', 'open', 'high', 'low', 'close', 'volume'], $c), $bars(20, 14400)),
            str_contains($sql, 'high >= ?') || str_contains($sql, 'low <= ?') => [(object) ['t' => $t0 + 25 * $h]],   // TP y SL en el mismo minuto
            str_contains($sql, 'SELECT close')                                       => [(object) ['close' => '5']],
            str_contains($sql, 'high AS p')                                          => [(object) ['t' => $t0 + $h, 'p' => '108']],
            str_contains($sql, 'low AS p')                                           => [(object) ['t' => $t0 + $h, 'p' => '99']],
            default                                                                  => [],
        };
    };
    $none = [T::load('real', 7, null, true, []), T::load('real', 7, null, true, [22]), T::load('real', 7, null, true), T::load('otro', 7, null, true, [11]), T::load('real', 8, null, true, [11])];
    $noQueries = DB::$log === [];
    $ok = T::load('real', 7, 'zzz', true, [11]);
    $ext = array_values(array_filter(DB::$log, fn ($q) => str_contains($q[0], ' AS p ')));
    $check('T7 Real ajena o sin cuentas = nada (ni consulta velas); el recorrido no usa el minuto de la salida; mismo minuto = SL',
        array_filter($none) === [] && $noQueries && $ok !== null && $ok['tf'] === '60' && count($ext) === 2
        && str_contains($ext[0][0], '"time" < to_timestamp(?)') && $ext[0][1][3] === $t0 + 20 * $h
        && $ok['summary'][1] === '2 velas de 4h después habría tocado el SL inicial: salir antes ayudó.', [$none, $ext, $ok['summary'] ?? null, $ok['tf'] ?? null]);
    DB::$log = [];
    T::load('paper', 7, null, false);
    $check('T7b al consultor (Paper) no se le calcula lo que pasó con el TP y el SL',
        array_filter(DB::$log, fn ($q) => str_contains($q[0], '>= ? ORDER') || str_contains($q[0], '<= ? ORDER')) === []);

    $real = $read('app/Http/Controllers/TradingController.php');
    $paper = $read('app/Http/Controllers/PaperTradingController.php');
    $body = fn (string $src) => preg_match('/public function tradeChart\(.*?\n    \}/s', $src, $x) ? $x[0] : '';
    $views = [$read('resources/views/trading/index.blade.php'), $read('resources/views/paper-trading/index.blade.php')];
    $js = $read('resources/views/trades/_chart_js.blade.php');
    $btn = $read('resources/views/trades/_chart_button.blade.php');
    $check('T8 permisos: Real por cuenta propia, Paper por su permiso, detalle solo administración; rutas; botón en las 4 tablas sin @can',
        str_contains($body($real), "Gate::authorize('viewRealTrading')") && str_contains($body($real), "BrokerAccount::where('user_id', \$request->user()->id)")
        && str_contains($body($paper), "Gate::authorize('viewPaperTrading')")
        && str_contains($body($real), "Gate::allows('viewAnalysisTools')") && str_contains($body($paper), "Gate::allows('viewAnalysisTools')")
        && substr_count($read('routes/web.php'), "'tradeChart'])->whereNumber('trade')->name('trade-chart')") === 2
        && substr_count($views[0], "trades._chart_button', ['id' => \$trade->id, 'module' => 'real']") === 2
        && substr_count($views[1], "trades._chart_button', ['id' => \$trade->id, 'module' => 'paper']") === 2
        && substr_count($views[0] . $views[1], "@include('trades._chart_js')") === 2 && ! str_contains($btn, '@can'));
    $check('T8b librería con versión y huella fijas; datos como texto (sin HTML del servidor)',
        str_contains($js, 'lightweight-charts@4.2.3/') && str_contains($js, 'sha384-stKllnUqA9AD0gsKCuUtf5XlqAW7PwIgDagoNsTWkjkBmJ/GZ/uHTgEBxdLV2VSK')
        && str_contains($js, 's.integrity = TC_LIB.sri') && ! str_contains($js, 'innerHTML') && ! str_contains($js, 'attributionLogo'));

    $V = App\Services\TradeConfigView::class;
    $p = fn (array $x) => $trade(['be_activated' => true, 'sl' => '101', 'original_sl' => null] + $x);
    $check('T9 SL original de Paper: 5 % de la señal (95), no el 2 % fijo (98); sin señal, el fijo; venta al otro lado',
        abs($V::originalSl('paper', $p([]), ['sl_pct' => 2, 'signal_sl_pct' => 5]) - 95.0) < 1e-9 && abs($V::originalSl('paper', $p([]), ['sl_pct' => 2]) - 98.0) < 1e-9
        && abs($V::originalSl('paper', $p(['side' => 'short', 'sl' => '99']), ['sl_pct' => 2, 'signal_sl_pct' => 5]) - 105.0) < 1e-9
        && $V::originalSl('paper', $p(['vol_widened' => true]), ['sl_pct' => 2, 'signal_sl_pct' => 5]) === null);

    $mv = fn (int $hours, float $old, float $new, string $why = 'trailing') => ['t' => $t0 + $hours * $h, 'old' => $old, 'new' => $new, 'why' => $why];
    $moves = [$mv(5, 98, 100, 'break_even'), $mv(9, 100, 101), $mv(10, 101, 102), $mv(17, 102, 104)];
    $st = $build($trade(['sl' => '104', 'be_activated' => true]), false, ['moves' => $moves] + $path, true);
    $check('T10 escalera 98 → 100 → 102 → 104 (dos movimientos en una vela: queda el último); «4 veces»; SL inicial y final',
        $st['sl_steps'] === [[$t0, 98.0], [$t0 + 4 * $h, 100.0], [$t0 + 8 * $h, 102.0], [$t0 + 16 * $h, 104.0]]
        && $val($st, 'El SL se movió') === '4 veces · último 10/12/2026 12:00' && $lvl($st)['SL inicial'] === 98.0 && $lvl($st)['SL final'] === 104.0, [$st['sl_steps'], $st['values']]);
    $part = $build($trade(['sl' => '104']), false, ['moves' => array_slice($moves, 1)] + $path, true);
    $vol = $build($trade(['sl' => '95', 'original_sl' => null, 'vol_widened' => true]), false, ['moves' => [$mv(5, 98, 95, 'volatility')]] + $path, true, 'paper');
    $inv = $build($trade(['sl' => '104']), false, ['moves' => $moves] + $path, false, 'paper');
    $back = T::staircase($bars(20, 14400), $t0, 98.0, [$mv(9, 98, 100), $mv(5, 100, 101)]);
    $check('T10b faltan los primeros: empieza en el primero guardado y lo dice; volatilidad en Paper: SL inicial del movimiento; inversionista: nada; nunca hacia atrás',
        $part['sl_steps'][0] === [$t0 + 8 * $h, 102.0] && str_ends_with((string) $val($part, 'El SL se movió'), 'antes hubo otros sin guardar')
        && $lvl($vol)['SL inicial'] === 98.0 && $vol['sl_steps'] === [[$t0, 98.0], [$t0 + 4 * $h, 95.0]]
        && $inv['sl_steps'] === [] && $val($inv, 'El SL se movió') === null
        && $back['steps'] === [[$t0, 98.0], [$t0 + 8 * $h, 101.0]] && $st['uses_r'], [$part['sl_steps'], $vol['levels'], $vol['sl_steps'], $back]);
    DB::$log = [];
    T::load('paper', 7, null, false);
    $asked = fn () => count(array_filter(DB::$log, fn ($q) => str_contains($q[0], 'trade_sl_moves')));
    $n0 = $asked();
    T::load('real', 7, null, false, [11]);
    $check('T10c los movimientos se leen de la operación correcta; en Real, también para el inversionista (p214); el consultor, no',
        $n0 === 0 && $asked() === 1 && array_values(array_filter(DB::$log, fn ($q) => str_contains($q[0], 'trade_sl_moves')))[0][1] === ['real', 7]);

    $jump = fn (array $x, array $p = []) => $build($trade(['exit_reason' => 'trailing_stop', 'be_activated' => true, 'sl' => '102'] + $x), false, $p + $path, true);
    $j = $jump([], ['moves' => [$mv(5, 98, 102)]]);
    $j0 = $jump([]);
    $worse = $jump(['exit_price' => '101.9']);
    $short = $build($trade(['side' => 'short', 'exit_reason' => 'trailing_stop', 'original_sl' => '102', 'sl' => '97', 'exit_price' => '95', 'tp' => '90']), false, $path, true);
    $check('T11 p194: trailing que salió a mejor precio que el último SL guardado: último escalón = salida (con y sin movimientos, compra y venta); salir peor no lo cambia',
        $lvl($j)['SL final'] === 104.0 && $j['sl_steps'] === [[$t0, 98.0], [$t0 + 4 * $h, 102.0], [$t0 + 20 * $h, 104.0]]
        && $j0['sl_steps'] === [[$t0, 102.0], [$t0 + 20 * $h, 104.0]] && str_ends_with((string) $val($j0, 'SL final'), 'según la salida')
        && $lvl($worse)['SL final'] === 102.0 && $worse['sl_steps'] === [] && $lvl($short)['SL final'] === 95.0
        && $lvl($d)['SL'] === 98.0, [$j['sl_steps'], $j0['sl_steps'], $worse['levels'], $short['levels']]);

    $openT = fn (array $x = []) => $trade(['status' => 'open', 'exit_price' => null, 'exit_time' => null, 'exit_reason' => null] + $x);
    $lv = $build($openT(), true, ['price' => 105.0] + $path, true)['live'];
    $lvShort = $build($openT(['side' => 'short', 'tp1_partial_size' => '4', 'sl' => '102', 'original_sl' => '102']), true, ['price' => 95.0] + $path, true, 'paper')['live'];
    $check('T12 p197: datos para calcular en vivo; con una parte cerrada, solo lo que sigue abierto; cerrada: nada; el inversionista no recibe la distancia al SL',
        $lv === ['pair' => 'SOLUSDT', 'secs' => 14400, 'dir' => 1, 'entry' => 100.0, 'size' => 10.0, 'r' => 2.0]
        && $lvShort['dir'] === -1 && $lvShort['size'] === 6.0 && $d['live'] === null
        && array_key_exists('r', $i['live'] ?? $build($openT(), true, ['price' => 105.0] + $path, false)['live'])
        && $build($openT(), true, ['price' => 105.0] + $path, false)['live']['r'] === null, [$lv, $lvShort]);
    $check('T12b canal público de Bybit, sin claves ni órdenes; se cierra al salir o cambiar de operación; respaldo cada 30 s',
        str_contains($js, "url: 'wss://stream.bybit.com/v5/public/linear'") && ! preg_match("/op: ?'auth'|api[_-]?key|order\\.|\\/private/i", $js)
        && str_contains($js, 'function tcStop() { tcLiveStop();') && str_contains($js, 'if (fresh) { tcLiveStop();') && str_contains($js, 'else tcLiveStop();')
        && str_contains($js, 'const TC_REFRESH_MS = 30000;') && ! str_contains($js, 'innerHTML'));

    $ind = $read('app/Services/TradeIndicators.php');
    $bodyI = fn (string $src) => preg_match('/public function tradeIndicators\\(.*?\\n    \\}/s', $src, $x) ? $x[0] : '';
    $check('T13 p198/p217: indicadores con sus nombres solo para administración; el inversionista, los de Real de sus cuentas y sin nombres; al consultor ni se le escribe la ruta',
        str_contains($bodyI($real), "Gate::authorize('viewRealTrading');") && str_contains($bodyI($real), "if (! Gate::allows('viewAnalysisTools'))") && str_contains($bodyI($real), 'TradeIndicators::guides($r)') && str_contains($bodyI($paper), "Gate::authorize('viewAnalysisTools');")
        && str_contains($bodyI($real), "BrokerAccount::where('user_id', auth()->id())") && str_contains($ind, "whereIn('broker_account_id', \$accountIds)")
        && substr_count($read('routes/web.php'), "'tradeIndicators'])->whereNumber('trade')->name('trade-indicators')") === 2
        && str_contains($js, "const TRADE_IND_URL = @can('viewAnalysisTools') {") && str_contains($js, "} @elsecan('viewRealTrading') { real: @json(") && str_contains($js, '@else null @endcan;') && $d['own_tf'] === '240'
        && str_contains($js, 'if (d.tf !== d.own_tf)'));
    $notes = array_map($read, ['resources/views/strategies/form.blade.php', 'resources/views/paper-trading/index.blade.php', 'resources/views/trading/accounts.blade.php']);
    $check('T14 p198: una nota de ayuda plegable en Estrategias, Paper y Cuentas, con las reglas vigentes',
        array_map(fn ($v) => substr_count($v, "@include('partials._help_note'"), $notes) === [1, 1, 1]
        && str_contains($notes[0], 'no detiene') && str_contains($notes[1], 'también frena sus entradas nuevas en Real') && str_contains($notes[2], 'se hace en')
        && str_contains($read('app/Models/RealStrategySubscription.php'), "whereHas('paperStrategyConfig', fn (\$c) => \$c->where('active', true))"));

    echo $fails === 0 ? "\nTODO OK\n" : "\n{$fails} FALLAS\n";
    exit($fails === 0 ? 0 : 1);
}
