<?php

namespace App\Services;

use App\Helpers\RatingHelper;
use App\Jobs\RunParamSearchJob;
use App\Models\CollectorConfig;
use App\Models\ParamSearchRun;
use App\Models\Strategy;
use App\Support\SearchFocuses;
use App\Support\SearchLabels;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Módulo "Buscar configuración": crea, cancela, depura y resume búsquedas.
 * La búsqueda en sí corre en cli/param_search.py --run-id (cola research, 1 proceso, prioridad mínima).
 */
class ParamSearchService
{
    public const INTERVALS = ['15', '60', '120', '240', 'D'];
    public const MONTHS = 24;
    public const MODES = ['interval', 'symbol'];
    /** D-45 (p93): qué SL/TP se prueban. 'fixed' = como siempre (default). */
    public const SLTPS = ['fixed' => 'Fijos (como hoy)', 'auto' => 'Automáticos', 'both' => 'Los dos y comparar'];
    /**
     * D-89 (dueño 06-dic: «no guardes búsquedas que no cumplan con estos requisitos mínimos, no editable»): solo se
     * guardan, se muestran y se pueden crear las configuraciones con +16 % o más en los 24 meses (antes +5 %, D-58) y
     * con cada moneda ganadora en 45 operaciones o más (antes 30). Iguales en cli/param_search.py.
     */
    public const MIN_TOTAL_RETURN_PCT = 16.0;
    public const MIN_TRADES = 45;
    /** p147 (D-86): ↻ Rebuscar se habilita cuando la búsqueda cumple 1 mes (la bandera deja de estar en verde). */
    public const RERUN_AFTER_DAYS = 30;
    /** Modo "por moneda": de 1 a MAX_SYMBOLS_SYMBOL_MODE monedas × todas las temporalidades con datos. */
    public const MAX_SYMBOLS_SYMBOL_MODE = 5;
    /** Tope técnico (no visible): una búsqueda nunca queda colgada. Job y cola tienen márgenes mayores. */
    public const MAX_MINUTES = 420;   // p132: por etapas (~100 pruebas por moneda y temporalidad en vez de 40)
    public const QUEUE_CONNECTION = 'redis-research';
    public const QUEUE = 'research';
    /** «Crear en historial» en curso más viejo que esto = interrumpido (espera en cola tras una búsqueda de hasta
     *  MAX_MINUTES + timeout del job de 3900 s, con margen). RQ-01.2 */
    public const CREATE_STALE_AFTER_S = 9 * 3600;
    /** Minutos estimados POR MONEDA en cada temporalidad. p150: ×1,75 (≈ 1.000 pruebas por moneda y temporalidad en vez
     *  de ≈ 600: etapa 1 con trailing, historial, sorteo y refinamiento). Es una estimación: se corrige con lo medido. */
    // p141 (S-3): 15m se simula con velas de 1m (≈ 4 veces lo que cuesta 1h por prueba, medido 05-dic)
    public const MINUTES_PER_COIN = ['15' => 9.0, '60' => 2.1, '120' => 1.4, '240' => 1.05, 'D' => 0.55];
    /** Pruebas aproximadas por moneda y temporalidad (cli/staged_search.py: etapas 1 a 3c, historial, sorteo, refinamiento). */
    public const TESTS_PER_UNIT = 1000;

    /** Monedas de Bybit activas en el collector para TODOS los intervalos pedidos. */
    public function availableSymbols(array $intervals): array
    {
        $sets = [];
        foreach ($intervals as $iv) {
            $sets[] = CollectorConfig::active()->where('broker', 'bybit')->where('interval', $iv)
                ->orderBy('symbol')->pluck('symbol')->unique()->values()->all();
        }

        return $sets ? array_values(array_intersect(...$sets)) : [];
    }

    /**
     * Temporalidades que va a probar una búsqueda. p185 (D-114): en los dos modos, las elegidas (una o varias); en
     * «separadas» (symbol) solo las elegidas donde TODAS las monedas tienen datos (sin elegir ninguna: todas las que
     * tienen datos, como antes). p146: también para avisar de los resultados anteriores antes de ejecutar.
     */
    public function plannedIntervals(string $mode, array $intervals, array $symbols): array
    {
        $intervals = array_values(array_unique(array_map('strval', $intervals)));
        if ($mode === 'interval') {
            return $intervals;
        }
        $pool = $intervals === [] ? self::INTERVALS : array_values(array_intersect(self::INTERVALS, $intervals));

        return array_values(array_filter($pool, fn ($iv) => ! array_diff($symbols, $this->availableSymbols([$iv]))));
    }

    /**
     * Crea la búsqueda y la encola (cola research: corren de a una, en orden de llegada). p185 (D-114):
     *  - mode "interval" (monedas en grupo): una o varias temporalidades; las monedas, con datos en todas ellas.
     *  - mode "symbol" (monedas separadas): de 1 a MAX_SYMBOLS_SYMBOL_MODE monedas, en las temporalidades elegidas
     *    donde todas tienen datos.
     *  - focuses: enfoques marcados (SearchFocuses); cada uno guarda sus 10 mejores con su regla.
     * Una sola búsqueda en cola o corriendo por estrategia (índice único en la base).
     *
     * @throws DomainException con un mensaje para el usuario
     */
    public function start(Strategy $strategy, string $mode, array $intervals, array $symbols, ?int $userId,
                          string $sltp = 'fixed', ?int $replacesRunId = null, array $focuses = SearchFocuses::DEFAULT): ParamSearchRun
    {
        if (! $strategy->active) {
            throw new DomainException("«{$strategy->name}» está pausada: actívala en Estrategias para buscar.");
        }
        $symbols = array_values(array_unique(array_map('strval', $symbols)));
        $intervals = array_values(array_unique(array_map('strval', $intervals)));
        if (! in_array($mode, self::MODES, true)) {
            throw new DomainException('Modo de búsqueda no válido.');
        }
        if (! array_key_exists($sltp, self::SLTPS)) {
            throw new DomainException('Opción de SL/TP no válida.');
        }
        if ($symbols === []) {
            throw new DomainException('Elige al menos una moneda.');
        }
        $clean = SearchFocuses::clean($focuses);
        if ($clean === [] || count($clean) !== count(array_unique($focuses))) {
            throw new DomainException('Marca al menos un enfoque (Edge, Consistencia, Ganancia, Win rate o Drawdown bajo).');
        }
        $focuses = $clean;
        if (array_diff($intervals, self::INTERVALS)) {
            throw new DomainException('Temporalidad no válida (15m, 1h, 2h, 4h o 1D).');
        }
        if ($mode === 'interval') {
            if ($intervals === []) {
                throw new DomainException('Elige al menos una temporalidad (15m, 1h, 2h, 4h o 1D).');
            }
            if ($missing = array_diff($symbols, $this->availableSymbols($intervals))) {
                throw new DomainException('Sin datos en ' . (count($intervals) > 1 ? 'todas esas temporalidades' : 'esa temporalidad')
                    . ': ' . implode(', ', $missing) . '.');
            }
        } else {
            if (count($symbols) > self::MAX_SYMBOLS_SYMBOL_MODE) {
                throw new DomainException('En el modo por moneda puedes elegir hasta ' . self::MAX_SYMBOLS_SYMBOL_MODE . ' monedas.');
            }
            $intervals = $this->plannedIntervals($mode, $intervals, $symbols);
            if ($intervals === []) {
                throw new DomainException('Esas monedas no tienen datos en ninguna de las temporalidades elegidas.');
            }
        }
        if (! trim((string) $strategy->code)) {
            throw new DomainException('La estrategia no tiene código.');
        }

        $this->reapStale();
        try {
            $run = ParamSearchRun::create([
                'strategy_id'        => $strategy->id,
                'user_id'            => $userId,
                'status'             => 'queued',
                'mode'               => $mode,
                'sltp'               => $sltp,
                'intervals'          => $intervals,
                'search_symbols'     => $symbols,
                'months'             => self::MONTHS,
                'replaces_run_id'    => $replacesRunId,              // p147: rebúsqueda de esa búsqueda
                'focuses'            => $focuses,                    // p185 (D-114)
            ]);
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23505') {
                throw new DomainException("«{$strategy->name}» ya tiene una búsqueda en cola o en curso.");
            }
            throw $e;
        }

        RunParamSearchJob::dispatch($run->id)->onConnection(self::QUEUE_CONNECTION)->onQueue(self::QUEUE);

        return $run;
    }

    /**
     * "Buscar en todas las estrategias": una búsqueda en cola por estrategia activa con código; corren una tras otra.
     *
     * @return array{created: array<int, string>, skipped: array<string, string>}
     */
    public function startAll(string $mode, array $intervals, array $symbols, ?int $userId, string $sltp = 'fixed',
                             array $focuses = SearchFocuses::DEFAULT): array
    {
        $created = $skipped = [];
        foreach (Strategy::where('active', true)->orderBy('name')->get() as $s) {
            try {
                $created[$this->start($s, $mode, $intervals, $symbols, $userId, $sltp, null, $focuses)->id] = $s->name;
            } catch (DomainException $e) {
                $skipped[$s->name] = $e->getMessage();
            }
        }

        return ['created' => $created, 'skipped' => $skipped];
    }

    /**
     * p147 (D-86) ↻ Rebuscar: vuelve a lanzar la configuración COMPLETA de una búsqueda terminada (estrategia, modo,
     * monedas, temporalidades y SL/TP; código y parámetros actuales de la estrategia). Al terminar bien,
     * RunParamSearchJob llama a SearchResultsCleaner::supersede: lo que sigue cumpliendo queda actualizado (con las
     * métricas nuevas), lo que no se borra con registro y lo nuevo se agrega. Si falla o se cancela, la anterior queda
     * igual. Backtests, Paper y Real no se tocan.
     *
     * @throws DomainException
     */
    public function rerun(ParamSearchRun $old, ?int $userId): ParamSearchRun
    {
        $old->loadMissing('strategy');
        $block = self::rerunBlock($old->status, ($old->finished_at ?? $old->created_at)?->toIso8601String(),
            new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        if ($block !== null) {
            throw new DomainException($block);
        }
        if (! $old->strategy) {
            throw new DomainException('La estrategia de esa búsqueda ya no existe.');
        }
        if (ParamSearchRun::where('replaces_run_id', $old->id)->whereIn('status', ParamSearchRun::ACTIVE)->exists()) {
            throw new DomainException("La búsqueda #{$old->id} ya se está rebuscando.");
        }

        // p185 (D-114): con sus enfoques; las de antes (sin enfoques) con los de siempre (Edge, Consistencia, Ganancia)
        return $this->start($old->strategy, (string) $old->mode, (array) $old->intervals, (array) $old->search_symbols, $userId,
            (string) ($old->sltp ?: 'fixed'), $old->id, (array) ($old->focuses ?: SearchFocuses::DEFAULT));
    }

    /** ¿Se puede rebuscar? null = sí; si no, el motivo (pura: se prueba sin base). */
    public static function rerunBlock(?string $status, ?string $at, \DateTimeImmutable $now): ?string
    {
        if ($status !== 'done') {
            return 'Solo se puede rebuscar una búsqueda terminada.';
        }
        $age = $at ? (int) floor(($now->getTimestamp() - (new \DateTimeImmutable($at))->getTimestamp()) / 86400) : 0;
        if ($age < self::RERUN_AFTER_DAYS) {
            $left = self::RERUN_AFTER_DAYS - max(0, $age);

            return 'Se puede rebuscar cuando la búsqueda cumpla 1 mes (falta' . ($left === 1 ? ' 1 día' : "n {$left} días") . ').';
        }

        return null;
    }

    /** En cola: se cancela al instante. Corriendo: el proceso lo lee en su próximo latido (≤ 3 s) y se detiene. */
    public function cancel(ParamSearchRun $run): void
    {
        DB::transaction(function () use ($run) {
            $run->refresh();
            if ($run->status === 'queued') {
                $run->update(['status' => 'cancelled', 'error' => 'Cancelada antes de empezar.']);
            } elseif ($run->status === 'running') {
                $run->update(['cancel_requested' => true]);
            }
        });
    }

    /** Búsquedas sin señal de vida (proceso caído por reinicio) o que nunca arrancaron: se marcan fallidas. */
    public function reapStale(): int
    {
        return DB::update(
            "UPDATE param_search_runs SET status = 'failed', finished_at = now(), updated_at = now(),
                    error = CASE WHEN status = 'running'
                                 THEN 'Sin señal de vida del proceso (reinicio del servidor, del motor o de Horizon).'
                                 ELSE 'No arrancó en 24 h: la cola de búsquedas no la tomó.' END
             WHERE (status = 'running' AND coalesce(heartbeat_at, started_at, created_at) < now() - interval '3 minutes')
                OR (status = 'queued' AND created_at < now() - interval '24 hours')"
        );
    }

    /**
     * Métricas de una fila de resultados sobre un conjunto de monedas, calculadas EXACTAMENTE como el resultado del
     * backtest (partials/results.blade.php) y lo que guarda el historial: estrellas = promedio de RatingHelper por
     * moneda; retorno y consistencia sobre la suma mensual de todas las monedas; PF global por gp/gl.
     */
    /** p173 (D-105): meses con operaciones de una moneda de la búsqueda (por índice de mes). */
    public static function activeMonths(array $s, array $months): array
    {
        $mn = $s['mn'] ?? null;

        return array_map(fn ($k) => is_array($mn) ? (int) ($mn[$k] ?? 0) > 0 : abs((float) $months[$k]) > 1e-9,
            array_combine(array_keys($months), array_keys($months)));
    }

    /** % de meses positivos sobre los meses con operaciones (D-105). */
    public static function consistency(array $months, array $active): float
    {
        $act = array_keys(array_filter($active));
        $pos = count(array_filter($act, fn ($k) => (float) ($months[$k] ?? 0) > 0));

        return $act ? round($pos / count($act) * 100, 1) : 0.0;
    }

    public function summarize(array $row, ?array $symbols = null): array
    {
        $bySymbol = $row['symbols'] ?? [];
        $symbols ??= $row['survivors'] ?? array_keys($bySymbol);   // por defecto: las monedas que sobrevivieron
        $symbols = array_values(array_intersect($symbols, array_keys($bySymbol)));

        $ratings = $sharpes = [];
        $trades = $wins = 0;
        $gp = $gl = 0.0;
        $dd = $ddf = 0.0;
        $monthly = $activeAll = [];
        foreach ($symbols as $sym) {
            $s = $bySymbol[$sym];
            $months = array_map(fn ($v) => (float) ($v ?? 0), $s['m'] ?? []);
            $avg = count($months) ? array_sum($months) / count($months) : 0.0;
            // p173 (D-105): consistencia sobre los meses con operaciones ('mn' = operaciones por mes, desde p173;
            // búsquedas anteriores: un mes con retorno 0 se toma como sin operaciones)
            $active = self::activeMonths($s, $months);
            $consist = self::consistency($months, $active);
            foreach ($active as $k => $a) {
                $activeAll[$k] = ($activeAll[$k] ?? false) || $a;
            }
            // D-70: fórmula única (PF, retorno ÷ caída, meses positivos, caída máxima; topes por pocas operaciones)
            $pfS = isset($s['pf']) && is_numeric($s['pf']) && (float) $s['pf'] < 999 ? (float) $s['pf'] : null;
            $ratings[] = RatingHelper::calculate($pfS, (float) ($s['ret'] ?? 0),
                isset($s['dd']) && is_numeric($s['dd']) ? (float) $s['dd'] : null, $consist, (int) ($s['n'] ?? 0));
            $sharpes[] = (float) ($s['sharpe'] ?? 0);
            $trades += (int) ($s['n'] ?? 0);
            $wins += (int) ($s['wins'] ?? 0);
            $gp += (float) ($s['gp'] ?? 0);
            $gl += (float) ($s['gl'] ?? 0);
            $dd = max($dd, (float) ($s['dd'] ?? 0));
            // p141 (D-2): caída flotante (con la operación abierta); las búsquedas anteriores solo guardaban la de cierres
            $ddf = max($ddf, (float) ($s['ddf'] ?? $s['dd'] ?? 0));
            foreach ($months as $k => $v) {
                $monthly[$k] = ($monthly[$k] ?? 0.0) + $v;
            }
        }
        $n = count($symbols);
        // p173 (D-105): un mes cuenta si operó alguna moneda; es positivo si la suma de las monedas es > 0
        $activeKeys = array_keys(array_filter($activeAll));
        $positive = count(array_filter($activeKeys, fn ($k) => ($monthly[$k] ?? 0) > 0));
        $activeMonthsCount = count($activeKeys);

        ksort($monthly);   // p139: en orden de mes para la racha de meses en negativo

        return [
            'symbols'          => $symbols,
            'rating'           => $n ? round(array_sum($ratings) / $n, 1) : 0.0,
            'total_trades'     => $trades,
            'win_rate'         => $trades ? round($wins / $trades * 100, 2) : 0.0,
            'sharpe_ratio'     => $n ? round(array_sum($sharpes) / $n, 2) : 0.0,
            'profit_factor'    => $gl > 0 ? round($gp / $gl, 2) : ($gp > 0 ? 999.99 : 0.0),
            'total_return_pct' => round(array_sum($monthly), 2),
            'avg_monthly_pnl'  => $monthly ? round(array_sum($monthly) / count($monthly), 2) : 0.0,
            'consist_pct'      => $activeMonthsCount ? round($positive / $activeMonthsCount * 100, 1) : 0.0,
            'active_months'    => $activeMonthsCount,
            'positive_active_months' => $positive,
            'max_drawdown_pct' => round($dd, 2),
            'max_drawdown_floating_pct' => round($ddf, 2),
            // p139 (D-80): racha más larga de meses seguidos en negativo (suma de las monedas), para la alerta
            'loss_streak'      => SearchLabels::lossStreak($monthly),
            'winners'          => array_values(array_filter($symbols, fn ($s) => (float) ($bySymbol[$s]['ret'] ?? 0) > 0)),
        ];
    }

    /** D-58: un resumen (summarize) llega al retorno total mínimo de los 24 meses. */
    public static function passesMinReturn(array $summary): bool
    {
        return (float) ($summary['total_return_pct'] ?? 0) >= self::MIN_TOTAL_RETURN_PCT;
    }

    /**
     * D-89: cada moneda ganadora (survivors) tiene MIN_TRADES operaciones o más en los 24 meses. Las búsquedas nuevas ya
     * lo cumplen (el motor no acepta una moneda con menos); las anteriores pudieron ganar con 30.
     */
    public static function passesMinTrades(array $row): bool
    {
        foreach ((array) ($row['survivors'] ?? []) as $sym) {
            if ((int) ($row['symbols'][$sym]['n'] ?? 0) < self::MIN_TRADES) {
                return false;
            }
        }

        return true;
    }

    /** D-89: retorno mínimo (resumen con las monedas con que se muestra) y operaciones mínimas de cada moneda ganadora. */
    public function meetsMinimums(array $row): bool
    {
        // p185 (D-114): las que escogió Win rate o Drawdown bajo no piden el +16 % (sí PF ≥ 1,2)
        $summary = $this->summarize($row, self::rowSymbols($row));

        return (self::passesMinReturn($summary) || SearchFocuses::relaxed($summary, $row)) && self::passesMinTrades($row);
    }

    /**
     * D-89 (p153): ids de las filas de un JSON de resultados que no llegan a los mínimos (las guardadas por búsquedas
     * anteriores con +5 % y 30 operaciones). Pura: se prueba sin base.
     * @return list<string>
     */
    public function belowMinimums(array $results): array
    {
        $ids = [];
        foreach ((array) ($results['rows'] ?? []) as $row) {
            if (is_array($row) && isset($row['id']) && ! $this->meetsMinimums($row)) {
                $ids[] = (string) $row['id'];
            }
        }

        return $ids;
    }

    /** Se puede crear: llega a los mínimos (lo que no se muestra no se crea) y quedó en al menos una moneda. */
    public function creatable(ParamSearchRun $run, array $row): bool
    {
        return $this->meetsMinimums($row) && self::creatableRule($row);
    }

    /** Regla de «se puede crear» sin el mínimo de retorno (ya comprobado). */
    private static function creatableRule(array $row): bool
    {
        return ! empty($row['survivors']);
    }

    /**
     * Filas de una búsqueda tal como se muestran en «Resultados de búsqueda» (solo resultados v5). Monedas de cada fila:
     * por moneda, su moneda; por temporalidad, TODAS las probadas (ninguna se descarta después de ver el resultado).
     * Sin ordenar: el orden lo da SearchResultSummary::compareRows.
     */
    public function displayRows(ParamSearchRun $run): array
    {
        // p148: el JSON de resultados se decodifica UNA vez (cada $run->results lo decodifica entero otra vez: con
        // cientos de filas eran ~60 s por pantalla) y cada fila se resume una sola vez por juego de monedas.
        $results = $run->results;

        return $this->displayRowsOf($results, $this->createdStates($run, $results));   // conciliado con los backtests que existen (RQ-01.2)
    }

    /** p204: las filas desde los resultados ya decodificados y los estados de creación ya conciliados. */
    public function displayRowsOf(mixed $results, array $created): array
    {
        $rows = [];
        foreach ((is_array($results) ? $results['rows'] ?? [] : []) as $row) {
            $summary = $this->summarize($row, self::rowSymbols($row));
            // D-89: bajo los mínimos: no se muestra. p185 (D-114): Win rate y Drawdown bajo, sin el +16 % y con PF ≥ 1,2
            if (! (self::passesMinReturn($summary) || SearchFocuses::relaxed($summary, $row)) || ! self::passesMinTrades($row)) {
                continue;
            }
            $rows[] = [
                'id'         => $row['id'],
                'symbol'     => $row['symbol'] ?? null,
                'interval'   => $row['interval'],
                'cfg'        => $row['cfg'],
                'survivors'  => $row['survivors'] ?? [],
                'creatable'  => self::creatableRule($row),
                // D-38 1A: tramos elegir / validación / prueba final (esta solo informa)
                'is'         => $row['is'],
                // N-03: operaciones que abrieron en un tramo y cerraron en el siguiente (no cuentan en ninguno)
                'cross'      => (int) ($row['is']['cross'] ?? 0) + (int) ($row['oos']['cross'] ?? 0),
                'oos'        => $row['oos'],
                'test'       => $row['test'] ?? null,
                // p132: etapa en que se probó, zona de SL/TP (vecinos que ganan) y filtro probado
                'meta'       => $row['meta'] ?? null,
                'summary'    => $summary,
                // p139 (D-80): etiquetas (varias a la vez) y alerta de pérdidas prolongadas, calculadas con lo guardado
                'labels'     => SearchLabels::for($summary, $row),
                'sortv'      => SearchLabels::sortValues($summary, $row['test']['ret'] ?? null),   // p187 (D-116)
                'loss_alert' => SearchLabels::lossAlert($summary),
                // p185 (D-114): enfoques que la escogieron (vacío: búsqueda de antes, sin enfoques)
                'focuses'    => SearchFocuses::clean((array) ($row['focos'] ?? [])),
                // p158 (D-94): Edge por operación y su nivel (color del número; «Edge alto» va en las etiquetas)
                'edge'       => ['pct' => SearchLabels::edge($summary), 'level' => SearchLabels::edgeLevel(SearchLabels::edge($summary))],
                // detalle por moneda (filas de varias monedas)
                'detail'     => array_map(fn ($s) => ['ret' => $s['ret'] ?? null, 'pf' => $s['pf'] ?? null, 'n' => $s['n'] ?? 0,
                                                      'dd' => $s['dd'] ?? null], $row['symbols']),
                'created'    => isset($created[$row['id']]) ? array_diff_key($created[$row['id']], ['token' => true]) : null,
            ];
        }

        return $rows;
    }

    public function symbolsFor(array $row): array
    {
        return self::rowSymbols($row);
    }

    private static function rowSymbols(array $row): array
    {
        return isset($row['symbol']) ? [(string) $row['symbol']] : array_keys($row['symbols'] ?? []);
    }

    /**
     * Estado de «Crear en historial» por fila (results.created), conciliado con la base (RQ-01.2):
     *  - done cuyo backtest ya no existe (o sin id) -> deleted: la fila vuelve a estar disponible.
     *  - running sin terminar después de CREATE_STALE_AFTER_S (el trabajo murió o se perdió) -> error: disponible.
     * Una sola consulta por búsqueda (ids del bloque created), sin N+1.
     *
     * @return array<string, array>
     */
    public function createdStates(ParamSearchRun $run, ?array $results = null): array
    {
        $results ??= $run->results;

        return $this->reconcileMany([$run->id => is_array($results['created'] ?? null) ? $results['created'] : []])[$run->id];
    }

    /**
     * p204: lo mismo para varias búsquedas con UNA consulta en total.
     * @param array<int, array> $createdByRun búsqueda => results.created
     * @return array<int, array<string, array>>
     */
    public function reconcileMany(array $createdByRun): array
    {
        $ids = [];
        foreach ($createdByRun as $created) {
            foreach ($created as $c) {
                $id = self::backtestIdOf($c);
                if ($id !== null) {
                    $ids[$id] = true;
                }
            }
        }
        $existing = $ids === [] ? [] : DB::table('backtests')->whereIn('id', array_keys($ids))
            ->pluck('id')->map(fn ($v) => (int) $v)->all();
        $now = time();

        return array_map(fn (array $created) => self::reconcileCreated($created, $existing, $now), $createdByRun);
    }

    /** Parte pura de createdStates(): sin base ni reloj. */
    public static function reconcileCreated(array $created, array $existingIds, int $now): array
    {
        $exists = array_flip($existingIds);
        $out = [];
        foreach ($created as $rowId => $c) {
            if (! is_array($c)) {
                continue;
            }
            $status = $c['status'] ?? null;
            if ($status === 'done') {
                $id = self::backtestIdOf($c);
                if ($id === null || ! isset($exists[$id])) {
                    $c = ['status' => 'deleted', 'previous_status' => 'done'] + $c;
                }
            } elseif ($status === 'running') {
                $at = strtotime((string) ($c['at'] ?? ''));
                if ($at === false || $now - $at > self::CREATE_STALE_AFTER_S) {
                    $c = ['status' => 'error', 'previous_status' => 'running',
                          'error' => 'Se interrumpió sin terminar; se puede volver a crear.'] + $c;
                }
            }
            $out[(string) $rowId] = $c;
        }

        return $out;
    }

    /** Motivo por el que una fila no se puede volver a crear, o null si se puede. */
    public static function creationBlock(?array $state): ?string
    {
        return match ($state['status'] ?? null) {
            'done'    => 'ya está en el historial (backtest #' . ($state['backtest_id'] ?? '?') . ')',
            'running' => 'ya se está creando',
            default   => null,
        };
    }

    /** Escribe el estado de una fila en results.created (un UPDATE atómico sobre la fila de la búsqueda). */
    public static function markCreated(int $runId, string $rowId, array $state): void
    {
        DB::update(
            "UPDATE param_search_runs
                SET results = jsonb_set(jsonb_set(results, '{created}', coalesce(results->'created', '{}'::jsonb)),
                                        ARRAY['created', ?], ?::jsonb),
                    updated_at = now()
              WHERE id = ?",
            [$rowId, json_encode($state + ['at' => now()->toIso8601String()], JSON_UNESCAPED_UNICODE), $runId]
        );
    }

    private static function backtestIdOf(mixed $state): ?int
    {
        $id = is_array($state) ? ($state['backtest_id'] ?? null) : null;
        if (is_int($id) && $id > 0) {
            return $id;
        }

        return is_string($id) && preg_match('/^[1-9][0-9]{0,17}$/', $id) ? (int) $id : null;
    }
}
