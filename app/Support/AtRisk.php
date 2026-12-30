<?php

namespace App\Support;

/**
 * p219 (D-143): el resumen de un backtest (SavedBacktests::cardFor), llevado al riesgo por operación de una cuenta. Aproximado: supone las mismas
 * operaciones con otro tamaño. public/js/risk-plan.js repite grow() al mover el riesgo en el plan. Pura, sin base.
 */
final class AtRisk
{
    /** @return array{from: float, ret: ?float, dd: ?float, month: ?float, tramos: ?array{is: float, oos: float, test: float}} en %; dd en positivo */
    public static function figures(array $card, float $risk): array
    {
        $m = $card['summary'];
        $from = (float) ($m['risk_pct'] ?? 1) ?: 1.0;
        $k = $risk / $from;
        $dd = $m['max_drawdown_floating_pct'] ?? $m['max_drawdown_pct'] ?? null;

        return [
            'from'   => $from,
            'ret'    => isset($m['total_return_pct']) ? self::grow((float) $m['total_return_pct'], $k) : null,
            'dd'     => is_numeric($dd) ? -self::grow(-abs((float) $dd), $k) : null,
            'month'  => isset($card['ret_month']) ? (float) $card['ret_month'] * $k : null,
            'tramos' => ($card['tramos'] ?? null) ? array_map(fn ($t) => self::grow((float) $t['ret'], $k), $card['tramos']) : null,
        ];
    }

    /** Un resultado que se fue componiendo, con cada operación pesando k veces: se encadena k veces. Nunca baja de −100 %. */
    public static function grow(float $pct, float $k): float
    {
        return (max(0.0, 1 + $pct / 100) ** $k - 1) * 100;
    }
}
