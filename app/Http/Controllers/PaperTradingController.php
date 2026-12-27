<?php

namespace App\Http\Controllers;

use App\Services\LivePrices;
use App\Services\PaperSize;
use App\Support\RealRisk;
use App\Support\SizeLight;
use App\Support\StrategyLabel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use App\Models\PaperTrade;
use App\Models\PaperStrategyConfig;

class PaperTradingController extends Controller
{
    /** Saldo virtual de Paper (python-engine/trading/paper_trader.py: VIRTUAL_BALANCE; una prueba vigila que coincidan). */
    public const VIRTUAL_BALANCE = 10000.0;

    public function index(Request $request)
    {
        $month    = $this->resolveMonth($request);
        $start    = $month->copy()->startOfMonth();
        $end      = $month->copy()->endOfMonth();

        // Filtros
        $filterStrategy = $request->query('strategy', 'all');
        $filterSymbol   = $request->query('symbol', 'all');
        $filterInterval = $request->query('interval', 'all');
        $filterResult   = $request->query('result', 'all');

        // Posiciones abiertas (sin filtro de mes, siempre se muestran)
        $openQuery = PaperTrade::open()->orderBy('entry_time', 'desc');
        if ($filterStrategy !== 'all') $openQuery->where('strategy', 'like', StrategyLabel::likePrefix($filterStrategy));
        if ($filterSymbol   !== 'all') $openQuery->where('symbol', $filterSymbol);
        if ($filterInterval !== 'all') $openQuery->where('interval', $filterInterval);
        $openTrades = $openQuery->get();

        // p204: la pantalla no espera al motor: pinta los precios guardados si aún valen y el navegador pide los demás al abrir
        $prices = LivePrices::fresh();
        foreach ($openTrades as $trade) {
            $trade->current_price    = $prices[$trade->symbol] ?? null;
            $trade->floating_pnl_pct = self::floatingPct($trade, $trade->current_price);
        }
        // Pendiente de auditoría (dueño 06-dic, p153): la operación sigue con el código con que abrió (config_snapshot);
        // si la config ya tiene otro código, se marca «código anterior». Una consulta para todas las abiertas.
        $outdated = $openTrades->isEmpty() ? [] : array_flip(array_map('intval', DB::table('paper_trades as pt')
            ->join('paper_strategy_configs as psc', 'psc.id', '=', 'pt.paper_strategy_config_id')
            ->whereIn('pt.id', $openTrades->pluck('id'))
            ->whereNotNull('pt.strategy_code_md5')
            ->whereRaw("coalesce(psc.params->>'strategy_code', '') <> ''")
            ->whereRaw("pt.strategy_code_md5 <> md5(psc.params->>'strategy_code')")
            ->pluck('pt.id')->all()));
        foreach ($openTrades as $trade) {
            $trade->code_outdated = isset($outdated[(int) $trade->id]);
        }

        // Operaciones cerradas del mes con filtros
        $closedQuery = PaperTrade::closed()
            ->whereBetween('entry_time', [$start, $end]);
        if ($filterStrategy !== 'all') $closedQuery->where('strategy', 'like', StrategyLabel::likePrefix($filterStrategy));
        if ($filterSymbol   !== 'all') $closedQuery->where('symbol', $filterSymbol);
        if ($filterInterval !== 'all') $closedQuery->where('interval', $filterInterval);
        if ($filterResult === 'win')  $closedQuery->where('pnl', '>', 0);
        if ($filterResult === 'loss') $closedQuery->where('pnl', '<=', 0);
        $closedTrades = $closedQuery->orderBy('exit_time', 'desc')->get();

        // KPIs consolidados
        $totalClosed  = $closedTrades->count();
        $wins         = $closedTrades->where('pnl', '>', 0)->count();
        $winRate      = $totalClosed > 0 ? round($wins / $totalClosed * 100, 2) : 0;
        $totalPnlPct  = round($closedTrades->sum('pnl_pct'), 4);
        $grossProfit  = $closedTrades->where('pnl', '>', 0)->sum('pnl');
        $grossLoss    = abs($closedTrades->where('pnl', '<=', 0)->sum('pnl'));
        $profitFactor = $grossLoss > 0 ? round($grossProfit / $grossLoss, 2) : null;

        // Equity curve en %
        $equityCurvePct = [0];
        foreach ($closedTrades->sortBy('exit_time') as $trade) {
            $equityCurvePct[] = round(end($equityCurvePct) + (float) $trade->pnl_pct, 4);
        }

        // Opciones para los filtros (Híbrido: Activas actualmente + Historial del mes)
        $monthTrades = PaperTrade::where('status', 'open')
            ->orWhere(function($q) use ($start, $end) {
                $q->where('status', 'closed')->whereBetween('entry_time', [$start, $end]);
            });

        $extractBaseName = function($name) {
            $parts = explode(' — ', $name);
            return trim($parts[0]);
        };

        $histStrategiesRaw = (clone $monthTrades)->distinct()->pluck('strategy')->toArray();
        $histStrategies = array_map($extractBaseName, $histStrategiesRaw);
        
        $histSymbols    = (clone $monthTrades)->distinct()->pluck('symbol')->toArray();
        $histIntervals  = (clone $monthTrades)->distinct()->pluck('interval')->toArray();

        $activeConfigs = PaperStrategyConfig::where('active', true)->get();
        $actStrategiesRaw = $activeConfigs->pluck('display_name')->toArray();
        $actStrategies = array_map($extractBaseName, $actStrategiesRaw);
        
        $actSymbols    = $activeConfigs->pluck('symbol')->toArray();
        $actIntervals  = $activeConfigs->pluck('interval')->toArray();

        $filterOptions = [
            'strategies' => collect(array_merge($actStrategies, $histStrategies))->unique()->sort()->values()->toArray(),
            'symbols'    => collect(array_merge($actSymbols, $histSymbols))->unique()->sort()->values()->toArray(),
            'intervals'  => collect(array_merge($actIntervals, $histIntervals))->unique()->sort()->values()->toArray(),
        ];

        // RQ-01.5: el diagnóstico es informativo; si falla, la pantalla de Paper sigue igual sin la sección
        try {
            $diagnostics = app(\App\Services\PaperDiagnostics::class)->overview();
        } catch (\Throwable $e) {
            Log::warning('Diagnóstico de Paper no disponible: ' . $e->getMessage());
            $diagnostics = null;
        }

        $pause = app(\App\Services\PaperPause::class);
        $pausedAt = $pause->pausedAt();

        // p207 (D-135): riesgo y semáforo de Paper; como en Trading, solo administración (es configuración)
        $showLight = Gate::allows('viewAnalysisTools');

        return view('paper-trading.index', [
            'showLight'       => $showLight,
            'size'            => $showLight ? app(PaperSize::class)->state() : null,
            'pausedAt'        => $pausedAt,                                   // p143 (D-84)
            'pauseCounts'     => $pausedAt ? $pause->counts() : null,
            'diagnostics'     => $diagnostics,
            'openTrades'      => $openTrades,
            'closedTrades'    => $closedTrades,
            'totalClosed'     => $totalClosed,
            'wins'            => $wins,
            'winRate'         => $winRate,
            'totalPnlPct'     => $totalPnlPct,
            'profitFactor'    => $profitFactor,
            'equityCurvePct'  => $equityCurvePct,
            'selectedMonth'   => $month,
            'availableMonths' => $this->availableMonths(),
            'filterOptions'   => $filterOptions,
            'filterStrategy'  => $filterStrategy,
            'filterSymbol'    => $filterSymbol,
            'filterInterval'  => $filterInterval,
            'filterResult'    => $filterResult,
        ]);
    }

    /** p143 (D-84): pausa solo Paper; las abiertas se siguen vigilando. */
    public function pause()
    {
        \Illuminate\Support\Facades\Gate::authorize('viewAnalysisTools');
        app(\App\Services\PaperPause::class)->pause(auth()->id());

        return back()->with('status', 'Paper pausado: no abrirá operaciones nuevas; las abiertas se siguen vigilando.');
    }

    /** p143 (D-84): enciende Paper; mode=wipe borra antes todas sus operaciones (con respaldo), mode=keep las conserva. */
    public function resume(Request $request)
    {
        \Illuminate\Support\Facades\Gate::authorize('viewAnalysisTools');
        $mode = $request->validate(['mode' => 'required|in:keep,wipe'])['mode'];
        try {
            $r = app(\App\Services\PaperPause::class)->resume($mode === 'wipe', auth()->id());
        } catch (\Throwable $e) {
            Log::error('[PAPER] no se pudo encender: ' . $e->getMessage());

            return back()->with('error', 'No se pudo encender Paper (sigue pausado y no se borró nada): ' . $e->getMessage());
        }
        $msg = $mode === 'wipe'
            ? "Paper encendido desde cero: se borraron {$r['closed']} operación(es) cerradas y {$r['open']} abierta(s)."
            : 'Paper encendido con su historial.';

        return back()->with('status', $msg);
    }

    /** p207 (D-135): riesgo por operación y semáforo de Paper, para todas las configuraciones. Vale desde la próxima operación. */
    public function size(Request $request, PaperSize $size)
    {
        Gate::authorize('viewAnalysisTools');
        $v = $request->validate(['risk_pct' => ['required', 'numeric', 'min:' . RealRisk::MIN, 'max:' . RealRisk::MAX]] + SizeLight::rules(),
            [], ['risk_pct' => 'riesgo por operación'] + SizeLight::FIELD_NAMES);
        $light = SizeLight::fromForm($v);
        $size->save(round((float) $v['risk_pct'], 2), $light, $request->user()->id);
        $now = $size->state();

        return back()->with('status', 'Paper: riesgo ' . RealRisk::fmt($now['risk']) . ' por operación; ' . SizeLight::savedText($light, $now['cfg']['window'])
            . '. Vale desde la próxima operación; las abiertas no cambian.');
    }

    public function live(Request $request)
    {
        $openTrades = PaperTrade::open()->get(['id', 'symbol', 'side', 'entry_price', 'size']);
        $prices = LivePrices::get($openTrades->pluck('symbol'));   // p204: todas en paralelo y compartidas unos segundos

        $data = $openTrades->map(function ($trade) use ($prices) {
            $price = $prices[$trade->symbol] ?? null;
            return [
                'id'               => $trade->id,
                'current_price'    => $price,
                'floating_pnl_pct' => self::floatingPct($trade, $price),
            ];
        });

        return response()->json(['status' => 'ok', 'data' => $data]);
    }

    /** Resultado flotante en % del saldo virtual: la cuenta de PaperTrader.calculate_floating_pnl_pct (motor). */
    public static function floatingPct(PaperTrade $trade, ?float $price): ?float
    {
        if ($price === null) {
            return null;
        }
        $move = $price - (float) $trade->entry_price;

        return round(($trade->side === 'long' ? $move : -$move) * (float) $trade->size / self::VIRTUAL_BALANCE * 100, 4);
    }

    private function resolveMonth(Request $request): Carbon
    {
        $requested = $request->query('mes');
        $month = $requested
            ? Carbon::createFromFormat('Y-m', $requested)->startOfMonth()
            : now()->startOfMonth();

        $earliestAllowed = $this->earliestAllowedMonth();
        if ($month->lessThan($earliestAllowed))          $month = $earliestAllowed->copy();
        if ($month->greaterThan(now()->startOfMonth()))  $month = now()->startOfMonth();
        return $month;
    }

    private function earliestAllowedMonth(): Carbon
    {
        // (el límite de 8 meses del inversionista se quitó en p87: el inversionista ya no ve Paper, D-46)
        $firstTrade = PaperTrade::orderBy('entry_time', 'asc')->first();
        return $firstTrade
            ? Carbon::parse($firstTrade->entry_time)->startOfMonth()
            : now()->startOfMonth()->subYears(2);
    }

    private function availableMonths(): array
    {
        $earliest = $this->earliestAllowedMonth();
        $current  = now()->startOfMonth();
        $months   = [];
        $cursor   = $current->copy();
        while ($cursor->greaterThanOrEqualTo($earliest)) {
            $months[] = [
                'value' => $cursor->format('Y-m'),
                'label' => ucfirst($cursor->translatedFormat('F Y')),
            ];
            $cursor->subMonth();
        }
        return $months;
    }

    /** p198 (D-123): indicadores de la estrategia para la gráfica; solo administración */
    public function tradeIndicators(int $trade)
    {
        Gate::authorize('viewAnalysisTools');
        $r = \App\Services\TradeIndicators::load('paper', $trade);

        return response()->json($r['body'], $r['status']);
    }

    /** p192 (D-117): gráfica de velas de una operación; estrategia y configuración, solo administración */
    public function tradeChart(Request $request, int $trade)
    {
        Gate::authorize('viewPaperTrading');
        $data = \App\Services\TradeChart::load('paper', $trade, is_string($request->query('tf')) ? $request->query('tf') : null,
            Gate::allows('viewAnalysisTools'));

        return $data === null ? response()->json(['message' => 'Operación no encontrada.'], 404) : response()->json($data);
    }

    /** p173 (D-104): ventana «Configuración usada al abrir» de una operación (solo admin; datos en TradeConfigView) */
    public function tradeConfig(int $trade)
    {
        Gate::authorize('viewAnalysisTools');
        $data = \App\Services\TradeConfigView::load('paper', $trade);
        abort_if($data === null, 404);

        return response()->json(['html' => view('trades._config_modal', $data)->render()]);
    }
}
