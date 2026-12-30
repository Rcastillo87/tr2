<?php

namespace App\Http\Controllers;

use App\Models\BrokerAccount;
use App\Services\BlackLight;
use App\Services\RiskLimits;
use App\Services\RiskPlan;
use App\Services\SubscriptionLive;
use App\Support\RealRisk;
use App\Support\SizeLight;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/** p210 (D-137): plan de riesgo de una cuenta de Real: ver (el contenido de la ventana) y guardar. Cada usuario, sus cuentas. */
class RiskPlanController extends Controller
{
    public function show(BrokerAccount $account, RiskPlan $plan)
    {
        $this->own($account);
        $anon = (bool) auth()->user()->isInversionista();   // D-72: sin nombres de estrategias ni configuración
        $risk = app(RiskLimits::class)->summary(collect([$account]))[$account->id];

        $data = $plan->units($account, $anon);

        return view('trading.partials.plan_modal', ['account' => $account, 'anon' => $anon, 'r' => $risk,
            'live' => $anon ? SubscriptionLive::of($data['units']->flatMap(fn ($u) => $u['subs'])->all()) : []] + $data);
    }

    public function save(Request $request, BrokerAccount $account, RiskPlan $plan)
    {
        $this->own($account);
        $rl = config('trading.risk_limits');
        $check = Validator::make($request->all(), [
            'max_monthly_loss_pct'  => ['required', 'numeric', "min:{$rl['monthly_loss_min']}", "max:{$rl['monthly_loss_max']}", 'multiple_of:0.5'],
            'loss_pause_days'       => ['nullable', 'integer', 'min:1', 'max:30'],
            'open_trades_unlimited' => ['nullable', 'boolean'],
            'max_open_trades'       => ['required', 'integer', "min:{$rl['open_trades_min']}", "max:{$rl['open_trades_max']}"],
            'subs'                  => ['present', 'array', 'max:500'],
            'subs.*.id'             => ['required', 'integer', 'distinct'],
            'subs.*.risk'           => ['required', 'numeric', 'min:' . RealRisk::MIN, 'max:' . RealRisk::MAX],
        ] + SizeLight::rules() + BlackLight::rules(), BlackLight::MESSAGES + [
            'max_monthly_loss_pct.*' => "Escribe cuánto aceptas perder: entre {$rl['monthly_loss_min']} y {$rl['monthly_loss_max']} %, de medio en medio punto.",
            'max_open_trades.*'      => "Operaciones abiertas: entre {$rl['open_trades_min']} y {$rl['open_trades_max']}.",
            'loss_pause_days.*'      => 'Días de pausa: entre 1 y 30, o vacío.',
            'min' => 'Revisa «:attribute»: como mínimo :min.', 'max' => 'Revisa «:attribute»: como máximo :max.', 'required' => 'Falta «:attribute».', 'numeric' => 'Revisa «:attribute»: tiene que ser un número.',
            'integer' => 'Revisa «:attribute»: tiene que ser un número entero.',
            'subs.*.risk.*'          => 'El riesgo por operación va entre ' . RealRisk::rangeText() . '.',
        ], SizeLight::FIELD_NAMES + BlackLight::FIELD_NAMES);
        if ($check->fails()) {   // a mano: fuera de /api, Laravel respondería con una redirección (bootstrap/app.php)
            return response()->json(['message' => $check->errors()->first()], 422);
        }
        $v = $check->validated();

        $subs = [];
        foreach ($v['subs'] as $s) {
            $subs[(int) $s['id']] = round((float) $s['risk'], 2);
        }
        $light = SizeLight::fromForm($v);
        $error = $plan->save($account, $subs, [
            'max_monthly_loss_pct'      => (float) $v['max_monthly_loss_pct'],
            'monthly_loss_enabled'      => true,   // el plan siempre tiene tope
            'loss_pause_days'           => $v['loss_pause_days'] ?? null,
            'max_open_trades'           => (int) $v['max_open_trades'],
            'open_trades_limit_enabled' => ! $request->boolean('open_trades_unlimited'),
        ] + $light + BlackLight::fromForm($v));
        if ($error !== null) {
            return response()->json(['message' => $error], 422);
        }
        $looks = SizeLight::settings($account, RiskLimits::paces([(int) $account->id])[(int) $account->id]['monthly'] ?? null)['window'];
        session()->flash('status', "Plan de {$account->label} guardado: tope " . RealRisk::fmt((float) $v['max_monthly_loss_pct']) . ' al mes, ' . count($subs) . ' suscripciones; '
            . SizeLight::savedText($light, $looks) . '; ' . BlackLight::savedText($account) . '. Vale para las operaciones nuevas.');

        return response()->json(['ok' => true]);
    }

    private function own(BrokerAccount $account): void
    {
        Gate::authorize('viewRealTrading');
        abort_if($account->user_id !== auth()->id(), 403);
    }
}
