<?php

namespace App\Support;

/** p213 (D-139): textos de una operación en las tablas de Trading y Paper y en la gráfica del inversionista. Pura, sin base. */
final class TradeText
{
    /** Motivo de cierre en palabras, para el inversionista. Los mismos motivos que produce el motor (trade_text_test los compara). */
    public const EXITS = [
        'stop_loss' => 'Tocó el SL', 'break_even' => 'Cerró casi en la entrada', 'trailing_stop' => 'La cerró el SL que seguía la ganancia',
        'take_profit_1' => 'Llegó al TP', 'take_profit' => 'Llegó al TP', 'time_exit' => 'Cumplió su tiempo máximo', 'time_exit_profit' => 'Cumplió su tiempo máximo',
        'opposite_signal' => 'Cambió la señal', 'volatility_protection' => 'Protección por volatilidad', 'circuit_breaker_max_loss' => 'Freno por pérdida máxima',
        'liquidation_risk' => 'Riesgo de liquidación', 'manual_close' => 'Cerrada a mano', 'closed_other' => 'Cerrada en Bybit',
    ];

    public static function exit(?string $reason): string
    {
        return $reason === null || $reason === '' ? '—' : (self::EXITS[$reason] ?? 'Cerrada');
    }

    /** Decimales de un precio en las tablas: 2 desde 10, 4 desde 0,1 y 6 por debajo (1000PEPE). La misma regla en JS: pxDecimals. */
    public static function priceDecimals(float $price): int
    {
        return abs($price) >= 10 ? 2 : (abs($price) >= 0.1 ? 4 : 6);
    }

    public static function price(mixed $price): string
    {
        return is_numeric($price) ? number_format((float) $price, self::priceDecimals((float) $price)) : '—';
    }
}
