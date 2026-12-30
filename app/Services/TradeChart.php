<?php

namespace App\Services;

use App\Support\SizeLight;
use App\Support\TradeText;
use Illuminate\Support\Facades\DB;

/**
 * p192 (dueño 24-dic, D-117): datos de la gráfica de velas de una operación de Paper o de Real, abierta o cerrada. Solo
 * lectura (la operación y ohlcv_data; el collector también guarda la vela en formación, así que una abierta llega hasta
 * ahora). La autorización la hace el controlador; en Real, solo operaciones de las cuentas de quien mira.
 *
 * QUIÉN VE QUÉ ($full = administración, viewAnalysisTools). Al inversionista y al consultor NO les sale del servidor ni
 * la estrategia ni su configuración: sin nombre, indicadores, break-even, movimientos del SL, régimen, precio de la señal ni nada en R.
 * Ven velas, entrada, salida, mejor y peor momento en %, BTC y dinero. En Real (p213, D-139), el inversionista ve además TP, SL,
 * semáforo y riesgo con que abrió, motivo de cierre, si la ganancia está protegida e indicadores de referencia (`ref`: los calcula el
 * navegador con las velas, iguales para todas las operaciones).
 */
final class TradeChart
{
    public const MINUTES = ['1' => 1, '5' => 5, '15' => 15, '60' => 60, '120' => 120, '240' => 240, 'D' => 1440];
    public const TFS = ['1' => '1m', '15' => '15m', '60' => '1h', '120' => '2h', '240' => '4h', 'D' => '1D'];
    public const BEFORE = 45;       // velas antes de la entrada
    public const AFTER = 30;        // velas después de la salida
    public const MAX_BARS = 1500;   // una temporalidad que pida más no se ofrece (1m en una operación de semanas)
    public const MIN_INSIDE = 12;   // velas que debe abarcar la operación al abrir la ventana
    private const BROKER = 'bybit';
    private const PROTECTED_PCT = 0.2;   // entrar y salir cuesta ~0,11 %; por debajo de esto no hay ganancia que proteger

    /** @param  array<int>|null  $accountIds  Real: cuentas de quien mira (null solo en Paper). @return array<string, mixed>|null */
    public static function load(string $module, int $tradeId, ?string $tf, bool $full, ?array $accountIds = null): ?array
    {
        $table = TradeConfigView::TABLES[$module] ?? null;
        if (! $table || ($module === 'real' && ! $accountIds)) {
            return null;
        }
        $q = DB::table($table)->where('id', $tradeId);
        if ($module === 'real') {
            $q->whereIn('broker_account_id', $accountIds);
        }
        $t = $q->first();
        if (! $t || ! $t->entry_time) {
            return null;
        }
        $open = in_array($t->status ?? 'open', TradeConfigView::OPEN_STATUSES, true);
        $own = isset(self::MINUTES[(string) $t->interval]) ? (string) $t->interval : '60';
        $from = self::epoch($t->entry_time);
        $end = max($from, $open || ! $t->exit_time ? time() : self::epoch($t->exit_time));
        $tfs = self::allowed($own, $from, $end);
        $tf = $tf !== null && isset($tfs[$tf]) ? $tf : self::preferred($tfs, $own, $from, $end);

        $candles = self::candles((string) $t->symbol, $tf, ...self::window($tf, $from, $end));
        $btc = $t->symbol === 'BTCUSDT' ? [] : self::closes('BTCUSDT', $tf, ...self::window($tf, $from, $end));
        $path = [
            'extremes' => self::extremes($t, $from, $end),
            'btc'      => $t->symbol === 'BTCUSDT' ? null : self::change('BTCUSDT', $from, $end),
            'price'    => $open ? ($candles === [] ? null : (float) end($candles)[4]) : null,
        ];
        if ($full && ! $open && ! str_starts_with((string) ($t->exit_reason ?? ''), 'take_profit')) {   // ya salió en el TP: nada que comparar
            $path['after'] = self::after($module, $t, $own, $end);
        }
        if ($full) {
            $path['moves'] = self::moves($module, (int) $t->id);
        }

        return self::build($module, $t, $open, $own, $tf, $tfs, $candles, $btc, $path, $full);
    }

    // ── consultas ──

    /** Velas [t, abre, máx, mín, cierra, volumen] con el precio como texto (conserva los decimales de la moneda). */
    private static function candles(string $symbol, string $tf, int $from, int $to): array
    {
        return array_map(fn ($r) => [(int) $r->t, $r->open, $r->high, $r->low, $r->close, (float) $r->volume], DB::select(
            'SELECT extract(epoch FROM "time")::bigint AS t, open, high, low, close, volume FROM ohlcv_data'
            . ' WHERE broker = ? AND symbol = ? AND "interval" = ? AND "time" >= to_timestamp(?) AND "time" <= to_timestamp(?)'
            . ' ORDER BY "time" LIMIT ' . (self::MAX_BARS + self::BEFORE + self::AFTER + 10),
            [self::BROKER, $symbol, $tf, $from, $to]));
    }

    private static function closes(string $symbol, string $tf, int $from, int $to): array
    {
        return array_map(fn (array $c) => [$c[0], (float) $c[4]], self::candles($symbol, $tf, $from, $to));
    }

    /**
     * Mejor y peor precio mientras estuvo abierta, con velas de 1m: desde el minuto de la entrada hasta ANTES del minuto de
     * la salida (en ese minuto el precio pudo seguir después de cerrar). @return array{high: array, low: array}|null
     */
    private static function extremes(object $t, int $from, int $end): ?array
    {
        $a = intdiv($from, 60) * 60;
        $b = intdiv($end, 60) * 60;
        $one = fn (string $col, string $dir) => DB::selectOne(
            "SELECT extract(epoch FROM \"time\")::bigint AS t, {$col} AS p FROM ohlcv_data WHERE broker = ? AND symbol = ? AND \"interval\" = '1'"
            . " AND \"time\" >= to_timestamp(?) AND \"time\" < to_timestamp(?) ORDER BY {$col} {$dir}, \"time\" LIMIT 1", [self::BROKER, $t->symbol, $a, $b]);
        $h = $one('high', 'DESC');
        $l = $one('low', 'ASC');

        return $h && $l ? ['high' => [(int) $h->t, (float) $h->p], 'low' => [(int) $l->t, (float) $l->p]] : null;
    }

    /** Cambio en % entre dos momentos, con cierres de 1m. */
    private static function change(string $symbol, int $from, int $to): ?float
    {
        $at = fn (int $ts) => DB::selectOne('SELECT close FROM ohlcv_data WHERE broker = ? AND symbol = ? AND "interval" = \'1\''
            . ' AND "time" <= to_timestamp(?) AND "time" > to_timestamp(?) ORDER BY "time" DESC LIMIT 1', [self::BROKER, $symbol, $ts, $ts - 7200])?->close;
        $a = $at($from);
        $b = $at($to);

        return $a && $b ? round(((float) $b / (float) $a - 1) * 100, 2) : null;
    }

    /**
     * Qué pasó en las AFTER velas (de la temporalidad de la operación) siguientes a la salida: qué tocó primero, el TP o el SL
     * inicial. @return array{hit: ?string, time: ?int, bars: ?int, seen: int}
     */
    private static function after(string $module, object $t, string $own, int $end): array
    {
        $secs = self::MINUTES[$own] * 60;
        $a = intdiv($end, 60) * 60 + 60;
        $b = min(time(), $end + self::AFTER * $secs);
        $long = ($t->side ?? 'long') !== 'short';
        $first = fn (string $cond, float $p) => ($r = DB::selectOne(
            "SELECT extract(epoch FROM \"time\")::bigint AS t FROM ohlcv_data WHERE broker = ? AND symbol = ? AND \"interval\" = '1'"
            . " AND \"time\" >= to_timestamp(?) AND \"time\" <= to_timestamp(?) AND {$cond} ORDER BY \"time\" LIMIT 1",
            [self::BROKER, $t->symbol, $a, $b, $p])) ? (int) $r->t : null;
        $sl0 = self::initialSl($module, $t);
        $tp = $first($long ? 'high >= ?' : 'low <= ?', (float) $t->tp);
        $sl = $sl0 === null ? null : $first($long ? 'low <= ?' : 'high >= ?', $sl0);
        // los dos en el mismo minuto: el SL primero (regla pesimista del proyecto)
        $hit = $tp === null && $sl === null ? null : ($sl !== null && ($tp === null || $sl <= $tp) ? 'sl' : 'tp');
        $time = $hit === 'tp' ? $tp : ($hit === 'sl' ? $sl : null);

        return ['hit' => $hit, 'time' => $time, 'bars' => $time === null ? null : max(1, (int) ceil(($time - $end) / $secs)),
                'seen' => max(0, intdiv($b - $end, $secs))];
    }

    /** Movimientos del SL (p193: los anota un trigger de la base, desde el 24-dic). @return list<array{t: int, old: float, new: float, why: string}> */
    private static function moves(string $module, int $id): array
    {
        return array_map(fn ($r) => ['t' => (int) $r->t, 'old' => (float) $r->old_sl, 'new' => (float) $r->new_sl, 'why' => (string) $r->why], DB::select(
            'SELECT extract(epoch FROM at)::bigint AS t, old_sl, new_sl, why FROM trade_sl_moves WHERE module = ? AND trade_id = ? ORDER BY id', [$module, $id]));
    }

    // ── cálculo (puro) ──

    /**
     * Escalera del SL sobre las velas: [vela, SL] (el último de cada vela). Si faltan los primeros movimientos (operación
     * abierta antes de p193), empieza en el primero que se guardó. @return array{steps: list<array{0: int, 1: float}>, whole: bool}
     */
    public static function staircase(array $candles, ?int $entryBar, ?float $sl0, array $moves): array
    {
        if ($moves === [] || $entryBar === null) {
            return ['steps' => [], 'whole' => true];
        }
        $whole = $sl0 !== null && abs($moves[0]['old'] - $sl0) <= max(1e-8, abs($sl0) * 1e-6);
        $by = $whole ? [$entryBar => $sl0] : [];
        $bar = $entryBar;
        foreach ($moves as $m) {
            $bar = max($bar, self::barAt($candles, $m['t']) ?? $entryBar);   // nunca hacia atrás
            $by[$bar] = $m['new'];
        }

        return ['steps' => array_map(fn ($k, $v) => [$k, $v], array_keys($by), $by), 'whole' => $whole];
    }

    /** Temporalidades que caben: más finas que lo que cabe en MAX_BARS no se ofrecen. Siempre queda al menos la de 1D. */
    public static function allowed(string $own, int $from, int $end): array
    {
        $out = [];
        foreach (self::TFS + [$own => $own . 'm'] as $k => $label) {
            $k = (string) $k;
            if ($k === 'D' || ($end - $from) / (self::MINUTES[$k] * 60) + self::BEFORE + self::AFTER <= self::MAX_BARS) {
                $out[$k] = $label;
            }
        }
        uksort($out, fn ($a, $b) => self::MINUTES[$a] <=> self::MINUTES[$b]);

        return $out;
    }

    /**
     * Temporalidad al abrir la ventana: la de la operación, o la más grande por debajo en la que ocupe MIN_INSIDE velas (una de
     * 4h que duró medio día son 3 velas: no se vería nada).
     */
    public static function preferred(array $tfs, string $own, int $from, int $end): string
    {
        $fit = array_filter(array_keys($tfs), fn ($k) => self::MINUTES[$k] <= self::MINUTES[$own]);
        foreach (array_reverse($fit) as $k) {
            if (($end - $from) / (self::MINUTES[$k] * 60) >= self::MIN_INSIDE) {
                return (string) $k;
            }
        }

        return (string) ($fit === [] ? array_key_first($tfs) : reset($fit));
    }

    /** @return array{0: int, 1: int} */
    public static function window(string $tf, int $from, int $end): array
    {
        $s = self::MINUTES[$tf] * 60;

        return [intdiv($from, $s) * $s - self::BEFORE * $s, $end + self::AFTER * $s];
    }

    /** SL con que abrió (movido o no); null si no se sabe. */
    public static function initialSl(string $module, object $t): ?float
    {
        $moved = TradeConfigView::originalSl($module, $t, TradeConfigView::decode($t->config_snapshot ?? null));
        if ($moved !== null) {
            return $moved;
        }
        // sin SL original guardado: el actual solo vale si nunca se movió
        $touched = ! empty($t->be_activated) || ! empty($t->trailing_applied) || ! empty($t->vol_widened);
        $known = $module === 'real' && is_numeric($t->original_sl ?? null);

        return $known || ! $touched ? (float) $t->sl : null;
    }

    /**
     * Dinero de la operación cerrada: Real y Paper ya traen el total, con la parte cerrada en el TP (paper_trader.close_trade la suma
     * a pnl, commission y funding; p207: aquí se sumaba otra vez). El tamaño es el de apertura: al cerrar una parte, `size` no cambia.
     */
    public static function money(string $module, object $t): array
    {
        $n = fn ($v) => is_numeric($v) ? (float) $v : null;
        $real = $module === 'real';
        $comm = (float) ($t->commission ?? 0);
        $fund = (float) ($t->funding ?? 0);
        $net = $real ? $n($t->net_pnl ?? $t->pnl ?? null) : $n($t->pnl ?? null);
        $gross = $real ? $n($t->pnl ?? null) : ($net === null ? null : $net + $comm + $fund);
        $size = $real ? ($n($t->original_size ?? null) ?? (float) $t->size) : (float) $t->size;

        return ['gross' => $gross, 'commission' => $comm, 'funding' => $fund, 'net' => $net, 'size' => $size];
    }

    /** Tamaño que sigue abierto: al cerrar una parte en el TP, ni Real ni Paper cambian `size` (la parte va aparte). */
    public static function liveSize(object $t): float
    {
        return max(0.0, (float) $t->size - (float) ($t->tp1_partial_size ?? 0));
    }

    /** Vela de $candles donde cae un momento (la última que abrió antes); null si no hay. */
    public static function barAt(array $candles, ?int $ts): ?int
    {
        $bar = null;
        foreach ($candles as $c) {
            if ($ts === null || $c[0] > $ts) {
                break;
            }
            $bar = $c[0];
        }

        return $bar;
    }

    /** Arma la respuesta. Puro: se prueba sin base. */
    public static function build(string $module, object $t, bool $open, string $own, string $tf, array $tfs, array $candles, array $btc, array $path, bool $full): array
    {
        $long = ($t->side ?? 'long') !== 'short';
        $dir = $long ? 1 : -1;
        $entry = (float) $t->entry_price;
        $exit = ! $open && is_numeric($t->exit_price ?? null) ? (float) $t->exit_price : null;
        $now = $open ? ($path['price'] ?? null) : null;
        $dec = $candles === [] ? TradeText::priceDecimals($entry) : self::decimals($candles);
        $px = fn (float $v) => number_format($v, $dec, ',', '.');
        $m = self::money($module, $t);
        $snap = $full ? TradeConfigView::decode($t->config_snapshot ?? null) : [];
        $moves = $full ? ($path['moves'] ?? []) : [];
        $sl0 = $full ? self::initialSl($module, $t) : null;
        if ($sl0 === null && in_array('volatility', array_column($moves, 'why'), true)) {
            $sl0 = $moves[0]['old'];   // Paper ensanchado por volatilidad: el SL con que abrió solo quedó en los movimientos
        }
        // p194: el trailing pudo subir el SL y cerrar antes de que se guardara: si salió a mejor precio que el último SL
        // guardado, el último escalón es el precio de salida
        $slSaved = (float) $t->sl;
        $investor = ! $full && $module === 'real';
        $slJump = ($full || $investor) && $exit !== null && ($t->exit_reason ?? '') === 'trailing_stop' && $dir * ($exit - $slSaved) > $slSaved * 1e-4;
        if ($slJump) {
            $t = clone $t;
            $t->sl = $exit;
        }
        $r = $sl0 !== null && abs($entry - $sl0) > 0 ? abs($entry - $sl0) : null;
        $pct = fn (float $p) => $dir * ($p - $entry) / $entry * 100;
        // En R para administración; en % para los demás (con R se deduce el SL)
        $unit = fn (?float $p, ?float $asR = null) => $p === null ? null : ($r !== null
            ? self::signed($asR ?? $dir * ($p - $entry) / $r, 1) . ' R' : self::signed($pct($p), 1) . ' %');

        // mejor y peor momento (incluyen la entrada y la salida)
        $ext = $path['extremes'] ?? null;
        $end = $exit ?? $now;
        $best = $worst = null;
        if ($ext) {
            [$hi, $lo] = [$ext['high'], $ext['low']];
            [$best, $worst] = $long ? [$hi, $lo] : [$lo, $hi];
            $endT = $open ? null : self::epoch($t->exit_time ?? $t->entry_time);
            if ($end !== null && $dir * ($end - $best[1]) > 0) {
                $best = [$endT ?? $best[0], $end];
            }
            if ($end !== null && $dir * ($end - $worst[1]) < 0) {
                $worst = [$endT ?? $worst[0], $end];
            }
        }
        // resultado de toda la operación (con el TP1 parcial) en R; sin datos, por el precio de salida
        $resR = $r !== null && ! $open && $m['gross'] !== null && $m['size'] > 0 ? $m['gross'] / ($m['size'] * $r) : null;

        $entryBar = self::barAt($candles, self::epoch($t->entry_time)) ?? ($candles[0][0] ?? null);
        $exitBar = $exit === null ? null : self::barAt($candles, self::epoch($t->exit_time));
        $stairs = self::staircase($candles, $entryBar, $sl0, $moves);
        if ($slJump && $exitBar !== null) {
            $steps = array_column($stairs['steps'] ?: [[$entryBar, $slSaved]], 1, 0);
            $steps[$exitBar] = $exit;
            $stairs['steps'] = array_map(fn ($k, $v) => [$k, $v], array_keys($steps), $steps);
        }
        $marks = [['kind' => 'entry', 'time' => $entryBar, 'text' => 'Entrada']];
        $far = fn (?array $x, int $sign) => $x && round($sign * ($r !== null ? $dir * ($x[1] - $entry) / $r : $pct($x[1])), 1) > 0;   // «0,0» no se marca
        if ($far($best, 1)) {
            $marks[] = ['kind' => 'best', 'time' => self::barAt($candles, $best[0]), 'text' => 'mejor ' . $unit($best[1])];
        }
        if ($far($worst, -1)) {
            $marks[] = ['kind' => 'worst', 'time' => self::barAt($candles, $worst[0]), 'text' => 'peor ' . $unit($worst[1])];
        }
        if ($full && ! empty($t->tp1_partial_time)) {   // cerrar una parte en el TP es configuración
            $marks[] = ['kind' => 'partial', 'time' => self::barAt($candles, self::epoch($t->tp1_partial_time)), 'text' => 'cerró una parte'];
        }
        if ($exitBar !== null) {
            $marks[] = ['kind' => 'exit', 'time' => $exitBar, 'text' => 'Salida'];
        }
        $after = $path['after'] ?? null;
        if ($full && $after && $after['hit'] === 'tp') {
            $marks[] = ['kind' => 'after', 'time' => self::barAt($candles, $after['time']), 'text' => 'aquí tocaba el TP'];
        }
        $marks = array_values(array_filter($marks, fn ($x) => $x['time'] !== null));
        usort($marks, fn ($a, $b) => $a['time'] <=> $b['time']);

        $levels = [['key' => 'entry', 'label' => 'Entrada', 'price' => $entry]];
        if ($full) {
            $levels[] = ['key' => 'tp', 'label' => 'TP', 'price' => (float) $t->tp];
            $beOff = is_numeric($snap['be_pct'] ?? null) && (float) $snap['be_pct'] >= 99 && ! is_numeric($snap['signal_be_pct'] ?? null);
            $be = is_numeric($t->be_level ?? null) ? (float) $t->be_level : 0.0;
            if (! $beOff && $be > 0 && abs($be - $entry) / $entry < 0.5) {
                $levels[] = ['key' => 'be', 'label' => 'BE', 'price' => $be];
            }
            $moved = $sl0 === null || abs($sl0 - (float) $t->sl) > max(1e-9, abs($sl0) * 1e-6);
            if ($sl0 !== null && $moved) {
                $levels[] = ['key' => 'sl0', 'label' => 'SL inicial', 'price' => $sl0];
            }
            $levels[] = ['key' => 'sl', 'label' => $moved ? ($open ? 'SL ahora' : 'SL final') : 'SL', 'price' => (float) $t->sl];
        } elseif ($investor) {
            $levels[] = ['key' => 'tp', 'label' => 'TP', 'price' => (float) $t->tp];
            $levels[] = ['key' => 'sl', 'label' => 'SL', 'price' => (float) $t->sl];
        }

        return [
            'id' => (int) $t->id, 'symbol' => str_replace('USDT', '', (string) $t->symbol), 'side' => $long ? 'Compra' : 'Venta', 'long' => $long,
            'module' => $module === 'real' ? 'Real' : 'Paper', 'own' => self::TFS[$own] ?? $own,
            'own_tf' => $own,
            'strategy' => $full ? trim(explode('—', (string) $t->strategy)[0]) : null,
            'open' => $open, 'badge' => self::badge($t, $open, $end === null ? null : $unit($end, $resR), $end === null ? null : $pct($end), $m['net'], $full),
            'tf' => $tf, 'tfs' => $tfs, 'decimals' => $dec, 'candles' => array_map(fn ($c) => [$c[0], (float) $c[1], (float) $c[2], (float) $c[3], (float) $c[4], $c[5]], $candles),
            'uses_r' => $r !== null, 'ref' => $investor,
            // p197 (D-122): para calcular en vivo en el navegador; la distancia al SL (r), solo administración
            'live' => $open ? ['pair' => (string) $t->symbol, 'secs' => self::MINUTES[$tf] * 60, 'dir' => $dir, 'entry' => $entry, 'size' => self::liveSize($t), 'r' => $r] : null,
            'btc' => $btc, 'exit_bar' => $exitBar, 'entry_bar' => $entryBar, 'marks' => $marks, 'levels' => $levels, 'sl_steps' => $stairs['steps'],
            'summary' => self::summary($open, $dir, $entry, $end, $best, $unit, $resR, $r, $full ? $after : null, $full ? (string) ($t->exit_reason ?? '') : '', self::TFS[$own] ?? $own . 'm'),
            'values' => self::values($module, $t, $open, $own, $exit, $now, $sl0, $snap, $m, $path, $best, $worst, $px, $pct, $unit, $full, $moves, $stairs['whole'], $slJump),
        ];
    }

    private static function badge(object $t, bool $open, ?string $res, ?float $pct, ?float $net, bool $full): array
    {
        $good = $open ? $pct : ($net ?? $pct);
        $tone = $good === null || abs($good) < 1e-9 ? 'neutral' : ($good > 0 ? 'profit' : 'loss');
        $why = $open ? 'Abierta' : 'Cerrada' . ($full && ! empty($t->exit_reason) ? ' por ' . self::reason((string) $t->exit_reason) : '');

        return ['text' => $why . ($res !== null ? " · {$res}" : ''), 'tone' => $tone];
    }

    /** Frases del recuadro: cuánto llegó a ganar, cuánto devolvió y (administración) qué pasó después de salir. */
    private static function summary(bool $open, int $dir, float $entry, ?float $end, ?array $best, \Closure $unit, ?float $resR, ?float $r, ?array $after, string $reason, string $own): array
    {
        if ($end === null) {
            return [];
        }
        $out = [];
        $gain = $best ? $dir * ($best[1] - $entry) : 0.0;
        $final = $resR !== null && $r !== null ? $resR * $r : $dir * ($end - $entry);
        $small = $r !== null ? $gain < 0.3 * $r : $gain / $entry < 0.003;
        $verb = $open ? 'ahora va en' : 'cerró en';
        if ($best === null) {
            // sin velas de 1m no se sabe el recorrido
        } elseif ($small && $final <= 0) {
            $out[] = 'Casi no fue a favor: lo mejor fue ' . $unit($best[1]) . " y {$verb} " . $unit($end, $resR) . '.';
        } elseif ($final <= 0) {
            $out[] = 'Llegó a ganar ' . $unit($best[1]) . " y {$verb} " . $unit($end, $resR) . '.';
        } elseif ($gain > 0 && $final < $gain * 0.9) {
            $out[] = 'Llegó a ' . $unit($best[1]) . " y {$verb} " . $unit($end, $resR) . ': devolvió el ' . round(($gain - $final) / $gain * 100) . ' % de lo que llevaba ganado.';
        } else {
            $out[] = ($open ? 'Va en ' : 'Cerró en ') . $unit($end, $resR) . ', cerca de su mejor momento.';
        }
        if ($after && ! str_starts_with($reason, 'take_profit')) {
            $n = fn (int $b) => $b === 1 ? "Una vela de {$own} después" : "{$b} velas de {$own} después";
            if ($after['hit'] === 'tp') {
                $out[] = $n($after['bars']) . ' habría tocado el TP.';
            } elseif ($after['hit'] === 'sl' && $reason !== 'stop_loss') {
                $out[] = $n($after['bars']) . ' habría tocado el SL inicial: salir antes ayudó.';
            } elseif ($after['hit'] === null && $after['seen'] > 0) {
                $out[] = 'En las ' . $after['seen'] . " velas de {$own} siguientes no tocó " . ($reason === 'stop_loss' ? 'el TP.' : 'ni el TP ni el SL inicial.');
            }
        }

        return $out;
    }

    /** Lista de valores de abajo: [etiqueta, valor, tono]. */
    private static function values(string $module, object $t, bool $open, string $own, ?float $exit, ?float $now, ?float $sl0, array $snap, array $m, array $path,
                                   ?array $best, ?array $worst, \Closure $px, \Closure $pct, \Closure $unit, bool $full, array $moves, bool $whole, bool $slJump): array
    {
        $time = fn ($v) => (new \DateTimeImmutable((string) $v, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('America/Bogota'))->format('d/m/Y H:i');
        $p = fn (float $v) => self::signed($v, 1) . ' %';
        $tone = fn (?float $v) => $v === null || abs($v) < 1e-9 ? '' : ($v > 0 ? 'profit' : 'loss');
        $usd = fn (float $v) => ($v < 0 ? '−' : '+') . '$' . number_format(abs($v), 2, ',', '.');
        $out = [['Entrada', $px((float) $t->entry_price) . ' · ' . $time($t->entry_time), '']];
        $out[] = $open ? ['Precio ahora', $now === null ? '—' : $px($now) . ' (' . $p($pct($now)) . ')', $now === null ? '' : $tone($pct($now))]
            : ['Salida', ($exit === null ? '—' : $px($exit)) . ($t->exit_time ? ' · ' . $time($t->exit_time) : ''), ''];
        $out[] = [$open ? 'Lleva abierta' : 'Duró', TradeConfigView::duration($t->entry_time, $open ? null : $t->exit_time) ?? '—', ''];
        $out[] = ['Lo mejor que llegó', $best ? $p($pct($best[1])) : '—', $best ? $tone($pct($best[1])) : ''];
        $out[] = ['Lo peor que llegó', $worst ? $p($pct($worst[1])) : '—', $worst ? $tone($pct($worst[1])) : ''];
        if (($path['btc'] ?? null) !== null) {
            $out[] = ['BTC en ese tiempo', $p($path['btc']), $tone($path['btc'])];
        }
        $lvl = fn (float $v) => $px($v) . ' (' . $p($pct($v)) . ')';
        if (! $full && $module === 'real') {
            array_push($out, ...self::investorValues($t, $open, $lvl, $pct, $p));
        }
        if ($full) {
            $out[] = ['SL inicial', $sl0 === null ? 'no se guardó' : $lvl($sl0), ''];
            if ($sl0 === null || abs($sl0 - (float) $t->sl) > max(1e-9, abs($sl0) * 1e-6)) {
                $out[] = [$open ? 'SL ahora' : 'SL final', $lvl((float) $t->sl) . ($slJump ? ' · según la salida' : ''), ''];
            }
            if ($moves !== []) {
                $n = count($moves);
                $out[] = ['El SL se movió', ($n === 1 ? '1 vez · ' : "{$n} veces · último ") . $time('@' . $moves[$n - 1]['t']) . ($whole ? '' : ' · antes hubo otros sin guardar'), ''];
            }
            $out[] = ['TP', $lvl((float) $t->tp), ''];
            $be = is_numeric($t->be_level ?? null) ? (float) $t->be_level : 0.0;
            $beOff = $be <= 0 || abs($be - (float) $t->entry_price) / (float) $t->entry_price >= 0.5;
            $out[] = ['Break-even', $beOff ? 'no usa' : $px($be) . (! empty($t->be_activated) ? ' · activado' : ' · sin activar'), ''];
            $num = fn ($v, int $d = 2) => rtrim(rtrim(number_format((float) $v, $d, ',', ''), '0'), ',');
            if (is_numeric($snap['risk_per_trade_pct'] ?? null)) {
                $mult = $snap['size_light_mult'] ?? null;   // p186: solo Real
                $out[] = ['Riesgo', $num($snap['risk_per_trade_pct']) . ' %' . (is_numeric($mult) ? ' · semáforo ×' . $num($mult) : ''), ''];
            }
            $regime = ['TRENDING' => 'Tendencia', 'RANGING' => 'Lateral', 'VOLATILE' => 'Volátil'][strtoupper((string) ($t->regime ?? ''))] ?? null;
            if ($regime) {
                $out[] = ['Mercado al entrar', $regime, ''];
            }
            if ($module === 'real' && is_numeric($t->entry_price_signal ?? null) && (float) $t->entry_price_signal > 0) {
                $out[] = ['Señal → entrada', $px((float) $t->entry_price_signal) . ' → ' . $px((float) $t->entry_price), ''];
            }
        }
        if (! $open) {
            if ($m['gross'] !== null) {
                $out[] = ['Antes de costos', $usd($m['gross']), $tone($m['gross'])];
            }
            $out[] = ['Comisión', $usd(-$m['commission']), ''];
            if (abs($m['funding']) >= 0.005) {
                $out[] = ['Funding', $usd(-$m['funding']), ''];
            }
            if ($m['net'] !== null) {
                $out[] = ['Resultado neto', $usd($m['net']), $tone($m['net'])];
            }
        }

        return $out;
    }

    /** p213 (D-139): lo que el inversionista ve además en Real. El SL ya cuenta como protección si deja más que las comisiones. */
    private static function investorValues(object $t, bool $open, \Closure $lvl, \Closure $pct, \Closure $p): array
    {
        $out = [['TP', $lvl((float) $t->tp), ''], ['SL', $lvl((float) $t->sl), '']];
        $kept = $pct((float) $t->sl);
        if ($open && $kept >= self::PROTECTED_PCT) {
            $out[] = ['Ganancia protegida', 'si se devuelve, cierra cerca de ' . $p($kept), 'profit'];
        }
        $snap = TradeConfigView::decode($t->config_snapshot ?? null);
        $light = SizeLight::tradeTag($snap);
        if ($light) {
            $out[] = ['Semáforo al abrir', "{$light[0]} {$light[1]}", ''];
        }
        if (is_numeric($snap['risk_per_trade_pct'] ?? null)) {
            $out[] = ['Riesgo usado', SizeLight::num((float) $snap['risk_per_trade_pct']) . ' % de la cuenta', ''];
        }
        if (! $open) {
            $out[] = ['Por qué cerró', TradeText::exit($t->exit_reason ?? null), ''];
        }

        return $out;
    }

    public static function reason(string $r): string
    {
        return ['stop_loss' => 'stop loss', 'break_even' => 'break-even', 'trailing_stop' => 'trailing', 'take_profit_1' => 'take profit',
                'opposite_signal' => 'señal contraria', 'time_exit' => 'tiempo máximo', 'time_exit_profit' => 'tiempo máximo en ganancia',
                'manual_close' => 'cierre manual', 'volatility_protection' => 'volatilidad'][$r] ?? str_replace('_', ' ', $r);
    }

    /** Decimales de la moneda, según sus velas (máximo 8; sin velas, 2). */
    public static function decimals(array $candles): int
    {
        $d = 0;
        foreach (array_slice($candles, -200) as $c) {
            $s = rtrim((string) $c[4], '0');
            $d = max($d, ($pos = strpos($s, '.')) === false ? 0 : strlen($s) - $pos - 1);
        }

        return $candles === [] ? 2 : min(8, $d);
    }

    public static function signed(float $v, int $d): string
    {
        $v = round($v, $d);

        return ($v < 0 ? '−' : ($v > 0 ? '+' : '')) . number_format(abs($v), $d, ',', '.');
    }

    /** Hora de la base (sin zona, en UTC) → segundos. */
    public static function epoch(mixed $v): int
    {
        return (new \DateTimeImmutable((string) $v, new \DateTimeZone('UTC')))->getTimestamp();
    }
}
