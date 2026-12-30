<?php

namespace App\Support;

/**
 * p218 (D-142): lo que el inversionista ve de cada configuración, en palabras y con SU riesgo (no con el 1 % del backtest). Pura, sin base.
 * No lleva la ganancia del backtest: con otro riesgo y mirando el pasado, se leía como una promesa.
 */
final class PlainPast
{
    /** @param array|null $m resumen del backtest (SavedBacktests::cardFor → summary). $risk: % por operación de la cuenta. @return array{lines: list<string>, more: list<string>}|null */
    public static function of(?array $m, float $risk, ?float $monthly = null): ?array
    {
        if (! $m || ($m['total_trades'] ?? 0) < 1) {
            return null;
        }
        [$won, $all] = ($m['active_months'] ?? 0) ? [$m['positive_active_months'] ?? 0, $m['active_months']] : [$m['positive_months'] ?? 0, $m['months_count'] ?? 0];
        $dd = $m['max_drawdown_floating_pct'] ?? $m['max_drawdown_pct'] ?? null;
        $lines = $more = [];
        if ($all > 0) {
            $lines[] = "Ganó en {$won} de {$all} meses";
        }
        if (is_numeric($dd)) {
            $lines[] = 'Peor caída: cerca de ' . self::n(self::drop(abs((float) $dd), (float) ($m['risk_pct'] ?? 1), $risk), 1) . ' % arriesgando ' . RealRisk::fmt($risk);
        }
        if ($monthly !== null && $monthly > 0) {
            $more[] = 'Abre unas ' . self::n($monthly, $monthly < 3 ? 1 : 0) . ' operaciones al mes';
        }
        if (is_numeric($m['win_rate'] ?? null)) {
            $more[] = 'De cada 100 operaciones, gana ' . self::n((float) $m['win_rate'], 0) . ((float) $m['win_rate'] < 50 && ($m['profit_factor'] ?? 0) > 1 ? ': pierde más veces, pero las que gana son más grandes' : '');
        }
        if (is_numeric($m['profit_factor'] ?? null) && $m['profit_factor'] > 0) {
            $more[] = 'Por cada $1 que perdió, ganó $' . self::n((float) $m['profit_factor'], 2);
        }

        return $lines === [] ? null : ['lines' => $lines, 'more' => $more];
    }

    /** Peor caída llevada de un riesgo a otro: las pérdidas se encadenan, así que se escala en proporción y no se pasa de 100 %. */
    public static function drop(float $dd, float $from, float $to): float
    {
        return $from > 0 ? (1 - (1 - min($dd, 99.9) / 100) ** ($to / $from)) * 100 : $dd;
    }

    private static function n(float $v, int $d): string
    {
        return number_format($v, $d, ',', '.');
    }
}
