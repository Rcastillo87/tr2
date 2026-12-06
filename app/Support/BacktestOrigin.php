<?php

namespace App\Support;

/**
 * Origen de un backtest (RQ-01.3): cómo nació el registro, fijado una sola vez al crearlo.
 *  - manual: botón Guardar de la pantalla de backtesting.
 *  - search: «Crear en historial» desde una búsqueda de parámetros; origin_meta guarda una foto de la búsqueda
 *    (sin FK: sobrevive aunque la búsqueda se borre).
 *  - null: backtest anterior a p50 sin rastro recuperable («Origen no registrado»).
 * El origen «search» solo llega por un atributo interno de la petición (lo pone BacktestFromSearch), nunca por un
 * campo del formulario: el navegador no puede declararlo.
 */
final class BacktestOrigin
{
    public const MANUAL = 'manual';
    public const SEARCH = 'search';

    /** Clave del atributo interno de la petición (Request::$attributes, no Request::input). */
    public const REQUEST_ATTRIBUTE = 'tr2.backtest_origin';

    private const SEARCH_KEYS = ['run_id', 'row_id', 'focus', 'mode', 'symbols_mode', 'search_at', 'snapshot'];

    /**
     * Foto de la búsqueda para un backtest creado desde ella. p146 (D-86): $snapshot = lo que la búsqueda mostraba de esa
     * configuración (estrategia, temporalidad, monedas, métricas y etiquetas), para que el origen se entienda aunque la
     * búsqueda o ese resultado se borren después.
     */
    public static function fromSearch(int $runId, string $rowId, ?string $focus, ?string $mode, string $symbolsMode,
                                      ?string $searchAt, ?array $snapshot = null): array
    {
        return [
            'run_id'       => $runId,
            'row_id'       => $rowId,
            'focus'        => $focus,
            'mode'         => $mode,
            'symbols_mode' => $symbolsMode,
            'search_at'    => $searchAt,
            'snapshot'     => $snapshot,
        ];
    }

    /** p146: foto de una fila tal como la mostraba la búsqueda (summary = summarize() con sus monedas). */
    public static function snapshot(?string $strategy, string $interval, array $symbols, array $summary, array $labels): array
    {
        $m = array_intersect_key($summary, array_flip(['total_return_pct', 'consist_pct', 'profit_factor', 'max_drawdown_floating_pct',
            'max_drawdown_pct', 'total_trades', 'win_rate', 'rating']));

        return ['strategy' => $strategy, 'interval' => $interval, 'symbols' => array_values($symbols), 'metrics' => $m,
                'labels' => array_values($labels)];
    }

    /**
     * Columnas origin/origin_meta para un backtest NUEVO a partir del atributo interno de la petición.
     * Sin atributo, o con uno que no es una foto de búsqueda válida: manual.
     *
     * @return array{origin: string, origin_meta: ?array}
     */
    public static function forNewBacktest(mixed $attribute): array
    {
        if (is_array($attribute) && is_int($attribute['run_id'] ?? null) && $attribute['run_id'] > 0
            && is_string($attribute['row_id'] ?? null) && $attribute['row_id'] !== '') {
            $meta = array_intersect_key($attribute, array_flip(self::SEARCH_KEYS));
            $meta['created_at'] = gmdate('Y-m-d\TH:i:sP');

            return ['origin' => self::SEARCH, 'origin_meta' => $meta];
        }

        return ['origin' => self::MANUAL, 'origin_meta' => null];
    }

    /** Texto para la pantalla. */
    public static function describe(?string $origin, ?array $meta): string
    {
        if ($origin === self::MANUAL) {
            return 'Manual (pantalla de backtesting)';
        }
        if ($origin !== self::SEARCH) {
            return 'Origen no registrado';
        }
        $parts = ['Búsqueda #' . ($meta['run_id'] ?? '?'), 'fila ' . ($meta['row_id'] ?? '?')];
        if (! empty($meta['focus'])) {
            $parts[] = 'foco ' . $meta['focus'];
        }
        if (! empty($meta['mode'])) {
            $parts[] = 'modo ' . $meta['mode'];
        }
        if (! empty($meta['search_at']) && strtotime((string) $meta['search_at']) !== false) {
            $parts[] = gmdate('Y-m-d', strtotime((string) $meta['search_at']));
        }

        $snap = is_array($meta['snapshot'] ?? null) ? $meta['snapshot'] : null;
        if ($snap && is_array($snap['metrics'] ?? null)) {   // p146: lo que mostraba la búsqueda al crearlo
            $m = $snap['metrics'];
            $f = fn ($v, $d = 1) => is_numeric($v) ? number_format((float) $v, $d, ',', '.') : '—';
            $parts[] = 'al crearlo: retorno ' . $f($m['total_return_pct'] ?? null) . ' % · consistencia ' . $f($m['consist_pct'] ?? null, 0)
                . ' % · PF ' . $f($m['profit_factor'] ?? null, 2) . ' · DD ' . $f($m['max_drawdown_floating_pct'] ?? $m['max_drawdown_pct'] ?? null)
                . ' % · ' . (int) ($m['total_trades'] ?? 0) . ' op.';
        }

        return implode(' · ', $parts) . (! empty($meta['recovered']) ? ' (recuperado del historial de la búsqueda)' : '');
    }
}
