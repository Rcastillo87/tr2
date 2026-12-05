<?php

namespace App\Http\Controllers;

use App\Jobs\CreateBacktestsFromSearchJob;
use App\Models\ParamSearchRun;
use App\Models\Strategy;
use App\Services\ParamSearchService;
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

    /** Página de la búsqueda: progreso en vivo, resultados y búsquedas anteriores de la estrategia. */
    public function show(ParamSearchRun $run)
    {
        $this->service->reapStale();
        $run->load('strategy');
        // p138: todas las búsquedas de la estrategia (ya no se borran solas), de HISTORY_PER_PAGE en HISTORY_PER_PAGE
        $history = ParamSearchRun::where('strategy_id', $run->strategy_id)->orderByDesc('id')
            ->select(['id', 'status', 'intervals', 'search_symbols', 'focus', 'mode', 'created_at', 'strategy_code_md5', 'progress_done', 'progress_total',
                      'results', 'strategy_config', 'strategy_id', 'months', 'validation_symbols'])
            ->selectRaw("results->>'tested' AS tested, coalesce(results->>'robust', results->>'survivors') AS robust, coalesce(results->>'survivors', results->>'validated') AS validated, (results->>'version')::int AS version, (results->>'elapsed_s')::float AS elapsed_s")
            ->paginate(ParamSearchService::HISTORY_PER_PAGE)->withQueryString();
        // p130: «Resultado» = lo que se muestra al abrirla (D-58: +5 %), por moneda; sin nada, el motivo. Parámetros de la
        // estrategia cambiados desde la búsqueda (las anteriores a p130 no los guardaron: «editada después»).
        $current = (array) ($run->strategy?->config ?? []);
        $editedAt = $run->strategy?->updated_at;
        $found = $reasons = $changed = $labelled = [];
        foreach ($history as $h) {
            $rows = (array) ($h->results['rows'] ?? []);
            $labelled[$h->id] = $this->labelCounts($h, $rows);
            // p136: con el mismo filtro que la pantalla de resultados (se puede crear y las de «mismo resultado» una vez)
            $found[$h->id] = SearchResultSummary::countsBySymbol($rows, fn (array $row) => $this->service->creatable($h, $row),
                fn (array $row) => SearchResultSummary::sameResultKey($row, $this->service->summarize($row, $this->service->symbolsFor($h, $row, 'survivors'))));
            $reasons[$h->id] = $h->status === 'done'
                // p136: desde entonces la búsqueda ya no guarda lo que no llega a +5 %: cuántas ganaron en los dos tramos lo dice passed_both
                ? SearchResultSummary::emptyReason((array) ($h->results ?? []), (int) ($h->results['passed_both'] ?? count($rows)), array_sum($found[$h->id])) : null;
            $changed[$h->id] = $h->strategy_config !== null
                ? SearchResultSummary::changedParams((array) $h->strategy_config, $current)
                : ($editedAt && $h->created_at && $editedAt->gt($h->created_at) ? ['la estrategia se editó después de esta búsqueda'] : []);
            $h->unsetRelations();
            $h->setAttribute('results', null);   // no viaja a la vista (puede ser grande)
        }

        return view('param-search.show', [
            'run'     => $run,
            'history' => $history,
            'found'   => $found,
            'reasons' => $reasons,
            'changed' => $changed,
            'labelled' => $labelled,
            'labelDefs' => SearchLabels::LABELS,
            'labels'  => ['15' => '15m', '60' => '1h', '120' => '2h', '240' => '4h', 'D' => '1D'],
            'focuses' => ParamSearchService::FOCUSES,
            'codeMd5' => $run->strategy?->code !== null ? md5($run->strategy->code) : null,
        ]);
    }

    /**
     * p139 (D-80): cuántas configuraciones de la búsqueda tienen cada etiqueta y cuántas la alerta ('loss'), contando
     * lo mismo que muestra la pantalla (se pueden crear; las de «mismo resultado» una vez).
     * @return array<string,int>
     */
    private function labelCounts(ParamSearchRun $h, array $rows): array
    {
        $out = $seen = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! $this->service->creatable($h, $row)) {
                continue;
            }
            $sum = $this->service->summarize($row, $this->service->symbolsFor($h, $row, 'survivors'));
            $key = SearchResultSummary::sameResultKey($row, $sum);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            foreach (SearchLabels::for($sum, $row) as $l) {
                $out[$l] = ($out[$l] ?? 0) + 1;
            }
            if (SearchLabels::lossAlert($sum)) {
                $out['loss'] = ($out['loss'] ?? 0) + 1;
            }
        }

        return $out;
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

    public function start(Request $request, Strategy $strategy): JsonResponse
    {
        $data = $this->validateStart($request);
        try {
            $run = $this->service->start($strategy, $data['mode'], $data['intervals'] ?? [], $data['symbols'], $request->user()?->id,
                $data['focus'], $data['sltp']);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'run' => $this->state($run->fresh('strategy'))]);
    }

    /** "Buscar en todas las estrategias": una búsqueda en cola por estrategia activa; corren una tras otra. */
    public function startAll(Request $request): JsonResponse
    {
        $data = $this->validateStart($request);
        $out = $this->service->startAll($data['mode'], $data['intervals'] ?? [], $data['symbols'], $request->user()?->id, $data['focus'],
            $data['sltp']);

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
        ]);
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
    public function destroy(ParamSearchRun $run): JsonResponse
    {
        try {
            $this->service->delete($run);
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
        $created = $this->service->createdStates($run);   // conciliado con los backtests que existen (RQ-01.2)
        $rows = [];
        foreach ($run->results['rows'] ?? [] as $row) {
            if (! $this->service->meetsMinReturn($run, $row)) {   // D-58: menos de +5 % en 24 meses: no se muestra
                continue;
            }
            $summary = $this->service->summarize($row, $this->service->symbolsFor($run, $row, $mode));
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
                'creatable'  => $this->service->creatable($run, $row),
                'is'         => $row['is'],
                'oos'        => $row['oos'],
                'val'        => $row['val'] ?? null,
                // v4 (D-38 1A): prueba final, el último 20 % que no eligió ni aceptó; solo se muestra
                'test'       => $row['test'] ?? null,
                // p132: etapa en que se probó, zona de SL/TP (vecinos que ganan) y filtro probado
                'meta'       => $row['meta'] ?? null,
                // symbols: lista para la columna "Monedas que ganan" (sobrevivientes + descartadas); las métricas son de las sobrevivientes
                'summary'    => ['symbols' => array_values(array_unique(array_merge($this->service->symbolsFor($run, $row, $mode), $row['discarded'] ?? [])))]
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
        // Orden: métrica del enfoque ↓ (v3; antes, retorno total), luego retorno total, estrellas y consistencia
        $key = ParamSearchService::FOCUS_SORT[$run->results['focus'] ?? 'gain'] ?? 'total_return_pct';
        usort($rows, fn ($a, $b) => [$b['summary'][$key], $b['summary']['total_return_pct'], $b['summary']['rating'], $b['summary']['consist_pct']]
            <=> [$a['summary'][$key], $a['summary']['total_return_pct'], $a['summary']['rating'], $a['summary']['consist_pct']]);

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
        ];
    }
}
