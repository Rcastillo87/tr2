<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * p198 (D-123): indicadores de la estrategia para la gráfica de una operación. Los calcula el motor (trading/trade_indicators.py)
 * con el código y los parámetros con que abrió. Administración los recibe completos; el inversionista, en sus operaciones de Real, las
 * mismas líneas sin nombres ni valores de la señal (guides(), p217, D-141): lo decide el controlador.
 */
final class TradeIndicators
{
    private const TIMEOUT = 12;
    /** Cuentas internas del VWAP que la estrategia deja en las velas: no son indicadores (p199). */
    private const HELPER = '/^(typical|tpv|cum_\w+|\w+_std_dev)$/';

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
            return ['status' => 200, 'body' => self::clean((array) $r->json())];
        }
        $detail = $r->json('detail');

        return ['status' => $r->status() === 404 ? 404 : 422, 'body' => ['message' => is_string($detail) ? mb_substr($detail, 0, 200) : 'no se pudieron calcular']];
    }

    /** Sin las cuentas internas; `signal.values` va en el mismo orden que `cols`. */
    public static function clean(array $body): array
    {
        $cols = (array) ($body['cols'] ?? []);
        $keep = array_filter($cols, fn ($c) => preg_match(self::HELPER, (string) ($c['key'] ?? '')) !== 1);
        $body['cols'] = array_values($keep);
        if (is_array($body['signal']['values'] ?? null)) {
            $body['signal']['values'] = array_values(array_intersect_key($body['signal']['values'], $keep));
        }

        return $body;
    }

    /**
     * Lo que recibe el inversionista: las mismas líneas, en el mismo orden (= los mismos colores), como «Guía 1», «Guía 2»… Se arma de cero
     * con lo permitido: ni nombres, ni valores de la señal, ni mensajes de la estrategia. @param array{status: int, body: array} $r
     */
    public static function guides(array $r): array
    {
        if ($r['status'] !== 200) {
            return ['status' => $r['status'], 'body' => ['message' => 'no disponibles por ahora']];
        }
        $out = [];
        foreach (array_values($r['body']['cols']) as $n => $c) {
            $out[] = ['key' => 'g' . ($n + 1), 'label' => 'Guía ' . ($n + 1), 'pane' => ($c['pane'] ?? '') === 'price' ? 'price' : 'sub', 'values' => $c['values'] ?? []];
        }

        return ['status' => 200, 'body' => ['cols' => $out, 'signal' => null, 'guides' => true]];
    }
}
