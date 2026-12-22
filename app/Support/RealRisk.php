<?php

namespace App\Support;

/**
 * p178 (D-109): riesgo por operación de las suscripciones de Real. Pura, sin base.
 * - effective(): la misma regla del motor (RealTrader.subscription_risk): el riesgo propio de la suscripción
 *   (risk_override_pct) manda; si no hay, el de la configuración (risk_per_trade_pct, 1 % si falta).
 * - parse(): lo que escribe el usuario («0,6», «0.6», «0,6 %»). Vacío = volver al de la configuración (null).
 *   Fuera de MIN–MAX o ilegible = false. Se guarda con 2 decimales (la columna es numeric(5,2)).
 * - ifAllOpen(): cuánto de la cuenta se arriesga si todas las activas abren a la vez. El motor abre una sola posición
 *   por moneda y cuenta, así que de cada moneda cuenta la de mayor riesgo.
 * Paper no usa nada de esto.
 */
final class RealRisk
{
    public const MIN = 0.05;

    public const MAX = 2.0;

    public const DEFAULT = 1.0;

    /** @return array{pct: float, own: bool} */
    public static function effective(mixed $override, mixed $configParams): array
    {
        if ($override !== null && trim((string) $override) !== '' && is_numeric($override)) {
            return ['pct' => (float) $override, 'own' => true];
        }
        $p = is_array($configParams) ? $configParams : (is_string($configParams) ? (json_decode($configParams, true) ?: []) : []);
        $raw = $p['risk_per_trade_pct'] ?? self::DEFAULT;

        return ['pct' => is_numeric($raw) ? (float) $raw : self::DEFAULT, 'own' => false];
    }

    /** null = vacío (volver al de la configuración) · false = inválido · float = riesgo a guardar. */
    public static function parse(mixed $input): float|false|null
    {
        if ($input !== null && ! is_string($input) && ! is_int($input) && ! is_float($input)) {
            return false;   // p. ej. un arreglo enviado a mano: inválido, no un error 500
        }
        $s = trim(str_replace(['%', ' '], '', (string) $input));
        if ($s === '') {
            return null;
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
