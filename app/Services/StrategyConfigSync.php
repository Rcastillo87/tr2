<?php

declare(strict_types=1);

namespace App\Services;

use App\Helpers\RatingHelper;
use App\Models\Backtest;
use App\Models\BrokerAccount;
use App\Models\PaperStrategyConfig;
use App\Models\RealStrategySubscription;
use App\Models\ParamSearchRun;
use App\Models\RealTrade;
use App\Models\Strategy;
use App\Support\StrategyDeletionPlan;
use App\Support\SubscriptionRetirement;
use App\Support\StrategyLabel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Única vía de escritura de paper_strategy_configs.
 *
 * Modelo: 1 backtest -> N símbolos -> N configs (UNIQUE backtest_id, symbol).
 * Paper y Real leen la misma fila, así que sincronizar la config equivale a
 * sincronizar ambos. Las posiciones abiertas se gestionan con su
 * config_snapshot (no con la config viva), por eso un cambio aquí solo
 * afecta a entradas nuevas.
 */
final class StrategyConfigSync
{
    public const SOURCE_IMPLEMENT     = 'implement';
    public const SOURCE_BACKTEST_SAVE = 'backtest_save';
    public const SOURCE_STOP          = 'stop';
    public const SOURCE_DELETE        = 'backtest_delete';
    public const SOURCE_STRATEGY_DELETE = 'strategy_delete';

    /** Claves que describen la ejecución del backtest, no la estrategia. */
    private const RUN_ONLY_KEYS = [
        'symbol', 'interval', 'start_date', 'end_date',
        'walk_forward', 'n_windows', 'monthly_breakdown',
        'use_max_duration', 'use_trailing', // legacy: ningún motor las lee
    ];

    private const INTERVAL_LABELS = [
        '1' => '1m', '5' => '5m', '15' => '15m', '60' => 'H1',
        '120' => 'H2', '240' => 'H4', 'D' => 'D1',
    ];

    // ───────────────────────── Canonicalización e integridad ─────────────────────────

    public static function canonicalParams(array $runParams): array
    {
        return self::ksortRecursive(array_diff_key($runParams, array_flip(self::RUN_ONLY_KEYS)));
    }

    /**
     * HMAC del payload que viaja al navegador y vuelve en "Guardar".
     * Sin flags de precisión a propósito: el round-trip json_encode/json_decode
     * del navegador convierte 1.0 en 1, y ambos deben producir la misma firma.
     */
    public static function sign(array $data): string
    {
        $json = json_encode(self::ksortRecursive($data), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return hash_hmac('sha256', $json, (string) config('app.key'));
    }

    public static function verify(array $data, mixed $signature): bool
    {
        return is_string($signature) && hash_equals(self::sign($data), $signature);
    }

    /** Hash de identidad de un backtest: misma estrategia + símbolos + rango + parámetros. */
    public static function backtestHash(int $strategyId, array $symbols, string $interval, int $months, array $configParams): string
    {
        sort($symbols);
        $json = json_encode(
            [$strategyId, $symbols, $interval, $months, self::canonicalParams($configParams)],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );

        return md5($json); // backtests.hash es varchar(32)
    }

    // ───────────────────────── Sincronización ─────────────────────────

    /**
     * Crea/actualiza las configs de un backtest (una por símbolo).
     *
     * @param bool|null $activate true = activar todas (Implementar en Paper);
     *                            null = conservar el estado de cada config (auto-sync al guardar).
     * @return array{created: string[], updated: array<string, string[]>, unchanged: string[], deactivated: string[]}
     */
    public function syncFromBacktest(Backtest $backtest, string $source, ?bool $activate = null, ?int $userId = null): array
    {
        $backtest->loadMissing('strategy');

        $symbols = array_values(array_unique(array_map('strval', (array) $backtest->symbols)));
        if ($symbols === []) {
            throw new \DomainException("Backtest #{$backtest->id} no tiene símbolos.");
        }

        $runParams   = (array) $backtest->config_params;
        $params      = self::canonicalParams($runParams);
        $metricAttrs = $this->metricAttributes((array) ($backtest->metrics ?? []), $runParams, (int) $backtest->months);
        $perSymbolTrades = fn (string $symbol): array => ['avg_monthly_trades' => self::tradesPerMonth(
            (array) ($backtest->metrics ?? []), $runParams, (int) $backtest->months, $symbol, count($symbols)),
            'r_stats' => self::rStats((array) ($backtest->metrics ?? []), $symbol)];   // p209 (D-136)
        $summary     = ['created' => [], 'updated' => [], 'unchanged' => [], 'deactivated' => []];

        DB::transaction(function () use ($backtest, $symbols, $params, $metricAttrs, $perSymbolTrades, $source, $activate, $userId, &$summary) {
            $existing = PaperStrategyConfig::where('backtest_id', $backtest->id)
                ->lockForUpdate()
                ->get()
                ->keyBy('symbol');

            // Un símbolo nuevo en un backtest que ya opera entra activo (opción A acordada).
            $backtestIsLive = $existing->contains(fn (PaperStrategyConfig $c) => $c->active);

            // Cuentas donde el backtest ya opera en Real: la moneda nueva entra activa ahí también.
            $liveAccounts = $existing->isEmpty() ? [] : RealStrategySubscription::query()
                ->whereIn('paper_strategy_config_id', $existing->pluck('id'))
                ->where('status', 'active')
                ->distinct()
                ->pluck('broker_account_id')
                ->all();

            foreach ($symbols as $symbol) {
                $displayName = $this->displayName($backtest, $symbol);
                $config      = $existing->get($symbol);

                if ($config === null) {
                    $config = PaperStrategyConfig::create(array_merge($metricAttrs, $perSymbolTrades($symbol), [
                        'backtest_id'    => $backtest->id,
                        'display_name'   => $displayName,
                        'strategy_class' => 'DynamicStrategy',
                        'symbol'         => $symbol,
                        'interval'       => (string) $backtest->interval,
                        'params'         => $params,
                        'active'         => $activate ?? $backtestIsLive,
                    ]));
                    $this->audit($config, 'created', null, $params, array_keys($params), $source, $userId);
                    $this->ensureSubscriptions($config, $liveAccounts);
                    $summary['created'][] = $symbol;
                    continue;
                }

                $oldParams = self::canonicalParams((array) $config->params);
                $changed   = self::diffKeys($oldParams, $params);
                if ((string) $config->interval !== (string) $backtest->interval) {
                    $changed[] = 'interval';
                }
                $oldName = $config->display_name;

                $config->fill(array_merge($metricAttrs, $perSymbolTrades($symbol), [
                    'display_name' => $displayName,
                    'interval'     => (string) $backtest->interval,
                    'params'       => $params,
                ]));
                if ($activate !== null) {
                    $config->active = $activate;
                }
                $config->save();

                if ($oldName !== $displayName) {
                    $this->renameReferences($config, $oldName);
                }

                if ($changed !== []) {
                    $this->audit($config, 'updated', $oldParams, $params, $changed, $source, $userId);
                    $summary['updated'][$symbol] = $changed;
                } else {
                    $summary['unchanged'][] = $symbol;
                }
            }

            // Símbolos que el backtest ya no incluye: se desactivan, nunca se borran
            // (pueden tener historial de trades y posiciones abiertas que monitorear).
            foreach ($existing as $symbol => $config) {
                if (in_array((string) $symbol, $symbols, true) || ! $config->active) {
                    continue;
                }
                $config->update(['active' => false]);
                $this->audit($config, 'deactivated', (array) $config->params, null, [], $source, $userId);
                $summary['deactivated'][] = (string) $symbol;
                $this->retireSubscriptions([(int) $config->id]);   // 24-nov: fuera de Paper = fuera de Real
            }
        });

        Log::info('[CONFIG-SYNC] backtest #' . $backtest->id, ['source' => $source] + $summary);

        return $summary;
    }

    /**
     * Borra un backtest y sus configs Paper solo si nada sigue vivo en ellas (CFG-05). Devuelve el motivo del bloqueo,
     * o null si se borró. Bloquea: config activa, trade Paper abierto, trade Real en RealTrade::RECONCILE_STATUSES
     * (incluye 'orphaned': su reconciliación necesita la config). Las comprobaciones corren dentro de la transacción
     * con las configs bloqueadas. Deja una fila 'deleted' por config en strategy_config_changes y pausa sus suscripciones
     * Real, que si no quedarían activas y huérfanas. Las FK de esa tabla son ON DELETE SET NULL: al borrar, la fila pierde
     * paper_strategy_config_id y backtest_id, así que la identidad de lo borrado va en new_params['deleted'].
     */
    public function deleteBacktest(Backtest $backtest, ?int $userId = null): ?string
    {
        return DB::transaction(function () use ($backtest, $userId): ?string {
            $configs = PaperStrategyConfig::where('backtest_id', $backtest->id)->lockForUpdate()->get();
            $ids     = $configs->pluck('id');

            if ($configs->where('active', true)->isNotEmpty()) {
                return 'No puedes eliminar este backtest porque está OPERANDO en Paper Trading. Detenlo primero.';
            }
            $openPaper = DB::table('paper_trades')->whereIn('paper_strategy_config_id', $ids)->where('status', 'open')->count();
            if ($openPaper > 0) {
                return "No puedes eliminar este backtest: tiene {$openPaper} operación(es) Paper abierta(s). Espera a que cierren.";
            }
            $liveReal = RealTrade::whereIn('paper_strategy_config_id', $ids)
                ->whereIn('status', RealTrade::RECONCILE_STATUSES)->count();
            if ($liveReal > 0) {
                return "No puedes eliminar este backtest: tiene {$liveReal} operación(es) Real abierta(s) o por reconciliar. "
                     . 'Espera a que cierren o se reconcilien.';
            }

            $this->retireSubscriptions($ids->map(fn ($id) => (int) $id)->all());   // 24-nov: fuera de Paper = fuera de Real
            foreach ($configs as $config) {
                $tombstone = ['deleted' => ['config_id' => (int) $config->id, 'backtest_id' => (int) $backtest->id,
                                            'display_name' => $config->display_name]];
                $this->audit($config, 'deleted', (array) $config->params, $tombstone, [], self::SOURCE_DELETE, $userId);
            }
            PaperStrategyConfig::whereIn('id', $ids)->delete();
            $backtest->delete();

            Log::info('[CONFIG-SYNC] backtest #' . $backtest->id . ' eliminado', ['configs' => $ids->all(), 'user' => $userId]);

            return null;
        });
    }

    /**
     * D-63 (C5-13): borra una estrategia y todo lo suyo, en una transacción (todo o nada). Reglas en
     * App\Support\StrategyDeletionPlan. Lo de Real se conserva; las operaciones Real abiertas siguen gestionándose con
     * su config_snapshot (y la cuenta se sigue vigilando: RealTradingTickJob::openRealTrades).
     *
     * @return array{error: ?string, message: ?string}
     */
    public function deleteStrategy(Strategy $strategy, ?int $userId = null): array
    {
        return DB::transaction(function () use ($strategy, $userId): array {
            $strategy = Strategy::whereKey($strategy->id)->lockForUpdate()->first();
            if (! $strategy) {
                return ['error' => 'La estrategia ya no existe.', 'message' => null];
            }
            $backtestIds = Backtest::where('strategy_id', $strategy->id)->lockForUpdate()->pluck('id');
            $configs     = PaperStrategyConfig::whereIn('backtest_id', $backtestIds)->lockForUpdate()->get();
            $ids         = $configs->pluck('id');
            $subs        = RealStrategySubscription::whereIn('paper_strategy_config_id', $ids)->lockForUpdate()->get();
            $searching   = ParamSearchRun::where('strategy_id', $strategy->id)->whereIn('status', ParamSearchRun::ACTIVE)->count();

            $plan = StrategyDeletionPlan::decide(
                $configs->mapWithKeys(fn ($c) => [(int) $c->id => (bool) $c->active])->all(),
                $strategy->hasActivePaper(),
                $searching,
                $subs->mapWithKeys(fn ($s) => [(int) $s->id => UserDeactivation::hasLiveTrades((int) $s->id)])->all(),
            );
            if ($plan['error'] !== null) {
                return ['error' => $plan['error'], 'message' => null];
            }

            foreach ($configs as $config) {   // antes de borrar: las FK SET NULL anulan los ids de la fila de auditoría
                $tombstone = ['deleted' => ['config_id' => (int) $config->id, 'backtest_id' => (int) $config->backtest_id,
                                            'strategy_id' => (int) $strategy->id, 'display_name' => $config->display_name]];
                $this->audit($config, 'deleted', (array) $config->params, $tombstone, [], self::SOURCE_STRATEGY_DELETE, $userId);
            }
            $paperTrades = DB::table('paper_trades')->whereIn('paper_strategy_config_id', $ids)->delete();
            DB::table('paper_eval_state')->whereIn('paper_strategy_config_id', $ids)->delete();
            DB::table('paper_eval_log')->whereIn('paper_strategy_config_id', $ids)->delete();
            RealStrategySubscription::whereIn('id', $plan['retire_subs'])->update(['status' => 'paused', 'retire_on_close' => true]);
            $subsDeleted = RealStrategySubscription::whereIn('id', $plan['delete_subs'])->delete();
            $nConfigs    = PaperStrategyConfig::whereIn('id', $ids)->delete();
            $searches    = ParamSearchRun::where('strategy_id', $strategy->id)->delete();
            $backtests   = Backtest::whereIn('id', $backtestIds)->delete();
            $name        = $strategy->name;
            $strategy->delete();

            $n = ['backtests' => $backtests, 'searches' => $searches, 'configs' => $nConfigs, 'paper_trades' => $paperTrades,
                  'subs_deleted' => $subsDeleted, 'subs_retired' => count($plan['retire_subs'])];
            Log::info("[CONFIG-SYNC] estrategia #{$strategy->id} {$name} eliminada", $n + ['config_ids' => $ids->all(), 'user' => $userId]);

            return ['error' => null, 'message' => StrategyDeletionPlan::summary($name, $n)];
        });
    }

    /** Detiene un backtest en Paper y, por consiguiente, en Real (real_trader filtra psc.active). */
    public function deactivateBacktest(Backtest $backtest, ?int $userId = null): int
    {
        return DB::transaction(function () use ($backtest, $userId) {
            $configs = PaperStrategyConfig::where('backtest_id', $backtest->id)
                ->where('active', true)
                ->lockForUpdate()
                ->get();

            foreach ($configs as $config) {
                $config->update(['active' => false]);
                $this->audit($config, 'deactivated', (array) $config->params, null, [], self::SOURCE_STOP, $userId);
            }
            $this->retireSubscriptions($configs->pluck('id')->map(fn ($id) => (int) $id)->all());   // 24-nov

            return $configs->count();
        });
    }

    /**
     * Moneda nueva de un backtest que ya opera en Real: entra ACTIVA en las cuentas de $liveAccounts (opción A).
     * En el resto de cuentas no se crea nada (dueño, 24-nov): la config queda en «Agregar configuración» hasta que
     * el dueño la elija. Antes se creaba PAUSADA en todas las cuentas y parecía elegida.
     *
     * @param int[] $liveAccounts
     */
    public function ensureSubscriptions(PaperStrategyConfig $config, array $liveAccounts = []): void
    {
        if ($liveAccounts === []) {
            return;
        }
        BrokerAccount::whereIn('id', $liveAccounts)
            ->where('status', 'active')
            ->whereHas('user', fn ($u) => $u->where('is_active', true))   // U-3: nunca para usuarios inactivos
            ->get()->each(function (BrokerAccount $account) use ($config, $liveAccounts) {
            RealStrategySubscription::firstOrCreate(
                ['broker_account_id' => $account->id, 'paper_strategy_config_id' => $config->id],
                [
                    'user_id'  => $account->user_id,
                    'strategy' => $config->display_name,
                    'symbol'   => $config->symbol,
                    'interval' => $config->interval,
                    'status'   => 'active',
                ]
            );
        });
    }

    /**
     * Saca de Real las suscripciones de configs que salen de Paper (dueño, 24-nov): sin operación viva se borran; con
     * operación viva se pausan y se borran solas al cerrar (retire_on_close, purgeFinished cada 5 min). Llamar dentro
     * de la transacción del cambio de la config.
     *
     * @param int[] $configIds
     * @return array{deleted: int, retired: int}
     */
    private function retireSubscriptions(array $configIds): array
    {
        if ($configIds === []) {
            return ['deleted' => 0, 'retired' => 0];
        }
        $subs = RealStrategySubscription::whereIn('paper_strategy_config_id', $configIds)->lockForUpdate()->get();
        $plan = SubscriptionRetirement::split(
            $subs->mapWithKeys(fn ($s) => [(int) $s->id => UserDeactivation::hasLiveTrades((int) $s->id)])->all()
        );
        if ($plan['retire'] !== []) {
            RealStrategySubscription::whereIn('id', $plan['retire'])->update(['status' => 'paused', 'retire_on_close' => true]);
        }
        $deleted = $plan['delete'] !== [] ? RealStrategySubscription::whereIn('id', $plan['delete'])->delete() : 0;
        if ($subs->isNotEmpty()) {
            Log::info('[CONFIG-SYNC] suscripciones Real fuera de Paper', ['configs' => $configIds] + $plan);
        }

        return ['deleted' => (int) $deleted, 'retired' => count($plan['retire'])];
    }

    // ───────────────────────── Internos ─────────────────────────

    private function displayName(Backtest $backtest, string $symbol): string
    {
        $interval = (string) $backtest->interval;
        $label    = self::INTERVAL_LABELS[$interval] ?? $interval;
        $name     = $backtest->strategy?->name ?? "Backtest #{$backtest->id}";

        return StrategyLabel::compose($name, $symbol, $label);
    }

    /**
     * Mantiene coherentes las referencias por texto mientras paper_trader siga
     * identificando trades por display_name (se elimina en la fase 0.6).
     */
    private function renameReferences(PaperStrategyConfig $config, string $oldName): void
    {
        RealStrategySubscription::where('paper_strategy_config_id', $config->id)
            ->update(['strategy' => $config->display_name, 'interval' => $config->interval]);

        // Por nombre solo los trades de legado sin config_id: un trade con config_id es de SU config aunque otra
        // comparta la etiqueta (dos backtests de la misma estrategia, símbolo e intervalo), N-09
        DB::table('paper_trades')
            ->where('status', 'open')
            ->where(fn ($q) => $q->where('paper_strategy_config_id', $config->id)
                ->orWhere(fn ($legacy) => $legacy->whereNull('paper_strategy_config_id')->where('strategy', $oldName)))
            ->update(['strategy' => $config->display_name, 'paper_strategy_config_id' => $config->id]);
    }

    private function audit(PaperStrategyConfig $config, string $action, ?array $old, ?array $new,
                           array $changedKeys, string $source, ?int $userId): void
    {
        DB::table('strategy_config_changes')->insert([
            'paper_strategy_config_id' => $config->id,
            'backtest_id'              => $config->backtest_id,
            'symbol'                   => $config->symbol,
            'action'                   => $action,
            'old_params'               => $old === null ? null : json_encode($old, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'new_params'               => $new === null ? null : json_encode($new, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'changed_keys'             => self::toPgTextArray($changedKeys),
            'source'                   => $source,
            'user_id'                  => $userId,
        ]);
    }

    /**
     * Trades/mes de UNA moneda del backtest (RQ-01.1): trades cerrados por la estrategia (sin el cierre forzado
     * end_of_data) / meses del periodo efectivo (start_date → end_date del backtest; si faltan, los meses pedidos).
     * Fuente: metrics.trades_by_symbol (desde p49). Backtests anteriores: solo si tienen una moneda (total_trades,
     * que puede incluir como máximo 1 cierre forzado). Sin dato fiable o sin periodo válido: null (la UI muestra N/D).
     * Es una métrica histórica del backtest, no el ritmo de Paper.
     *
     * @param array<string, mixed> $metrics
     * @param array<string, mixed> $runParams
     */
    public static function tradesPerMonth(array $metrics, array $runParams, int $months, string $symbol, int $symbolCount): ?float
    {
        $bySymbol = $metrics['trades_by_symbol'] ?? null;
        if (is_array($bySymbol) && isset($bySymbol[$symbol]) && is_numeric($bySymbol[$symbol])) {
            $trades = (float) $bySymbol[$symbol];
        } elseif ($symbolCount === 1 && isset($metrics['total_trades']) && is_numeric($metrics['total_trades'])) {
            $trades = max(0.0, (float) $metrics['total_trades'] - (float) ($metrics['closed_at_end'] ?? 0));
        } else {
            return null;
        }
        $from = $runParams['start_date'] ?? null;
        $to   = $runParams['end_date'] ?? null;
        $span = null;
        if (is_string($from) && is_string($to) && strtotime($from) !== false && strtotime($to) !== false) {
            $days = (strtotime($to) - strtotime($from)) / 86400;
            $span = $days > 0 ? $days / 30.4375 : null;
        }
        $span ??= $months > 0 ? (float) $months : null;
        if ($span === null || $span < 0.5 || $trades < 0) {
            return null;
        }

        return round(min($trades / $span, 9999.99), 2);   // numeric(6,2)
    }

    /**
     * p209 (D-136): resultado por operación de UNA moneda del backtest, en veces lo arriesgado (motor: metrics.r_stats): n, avg, sd,
     * flat. null si falta o no es creíble (viene del navegador al guardar): el semáforo negro usa entonces el promedio de las demás.
     */
    public static function rStats(array $metrics, string $symbol): ?array
    {
        $s = $metrics['r_stats'][$symbol] ?? null;
        foreach (['n', 'avg', 'sd', 'flat'] as $k) {
            if (! is_array($s) || ! isset($s[$k]) || ! is_numeric($s[$k])) {
                return null;
            }
        }
        $ok = $s['n'] >= 1 && abs($s['avg']) <= 50 && $s['sd'] >= 0 && $s['sd'] <= 200 && $s['flat'] >= 0 && $s['flat'] <= 200;

        return $ok ? ['n' => (int) $s['n'], 'avg' => (float) $s['avg'], 'sd' => (float) $s['sd'], 'flat' => (float) $s['flat']] : null;
    }

    /**
     * Conteos de trades enviados por el navegador al guardar: se conservan solo si cuadran con el total firmado
     * (suma por moneda + cierres forzados = total_trades) y nombran las monedas del backtest; si no, se descartan.
     *
     * @param array<string, mixed> $metrics
     * @param list<string> $symbols
     * @return array<string, mixed>
     */
    public static function consistentTradeCounts(array $metrics, array $symbols): array
    {
        $by  = $metrics['trades_by_symbol'] ?? null;
        $end = $metrics['closed_at_end'] ?? 0;
        $ok = is_array($by) && is_numeric($end) && (int) $end >= 0 && (int) $end <= count($symbols)
            && array_keys($by) == array_values(array_intersect(array_keys($by), $symbols)) && count($by) === count($symbols)
            && array_reduce($by, fn ($c, $v) => $c && is_numeric($v) && (int) $v >= 0, true)
            && array_sum(array_map('intval', $by)) + (int) $end === (int) ($metrics['total_trades'] ?? -1);
        if (! $ok) {
            unset($metrics['trades_by_symbol'], $metrics['closed_at_end']);
        } else {
            $metrics['trades_by_symbol'] = array_map('intval', $by);
            $metrics['closed_at_end'] = (int) $end;
        }

        return $metrics;
    }

    /** Mapea métricas del backtest a columnas de la config, respetando la precisión de cada numeric. */
    private function metricAttributes(array $m, array $runParams, int $months): array
    {
        $num = static fn (string $k): ?float => isset($m[$k]) && is_numeric($m[$k]) ? (float) $m[$k] : null;
        $clamp = static fn (?float $v, float $max): ?float => $v === null ? null : max(-$max, min($max, $v));

        $winRate = $num('win_rate');
        $sharpe  = $num('sharpe_ratio');
        $pf      = $num('profit_factor');
        $avgPnl  = $num('avg_monthly_pnl');
        $consist = $num('consist_pct');

        $toMonth = static fn ($d): ?string => is_string($d) && preg_match('/^\d{4}-\d{2}/', $d) ? substr($d, 0, 7) : null;

        return [
            'audited_months'      => $months > 0 ? $months : null,
            'avg_win_rate'        => $clamp($winRate, 999.99),     // numeric(5,2)
            'sharpe_ratio'        => $clamp($sharpe, 9999.99),     // numeric(6,2)
            'profit_factor'       => $clamp($pf, 999.99),          // numeric(5,2) - PF sin pérdidas desborda
            'total_return_pct'    => $clamp($num('total_return_pct'), 9999.9999), // numeric(8,4)
            'avg_monthly_pnl'     => $clamp($avgPnl, 999.9999),    // numeric(7,4)
            'consistency_pct'     => $clamp($consist, 9999.9),     // numeric(5,1)
            'backtest_range_from' => $toMonth($runParams['start_date'] ?? null),
            'backtest_range_to'   => $toMonth($runParams['end_date'] ?? null),
            'star_rating'         => RatingHelper::fromMetrics($m + ['risk_per_trade_pct' => RatingHelper::riskOf((array) $runParams)]),   // D-70 · p180
        ];
    }

    /** @return string[] claves cuyo valor difiere (incluye añadidas y eliminadas). */
    private static function diffKeys(array $old, array $new): array
    {
        $changed = [];
        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $key) {
            $a = array_key_exists($key, $old) ? json_encode($old[$key]) : null;
            $b = array_key_exists($key, $new) ? json_encode($new[$key]) : null;
            if ($a !== $b) {
                $changed[] = (string) $key;
            }
        }
        sort($changed);

        return $changed;
    }

    private static function ksortRecursive(array $data): array
    {
        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $data[$k] = self::ksortRecursive($v);
            }
        }
        if (! array_is_list($data)) {
            ksort($data, SORT_STRING);
        }

        return $data;
    }

    private static function toPgTextArray(array $values): string
    {
        $quoted = array_map(static fn ($v) => '"' . addcslashes((string) $v, '"\\') . '"', $values);

        return '{' . implode(',', $quoted) . '}';
    }
}
