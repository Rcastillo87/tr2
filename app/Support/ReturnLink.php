<?php

namespace App\Support;

/**
 * p142 (dueño, 05-dic): «Volver» de la pantalla de backtest regresa a la página EXACTA de donde se vino (con sus
 * filtros y su página en la dirección), no al historial filtrado solo por estrategia. Solo se acepta una dirección del
 * mismo sitio y que no sea la propia pantalla de backtest; si no hay una válida, el destino de siempre.
 */
final class ReturnLink
{
    /** Pantallas conocidas: parte de la ruta => texto del enlace (la primera que coincide). */
    private const LABELS = [
        '/backtesting/history' => '← Volver al Historial',
        '/strategies/busquedas/' => '← Volver a la búsqueda',
        '/strategies/resultados' => '← Volver a Resultados',   // p145 (D-86)
        '/strategies' => '← Volver a Estrategias',
        '/backtesting' => '← Volver a Backtesting',
    ];

    /**
     * @param string|null $previous dirección anterior (url()->previous())
     * @param string      $host     host de esta petición
     * @param string      $fallbackUrl / $fallbackLabel destino de siempre si la anterior no sirve
     * @return array{0: string, 1: string} [url, texto]
     */
    public static function resolve(?string $previous, string $host, string $fallbackUrl, string $fallbackLabel): array
    {
        $p = $previous ? parse_url($previous) : false;
        if (! is_array($p) || ($p['host'] ?? null) !== $host || ! in_array($p['scheme'] ?? '', ['http', 'https'], true)) {
            return [$fallbackUrl, $fallbackLabel];
        }
        $path = rtrim($p['path'] ?? '/', '/') ?: '/';
        // la misma pantalla (recarga) no es «de donde vino»; '/' es lo que da url()->previous() sin dato
        if ($path === '/' || str_ends_with($path, '/backtesting/run')) {
            return [$fallbackUrl, $fallbackLabel];
        }
        foreach (self::LABELS as $part => $label) {
            if (str_contains($path, $part)) {
                return [$previous, $label];
            }
        }

        return [$previous, '← Volver'];
    }
}
