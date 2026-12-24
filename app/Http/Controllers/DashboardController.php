<?php
namespace App\Http\Controllers;
use App\Services\Overview;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    /** p199 (D-126): una Vista general por perfil; los datos y el recorte por rol son de App\Services\Overview. */
    public function index(Request $request)
    {
        return view('dashboard.index', ['o' => Overview::for($request->user(), $request->integer('account') ?: null)]);
    }

    /** Precios de respaldo de la Vista general, si el navegador no logra conectarse con el canal de Bybit. */
    public function livePrices()
    {
        $symbols = \App\Models\PaperStrategyConfig::where('active', true)
            ->pluck('symbol')->unique()->values()->toArray();

        if (empty($symbols)) return response()->json(['prices' => []]);

        $cacheKey = 'live_prices_' . md5(implode(',', $symbols));

        // Caché de 60 s SOLO de una respuesta con precios (R-15): antes una falla guardaba [] y la pantalla quedaba un
        // minuto sin precios aunque el motor ya respondiera.
        $prices = \Illuminate\Support\Facades\Cache::get($cacheKey);
        if (! is_array($prices) || $prices === []) {
            $prices = [];
            try {
                $response = \Illuminate\Support\Facades\Http::withHeaders([
                    'X-Internal-API-Key' => config('trading.python_internal_api_key'),
                ])->timeout(3)->get(config('trading.python_engine_url') . '/v1/prices', [
                    'symbols' => implode(',', $symbols),
                ]);
                if ($response->successful()) {
                    $prices = (array) $response->json('prices', []);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Dashboard livePrices: ' . $e->getMessage());
            }
            if ($prices !== []) {
                \Illuminate\Support\Facades\Cache::put($cacheKey, $prices, 60);
            }
        }

        return response()->json(['prices' => $prices]);
    }
}
