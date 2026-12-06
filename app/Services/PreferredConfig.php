<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Estrategia preferida por moneda para Real (p144, D-85, dueño 05-dic). Real solo puede tener una posición por moneda
 * y cuenta; si dos suscripciones de la misma moneda dan señal a la vez, abre la que evalúa primero. La preferida
 * (paper_strategy_configs.preferred) se evalúa primero (RealTradingAccountTickJob ordena por ella). Solo decide los
 * empates: si ya hay una posición abierta de otra estrategia, la preferida espera a que se cierre.
 * Una sola preferida por moneda (índice único parcial); se marca desde el Historial, solo en configuraciones activas.
 */
class PreferredConfig
{
    /**
     * Marca o desmarca la configuración ACTIVA de ese backtest y esa moneda como preferida. Al marcarla, la que era
     * preferida de esa moneda deja de serlo.
     * @return array{ok: bool, preferred?: bool, previous?: ?object, error?: string}
     */
    public function toggle(int $backtestId, string $symbol, ?int $userId): array
    {
        return DB::transaction(function () use ($backtestId, $symbol, $userId) {
            $cfg = DB::selectOne('SELECT id, symbol, preferred FROM paper_strategy_configs
                                  WHERE backtest_id = ? AND symbol = ? AND active ORDER BY id LIMIT 1 FOR UPDATE',
                [$backtestId, $symbol]);
            if ($cfg === null) {
                return ['ok' => false, 'error' => "el backtest #{$backtestId} no está operando {$symbol} en Paper"];
            }
            $previous = null;
            if (! $cfg->preferred) {
                $previous = DB::selectOne('SELECT id, backtest_id FROM paper_strategy_configs
                                           WHERE symbol = ? AND preferred AND id <> ? FOR UPDATE', [$symbol, $cfg->id]);
                DB::update('UPDATE paper_strategy_configs SET preferred = false, updated_at = now() WHERE symbol = ? AND preferred AND id <> ?',
                    [$symbol, $cfg->id]);
            }
            DB::update('UPDATE paper_strategy_configs SET preferred = ?, updated_at = now() WHERE id = ?', [! $cfg->preferred, $cfg->id]);
            Log::info("[REAL] Preferida de {$symbol}: config #{$cfg->id} (backtest #{$backtestId}) "
                . ($cfg->preferred ? 'desmarcada' : 'marcada') . ($previous ? " (antes: config #{$previous->id})" : '')
                . " por el usuario #{$userId}");

            return ['ok' => true, 'preferred' => ! $cfg->preferred, 'previous' => $previous];
        });
    }

    /**
     * Preferida actual de cada moneda, para el aviso de la pantalla: símbolo => «Estrategia (#backtest)».
     * @return array<string, string>
     */
    public function holders(): array
    {
        $rows = DB::select('SELECT c.symbol, c.backtest_id, c.active, s.name FROM paper_strategy_configs c
                            LEFT JOIN backtests b ON b.id = c.backtest_id LEFT JOIN strategies s ON s.id = b.strategy_id
                            WHERE c.preferred');
        $out = [];
        foreach ($rows as $r) {
            $out[$r->symbol] = ($r->name ?? 'Estrategia') . " (#{$r->backtest_id})" . ($r->active ? '' : ' — detenida');
        }

        return $out;
    }
}
