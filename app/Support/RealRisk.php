<?php

namespace App\Support;

/**
 * p178 (D-109), p206 (D-134): riesgo por operación de las suscripciones de Real. Pura, sin base.
 * - Cada suscripción lleva SU riesgo (risk_override_pct): no depende del riesgo con que se corrió el backtest. Sin valor,
 *   DEFAULT. El semáforo de la cuenta lo multiplica al abrir (SizeLight).
 * - of(): el riesgo de una suscripción (el que recibe el motor).
 * - ifAllOpen(): cuánto de la cuenta se arriesga si todas las activas abren a la vez. El motor abre una sola posición
 *   por moneda y cuenta, así que de cada moneda cuenta la de mayor riesgo.
 * Paper no usa nada de esto.
 */
final class RealRisk
{
    public const MIN = 0.05;

    public const MAX = 2.0;

    public const DEFAULT = 0.3;

    public static function of(mixed $override): float
    {
        return is_numeric($override) ? (float) $override : self::DEFAULT;
    }

    /** «0,6 %» · «1 %» · «0,25 %» */
    public static function fmt(float $pct): string
    {
        return rtrim(rtrim(number_format($pct, 2, ',', ''), '0'), ',') . ' %';
    }

    /** @param iterable<array{symbol: string, status: string, pct: float}> $subs */
    public static function ifAllOpen(iterable $subs): float
    {
        $byCoin = [];
        foreach ($subs as $s) {
            if (($s['status'] ?? '') !== 'active') {
                continue;
            }
            $byCoin[$s['symbol']] = max($byCoin[$s['symbol']] ?? 0.0, (float) $s['pct']);
        }

        return round(array_sum($byCoin), 2);
    }

    public static function rangeText(): string
    {
        return self::fmt(self::MIN) . ' – ' . self::fmt(self::MAX);
    }
}
