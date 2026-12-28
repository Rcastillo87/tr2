<?php

namespace App\Services;

use App\Support\SizeLight;
use Illuminate\Support\Facades\DB;

/**
 * p209 (D-136): SEMÁFORO NEGRO por cuenta de Real (opcional): no abre cuando Paper va mucho peor de lo normal para sus estrategias
 * y vuelve sola cuando Paper mejora. Lo decide el motor (python-engine/trading/black_light.py), que deja el estado en
 * python_engine_state (clave KEY) en cada ciclo de Real; aquí solo se lee y se muestra.
 */
final class BlackLight
{
    public const KEY = 'black_light';
    /** Rangos a mano (los del CHECK de la base), en veces lo arriesgado. */
    public const LIMITS = ['stop' => [-100, -1], 'back' => [-99, 50]];
    public const FIELD_NAMES = ['black_stop' => 'número para parar', 'black_back' => 'número para volver'];
    public const MESSAGES = ['black_back.gt' => 'El número para volver tiene que ser mayor que el de parar.',
        'black_stop.required_if' => 'Escribe con cuánto para.', 'black_back.required_if' => 'Escribe con cuánto vuelve.'];
    private const STALE_MIN = 10;   // sin ciclo del motor en este tiempo, el estado no se da por bueno

    /** Lo último que calculó el motor, o null si no hay nada reciente. */
    public static function state(): ?array
    {
        $v = DB::selectOne("SELECT value FROM python_engine_state WHERE key = ? AND updated_at > now() - make_interval(mins => ?)", [self::KEY, self::STALE_MIN])?->value;
        $s = json_decode((string) $v, true);

        return is_array($s) && isset($s['accounts']) ? $s : null;
    }

    /** ¿La cuenta está en negro ahora? (encendido y activado por Paper) */
    public static function isOn(object $account, ?array $state): bool
    {
        return (bool) $account->black_enabled && (bool) ($state['accounts'][(string) $account->id]['on'] ?? false);
    }

    /** «para en −8,1 y vuelve en +12,7» del automático, o por qué todavía no se sabe. */
    public static function autoText(?array $s): string
    {
        return match (true) {
            $s === null                    => 'se calcula en el próximo ciclo del motor',
            $s['have'] < $s['window']      => "Paper lleva {$s['have']} de {$s['window']} operaciones cerradas: empieza a vigilar cuando las junte",
            $s['stop'] === null            => 'faltan los resultados de tus backtests: guárdalos de nuevo',
            default                        => 'para en ' . self::signed($s['stop']) . ' y vuelve en ' . self::signed($s['back']),
        };
    }

    /** Cómo va Paper y qué haría esta cuenta: [texto, ¿pararía?]; null si aún no se sabe. */
    public static function nowText(object $account, ?array $s): ?array
    {
        if (($s['sum'] ?? null) === null) {
            return null;
        }

        return ['Paper hoy va en ' . self::signed($s['sum']) . " en sus últimas {$s['window']} operaciones", (bool) ($s['accounts'][(string) $account->id]['on'] ?? false)];
    }

    public static function signed(float $v): string
    {
        return ($v < 0 ? '−' : '+') . SizeLight::num(abs($v));
    }

    public static function rules(): array
    {
        $num = fn (string $k) => ['required_if:black_auto,0', 'nullable', 'numeric', 'min:' . self::LIMITS[$k][0], 'max:' . self::LIMITS[$k][1]];

        return ['black_enabled' => ['nullable', 'boolean'], 'black_auto' => ['required', 'boolean'],
            'black_stop' => $num('stop'), 'black_back' => [...$num('back'), 'gt:black_stop']];
    }

    /** Los ajustes ya validados con rules(), listos para guardar; sin número, queda el que tenía la cuenta. */
    public static function fromForm(array $v): array
    {
        return ['black_enabled' => filter_var($v['black_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN), 'black_auto' => filter_var($v['black_auto'], FILTER_VALIDATE_BOOLEAN)]
            + (isset($v['black_stop'], $v['black_back']) ? ['black_stop' => round((float) $v['black_stop'], 2), 'black_back' => round((float) $v['black_back'], 2)] : []);
    }

    public static function savedText(object $a): string
    {
        return ! $a->black_enabled ? 'negro apagado'
            : 'negro encendido (' . ($a->black_auto ? 'automático' : 'para en ' . self::signed((float) $a->black_stop) . ', vuelve en ' . self::signed((float) $a->black_back)) . ')';
    }
}
