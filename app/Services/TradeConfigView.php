<?php

namespace App\Services;

use App\Models\Backtest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;

/**
 * p173 (dueño 20-dic, D-104): datos de la ventana «Configuración usada al abrir» de una operación de Paper o de Real
 * (solo admin; la autorización la hace el controlador). Solo lectura: la operación, su copia congelada
 * (config_snapshot), la config viva del Historial (para mostrar qué cambió después) y la tarjeta del backtest de origen
 * (estrellas, etiquetas, Edge, racha: SavedBacktests::cardFor, la misma del Historial).
 * p174 (D-106): diseño compacto que separa abierta (precio actual, PnL flotante, niveles de ahora, dinero hasta ahora)
 * de cerrada (resultado neto, recorrido, dinero final); niveles en precio, TP1 parcial, duración y, en Real, cuenta,
 * deslizamiento, orden y saldo. Las cuentas se leen sin sus claves (solo id, broker, tipo y nombre).
 */
final class TradeConfigView
{
    public const TABLES = ['paper' => 'paper_trades', 'real' => 'real_trades'];

    /** Claves de la copia que no se comparan: el código y los niveles de la señal cambian sin que cambie la config. */
    /** El riesgo no se compara: desde D-134 y D-135 no sale de la configuración (es el de la suscripción o el de Paper × semáforo). */
    public const DIFF_SKIP = ['risk_per_trade_pct', 'strategy_code', 'signal_be_pct', 'signal_sl_pct', 'signal_tp_pct', 'strategy_config'];

    /** Estados de una operación que todavía está en el mercado. */
    public const OPEN_STATUSES = ['open', 'pending_open', 'orphaned', 'pending_close'];

    /** @return array{trade: object, module: string, snapshot: array, snapshot_missing: bool, config: ?object, card: ?array, backtest_id: ?int, diff: array}|null */
    public static function load(string $module, int $tradeId): ?array
    {
        $table = self::TABLES[$module] ?? null;
        $trade = $table ? DB::table($table)->where('id', $tradeId)->first() : null;
        if (! $trade) {
            return null;
        }
        $config = $trade->paper_strategy_config_id
            ? DB::table('paper_strategy_configs')->where('id', $trade->paper_strategy_config_id)->first()
            : null;
        $current = self::decode($config?->params);
        $snapshot = self::decode($trade->config_snapshot ?? null);
        // Sin copia congelada (operaciones anteriores a la copia): el motor usa la config viva (COALESCE en
        // real_trading.py); la ventana la muestra y lo dice, y no hay «cambios» que mostrar
        $missing = $snapshot === [];
        if ($missing) {
            $snapshot = $current;
        }

        $card = null;
        $backtest = $config?->backtest_id ? Backtest::find($config->backtest_id) : null;
        if ($backtest) {
            $card = SavedBacktests::cardFor((array) ($backtest->metrics ?? []), (array) ($backtest->config_params ?? []),
                (array) ($backtest->symbols ?? []), (int) ($backtest->months ?? 24), (array) ($backtest->origin_meta ?? []));
        }

        $isOpen = in_array($trade->status ?? 'open', self::OPEN_STATUSES, true);
        $price = $isOpen ? self::livePrice((string) $trade->symbol) : null;
        $account = $module === 'real' && ! empty($trade->broker_account_id)
            ? DB::table('broker_accounts')->where('id', $trade->broker_account_id)->first(['id', 'broker', 'account_type', 'label'])
            : null;

        return [
            'trade' => $trade, 'module' => $module, 'snapshot' => $snapshot, 'snapshot_missing' => $missing,
            'config' => $config, 'card' => $card, 'backtest_id' => $backtest?->id,
            'diff' => $missing ? [] : self::diff($snapshot, $current),
            'is_open' => $isOpen, 'account' => $account,
            'live' => self::floating((string) $trade->side, (float) $trade->entry_price, $price, (float) ($trade->size ?? 0)),
            'original_sl' => self::originalSl($module, $trade, $snapshot),
            'duration' => self::duration($trade->entry_time ?? null, $isOpen ? null : ($trade->exit_time ?? null)),
        ];
    }

    /** Precio actual: el que publica el motor en Redis (price:SÍMBOLO); si no está, el endpoint de precios (3 s). */
    public static function livePrice(string $symbol): ?float
    {
        try {
            $p = Redis::get("price:{$symbol}");
            if (is_numeric($p) && (float) $p > 0) {
                return (float) $p;
            }
        } catch (\Throwable) {
        }
        try {
            $r = Http::withHeaders(['X-Internal-API-Key' => config('trading.python_internal_api_key')])->timeout(3)
                ->get(config('trading.python_engine_url') . '/v1/prices', ['symbols' => $symbol]);
            $p = $r->successful() ? ($r->json('prices')[$symbol] ?? null) : null;

            return is_numeric($p) && (float) $p > 0 ? (float) $p : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** PnL flotante a un precio (bruto, sin comisiones). Puro. @return array{price: float, pct: float, usdt: float}|null */
    public static function floating(string $side, float $entry, ?float $price, float $size): ?array
    {
        if ($price === null || $entry <= 0) {
            return null;
        }
        $dir = $side === 'short' ? -1 : 1;

        return ['price' => $price, 'pct' => round($dir * ($price - $entry) / $entry * 100, 2), 'usdt' => round($dir * ($price - $entry) * $size, 2)];
    }

    /**
     * SL con que abrió, si después se movió (BE o trailing): Real lo guarda (original_sl); Paper se calcula con el SL % de
     * la copia (el de la señal si lo trae), salvo que el SL se haya ensanchado por volatilidad al abrir (vol_widened: ahí no se sabe). null si no se movió.
     */
    public static function originalSl(string $module, object $t, array $snapshot): ?float
    {
        $sl = is_numeric($t->sl ?? null) ? (float) $t->sl : null;
        if ($module === 'real') {
            $o = is_numeric($t->original_sl ?? null) ? (float) $t->original_sl : null;
        } else {
            // p192: el SL de la señal (o por ATR) manda sobre el fijo, igual que al abrir (paper_trader.open_trade)
            $pct = $snapshot['signal_sl_pct'] ?? $snapshot['sl_pct'] ?? null;
            $e = (float) $t->entry_price;
            $o = ! empty($t->vol_widened) || ! is_numeric($pct) || (float) $pct <= 0 ? null
                : $e * (1 + (($t->side ?? 'long') === 'short' ? 1 : -1) * $pct / 100);
        }

        return ($o !== null && $sl !== null && abs($o - $sl) > max(1e-9, abs($sl) * 1e-6)) ? $o : null;
    }

    /**
     * Lugar (0 = SL, 100 = TP) de cada precio en la barra, para largos y cortos. Puro; null si no hay SL/TP o el precio no
     * existe. Se limita a 0–100 (un precio más allá del TP o del SL queda en el borde).
     */
    public static function trackPos(?float $sl, ?float $tp, ?float $price): ?float
    {
        if ($sl === null || $tp === null || $price === null || abs($tp - $sl) < 1e-12) {
            return null;
        }

        return round(max(0.0, min(100.0, ($price - $sl) / ($tp - $sl) * 100)), 1);
    }

    /** Precio que corresponde a un % a favor (positivo) o en contra (negativo) desde la entrada. Puro. */
    public static function priceAt(string $side, float $entry, ?float $pct): ?float
    {
        return $pct === null ? null : $entry * (1 + ($side === 'short' ? -1 : 1) * $pct / 100);
    }

    /** «12 h 05 m», «2 d 3 h», «45 m»; hasta ahora si sigue abierta. Puro salvo «ahora». */
    public static function duration(mixed $from, mixed $to = null): ?string
    {
        if (! $from) {
            return null;
        }
        $utc = new \DateTimeZone('UTC');
        $ts = fn ($v) => (new \DateTimeImmutable((string) $v, $utc))->getTimestamp();
        $mins = max(0, intdiv($ts($to ?? 'now') - $ts($from), 60));
        $d = intdiv($mins, 1440);
        $h = intdiv($mins % 1440, 60);
        $m = $mins % 60;

        return $d > 0 ? "{$d} d {$h} h" : ($h > 0 ? sprintf('%d h %02d m', $h, $m) : "{$m} m");
    }

    /** jsonb de la base (texto o arreglo) → arreglo. */
    public static function decode(mixed $v): array
    {
        if (is_array($v)) {
            return $v;
        }

        return is_string($v) && $v !== '' ? ((array) (json_decode($v, true) ?? [])) : [];
    }

    /**
     * Qué cambió en la config del Historial después de abrir: claves presentes en las dos (salvo DIFF_SKIP) y cada
     * parámetro de la estrategia (strategy_config.X). Números iguales con distinto tipo («2» y 2.0) no cuentan.
     * Puro. @return array<string, array{old: mixed, new: mixed}>
     */
    public static function diff(array $snapshot, array $current): array
    {
        if ($current === []) {
            return [];
        }
        $out = [];
        foreach ($snapshot as $k => $v) {
            if (in_array($k, self::DIFF_SKIP, true) || ! array_key_exists($k, $current)) {
                continue;
            }
            if (! self::same($v, $current[$k])) {
                $out[$k] = ['old' => $v, 'new' => $current[$k]];
            }
        }
        $s1 = (array) ($snapshot['strategy_config'] ?? []);
        $s2 = (array) ($current['strategy_config'] ?? []);
        foreach (array_unique(array_merge(array_keys($s1), array_keys($s2))) as $k) {
            if (! self::same($s1[$k] ?? null, $s2[$k] ?? null)) {
                $out["strategy_config.$k"] = ['old' => $s1[$k] ?? null, 'new' => $s2[$k] ?? null];
            }
        }

        return $out;
    }

    /** Igualdad sin las trampas de «==» en PHP 8 (null == 0, false == '0'): números por valor, lo demás estricto. */
    private static function same(mixed $a, mixed $b): bool
    {
        if (is_numeric($a) && is_numeric($b)) {
            return abs((float) $a - (float) $b) < 1e-9;
        }
        if (is_array($a) || is_array($b)) {
            return json_encode($a) === json_encode($b);
        }

        return $a === $b;
    }

    /** Valor para mostrar: números sin ceros de sobra; listas (también anidadas) en una línea. Puro. */
    public static function fmt(mixed $v): string
    {
        return match (true) {
            $v === null => '—',
            is_bool($v) => $v ? 'sí' : 'no',
            is_array($v) => array_is_list($v) && array_filter($v, 'is_array') === []
                ? implode(', ', array_map([self::class, 'fmt'], $v))
                : json_encode($v, JSON_UNESCAPED_UNICODE),
            is_numeric($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.'),
            default => (string) $v,
        };
    }
}
