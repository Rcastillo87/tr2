<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** p219 (D-143): cómo va cada suscripción de Real en su cuenta: cerradas, ganadas, dinero, y lo abierto a precio de ahora. */
final class SubscriptionLive
{
    private const EMPTY = ['n' => 0, 'won' => 0, 'pnl' => 0.0, 'open' => 0, 'float' => null];

    /**
     * El precio de lo abierto es el cierre de la última vela de 1 minuto (la pantalla no espera al motor, p204); sin uno de hace 15 min o menos,
     * no se muestra. Dos consultas para todas.
     * @param  int[] $ids suscripciones
     * @return array<int, array{n: int, won: int, pnl: float, open: int, float: ?float}>
     */
    public static function of(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }
        $out = array_fill_keys($ids, self::EMPTY);
        $rows = DB::table('real_trades')->whereIn('subscription_id', $ids)->where('status', 'closed')->groupBy('subscription_id')
            ->selectRaw('subscription_id AS id, count(*) AS n, count(*) FILTER (WHERE COALESCE(net_pnl, pnl, 0) > 0) AS won, sum(COALESCE(net_pnl, pnl, 0)) AS pnl')->get();
        foreach ($rows as $r) {
            $out[(int) $r->id] = ['n' => (int) $r->n, 'won' => (int) $r->won, 'pnl' => (float) $r->pnl] + $out[(int) $r->id];
        }
        $open = DB::table('real_trades AS t')->whereIn('t.subscription_id', $ids)->where('t.status', 'open')
            ->leftJoin(DB::raw("LATERAL (SELECT close FROM ohlcv_data WHERE broker = 'bybit' AND symbol = t.symbol AND interval = '1' AND time > now() - interval '15 minutes'"
                . ' ORDER BY time DESC LIMIT 1) p'), DB::raw('true'), '=', DB::raw('true'))
            ->get(['t.subscription_id AS id', 't.side', 't.entry_price', 't.size', 'p.close']);
        foreach ($open as $t) {
            $now = TradeConfigView::floating((string) $t->side, (float) $t->entry_price, $t->close === null ? null : (float) $t->close, (float) $t->size);
            $o = &$out[(int) $t->id];
            $o['open']++;
            $o['float'] = $now === null ? $o['float'] : ($o['float'] ?? 0.0) + $now['usdt'];
            unset($o);
        }

        return $out;
    }

    /** Varias suscripciones en una sola tarjeta. */
    public static function sum(array $live, array $ids): array
    {
        $t = self::EMPTY;
        foreach (array_intersect_key($live, array_flip($ids)) as $l) {
            foreach (['n', 'won', 'pnl', 'open'] as $k) {
                $t[$k] += $l[$k];
            }
            $t['float'] = $l['float'] === null ? $t['float'] : ($t['float'] ?? 0.0) + $l['float'];
        }

        return $t;
    }
}
