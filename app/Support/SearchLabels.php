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
    // p158 (D-94): Edge por operación = retorno total ÷ operaciones (2 decimales). Alto ≥ 0,70 (etiqueta y filtro);
    // medio 0,30–0,69 y bajo < 0,30 solo colorean el número. El nivel se decide con el valor ya redondeado (el que se ve).
    public const EDGE_HIGH_PCT = 0.70;
    public const EDGE_MID_PCT = 0.30;

    /** clave => [icono, nombre]; el orden es el de la pantalla. «Robustez»: gana en la Prueba final y todos sus vecinos de zona ganan. */
    public const LABELS = [
        'gain'   => ['💰', 'Ganancia alta'],
        'wr'     => ['🎯', 'Win Rate alto'],
        'cons'   => ['📅', 'Consistencia alta'],
        'dd'     => ['🛡️', 'Drawdown bajo'],
        'pf'     => ['⚖️', 'Profit Factor alto'],
        'robust' => ['🧱', 'Robustez alta'],
        'edge'   => ['⚡', 'Edge alto'],   // p188: ⚡ (el 🎯 ya es del win rate)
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
        $risk = self::riskOf($summary);   // p180 (D-111): lo que crece con el riesgo se mide por cada 1 %
        $dd = $dd === null ? null : (float) $dd / $risk;
        $hit = [
            'gain'   => (float) ($summary['total_return_pct'] ?? 0) / $risk > self::MIN_GAIN_PCT,
            'wr'     => (float) ($summary['win_rate'] ?? 0) >= self::MIN_WIN_RATE,
            'cons'   => (float) ($summary['consist_pct'] ?? 0) > self::MIN_CONSIST_PCT,
            // p141 (D-2): con la caída flotante (la peor, con la operación abierta); la de cierres sola la subestima
            'dd'     => $dd !== null && (int) ($summary['total_trades'] ?? 0) > 0 && $dd <= self::MAX_DD_PCT,
            'pf'     => $pf >= self::MIN_PF,
            'robust' => isset($row['test']['ret']) && (float) $row['test']['ret'] > 0 && is_array($zone)
                        && (int) ($zone['vecinos'] ?? 0) >= 1 && (int) ($zone['ganan'] ?? -1) === (int) $zone['vecinos'],
            'edge'   => self::edgeLevel(self::edge($summary)) === 'high',
        ];

        return array_values(array_keys(array_filter($hit)));
    }

    /**
     * p188 (D-116): botones de orden (ya no son filtros: sin umbral). Clave => [icono, nombre, sentido].
     */
    public const SORTS = [
        'gain'   => ['💰', 'Ganancia', 'mayor'],
        'wr'     => ['🎯', 'Win rate', 'mayor'],
        'cons'   => ['📅', 'Consistencia', 'mayor'],
        'dd'     => ['🛡️', 'Drawdown', 'menor'],
        'pf'     => ['⚖️', 'Profit factor', 'mayor'],
        'robust' => ['🧱', 'Prueba final', 'mayor'],
        'edge'   => ['⚡', 'Edge', 'mayor'],
    ];
    /** p189: cada orden marcado pesa 0,8 del anterior (2 marcados: 56 % y 44 %; 3: 41, 33 y 26 %). Igual en SB.scores. */
    public const SCORE_DECAY = 0.8;

    /** p188: [clave => [icono, nombre, sentido]] para las tres pantallas. */
    public static function sortDefs(): array
    {
        return self::SORTS;
    }

    /**
     * p187 (D-116): valor con que ordena cada botón (mayor = mejor; null = sin dato). Lo que crece con el riesgo
     * (ganancia, caída) se mide por cada 1 % (D-111), como las etiquetas; la caída va en negativo. '_final' = Prueba
     * final (desempate en las tres pantallas). p189: valores exactos; la nota sale del puesto (scores).
     *
     * @return array<string, float|null>
     */
    public static function sortValues(array $summary, $testRet): array
    {
        $risk = self::riskOf($summary);
        $num = fn ($v) => is_numeric($v) ? round((float) $v, 4) : null;
        $dd = $summary['max_drawdown_floating_pct'] ?? $summary['max_drawdown_pct'] ?? null;
        $trades = (int) ($summary['total_trades'] ?? 0);

        return [
            'gain'   => ($v = $num($summary['total_return_pct'] ?? null)) === null ? null : round($v / $risk, 4),
            'wr'     => $num($summary['win_rate'] ?? null),
            'cons'   => $num($summary['consist_pct'] ?? null),
            'dd'     => $trades > 0 && is_numeric($dd) ? round(-(float) $dd / $risk, 4) : null,
            'pf'     => $trades > 0 ? $num($summary['profit_factor'] ?? null) : null,
            'robust' => $num($testRet),
            'edge'   => self::edge($summary),
            '_final' => $num($testRet),
        ];
    }

    /**
     * p189 (D-116): PUNTAJE con los órdenes marcados. En cada uno, nota de 0 a 100 según el puesto en la lista (la mejor
     * 100, la peor 0; iguales, la misma nota; sin dato, 0) y promedio con el peso de SCORE_DECAY. Compara solo lo que
     * hay en la lista. La misma cuenta en el navegador: SB.scores (param-search/_helpers).
     *
     * @param  array<int|string, array<string, float|null>>  $values  sortValues() de cada fila
     * @param  array<int, string>  $labels  órdenes marcados, en su orden
     * @return array<int|string, array{score: float, notes: array<string, float>}>
     */
    public static function scores(array $values, array $labels): array
    {
        $out = array_map(fn () => ['score' => 0.0, 'notes' => []], $values);
        $n = count($values);
        $total = $weight = 0.0;
        foreach (array_values($labels) as $i => $k) {
            $weight = $i === 0 ? 1.0 : $weight * self::SCORE_DECAY;
            $total += $weight;
            $sorted = array_values(array_filter(array_map(fn (array $v) => $v[$k] ?? null, $values), fn ($v) => $v !== null));
            rsort($sorted);
            $better = [];                          // valor => cuántas lo superan
            foreach ($sorted as $pos => $v) {
                $better[(string) ($v + 0.0)] ??= $pos;
            }
            foreach ($values as $id => $row) {
                $v = $row[$k] ?? null;
                $note = $v === null ? 0.0 : ($n > 1 ? ($n - 1 - $better[(string) ($v + 0.0)]) / ($n - 1) * 100 : 100.0);
                $out[$id]['notes'][$k] = $note;
                $out[$id]['score'] += $note * $weight;
            }
        }
        foreach ($out as $id => $o) {
            $out[$id]['score'] = $total > 0 ? round($o['score'] / $total, 6) : 0.0;
        }

        return $out;
    }

    /**
     * p190 (D-116): la Prueba final (el orden por defecto) no desaparece al marcar otros: cuenta siempre, de última, salvo
     * que se marque ella misma (toma ese puesto). Sin nada marcado: vacío = el orden por defecto. Igual en SB.withFinal.
     */
    public static function withFinal(array $labels): array
    {
        return $labels === [] || in_array('robust', $labels, true) ? $labels : [...$labels, 'robust'];
    }

    /** p190: texto de cada botón: número (①…), icono, nombre y sentido; la Prueba final, visible aunque no se marque. */
    public static function sortButton(string $key, array $labels): string
    {
        [$icon, $name, $dir] = self::SORTS[$key];
        $pos = array_search($key, self::withFinal($labels) ?: ['robust'], true);
        $auto = $key === 'robust' && ! in_array('robust', $labels, true);

        return ($pos !== false ? mb_substr('①②③④⑤⑥⑦', $pos, 1) . ' ' : '') . "{$icon} {$name} ("
            . ($auto ? ($labels === [] ? 'por defecto' : 'siempre al final') : $dir) . ')';
    }

    /** p189: «Puntaje 75 · 💰 75 · ⚡ 75» (con dos o más órdenes; con uno solo no hace falta). Igual que SB.scoreText. */
    public static function scoreText(array $score): string
    {
        if (count($score['notes']) < 2) {
            return '';
        }
        $parts = array_map(fn ($k) => self::SORTS[$k][0] . ' ' . (int) round($score['notes'][$k]), array_keys($score['notes']));

        return 'Puntaje ' . (int) round($score['score']) . ' · ' . implode(' · ', $parts);
    }

    /** p189: explicación única del puntaje (título del texto «Ordenar por» en las tres pantallas). */
    public const SCORE_HELP = 'Marca uno o varios. En cada uno, la mejor de la lista saca 100 y la peor 0, y se promedian; el primero que marques pesa un poco más. La Prueba final es el orden por defecto y cuenta siempre, de última (si la marcas, toma ese puesto). Ganancia y drawdown se comparan por cada 1 % de riesgo. No oculta ninguna; la nota compara solo lo que hay en la lista.';

    /**
     * p158 (D-94): etiquetas con el valor que las define: clave => [icono, nombre, umbral].
     * Los umbrales salen de las mismas constantes que deciden la etiqueta (un solo lugar).
     */
    public static function defs(): array
    {
        $n = fn (float $v, int $d = 0) => number_format($v, $d, '.', '');
        $th = [
            'gain'   => '> ' . $n(self::MIN_GAIN_PCT) . ' %',
            'wr'     => '≥ ' . $n(self::MIN_WIN_RATE) . ' %',
            'cons'   => '> ' . $n(self::MIN_CONSIST_PCT) . ' %',
            'dd'     => '≤ ' . $n(self::MAX_DD_PCT) . ' %',
            'pf'     => '≥ ' . $n(self::MIN_PF, 1),
            'robust' => 'gana la prueba final y sus vecinos',
            'edge'   => '≥ ' . $n(self::EDGE_HIGH_PCT, 2) . ' %',
        ];

        return array_map(fn ($k) => [self::LABELS[$k][0], self::LABELS[$k][1], $th[$k]], array_combine(array_keys(self::LABELS), array_keys(self::LABELS)));
    }

    /**
     * p158 (D-94): Edge por operación en % (retorno total ÷ operaciones, 2 decimales); null sin operaciones.
     * p180 (D-111): por cada 1 % de riesgo (÷ el riesgo por operación del backtest; las búsquedas corren con 1 %: igual).
     */
    public static function edge(array $summary): ?float
    {
        $n = (int) ($summary['total_trades'] ?? 0);

        return $n > 0 ? round((float) ($summary['total_return_pct'] ?? 0) / $n / self::riskOf($summary), 2) : null;
    }

    /** p180 (D-111): riesgo por operación del resumen ('risk_pct'), 1 % si falta o no es válido (las búsquedas). */
    public static function riskOf(array $summary): float
    {
        $r = $summary['risk_pct'] ?? null;

        return is_numeric($r) && (float) $r > 0 ? (float) $r : 1.0;
    }

    /** p158 (D-94): high (≥ 0,70) · mid (0,30–0,69) · low (< 0,30) · null sin operaciones. */
    public static function edgeLevel(?float $edge): ?string
    {
        if ($edge === null) {
            return null;
        }
        $e = round($edge, 2);

        return $e >= self::EDGE_HIGH_PCT ? 'high' : ($e >= self::EDGE_MID_PCT ? 'mid' : 'low');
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
