<?php

namespace App\Services;

use App\Models\ParamSearchRun;
use App\Support\SearchPeriodLabels;
use App\Support\SearchResultSummary;

/**
 * «Resultados de búsqueda» (p145, D-86, dueño 05-dic): los resultados de todas las búsquedas terminadas, juntos, para
 * comparar por estrategia, moneda y temporalidad y decidir cuál usar.
 *  - Estrategias pausadas: no aparecen (D-77).
 *  - Para cada estrategia + temporalidad + moneda cuenta solo la búsqueda MÁS RECIENTE que la probó; una fila de una
 *    búsqueda anterior se muestra solo si ninguna de sus monedas fue buscada de nuevo con esa temporalidad.
 *  - Filas como las muestra la búsqueda (ParamSearchService::displayRows: +5 %, mínimo de operaciones, se pueden crear),
 *    sin repetidas («mismo resultado»), en el orden único SearchResultSummary::compareRows.
 *  - Una fila de una búsqueda por temporalidad puede tener varias monedas: se muestra entera (métricas combinadas).
 */
class SearchResultsBoard
{
    /** Antigüedad de la búsqueda (días) para la bandera: < 30 vigente, 30–90 conviene rebuscar, > 90 vencida. */
    public const FRESH_DAYS = 30;
    public const STALE_DAYS = 90;

    public function __construct(private readonly ParamSearchService $service)
    {
    }

    /**
     * @param array{strategy?: ?int, symbol?: ?string, interval?: ?string} $filters
     * @return array{rows: list<array>, strategies: array<int,string>, symbols: list<string>, intervals: list<string>}
     */
    public function rows(array $filters): array
    {
        $runs = ParamSearchRun::with('strategy:id,name,active,code,config,updated_at')
            ->where('status', 'done')
            ->whereHas('strategy', fn ($q) => $q->where('active', true))
            ->orderByDesc('id')->get();
        // p147: búsquedas que se están rebuscando ahora (la rebúsqueda está en cola o en curso)
        $rerunning = ParamSearchRun::whereIn('status', ParamSearchRun::ACTIVE)->whereNotNull('replaces_run_id')
            ->pluck('id', 'replaces_run_id')->all();
        $plain = [];
        foreach ($runs as $run) {
            $at = $run->finished_at ?? $run->created_at;
            $res = (array) $run->results;   // p148: una sola decodificación del JSON por búsqueda
            $wanted = ! ($filters['strategy'] ?? null) || (int) $filters['strategy'] === (int) $run->strategy_id;
            $plain[] = [
                'id' => $run->id, 'strategy_id' => $run->strategy_id, 'strategy' => $run->strategy->name,
                'intervals' => (array) $run->intervals, 'search_symbols' => (array) $run->search_symbols,
                'at' => $at?->toIso8601String(), 'mode' => $run->mode, 'outdated' => $run->isOutdated(),
                'rerun_by' => $rerunning[$run->id] ?? null,
                'months' => count($res['months'] ?? []) ?: 24, 'version' => (int) ($res['version'] ?? 1),
                // C6-04: fechas reales de los 24 meses y de cada tramo; p130: parámetros de la estrategia cambiados después
                'period' => SearchPeriodLabels::build($res['period'] ?? null),
                'changed' => $run->strategy_config !== null
                    ? SearchResultSummary::changedParams((array) $run->strategy_config, (array) ($run->strategy->config ?? []))
                    : ($run->strategy->updated_at && $run->created_at && $run->strategy->updated_at->gt($run->created_at)
                        ? ['la estrategia se editó después de esta búsqueda'] : []),
                // las filas solo de las búsquedas que se van a mostrar (las demás solo cuentan para «la más reciente»)
                'rows' => $wanted ? $this->service->displayRows($run, 'survivors') : [],
            ];
        }

        return self::assemble($plain, $filters, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }

    /**
     * Arma la pantalla con búsquedas ya leídas (sin base: se prueba sola). $runs de la más nueva a la más vieja.
     * @param list<array> $runs
     */
    public static function assemble(array $runs, array $filters, \DateTimeImmutable $now): array
    {
        $owner = [];      // "estrategia|temporalidad|moneda" => búsqueda más reciente que la probó
        foreach ($runs as $run) {
            foreach ($run['intervals'] as $iv) {
                foreach ($run['search_symbols'] as $sym) {
                    $owner["{$run['strategy_id']}|{$iv}|{$sym}"] ??= $run['id'];
                }
            }
        }
        $all = [];
        $strategies = [];
        foreach ($runs as $run) {
            $strategies[$run['strategy_id']] = $run['strategy'];
            if (($filters['strategy'] ?? null) && (int) $filters['strategy'] !== (int) $run['strategy_id']) {
                continue;
            }
            $age = $run['at'] ? max(0, (int) floor(($now->getTimestamp() - (new \DateTimeImmutable($run['at']))->getTimestamp()) / 86400)) : null;
            foreach ($run['rows'] as $row) {
                if (empty($row['creatable'])) {
                    continue;
                }
                $coins = ($row['symbol'] ?? null) !== null ? [(string) $row['symbol']] : array_values((array) ($row['survivors'] ?? []));
                $newest = $coins !== [];
                foreach ($coins as $c) {
                    $newest = $newest && ($owner["{$run['strategy_id']}|{$row['interval']}|{$c}"] ?? null) === $run['id'];
                }
                if (! $newest) {
                    continue;   // una búsqueda más reciente volvió a probar esa moneda con esa temporalidad
                }
                $all[] = $row + [
                    'coins'       => $coins,
                    'run_id'      => $run['id'],
                    'run_at'      => $run['at'],
                    'age_days'    => $age,
                    'age'         => $age === null ? null : ($age < self::FRESH_DAYS ? 'fresh' : ($age <= self::STALE_DAYS ? 'aging' : 'stale')),
                    'strategy_id' => $run['strategy_id'],
                    'strategy'    => $run['strategy'],
                    'run_mode'    => $run['mode'],
                    'months'      => $run['months'],
                    'version'     => $run['version'],
                    'outdated'    => $run['outdated'],
                    'period'      => $run['period'] ?? null,
                    'changed'     => $run['changed'] ?? [],
                    // p147: ↻ Rebuscar desde 1 mes; rerun_by = la rebúsqueda en curso de esta búsqueda
                    'can_rerun'   => $age !== null && $age >= self::FRESH_DAYS,   // = ParamSearchService::RERUN_AFTER_DAYS
                    'rerun_by'    => $run['rerun_by'] ?? null,
                ];
            }
        }

        $symbols = array_values(array_unique(array_merge([], ...array_map(fn ($r) => $r['coins'], $all))));
        sort($symbols);
        $intervals = array_values(array_unique(array_map(fn ($r) => (string) $r['interval'], $all)));
        $rows = array_values(array_filter($all, fn ($r) => (! ($filters['symbol'] ?? null) || in_array($filters['symbol'], $r['coins'], true))
            && (! ($filters['interval'] ?? null) || (string) $r['interval'] === (string) $filters['interval'])));
        usort($rows, [SearchResultSummary::class, 'compareRows']);

        // Sin repetidas: el mismo resultado (misma estrategia, temporalidad, métricas y monedas) una sola vez
        $seen = [];
        $out = [];
        foreach ($rows as $r) {
            $key = $r['strategy_id'] . '|' . SearchResultSummary::sameResultKey($r, $r['summary']);
            if (isset($seen[$key])) {
                $out[$seen[$key]]['dups'][] = $r['id'];
                continue;
            }
            $seen[$key] = count($out);
            $out[] = $r + ['dups' => []];
        }
        asort($strategies);

        return ['rows' => $out, 'strategies' => $strategies, 'symbols' => $symbols, 'intervals' => $intervals];
    }
}
