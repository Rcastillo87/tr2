<?php

namespace App\Services;

use App\Models\BrokerAccount;
use App\Models\PaperStrategyConfig;
use App\Models\RealStrategySubscription;
use App\Support\RealRisk;
use App\Support\StrategyLabel;
use App\Support\SubscriptionRetirement;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * p210 (dueño 28-dic, D-137): PLAN DE RIESGO de una cuenta de Real. Se elige cuánto se acepta perder en un mes malo (tope = pérdida
 * máxima del mes) y las suscripciones con su riesgo; cada una gasta su parte y la suma no puede pasar del tope.
 *   gasto de una suscripción (% de la cuenta) = riesgo × MARGIN × √(operaciones al mes × flat²)
 * flat (paper_strategy_configs.r_stats): cuánto se mueve una operación, en veces lo arriesgado, si la configuración dejara de ganar; con
 * pocas operaciones se acerca al promedio de todas (PRIOR_N). MARGIN se calibró con jun-25 → feb-26 y se midió de mar-26 a dic-26: como
 * si nada ganara, la cuenta llega al tope 1 de cada 19 meses (1 de 9 con 3 a 5 suscripciones). Contar cuáles pierden juntas no pasó la
 * prueba (ml_lab/barra.py). Es un cálculo: el freno de verdad es la pérdida máxima del mes (RiskLimits y el motor).
 * La misma suma en public/js/risk-plan.js; aquí se valida y se guarda todo junto o nada.
 */
final class RiskPlan
{
    public const MARGIN = 0.5;
    public const PRIOR_N = 30;
    public const PRESETS = ['Cuidadoso' => 4, 'Medio' => 8, 'Arriesgado' => 12];
    public const FEW = 6;   // con menos suscripciones se avisa que se depende mucho de cada una
    private const FLAT = 1.5;      // sin ningún backtest con datos: lo típico de las configuraciones de dic-26
    private const MONTHLY = 4.0;

    /** @return array<int, float> gasto por cada 1 % de riesgo, por id de configuración. $configs: id, avg_monthly_trades, r_stats */
    public static function costs(iterable $configs): array
    {
        $rows = [];
        $n = $sum = $pace = $paced = 0;
        foreach ($configs as $c) {
            $s = is_string($c->r_stats ?? null) ? json_decode($c->r_stats, true) : ($c->r_stats ?? null);
            $m = is_numeric($c->avg_monthly_trades) ? (float) $c->avg_monthly_trades : null;
            $rows[(int) $c->id] = [$s['n'] ?? 0, (float) ($s['flat'] ?? 0), $m];
            $n += $s['n'] ?? 0;
            $sum += ($s['n'] ?? 0) * ($s['flat'] ?? 0) ** 2;
            $pace += $m ?? 0;
            $paced += $m === null ? 0 : 1;
        }
        $all = $n > 0 ? $sum / $n : self::FLAT ** 2;
        $monthly = $paced > 0 ? $pace / $paced : self::MONTHLY;

        return array_map(function ($r) use ($all, $monthly) {
            $w = $r[0] / ($r[0] + self::PRIOR_N);

            return round(self::MARGIN * sqrt(($r[2] ?? $monthly) * ($w * $r[1] ** 2 + (1 - $w) * $all)), 4);
        }, $rows);
    }

    /** Gasto por 1 % de riesgo de todas las configuraciones. */
    public static function allCosts(): array
    {
        return self::costs(DB::table('paper_strategy_configs')->get(['id', 'avg_monthly_trades', 'r_stats']));
    }

    /**
     * Lo que muestra el panel de una cuenta (subscriptions cargadas): tope, gasto total y por moneda, en % de la cuenta. Las que se retiran al
     * cerrar no cuentan; las pausadas sí (se pueden reanudar en cualquier momento).
     */
    public static function panel(BrokerAccount $a, array $costs): array
    {
        $parts = [];
        foreach ($a->subscriptions->reject(fn ($s) => $s->retire_on_close) as $s) {
            $coin = str_replace('USDT', '', (string) $s->symbol);
            $parts[$coin] = ($parts[$coin] ?? 0) + RealRisk::of($s->risk_override_pct) * ($costs[(int) $s->paper_strategy_config_id] ?? 0);
        }
        arsort($parts);
        $risks = $a->subscriptions->reject(fn ($s) => $s->retire_on_close)->map(fn ($s) => RealRisk::of($s->risk_override_pct));

        return ['cap' => (float) $a->max_monthly_loss_pct, 'used' => array_sum($parts), 'parts' => $parts, 'n' => $risks->count(),
            'risk' => $risks->isEmpty() ? null : [$risks->min(), $risks->max()]];
    }

    /**
     * Tarjetas del paso 2, con las configuraciones activas en Paper y las que la cuenta ya tiene.
     * @return array{units: Collection, cards: array}
     */
    public function units(BrokerAccount $account, bool $anon): array
    {
        $subs = $account->subscriptions()->get()->keyBy('paper_strategy_config_id');
        $configs = PaperStrategyConfig::with('backtest')->where(fn ($q) => $q->where('active', true)->orWhereIn('id', $subs->keys()))->get();
        $costs = self::allCosts();
        $live = $this->liveIds($subs->pluck('id')->all());
        $cards = app(SavedBacktests::class)->cardsByIds($configs->pluck('backtest_id')->filter()->unique()->all());

        // una tarjeta por backtest; si la cuenta ya tiene unas monedas y otras no (o con otro riesgo), van en tarjetas aparte
        $stateOf = fn ($c) => ! $subs->has($c->id) ? 'new' : ($subs[$c->id]->retire_on_close ? 'leaving' : (string) RealRisk::of($subs[$c->id]->risk_override_pct));
        $units = $configs->groupBy(fn ($c) => ($c->backtest_id ?? "c{$c->id}") . '|' . $stateOf($c))->map(function ($g) use ($subs, $costs, $live, $anon, $stateOf) {
            $first = $g->first();
            $state = $stateOf($first);
            $on = is_numeric($state);
            $symbols = $g->pluck('symbol')->map(fn ($s) => (string) $s)->unique()->values()->all();
            $interval = (string) ($first->backtest->interval ?? $first->interval);

            return [
                'id' => (int) $first->id, 'ids' => $g->pluck('id')->map(fn ($i) => (int) $i)->values()->all(),
                'backtest_id' => (int) $first->backtest_id, 'symbols' => $symbols, 'interval' => $interval, 'months' => (int) ($first->backtest->months ?? 0),
                'name' => $anon ? StrategyLabel::anon($g->pluck('id')->all(), $symbols, $interval) : trim(explode(' — ', (string) $first->display_name)[0]),
                'preferred' => $g->filter(fn ($c) => (bool) $c->preferred)->pluck('symbol')->map(fn ($s) => (string) $s)->values()->all(),
                'cost' => round($g->sum(fn ($c) => $costs[(int) $c->id] ?? 0), 4),
                'monthly' => (float) $g->sum(fn ($c) => (float) $c->avg_monthly_trades),
                'on' => $on, 'risk' => $on ? (float) $state : null,
                'live' => $on && $g->contains(fn ($c) => isset($live[(int) $subs[$c->id]->id])),
                'subs' => $g->map(fn ($c) => $subs[$c->id]->id ?? null)->filter()->map(fn ($i) => (int) $i)->values()->all(),   // p219: para mostrar cómo van
                'leaving' => $state === 'leaving',   // sale al cerrar su operación: todavía no se puede volver a agregar
            ];
        })->sort(fn ($a, $b) => \App\Support\CoinPriorityOrder::compare($a, $b))->values();

        return ['units' => $units, 'cards' => $cards];
    }

    /**
     * Guarda el plan completo en una transacción. $subs: [id de configuración => riesgo %]. Las que ya estaban conservan su estado; las que no
     * vienen salen (con operación viva, al cerrarla). Devuelve el error en palabras, o null.
     * @param array $settings columnas de la cuenta ya validadas (tope, abiertos, pausa, semáforos)
     */
    public function save(BrokerAccount $account, array $subs, array $settings): ?string
    {
        return DB::transaction(function () use ($account, $subs, $settings): ?string {
            BrokerAccount::whereKey($account->id)->lockForUpdate()->first();
            $have = RealStrategySubscription::where('broker_account_id', $account->id)->lockForUpdate()->get()->keyBy('paper_strategy_config_id');
            $configs = PaperStrategyConfig::whereIn('id', array_keys($subs))->get()->keyBy('id');
            foreach ($subs as $id => $risk) {
                $c = $configs[$id] ?? null;
                $s = $have[$id] ?? null;
                if ($s?->retire_on_close) {
                    return "{$s->symbol} está saliendo de la cuenta: espera a que cierre su operación para volver a agregarla.";
                }
                if ($c === null || (! $c->active && $s === null)) {
                    return 'Una de las configuraciones ya no está en Paper. Cierra esta ventana y vuelve a abrir el plan.';
                }
            }
            $used = self::total($subs, self::allCosts());
            $cap = (float) $settings['max_monthly_loss_pct'];
            if ($used > $cap + 0.005) {
                return 'Este plan gasta ' . RealRisk::fmt($used) . ' y tu tope es ' . RealRisk::fmt($cap) . ': baja el riesgo o quita suscripciones.';
            }

            foreach ($subs as $id => $risk) {
                $s = $have[$id] ?? new RealStrategySubscription(['user_id' => $account->user_id, 'broker_account_id' => $account->id, 'paper_strategy_config_id' => $id,
                    'strategy' => $configs[$id]->display_name, 'symbol' => $configs[$id]->symbol, 'interval' => $configs[$id]->interval, 'status' => 'active']);
                $s->risk_override_pct = $risk;   // a mano: no está en $fillable
                $s->save();
            }
            $gone = $have->reject(fn ($s, $id) => isset($subs[$id]) || $s->retire_on_close);
            $live = $this->liveIds($gone->pluck('id')->all());
            $plan = SubscriptionRetirement::split($gone->mapWithKeys(fn ($s) => [(int) $s->id => isset($live[(int) $s->id])])->all());
            if ($plan['retire'] !== []) {
                RealStrategySubscription::whereIn('id', $plan['retire'])->update(['status' => 'paused', 'retire_on_close' => true]);
            }
            if ($plan['delete'] !== []) {
                RealStrategySubscription::whereIn('id', $plan['delete'])->delete();
            }
            $account->update($settings);
            Log::info("[PLAN] cuenta {$account->id}: tope {$cap} %, gasta " . round($used, 2) . ' %', ['suscripciones' => count($subs), 'salen' => $plan]);

            return null;
        });
    }

    /** @param array<int, float> $subs riesgo % por configuración */
    public static function total(array $subs, array $costs): float
    {
        return array_sum(array_map(fn ($id, $risk) => $risk * ($costs[$id] ?? 0), array_keys($subs), $subs));
    }

    /** @return array<int, int> ids de suscripción con operación viva o sin confirmar, como llaves */
    private function liveIds(array $subIds): array
    {
        return DB::table('real_trades')->whereIn('subscription_id', $subIds)->whereIn('status', \App\Models\RealTrade::RECONCILE_STATUSES)
            ->distinct()->pluck('subscription_id')->map(fn ($i) => (int) $i)->flip()->all();
    }
}
