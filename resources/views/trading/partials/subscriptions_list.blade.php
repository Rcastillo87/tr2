@if ($account->subscriptions->isEmpty())
    <p class="text-[11px] italic" style="color:var(--color-text-muted);">No hay configuraciones suscritas en esta cuenta: créale un plan arriba.</p>
@else
    @php
        // Agrupar por backtest_id (o por nombre base si no hay backtest)
        // 24-nov: cada moneda con su estado y el aviso de misma moneda (App\Support\SubscriptionRows)
        // D-72: el inversionista no ve nombres de estrategias: «Config #N · moneda · temporalidad»
        // p161 (D-96): cada grupo con la tarjeta del Historial (trading.partials._config_card); las métricas salen de
        // App\Services\SavedBacktests::cardsByIds (las pasa la pantalla)
        $anon = (bool) auth()->user()?->isInversionista();
        $subName = fn ($s) => $anon
            ? \App\Support\StrategyLabel::anon([(int) $s->paper_strategy_config_id], [(string) $s->symbol], (string) $s->interval)
            : (string) $s->strategy;
        $rows = \App\Support\SubscriptionRows::build($account->subscriptions->map(fn ($s) => [
            'id' => (int) $s->id, 'symbol' => (string) $s->symbol, 'strategy' => $subName($s),
            'status' => (string) $s->status, 'retire_on_close' => (bool) $s->retire_on_close,
        ])->values()->all());
        // p163 (D-98): por moneda (A → Z) y luego prioridad (★ primero), con las monedas suscritas en esta cuenta
        $groupedSubs = $account->subscriptions->groupBy(function($sub) {
            return $sub->paperStrategyConfig?->backtest_id ?? trim(explode(' — ', $sub->strategy)[0]);
        })->sort(fn ($a, $b) => \App\Support\CoinPriorityOrder::compare(
            ['symbols' => $a->pluck('symbol')->all(), 'preferred' => $a->filter(fn ($s) => (bool) $s->paperStrategyConfig?->preferred)->pluck('symbol')->all(), 'id' => (int) $a->min('id')],
            ['symbols' => $b->pluck('symbol')->all(), 'preferred' => $b->filter(fn ($s) => (bool) $s->paperStrategyConfig?->preferred)->pluck('symbol')->all(), 'id' => (int) $b->min('id')]));
        $ivl = \App\Support\StrategyLabel::INTERVAL_LABELS;
        // p162 (D-97): suscripciones con operación viva (mismos estados que bloquean eliminar en el servidor): sin 🗑️ activo.
        // Una sola consulta para toda la cuenta.
        $liveSubs = \App\Models\RealTrade::query()->whereIn('subscription_id', $account->subscriptions->pluck('id'))
            ->whereIn('status', \App\Models\RealTrade::RECONCILE_STATUSES)->distinct()->pluck('subscription_id')
            ->map(fn ($id) => (int) $id)->flip()->all();
        // p178 (D-109): riesgo por operación en Real de cada suscripción (la regla del motor) y cuánto suma si todas abren
        $riskOf = fn ($s) => \App\Support\RealRisk::of($s->risk_override_pct);
        $ifAll = \App\Support\RealRisk::ifAllOpen($account->subscriptions->map(fn ($s) => [
            'symbol' => (string) $s->symbol, 'status' => $s->retire_on_close ? 'retiring' : (string) $s->status, 'pct' => $riskOf($s),
        ]));
        // p194 (D-119): el semáforo multiplica todas las órdenes nuevas de la cuenta
        $light = $risk[$account->id]['light'];
        $ifAllNow = round($ifAll * $light['mult'], 2);
    @endphp
    @if ($account->status !== 'active')
        {{-- p162 (D-97): la cuenta pausada es el interruptor general; cada suscripción conserva su estado --}}
        <div class="acc-note acc-paused-note">⏸️ Cuenta pausada: ninguna suscripción abre operaciones nuevas y las abiertas se siguen gestionando. Al reanudar la cuenta operan las que están «Activa».</div>
    @endif
    {{-- p178 (D-109): riesgo en Real de toda la cuenta --}}
    <div class="acc-risk-bar">
        <span>Si todas abren a la vez: <b class="font-mono">{{ \App\Support\RealRisk::fmt($ifAllNow) }}</b> de la cuenta
            <span class="sb-sub">@if ($light['mult'] != 1.0){{ \App\Support\RealRisk::fmt($ifAll) }} × {{ \App\Support\SizeLight::num($light['mult']) }} del semáforo {{ $light['mult'] > 1 ? '🟢' : '🔴' }} · @endif{{ '' }}{{ $anon ? 'una operación por moneda a la vez' : 'riesgo por operación en Real · una posición por moneda · Paper no cambia' }}</span></span>
    </div>
    @if ($anon)
    <div class="acc-paused-note" style="color:var(--color-text-muted);">Lo que ves de cada una es cómo le fue en el pasado con el riesgo de tu cuenta. <b style="color:var(--color-text-primary); font-weight:500;">No garantiza lo que viene.</b></div>
    @else
    <div class="hb-grid acc-grid hb-head"><span>Configuración</span><span>Retorno</span><span>Métricas</span><span>Tramos</span><span>Monedas en esta cuenta</span></div>
    @endif
    <div class="flex flex-col">
        @foreach($groupedSubs as $groupKey => $subs)
            @php
                $first = $subs->first();
                $r = $cards[(int) ($first->paperStrategyConfig?->backtest_id ?? 0)] ?? null;
                $symbols = $r ? array_values((array) $r['symbols']) : $subs->pluck('symbol')->unique()->values()->toArray();
                $interval = $r ? $r['interval'] : $first->interval;
                $baseName = trim(explode(' — ', $first->strategy)[0]);
                $coins = implode(', ', array_map(fn ($x) => str_replace('USDT', '', $x), $symbols));
                $ids = $subs->pluck('paper_strategy_config_id')->filter()->unique()->values()->all();
                $turns = $subs->filter(fn ($s) => $rows[$s->id]['shares'] !== [])->map(fn ($s) => str_replace('USDT', '', $s->symbol))->unique()->implode(', ');
            @endphp
            @include($anon ? 'trading.partials._investor_card' : 'trading.partials._config_card', [
                'r' => $r,
                // administración
                'title' => $baseName, 'subtitle' => $coins . ' · ' . ($ivl[$interval] ?? $interval) . ($r ? ' · ' . $r['months'] . ' m' : '') . ' · config #' . implode(', #', $ids),
                // inversionista (p219): sin nombre de estrategia (D-72)
                'ids' => $ids, 'interval' => (string) $interval, 'cardRisk' => $riskOf($first), 'now' => \App\Services\SubscriptionLive::sum($live, $subs->pluck('id')->all()),
                'foot' => $turns === '' ? '' : "Se turna con otra de {$turns}: solo una abre a la vez",
                // p163 (D-98): datos de los filtros (el de estrategia solo para el admin, D-72)
                'filter' => ['acc' => $account->id, 'coins' => $subs->pluck('symbol')->unique()->values()->all(), 'iv' => (string) $interval,
                             'labels' => $r['labels'] ?? [], 'sid' => $anon ? null : $baseName, 'sort' => $r['sortv'] ?? []],
                'side' => 'trading.partials._sub_coins',
                'sideData' => ['subs' => $subs, 'rows' => $rows, 'account' => $account, 'subName' => $subName, 'liveSubs' => $liveSubs, 'riskOf' => $riskOf, 'anon' => $anon],
            ])
        @endforeach
    </div>
@endif
