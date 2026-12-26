<?php

namespace App\Services;

use App\Models\ParamSearchRun;
use App\Support\SearchPeriodLabels;
use App\Support\SearchResultSummary;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * «Resultados de búsqueda» (p145, D-86, dueño 05-dic): los resultados de todas las búsquedas terminadas, juntos, para
 * comparar por estrategia, moneda y temporalidad y decidir cuál usar.
 *  - Estrategias pausadas: no aparecen (D-77).
 *  - Para cada estrategia + temporalidad + moneda cuenta solo la búsqueda MÁS RECIENTE que la probó; una fila de una
 *    búsqueda anterior se muestra solo si ninguna de sus monedas fue buscada de nuevo con esa temporalidad.
 *  - Filas como las muestra la búsqueda (ParamSearchService::displayRows: mínimos de D-89, +16 % y 45 operaciones, se pueden crear),
 *    sin repetidas («mismo resultado»), en el orden único SearchResultSummary::compareRows.
 *  - Una fila de una búsqueda por temporalidad puede tener varias monedas: se muestra entera (métricas combinadas).
 *  - p204 (D-132): las filas de cada búsqueda se calculan una vez y se guardan (packs) hasta que esa búsqueda cambie; a la
 *    pantalla viaja solo lo que muestra (compact), con lo común de cada búsqueda una sola vez.
 */
class SearchResultsBoard
{
    /** Antigüedad de la búsqueda (días) para la bandera: < 30 vigente, 30–90 conviene rebuscar, > 90 vencida. */
    public const FRESH_DAYS = 30;
    public const STALE_DAYS = 90;
    /** p204: filas ya calculadas por búsqueda, en archivos (una entrada por búsqueda; las borradas se quitan). */
    private const PACK = 'board:pack:';
    private const PACK_IDS = 'board:packs';
    private const PACK_DAYS = 30;
    /** Datos de la búsqueda (no de la fila): viajan una vez por búsqueda. */
    private const RUN_FIELDS = ['run_at', 'age_days', 'age', 'strategy_id', 'strategy', 'run_mode', 'months', 'outdated', 'period',
                                'changed', 'can_rerun', 'rerun_by'];
    private const SUMMARY_FIELDS = ['rating', 'total_trades', 'win_rate', 'sharpe_ratio', 'profit_factor', 'total_return_pct',
                                    'avg_monthly_pnl', 'consist_pct', 'active_months', 'positive_active_months', 'max_drawdown_pct',
                                    'max_drawdown_floating_pct', 'loss_streak'];

    public function __construct(private readonly ParamSearchService $service)
    {
    }

    /**
     * @param array{strategy?: ?int, symbol?: ?string, interval?: ?string} $filters
     * @return array{rows: list<array>, strategies: array<int,string>, symbols: list<string>, intervals: list<string>}
     */
    public function rows(array $filters): array
    {
        // p204: sin la columna results (varios MB por búsqueda): solo se lee la de las búsquedas que cambiaron. xmin cambia
        // con cualquier escritura de la fila (también las que no tocan updated_at)
        $runs = ParamSearchRun::with('strategy:id,name,active,code,config,updated_at')
            ->select(['id', 'strategy_id', 'strategy_code_md5', 'strategy_config', 'intervals', 'search_symbols', 'mode',
                      'created_at', 'updated_at', 'finished_at'])->selectRaw('xmin::text AS row_version')
            ->where('status', 'done')
            ->whereHas('strategy', fn ($q) => $q->where('active', true))
            ->orderByDesc('id')->get();
        // p147: búsquedas que se están rebuscando ahora (la rebúsqueda está en cola o en curso)
        $rerunning = ParamSearchRun::whereIn('status', ParamSearchRun::ACTIVE)->whereNotNull('replaces_run_id')
            ->pluck('id', 'replaces_run_id')->all();
        $wanted = $runs->filter(fn (ParamSearchRun $r) => ! ($filters['strategy'] ?? null) || (int) $filters['strategy'] === (int) $r->strategy_id);
        $packs = $this->packs($wanted, $runs->pluck('id')->all());
        $created = $this->service->reconcileMany(array_map(fn (array $p) => $p['created'], $packs));
        $plain = [];
        foreach ($runs as $run) {
            $at = $run->finished_at ?? $run->created_at;
            $pack = $packs[$run->id] ?? null;   // las filas solo de las búsquedas que se van a mostrar
            $plain[] = [
                'id' => $run->id, 'strategy_id' => $run->strategy_id, 'strategy' => $run->strategy->name,
                'intervals' => (array) $run->intervals, 'search_symbols' => (array) $run->search_symbols,
                'at' => $at?->toIso8601String(), 'mode' => $run->mode, 'outdated' => $run->isOutdated(),
                'rerun_by' => $rerunning[$run->id] ?? null,
                'months' => $pack['months'] ?? 24, 'version' => $pack['version'] ?? 1,
                // C6-04: fechas reales de los 24 meses y de cada tramo; p130: parámetros de la estrategia cambiados después
                'period' => SearchPeriodLabels::build($pack['period'] ?? null),
                'changed' => $run->strategy_config !== null
                    ? SearchResultSummary::changedParams((array) $run->strategy_config, (array) ($run->strategy->config ?? []))
                    : ($run->strategy->updated_at && $run->created_at && $run->strategy->updated_at->gt($run->created_at)
                        ? ['la estrategia se editó después de esta búsqueda'] : []),
                'rows' => array_map(fn (array $r) => ['created' => self::publicState($created[$run->id][$r['id']] ?? null)] + $r, $pack['rows'] ?? []),
            ];
        }

        return self::assemble($plain, $filters, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }

    /**
     * p204: lo calculado de cada búsqueda (filas, meses, período, estados de «Crear en historial» sin conciliar).
     * @param iterable<ParamSearchRun> $runs sin la columna results  @param list<int> $alive búsquedas que siguen en la pantalla
     * @return array<int, array{rows: list<array>, created: array, months: int, version: int, period: ?array}>
     */
    private function packs(iterable $runs, array $alive): array
    {
        $cache = Cache::store('file');
        $code = self::codeVersion();
        $out = $missing = [];
        foreach ($runs as $run) {
            $sig = $code . '|' . $run->row_version . '|' . $run->updated_at?->getTimestamp();
            $hit = $cache->get(self::PACK . $run->id);
            if (is_array($hit) && ($hit['sig'] ?? null) === $sig) {
                $out[$run->id] = $hit['pack'];
            } else {
                $missing[$run->id] = $sig;
            }
        }
        foreach ($missing as $id => $sig) {   // de a una: el JSON de una búsqueda pesa varios MB
            $full = ParamSearchRun::query()->whereKey($id)->first(['id', 'results']);
            $res = (array) $full?->results;   // p148: una sola decodificación del JSON por búsqueda
            $out[$id] = [
                // las que no se pueden crear no se muestran (assemble); los estados van aparte, sin conciliar
                'rows'    => array_values(array_map(fn (array $r) => array_diff_key($r, ['created' => true]),
                    array_filter($this->service->displayRowsOf($res, []), fn (array $r) => ! empty($r['creatable'])))),
                'created' => is_array($res['created'] ?? null) ? $res['created'] : [],
                'months'  => count($res['months'] ?? []) ?: 24,
                'version' => (int) ($res['version'] ?? 1),
                'period'  => $res['period'] ?? null,
            ];
            $cache->put(self::PACK . $id, ['sig' => $sig, 'pack' => $out[$id]], now()->addDays(self::PACK_DAYS));
        }
        if ($missing !== []) {   // las búsquedas borradas o pausadas no dejan archivos
            $known = (array) $cache->get(self::PACK_IDS, []);
            foreach (array_diff($known, $alive) as $gone) {
                $cache->forget(self::PACK . $gone);
            }
            $cache->put(self::PACK_IDS, array_values(array_unique([...array_intersect($known, $alive), ...array_keys($out)])), now()->addDays(self::PACK_DAYS));
        }

        return $out;
    }

    /** Cambia cuando un parche cambia las reglas que arman las filas: lo guardado con las reglas viejas no se usa. */
    private static function codeVersion(): string
    {
        static $v = null;

        return $v ??= md5(implode('|', array_map(fn (string $c) => md5_file((new \ReflectionClass($c))->getFileName()),
            [self::class, ParamSearchService::class, SearchResultSummary::class, \App\Support\SearchLabels::class,
             \App\Support\SearchFocuses::class, \App\Helpers\RatingHelper::class])));
    }

    /**
     * p204: estados de «Crear en historial» de unas búsquedas, sin sus filas (la pantalla los consulta mientras se crean).
     * @param list<int> $runIds
     * @return array<int, array<string, array>>
     */
    public function createdStates(array $runIds): array
    {
        $raw = DB::table('param_search_runs')->whereIn('id', $runIds)->selectRaw("id, results->'created' AS created")->get()
            ->mapWithKeys(fn ($r) => [(int) $r->id => (array) json_decode((string) $r->created, true)])->all();

        return array_map(fn (array $states) => array_map(self::publicState(...), $states), $this->service->reconcileMany($raw));
    }

    /** Sin el token interno. */
    private static function publicState(?array $state): ?array
    {
        return $state === null ? null : array_diff_key($state, ['token' => true]);
    }

    /**
     * p204: lo que la pantalla usa de cada fila, sin repetir: lo común de cada búsqueda va una vez en `runs` (también los
     * parámetros iguales en todas sus filas, `cfg`) y las filas van como listas en el orden de `cols`. La pantalla las
     * vuelve a armar (unpack en param-search/board): con miles de filas, los nombres repetidos eran la mayor parte del envío.
     * @param array{rows: list<array>} $data resultado de rows()
     */
    public static function compact(array $data): array
    {
        $runs = [];
        foreach ($data['rows'] as $r) {
            $id = $r['run_id'];
            $cfg = (array) $r['cfg'];
            $runs[$id] ??= array_intersect_key($r, array_flip(self::RUN_FIELDS)) + ['cfg' => $cfg];
            foreach ($runs[$id]['cfg'] as $k => $v) {
                if (! array_key_exists($k, $cfg) || $cfg[$k] !== $v) {
                    unset($runs[$id]['cfg'][$k]);
                }
            }
        }
        $sort = array_keys($data['rows'][0]['sortv'] ?? []);
        $pick = fn (?array $from, array $keys) => array_map(fn ($k) => $from[$k] ?? null, $keys);
        $rows = [];
        foreach ($data['rows'] as $r) {
            $own = array_filter((array) $r['cfg'], fn ($k) => ! array_key_exists($k, $runs[$r['run_id']]['cfg']), ARRAY_FILTER_USE_KEY);
            $meta = array_intersect_key((array) ($r['meta'] ?? []), ['zona' => 1, 'filtro' => 1, 'stage' => 1]);
            $rows[] = [
                $r['id'], $r['run_id'], $r['interval'], $r['coins'], (object) $own,
                array_map(fn ($k) => isset($r[$k]) ? ($r[$k]['ret'] ?? null) : false, ['is', 'oos', 'test']),   // false = sin ese tramo
                $pick($r['summary'], self::SUMMARY_FIELDS), $pick($r['sortv'] ?? null, $sort),
                [$r['edge']['pct'] ?? null, $r['edge']['level'] ?? null],
                // casi siempre vacíos: solo viajan si traen algo
                (object) array_filter(['meta' => $meta, 'cross' => $r['cross'] ?? 0, 'labels' => $r['labels'] ?? [], 'focuses' => $r['focuses'] ?? [],
                    'loss_alert' => $r['loss_alert'] ?? false, 'created' => $r['created'] ?? null, 'dups' => $r['dups'] ?? [],
                    'detail' => count($r['coins']) > 1 ? ($r['detail'] ?? []) : []]),
            ];
        }
        foreach ($runs as &$run) {
            $run['cfg'] = (object) $run['cfg'];
        }

        return ['rows' => $rows, 'runs' => (object) $runs, 'cols' => ['summary' => self::SUMMARY_FIELDS, 'sortv' => $sort]] + $data;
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
