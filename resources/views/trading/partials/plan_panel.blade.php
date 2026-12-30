{{-- p210 (D-137): «Plan de riesgo» de cada cuenta (App\Services\RiskPlan): cuánto gasta de su tope, cómo va el mes y si abre. --}}
@php
    use App\Support\RealRisk;
@endphp
@if ($accounts->isNotEmpty())
@php
    $stateStyle = ['ok' => ['Opera normal', 'var(--color-profit)'], 'full' => ['Sin entradas nuevas', 'var(--color-neutral)'], 'blocked' => ['Tope alcanzado · sin entradas nuevas', 'var(--color-loss)'],
                   'paused' => ['En pausa', 'var(--color-neutral)'],
                   'waiting_baseline' => ['Esperando saldo base · sin entradas nuevas', 'var(--color-neutral)'],   // C6-02 (D-51)
                   'black' => ['⚫ Semáforo negro · sin entradas nuevas', 'var(--color-neutral)'],   // p209 (D-136)
                   'unresolved' => ['Operación sin confirmar · sin entradas nuevas', 'var(--color-neutral)']];   // C6-02 (D-50)
@endphp
<div class="plan-box">
    <div class="plan-box-h">Plan de riesgo</div>
    @foreach ($accounts as $account)
        @php
            $r = $risk[$account->id];
            $p = $plans[$account->id];
            [$stateLabel, $stateColor] = $stateStyle[$r['state']];
            if ($r['paused_text']) { $stateLabel = 'En pausa hasta ' . $r['paused_text']; }
            [$lIcon, $lText, $lTone] = \App\Support\SizeLight::chip($r['light'], $r['light_cfg']);
            $lColor = ['profit' => 'var(--color-profit)', 'loss' => 'var(--color-loss)', 'neutral' => 'var(--color-text-primary)', 'muted' => 'var(--color-text-muted)'][$lTone];
            // en dinero si se sabe el saldo con que empezó el mes; si no, en % de la cuenta
            $money = fn (float $pct) => $r['base'] ? '$' . number_format($r['base'] * $pct / 100, $r['base'] * $pct / 100 < 10 ? 1 : 0, ',', '.') : RealRisk::fmt($pct);
            $lost = $r['pct'] !== null && $r['pct'] < 0 ? -$r['pct'] : 0;
        @endphp
        <div class="plan-acc">
            <div class="plan-acc-h">
                <b>{{ $account->label }}</b>
                @if ($p['n'] === 0)
                    <span>Sin plan todavía: no abre nada</span>
                @else
                    <span>{{ $p['n'] }} {{ $p['n'] === 1 ? 'suscripción' : 'suscripciones' }} · {{ $p['risk'][0] === $p['risk'][1] ? RealRisk::fmt($p['risk'][0]) : RealRisk::fmt($p['risk'][0]) . ' a ' . RealRisk::fmt($p['risk'][1]) }} por operación</span>
                    <span class="plan-chip" style="color:{{ $lColor }};" title="Semáforo de tamaño ({{ $r['light_cfg']['auto'] ? 'automático' : 'manual' }}): sube o baja el riesgo de las órdenes nuevas">{{ $lIcon }} {{ $lText }}</span>
                    <span style="color:{{ $stateColor }};">● {{ $stateLabel }}</span>
                @endif
                <button type="button" class="{{ $p['n'] === 0 ? 'plan-go' : 'plan-edit' }}" onclick="RiskPlan.open({{ $account->id }}, 1)">{{ $p['n'] === 0 ? 'Crear plan' : 'Editar plan' }}</button>
            </div>
            @if ($p['n'] > 0)
                <div class="plan-two">
                    <div>
                        <div class="plan-line"><span>En un mes malo podrías perder <b class="font-mono big">{{ $money($p['used']) }}</b>@if ($r['loss_on']) de <b class="font-mono">{{ $money($p['cap']) }}</b>@endif</span>
                            @if ($r['loss_on'])
                                <b style="color:{{ $p['used'] > $p['cap'] + 0.005 ? 'var(--color-loss)' : 'var(--color-profit)' }};">{{ $p['used'] > $p['cap'] + 0.005 ? 'Te pasas por ' . $money($p['used'] - $p['cap']) : 'Te quedan ' . $money($p['cap'] - $p['used']) }}</b>
                            @else
                                <b style="color:var(--color-neutral);">Sin tope</b>
                            @endif
                        </div>
                        @php $scale = max($p['used'], $r['loss_on'] ? $p['cap'] : 0, 0.01); $i = 0; @endphp
                        <div class="plan-bar" role="img" aria-label="Gasta {{ RealRisk::fmt($p['used']) }} de {{ RealRisk::fmt($p['cap']) }}">@foreach ($p['parts'] as $v)<i class="c{{ $i++ % 7 }}" style="width:{{ round($v / $scale * 100, 2) }}%"></i>@endforeach</div>
                        @php $i = 0; @endphp
                        <div class="plan-leg">@foreach ($p['parts'] as $coin => $v)<span><i class="c{{ $i++ % 7 }}"></i>{{ $coin }} <b class="font-mono">{{ $money($v) }}</b></span>@endforeach</div>
                    </div>
                    <div>
                        <div class="plan-line"><span>{{ $r['label'] === 'Mes' ? 'Este mes va' : $r['label'] . ' va' }} <b class="font-mono big" style="color:{{ $r['pct'] > 0 ? 'var(--color-profit)' : ($lost > 0 ? 'var(--color-loss)' : 'var(--color-text-primary)') }};">{{ $r['pct'] === null ? '—' : ($lost > 0 ? '−' . $money($lost) : '+' . $money($r['pct'])) }}</b> <span style="color:var(--color-text-muted);">{{ $r['base'] ? $r['pct_text'] : '' }}</span></span></div>
                        @if ($r['loss_on'])
                            <div class="plan-bar"><i style="width:{{ round($r['loss_use'], 1) }}%; background:{{ $r['loss_use'] >= 80 ? 'var(--color-loss)' : 'var(--color-neutral)' }}"></i></div>
                        @endif
                        <div class="plan-leg">
                            @if ($r['loss_on'] && $r['pct'] !== null)<span>{{ $r['loss_use'] >= 100 ? 'Llegó al tope' : 'Faltan ' . $money($p['cap'] - $lost) . ' para que deje de abrir' }}</span>@endif
                            <span>Abiertas {{ $r['open'] }}{{ $r['open_on'] ? ' de ' . $r['max_open'] : '' }}</span>
                        </div>
                    </div>
                </div>
                {{-- p218: al inversionista, el mismo aviso en palabras de Trading (p214); la nota técnica, a administración --}}
                @php $note = $anon ? (\App\Support\NoEntryNotice::text($account->status === 'active', $p['n'], $r, $nextMonth)[1] ?? '') : $r['note']; @endphp
                @if ($note !== '')<div class="plan-note">{{ $note }}</div>@endif
            @endif
        </div>
    @endforeach
</div>
@endif
