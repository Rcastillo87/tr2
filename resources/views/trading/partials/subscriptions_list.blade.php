@if ($account->subscriptions->isEmpty())
    <p class="text-[11px] italic" style="color:var(--color-text-muted);">No hay configuraciones suscritas en esta cuenta.</p>
@else
    @php
        // Agrupar por backtest_id (o por nombre base si no hay backtest)
        // 24-nov: cada moneda con su estado y el aviso de misma moneda (App\Support\SubscriptionRows)
        // D-72: el inversionista no ve nombres de estrategias: «Config #N · moneda · temporalidad»
        // p161 (D-96): cada grupo con la tarjeta del Historial (trading.partials._config_card); las métricas salen de
        // App\Services\SavedBacktests::cardsByIds (las pasa la pantalla; al refrescar por AJAX se calculan aquí, en una pasada)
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
        $cards = $cards ?? app(\App\Services\SavedBacktests::class)->cardsByIds(
            $account->subscriptions->map(fn ($s) => $s->paperStrategyConfig?->backtest_id)->all());
        $ivl = \App\Support\StrategyLabel::INTERVAL_LABELS;
        // p162 (D-97): suscripciones con operación viva (mismos estados que bloquean eliminar en el servidor): sin 🗑️ activo.
        // Una sola consulta para toda la cuenta.
        $liveSubs = \App\Models\RealTrade::query()->whereIn('subscription_id', $account->subscriptions->pluck('id'))
            ->whereIn('status', \App\Models\RealTrade::RECONCILE_STATUSES)->distinct()->pluck('subscription_id')
            ->map(fn ($id) => (int) $id)->flip()->all();
        // p178 (D-109): riesgo por operación en Real de cada suscripción (la regla del motor) y cuánto suma si todas abren
        $riskOf = fn ($s) => \App\Support\RealRisk::of($s->risk_override_pct);
        $byCoin = \App\Support\RealRisk::byCoin($account->subscriptions->map(fn ($s) => [
            'symbol' => (string) $s->symbol, 'status' => $s->retire_on_close ? 'retiring' : (string) $s->status, 'pct' => $riskOf($s),
        ]));
        $ifAll = round(array_sum($byCoin), 2);
        // p194 (D-119): el semáforo multiplica todas las órdenes nuevas de la cuenta
        $light = $risk[$account->id]['light'] ?? \App\Services\RiskLimits::light($account);
        $ifAllNow = round($ifAll * $light['mult'], 2);
    @endphp
    @if ($account->status !== 'active')
        {{-- p162 (D-97): la cuenta pausada es el interruptor general; cada suscripción conserva su estado --}}
        <div class="acc-note acc-paused-note">⏸️ Cuenta pausada: ninguna suscripción abre operaciones nuevas y las abiertas se siguen gestionando. Al reanudar la cuenta operan las que están «Activa».</div>
    @endif
    {{-- p178 (D-109): riesgo en Real de toda la cuenta --}}
    <div class="acc-risk-bar" data-by-coin="{{ json_encode((object) $byCoin) }}" data-mult="{{ $light['mult'] }}">
        <span>Si todas abren a la vez: <b class="font-mono">{{ \App\Support\RealRisk::fmt($ifAllNow) }}</b> de la cuenta
            <span class="sb-sub">@if ($light['mult'] != 1.0){{ \App\Support\RealRisk::fmt($ifAll) }} × {{ \App\Support\SizeLight::num($light['mult']) }} del semáforo {{ $light['mult'] > 1 ? '🟢' : '🔴' }} · @endif{{ '' }}riesgo por operación en Real · una posición por moneda · Paper no cambia</span></span>
        <form method="POST" action="{{ route('trading.subscriptions.risk-all', $account) }}" class="inline"
              onsubmit="return confirmRiskAll(event, this, @js((string) $account->label), {{ $account->subscriptions->count() }})">
            @csrf @method('PATCH')
            <input type="hidden" name="risk_pct" value="">
            <button type="submit" class="acc-mini">Riesgo de todas…</button>
        </form>
    </div>
    <div class="hb-grid acc-grid hb-head"><span>Configuración</span><span>Retorno</span><span>Métricas</span><span>Tramos</span><span>Monedas en esta cuenta</span></div>
    <div class="flex flex-col">
        @foreach($groupedSubs as $groupKey => $subs)
            @php
                $first = $subs->first();
                $r = $cards[(int) ($first->paperStrategyConfig?->backtest_id ?? 0)] ?? null;
                $symbols = $r ? array_values((array) $r['symbols']) : $subs->pluck('symbol')->unique()->values()->toArray();
                $interval = $r ? $r['interval'] : $first->interval;
                $baseName = trim(explode(' — ', $first->strategy)[0]);
                $coins = implode(', ', array_map(fn ($x) => str_replace('USDT', '', $x), $symbols));
                $title = $anon
                    ? \App\Support\StrategyLabel::anon($subs->pluck('paper_strategy_config_id')->all(), $symbols, (string) $interval)
                    : $baseName;
                $subtitle = $anon
                    ? ($r ? $r['months'] . ' meses de backtest' : '')
                    : $coins . ' · ' . ($ivl[$interval] ?? $interval) . ($r ? ' · ' . $r['months'] . ' m' : '')
                      . ' · config #' . $subs->pluck('paper_strategy_config_id')->filter()->unique()->implode(', #');
            @endphp
            @include('trading.partials._config_card', [
                'r' => $r, 'title' => $title, 'subtitle' => $subtitle, 'anon' => $anon,
                // p163 (D-98): datos de los filtros (el de estrategia solo para el admin, D-72)
                'filter' => ['acc' => $account->id, 'coins' => $subs->pluck('symbol')->unique()->values()->all(), 'iv' => (string) $interval,
                             'labels' => $r['labels'] ?? [], 'sid' => $anon ? null : $baseName, 'sort' => $r['sortv'] ?? []],
                'side' => 'trading.partials._sub_coins',
                'sideData' => ['subs' => $subs, 'rows' => $rows, 'account' => $account, 'subName' => $subName, 'liveSubs' => $liveSubs, 'riskOf' => $riskOf],
            ])
        @endforeach
    </div>
@endif
