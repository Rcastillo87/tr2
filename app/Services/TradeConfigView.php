<?php

namespace App\Services;

use App\Models\Backtest;
use Illuminate\Support\Facades\DB;

/**
 * p173 (dueño 20-dic, D-104): datos de la ventana «Configuración usada al abrir» de una operación de Paper o de Real
 * (solo admin; la autorización la hace el controlador). Solo lectura: la operación, su copia congelada
 * (config_snapshot), la config viva del Historial (para mostrar qué cambió después) y la tarjeta del backtest de origen
 * (estrellas, etiquetas, Edge, racha: SavedBacktests::cardFor, la misma del Historial).
 */
final class TradeConfigView
{
    public const TABLES = ['paper' => 'paper_trades', 'real' => 'real_trades'];

    /** Claves de la copia que no se comparan: el código y los niveles de la señal cambian sin que cambie la config. */
    public const DIFF_SKIP = ['strategy_code', 'signal_be_pct', 'signal_sl_pct', 'signal_tp_pct', 'strategy_config'];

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

        return [
            'trade' => $trade, 'module' => $module, 'snapshot' => $snapshot, 'snapshot_missing' => $missing,
            'config' => $config, 'card' => $card, 'backtest_id' => $backtest?->id,
            'diff' => $missing ? [] : self::diff($snapshot, $current),
        ];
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
