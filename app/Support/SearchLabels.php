<?php

namespace App\Support;

/**
 * D-80 (p139, dueño 04-dic): etiquetas de los resultados de una búsqueda y alerta de pérdidas prolongadas.
 * Se calculan AL MOSTRAR, con lo que la búsqueda ya guardó (summarize() + la fila): sirven para las búsquedas viejas sin
 * volver a correrlas y, si se cambia un umbral, se aplica a todas. Una configuración puede tener varias etiquetas y,
 * a la vez, la alerta (independiente). Umbrales fijos, aquí (el dueño: «dentro del sistema»).
 */
final class SearchLabels
{
    public const MIN_GAIN_PCT = 30.0;       // Ganancia alta: retorno 24 m > 30 %
    public const MIN_WIN_RATE = 55.0;       // Win Rate alto: ≥ 55 %
    public const MIN_CONSIST_PCT = 70.0;    // Consistencia alta: meses positivos > 70 %
    public const MAX_DD_PCT = 10.0;         // Drawdown bajo: caída máxima ≤ 10 %
    public const MIN_PF = 1.5;              // Profit Factor alto: ≥ 1,5
    public const LOSS_STREAK_MONTHS = 3;    // Alerta: 3 o más meses SEGUIDOS en negativo (más de 2 meses)

    /** clave => [icono, nombre]; el orden es el de la pantalla. «Robustez»: gana en la Prueba final y todos sus vecinos de zona ganan. */
    public const LABELS = [
        'gain'   => ['💰', 'Ganancia alta'],
        'wr'     => ['🎯', 'Win Rate alto'],
        'cons'   => ['📅', 'Consistencia alta'],
        'dd'     => ['🛡️', 'Drawdown bajo'],
        'pf'     => ['⚖️', 'Profit Factor alto'],
        'robust' => ['🧱', 'Robustez alta'],
    ];

    /**
     * @param array $summary ParamSearchService::summarize() con las monedas con que se muestra la fila
     * @param array $row     la fila guardada (prueba final en 'test', zona de SL/TP en 'meta.zona')
     * @return list<string> claves de LABELS que cumple, en el orden de LABELS
     */
    public static function for(array $summary, array $row): array
    {
        $pf = (float) ($summary['profit_factor'] ?? 0);
        $zone = $row['meta']['zona'] ?? null;
        $dd = $summary['max_drawdown_floating_pct'] ?? $summary['max_drawdown_pct'] ?? null;
        $dd = $dd === null ? null : (float) $dd;
        $hit = [
            'gain'   => (float) ($summary['total_return_pct'] ?? 0) > self::MIN_GAIN_PCT,
            'wr'     => (float) ($summary['win_rate'] ?? 0) >= self::MIN_WIN_RATE,
            'cons'   => (float) ($summary['consist_pct'] ?? 0) > self::MIN_CONSIST_PCT,
            // p141 (D-2): con la caída flotante (la peor, con la operación abierta); la de cierres sola la subestima
            'dd'     => $dd !== null && (int) ($summary['total_trades'] ?? 0) > 0 && $dd <= self::MAX_DD_PCT,
            'pf'     => $pf >= self::MIN_PF,
            'robust' => isset($row['test']['ret']) && (float) $row['test']['ret'] > 0 && is_array($zone)
                        && (int) ($zone['vecinos'] ?? 0) >= 1 && (int) ($zone['ganan'] ?? -1) === (int) $zone['vecinos'],
        ];

        return array_values(array_keys(array_filter($hit)));
    }

    /** Alerta de pérdidas prolongadas (independiente de las etiquetas). */
    public static function lossAlert(array $summary): bool
    {
        return (int) ($summary['loss_streak'] ?? 0) >= self::LOSS_STREAK_MONTHS;
    }

    /**
     * Racha más larga de meses SEGUIDOS en negativo (< 0; un mes en 0, sin operaciones, la corta).
     * @param array<int|string,float> $monthly resultado de cada mes, en orden de mes
     */
    public static function lossStreak(array $monthly): int
    {
        $best = $run = 0;
        foreach ($monthly as $v) {
            $run = (float) $v < 0 ? $run + 1 : 0;
            $best = max($best, $run);
        }

        return $best;
    }
}
