<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * p204 (D-132): último precio por moneda para MOSTRAR (Paper y Trading), compartido unos segundos entre pantallas, pestañas y
 * usuarios. Las órdenes, los cierres y la vigilancia no pasan por aquí: el motor consulta a Bybit por su cuenta.
 * Una moneda sin respuesta no se guarda (R-15): se vuelve a pedir la próxima vez.
 */
final class LivePrices
{
    private const KEY = 'live_prices:shared';
    /** Segundos que vale un precio guardado (las pantallas lo piden cada 20 s). */
    public const MAX_AGE = 10;
    private const TIMEOUT = 5;

    /**
     * @param iterable<string> $symbols
     * @return array<string, float> solo las monedas con precio
     */
    public static function get(iterable $symbols): array
    {
        $symbols = array_values(array_unique([...$symbols]));
        if ($symbols === []) {
            return [];
        }
        $fresh = self::fresh();
        $missing = array_values(array_diff($symbols, array_keys($fresh)));
        if ($missing !== []) {
            $got = self::ask($missing);
            if ($got !== []) {
                // se relee: otra petición pudo guardar otras monedas mientras respondía el motor
                $now = time();
                Cache::put(self::KEY, array_map(fn (float $p) => [$p, $now], $got) + self::stored(), self::MAX_AGE);
                $fresh = $got + $fresh;
            }
        }

        return array_intersect_key($fresh, array_flip($symbols));
    }

    /** Los guardados que aún valen, sin preguntar a nadie: para pintar la pantalla sin esperar. @return array<string, float> */
    public static function fresh(): array
    {
        return array_map(fn (array $v) => (float) $v[0], self::stored());
    }

    /** @return array<string, array{0: float, 1: int}> */
    private static function stored(): array
    {
        $min = time() - self::MAX_AGE;

        return array_filter((array) Cache::get(self::KEY, []), fn ($v) => is_array($v) && ($v[1] ?? 0) > $min);
    }

    /** @return array<string, float> */
    private static function ask(array $symbols): array
    {
        try {
            $r = Http::withHeaders(['X-Internal-API-Key' => config('trading.python_internal_api_key')])->connectTimeout(2)->timeout(self::TIMEOUT)
                ->get(config('trading.python_engine_url') . '/v1/prices', ['symbols' => implode(',', $symbols)]);
            if ($r->successful()) {
                return array_map('floatval', array_filter((array) $r->json('prices', []), fn ($p) => is_numeric($p) && $p > 0));
            }
            Log::warning("Precios en vivo: el motor respondió {$r->status()}");
        } catch (\Throwable $e) {
            Log::warning('Precios en vivo: ' . mb_substr($e->getMessage(), 0, 200));
        }

        return [];
    }
}
