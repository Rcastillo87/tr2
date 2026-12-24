<?php

namespace App\Support;

/**
 * p186 (dueño 23-dic, D-115): SEMÁFORO DE TAMAÑO por cuenta de Real. La misma regla del motor
 * (python-engine/trading/size_light.py), para mostrar en «Límites de riesgo» en qué escalón va cada cuenta:
 * suma de las últimas `window` operaciones cerradas en «veces lo arriesgado» (R = neto ÷ (tamaño inicial × distancia al
 * SL inicial)); ≥ up_r → riesgo × up_mult; < 0 → × down_mult; en medio → ×1. Mientras junta `window` cerradas decide
 * con las últimas WARMUP (p194, D-119); con menos de esas, ×1. Puro: se prueba sin base.
 */
final class SizeLight
{
    public const DEFAULTS = ['enabled' => true, 'window' => 25, 'up_r' => 2.0, 'up_mult' => 1.5, 'down_mult' => 0.5];
    public const WARMUP = 5;   // p194: cuántas mira mientras no hay `window` cerradas (igual que el motor)
    /** Rangos válidos: los mismos CHECK de la base y del motor. */
    public const LIMITS = ['window' => [5, 100], 'up_r' => [0.0, 20.0], 'up_mult' => [1.0, 3.0], 'down_mult' => [0.1, 1.0]];

    /** Resultado de una operación en veces lo arriesgado; null si no se puede medir. */
    public static function tradeR($net, $size, $entry, $sl): ?float
    {
        if (! is_numeric($net) || ! is_numeric($size) || ! is_numeric($entry) || ! is_numeric($sl)) {
            return null;
        }
        $risk = (float) $size * abs((float) $entry - (float) $sl);

        return $risk > 0 ? (float) $net / $risk : null;
    }

    /** Ajustes de la cuenta con sus valores por defecto si faltan o están fuera de rango. */
    public static function settings(object|array $account): array
    {
        $a = (array) ($account instanceof \Illuminate\Database\Eloquent\Model ? $account->getAttributes() : $account);
        $out = self::DEFAULTS;
        if (array_key_exists('size_light_enabled', $a) && $a['size_light_enabled'] !== null) {
            $e = $a['size_light_enabled'];
            $out['enabled'] = is_string($e) && in_array(strtolower($e), ['t', 'f'], true) ? strtolower($e) === 't'   // pgsql crudo
                : filter_var($e, FILTER_VALIDATE_BOOLEAN);
        }
        foreach (self::LIMITS as $k => [$lo, $hi]) {
            $v = $a["size_light_{$k}"] ?? null;
            if (is_numeric($v) && (float) $v >= $lo && (float) $v <= $hi) {
                $out[$k] = $k === 'window' ? (int) $v : (float) $v;
            }
        }

        return $out;
    }

    /**
     * Escalón con los resultados en R de la más nueva a la más vieja (los null no cuentan):
     * ['mult', 'level' (up | normal | down | warmup | off), 'total' (suma o null), 'n' (cuántas mira), 'have' (cerradas, hasta `window`)].
     */
    public static function level(array $results, array $cfg): array
    {
        if (! ($cfg['enabled'] ?? true)) {
            return ['mult' => 1.0, 'level' => 'off', 'total' => null, 'n' => 0, 'have' => 0];
        }
        $rs = array_slice(array_values(array_filter($results, fn ($r) => $r !== null)), 0, (int) $cfg['window']);
        $have = count($rs);
        if ($have < self::WARMUP) {
            return ['mult' => 1.0, 'level' => 'warmup', 'total' => null, 'n' => $have, 'have' => $have];
        }
        if ($have < (int) $cfg['window']) {
            $rs = array_slice($rs, 0, self::WARMUP);
        }
        $total = round(array_sum($rs), 4);
        if ($total < 0) {
            return ['mult' => (float) $cfg['down_mult'], 'level' => 'down', 'total' => $total, 'n' => count($rs), 'have' => $have];
        }
        if ($total >= (float) $cfg['up_r']) {
            return ['mult' => (float) $cfg['up_mult'], 'level' => 'up', 'total' => $total, 'n' => count($rs), 'have' => $have];
        }

        return ['mult' => 1.0, 'level' => 'normal', 'total' => $total, 'n' => count($rs), 'have' => $have];
    }

    /** «1,5» · «0,5» · «2». */
    public static function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, ',', ''), '0'), ',');
    }

    /**
     * p195 (D-120): semáforo con que abrió una operación de Real, según su copia de configuración: [icono, «×0,5», tono, texto
     * al pasar el mouse]. null si abrió antes del semáforo (p186).
     */
    public static function tradeTag(array $snapshot): ?array
    {
        $mult = $snapshot['size_light_mult'] ?? null;
        if (! is_numeric($mult)) {
            return null;
        }
        $mult = (float) $mult;
        $pct = fn ($v) => rtrim(rtrim(number_format((float) $v, 3, ',', ''), '0'), ',') . ' %';
        $base = $snapshot['risk_base_pct'] ?? null;
        $used = $snapshot['risk_per_trade_pct'] ?? null;
        [$icon, $tone] = $mult > 1 ? ['🟢', 'profit'] : ($mult < 1 ? ['🔴', 'loss'] : ['⚪', 'neutral']);

        return [$icon, '×' . self::num($mult), $tone, 'Semáforo al abrir'
            . (is_numeric($base) && is_numeric($used) ? ': riesgo ' . $pct($base) . ' × ' . self::num($mult) . ' = ' . $pct($used) : '')];
    }

    /** Etiqueta del panel: [icono, texto, tono (profit | loss | neutral | muted)]. */
    public static function chip(array $light, array $cfg): array
    {
        $sum = $light['total'] !== null ? (($light['total'] >= 0 ? '+' : '−') . self::num(abs($light['total']))) : null;

        $have = $light['have'] ?? $light['n'];
        $text = 'Semáforo ×' . self::num($light['mult']) . " · últimas {$light['n']}: {$sum}"
            . ($have < $cfg['window'] ? " · {$have} de {$cfg['window']} cerradas" : '');

        return match ($light['level']) {
            'up'     => ['🟢', $text, 'profit'],
            'down'   => ['🔴', $text, 'loss'],
            'normal' => ['⚪', $text, 'neutral'],
            'warmup' => ['⚪', "Semáforo ×1 · {$have} de {$cfg['window']} cerradas", 'neutral'],
            default  => ['⏸', 'Semáforo apagado', 'muted'],
        };
    }
}
