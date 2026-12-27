<?php

namespace App\Services;

use App\Support\RealRisk;
use App\Support\SizeLight;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * p207 (D-135): riesgo por operación y semáforo de Paper (uno solo para todas las configuraciones; Real tiene los suyos por
 * suscripción y por cuenta). Se guardan en python_engine_state (clave KEY, JSON) y los lee el motor al abrir
 * (python-engine/trading/paper_size.py: la misma regla; size_light_test y paper_size_test vigilan que no se separen).
 */
class PaperSize
{
    public const KEY = 'paper_size';
    /** Paper abre una posición por configuración: sin el recorte de «una por moneda» de Real. */
    private const SHARE = 1.0;

    /** @return array{risk: float, cfg: array, window: int, pace: array, light: array, next: float} ajustes y con cuánto abre la próxima */
    public function state(): array
    {
        $row = DB::selectOne('SELECT (SELECT value FROM python_engine_state WHERE key = ?) AS value, count(*) AS n,'
            . ' avg(avg_monthly_trades) * count(*) AS monthly FROM paper_strategy_configs WHERE active', [self::KEY]);
        $s = self::parse($row->value);
        $cfg = SizeLight::settings($s, $row->monthly, self::SHARE);
        $light = SizeLight::level($cfg['enabled'] ? $this->recent($cfg['window'] * 3) : [], $cfg);

        return [
            'risk'   => $s['risk_pct'],
            'cfg'    => $cfg,
            'window' => (int) ($s['size_light_window'] ?? SizeLight::DEFAULTS['window']),   // el número a mano, aunque esté en automático
            'pace'   => ['subs' => (int) $row->n, 'monthly' => $row->monthly === null ? null : (float) $row->monthly],
            'light'  => $light,
            'next'   => round($s['risk_pct'] * $light['mult'], 4),
        ];
    }

    /** «31 operaciones (22 configuraciones activas · unas 84 al mes · cerca de 11 días)». */
    public static function autoText(array $pace): string
    {
        return SizeLight::autoText($pace, self::SHARE, ['configuración activa', 'configuraciones activas', 'configuraciones activas']);
    }

    /** @param array $light ajustes ya validados (SizeLight::fromForm) */
    public function save(float $risk, array $light, ?int $userId): void
    {
        DB::statement('INSERT INTO python_engine_state (key, value, updated_at) VALUES (?, ?, now())'
            . ' ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()',
            [self::KEY, json_encode(['risk_pct' => $risk] + $light, JSON_THROW_ON_ERROR)]);
        Log::info("[PAPER] riesgo {$risk} % y semáforo guardados por el usuario #{$userId}");
    }

    /** Lo guardado; lo que falte o no sirva queda en el valor por defecto. */
    public static function parse(?string $value): array
    {
        $d = json_decode((string) $value, true);
        $d = is_array($d) ? $d : [];
        $r = $d['risk_pct'] ?? null;

        return ['risk_pct' => is_numeric($r) && (float) $r >= RealRisk::MIN && (float) $r <= RealRisk::MAX ? (float) $r : RealRisk::DEFAULT] + $d;
    }

    /** Resultados en R de las últimas cerradas de Paper, de la más nueva a la más vieja. @return list<float|null> */
    private function recent(int $limit): array
    {
        return array_map(function ($t) {
            $m = TradeChart::money('paper', $t);

            return SizeLight::tradeR($m['net'], $m['size'], $t->entry_price, TradeChart::initialSl('paper', $t));
        }, DB::select('SELECT entry_price, side, sl, size, pnl, commission, funding, be_activated, trailing_applied, vol_widened,'
            . " jsonb_build_object('signal_sl_pct', config_snapshot->'signal_sl_pct', 'sl_pct', config_snapshot->'sl_pct')::text AS config_snapshot"
            . " FROM paper_trades WHERE status = 'closed' AND exit_time IS NOT NULL ORDER BY exit_time DESC, id DESC LIMIT ?", [$limit]));
    }
}
