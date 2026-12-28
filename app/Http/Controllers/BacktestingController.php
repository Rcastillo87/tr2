<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Models\CollectorConfig;
use App\Models\PaperStrategyConfig;
use App\Models\Backtest;
use App\Models\Strategy;
use App\Services\StrategyConfigSync;
use App\Support\BacktestOrigin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class BacktestingController extends Controller
{
    private function getStrategies()
    {
        return \App\Models\Strategy::where('active', true)->orderBy('name')->get();
    }

    /**
     * Vista 1: Lista de estrategias activas en Paper Trading.
     * Punto de entrada al módulo de Backtesting.
     */


    public function index()
    {
        // Redirigir al Hub unificado de Estrategias
        return redirect()->route('strategies.index');
    }

    public function executeAjax(Request $request)
    {
        \Illuminate\Support\Facades\Log::info('EXECUTE AJAX backtest_id: ' . $request->input('backtest_id'));
        Gate::authorize('viewAnalysisTools');

        $strategyId = $request->input('strategy_id');
        $strategy = \App\Models\Strategy::find($strategyId);
        $selectedSymbols = $request->input('symbols', []);

        if (!$strategy) {
            return response()->json(['success' => false, 'error' => 'Estrategia no encontrada.']);
        }
        if (empty($selectedSymbols)) {
            return response()->json(['success' => false, 'error' => 'Debes seleccionar al menos un símbolo.']);
        }

        $months = filter_var($request->input('months', 6), FILTER_VALIDATE_INT);
        if ($months === false || $months < 1 || $months > 60) {   // F-03
            return response()->json(['success' => false, 'error' => 'Meses: debe ser un número entero entre 1 y 60.']);
        }
        $end = now()->subMonthNoOverflow()->endOfMonth();
        // D-70: sin desborde (desde el 31 de un mes, subMonths caía en el mes siguiente: «24 meses» corría 23)
        $start = $end->copy()->subMonthsNoOverflow($months - 1)->startOfMonth();

        // El motor sube el trailing fijo < 1% a 1% (escudo anti-comisiones): se rechaza aquí para que
        // el backtest corra exactamente lo que muestra la UI.
        if ($request->input('trailing_mode') === 'fixed' && (float) $request->input('trailing_distance_pct', 1.0) < 1.0) {
            return response()->json(['success' => false, 'error' => 'El trailing fijo debe ser al menos 1.0% (con menos, las comisiones y el ruido lo cierran casi siempre en pérdida).']);
        }

        $slippage = (float) $request->input('slippage_pct', 0.05);
        if ($slippage < 0 || $slippage > 1) {
            return response()->json(['success' => false, 'error' => 'El slippage debe estar entre 0% y 1% por lado.']);
        }

        $overrideConfig = $request->input('strategy_config_override');
        $finalConfig = $strategy->config;
        if (!empty($overrideConfig)) {
            $decoded = json_decode($overrideConfig, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                // Nunca ejecutar en silencio con otra configuración distinta a la escrita
                return response()->json(['success' => false, 'error' => 'Los parámetros de la estrategia (JSON) no son válidos: '
                    . json_last_error_msg() . '. Corrígelos antes de ejecutar el backtest.']);
            }
            $typeError = \App\Services\BacktestPayload::configOverrideError((array) ($strategy->config ?? []), $decoded);   // N-08
            if ($typeError !== null) {
                return response()->json(['success' => false, 'error' => $typeError]);
            }
            $finalConfig = \App\Services\BacktestPayload::mergeConfig((array) ($strategy->config ?? []), $decoded);   // F-05
        }

        // Regímenes permitidos: el formulario marca la presencia del bloque (allowed_regimes_present) para que
        // "ninguno marcado" no se confunda con "no enviado" (= los de la estrategia).
        $allowedRegimes = null;
        if ($request->has('allowed_regimes_present')) {
            $allowedRegimes = array_values(array_intersect(Strategy::REGIMES, (array) $request->input('allowed_regimes', [])));
            if ($request->has('regime_filter') && $allowedRegimes === []) {
                return response()->json(['success' => false, 'error' => 'Filtro de régimen: elige al menos un régimen permitido (sin ninguno no se abriría ninguna operación).']);
            }
        }

        $resultsData = [];
        $warnings = [];
        $totalTrades = 0;
        $tradesBySymbol = [];
        $rStats = [];
        $closedAtEnd = 0;
        $totalWins = 0;
        $totalPnl = 0;
        $grossProfit = 0.0;
        $grossLoss = 0.0;
        $maxDd = null;        // null = el motor no informó drawdown
        $maxDdFloat = null;

        // 1. RESTAURAMOS LA CREACIÓN DEL PAYLOAD POR CADA MONEDA
        $payloads = [];
        foreach ($selectedSymbols as $sym) {
            $payloads[$sym] = [
                'strategy' => $strategy->name,
                'strategy_code' => $strategy->code,
                'strategy_config' => $finalConfig,
                'symbol' => $sym,
                'interval' => $request->input('interval', '60'),
                'initial_balance' => (float) $request->input('initial_balance', 10000), // FIX: Ya no está quemado
                'risk_per_trade_pct' => (float) $request->input('risk_per_trade_pct', 1.0),
                'commission_pct' => (float) $request->input('commission_pct', 0.055),
                'slippage_pct' => (float) $request->input('slippage_pct', 0.05), // % por lado, en contra
                'sl_pct' => (float) $request->input('sl_pct', 1.5),
                'tp_pct' => (float) $request->input('tp_pct', 3.0),
                'be_pct' => (float) $request->input('be_pct', 2.0),
                'max_duration' => (int) $request->input('max_duration', 24),
                'max_duration_profit' => $request->has('max_duration_profit'),
                'close_on_opposite' => $request->has('close_on_opposite'),
                'regime_filter' => $request->has('regime_filter'),
                'regime_adx_trending' => (float) $request->input('regime_adx_trending', 25),
                'regime_adx_ranging' => (float) $request->input('regime_adx_ranging', 20),
                'regime_ambiguous_as' => match(strtolower($request->input('regime_ambiguous_as', 'lateral'))) {
                    'tendencia', 'trending' => 'TRENDING',
                    'ignorar' => 'NO_OPERAR',
                    default => 'RANGING',
                },
                'walk_forward' => true, 'n_windows' => 5, 'monthly_breakdown' => true,
                
                // FIX: Parámetros de Trailing completos
                'trailing_mode' => $request->input('trailing_mode', 'none') !== 'none' ? $request->input('trailing_mode') : null,
                'trailing_distance_pct' => (float) $request->input('trailing_distance_pct', 1.0),
                'trailing_activation_buffer_pct' => (float) $request->input('trailing_activation_buffer_pct', 0.0),
                'trailing_atr_mult' => (float) $request->input('trailing_atr_mult', 2.0),
                
                // FIX: Filtros
                'macro_trend_filter' => $request->has('macro_trend_filter'),
                'btc_trend_filter' => $request->has('btc_trend_filter'),
                'volume_filter' => $request->has('volume_filter'),
                'volume_filter_period' => (int) $request->input('volume_filter_period', 20),
                'volume_filter_mult' => (float) $request->input('volume_filter_mult', 1.2),

                'start_date' => $start->format('Y-m-d'), 'end_date' => $end->format('Y-m-d'),
            ];
            // Protección por volatilidad: solo si vino en el request (no está en el formulario); si no, manda el JSON (F-01)
            $payloads[$sym] += \App\Services\BacktestPayload::volatility($request->all());
            // D-45: SL y TP automáticos (solo si alguno no es «fijo»; si no, el payload queda como siempre)
            $payloads[$sym] += \App\Services\BacktestPayload::levels($request->all());
            // D-73 (p131): cierre parcial en el TP (solo si no es 100 %; si no, el payload queda como siempre)
            $payloads[$sym] += \App\Services\BacktestPayload::partialTp($request->all());
            // Los valores de la UI SIEMPRE sobrescriben el JSON
            $payloads[$sym]['macro_trend_filter'] = $request->has('macro_trend_filter');
            $payloads[$sym]['volume_filter'] = $request->has('volume_filter');
            if ($request->has('volume_filter')) {
                $payloads[$sym]['volume_filter_period'] = (int) $request->input('volume_filter_period', 20);
                $payloads[$sym]['volume_filter_mult'] = (float) $request->input('volume_filter_mult', 1.2);
            }
            $payloads[$sym]['regime_filter'] = $request->has('regime_filter');
            if ($allowedRegimes !== null) {   // sin el formulario nuevo (p. ej. desde la búsqueda): los de la estrategia
                $payloads[$sym]['allowed_regimes'] = $allowedRegimes;
            }
        }

        // F-03: valores imposibles se rechazan aquí con un mensaje claro (mismas reglas que Python)
        foreach ($payloads as $payload) {
            if (($err = \App\Services\BacktestPayload::validate($payload)) !== null) {
                return response()->json(['success' => false, 'error' => $err]);
            }
        }

        // 2. EJECUCIÓN SECUENCIAL (UNA A UNA) PARA EVITAR RACE CONDITIONS
        \Illuminate\Support\Facades\Log::info('PAYLOAD FINAL ENVIADO A PYTHON:', $payloads[array_key_first($payloads)] ?? []);

        $responses = [];
        foreach ($payloads as $sym => $payload) {
            $responses[$sym] = \Illuminate\Support\Facades\Http::withHeaders([
                'X-Internal-API-Key' => config('trading.python_internal_api_key'),
            ])->timeout(120)->post(config('trading.python_engine_url') . '/v1/backtest/run', $payload);
        }

        // 3. PROCESAMIENTO DE RESULTADOS
        foreach ($selectedSymbols as $sym) {
            try {
                $response = $responses[$sym] ?? null;
                if (!$response) {
                    return response()->json(['success' => false, 'error' => "No se recibió respuesta para $sym."]);
                }
                if (!$response->successful()) {
                    return response()->json(['success' => false, 'error' => "Error en $sym: " . $response->body()]);
                }

                $res = $response->json('result');
                $warnings = array_merge($warnings ?? [], $response->json('warnings') ?? []);
                $summary = [
                    'symbol' => $sym,
                    'aggregate_metrics' => $res['aggregate_metrics'] ?? [],
                    'monthly_breakdown' => $res['monthly_breakdown'] ?? [],
                    'passed' => $res['passed'] ?? false,
                ];
                $resultsData[] = $summary;

                $agg = $summary['aggregate_metrics'];
                $totalTrades += $agg['total_trades'] ?? 0;
                // Trades/mes por moneda (RQ-01.1): cerrados por la estrategia, sin el cierre forzado al final del rango
                $atEnd = (int) ($res['closed_at_end'] ?? 0);
                $closedAtEnd += $atEnd;
                $tradesBySymbol[$sym] = max(0, (int) ($agg['total_trades'] ?? 0) - $atEnd);
                $rStats[$sym] = $agg['r_stats'] ?? null;   // p209 (D-136)
                $totalWins += $agg['winning_trades'] ?? 0;
                $totalPnl += $agg['total_return_pct'] ?? 0;
                $grossProfit += (float) ($agg['gross_profit'] ?? 0);
                $grossLoss += (float) ($agg['gross_loss'] ?? 0);
                // Drawdown consolidado = el peor de las monedas (Fase 12 · 4A, D-38)
                if (isset($agg['max_drawdown_pct'])) {
                    $maxDd = max($maxDd ?? 0.0, (float) $agg['max_drawdown_pct']);
                }
                if (isset($agg['max_drawdown_floating_pct'])) {
                    $maxDdFloat = max($maxDdFloat ?? 0.0, (float) $agg['max_drawdown_floating_pct']);
                }
            } catch (\Throwable $e) {
                return response()->json(['success' => false, 'error' => "Error procesando $sym: " . $e->getMessage()]);
            }
        }

        $bePct = (float) $request->input('be_pct', 2.0);
        $tpPct = (float) $request->input('tp_pct', 3.0);
        $autoLevels = \App\Services\BacktestPayload::levels($request->all()) !== [];   // D-45: niveles por operación
        if ($autoLevels && ($request->input('sl_level_mode') === 'atr') && ($request->input('tp_level_mode', 'fixed') === 'fixed')) {
            $warnings[] = 'AVISO: SL automático con TP fijo: en las operaciones donde el SL sale más grande que el TP '
                . 'se arriesga más de lo que se puede ganar. Revisa el resultado.';
        }
        if (! $autoLevels && $bePct > 0 && $tpPct > 0 && $bePct >= $tpPct) {
            $warnings[] = "AVISO: el break-even nunca se activa (BE {$bePct}% >= TP {$tpPct}%). El TP cierra toda la "
                . 'posición antes de llegar al nivel de BE. Usa un BE menor que el TP (p. ej. la mitad) o desactívalo.';
        }

        if ($totalTrades === 0) {
            $warnings[] = 'Resultado: 0 operaciones generadas. Posible causa: Filtros muy estrictos o falta de señales en el período.';
        } elseif ($totalPnl < -50) {
            $warnings[] = 'ALERTA: Retorno catastrófico (' . round($totalPnl, 2) . '%). La estrategia está sobre-operando (Overtrading) y las comisiones se están comiendo la cuenta. Prueba en una temporalidad mayor (H1 o H4).';
        }

        if (empty($resultsData)) {
            return response()->json(['success' => false, 'error' => 'No se obtuvieron resultados.']);
        }

        $winRate = $totalTrades > 0 ? round($totalWins / $totalTrades * 100, 2) : 0;
        // PF global sobre TODAS las operaciones (no el promedio de los PF por símbolo).
        // Sin pérdidas: 999.99, el mismo tope que se guarda en paper_strategy_configs.
        $profitFactor = $grossLoss > 0 ? round($grossProfit / $grossLoss, 2) : ($grossProfit > 0 ? 999.99 : 0);

        // D-70: meses con el retorno REAL de cada moneda (sobre el saldo al empezar el mes); el consolidado suma las
        // monedas mes a mes (igual que results.blade.php). El retorno consolidado es la suma de los retornos de las
        // monedas ($totalPnl): el mismo número que muestra cada fila (antes, la suma de los % de cada operación).
        $monthlyTotals = [];
        $builtList = [];
        foreach ($resultsData as $ind) {
            $initial = (float) ($ind['aggregate_metrics']['initial_balance'] ?? 10000);
            $builtList[] = $built = \App\Support\BacktestMonths::build($ind['monthly_breakdown'] ?? [], $initial);
            foreach ($built as $k => $mm) {
                $monthlyTotals[$k] = ($monthlyTotals[$k] ?? 0) + $mm['pct'];
            }
        }
        $avgGlobal = count($monthlyTotals) > 0 ? array_sum($monthlyTotals) / count($monthlyTotals) : 0;
        // p173 (D-105): consistencia = meses positivos / meses con operaciones (la misma función que la pantalla)
        $consistGlobal = \App\Support\BacktestMonths::activeConsistency($builtList, $monthlyTotals)['pct'];

        $result = [
            'strategy' => $strategy->name,
            'interval' => $request->input('interval', '60'),
            'symbols_list' => $selectedSymbols,
            'aggregate_metrics' => [
                'total_trades' => $totalTrades,
                'winning_trades' => $totalWins,
                'win_rate' => $winRate,
                'total_return_pct' => round($totalPnl, 2),
                'sharpe_ratio' => count($resultsData) > 0 ? round(collect($resultsData)->avg('aggregate_metrics.sharpe_ratio'), 2) : 0,
                'profit_factor' => $profitFactor,
                'max_drawdown_pct' => $maxDd,
                'max_drawdown_floating_pct' => $maxDdFloat,
            ],
            'individual_results' => $resultsData,
            'save_payload' => [
                'backtest_id' => request('backtest_id'),
                'hash' => md5($strategyId . '_' . implode(',', $selectedSymbols) . '_' . $request->input('interval', '60') . '_' . $months . '_' . $request->input('sl_pct', 1.5) . '_' . $request->input('tp_pct', 3.0)),
                'strategy_id' => $strategyId,
                'symbols' => $selectedSymbols,
                'interval' => $request->input('interval', '60'),
                'months' => $months,
                'config_params' => array_values($payloads)[0] ?? [],
                'strategy_snapshot' => ['code' => $strategy->code, 'config' => $finalConfig],
                'metrics' => [
                    'total_trades' => $totalTrades,
                    'win_rate' => $winRate,
                    'sharpe_ratio' => count($resultsData) > 0 ? round(collect($resultsData)->avg('aggregate_metrics.sharpe_ratio'), 2) : 0,
                    'profit_factor' => $profitFactor,
                    'avg_monthly_pnl' => round($avgGlobal, 2),
                    'consist_pct' => $consistGlobal,
                    'max_drawdown_pct' => $maxDd,
                    'max_drawdown_floating_pct' => $maxDdFloat,
                    'trades_by_symbol' => $tradesBySymbol,
                    'closed_at_end' => $closedAtEnd,
                    'r_stats' => array_filter($rStats),
                ]
            ]
        ];

        // Firma de integridad: lo que vuelva en "Guardar" debe ser exactamente lo ejecutado.
        $result['save_payload']['signed_total_trades'] = $totalTrades;
        $result['save_payload']['signature'] = StrategyConfigSync::sign(
            self::saveSignatureFields($result['save_payload'], $totalTrades)
        );

        // Renderizar la vista parcial y devolverla como HTML
        $prevBacktest = $request->input('backtest_id') ? \App\Models\Backtest::find($request->input('backtest_id')) : null;
        
                
        
        $html = view('backtesting.partials.results', [
            'result' => $result,
            'implementParams' => array_values($payloads)[0] ?? [],
            'prevBacktest' => $prevBacktest,
            'warnings' => $warnings
        ])->render();

        return response()->json(['success' => true, 'html' => $html, 'warnings' => $warnings ?? []]);
    }

    public function run(Request $request)
    {
        Gate::authorize('viewAnalysisTools');

        $result          = null;
        $implementParams = null;
        $error           = null;
        $old_session     = null;

        $strategies = $this->getStrategies();
        $symbols   = array_values((array) CollectorConfig::activeSymbols());
        $intervals = CollectorConfig::activeIntervals();
        $symbolBrokerMap = CollectorConfig::query()->select('symbol', 'broker')->distinct()->pluck('broker', 'symbol');

        $backtestToLoad = null;
        $strategyToLoad = null;
        
        // Si viene backtest_id, cargar el backtest Y su estrategia
        if ($request->has('backtest_id')) {
            $backtestToLoad = \App\Models\Backtest::find($request->input('backtest_id'));
            if ($backtestToLoad) {
                $strategyToLoad = $backtestToLoad->strategy;
            }
        }
        // Si no, pero viene strategy_id, cargar solo la estrategia
        elseif ($request->has('strategy_id')) {
            $strategyToLoad = \App\Models\Strategy::find($request->input('strategy_id'));
        }

        // Inicializar los símbolos seleccionados por defecto (si venimos de editar, cargar los del backtest)
        $selectedSymbols = $backtestToLoad->symbols ?? ['BTCUSDT'];

        // p171: resultado guardado para mostrar la tarjeta al abrir la edición (sin re-ejecutar)
        $savedResult = null;
        if ($backtestToLoad) {
            $bt = $backtestToLoad;
            $mRaw = $bt->metrics ?? [];
            $mArr = is_array($mRaw) ? $mRaw : (json_decode((string) $mRaw, true) ?: []);
            $sRaw = $bt->symbols ?? [];
            $sArr = is_array($sRaw) ? $sRaw : (json_decode((string) $sRaw, true) ?: []);
            $cRaw = $bt->config_params ?? [];
            $cArr = is_array($cRaw) ? $cRaw : (json_decode((string) $cRaw, true) ?: []);
            $snRaw = $bt->strategy_snapshot ?? [];
            $snArr = is_array($snRaw) ? $snRaw : (json_decode((string) $snRaw, true) ?: []);
            $savedResult = [
                'strategy'           => $bt->strategy->name ?? '—',
                'interval'           => (string) $bt->interval,
                'symbols_list'       => $sArr,
                'aggregate_metrics'  => $mArr,
                'individual_results' => $mArr['individual_results'] ?? [],
                'save_payload' => [
                    'backtest_id'       => $bt->id,
                    'strategy_id'       => $bt->strategy_id,
                    'symbols'           => $sArr,
                    'interval'          => (string) $bt->interval,
                    'months'            => (int) $bt->months,
                    'config_params'     => $cArr,
                    'strategy_snapshot' => $snArr,
                    'metrics'           => $mArr,
                    'hash'              => $bt->hash,
                ],
            ];
        }



        \Illuminate\Support\Facades\Log::info('[BACKTEST] Preparando vista. Filas de resultados: ' . count($resultsData ?? []));
        
        return view('backtesting.run', [
            'strategies' => $strategies,
            'symbols' => $symbols,
            'intervals' => $intervals,
            'symbolBrokerMap' => $symbolBrokerMap,
            'result' => $result,
            'implementParams' => $implementParams,
            'error' => $error,
            'backtestToLoad' => $backtestToLoad,
            'selectedSymbols' => $selectedSymbols ?? [],
            'strategyToLoad' => $strategyToLoad,
            'savedResult' => $savedResult,
        ]);
    }

    public function implementPaper(Backtest $backtest, StrategyConfigSync $sync)
    {
        Gate::authorize('viewAnalysisTools');

        $blocked = $this->liveBlockReason($backtest, (int) ($backtest->metrics['total_trades'] ?? 0));
        if ($blocked !== null) {
            return back()->withErrors(['error' => "No se puede implementar el backtest #{$backtest->id}: {$blocked}."]);
        }

        try {
            $summary = $sync->syncFromBacktest($backtest, StrategyConfigSync::SOURCE_IMPLEMENT, true, auth()->id());
        } catch (\Throwable $e) {
            Log::error("[IMPLEMENT] Backtest #{$backtest->id}: {$e->getMessage()}");

            return back()->withErrors(['error' => 'No se pudo implementar: ' . $e->getMessage()]);
        }

        $total = count($summary['created']) + count($summary['updated']) + count($summary['unchanged']);

        // p142 (dueño, 05-dic): se queda en la misma página (el Historial con sus filtros), como «Detener» y «Eliminar»
        return back()->with('status', "Backtest #{$backtest->id} implementado: {$total} moneda(s) activas en Paper.");
    }


    /**
     * Historial de backtests: UNA vista para todas las estrategias (p55). /history/{strategy} abre la misma vista con
     * esa estrategia filtrada (los enlaces existentes siguen funcionando); el filtro de la pantalla manda si viene.
     */
    public function history(Request $request, \App\Services\SavedBacktests $saved, ?Strategy $strategy = null)
    {
        Gate::authorize('viewAnalysisTools');
        $query = $request->query();
        if ($strategy !== null && ! array_key_exists('strategy', $query)) {
            $query['strategy'] = (string) $strategy->id;
        }
        $filters = \App\Services\SavedBacktests::filters($query);
        $rows = $saved->page($filters, (int) $request->query('page', 1));
        $strategies = Strategy::orderBy('name')->get(['id', 'name']);
        $symbols = $saved->symbols();
        $intervals = $saved->intervals();   // p155
        $labelDefs = \App\Support\SearchLabels::defs();   // p155: mismas etiquetas que «Resultados de búsqueda»; p158: con su umbral
        $sortDefs = \App\Support\SearchLabels::sortDefs();   // p188 (D-116): botones de orden, sin umbral
        $totals = DB::selectOne("SELECT count(*) AS total,
                count(*) FILTER (WHERE EXISTS (SELECT 1 FROM paper_strategy_configs c WHERE c.backtest_id = b.id AND c.active)) AS active,
                count(*) FILTER (WHERE EXISTS (SELECT 1 FROM paper_strategy_configs c WHERE c.backtest_id = b.id)
                                   AND NOT EXISTS (SELECT 1 FROM paper_strategy_configs c WHERE c.backtest_id = b.id AND c.active)) AS stopped
            FROM backtests b WHERE (?::bigint IS NULL OR b.strategy_id = ?::bigint)", [$filters['strategy'], $filters['strategy']]);
        $canSearch = Gate::allows('manageUsers');

        $preferredHolders = app(\App\Services\PreferredConfig::class)->holders();   // p144 (D-85)

        return view('backtesting.history', compact('rows', 'filters', 'strategies', 'symbols', 'intervals', 'labelDefs', 'sortDefs', 'totals', 'canSearch', 'preferredHolders'));
    }

    public function destroyBacktest(Backtest $backtest, StrategyConfigSync $sync)
    {
        Gate::authorize('viewAnalysisTools');

        $blocked = $sync->deleteBacktest($backtest, auth()->id());
        if ($blocked !== null) {
            return back()->withErrors(['error' => $blocked]);
        }

        return back()->with('status', 'Backtest eliminado del historial.');
    }


    public function saveBacktest(Request $request, StrategyConfigSync $sync)
    {
        Gate::authorize('viewAnalysisTools');

        $data = self::decodeSavePayload($request->input('save_data'));
        if ($data === null) {
            return $this->saveResponse($request, false, 'Los datos del backtest están vacíos o corruptos.');
        }

        $signed = self::saveSignatureFields($data, (int) ($data['signed_total_trades'] ?? -1));
        if (! StrategyConfigSync::verify($signed, $data['signature'] ?? null)) {
            Log::warning('[BACKTEST-SAVE] Firma inválida (payload alterado o anterior al despliegue).', ['user' => auth()->id()]);

            return $this->saveResponse($request, false, 'El resultado no coincide con lo ejecutado en el servidor. Vuelve a correr el backtest y guarda de nuevo.');
        }

        $strategyId = $signed['strategy_id'];
        $hash = StrategyConfigSync::backtestHash(
            $strategyId, $signed['symbols'], $signed['interval'], $signed['months'], $signed['config_params']
        );

        try {
            // Guardado y auto-sync en la MISMA transacción: o queda todo, o no queda nada.
            $origin = $request->attributes->get(BacktestOrigin::REQUEST_ATTRIBUTE);   // interno, no del formulario
            $outcome = DB::transaction(function () use ($data, $signed, $strategyId, $hash, $sync, $origin) {
                $backtest = null;
                if (! empty($data['backtest_id'])) {
                    $backtest = Backtest::whereKey((int) $data['backtest_id'])->lockForUpdate()->first();
                    // Un re-test solo sobrescribe backtests de la MISMA estrategia.
                    if ($backtest !== null && (int) $backtest->strategy_id !== $strategyId) {
                        $backtest = null;
                    }
                }

                $duplicate = Backtest::where('hash', $hash)
                    ->when($backtest, fn ($q) => $q->whereKeyNot($backtest->id))
                    ->first(['id']);
                if ($duplicate !== null) {
                    return ['duplicate_id' => $duplicate->id];
                }

                $metrics = (array) ($data['metrics'] ?? []);
                $metrics['total_trades'] = $signed['total_trades']; // dato firmado, no el del navegador
                $metrics = StrategyConfigSync::consistentTradeCounts($metrics, $signed['symbols']);

                if ($backtest === null) {   // el origen se fija al nacer; un re-test no lo cambia (RQ-01.3)
                    $backtest = new Backtest(BacktestOrigin::forNewBacktest($origin));
                }
                $backtest->fill([
                    'hash'              => $hash,
                    'strategy_id'       => $strategyId,
                    'symbols'           => $signed['symbols'],
                    'interval'          => $signed['interval'],
                    'months'            => $signed['months'],
                    'config_params'     => $signed['config_params'],
                    'strategy_snapshot' => (array) ($data['strategy_snapshot'] ?? []),
                    'metrics'           => $metrics,
                    'approved'          => false,
                ]);
                $backtest->save();

                // Auto-sync: solo backtests ya implementados (tienen configs en Paper).
                $syncResult = null;
                $blocked = null;
                if (PaperStrategyConfig::where('backtest_id', $backtest->id)->exists()) {
                    $blocked = $this->liveBlockReason($backtest, $signed['total_trades']);
                    if ($blocked === null) {
                        $syncResult = $sync->syncFromBacktest(
                            $backtest, StrategyConfigSync::SOURCE_BACKTEST_SAVE, null, auth()->id()
                        );
                    } else {
                        Log::warning("[CONFIG-SYNC] Backtest #{$backtest->id} guardado SIN sincronizar: {$blocked}");
                    }
                }

                return ['backtest' => $backtest, 'sync' => $syncResult, 'blocked' => $blocked];
            });
        } catch (\Throwable $e) {
            Log::error('[BACKTEST-SAVE] ' . $e->getMessage());

            return $this->saveResponse($request, false, 'Error guardando el backtest: ' . $e->getMessage());
        }

        if (isset($outcome['duplicate_id'])) {
            return $this->saveResponse($request, false, "Ya existe el backtest #{$outcome['duplicate_id']} con exactamente esta configuración.");
        }

        $backtest = $outcome['backtest'];
        $message  = 'Backtest guardado correctamente.';
        if ($outcome['blocked'] !== null) {
            $message .= " NO se sincronizó con Paper/Real: {$outcome['blocked']}.";
        } elseif ($outcome['sync'] !== null) {
            $s = $outcome['sync'];
            $message .= sprintf(
                ' Paper/Real sincronizados: %d actualizada(s), %d sin cambios, %d nueva(s), %d desactivada(s).',
                count($s['updated']), count($s['unchanged']), count($s['created']), count($s['deactivated'])
            );
        }

        return $this->saveResponse($request, true, $message, [
            'backtest_id' => $backtest->id,
            'sync'        => $outcome['sync'],
            'sync_blocked'=> $outcome['blocked'],
        ]);
    }


    /** p144 (D-85): marca o desmarca la estrategia preferida de una moneda para Real (desde el Historial). */
    public function togglePreferred(Request $request, Backtest $backtest, \App\Services\PreferredConfig $preferred)
    {
        Gate::authorize('viewAnalysisTools');
        $symbol = (string) $request->validate(['symbol' => 'required|string|max:20'])['symbol'];
        try {
            $r = $preferred->toggle($backtest->id, $symbol, auth()->id());
        } catch (\Throwable $e) {
            Log::error("[REAL] Preferida de {$symbol} (backtest #{$backtest->id}): {$e->getMessage()}");

            return back()->withErrors(['error' => "No se pudo cambiar la preferida de {$symbol}: inténtalo de nuevo."]);
        }
        if (! $r['ok']) {
            return back()->withErrors(['error' => "No se puede marcar como preferida: {$r['error']}."]);
        }

        return back()->with('status', $r['preferred']
            ? "★ Backtest #{$backtest->id} es ahora la estrategia preferida de {$symbol} en Real."
            : "{$symbol} queda sin estrategia preferida (Real usa el orden de siempre).");
    }

    public function stopPaper(Backtest $backtest, StrategyConfigSync $sync)
    {
        Gate::authorize('viewAnalysisTools');

        $count = $sync->deactivateBacktest($backtest, auth()->id());

        return back()->with('status', "Estrategia detenida: {$count} configuración(es) desactivadas (sin nuevas entradas en Paper ni Real).");
    }

    /** Motivo por el que un backtest NO puede operar en vivo, o null si es apto. */
    private function liveBlockReason(Backtest $backtest, int $totalTrades): ?string
    {
        if ($totalTrades <= 0) {
            return 'el backtest no generó operaciones';
        }
        return null;
    }

    /** Campos cubiertos por la firma HMAC del guardado (tipos normalizados). */
    private static function saveSignatureFields(array $payload, int $totalTrades): array
    {
        return [
            'strategy_id'   => (int) ($payload['strategy_id'] ?? 0),
            'symbols'       => array_values(array_map('strval', (array) ($payload['symbols'] ?? []))),
            'interval'      => (string) ($payload['interval'] ?? ''),
            'months'        => (int) ($payload['months'] ?? 0),
            'config_params' => (array) ($payload['config_params'] ?? []),
            'total_trades'  => $totalTrades,
        ];
    }

    private static function decodeSavePayload(mixed $raw): ?array
    {
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = base64_decode($raw, true);
        $data = json_decode($decoded === false ? $raw : $decoded, true);

        return is_array($data) ? $data : null;
    }

    private function saveResponse(Request $request, bool $ok, string $message, array $extra = [])
    {
        if ($request->ajax() || $request->wantsJson()) {
            return response()->json(['success' => $ok, 'message' => $message] + $extra, $ok ? 200 : 422);
        }

        return $ok
            ? redirect()->route('backtesting.run', ['backtest_id' => $extra['backtest_id'] ?? null])->with('status', $message)
            : back()->withErrors(['error' => $message]);
    }
}
