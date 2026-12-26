<?php

namespace App\Http\Controllers;

use App\Jobs\CreateBacktestsFromSearchJob;
use App\Models\ParamSearchRun;
use App\Models\Strategy;
use App\Services\ParamSearchService;
use App\Services\SearchResultsBoard;
use App\Services\SearchResultsCleaner;
use App\Support\SearchFocuses;
use App\Support\SearchLabels;
use App\Support\SearchResultSummary;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Estrategias → 🔍 Buscar configuración (endpoints JSON; la pantalla de resultados llega en el paso de vistas). */
class ParamSearchController extends Controller
{
    /** Filas por pedido de «Crear en historial» (cada una corre un backtest completo); la pantalla manda de a tantas. */
    public const CREATE_MAX_ROWS = 5;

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
            'labelDefs' => SearchLabels::defs(),   // p158 (D-94): con el umbral de cada etiqueta
            'sortDefs'  => SearchLabels::sortDefs(),   // p188 (D-116): botones de orden, sin umbral
            'focusDefs' => SearchFocuses::forView(ParamSearchService::MIN_TOTAL_RETURN_PCT),   // p185 (D-114)
            'labels'    => ['15' => '15m', '60' => '1h', '120' => '2h', '240' => '4h', 'D' => '1D'],
        ]);
    }

    /** p145: filas de «Resultados de búsqueda» y búsquedas en cola o en curso (para la barra de arriba). */
    public function boardData(Request $request, SearchResultsBoard $board): JsonResponse
    {
        $this->service->reapStale();
        $data = SearchResultsBoard::compact($board->rows($this->boardFilters($request)));   // p204: solo lo que la pantalla usa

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

    /** p204: estado de los backtests que se están creando (sin las filas): la pantalla lo consulta cada 6 s mientras haya alguno. */
    public function boardCreated(Request $request, SearchResultsBoard $board): JsonResponse
    {
        $ids = $request->validate(['runs' => 'required|array|min:1|max:200', 'runs.*' => 'integer|min:1'])['runs'];

        return response()->json(['created' => (object) $board->createdStates(array_map('intval', $ids))]);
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

        return response()->json([
            'strategy'          => ['id' => $strategy->id, 'name' => $strategy->name],
            'intervals'         => ParamSearchService::INTERVALS,
            'symbols'           => $byInterval,
            'minutes_per_coin'  => ParamSearchService::MINUTES_PER_COIN,   // p140: estimación por moneda y temporalidad
            'tests_per_unit'    => ParamSearchService::TESTS_PER_UNIT,
            // p185 (D-114): enfoques (icono, nombre, qué escoge, regla) y los marcados al abrir
            'focuses'           => SearchFocuses::forView(ParamSearchService::MIN_TOTAL_RETURN_PCT),
            'focus_default'     => SearchFocuses::DEFAULT,
            'focus_top'         => SearchFocuses::TOP,
            'limits'            => ['max_symbols_symbol_mode' => ParamSearchService::MAX_SYMBOLS_SYMBOL_MODE,
                                    'months' => ParamSearchService::MONTHS, 'min_trades' => ParamSearchService::MIN_TRADES],
            'fixed'             => ['commission_pct' => 0.055, 'slippage_pct' => 0.05, 'risk_pct' => 1.0],
            'active'            => $active ? $this->state($active) : null,
        ]);
    }

    public function start(Request $request, Strategy $strategy, SearchResultsCleaner $cleaner): JsonResponse
    {
        $data = $this->validateStart($request);
        try {
            $run = $this->service->start($strategy, $data['mode'], $data['intervals'] ?? [], $data['symbols'], $request->user()?->id,
                $data['sltp'], null, $data['focuses']);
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
        $out = $this->service->startAll($data['mode'], $data['intervals'] ?? [], $data['symbols'], $request->user()?->id,
            $data['sltp'], $data['focuses']);
        if ($data['delete_previous']) {   // p146: solo de las estrategias cuya búsqueda se encoló
            foreach (ParamSearchRun::whereIn('id', array_keys($out['created']))->get() as $run) {
                $this->deletePrevious($cleaner, [$run->strategy_id], $run, $request);
            }
        }

        return response()->json(['success' => $out['created'] !== [], 'created' => $out['created'], 'skipped' => $out['skipped'],
                                 'error' => $out['created'] === [] ? 'No se encoló ninguna búsqueda.' : null]);
    }

    /**
     * mode: interval (monedas en grupo) | symbol (monedas separadas, 1..5); en los dos, una o varias temporalidades.
     * p185 (D-114): focuses = enfoques marcados (al menos uno).
     */
    private function validateStart(Request $request): array
    {
        $data = $request->validate([
            'mode'        => ['required', 'in:interval,symbol'],
            'intervals'   => ['sometimes', 'array', 'max:5'],
            'intervals.*' => ['string'],
            'symbols'     => ['required', 'array', 'min:1', 'max:50'],
            'symbols.*'   => ['string', 'max:30'],
            'delete_previous' => ['sometimes', 'boolean'],   // p146 (D-86): «Sí, borrar y ejecutar»
            'focuses'     => ['required', 'array', 'min:1', 'max:' . count(SearchFocuses::DEFS)],
            'focuses.*'   => ['string', 'in:' . implode(',', array_keys(SearchFocuses::DEFS))],
        ]);
        $data['delete_previous'] = (bool) ($data['delete_previous'] ?? false);
        $data['sltp'] = 'both';   // p132: la búsqueda por etapas prueba fijos y automáticos (ya no se elige)

        return $data;
    }

    /** Estado para la barra de progreso (consulta liviana: sin los resultados). */
    public function status(ParamSearchRun $run): JsonResponse
    {
        $this->service->reapStale();

        return response()->json($this->state($run->fresh('strategy')));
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
    public function create(Request $request, ParamSearchRun $run): JsonResponse
    {
        $data = $request->validate([
            'rows'    => ['required', 'array', 'min:1', 'max:' . self::CREATE_MAX_ROWS],
            'rows.*'  => ['string', 'max:20'],
        ]);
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
        CreateBacktestsFromSearchJob::dispatch($run->id, $ids, $request->user()->id, $token)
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
            'mode'           => $run->mode,
            'created_at'     => $run->created_at?->toIso8601String(),
            'started_at'     => $run->started_at?->toIso8601String(),
            'finished_at'    => $run->finished_at?->toIso8601String(),
            'tested'         => $r['tested'] ?? null,
            'survivors'      => $r['survivors'] ?? null,
            // p149: si terminó sin nada que mostrar, por qué (las que más se acercaron)
            'empty_reason'   => $run->status === 'done' && (int) ($r['survivors'] ?? 0) === 0
                ? SearchResultSummary::emptyReason($r, count($r['rows'] ?? []), 0) : null,
            'elapsed_s'      => $r['elapsed_s'] ?? null,
            'outdated'       => $run->isOutdated(),
            'error'          => $run->error,
            'replaces_run_id' => $run->replaces_run_id,   // p147: rebúsqueda de esa búsqueda
        ];
    }
}
