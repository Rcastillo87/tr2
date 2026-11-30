<?php

namespace App\Support;

/**
 * p130: una estrategia que calcula por día (VWAP: agrupa las velas por fecha) no puede operar en velas diarias: cada día
 * es una sola vela y la desviación no se puede calcular, así que nunca da señal (búsquedas en diario de VWAP Tendencia:
 * 200 configuraciones, 0 operaciones). Se avisa en el formulario y en el resultado con 0 operaciones. Puro.
 */
final class DailySessionHint
{
    public const TEXT = 'Esta estrategia calcula su VWAP por día: en velas diarias cada día es una sola vela y no da señales (0 operaciones).';

    public static function applies(string $code, string $interval): bool
    {
        return $interval === 'D' && preg_match("/groupby\\(\\s*['\"]date['\"]\\s*\\)/", $code) === 1;
    }
}
