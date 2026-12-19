<?php

namespace App\Support;

/**
 * p160 (D-95): en qué quedó el cierre manual de una operación Real, para la ventana de /trading.
 * Se lee de la propia operación (estado y audit_log que escribe el motor después del pedido 'manual_close_requested'):
 *   closed      -> cerrada (precio, neto y motivo de salida)
 *   rejected    -> Bybit no la cerró y la posición sigue abierta (con el motivo que dio Bybit)
 *   unconfirmed -> Bybit no confirmó: queda «pending close» y el monitor la resuelve en el próximo ciclo
 *   closing     -> todavía en curso
 * Pura (sin base ni HTTP): la prueba la usa con arreglos.
 */
final class ManualCloseStatus
{
    /** Acciones del audit_log que dicen que Bybit no cerró la posición (la operación sigue o vuelve a 'open'). */
    private const REJECTED = ['close_rejected', 'close_not_filled'];

    /** @param array{status?: string, audit_log?: ?array, exit_price?: mixed, net_pnl?: mixed, pnl?: mixed, exit_reason?: ?string} $trade */
    public static function of(array $trade): array
    {
        $status = (string) ($trade['status'] ?? '');
        $after = self::afterRequest((array) ($trade['audit_log'] ?? []));
        $result = self::last($after, ['manual_close_result']);

        if ($status === 'closed') {
            return ['state' => 'closed', 'exit_price' => $trade['exit_price'] !== null ? (float) $trade['exit_price'] : null,
                    'net_pnl' => RealPnl::of($trade), 'exit_reason' => $trade['exit_reason'] ?? null];
        }
        if ($status === 'open') {
            $bad = self::last($after, self::REJECTED);
            if ($bad !== null) {
                return ['state' => 'rejected', 'message' => self::reason($bad)];
            }
            if ($result !== null && ($result['data']['closed'] ?? null) === false) {
                return ['state' => 'rejected', 'message' => (string) ($result['data']['error'] ?? 'Bybit no cerró la posición.')];
            }

            return ['state' => 'closing'];
        }
        if ($status === 'pending_close' && $result !== null) {
            return ['state' => 'unconfirmed'];
        }

        return ['state' => $status === 'pending_close' ? 'closing' : 'other', 'status' => $status];
    }

    /** Entradas del audit_log posteriores al último pedido de cierre manual (sin pedido: ninguna). */
    private static function afterRequest(array $log): array
    {
        $at = null;
        foreach ($log as $i => $e) {
            if (($e['action'] ?? null) === 'manual_close_requested') {
                $at = $i;
            }
        }

        return $at === null ? [] : array_slice($log, $at + 1);
    }

    private static function last(array $entries, array $actions): ?array
    {
        foreach (array_reverse($entries) as $e) {
            if (in_array($e['action'] ?? null, $actions, true)) {
                return $e;
            }
        }

        return null;
    }

    private static function reason(array $e): string
    {
        if (($e['action'] ?? '') === 'close_not_filled') {
            return 'Bybit no ejecutó la orden de cierre y la posición sigue viva.';
        }

        return (string) ($e['data']['reason'] ?? 'Bybit rechazó la orden de cierre.');
    }
}
