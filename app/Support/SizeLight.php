<?php

namespace App\Support;

/**
 * p186 (dueño 23-dic, D-115): SEMÁFORO DE TAMAÑO por cuenta de Real. La misma regla del motor
 * (python-engine/trading/size_light.py), para mostrar en «Límites de riesgo» en qué escalón va cada cuenta:
 * suma de las últimas `window` operaciones cerradas en «veces lo arriesgado» (R = neto ÷ (tamaño inicial × distancia al
 * SL inicial)); ≥ up_r → riesgo × up_mult; < 0 → × down_mult; en medio, o con menos cerradas → ×1. Puro: se prueba sin base.
 */
final class SizeLight
{
    public const DEFAULTS = ['enabled' => true, 'window' => 15, 'up_r' => 2.0, 'up_mult' => 1.5, 'down_mult' => 0.5];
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
     * ['mult', 'level' (up | normal | down | warmup | off), 'total' (suma o null), 'n'].
     */
    public static function level(array $results, array $cfg): array
    {
        if (! ($cfg['enabled'] ?? true)) {
            return ['mult' => 1.0, 'level' => 'off', 'total' => null, 'n' => 0];
        }
        $rs = array_slice(array_values(array_filter($results, fn ($r) => $r !== null)), 0, (int) $cfg['window']);
        if (count($rs) < (int) $cfg['window']) {
            return ['mult' => 1.0, 'level' => 'warmup', 'total' => null, 'n' => count($rs)];
        }
        $total = round(array_sum($rs), 4);
        if ($total < 0) {
            return ['mult' => (float) $cfg['down_mult'], 'level' => 'down', 'total' => $total, 'n' => count($rs)];
        }
        if ($total >= (float) $cfg['up_r']) {
            return ['mult' => (float) $cfg['up_mult'], 'level' => 'up', 'total' => $total, 'n' => count($rs)];
        }

        return ['mult' => 1.0, 'level' => 'normal', 'total' => $total, 'n' => count($rs)];
    }

    /** «1,5» · «0,5» · «2». */
    public static function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, ',', ''), '0'), ',');
    }

    /** Etiqueta del panel: [icono, texto, tono (profit | loss | neutral | muted)]. */
    public static function chip(array $light, array $cfg): array
    {
        $sum = $light['total'] !== null ? (($light['total'] >= 0 ? '+' : '−') . self::num(abs($light['total']))) : null;

        return match ($light['level']) {
            'up'     => ['🟢', 'Semáforo ×' . self::num($light['mult']) . " · últimas {$cfg['window']}: {$sum}", 'profit'],
            'down'   => ['🔴', 'Semáforo ×' . self::num($light['mult']) . " · últimas {$cfg['window']}: {$sum}", 'loss'],
            'normal' => ['⚪', "Semáforo ×1 · últimas {$cfg['window']}: {$sum}", 'neutral'],
            'warmup' => ['⚪', "Semáforo ×1 · {$light['n']} de {$cfg['window']} cerradas", 'neutral'],
            default  => ['⏸', 'Semáforo apagado', 'muted'],
        };
    }
}
