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
        $groupedSubs = $account->subscriptions->groupBy(function($sub) {
            return $sub->paperStrategyConfig?->backtest_id ?? trim(explode(' — ', $sub->strategy)[0]);
        });
        $cards = $cards ?? app(\App\Services\SavedBacktests::class)->cardsByIds(
            $account->subscriptions->map(fn ($s) => $s->paperStrategyConfig?->backtest_id)->all());
        $ivl = \App\Support\StrategyLabel::INTERVAL_LABELS;
    @endphp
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
                'side' => 'trading.partials._sub_coins',
                'sideData' => ['subs' => $subs, 'rows' => $rows, 'account' => $account, 'subName' => $subName],
            ])
        @endforeach
    </div>
@endif
