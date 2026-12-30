<?php

namespace App\Support;

/**
 * p214 (D-140): por qué una cuenta de Real no está abriendo operaciones, en palabras para el inversionista. Pura, sin base: recibe el
 * estado que ya calcula App\Services\RiskLimits::evaluate (la misma regla y el mismo orden del motor).
 */
final class NoEntryNotice
{
    private const KEEP = 'Lo que está abierto sigue con su SL y su TP.';

    /** @return array{0: string, 1: string}|null [icono, texto]; null si opera normal */
    public static function text(bool $active, int $subs, array $r, string $nextMonth): ?array
    {
        $until = $r['paused_text'] ?? null;

        return match (true) {
            ! $active => ['⏸️', 'La cuenta está pausada. ' . self::KEEP . ' Para que vuelva a abrir, usa «Reanudar Cuenta» en Gestionar cuentas.'],
            $subs === 0 => ['⚪', 'La cuenta no tiene suscripciones activas. Se agregan en Gestionar cuentas › Editar plan.'],
            default => match ($r['state'] ?? 'ok') {
                'paused' => ['⏸️', 'La cuenta llegó a la pérdida que aceptaste y está en pausa' . ($until ? " hasta el {$until}" : '; vuelve en unos minutos') . '. ' . self::KEEP],
                'blocked' => ['🛑', 'La cuenta llegó a la pérdida máxima que aceptaste en tu plan (' . RealRisk::fmt((float) $r['max_loss']) . '). ' . self::KEEP
                    . (empty($r['pause_days']) ? " Vuelve a abrir el {$nextMonth}." : " Entra en pausa por {$r['pause_days']} " . ((int) $r['pause_days'] === 1 ? 'día.' : 'días.'))],
                'full' => ['🔒', "Ya tiene abiertas todas las que permite tu plan ({$r['open']} de {$r['max_open']}). Abrirá otra cuando se cierre una."],
                'black' => ['⚫', 'El semáforo negro la detuvo: el sistema va mucho peor de lo normal y así cuida tu dinero. ' . self::KEEP . ' Vuelve sola cuando mejore; no tienes que hacer nada.'],
                'waiting_baseline' => ['⏳', 'Falta confirmar con Bybit el saldo de la cuenta. Se intenta cada minuto y vuelve sola. ' . self::KEEP],
                'unresolved' => ['⏳', 'Se está confirmando una operación con Bybit. Se intenta cada minuto y vuelve sola. ' . self::KEEP],
                default => null,
            },
        };
    }
}
