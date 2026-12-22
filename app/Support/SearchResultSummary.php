<?php

namespace App\Support;

/**
 * Resultados de la búsqueda (p130):
 *  - compareRows / sameResultKey: orden único y «mismo resultado» de «Resultados de búsqueda» (p145).
 *  - emptyReason: por qué no se encontró nada, con el motivo más frecuente de las que más se acercaron (decisión del
 *    dueño 30-nov: en diario se mantiene el mínimo de 30 operaciones y se explica); p149: en el aviso al terminar.
 *  - changedParams: parámetros propios de la estrategia que cambiaron desde la búsqueda (la búsqueda guarda los suyos
 *    desde p130; antes la estrategia se podía editar después y el backtest creado no coincidía).
 * Puro (sin Laravel): tests/Forensic/search_result_summary_test.php.
 */
final class SearchResultSummary
{
    public const MIN_TRADES = 45;   // D-89 (antes 30) = ParamSearchService::MIN_TRADES = MIN_TRADES de param_search.py

    /** Claves que no son parámetros de la estrategia (las pone la pantalla de backtest o la búsqueda). */
    private const NOT_PARAMS = ['strategy_code', 'symbol', 'interval', 'start_date', 'end_date'];

    /**
     * Un solo orden para los resultados de búsqueda (y el Historial). p176 (D-107, dueño 22-dic): primero la que MÁS
     * ganó en la Prueba final (los meses más recientes, que no eligieron ni validaron); empates: retorno total ↓,
     * estrellas ↓, consistencia ↓, caída máxima ↑ (flotante). Medido el 22-dic: eligiendo como el 1-jun-2026, las 5 de
     * arriba por Prueba final siguieron ganando el 67 % de las veces (+5,1 % típico jun→dic) contra 56 % (+3,3 %) del
     * orden anterior (gana la Prueba final → retorno total: el retorno total premia a las suertudas del pasado lejano).
     * Sin Prueba final (búsquedas muy viejas): al final. Antes: p150 (gana la Prueba final → retorno), p145.
     * Para usort con filas que traen 'summary' (y 'test' de la búsqueda).
     */
    public static function compareRows(array $a, array $b): int
    {
        $k = fn (array $r) => [
            is_numeric($r['test']['ret'] ?? null) ? (float) $r['test']['ret'] : -INF,
            (float) ($r['summary']['total_return_pct'] ?? -INF),
            (float) ($r['summary']['rating'] ?? -INF),
            (float) ($r['summary']['consist_pct'] ?? -INF),
            -(float) ($r['summary']['max_drawdown_floating_pct'] ?? $r['summary']['max_drawdown_pct'] ?? INF),
        ];

        return $k($b) <=> $k($a);
    }

    /**
     * Clave de «mismo resultado», igual que la pantalla de resultados (p145: param-search/board, SearchResultsBoard): temporalidad,
     * retorno, operaciones, consistencia, profit factor, caída máxima y monedas que quedan. $summary = summarize() con las
     * monedas con que se muestra la fila.
     */
    public static function sameResultKey(array $row, array $summary): string
    {
        $survivors = $row['survivors'] ?? array_keys((array) ($row['symbols'] ?? []));

        return json_encode([(string) ($row['interval'] ?? ''), $summary['total_return_pct'] ?? null, $summary['total_trades'] ?? null,
            $summary['consist_pct'] ?? null, $summary['profit_factor'] ?? null, $summary['max_drawdown_pct'] ?? null,
            implode(',', array_map('strval', (array) $survivors))]);
    }

    /**
     * Motivo de una búsqueda terminada sin nada que mostrar. $rowsBeforeFilter: filas que ganaron en los dos tramos
     * (antes del mínimo de retorno, +16 %). null si hubo algo que mostrar.
     */
    public static function emptyReason(array $results, int $rowsBeforeFilter, int $shown): ?string
    {
        if ($shown > 0) {
            return null;
        }
        if ($rowsBeforeFilter > 0) {
            return "{$rowsBeforeFilter} ganan en los dos tramos, pero ninguna llega a +16 % en 24 meses";
        }
        $near = [];
        foreach ((array) ($results['near'] ?? []) as $k => $v) {
            // por moneda: {moneda: [..]}; por temporalidad: [..]
            foreach (is_array($v) && array_is_list($v) && ! isset($v['why']) ? $v : [$v] as $item) {
                if (is_array($item) && isset($item['why'])) {
                    $near[] = $item;
                }
            }
        }
        if ($near === []) {
            return 'Ninguna configuración ganó en los dos tramos';
        }
        $few = array_values(array_filter($near, fn ($i) => str_starts_with((string) $i['why'], 'solo ')));
        $lose = count(array_filter($near, fn ($i) => str_starts_with((string) $i['why'], 'pierde en los primeros')));
        $val = count(array_filter($near, fn ($i) => str_contains((string) $i['why'], 'pierde en la validación')));
        if (count($few) >= max($lose, $val, 1) && count($few) * 2 >= count($near)) {
            $ns = array_map(fn ($i) => (int) ($i['n'] ?? 0), $few);
            $avg = (int) round(array_sum($ns) / count($ns));

            return 'Ninguna configuración llegó a ' . self::MIN_TRADES . " operaciones en 24 meses (media {$avg})."
                . ' Hacen falta ' . self::MIN_TRADES . ' para no confundir suerte con estrategia';
        }
        if ($val + $lose === 0) {   // por temporalidad: «gana en 2 de 5 monedas (necesita 4)»
            return 'La que más se acercó: ' . $near[0]['why'];
        }
        if ($val > $lose) {
            return 'Las que más se acercaron ganan al principio pero pierden en la validación';
        }

        return 'Las que más se acercaron pierden en los primeros meses';
    }

    /**
     * Parámetros propios de la estrategia distintos entre la búsqueda ($snapshot) y hoy ($current), como
     * ["slow_period 22.2 → 21", ...]. [] si son iguales o si la búsqueda no los guardó (anterior a p130).
     */
    public static function changedParams(?array $snapshot, ?array $current, int $limit = 3): array
    {
        if ($snapshot === null) {
            return [];
        }
        $current ??= [];
        $keys = array_values(array_diff(array_unique(array_merge(array_keys($snapshot), array_keys($current))), self::NOT_PARAMS));
        sort($keys);
        $out = [];
        foreach ($keys as $k) {
            $a = $snapshot[$k] ?? null;
            $b = $current[$k] ?? null;
            if (self::norm($a) !== self::norm($b)) {
                $out[] = $k . ' ' . self::show($a) . ' → ' . self::show($b);
            }
        }
        if (count($out) > $limit) {
            $more = count($out) - $limit;
            $out = array_slice($out, 0, $limit);
            $out[] = "y {$more} más";
        }

        return $out;
    }

    private static function norm(mixed $v): string
    {
        if (is_int($v) || is_float($v)) {
            return 'n:' . rtrim(rtrim(sprintf('%.10F', (float) $v), '0'), '.');
        }
        if (is_string($v) && is_numeric($v)) {
            return 'n:' . rtrim(rtrim(sprintf('%.10F', (float) $v), '0'), '.');
        }

        return json_encode($v);
    }

    private static function show(mixed $v): string
    {
        if ($v === null) {
            return '—';
        }
        if (is_bool($v)) {
            return $v ? 'sí' : 'no';
        }

        return is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE);
    }
}
