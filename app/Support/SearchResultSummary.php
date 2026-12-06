<?php

namespace App\Support;

/**
 * Historial y resultados de la búsqueda (p130):
 *  - countsBySymbol: lo que se encontró, por moneda, contando SOLO lo que se muestra (D-58: +5 % en 24 meses). Antes la
 *    columna «Resultado» mostraba el conteo de la búsqueda, sin ese filtro, y no cuadraba con lo que se ve al abrirla.
 *    p136: además solo las que se pueden crear y las de «mismo resultado» una vez (como las pestañas de la pantalla).
 *  - emptyReason: por qué no se encontró nada, con el motivo más frecuente de las que más se acercaron (decisión del
 *    dueño 30-nov: en diario se mantiene el mínimo de 30 operaciones y se explica).
 *  - changedParams: parámetros propios de la estrategia que cambiaron desde la búsqueda (la búsqueda guarda los suyos
 *    desde p130; antes la estrategia se podía editar después y el backtest creado no coincidía).
 * Puro (sin Laravel): tests/Forensic/search_result_summary_test.php.
 */
final class SearchResultSummary
{
    public const MIN_TRADES = 30;

    /** Claves que no son parámetros de la estrategia (las pone la pantalla de backtest o la búsqueda). */
    private const NOT_PARAMS = ['strategy_code', 'symbol', 'interval', 'start_date', 'end_date'];

    /**
     * @param array         $rows   results['rows'] de la búsqueda
     * @param callable      $shown  fn(array $row): bool — la fila se muestra (D-58 +5 % y que se pueda crear)
     * @param callable|null $key    fn(array $row): string — filas con la misma clave dan el mismo resultado y la
     *                              pantalla las junta en una («≡ también … (mismo resultado)»): se cuentan una vez (p136)
     * @return array<string,int> moneda sin USDT => cantidad, de más a menos (empates: alfabético)
     */
    public static function countsBySymbol(array $rows, callable $shown, ?callable $key = null): array
    {
        $out = $seen = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! $shown($row)) {
                continue;
            }
            if ($key !== null) {
                $k = $key($row);
                if (isset($seen[$k])) {
                    continue;
                }
                $seen[$k] = true;
            }
            $syms = isset($row['symbol']) && $row['symbol'] !== null && $row['symbol'] !== ''
                ? [(string) $row['symbol']]
                : array_values((array) ($row['survivors'] ?? array_keys((array) ($row['symbols'] ?? []))));
            foreach (array_unique($syms) as $s) {
                $k = str_replace('USDT', '', (string) $s);
                $out[$k] = ($out[$k] ?? 0) + 1;
            }
        }
        uksort($out, fn ($a, $b) => [$out[$b], $a] <=> [$out[$a], $b]);

        return $out;
    }

    /**
     * p145 (D-86, dueño 05-dic): un solo orden para los resultados de búsqueda: retorno total ↓, consistencia ↓,
     * profit factor ↓, caída máxima ↑ (la flotante; la de cierres en búsquedas anteriores a p141) y estrellas ↓.
     * Para usort con filas que traen 'summary'.
     */
    public static function compareRows(array $a, array $b): int
    {
        $k = fn (array $r) => [
            (float) ($r['summary']['total_return_pct'] ?? -INF),
            (float) ($r['summary']['consist_pct'] ?? -INF),
            (float) ($r['summary']['profit_factor'] ?? -INF),
            -(float) ($r['summary']['max_drawdown_floating_pct'] ?? $r['summary']['max_drawdown_pct'] ?? INF),
            (float) ($r['summary']['rating'] ?? -INF),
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
     * (antes del +5 %). null si hubo algo que mostrar.
     */
    public static function emptyReason(array $results, int $rowsBeforeFilter, int $shown): ?string
    {
        if ($shown > 0) {
            return null;
        }
        if ($rowsBeforeFilter > 0) {
            return "{$rowsBeforeFilter} ganan en los dos tramos, pero ninguna llega a +5 % en 24 meses";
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
