<?php

namespace App\Support;

/**
 * p185 (D-114): enfoques de la búsqueda. La búsqueda prueba lo mismo de siempre; al terminar, cada enfoque marcado guarda
 * sus 10 mejores, escogidas con su propia medida, y que pasen su regla (python-engine/cli/staged_search.py: FOCUSES,
 * focus_ok, pick_by_focus). Edge, Consistencia y Ganancia piden el +16 % en 24 meses; Win rate y Drawdown bajo no, pero
 * sí PF ≥ 1,2 (opción b del dueño, 23-dic). Puro: se prueba sin base.
 */
final class SearchFocuses
{
    /** Clave => [icono, nombre, qué escoge]. En este orden se muestran. Iguales a staged_search.FOCUSES. */
    public const DEFS = [
        'edge' => ['⚡', 'Ganancia por operación (Edge)', 'las que más ganan por cada operación'],
        'cons' => ['📅', 'Mayor consistencia', 'las que tienen más meses en positivo'],
        'gain' => ['💰', 'Máxima ganancia', 'las que más ganan en total'],
        'wr'   => ['🎯', 'Máximo win rate', 'las que más aciertan'],
        'dd'   => ['🛡️', 'Drawdown bajo', 'las que menos caen'],
    ];
    /** Marcados al abrir la ventana y en ↻ Rebuscar de búsquedas de antes (sin enfoques). */
    public const DEFAULT = ['edge', 'cons', 'gain'];
    /** Sin el +16 %: con PF ≥ MIN_PF. */
    public const RELAXED = ['wr', 'dd'];
    public const MIN_PF = 1.2;
    public const TOP = 10;

    /** Los válidos, sin repetir y en el orden de DEFS. */
    public static function clean(array $focuses): array
    {
        return array_values(array_filter(array_keys(self::DEFS), fn ($k) => in_array($k, $focuses, true)));
    }

    /**
     * Sin el +16 %: la fila la escogió Win rate o Drawdown bajo y gana al menos $1,20 por cada $1 que pierde (PF ≥ 1,2).
     * Las operaciones mínimas y ganar en los dos tramos se exigen igual (ParamSearchService::passesMinTrades, motor).
     */
    public static function relaxed(array $summary, array $row): bool
    {
        return array_intersect((array) ($row['focos'] ?? []), self::RELAXED) !== []
            && (float) ($summary['profit_factor'] ?? 0) >= self::MIN_PF;
    }

    /** Para las vistas: clave => [icono, nombre, qué escoge, regla]. */
    public static function forView(float $minReturn): array
    {
        $out = [];
        foreach (self::DEFS as $k => [$icon, $name, $what]) {
            $rule = in_array($k, self::RELAXED, true) ? 'sin el +' . rtrim(rtrim(number_format($minReturn, 1, '.', ''), '0'), '.')
                . ' %, con PF ≥ 1,2' : 'pide +' . rtrim(rtrim(number_format($minReturn, 1, '.', ''), '0'), '.') . ' % en 24 meses';
            $out[$k] = [$icon, $name, $what, $rule];
        }

        return $out;
    }
}
