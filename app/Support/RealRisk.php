<?php

namespace App\Support;

/**
 * p178 (D-109), p206 (D-134): riesgo por operación de las suscripciones de Real. Pura, sin base.
 * - Cada suscripción lleva SU riesgo (risk_override_pct): no depende del riesgo con que se corrió el backtest. Sin valor,
 *   DEFAULT. El semáforo de la cuenta lo multiplica al abrir (SizeLight).
 * - of(): el riesgo de una suscripción (el que recibe el motor).
 * - parse(): lo que escribe el usuario («0,6», «0.6», «0,6 %»). Vacío = DEFAULT. Fuera de MIN–MAX o ilegible = false.
 *   Se guarda con 2 decimales (la columna es numeric(5,2)).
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

    /** false = inválido · float = riesgo a guardar (vacío = DEFAULT). */
    public static function parse(mixed $input): float|false
    {
        if ($input !== null && ! is_string($input) && ! is_int($input) && ! is_float($input)) {
            return false;   // p. ej. un arreglo enviado a mano: inválido, no un error 500
        }
        $s = trim(str_replace(['%', ' '], '', (string) $input));
        if ($s === '') {
            return self::DEFAULT;
        }
        $s = str_replace(',', '.', $s);
        if (! preg_match('/^\d+(\.\d+)?$/', $s)) {
            return false;
        }
        $v = round((float) $s, 2);

        return $v >= self::MIN && $v <= self::MAX ? $v : false;
    }

    /** «0,6 %» · «1 %» · «0,25 %» */
    public static function fmt(float $pct): string
    {
        return rtrim(rtrim(number_format($pct, 2, ',', ''), '0'), ',') . ' %';
    }

    /** @param iterable<array{symbol: string, status: string, pct: float}> $subs */
    public static function ifAllOpen(iterable $subs): float
    {
        return round(array_sum(self::byCoin($subs)), 2);
    }

    /** @return array<string, float> riesgo que puede abrir cada moneda (la suscripción activa de mayor riesgo) */
    public static function byCoin(iterable $subs): array
    {
        $byCoin = [];
        foreach ($subs as $s) {
            if (($s['status'] ?? '') !== 'active') {
                continue;
            }
            $byCoin[$s['symbol']] = max($byCoin[$s['symbol']] ?? 0.0, (float) $s['pct']);
        }

        return $byCoin;
    }

    public static function rangeText(): string
    {
        return self::fmt(self::MIN) . ' – ' . self::fmt(self::MAX);
    }
}
