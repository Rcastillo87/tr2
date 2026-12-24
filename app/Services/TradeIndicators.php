<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * p198 (D-123): indicadores de la estrategia para la gráfica de una operación. Los calcula el motor (trading/trade_indicators.py)
 * con el código y los parámetros con que abrió. Solo administración: lo exige el controlador (viewAnalysisTools).
 */
final class TradeIndicators
{
    private const TIMEOUT = 12;

    /** @param  array<int>|null  $accountIds  Real: cuentas de quien mira (null solo en Paper). @return array{status: int, body: array<string, mixed>} */
    public static function load(string $module, int $tradeId, ?array $accountIds = null): array
    {
        if ($module === 'real' && ! ($accountIds && DB::table('real_trades')->where('id', $tradeId)->whereIn('broker_account_id', $accountIds)->first())) {
            return ['status' => 404, 'body' => ['message' => 'Operación no encontrada.']];
        }
        try {
            $r = Http::withHeaders(['X-Internal-API-Key' => config('trading.python_internal_api_key')])->timeout(self::TIMEOUT)
                ->get(config('trading.python_engine_url') . "/v1/trade-indicators/{$module}/{$tradeId}");
        } catch (\Throwable $e) {
            Log::warning('Indicadores de la gráfica: el motor no respondió', ['module' => $module, 'trade' => $tradeId, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return ['status' => 503, 'body' => ['message' => 'el motor no respondió a tiempo']];
        }
        if ($r->successful()) {
            return ['status' => 200, 'body' => (array) $r->json()];
        }
        $detail = $r->json('detail');

        return ['status' => $r->status() === 404 ? 404 : 422, 'body' => ['message' => is_string($detail) ? mb_substr($detail, 0, 200) : 'no se pudieron calcular']];
    }
}
