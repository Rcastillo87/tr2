<?php

namespace App\Http\Controllers;

use App\Jobs\CreateBacktestsFromSearchJob;
use App\Models\ParamSearchRun;
use App\Models\Strategy;
use App\Services\ParamSearchService;
use App\Services\SearchResultsBoard;
use App\Services\SearchResultsCleaner;
use App\Support\SearchLabels;
use App\Support\SearchResultSummary;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Estrategias → 🔍 Buscar configuración (endpoints JSON; la pantalla de resultados llega en el paso de vistas). */
class ParamSearchController extends Controller
{
    public function __construct(private readonly ParamSearchService $service)
    {
    }

    /**
     * p145 (D-86): la página de cada búsqueda (con «Búsquedas de esta estrategia») se reemplazó por «Resultados de
     * búsqueda»; los enlaces viejos (avisos, Historial, Estrategias) llevan ahí, filtrados por su estrategia.
     */
    public function show(ParamSearchRun $run)
    {
        return redirect()->route('strategies.search.board', ['strategy' => $run->strategy_id]);
    }

    /** p145 (D-86): «Resultados de búsqueda»: filtros por estrategia, moneda y temporalidad (quedan en la dirección). */
    public function board(Request $request)
    {
        $this->service->reapStale();

        return view('param-search.board', [
            'filters'   => $this->boardFilters($request),
            'labelDefs' => SearchLabels::LABELS,
            'labels'    => ['15' => '15m', '60' => '1h', '120' => '2h', '240' => '4h', 'D' => '1D'],
        ]);
    }

    /** p145: filas de «Resultados de búsqueda» y búsquedas en cola o en curso (para la barra de arriba). */
    public function boardData(Request $request, SearchResultsBoard $board): JsonResponse
    {
        $this->service->reapStale();
        $data = $board->rows($this->boardFilters($request));

        return response()->json($data + ['active' => $this->activeStates(),
            'history_url' => route('backtesting.history'), 'fresh_days' => SearchResultsBoard::FRESH_DAYS,
            'stale_days' => SearchResultsBoard::STALE_DAYS]);
    }

    /** p148: avance de las búsquedas en cola o en curso (liviano, sin las filas de resultados): el panel lo consulta cada 4 s. */
    public function boardActive(): JsonResponse
    {
        $this->service->reapStale();

        return response()->json(['active' => $this->activeStates()]);
    }

    /** En cola o en curso, en orden de turno; las que esperan llevan su turno (1 = la siguiente). */
    private function activeStates(): array
    {
        $turn = 0;

        return ParamSearchRun::with('strategy:id,name,code')->whereIn('status', ParamSearchRun::ACTIVE)->orderBy('id')->get()
            ->map(fn (ParamSearchRun $r) => $this->state($r) + ['turn' => $r->status === 'queued' ? ++$turn : 0])->all();
    }

    /** @return array{strategy: ?int, symbol: ?string, interval: ?string} */
    private function boardFilters(Request $request): array
    {
        $f = $request->validate([
            'strategy' => 'nullable|integer|min:1',
            'symbol'   => 'nullable|string|max:20|regex:/^[A-Z0-9]+$/',
            'interval' => 'nullable|string|in:' . implode(',', ParamSearchService::INTERVALS),
        ]);

        return ['strategy' => isset($f['strategy']) ? (int) $f['strategy'] : null, 'symbol' => $f['symbol'] ?? null,
                'interval' => $f['interval'] ?? null];
    }

    /** Datos para la ventana: monedas con datos por temporalidad, búsqueda activa y estimación de tiempo. */
    public function options(Strategy $strategy): JsonResponse
    {
        $this->service->reapStale();
        $byInterval = [];
        foreach (ParamSearchService::INTERVALS as $iv) {
            $byInterval[$iv] = $this->service->availableSymbols([$iv]);
        }
        $active = ParamSearchRun::with('strategy:id,name')->where('strategy_id', $strategy->id)
            ->whereIn('status', ParamSearchRun::ACTIVE)->first();
        $queued = ParamSearchRun::whereIn('status', ParamSearchRun::ACTIVE)->count();

        return response()->json([
            'strategy'          => ['id' => $strategy->id, 'name' => $strategy->name],
            'intervals'         => ParamSearchService::INTERVALS,
            'symbols'           => $byInterval,
            'minutes_per_coin'  => ParamSearchService::MINUTES_PER_COIN,   // p140: estimación por moneda y temporalidad
            'tests_per_unit'    => ParamSearchService::TESTS_PER_UNIT,
            // min_symbols/max_symbols: compatibilidad con la ventana actual (hasta las pantallas del paso 4)
            'limits'            => ['min_symbols' => 1, 'max_symbols' => max(1, ...array_values(array_map('count', $byInterval))),
                                    'max_symbols_symbol_mode' => ParamSearchService::MAX_SYMBOLS_SYMBOL_MODE,
                                    'months' => ParamSearchService::MONTHS, 'samples' => ParamSearchService::SAMPLES,
                                    'min_trades' => 30],
            'queued'            => $queued,
            'fixed'             => ['commission_pct' => 0.055, 'slippage_pct' => 0.05, 'risk_pct' => 1.0],
            'focuses'           => ParamSearchService::FOCUSES,
            'sltps'             => ParamSearchService::SLTPS,
            'active'            => $active ? $this->state($active) : null,
        ]);
    }

    public function start(Request $request, Strategy $strategy, SearchResultsCleaner $cleaner): JsonResponse
    {
        $data = $this->validateStart($request);
        try {
            $run = $this->service->start($strategy, $data['mode'], $data['intervals'] ?? [], $data['symbols'], $request->user()?->id,
                $data['focus'], $data['sltp']);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 422);
        }
        // p146 (D-86): «Sí, borrar y ejecutar»: los resultados anteriores de esa estrategia en las monedas y temporalidades
        // que la búsqueda va a probar (solo después de encolarla: si no se encola, no se borra nada)
        $deleted = $data['delete_previous'] ? $this->deletePrevious($cleaner, [$strategy->id], $run, $request) : null;

        return response()->json(['success' => true, 'run' => $this->state($run->fresh('strategy')), 'deleted' => $deleted]);
    }

    /** p146: borra lo anterior de esas estrategias en lo que la búsqueda $run va a probar (motivo before_run). */
    private function deletePrevious(SearchResultsCleaner $cleaner, array $strategyIds, ParamSearchRun $run, Request $request): array
    {
        $prev = $cleaner->previous($strategyIds, (array) $run->search_symbols, (array) $run->intervals);

        return $cleaner->deleteRows(array_map(fn ($p) => ['run' => $p['run'], 'row' => $p['row']], $prev), $request->user()?->id, 'before_run');
    }

    /**
     * p146 (D-86): antes de ejecutar, ¿hay resultados anteriores en las monedas y temporalidades que se van a probar?
     * strategy vacía = «Buscar en todas» (todas las activas). Agrupado para el aviso.
     */
    public function previous(Request $request, SearchResultsCleaner $cleaner): JsonResponse
    {
        $data = $this->validateStart($request);
        $sid = $request->validate(['strategy' => 'nullable|integer|min:1'])['strategy'] ?? null;
        $intervals = $this->service->plannedIntervals($data['mode'], $data['intervals'] ?? [], $data['symbols']);
        $prev = $cleaner->previous($sid ? [(int) $sid] : null, $data['symbols'], $intervals);

        return response()->json(['total' => count($prev), 'groups' => SearchResultsCleaner::groupPrevious($prev)]);
    }

    /** p147 (D-86) ↻ Rebuscar: vuelve a lanzar la configuración completa de esa búsqueda (habilitado desde 1 mes). */
    public function rerun(Request $request, ParamSearchRun $run): JsonResponse
    {
        try {
            $new = $this->service->rerun($run, $request->user()?->id);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'run' => $this->state($new),
            'message' => "Rebúsqueda en cola (#{$new->id}). Al terminar reemplaza a la #{$run->id}."]);
    }

    /** p146 (D-86): borrar filas seleccionadas en «Resultados de búsqueda» (o todas las del filtro). */
    public function deleteRows(Request $request, SearchResultsCleaner $cleaner): JsonResponse
    {
        $data = $request->validate([
            'items'       => ['required', 'array', 'min:1', 'max:5000'],
            'items.*.run' => ['required', 'integer', 'min:1'],
            'items.*.row' => ['required', 'string', 'max:64'],
        ]);
        $out = $cleaner->deleteRows($data['items'], $request->user()?->id, 'selection');

        return response()->json(['success' => true] + $out);
    }

    /** "Buscar en todas las estrategias": una búsqueda en cola por estrategia activa; corren una tras otra. */
    public function startAll(Request $request, SearchResultsCleaner $cleaner): JsonResponse
    {
        $data = $this->validateStart($request);
        $out = $this->service->startAll($data['mode'], $data['intervals'] ?? [], $data['symbols'], $request->user()?->id, $data['focus'],
            $data['sltp']);
        if ($data['delete_previous']) {   // p146: solo de las estrategias cuya búsqueda se encoló
            foreach (ParamSearchRun::whereIn('id', array_keys($out['created']))->get() as $run) {
                $this->deletePrevious($cleaner, [$run->strategy_id], $run, $request);
            }
        }

        return response()->json(['success' => $out['created'] !== [], 'created' => $out['created'], 'skipped' => $out['skipped'],
                                 'error' => $out['created'] === [] ? 'No se encoló ninguna búsqueda.' : null]);
    }

    /**
     * mode: interval (una temporalidad, 1..N monedas) | symbol (1..3 monedas, todas las temporalidades).
     * Compatibilidad: sin "mode" se deduce (1 temporalidad = interval; varias = symbol).
     */
    private function validateStart(Request $request): array
    {
        $data = $request->validate([
            'mode'        => ['sometimes', 'in:interval,symbol'],
            'focus'       => ['sometimes', 'in:' . implode(',', array_keys(ParamSearchService::FOCUSES))],
            'sltp'        => ['sometimes', 'in:' . implode(',', array_keys(ParamSearchService::SLTPS))],
            'intervals'   => ['sometimes', 'array', 'max:5'],
            'intervals.*' => ['string'],
            'symbols'     => ['required', 'array', 'min:1', 'max:50'],
            'symbols.*'   => ['string', 'max:30'],
            'delete_previous' => ['sometimes', 'boolean'],   // p146 (D-86): «Sí, borrar y ejecutar»
        ]);
        $data['delete_previous'] = (bool) ($data['delete_previous'] ?? false);
        $data['mode'] ??= count($data['intervals'] ?? []) === 1 ? 'interval' : 'symbol';
        $data['focus'] = 'all';   // p140 (D-81): una sola búsqueda, sin enfoque (ganancia, win rate y consistencia a la vez)
        $data['sltp'] = 'both';   // p132: la búsqueda por etapas prueba fijos y automáticos (ya no se elige)

        return $data;
    }

    /** Estado para la barra de progreso (consulta liviana: sin los resultados). */
    public function status(ParamSearchRun $run): JsonResponse
    {
        $this->service->reapStale();

        return response()->json($this->state($run->fresh('strategy')));
    }

    /** Eliminar una búsqueda terminada, fallida o cancelada (solo administración: grupo de rutas can:manageUsers). */
    public function destroy(Request $request, ParamSearchRun $run, SearchResultsCleaner $cleaner): JsonResponse
    {
        try {
            if (! $run->isActive()) {   // p146 (D-86): lo que mostraba queda registrado antes de borrarla
                $items = array_map(fn ($r) => ['run' => $run->id, 'row' => (string) $r['id']],
                    array_filter($this->service->displayRows($run, 'survivors'), fn ($r) => ! empty($r['creatable'])));
                if ($items) {
                    $cleaner->deleteRows(array_values($items), $request->user()?->id, 'selection');
                }
            }
            if ($run = ParamSearchRun::find($run->id)) {
                $this->service->delete($run);
            }
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true]);
    }

    public function cancel(ParamSearchRun $run): JsonResponse
    {
        $this->service->cancel($run);

        return response()->json(['success' => true, 'run' => $this->state($run->fresh('strategy'))]);
    }

    /**
     * Resultados con las mismas métricas que el historial. symbols=survivors (por defecto: las monedas que
     * sobrevivieron) | all (todas las probadas, incluidas las descartadas).
     */
    public function results(Request $request, ParamSearchRun $run): JsonResponse
    {
        $mode = $request->query('symbols') === 'all' ? 'all' : 'survivors';
        $rows = $this->service->displayRows($run, $mode);
        // p145 (D-86): un solo orden en todas las pantallas: retorno, consistencia, PF, menor caída y estrellas
        usort($rows, [SearchResultSummary::class, 'compareRows']);

        return response()->json(['run' => $this->state($run->fresh('strategy')), 'symbols_mode' => $mode,
                                 'version' => (int) ($run->results['version'] ?? 1), 'min_trades' => $run->results['min_trades'] ?? null,
                                 'months' => count($run->results['months'] ?? []), 'rows' => $rows,
                                 'focus' => $run->results['focus'] ?? 'gain', 'mode' => $run->results['mode'] ?? null,
                                 'need' => $run->results['need'] ?? null, 'wr_min_pf' => $run->results['wr_min_pf'] ?? null,
                                 'near' => $run->results['near'] ?? []]);
    }

    public function create(Request $request, ParamSearchRun $run): JsonResponse
    {
        $data = $request->validate([
            'rows'    => ['required', 'array', 'min:1', 'max:5'],
            'rows.*'  => ['string', 'max:20'],
            'symbols' => ['required', 'in:survivors,all,search,winners'],
        ]);
        if (in_array($data['symbols'], ['search', 'winners'], true)) {   // valores de la ventana actual
            $data['symbols'] = 'survivors';
        }
        if ($run->status !== 'done') {
            return response()->json(['success' => false, 'error' => 'La búsqueda no ha terminado.'], 422);
        }
        if ($run->isOutdated()) {
            return response()->json(['success' => false, 'error' => 'La estrategia cambió después de esta búsqueda: vuelve a buscar.'], 422);
        }
        $ids = array_values(array_unique($data['rows']));
        $rows = collect($run->results['rows'] ?? [])->keyBy('id');
        foreach ($ids as $id) {
            if (! $rows->has($id) || ! $this->service->creatable($run, $rows[$id])) {
                return response()->json(['success' => false, 'error' => "La configuración {$id} no se puede crear."], 422);
            }
        }
        // RQ-01.2: con la búsqueda bloqueada, rechaza filas ya creadas (backtest existente) o en curso y reserva las
        // demás con un token; el job solo crea las filas cuyo token es el suyo (doble clic o dos pestañas = una vez).
        $token = bin2hex(random_bytes(8));
        $blocked = DB::transaction(function () use ($run, $ids, $token) {
            $locked = ParamSearchRun::query()->lockForUpdate()->findOrFail($run->id);
            $states = $this->service->createdStates($locked);
            foreach ($ids as $id) {
                if (($why = ParamSearchService::creationBlock($states[$id] ?? null)) !== null) {
                    return "La configuración {$id} {$why}.";
                }
            }
            foreach ($ids as $id) {
                ParamSearchService::markCreated($run->id, $id, ['status' => 'running', 'phase' => 'queued', 'token' => $token]);
            }

            return null;
        });
        if ($blocked !== null) {
            return response()->json(['success' => false, 'error' => $blocked], 409);
        }
        CreateBacktestsFromSearchJob::dispatch($run->id, $ids, $data['symbols'], $request->user()->id, $token)
            ->onConnection(ParamSearchService::QUEUE_CONNECTION)->onQueue(ParamSearchService::QUEUE);

        return response()->json(['success' => true, 'message' => count($data['rows']) . ' configuración(es) en cola para crear en el historial.']);
    }

    private function state(ParamSearchRun $run): array
    {
        $r = $run->results ?? [];

        return [
            'id'             => $run->id,
            'strategy'       => $run->strategy?->name,
            'strategy_id'    => $run->strategy_id,
            'status'         => $run->status,
            'phase'          => $run->phase,
            'progress_done'  => $run->progress_done,
            'progress_total' => $run->progress_total,
            'progress_note'  => $run->progress_note,
            'intervals'      => $run->intervals,
            'search_symbols' => $run->search_symbols,
            'focus'          => $run->focus,
            'mode'           => $run->mode,
            'validation_symbols' => $run->validation_symbols,
            'created_at'     => $run->created_at?->toIso8601String(),
            'started_at'     => $run->started_at?->toIso8601String(),
            'finished_at'    => $run->finished_at?->toIso8601String(),
            'period'         => $r['period'] ?? null,
            'period_labels'  => \App\Support\SearchPeriodLabels::build($r['period'] ?? null),   // C6-04: fechas reales
            'tested'         => $r['tested'] ?? null,
            'candidates'     => $r['candidates'] ?? $r['survivors'] ?? null,
            'robust'         => $r['robust'] ?? $r['survivors'] ?? null,
            'validated'      => $r['validated'] ?? $r['survivors'] ?? null,
            'survivors'      => $r['survivors'] ?? null,
            'oos_ok'         => $r['oos_ok'] ?? null,
            'elapsed_s'      => $r['elapsed_s'] ?? null,
            'outdated'       => $run->isOutdated(),
            'error'          => $run->error,
            'replaces_run_id' => $run->replaces_run_id,   // p147: rebúsqueda de esa búsqueda
        ];
    }
}
