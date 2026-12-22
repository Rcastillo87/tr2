<?php

namespace App\Support;

/**
 * Meses del backtest con el retorno REAL de la cuenta (dueño, 25-nov): cada mes se mide sobre el saldo con que empezó
 * el mes (ganancia del mes ÷ saldo al empezar), y el acumulado es lo que creció la cuenta. Así el último acumulado es
 * exactamente el retorno de la moneda (antes se sumaban los % de cada operación: 27,91 % contra 30,01 % de SOL).
 * Puro; lo usan BacktestingController (consistencia y promedio guardados) y backtesting/partials/results.
 */
final class BacktestMonths
{
    /**
     * @param array<int, array> $monthly monthly_breakdown del motor (month, total_trades, wins, losses, total_pnl, total_pnl_pct)
     * @param float             $initial saldo inicial de la moneda
     * @return array<string, array{month: string, trades: int, wins: int, losses: int, pct: float, acum: float}> por mes
     */
    public static function build(array $monthly, float $initial): array
    {
        usort($monthly, fn ($a, $b) => strcmp((string) ($a['month'] ?? ''), (string) ($b['month'] ?? '')));
        $initial = $initial > 0 ? $initial : 10000.0;
        $balance = $initial;
        $out = [];
        foreach ($monthly as $m) {
            if (array_key_exists('total_pnl', $m) && is_numeric($m['total_pnl'])) {
                $pnl = (float) $m['total_pnl'];
                $pct = $balance > 0 ? $pnl / $balance * 100 : 0.0;
            } else {   // guardados sin la ganancia en dinero: el % del mes como venía
                $pct = (float) ($m['total_pnl_pct'] ?? 0);
                $pnl = $balance * $pct / 100;
            }
            $balance += $pnl;
            $out[(string) $m['month']] = [
                'month'  => (string) $m['month'],
                'trades' => (int) ($m['total_trades'] ?? 0),
                'wins'   => (int) ($m['wins'] ?? 0),
                'losses' => (int) ($m['losses'] ?? 0),
                'pct'    => $pct,
                'acum'   => ($balance / $initial - 1) * 100,
                'active' => self::isActive($m),   // p173 (D-105): cuenta para la consistencia
            ];
        }

        return $out;
    }

    /**
     * p173 (dueño, D-105): un mes cuenta para la consistencia si tuvo operaciones. Un mes del motor sin el dato
     * (guardados viejos sin total_trades) cuenta, como antes: si no, la consistencia de esos backtests caería a 0.
     */
    public static function isActive(array $rawMonth): bool
    {
        return ! array_key_exists('total_trades', $rawMonth) || (int) $rawMonth['total_trades'] > 0;
    }

    /** % de meses positivos sobre los meses con operaciones (D-105) y promedio mensual sobre todos (para guardar y para las estrellas). */
    public static function stats(array $months): array
    {
        $p = array_column($months, 'pct');
        $c = self::activeConsistency([$months], array_column($months, 'pct', 'month'));

        return [
            'consist' => $c['pct'],
            'avg'     => $p ? array_sum($p) / count($p) : 0.0,
        ];
    }

    /**
     * Consistencia de varias monedas (D-105): un mes cuenta si ALGUNA moneda operó; es positivo si la suma de las monedas
     * ese mes es > 0 (como la fila del consolidado). $builtList = salidas de build() de cada moneda; $totals = mes → suma %.
     * @return array{pct: float, active: int, positive: int}
     */
    public static function activeConsistency(array $builtList, array $totals): array
    {
        $active = [];
        foreach ($builtList as $built) {
            foreach ((array) $built as $k => $mm) {
                if ($mm['active'] ?? (($mm['trades'] ?? 0) > 0)) {
                    $active[(string) $k] = true;
                }
            }
        }
        $positive = count(array_filter(array_keys($active), fn ($k) => (float) ($totals[$k] ?? 0) > 0));
        $n = count($active);

        return ['pct' => $n > 0 ? round($positive / $n * 100, 1) : 0.0, 'active' => $n, 'positive' => $positive];
    }
}
