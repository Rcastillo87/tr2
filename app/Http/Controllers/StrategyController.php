<?php
namespace App\Http\Controllers;

use App\Models\Strategy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class StrategyController extends Controller
{
    public function index()
    {
        Gate::authorize('manageUsers');

        $strategies = Strategy::withCount('backtests')->orderBy('name')->get();
        
        // Obtener los Backtests reales que están en Paper
        $paperConfigs = \App\Models\PaperStrategyConfig::where('active', true)
            ->whereNotNull('backtest_id')
            ->get();
            
        $backtestIds = $paperConfigs->pluck('backtest_id')->unique();
        $backtests = \App\Models\Backtest::whereIn('id', $backtestIds)->get();
        
        $groupedPapers = [];
        foreach ($backtests as $bt) {
            $groupedPapers[$bt->strategy_id][] = $bt;
        }
        // RQ-01.1: por backtest, sus configs activas con Trades/mes y trades Paper abiertos/cerrados (una consulta agregada)
        $paperCounts = $paperConfigs->isEmpty() ? collect() : \Illuminate\Support\Facades\DB::table('paper_trades')
            ->whereIn('paper_strategy_config_id', $paperConfigs->pluck('id'))
            ->groupBy('paper_strategy_config_id')
            ->selectRaw("paper_strategy_config_id AS id, count(*) FILTER (WHERE status = 'open') AS open, count(*) FILTER (WHERE status = 'closed') AS closed")
            ->get()->keyBy('id');
        $paperByBacktest = $paperConfigs->sortBy('symbol')->groupBy('backtest_id')
            ->map(fn ($cfgs) => $cfgs->map(fn ($c) => [
                'id'     => $c->id,
                'symbol' => $c->symbol,
                'tpm'    => $c->avg_monthly_trades !== null ? (float) $c->avg_monthly_trades : null,
                'open'   => (int) ($paperCounts[$c->id]->open ?? 0),
                'closed' => (int) ($paperCounts[$c->id]->closed ?? 0),
            ])->values()->all())->all();

        // Búsqueda de configuraciones: la última de cada estrategia (chip de estado) y si hay una en curso (solo una a la vez)
        app(\App\Services\ParamSearchService::class)->reapStale();
        $latestRuns = \App\Models\ParamSearchRun::whereIn('id',
                \App\Models\ParamSearchRun::selectRaw('max(id)')->groupBy('strategy_id'))
            ->select(['id', 'strategy_id', 'status', 'intervals', 'progress_done', 'progress_total', 'finished_at'])
            ->selectRaw("coalesce(results->>'survivors', results->>'validated') AS validated")
            ->get()->keyBy('strategy_id');
        $searchActive = $latestRuns->contains(fn ($r) => in_array($r->status, \App\Models\ParamSearchRun::ACTIVE, true));
        $sbLabels = ['15' => '15m', '60' => '1h', '120' => '2h', '240' => '4h', 'D' => '1D'];
        // puesto en la cola de las búsquedas en espera (corren una a la vez, por orden de llegada)
        $sbQueue = \App\Models\ParamSearchRun::where('status', 'queued')->orderBy('id')->pluck('id')
            ->values()->flip()->map(fn ($i) => $i + 1)->all();

        return view('strategies.index', compact('strategies', 'groupedPapers', 'paperByBacktest', 'latestRuns', 'searchActive', 'sbLabels', 'sbQueue'));
    }

    public function create()
    {
        Gate::authorize('manageUsers');
        return view('strategies.form', ['strategy' => new Strategy()]);
    }

    public function store(Request $request)
    {
        Gate::authorize('manageUsers');

        $validated = $request->validate([
            'name' => 'required|string|max:100|unique:strategies,name',
            'description' => 'nullable|string|max:255',
            'code' => 'required|string',
            'config' => 'nullable|string',
        ]);

        if (!empty($validated['config'])) {
            $decoded = json_decode($validated['config'], true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw ValidationException::withMessages(['config' => 'El JSON de configuración no es válido.']);
            }
            $validated['config'] = $decoded;
        } else {
            $validated['config'] = [];
        }

        $this->runSmokeTest($validated['code'], $validated['config']);

        try {
            Strategy::create($validated);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Error creando estrategia: ' . $e->getMessage());
            throw \Illuminate\Validation\ValidationException::withMessages([
                'name' => 'Error al guardar en la base de datos: ' . $e->getMessage()
            ]);
        }
        
        if ($request->ajax() || $request->wantsJson()) {
            return response()->json(['success' => true, 'message' => 'Estrategia creada y validada correctamente.', 'redirect' => route('strategies.index')]);
        }
        return redirect()->route('strategies.index')->with('status', 'Estrategia creada y validada correctamente.');
    }

    public function edit(Strategy $strategy)
    {
        Gate::authorize('manageUsers');
        return view('strategies.form', compact('strategy'));
    }

    public function update(Request $request, Strategy $strategy)
    {
        Gate::authorize('manageUsers');

        $validated = $request->validate([
            'name' => 'required|string|max:100|unique:strategies,name,' . $strategy->id,
            'description' => 'nullable|string|max:255',
            'code' => 'required|string',
            'config' => 'nullable|string',
        ]);

        if (!empty($validated['config'])) {
            $decoded = json_decode($validated['config'], true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw ValidationException::withMessages(['config' => 'El JSON de configuración no es válido.']);
            }
            $validated['config'] = $decoded;
        } else {
            $validated['config'] = [];
        }

        $this->runSmokeTest($validated['code'], $validated['config']);

        $strategy->update($validated);
        return redirect()->route('strategies.index')->with('status', 'Estrategia actualizada y validada correctamente.');
    }

    public function toggle(Strategy $strategy)
    {
        Gate::authorize('manageUsers');
        // Pausar = no entra en «Buscar en todas», ni en Backtesting, ni en su búsqueda individual. Con configs activas en
        // Paper no se pausa (dueño, 02-dic): primero se desactivan esas configs.
        if ($strategy->active && $strategy->hasActivePaper()) {
            return back()->with('error', "No se puede pausar «{$strategy->name}»: tiene configuraciones activas en Paper. Desactívalas primero.");
        }
        $strategy->active = !$strategy->active;
        $strategy->save();
        return back()->with('status', "Estrategia {$strategy->name} " . ($strategy->active ? 'activada' : 'pausada: no entra en las búsquedas ni en Backtesting'));
    }

    public function destroy(Strategy $strategy, \App\Services\StrategyConfigSync $sync)
    {
        Gate::authorize('manageUsers');

        // D-63: con Paper operando no se borra; si no, se borra todo lo suyo (reglas en StrategyDeletionPlan)
        $r = $sync->deleteStrategy($strategy, auth()->id());

        return $r['error'] !== null ? back()->with('error', $r['error']) : back()->with('status', $r['message']);
    }

    /** Backtest real de 90 días (BTCUSDT H1, BTCUSDT H4, ETHUSDT H1): debe operar en al menos uno. */
    private function runSmokeTest(string $code, array $config = []): void
    {
        try {
            $response = Http::withHeaders([
                'X-Internal-API-Key' => config('trading.python_internal_api_key'),
            ])->timeout(120)->post(
                config('trading.python_engine_url') . '/v1/strategies/validate',
                ['code' => $code, 'type' => 'python', 'run_backtest' => true, 'config' => (object) $config]
            );

            if (!$response->successful()) {
                $errorMsg = $response->json('detail') ?? 'Error desconocido en validación.';
                throw ValidationException::withMessages([
                    'code' => "❌ Falló el Smoke Test: " . $errorMsg
                ]);
            }

            $trades = $response->json('trades');
            if ($trades !== null && $trades == 0) {
                throw ValidationException::withMessages([
                    'code' => "❌ Falló el Smoke Test: La estrategia no abrió ninguna operación en el backtest de prueba (últimos 90 días en BTCUSDT H1, BTCUSDT H4 y ETHUSDT H1). Revisa la lógica o los filtros."
                ]);
            }

        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw ValidationException::withMessages([
                'code' => "❌ Error conectando al motor de validación: " . $e->getMessage()
            ]);
        }
    }
}
