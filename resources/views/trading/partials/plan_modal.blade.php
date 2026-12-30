{{-- p210 (D-137): contenido de la ventana del plan (RiskPlanController::show). Lo mueve public/js/risk-plan.js; el servidor vuelve a validar. --}}
@php
    use App\Services\RiskPlan;
    use App\Support\RealRisk;
    use App\Support\SizeLight;
    $rl = config('trading.risk_limits');
    $editing = $units->contains('on', true);
    $planRisk = (float) ($units->max('risk') ?? RealRisk::DEFAULT);   // p218: riesgo con que se cuenta el pasado de las no elegidas
    $cap = $editing || $r['loss_on'] === false ? $r['max_loss'] : (float) RiskPlan::PRESETS['Medio'];
    $inputStyle = 'padding:5px 8px; border-radius:6px; border:1px solid var(--color-border-strong); background:var(--color-surface-raised); color:var(--color-text-primary); font-size:12px;';
    $data = [
        'editing' => $editing, 'label' => $account->label, 'base' => $r['base'], 'cap' => $cap, 'wasCap' => $r['loss_on'] ? $r['max_loss'] : null,
        'min' => RealRisk::MIN, 'max' => RealRisk::MAX, 'def' => RealRisk::DEFAULT, 'capMin' => $rl['monthly_loss_min'], 'capMax' => $rl['monthly_loss_max'], 'few' => RiskPlan::FEW,
        'openTrades' => $r['open'], 'light' => ['share' => SizeLight::ONE_PER_COIN, 'days' => SizeLight::AUTO_DAYS, 'range' => SizeLight::AUTO_RANGE],
        'units' => $units->map(fn ($u) => ['id' => $u['id'], 'ids' => $u['ids'], 'cost' => $u['cost'], 'monthly' => $u['monthly'], 'on' => $u['on'], 'risk' => $u['risk'], 'live' => $u['live'], 'leaving' => $u['leaving'],
            'coin' => implode(', ', array_map(fn ($s) => str_replace('USDT', '', $s), $u['symbols']))])->values(),
    ];
@endphp
<form id="planForm" method="POST" action="{{ route('trading.accounts.plan.save', $account) }}" data-plan="{{ json_encode($data) }}" novalidate>
    @csrf
    <nav class="plan-steps" aria-label="Pasos del plan">
        @foreach (['Cuánto acepto perder', 'Suscripciones y riesgo', 'Semáforo y negro', 'Resumen'] as $i => $s)
            <button type="button" data-step="{{ $i + 1 }}"><b>{{ $i + 1 }}</b><span>{{ $s }}</span></button>
        @endforeach
    </nav>
    <p class="plan-err" role="alert" hidden></p>

    <section data-panel="1">
        <h4>¿Cuánto aceptas perder en un mes malo?</h4>
        <p class="plan-sub">Todo lo demás se calcula a partir de este número.@if ($editing) Puedes tocar cualquier paso: no hace falta ir en orden.@endif</p>
        <div class="plan-caps">
            @foreach (RiskPlan::PRESETS as $name => $pct)
                <button type="button" data-cap="{{ $pct }}">{{ $name }}<br><b class="font-mono">{{ $pct }} %</b> <span data-money="{{ $pct }}"></span></button>
            @endforeach
            <label>Otro<br><input type="number" name="max_monthly_loss_pct" value="{{ $cap + 0 }}" min="{{ $rl['monthly_loss_min'] }}" max="{{ $rl['monthly_loss_max'] }}" step="0.5" class="font-mono" style="width:80px; {{ $inputStyle }}"> % <span data-cap-money></span></label>
        </div>
        <div data-bar></div>
        <div class="plan-card" data-cap-text></div>
        <details class="plan-more"><summary>Más opciones</summary>
            <label>Días de pausa al llegar al tope (1–30) <input type="number" name="loss_pause_days" value="{{ $r['pause_days'] }}" min="1" max="30" step="1" placeholder="hasta fin de mes" class="font-mono" style="width:150px; {{ $inputStyle }}"></label>
            <label>Operaciones abiertas a la vez ({{ $rl['open_trades_min'] }}–{{ $rl['open_trades_max'] }}) <input type="number" name="max_open_trades" value="{{ $r['max_open'] }}" min="{{ $rl['open_trades_min'] }}" max="{{ $rl['open_trades_max'] }}" step="1" class="font-mono" style="width:80px; {{ $inputStyle }}"></label>
            <label><input type="checkbox" name="open_trades_unlimited" value="1" @checked(! $r['open_enabled'])> Sin límite de abiertas</label>
        </details>
    </section>

    <section data-panel="2" hidden>
        <div class="plan-card plan-sticky">
            <div class="plan-risk"><label for="planBase">Riesgo por operación</label>
                <span><input type="text" inputmode="decimal" id="planBase" class="font-mono" style="width:74px; {{ $inputStyle }}"> % de la cuenta</span>
                <input type="range" id="planSlide" min="{{ RealRisk::MIN * 100 }}" max="{{ RealRisk::MAX * 100 }}" step="1" aria-label="Riesgo por operación">
                <button type="button" class="acc-mini plan-edit" data-act="fit" title="El riesgo más alto que cabe en tu tope con las que elegiste">✨ Calcular por mí</button></div>
            <div data-bar></div>
        </div>
        <div class="plan-tabs" role="tablist">
            @foreach (['all' => 'Todas', 'on' => 'Elegidas', 'fit' => 'Las que caben'] as $k => $t)<button type="button" data-tab="{{ $k }}">{{ $t }} (<span>0</span>)</button>@endforeach
        </div>
        <div class="acc-flt" data-kind="avail" data-scope="planList"></div>
        @if ($anon)
        <p class="plan-sub">Lo que ves de cada una es cómo le fue en el pasado, con el riesgo que tiene en este plan. No garantiza lo que viene.</p>
        @else
        <div class="hb-grid acc-grid hb-head"><span>Configuración</span><span>Retorno</span><span>Métricas</span><span>Tramos</span><span>En este plan</span></div>
        @endif
        <div id="planList">
            @foreach ($units as $u)
                @php $c = $cards[$u['backtest_id']] ?? null; @endphp
                @include($anon ? 'trading.partials._investor_card' : 'trading.partials._config_card', [
                    'r' => $c, 'title' => $u['name'], 'rowId' => 'plan-u' . $u['id'],
                    'ids' => $u['ids'], 'interval' => $u['interval'], 'cardRisk' => $u['risk'] ?? $planRisk, 'planCoins' => $u['symbols'], 'foot' => '',
                    'now' => $u['subs'] === [] ? null : \App\Services\SubscriptionLive::sum($live, $u['subs']),
                    'filter' => ['coins' => $u['symbols'], 'iv' => $u['interval'], 'labels' => $c['labels'] ?? [], 'sid' => $anon ? null : $u['name'], 'sort' => $c['sortv'] ?? []],
                    'subtitle' => implode(', ', array_map(fn ($x) => str_replace('USDT', '', $x), $u['symbols'])) . ' · ' . (\App\Support\StrategyLabel::INTERVAL_LABELS[$u['interval']] ?? $u['interval'])
                        . ($u['months'] ? ' · ' . $u['months'] . ' m' : '') . ' · config #' . implode(', #', $u['ids']),
                    'side' => 'trading.partials._plan_side', 'sideData' => ['u' => $u],
                ])
            @endforeach
        </div>
    </section>

    <section data-panel="3" hidden>
        <p class="plan-sub">El semáforo viene encendido con sus valores puestos. El negro es opcional.</p>
        @include('partials._size_light_fields', ['lc' => $r['light_cfg'], 'who' => 'la cuenta', 'inputStyle' => $inputStyle,
            'autoText' => SizeLight::autoText($r['light_pace'] ?? null), 'window' => $account->size_light_window ?? SizeLight::DEFAULTS['window']])
        <div style="height:10px;"></div>
        @include('partials._black_light_fields', ['black' => $r['black'], 'anon' => $anon])
    </section>

    <section data-panel="4" hidden>
        <div class="plan-card" data-bar></div>
        <div data-summary></div>
    </section>

    <div class="plan-foot"><span data-foot></span>
        <button type="button" class="plan-back" data-act="back">← Atrás</button>
        <button type="button" class="plan-go" data-act="next">Siguiente →</button></div>
</form>
