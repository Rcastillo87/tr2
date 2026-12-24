<?php

namespace App\Support;

/**
 * p199 (D-126): cuentas de la Vista general. Puro, sin base. Cada operación cerrada llega como
 * ['ts' => cierre en segundos, 'net' => neto en $, 'r' => neto en «veces lo arriesgado» o null, 'cost' => comisión + funding,
 *  'sym', 'strat', 'side', 'reason'].
 * Los días, semanas (desde el lunes) y meses son los de Colombia y van por la fecha de CIERRE: es cuando cambia el saldo.
 */
final class OverviewStats
{
    public const TZ = 'America/Bogota';

    public static function day(int $ts): string
    {
        return (new \DateTimeImmutable('@' . $ts))->setTimezone(new \DateTimeZone(self::TZ))->format('Y-m-d');
    }

    /** Inicio (en segundos) de hoy, de la semana, del mes y del mes anterior. @return array{today: int, week: int, month: int, prev: int} */
    public static function starts(int $now): array
    {
        $d = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone(self::TZ))->setTime(0, 0);

        return ['today' => $d->getTimestamp(), 'week' => $d->modify('-' . ((int) $d->format('N') - 1) . ' days')->getTimestamp(),
                'month' => $d->modify('first day of this month')->getTimestamp(), 'prev' => $d->modify('first day of last month')->getTimestamp()];
    }

    /** @return list<array<string, mixed>> cerradas en [$from, $to) */
    public static function between(array $rows, int $from, ?int $to = null): array
    {
        return array_values(array_filter($rows, fn ($t) => $t['ts'] >= $from && ($to === null || $t['ts'] < $to)));
    }

    /**
     * Resumen de un grupo: total en $ y en R, ganadas (> 0, como D-60), promedios, ganado ÷ perdido y costos. El R solo cuenta
     * las que se pueden medir (nr).
     */
    public static function sum(array $rows): array
    {
        $o = ['n' => 0, 'wins' => 0, 'net' => 0.0, 'r' => 0.0, 'nr' => 0, 'cost' => 0.0];
        $g = $l = $gr = $lr = 0.0;
        $ngr = $nlr = 0;
        foreach ($rows as $t) {
            $o['n']++;
            $o['net'] += $t['net'];
            $o['cost'] += $t['cost'];
            $win = $t['net'] > 0;
            $o['wins'] += $win ? 1 : 0;
            $win ? $g += $t['net'] : $l -= $t['net'];
            if ($t['r'] !== null) {
                $o['r'] += $t['r'];
                $o['nr']++;
                if ($win) {
                    $gr += $t['r'];
                    $ngr++;
                } else {
                    $lr += $t['r'];
                    $nlr++;
                }
            }
        }
        $losses = $o['n'] - $o['wins'];

        return $o + ['losses' => $losses, 'wr' => $o['n'] ? $o['wins'] / $o['n'] * 100 : null, 'pf' => $l > 0 ? $g / $l : null, 'pf_r' => $lr < 0 ? $gr / -$lr : null,
            'avg_win' => $o['wins'] ? $g / $o['wins'] : null, 'avg_loss' => $losses ? -$l / $losses : null,
            'avg_win_r' => $ngr ? $gr / $ngr : null, 'avg_loss_r' => $nlr ? $lr / $nlr : null];
    }

    /** Agrupa por una clave: [clave => sum()], de mejor a peor por $order ('net' o 'r'). */
    public static function by(array $rows, string $key, string $order = 'net'): array
    {
        $g = [];
        foreach ($rows as $t) {
            $g[(string) $t[$key]][] = $t;
        }
        $g = array_map(self::sum(...), $g);
        uasort($g, fn ($a, $b) => $b[$order] <=> $a[$order]);

        return $g;
    }

    /** Racha actual: [cuántas, ganadas]. $rows en cualquier orden. */
    public static function streak(array $rows): array
    {
        usort($rows, fn ($a, $b) => $b['ts'] <=> $a['ts']);
        $n = 0;
        $win = $rows !== [] && $rows[0]['net'] > 0;
        foreach ($rows as $t) {
            if (($t['net'] > 0) !== $win) {
                break;
            }
            $n++;
        }

        return ['n' => $n, 'win' => $win];
    }

    /**
     * Curva acumulada desde $base con el valor $key de cada operación, y la caída desde el máximo. Con depósitos o retiros no se
     * mueve: solo cuentan las operaciones. @return array{points: list<array{0: int, 1: float}>, last: float, peak: float, dd: float, max_dd: float, max_dd_base: float}
     */
    public static function curve(array $rows, float $base, string $key = 'net'): array
    {
        usort($rows, fn ($a, $b) => $a['ts'] <=> $b['ts']);
        $v = $peak = $base;
        $maxDd = 0.0;
        $peakAt = $base;
        $pts = $rows === [] ? [] : [[$rows[0]['ts'] - 1, round($base, 4)]];
        foreach ($rows as $t) {
            if ($t[$key] === null) {
                continue;
            }
            $v += $t[$key];
            $peak = max($peak, $v);
            if ($peak - $v > $maxDd) {
                [$maxDd, $peakAt] = [$peak - $v, $peak];
            }
            $pts[] = [$t['ts'], round($v, 4)];
        }

        return ['points' => $pts, 'last' => $v, 'peak' => $peak, 'dd' => $peak - $v, 'max_dd' => $maxDd, 'max_dd_base' => $peakAt];
    }

    /** Un valor por día del mes que contiene $now: ['first' => 1 (lunes)…7, 'days' => [día => ['v' => ?float, 'n' => int]], 'today' => día]. */
    public static function calendar(array $rows, int $now, string $key = 'net'): array
    {
        $d = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone(self::TZ));
        $first = $d->modify('first day of this month');
        $days = array_fill(1, (int) $d->format('t'), ['v' => null, 'n' => 0]);
        $month = $d->format('Y-m-');
        foreach ($rows as $t) {
            $day = self::day($t['ts']);
            if (str_starts_with($day, $month) && $t[$key] !== null) {
                $i = (int) substr($day, 8);
                $days[$i] = ['v' => ($days[$i]['v'] ?? 0.0) + $t[$key], 'n' => $days[$i]['n'] + 1];
            }
        }

        return ['first' => (int) $first->format('N'), 'days' => $days, 'today' => (int) $d->format('j')];
    }

    /** Últimos $count meses con operaciones, del más nuevo al más viejo: ['Y-m' => ['net', 'pct' (del saldo al empezar el mes), 'r', 'n']]. */
    public static function months(array $rows, float $base, int $count = 6): array
    {
        usort($rows, fn ($a, $b) => $a['ts'] <=> $b['ts']);
        $out = [];
        $bal = $base;
        foreach ($rows as $t) {
            $m = substr(self::day($t['ts']), 0, 7);
            $out[$m] ??= ['net' => 0.0, 'start' => $bal, 'r' => 0.0, 'n' => 0];
            $out[$m]['net'] += $t['net'];
            $out[$m]['r'] += $t['r'] ?? 0.0;
            $out[$m]['n']++;
            $bal += $t['net'];
        }
        foreach ($out as &$m) {
            $m['pct'] = $m['start'] > 0 ? $m['net'] / $m['start'] * 100 : null;
        }
        unset($m);

        return array_slice(array_reverse($out, true), 0, $count, true);
    }

    /**
     * Riesgo de las posiciones abiertas si todas tocan su SL ahora, y lo que ya está asegurado (SL del lado de la ganancia).
     * $open: ['dir', 'entry', 'sl', 'size']. Bruto: sin comisión ni deslizamiento.
     */
    public static function openRisk(array $open): array
    {
        $risk = $locked = 0.0;
        $free = 0;
        foreach ($open as $p) {
            $v = $p['dir'] * ($p['sl'] - $p['entry']) * $p['size'];
            $v < 0 ? $risk -= $v : $locked += $v;
            $free += $v >= 0 ? 1 : 0;
        }

        return ['risk' => $risk, 'locked' => $locked, 'free' => $free];
    }

    /**
     * Las mismas operaciones en Paper y en Real: misma configuración, moneda y dirección, abiertas con menos de $within segundos
     * de diferencia y cerradas en los dos. @return array{n: int, paper: float, real: float}
     */
    public static function pairs(array $real, array $paper, int $within = 900): array
    {
        $o = ['n' => 0, 'paper' => 0.0, 'real' => 0.0];
        $used = [];
        foreach ($real as $r) {
            foreach ($paper as $k => $p) {
                if (! isset($used[$k]) && $r['cfg'] && $r['cfg'] === $p['cfg'] && $r['sym'] === $p['sym'] && $r['side'] === $p['side']
                    && abs($r['in'] - $p['in']) <= $within && $r['r'] !== null && $p['r'] !== null) {
                    $used[$k] = true;
                    $o['n']++;
                    $o['real'] += $r['r'];
                    $o['paper'] += $p['r'];
                    break;
                }
            }
        }

        return $o;
    }

    // ── textos ──

    public static function usd(float $v, bool $sign = true, ?int $dec = null): string
    {
        $dec ??= abs($v) >= 1000 ? 0 : 2;
        $v = round($v, $dec);

        return ($v < 0 ? '−' : ($sign && $v > 0 ? '+' : '')) . '$' . number_format(abs($v), $dec, ',', '.');
    }

    public static function num(float $v, int $dec = 1, string $unit = ''): string
    {
        $v = round($v, $dec);

        return ($v < 0 ? '−' : ($v > 0 ? '+' : '')) . number_format(abs($v), $dec, ',', '.') . ($unit !== '' ? " {$unit}" : '');
    }

    public static function tone(?float $v): string
    {
        return $v === null || abs($v) < 1e-9 ? '' : ($v > 0 ? 'p' : 'l');
    }
}
