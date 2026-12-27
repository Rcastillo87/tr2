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
    public const DEFAULTS = ['enabled' => true, 'auto' => true, 'window' => 25, 'up_r' => 2.0, 'up_mult' => 1.5, 'down_mult' => 0.5];
    public const WARMUP = 5;   // p194: cuántas mira mientras no hay `window` cerradas (igual que el motor)
    /** p196 (D-121): modo automático, igual que el motor (ver size_light.py): operaciones de AUTO_DAYS días. */
    public const AUTO_DAYS = 11;
    public const ONE_PER_COIN = 0.82;
    public const AUTO_RANGE = [5, 40];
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

    /** Cuántas mirar según los trades al mes de las suscripciones activas; null si no se sabe. $share: Paper usa 1 (PaperSize). */
    public static function autoWindow(mixed $monthly, float $share = self::ONE_PER_COIN): ?int
    {
        $n = is_numeric($monthly) ? (float) $monthly * $share * self::AUTO_DAYS / 30 : 0.0;

        return $n > 0 ? max(self::AUTO_RANGE[0], min(self::AUTO_RANGE[1], (int) ($n + 0.5))) : null;
    }

    /** «25 operaciones (22 suscripciones · unas 68 al mes · cerca de 11 días)» o por qué no se puede calcular. */
    public static function autoText(?array $pace, float $share = self::ONE_PER_COIN, array $noun = ['suscripción', 'suscripciones', 'suscripciones activas']): string
    {
        $w = self::autoWindow($pace['monthly'] ?? null, $share);
        if ($w === null) {
            return "sin {$noun[2]} con trades al mes: usa el número manual";
        }
        $real = (float) $pace['monthly'] * $share;
        $days = (int) round($w / $real * 30);

        return "{$w} operaciones (" . $pace['subs'] . ' ' . $noun[$pace['subs'] === 1 ? 0 : 1] . ' · unas '
            . number_format(max(1, round($real)), 0, ',', '.') . ' al mes · cerca de ' . $days . ($days === 1 ? ' día)' : ' días)');
    }

    /**
     * Ajustes de la cuenta con sus valores por defecto si faltan o están fuera de rango. 'window' = cuántas mira de verdad (en
     * automático, según $monthly: trades al mes de sus suscripciones activas).
     */
    public static function settings(object|array $account, mixed $monthly = null, float $share = self::ONE_PER_COIN): array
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
        $auto = $a['size_light_auto'] ?? null;
        if ($auto !== null) {
            $out['auto'] = is_string($auto) && in_array(strtolower($auto), ['t', 'f'], true) ? strtolower($auto) === 't' : filter_var($auto, FILTER_VALIDATE_BOOLEAN);
        }
        if ($out['auto']) {
            $out['window'] = self::autoWindow($monthly, $share) ?? $out['window'];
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

    /** Validación del formulario (partials/_size_light_fields): los mismos rangos de la base y del motor. */
    public static function rules(): array
    {
        $num = fn (string $k, string $type = 'numeric') => ['required', $type, 'min:' . self::LIMITS[$k][0], 'max:' . self::LIMITS[$k][1]];

        return ['size_light_enabled' => ['nullable', 'boolean'], 'size_light_auto' => ['required', 'boolean'], 'size_light_window' => $num('window', 'integer'),
            'size_light_up_r' => $num('up_r'), 'size_light_up_mult' => $num('up_mult'), 'size_light_down_mult' => $num('down_mult')];
    }

    public const FIELD_NAMES = ['size_light_window' => 'operaciones que mira el semáforo', 'size_light_up_r' => 'suma para subir',
        'size_light_up_mult' => 'multiplicador cuando van bien', 'size_light_down_mult' => 'multiplicador cuando van en negativo'];

    /** Los ajustes ya validados con rules(), listos para guardar. */
    public static function fromForm(array $v): array
    {
        return [
            'size_light_enabled'   => filter_var($v['size_light_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'size_light_auto'      => filter_var($v['size_light_auto'], FILTER_VALIDATE_BOOLEAN),
            'size_light_window'    => (int) $v['size_light_window'],
            'size_light_up_r'      => round((float) $v['size_light_up_r'], 2),
            'size_light_up_mult'   => round((float) $v['size_light_up_mult'], 2),
            'size_light_down_mult' => round((float) $v['size_light_down_mult'], 2),
        ];
    }

    /** «semáforo encendido (automático, últimas 25: ≥ +2 → ×1,5, en negativo → ×0,5)» o apagado. $looks: cuántas mira de verdad. */
    public static function savedText(array $s, int $looks): string
    {
        return ! $s['size_light_enabled'] ? 'semáforo apagado (riesgo normal)'
            : 'semáforo encendido (' . ($s['size_light_auto'] ? 'automático, ' : '') . "últimas {$looks}: ≥ +" . self::num($s['size_light_up_r'])
              . ' → ×' . self::num($s['size_light_up_mult']) . ', en negativo → ×' . self::num($s['size_light_down_mult']) . ')';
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
