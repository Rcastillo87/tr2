<?php

namespace App\Services;

use App\Models\BrokerAccount;
use App\Models\RealTrade;
use App\Models\User;
use App\Support\OverviewStats as S;
use App\Support\RealPnl;
use App\Support\RealRisk;
use App\Support\SizeLight;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * p199 (D-126): datos de la Vista general, una versión por perfil. Solo lectura.
 * - administración: Real de UNA cuenta (con más de una, se elige: no se suma demo con real), Paper, riesgo, estado y mercado.
 * - inversionista: solo su cuenta y su dinero. NO se le envían estrategias, SL, TP, riesgo, R, semáforo ni motivos (D-71, D-117).
 * - consultor: solo Paper, en R (D-46: no ve Real).
 * Guardado TTL segundos por usuario y cuenta; los precios se mueven en el navegador.
 */
final class Overview
{
    private const TTL = 30;
    private const PAIR_WITHIN_S = 900;
    private const STALE_DATA_S = 300;

    public static function role(User $u): string
    {
        return $u->canViewAnalysisTools() ? 'admin' : ($u->isInversionista() ? 'investor' : 'consultant');
    }

    /** @return array<string, mixed> */
    public static function for(User $u, ?int $accountId): array
    {
        $role = self::role($u);
        if ($role === 'consultant') {
            return Cache::remember('overview:consultant', self::TTL, fn () => self::consultant(time()));
        }
        // la cuenta pedida, si es suya; si no, la primera activa que ya haya operado (dinero real antes que demo)
        $accounts = BrokerAccount::where('user_id', $u->id)->get();
        $used = RealTrade::whereIn('broker_account_id', $accounts->pluck('id'))->distinct()->pluck('broker_account_id')->flip();
        $accounts = $accounts
            ->sortBy(fn ($a) => [$a->status === 'active' ? 0 : 1, $used->has($a->id) ? 0 : 1, $a->account_type === 'real' ? 0 : 1, $a->id])->values();
        $account = $accounts->firstWhere('id', $accountId) ?? $accounts->first();
        $data = Cache::remember("overview:{$role}:{$u->id}:" . ($account?->id ?? 0), self::TTL,
            fn () => $role === 'admin' ? self::admin($account, time()) : self::investor($account, time()));

        return $data + ['accounts' => $accounts->map(fn ($a) => ['id' => (int) $a->id, 'label' => $a->label . ($a->account_type === 'demo' ? ' · demo' : '')])->all(),
                        'account_id' => $account?->id];
    }

    // ── perfiles ──

    private static function admin(?BrokerAccount $a, int $now): array
    {
        $t = S::starts($now);
        $real = $a ? self::closedReal((int) $a->id) : [];
        $paper = self::closedPaper($t['prev']);
        $month = S::between($real, $t['month']);
        $pMonth = S::between($paper, $t['month']);
        $base = $a ? self::base((int) $a->id) : null;
        $open = $a ? self::openReal((int) $a->id) : [];
        $risk = $a ? (new RiskLimits())->summary(collect([$a]))[$a->id] : null;
        $market = self::market();
        [$regimes, $engineOk] = self::regimes();
        $subs = $a ? self::subscriptions($a) : [];
        $light = $risk['light'] ?? null;

        $strats = [];
        foreach (['paper' => $pMonth, 'real' => $month] as $k => $rows) {
            foreach (S::by($rows, 'strat', 'r') as $name => $x) {
                $strats[$name][$k] = $x;
            }
        }
        uasort($strats, fn ($x, $y) => ($y['paper']['r'] ?? $y['real']['r'] ?? 0) <=> ($x['paper']['r'] ?? $x['real']['r'] ?? 0));

        return [
            'role' => 'admin', 'has_account' => $a !== null, 'now' => $now,
            'today' => S::sum(S::between($real, $t['today'])), 'week' => S::sum(S::between($real, $t['week'])), 'month' => S::sum($month),
            'prev' => S::sum(S::between($real, $t['prev'], $t['month'])),
            'balance' => $base === null ? null : self::balance((int) $a->id, $base, $real), 'base' => $base,
            'curve' => self::slim(S::curve($real, $base ?? 0.0)), 'calendar' => S::calendar($real, $now), 'streak' => S::streak($real),
            'open' => array_map(fn ($p) => self::openRow($p, true), $open), 'open_risk' => S::openRisk($open),
            'longs' => count(array_filter($open, fn ($p) => $p['dir'] > 0)),
            'if_all' => round(RealRisk::ifAllOpen(array_map(fn ($s) => ['symbol' => $s['symbol'], 'status' => $s['retire'] ? 'retiring' : $s['status'], 'pct' => $s['pct']], $subs)) * ($light['mult'] ?? 1.0), 2),
            'light' => $risk ? SizeLight::chip($light, $risk['light_cfg']) : null,
            'coins' => S::by($month, 'sym'), 'strats' => $strats, 'reasons' => S::by($month, 'reason'),
            'pairs' => S::pairs($month, $pMonth, self::PAIR_WITHIN_S),
            'attention' => self::attention($open, $subs, $risk, $market, $engineOk, $now),
            // arreglos y no objetos: la caché de Laravel no devuelve objetos
            'searches' => array_map(fn ($r) => (array) $r, DB::select("SELECT status, progress_done AS done, progress_total AS total FROM param_search_runs WHERE status IN ('running', 'queued') ORDER BY id")),
            'market' => self::marketRows($market, $regimes), 'data_age' => $market === [] ? null : $now - max(array_column($market, 'ts')),
        ];
    }

    private static function investor(?BrokerAccount $a, int $now): array
    {
        if (! $a) {
            return ['role' => 'investor', 'has_account' => false, 'now' => $now];
        }
        $t = S::starts($now);
        $real = self::closedReal((int) $a->id);
        $base = self::base((int) $a->id);
        $curve = S::curve($real, $base ?? 0.0);
        $first = $real === [] ? null : min(array_column($real, 'in'));
        $state = (new RiskLimits())->summary(collect([$a]))[$a->id]['state'];
        usort($real, fn ($x, $y) => $y['ts'] <=> $x['ts']);

        // Sin estrategia, SL, TP, R, riesgo, semáforo ni motivo de cierre
        return [
            'role' => 'investor', 'has_account' => true, 'now' => $now,
            'running' => $a->status === 'active' && in_array($state, ['ok', 'full'], true),
            'today' => self::money(S::sum(S::between($real, $t['today']))), 'month' => self::money(S::sum(S::between($real, $t['month']))),
            'all' => self::money(S::sum($real)), 'since' => $first,
            'balance' => $base === null ? null : self::balance((int) $a->id, $base, $real), 'base' => $base,
            'curve' => self::slim($curve), 'btc' => $first ? self::btcSince($first) : [],
            'calendar' => S::calendar($real, $now),
            'months' => array_map(fn ($m) => ['net' => $m['net'], 'pct' => $m['pct']], S::months($real, $base ?? 0.0)),
            'open' => array_map(fn ($p) => self::openRow($p, false), self::openReal((int) $a->id)),
            'last' => array_map(fn ($x) => ['sym' => $x['sym'], 'ts' => $x['ts'], 'net' => $x['net']], array_slice($real, 0, 6)),
        ];
    }

    private static function consultant(int $now): array
    {
        $t = S::starts($now);
        $all = self::closedPaper(0);
        $month = S::between($all, $t['month']);
        usort($all, fn ($x, $y) => $y['ts'] <=> $x['ts']);

        return [
            'role' => 'consultant', 'has_account' => true, 'now' => $now,
            'today' => S::sum(S::between($all, $t['today'])), 'week' => S::sum(S::between($all, $t['week'])), 'month' => S::sum($month),
            'prev' => S::sum(S::between($all, $t['prev'], $t['month'])),
            'curve' => self::slim(S::curve($all, 0.0, 'r')), 'calendar' => S::calendar($all, $now, 'r'),
            'strats' => S::by($month, 'strat', 'r'), 'coins' => S::by($month, 'sym', 'r'), 'sides' => S::by($month, 'side', 'r'),
            'reasons' => S::by($month, 'reason', 'r'),
            'open' => array_map(fn ($p) => array_diff_key(self::openRow($p, true), ['size' => 1, 'risk' => 1]), self::openPaper()),
            'last' => array_slice($all, 0, 6),
        ];
    }

    // ── operaciones ──

    /** Todas las cerradas de la cuenta, en la forma de OverviewStats. */
    private static function closedReal(int $account): array
    {
        return array_map(function ($t) {
            $net = RealPnl::of($t);

            return self::row($t, $net, SizeLight::tradeR($net, $t->original_size ?? $t->size, $t->entry_price, $t->original_sl), (float) $t->commission + (float) $t->funding);
        }, DB::select('SELECT id, symbol, side, strategy, paper_strategy_config_id AS cfg, entry_price, original_sl, original_size, size, pnl, net_pnl, commission,'
            . ' funding, exit_reason, extract(epoch FROM entry_time)::bigint AS entered, extract(epoch FROM exit_time)::bigint AS closed_at'
            . " FROM real_trades WHERE broker_account_id = ? AND status = 'closed' AND exit_time IS NOT NULL ORDER BY exit_time, id", [$account]));
    }

    /** Cerradas de Paper desde $since. El R va con el SL inicial (TradeChart::initialSl); de la copia solo se leen sus dos claves. */
    private static function closedPaper(int $since): array
    {
        return array_map(function ($t) {
            $m = TradeChart::money('paper', $t);

            return self::row($t, (float) $m['net'], SizeLight::tradeR($m['net'], $m['size'], $t->entry_price, TradeChart::initialSl('paper', $t)), $m['commission'] + $m['funding']);
        }, DB::select('SELECT id, symbol, side, strategy, paper_strategy_config_id AS cfg, entry_price, sl, size, pnl, commission, funding, be_activated, trailing_applied,'
            . ' vol_widened, tp1_partial_size, tp1_partial_net, tp1_partial_commission, tp1_partial_funding, exit_reason,'
            . " jsonb_build_object('signal_sl_pct', config_snapshot->'signal_sl_pct', 'sl_pct', config_snapshot->'sl_pct')::text AS config_snapshot,"
            . ' extract(epoch FROM entry_time)::bigint AS entered, extract(epoch FROM exit_time)::bigint AS closed_at'
            . " FROM paper_trades WHERE status = 'closed' AND exit_time >= to_timestamp(?) AT TIME ZONE 'UTC' ORDER BY exit_time, id", [$since]));
    }

    private static function row(object $t, float $net, ?float $r, float $cost): array
    {
        return ['ts' => (int) $t->closed_at, 'in' => (int) $t->entered, 'net' => $net, 'r' => $r, 'cost' => $cost, 'sym' => str_replace('USDT', '', (string) $t->symbol),
                'strat' => self::strategy((string) $t->strategy), 'side' => $t->side === 'short' ? 'Venta' : 'Compra', 'cfg' => (int) $t->cfg,
                'reason' => $t->exit_reason ? TradeChart::reason((string) $t->exit_reason) : 'sin motivo'];
    }

    private static function strategy(string $name): string
    {
        return trim(explode('—', $name)[0]);
    }

    private static function openReal(int $account): array
    {
        return array_map(fn ($t) => self::open($t, 'real'), DB::select('SELECT id, symbol, side, strategy, entry_price, sl, tp, original_sl, original_size, size, tp1_partial_size,'
            . " status, extract(epoch FROM entry_time)::bigint AS entered, config_snapshot->>'risk_base_pct' AS risk_base, config_snapshot->>'risk_per_trade_pct' AS risk_used,"
            . " subscription_id FROM real_trades WHERE broker_account_id = ? AND status IN ('open', 'pending_close') ORDER BY entry_time DESC, id DESC", [$account]));
    }

    private static function openPaper(): array
    {
        return array_map(fn ($t) => self::open($t, 'paper'), DB::select('SELECT id, symbol, side, strategy, entry_price, sl, tp, size, tp1_partial_size, be_activated, trailing_applied, vol_widened,'
            . " jsonb_build_object('signal_sl_pct', config_snapshot->'signal_sl_pct', 'sl_pct', config_snapshot->'sl_pct')::text AS config_snapshot,"
            . " extract(epoch FROM entry_time)::bigint AS entered FROM paper_trades WHERE status = 'open' ORDER BY entry_time DESC, id DESC"));
    }

    private static function open(object $t, string $module): array
    {
        $entry = (float) $t->entry_price;
        $sl0 = $module === 'real' ? (is_numeric($t->original_sl) ? (float) $t->original_sl : null) : TradeChart::initialSl('paper', $t);

        return ['id' => (int) $t->id, 'pair' => (string) $t->symbol, 'sym' => str_replace('USDT', '', (string) $t->symbol), 'dir' => $t->side === 'short' ? -1 : 1,
                'strat' => self::strategy((string) $t->strategy), 'entry' => $entry, 'sl' => (float) $t->sl, 'tp' => (float) $t->tp, 'size' => TradeChart::liveSize($t),
                'r' => $sl0 !== null && abs($entry - $sl0) > 0 ? abs($entry - $sl0) : null, 'in' => (int) $t->entered,
                'risk_base' => $t->risk_base ?? $t->risk_used ?? null, 'sub' => $t->subscription_id ?? null];
    }

    /** Lo que se envía de una posición abierta: al inversionista, sin estrategia, SL, TP ni la distancia en R. */
    private static function openRow(array $p, bool $full): array
    {
        $o = array_intersect_key($p, array_flip(['id', 'pair', 'sym', 'dir', 'entry', 'size', 'in']));

        return $full ? $o + ['strat' => $p['strat'], 'sl' => $p['sl'], 'tp' => $p['tp'], 'r' => $p['r'],
            'risk' => max(0.0, $p['dir'] * ($p['entry'] - $p['sl']) * $p['size'])] : $o;
    }

    // ── cuenta ──

    /** Saldo con que empezó la cuenta en TR2: el que tenía antes de su primera operación. */
    private static function base(int $account): ?float
    {
        $r = DB::selectOne('SELECT balance_before AS b FROM real_trades WHERE broker_account_id = ? AND balance_before > 0 ORDER BY entry_time, id LIMIT 1', [$account]);

        return $r ? (float) $r->b : null;
    }

    /** Último saldo que informó Bybit (al cerrar o al abrir una operación); si no hay, el de las cuentas. */
    private static function balance(int $account, float $base, array $rows): float
    {
        $r = DB::selectOne('SELECT b FROM ((SELECT exit_time AS at, balance_after AS b FROM real_trades WHERE broker_account_id = ? AND status = \'closed\' AND balance_after > 0 AND exit_time IS NOT NULL'
            . ' ORDER BY exit_time DESC, id DESC LIMIT 1) UNION ALL (SELECT entry_time, balance_before FROM real_trades WHERE broker_account_id = ? AND balance_before > 0'
            . ' ORDER BY entry_time DESC, id DESC LIMIT 1)) x ORDER BY at DESC LIMIT 1', [$account, $account]);

        return $r ? (float) $r->b : $base + array_sum(array_column($rows, 'net'));
    }

    private static function money(array $s): array
    {
        return array_intersect_key($s, array_flip(['n', 'wins', 'losses', 'net', 'cost', 'avg_win', 'avg_loss']));
    }

    /** Curva para el navegador: hasta 400 puntos (si hay más, el último de cada día). */
    private static function slim(array $c): array
    {
        if (count($c['points']) > 400) {
            $by = [];
            foreach ($c['points'] as $p) {
                $by[S::day($p[0])] = $p;
            }
            $c['points'] = array_values($by);
        }

        return $c;
    }

    /** Suscripciones de la cuenta con su riesgo vigente y si se están retirando. */
    private static function subscriptions(BrokerAccount $a): array
    {
        return $a->subscriptions()->with('paperStrategyConfig')->get()->map(fn ($s) => ['id' => (int) $s->id, 'symbol' => (string) $s->symbol, 'status' => (string) $s->status,
            'retire' => (bool) $s->retire_on_close, 'pct' => RealRisk::effective($s->risk_override_pct, $s->paperStrategyConfig?->params)['pct']])->all();
    }

    // ── estado y mercado ──

    /** Precio, cambio de 24 h y hora del último dato de cada moneda con configuración activa (y BTC). */
    private static function market(): array
    {
        $out = [];
        foreach (DB::select("SELECT s.symbol, a.close AS px, extract(epoch FROM a.time)::bigint AS ts, b.close AS old FROM"
            . " (SELECT DISTINCT symbol FROM paper_strategy_configs WHERE active UNION SELECT 'BTCUSDT') s"
            . " JOIN LATERAL (SELECT time, close FROM ohlcv_data WHERE broker = 'bybit' AND symbol = s.symbol AND interval = '1' AND time > now() - interval '2 days' ORDER BY time DESC LIMIT 1) a ON true"
            . " LEFT JOIN LATERAL (SELECT close FROM ohlcv_data WHERE broker = 'bybit' AND symbol = s.symbol AND interval = '1' AND time <= a.time - interval '1 day' AND time > a.time - interval '2 days'"
            . ' ORDER BY time DESC LIMIT 1) b ON true ORDER BY s.symbol') as $r) {
            $out[$r->symbol] = ['px' => (float) $r->px, 'ts' => (int) $r->ts, 'chg' => $r->old > 0 ? ((float) $r->px / (float) $r->old - 1) * 100 : null];
        }

        return $out;
    }

    private static function marketRows(array $market, array $regimes): array
    {
        $names = ['TRENDING' => 'Tendencia', 'RANGING' => 'Lateral', 'VOLATILE' => 'Volátil'];
        $rows = [];
        foreach ($market as $pair => $m) {
            $rows[] = ['pair' => $pair, 'sym' => str_replace('USDT', '', $pair), 'chg' => $m['chg'], 'regime' => $names[strtoupper((string) ($regimes[$pair]['regime'] ?? ''))] ?? null];
        }
        usort($rows, fn ($a, $b) => [$b['pair'] === 'BTCUSDT', $b['chg'] ?? -999] <=> [$a['pair'] === 'BTCUSDT', $a['chg'] ?? -999]);

        return $rows;
    }

    /** Tipo de mercado por moneda y si el motor responde. Una falla no se guarda (R-15). @return array{0: array, 1: bool} */
    private static function regimes(): array
    {
        $hit = Cache::get('overview:regimes');
        if (is_array($hit)) {
            return [$hit, true];
        }
        try {
            $r = Http::withHeaders(['X-Internal-API-Key' => config('trading.python_internal_api_key')])->timeout(3)->get(config('trading.python_engine_url') . '/v1/regime/status');
            if ($r->successful()) {
                $data = (array) ($r->json('data') ?? []);
                Cache::put('overview:regimes', $data, 60);

                return [$data, true];
            }
        } catch (\Throwable $e) {
            Log::warning('Vista general: el motor no respondió — ' . mb_substr($e->getMessage(), 0, 200));
        }

        return [[], false];
    }

    /** Cambio de BTC desde $since, un punto por día: [[segundos, %]]. */
    private static function btcSince(int $since): array
    {
        $rows = DB::select("(SELECT extract(epoch FROM time)::bigint AS t, open AS p FROM ohlcv_data WHERE broker = 'bybit' AND symbol = 'BTCUSDT' AND interval = 'D'"
            . " AND time > to_timestamp(?) ORDER BY time) UNION ALL (SELECT extract(epoch FROM time)::bigint, close FROM ohlcv_data WHERE broker = 'bybit' AND symbol = 'BTCUSDT'"
            . " AND interval = '1' AND time > now() - interval '1 day' ORDER BY time DESC LIMIT 1)", [$since]);
        $start = DB::selectOne("SELECT close AS p FROM ohlcv_data WHERE broker = 'bybit' AND symbol = 'BTCUSDT' AND interval = '60' AND time <= to_timestamp(?) AND time > to_timestamp(?) ORDER BY time DESC LIMIT 1", [$since, $since - 172800]);
        if (! $start || (float) $start->p <= 0) {
            return [];
        }
        $out = [[$since, 0.0]];
        foreach ($rows as $r) {
            $out[] = [(int) $r->t, round(((float) $r->p / (float) $start->p - 1) * 100, 2)];
        }
        usort($out, fn ($a, $b) => $a[0] <=> $b[0]);

        return $out;
    }

    /** Lo que pide una decisión o una revisión: [[texto en negrita, texto, tono (l = urgente | w = aviso)]]. */
    private static function attention(array $open, array $subs, ?array $risk, array $market, bool $engineOk, int $now): array
    {
        $out = [];
        if (! $engineOk) {
            $out[] = ['El motor no responde.', 'Si sigue así unos minutos, revisa el servidor.', 'l'];
        }
        $late = array_keys(array_filter($market, fn ($m) => $now - $m['ts'] > self::STALE_DATA_S));
        if ($late !== []) {
            $out[] = ['Datos atrasados:', implode(', ', array_map(fn ($s) => str_replace('USDT', '', $s), array_slice($late, 0, 6))) . (count($late) > 6 ? '…' : '') . '.', 'l'];
        }
        if ($risk && $risk['state'] !== 'ok' && $risk['state'] !== 'full') {
            $out[] = ['La cuenta no abre operaciones nuevas.', (string) ($risk['note'] ?: 'Mira «Límites de riesgo».'), 'l'];
        }
        $byId = array_column($subs, null, 'id');
        foreach ($open as $p) {
            $sub = $byId[(int) $p['sub']] ?? null;
            $exposed = $p['dir'] * ($p['entry'] - $p['sl']) > 0;
            if ($sub && $exposed && is_numeric($p['risk_base']) && (float) $p['risk_base'] > $sub['pct'] * 1.5) {
                $out[] = [$p['sym'], 'abrió con riesgo de ' . RealRisk::fmt((float) $p['risk_base']) . '; hoy esa configuración usa ' . RealRisk::fmt($sub['pct']) . '.', 'w'];
            }
            if ($sub && $sub['retire']) {
                $out[] = [$p['sym'], 'se retira de la cuenta cuando cierre su operación.', ''];
            }
        }

        return $out;
    }
}
