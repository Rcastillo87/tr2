<?php

namespace App\Support;

/**
 * p155 (dueño 09-dic): el Historial de backtests con el diseño de «Resultados de búsqueda» (mismo orden, mismas
 * banderas, mismas etiquetas). Lo que la búsqueda calcula de sus filas, aquí sale de lo que cada backtest ya guarda en
 * `metrics` (D-70: `individual_results` con los meses de cada moneda). Los backtests guardados antes de D-70 no tienen
 * los meses: sin tramos, sin alerta de pérdidas y sin detalle por moneda («—»; se llenan al volver a guardarlos).
 * Puro (sin base ni Laravel): tests/Forensic/backtest_history_board_test.php.
 */
final class BacktestBoard
{
    /** Bandera de antigüedad: las mismas de SearchResultsBoard (menos de 1 mes · de 1 a 3 · más de 3). */
    public const FRESH_DAYS = 30;
    public const STALE_DAYS = 90;
    /** Tramos como la búsqueda (D-38 1A): Elegir 60 % · Validación 20 % · Prueba final 20 % de los meses. */
    public const CUT_ELEGIR = 0.6;
    public const CUT_VALIDAR = 0.8;

    /**
     * Resultado de cada mes del backtest (todas sus monedas sumadas, como la fila CONSOLIDADO y la consistencia
     * guardada), en orden de mes. [] si el backtest no guardó los meses.
     * @return array<string, float>
     */
    public static function months(array $m): array
    {
        $out = [];
        foreach ((array) ($m['individual_results'] ?? []) as $ind) {
            if (! is_array($ind) || ! is_array($ind['monthly_breakdown'] ?? null)) {
                continue;
            }
            $initial = (float) ($ind['aggregate_metrics']['initial_balance'] ?? 10000);
            foreach (BacktestMonths::build($ind['monthly_breakdown'], $initial) as $k => $mm) {
                $out[$k] = ($out[$k] ?? 0.0) + (float) $mm['pct'];
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * Detalle por moneda (retorno, PF, operaciones, caída con la operación abierta, win rate), solo de las monedas del
     * backtest. [] si no lo guardó.
     * @return array<string, array{ret: float, pf: float, n: int, dd: ?float, wr: float}>
     */
    public static function bySymbol(array $m, array $symbols): array
    {
        $out = [];
        foreach ((array) ($m['individual_results'] ?? []) as $ind) {
            $sym = is_array($ind) ? (string) ($ind['symbol'] ?? '') : '';
            if ($sym === '' || ! in_array($sym, $symbols, true)) {
                continue;
            }
            $a = (array) ($ind['aggregate_metrics'] ?? []);
            $dd = $a['max_drawdown_floating_pct'] ?? $a['max_drawdown_pct'] ?? null;
            $out[$sym] = ['ret' => (float) ($a['total_return_pct'] ?? 0), 'pf' => (float) ($a['profit_factor'] ?? 0),
                          'n' => (int) ($a['total_trades'] ?? 0), 'dd' => $dd === null ? null : (float) $dd,
                          'wr' => (float) ($a['win_rate'] ?? 0)];
        }

        return $out;
    }

    /**
     * Retorno de cada tramo: la suma de sus meses. Con 24 meses: 1–14 Elegir, 15–19 Validación, 20–24 Prueba final.
     * null sin meses o con menos de 3.
     * @param array<string, float> $months
     * @return ?array{is: array{ret: float, from: int, to: int}, oos: array{ret: float, from: int, to: int}, test: array{ret: float, from: int, to: int}}
     */
    public static function tramos(array $months): ?array
    {
        $v = array_values($months);
        $n = count($v);
        if ($n < 3) {
            return null;
        }
        $a = max(1, (int) round($n * self::CUT_ELEGIR));
        $b = min($n - 1, max($a + 1, (int) round($n * self::CUT_VALIDAR)));
        $sum = fn (int $from, int $to) => round(array_sum(array_slice($v, $from, $to - $from)), 2);

        return ['is'   => ['ret' => $sum(0, $a), 'from' => 1, 'to' => $a],
                'oos'  => ['ret' => $sum($a, $b), 'from' => $a + 1, 'to' => $b],
                'test' => ['ret' => $sum($b, $n), 'from' => $b + 1, 'to' => $n]];
    }

    /**
     * Resumen con las mismas claves que ParamSearchService::summarize() (lo que leen el orden y las etiquetas).
     * $n = SavedBacktests::normalized($m) (win rate y consistencia en %); $rating = la calificación vigente (D-70).
     * El retorno es el guardado; un backtest sin él (anterior a D-70) usa la suma de sus meses o, sin meses,
     * el promedio mensual × los meses ('ret_approx').
     */
    public static function summary(array $m, array $n, float $rating, array $months, int $monthsCount, float $riskPct = 1.0): array
    {
        $approx = ! is_numeric($m['total_return_pct'] ?? null);
        $ret = $approx ? ($months !== [] ? array_sum($months) : (float) $n['ret'] * $monthsCount) : (float) $m['total_return_pct'];
        $ddf = $m['max_drawdown_floating_pct'] ?? null;
        $dd = $m['max_drawdown_pct'] ?? null;
        // p173 (D-105): consistencia sobre los meses con operaciones, recalculada de los meses guardados (así también los
        // backtests guardados antes del cambio la muestran con la regla nueva); sin meses, la guardada
        $built = [];
        foreach ((array) ($m['individual_results'] ?? []) as $ind) {
            if (is_array($ind) && is_array($ind['monthly_breakdown'] ?? null)) {
                $built[] = BacktestMonths::build($ind['monthly_breakdown'], (float) ($ind['aggregate_metrics']['initial_balance'] ?? 10000));
            }
        }
        $c = BacktestMonths::activeConsistency($built, $months);
        $activeMonths = $c['active'];
        $positiveActive = $c['positive'];

        return [
            'total_return_pct'          => round($ret, 2),
            'ret_approx'                => $approx,
            'consist_pct'               => $activeMonths > 0 ? $c['pct'] : (float) $n['consist'],
            'profit_factor'             => (float) ($m['profit_factor'] ?? 0),
            'max_drawdown_floating_pct' => is_numeric($ddf) ? (float) $ddf : null,
            'max_drawdown_pct'          => is_numeric($dd) ? (float) $dd : null,
            'total_trades'              => (int) ($m['total_trades'] ?? 0),
            'win_rate'                  => (float) $n['wr'],
            'rating'                    => $rating,
            'risk_pct'                  => $riskPct > 0 ? $riskPct : 1.0,   // p180 (D-111): Edge y etiquetas por 1 % de riesgo
            'loss_streak'               => $months === [] ? null : SearchLabels::lossStreak($months),
            'positive_months'           => $months === [] ? null : count(array_filter($months, fn ($x) => $x > 0)),
            'months_count'              => $months === [] ? null : count($months),
            'active_months'             => $activeMonths,
            'positive_active_months'    => $positiveActive,
        ];
    }

    /**
     * Etiquetas de la búsqueda (SearchLabels::for) con el resumen del backtest. «Robustez» necesita la zona de SL/TP de
     * la búsqueda: solo si la foto de su búsqueda la marcó (p146, origin_meta.snapshot.labels).
     * @return list<string>
     */
    public static function labels(array $summary, ?array $tramos, ?array $originMeta): array
    {
        $hit = SearchLabels::for($summary, ['test' => $tramos['test'] ?? null]);
        if (in_array('robust', (array) ($originMeta['snapshot']['labels'] ?? []), true)) {
            $hit[] = 'robust';
        }

        return array_values(array_filter(array_keys(SearchLabels::LABELS), fn ($k) => in_array($k, $hit, true)));
    }

    /** Días y bandera (fresh / aging / stale) desde $at (la búsqueda de origen o, si es manual, el backtest). */
    public static function age(?string $at, \DateTimeInterface $now): array
    {
        $t = $at !== null ? strtotime($at) : false;
        if ($t === false) {
            return ['days' => null, 'age' => null];
        }
        $days = max(0, (int) floor(($now->getTimestamp() - $t) / 86400));

        return ['days' => $days, 'age' => $days < self::FRESH_DAYS ? 'fresh' : ($days <= self::STALE_DAYS ? 'aging' : 'stale')];
    }

    /** Orden de «Resultados de búsqueda» (SearchResultSummary::compareRows, D-107): más ganancia en la Prueba final → retorno → estrellas → consistencia → menor caída. */
    public static function compare(array $a, array $b): int
    {
        return SearchResultSummary::compareRows(['test' => $a['tramos']['test'] ?? null, 'summary' => $a['summary']],
                                                ['test' => $b['tramos']['test'] ?? null, 'summary' => $b['summary']]);
    }

    /** Filtro de etiquetas de la pantalla: cumple TODAS las elegidas (p158, D-94: sin filtro de pérdidas prolongadas). */
    public static function passes(array $row, array $labels): bool
    {
        return array_diff($labels, $row['labels']) === [];
    }
}
