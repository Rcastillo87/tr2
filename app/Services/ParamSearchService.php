<?php

namespace App\Services;

use App\Helpers\RatingHelper;
use App\Jobs\RunParamSearchJob;
use App\Models\CollectorConfig;
use App\Models\ParamSearchRun;
use App\Models\Strategy;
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
    public const SAMPLES = 40;
    public const MODES = ['interval', 'symbol'];
    /** Enfoque (v3): qué combinaciones se prueban (cli/param_search.py SPACES) y cómo se ordenan los resultados. */
    /** p140 (D-81): las búsquedas nuevas son 'all' (unificada: ganancia, win rate y consistencia a la vez); las otras
     *  claves quedan para mostrar las búsquedas de antes. */
    public const FOCUSES = ['all' => 'Unificada', 'gain' => 'Mayor ganancia', 'wr' => 'Win rate alto', 'cons' => 'Consistencia alta'];
    /** Orden de los resultados por enfoque: métrica principal de summarize() (desempate: retorno total, estrellas). */
    /** D-45 (p93): qué SL/TP se prueban. 'fixed' = como siempre (default). */
    public const SLTPS = ['fixed' => 'Fijos (como hoy)', 'auto' => 'Automáticos', 'both' => 'Los dos y comparar'];
    public const FOCUS_SORT = ['all' => 'total_return_pct', 'gain' => 'total_return_pct', 'wr' => 'win_rate', 'cons' => 'consist_pct'];
    /** D-58 (p103): solo se muestran (y se pueden crear) las configuraciones con este retorno total en 24 meses o más. */
    public const MIN_TOTAL_RETURN_PCT = 5.0;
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
    /** p140: minutos estimados POR MONEDA en cada temporalidad (rango amplio, ~600 pruebas por moneda y temporalidad;
     *  medido p132 ×6 con margen). Es una estimación: se corrige con lo que tarden las primeras búsquedas. */
    // p141 (S-3): 15m ahora se simula con velas de 1m (≈ 4 veces lo que cuesta 1h por prueba, medido 05-dic)
    public const MINUTES_PER_COIN = ['15' => 5.0, '60' => 1.2, '120' => 0.8, '240' => 0.6, 'D' => 0.3];
    /** p140: pruebas aproximadas por moneda y temporalidad (etapas 1 a 3c de cli/staged_search.py). */
    public const TESTS_PER_UNIT = 600;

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

    public function estimateMinutes(array $intervals, int $coins = 1): int
    {
        return (int) ceil(max(1, $coins) * array_sum(array_map(fn ($iv) => self::MINUTES_PER_COIN[$iv] ?? 1.0, $intervals)));
    }

    /**
     * Crea la búsqueda y la encola (cola research: corren de a una, en orden de llegada).
     *  - mode "interval": UNA temporalidad y de 1 a todas las monedas con datos en ella.
     *  - mode "symbol":   de 1 a MAX_SYMBOLS_SYMBOL_MODE monedas y TODAS las temporalidades con datos para ellas.
     *  - focus: p140 siempre 'all' (unificada); gain | wr | cons solo por compatibilidad.
     * Una sola búsqueda en cola o corriendo por estrategia (índice único en la base).
     *
     * @throws DomainException con un mensaje para el usuario
     */
    /**
     * Temporalidades que va a probar una búsqueda: la elegida (por temporalidad) o todas donde TODAS las monedas elegidas
     * tienen datos (por moneda). p146: también para avisar de los resultados anteriores antes de ejecutar.
     */
    public function plannedIntervals(string $mode, array $intervals, array $symbols): array
    {
        if ($mode === 'interval') {
            return array_values(array_unique(array_map('strval', $intervals)));
        }

        return array_values(array_filter(self::INTERVALS, fn ($iv) => ! array_diff($symbols, $this->availableSymbols([$iv]))));
    }

    public function start(Strategy $strategy, string $mode, array $intervals, array $symbols, ?int $userId,
                          string $focus = 'all', string $sltp = 'fixed', ?int $replacesRunId = null): ParamSearchRun
    {
        if (! $strategy->active) {
            throw new DomainException("«{$strategy->name}» está pausada: actívala en Estrategias para buscar.");
        }
        $symbols = array_values(array_unique(array_map('strval', $symbols)));
        $intervals = array_values(array_unique(array_map('strval', $intervals)));
        if (! in_array($mode, self::MODES, true)) {
            throw new DomainException('Modo de búsqueda no válido.');
        }
        if (! array_key_exists($focus, self::FOCUSES)) {
            throw new DomainException('Enfoque de búsqueda no válido.');
        }
        if (! array_key_exists($sltp, self::SLTPS)) {
            throw new DomainException('Opción de SL/TP no válida.');
        }
        if ($symbols === []) {
            throw new DomainException('Elige al menos una moneda.');
        }
        if ($mode === 'interval') {
            if (count($intervals) !== 1 || array_diff($intervals, self::INTERVALS)) {
                throw new DomainException('Elige una temporalidad (15m, 1h, 2h, 4h o 1D).');
            }
            if ($missing = array_diff($symbols, $this->availableSymbols($intervals))) {
                throw new DomainException('Sin datos en esa temporalidad: ' . implode(', ', $missing) . '.');
            }
        } else {
            if (count($symbols) > self::MAX_SYMBOLS_SYMBOL_MODE) {
                throw new DomainException('En el modo por moneda puedes elegir hasta ' . self::MAX_SYMBOLS_SYMBOL_MODE . ' monedas.');
            }
            $intervals = $this->plannedIntervals($mode, $intervals, $symbols);
            if ($intervals === []) {
                throw new DomainException('Esas monedas no tienen datos en ninguna temporalidad común.');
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
                'focus'              => $focus,
                'sltp'               => $sltp,
                'intervals'          => $intervals,
                'search_symbols'     => $symbols,
                'validation_symbols' => [],
                'months'             => self::MONTHS,
                'samples'            => self::SAMPLES,
                'seed'               => random_int(1, 1_000_000),   // cada búsqueda prueba combinaciones distintas
                'replaces_run_id'    => $replacesRunId,              // p147: rebúsqueda de esa búsqueda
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
    public function startAll(string $mode, array $intervals, array $symbols, ?int $userId, string $focus = 'all',
                             string $sltp = 'fixed'): array
    {
        $created = $skipped = [];
        foreach (Strategy::where('active', true)->orderBy('name')->get() as $s) {
            try {
                $created[$this->start($s, $mode, $intervals, $symbols, $userId, $focus, $sltp)->id] = $s->name;
            } catch (DomainException $e) {
                $skipped[$s->name] = $e->getMessage();
            }
        }

        return ['created' => $created, 'skipped' => $skipped];
    }

    /**
     * p147 (D-86) ↻ Rebuscar: vuelve a lanzar la configuración COMPLETA de una búsqueda terminada (estrategia, modo,
     * monedas, temporalidades, enfoque y SL/TP; código y parámetros actuales de la estrategia). Al terminar bien,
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

        return $this->start($old->strategy, (string) $old->mode, (array) $old->intervals, (array) $old->search_symbols, $userId,
            (string) ($old->focus ?: 'all'), (string) ($old->sltp ?: 'fixed'), $old->id);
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

    /**
     * Elimina una búsqueda terminada, fallida o cancelada (y sus resultados). Los backtests que ya se crearon desde
     * ella en el historial no se tocan. Una en cola o en curso primero se cancela.
     *
     * @throws DomainException
     */
    public function delete(ParamSearchRun $run): void
    {
        DB::transaction(function () use ($run) {
            $run = ParamSearchRun::whereKey($run->id)->lockForUpdate()->first();
            if (! $run) {
                return;
            }
            if ($run->isActive()) {
                throw new DomainException('La búsqueda está en cola o en curso: cancélala antes de eliminarla.');
            }
            $run->delete();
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
    public function summarize(array $row, ?array $symbols = null): array
    {
        $bySymbol = $row['symbols'] ?? [];
        $symbols ??= $row['survivors'] ?? array_keys($bySymbol);   // por defecto: las monedas que sobrevivieron
        $symbols = array_values(array_intersect($symbols, array_keys($bySymbol)));

        $ratings = $sharpes = [];
        $trades = $wins = 0;
        $gp = $gl = 0.0;
        $dd = $ddf = 0.0;
        $monthly = [];
        foreach ($symbols as $sym) {
            $s = $bySymbol[$sym];
            $months = array_map(fn ($v) => (float) ($v ?? 0), $s['m'] ?? []);
            $avg = count($months) ? array_sum($months) / count($months) : 0.0;
            $consist = count($months) ? round(count(array_filter($months, fn ($v) => $v > 0)) / count($months) * 100, 1) : 0.0;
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
        $positive = count(array_filter($monthly, fn ($v) => $v > 0));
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
            'consist_pct'      => $monthly ? round($positive / count($monthly) * 100, 1) : 0.0,
            'max_drawdown_pct' => round($dd, 2),
            'max_drawdown_floating_pct' => round($ddf, 2),
            // p139 (D-80): racha más larga de meses seguidos en negativo (suma de las monedas), para la alerta
            'loss_streak'      => SearchLabels::lossStreak($monthly),
            'winners'          => array_values(array_filter($symbols, fn ($s) => (float) ($bySymbol[$s]['ret'] ?? 0) > 0)),
        ];
    }

    /**
     * Se puede crear en el historial: búsquedas nuevas (v2) = la configuración sobrevivió en al menos una moneda;
     * búsquedas anteriores (v1) = robusta y validada (la regla con la que se hicieron).
     */
    /** D-58: un resumen (summarize) llega al retorno total mínimo de los 24 meses. */
    public static function passesMinReturn(array $summary): bool
    {
        return (float) ($summary['total_return_pct'] ?? 0) >= self::MIN_TOTAL_RETURN_PCT;
    }

    /** D-58: la fila llega al retorno mínimo en los 24 meses (con las monedas con que se muestra por defecto). */
    public function meetsMinReturn(ParamSearchRun $run, array $row): bool
    {
        return self::passesMinReturn($this->summarize($row, self::rowSymbols(self::versionOf($run->results), $row, 'survivors')));
    }

    public function creatable(ParamSearchRun $run, array $row): bool
    {
        return $this->meetsMinReturn($run, $row)   // D-58: lo que no se muestra no se crea
            && self::creatableRule(self::versionOf($run->results), $row, (array) $run->validation_symbols);
    }

    /** Regla de «se puede crear» sin el mínimo de retorno (ya comprobado). */
    private static function creatableRule(int $version, array $row, array $validationSymbols): bool
    {
        if ($version >= 2) {
            return ! empty($row['survivors']);
        }

        return ! empty($row['robusta']) && ($row['validada'] === true || $validationSymbols === []);
    }

    /** p148: versión del JSON de resultados. */
    private static function versionOf(mixed $results): int
    {
        return (int) ((is_array($results) ? $results['version'] ?? 1 : 1));
    }

    /**
     * Monedas con las que se resume y se crea una fila. v3: por moneda = su moneda; por temporalidad = TODAS las probadas
     * (ninguna se descarta después de ver el resultado). v2: sobrevivientes o todas las probadas.
     */
    /**
     * Filas de una búsqueda tal como se muestran (p145: antes en ParamSearchController::results; ahora también las usa
     * la pantalla «Resultados de búsqueda»). symbols=survivors (las monedas que sobrevivieron) | all (todas las probadas).
     * Sin ordenar: el orden lo da SearchResultSummary::compareRows.
     */
    public function displayRows(ParamSearchRun $run, string $mode = 'survivors'): array
    {
        // p148: el JSON de resultados se decodifica UNA vez (cada $run->results lo decodifica entero otra vez: con
        // cientos de filas eran ~60 s por pantalla) y cada fila se resume una sola vez por juego de monedas.
        $results = $run->results;
        $version = self::versionOf($results);
        $validation = (array) $run->validation_symbols;
        $created = $this->createdStates($run, $results);   // conciliado con los backtests que existen (RQ-01.2)
        $rows = [];
        foreach ((is_array($results) ? $results['rows'] ?? [] : []) as $row) {
            $symS = self::rowSymbols($version, $row, 'survivors');
            $sumS = $this->summarize($row, $symS);
            if (! self::passesMinReturn($sumS)) {   // D-58: menos de +5 % en 24 meses: no se muestra
                continue;
            }
            $sym = $mode === 'survivors' ? $symS : self::rowSymbols($version, $row, $mode);
            $summary = $sym === $symS ? $sumS : $this->summarize($row, $sym);
            $rows[] = [
                'id'         => $row['id'],
                'symbol'     => $row['symbol'] ?? null,
                'interval'   => $row['interval'],
                'cfg'        => $row['cfg'],
                'survivors'  => $row['survivors'] ?? array_keys($row['symbols'] ?? []),
                'discarded'  => $row['discarded'] ?? [],
                'oos_ok'     => $row['oos_ok'] ?? (($row['oos']['ret'] ?? 0) > 0),
                // v2: toda fila guardada sobrevivió (compatibilidad con la pantalla actual)
                'robusta'    => $row['robusta'] ?? ! empty($row['survivors']),
                'validada'   => $row['validada'] ?? ! empty($row['survivors']),
                'creatable'  => self::creatableRule($version, $row, $validation),
                'is'         => $row['is'],
                'oos'        => $row['oos'],
                'val'        => $row['val'] ?? null,
                // v4 (D-38 1A): prueba final, el último 20 % que no eligió ni aceptó; solo se muestra
                'test'       => $row['test'] ?? null,
                // p132: etapa en que se probó, zona de SL/TP (vecinos que ganan) y filtro probado
                'meta'       => $row['meta'] ?? null,
                // symbols: lista para la columna "Monedas que ganan" (sobrevivientes + descartadas); las métricas son de las sobrevivientes
                'summary'    => ['symbols' => array_values(array_unique(array_merge($sym, $row['discarded'] ?? [])))]
                                + $summary,
                // p139 (D-80): etiquetas (varias a la vez) y alerta de pérdidas prolongadas, calculadas con lo guardado
                'labels'     => SearchLabels::for($summary, $row),
                'loss_alert' => SearchLabels::lossAlert($summary),
                'detail'     => array_map(fn ($s) => ['role' => in_array($s['role'] ?? 'search', ['survivor', 'discarded'], true) ? 'search' : ($s['role'] ?? 'search'), 'why' => $s['why'] ?? null, 'ret' => $s['ret'] ?? null,
                                                      'pf' => $s['pf'] ?? null, 'n' => $s['n'] ?? 0, 'dd' => $s['dd'] ?? null,
                                                      'm1' => $s['m1'] ?? null], $row['symbols']),
                'created'    => isset($created[$row['id']]) ? array_diff_key($created[$row['id']], ['token' => true]) : null,
            ];
        }

        return $rows;
    }

    public function symbolsFor(ParamSearchRun $run, array $row, string $mode): array
    {
        return self::rowSymbols(self::versionOf($run->results), $row, $mode);
    }

    private static function rowSymbols(int $version, array $row, string $mode): array
    {
        $all = array_keys($row['symbols'] ?? []);
        if ($version >= 3) {
            return isset($row['symbol']) ? [(string) $row['symbol']] : $all;
        }
        if ($mode === 'all') {
            return $all;
        }

        return $row['survivors'] ?? array_values(array_filter($all, fn ($s) => (float) ($row['symbols'][$s]['ret'] ?? 0) > 0));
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
        $created = is_array($results['created'] ?? null) ? $results['created'] : [];
        $ids = [];
        foreach ($created as $c) {
            $id = self::backtestIdOf($c);
            if ($id !== null) {
                $ids[] = $id;
            }
        }
        $existing = $ids === [] ? [] : DB::table('backtests')->whereIn('id', array_values(array_unique($ids)))
            ->pluck('id')->map(fn ($v) => (int) $v)->all();

        return self::reconcileCreated($created, $existing, time());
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
