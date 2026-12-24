<?php

namespace App\Http\Controllers;

use App\Models\BrokerAccount;
use App\Support\SizeLight;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;

class BrokerAccountController extends Controller
{
    public function store(Request $request)
    {
        Gate::authorize('viewRealTrading');

        $user = auth()->user();

        $allowedTypes = $user->canCreateDemoAccounts() ? ['real', 'demo'] : ['real'];

        $validated = $request->validate([
            'broker'       => ['required', Rule::in(['bybit'])],
            'account_type' => ['required', Rule::in($allowedTypes)],
            'api_key'      => ['required', 'string', 'min:10'],
            'api_secret'   => ['required', 'string', 'min:10'],
        ]);

        // Verificar unicidad broker + tipo con mensaje claro
        $exists = BrokerAccount::where('user_id', $user->id)
            ->where('broker', $validated['broker'])
            ->where('account_type', $validated['account_type'])
            ->exists();

        if ($exists) {
            return back()->withErrors([
                'account_type' => 'Ya tienes una cuenta ' . ucfirst($validated['account_type']) . ' de ' . ucfirst($validated['broker']) . '. Solo se permite una por tipo.',
            ]);
        }

        // Validar credenciales con el motor Python antes de guardar
        try {
            $response = Http::withHeaders([
                'X-Internal-API-Key' => config('trading.python_internal_api_key'),
            ])->timeout(15)->post(
                config('trading.python_engine_url') . '/v1/broker/validate-credentials',
                [
                    'broker'            => $validated['broker'],
                    'account_type'      => $validated['account_type'],
                    'api_key'           => $validated['api_key'],
                    'api_secret'        => $validated['api_secret'],
                ]
            );

            if (!$response->successful()) {
                return back()->withErrors(['api_key' => 'No se pudo conectar al motor para validar las credenciales. Intenta de nuevo.']);
            }

            $result = $response->json();

            if (!($result['valid'] ?? false)) {
                return back()->withErrors([
                    'api_key' => $result['message'] ?? 'Credenciales inválidas.',
                ]);
            }

        } catch (\Throwable $e) {
            return back()->withErrors(['api_key' => 'Error validando credenciales: ' . $e->getMessage()]);
        }

        // Label autogenerado: "Bybit Real" o "Bybit Demo"
        $label = ucfirst($validated['broker']) . ' ' . ucfirst($validated['account_type']);

        $user->brokerAccounts()->create([
            'broker'            => $validated['broker'],
            'account_type'      => $validated['account_type'],
            'label'             => $label,
            'api_key'           => $validated['api_key'],
            'api_secret'        => $validated['api_secret'],
            'status'            => 'active',
            'max_monthly_loss_pct' => config('trading.risk_limits.max_monthly_loss_pct'),
            'max_open_trades'      => config('trading.risk_limits.max_open_trades'),
        ]);

        return redirect()->route('trading.accounts')
            ->with('status', "Cuenta {$label} agregada correctamente.");
    }

    public function toggleStatus(BrokerAccount $account)
    {
        Gate::authorize('viewRealTrading');

        if ($account->user_id !== auth()->id()) {
            abort(403);
        }

        $account->status = $account->status === 'active' ? 'paused' : 'active';
        $account->save();

        if ($account->status === 'active') {
            // cierra el aviso del circuit breaker si la cuenta había sido pausada automáticamente
            app(\App\Services\BrokerEvents::class)->accountReactivated($account->user_id, $account->id, $account->label);
        }

        // p162 (D-97): la cuenta es el interruptor general y no toca el estado de cada suscripción. Pausada, el tick no
        // abre nada (entries_allowed de la cuenta, igual que el circuit breaker) y las posiciones abiertas se siguen
        // gestionando; reanudada, operan solo las suscripciones que estaban activas.
        return back()->with('status', $account->status === 'active'
            ? "Cuenta {$account->label} activada: operan sus suscripciones activas."
            : "Cuenta {$account->label} pausada: no abre operaciones nuevas y las abiertas se siguen gestionando hasta cerrarse. Cada suscripción conserva su estado.");
    }

    /** Límites de riesgo de la cuenta: solo el usuario que la conectó. */
    public function updateLimits(Request $request, BrokerAccount $account)
    {
        Gate::authorize('viewRealTrading');

        if ($account->user_id !== auth()->id()) {
            abort(403);
        }

        $rl = config('trading.risk_limits');
        $validated = $request->validate([
            'max_monthly_loss_pct'  => ['required', 'numeric', "min:{$rl['monthly_loss_min']}", "max:{$rl['monthly_loss_max']}", 'multiple_of:0.5'],
            'max_open_trades'       => ['required', 'integer', "min:{$rl['open_trades_min']}", "max:{$rl['open_trades_max']}"],
            // D-66: «sin límite» en cada uno (el número se conserva) y pausa de 1–30 días al llegar a la pérdida máxima
            'monthly_loss_unlimited' => ['nullable', 'boolean'],
            'open_trades_unlimited'  => ['nullable', 'boolean'],
            'loss_pause_days'        => ['nullable', 'integer', 'min:1', 'max:30'],
            // p186 (D-115): semáforo de tamaño (los mismos rangos de la base y del motor: SizeLight::LIMITS)
            'size_light_enabled'     => ['nullable', 'boolean'],
            'size_light_auto'        => ['required', 'boolean'],   // p196 (D-121): automático o el número a mano
            'size_light_window'      => ['required', 'integer', 'min:' . SizeLight::LIMITS['window'][0], 'max:' . SizeLight::LIMITS['window'][1]],
            'size_light_up_r'        => ['required', 'numeric', 'min:' . SizeLight::LIMITS['up_r'][0], 'max:' . SizeLight::LIMITS['up_r'][1]],
            'size_light_up_mult'     => ['required', 'numeric', 'min:' . SizeLight::LIMITS['up_mult'][0], 'max:' . SizeLight::LIMITS['up_mult'][1]],
            'size_light_down_mult'   => ['required', 'numeric', 'min:' . SizeLight::LIMITS['down_mult'][0], 'max:' . SizeLight::LIMITS['down_mult'][1]],
        ], [], [
            'max_monthly_loss_pct' => 'pérdida máxima del mes',
            'max_open_trades'      => 'trades abiertos máximos',
            'loss_pause_days'      => 'días de pausa',
            'size_light_window'    => 'operaciones que mira el semáforo',
            'size_light_up_r'      => 'suma para subir',
            'size_light_up_mult'   => 'multiplicador cuando van bien',
            'size_light_down_mult' => 'multiplicador cuando van en negativo',
        ]);

        $lossOn = ! $request->boolean('monthly_loss_unlimited');
        $openOn = ! $request->boolean('open_trades_unlimited');
        $days = $validated['loss_pause_days'] ?? null;
        $account->update([
            'max_monthly_loss_pct'      => $validated['max_monthly_loss_pct'],
            'max_open_trades'           => $validated['max_open_trades'],
            'monthly_loss_enabled'      => $lossOn,
            'open_trades_limit_enabled' => $openOn,
            'loss_pause_days'           => $days,
            'size_light_enabled'        => $request->boolean('size_light_enabled'),   // p186 (D-115)
            'size_light_auto'           => $request->boolean('size_light_auto'),
            'size_light_window'         => (int) $validated['size_light_window'],
            'size_light_up_r'           => round((float) $validated['size_light_up_r'], 2),
            'size_light_up_mult'        => round((float) $validated['size_light_up_mult'], 2),
            'size_light_down_mult'      => round((float) $validated['size_light_down_mult'], 2),
        ]);

        $loss = $lossOn ? 'pérdida del mes −' . ($validated['max_monthly_loss_pct'] + 0) . ' %'
            . ($days ? ", pausa de {$days} día(s) al llegar" : ', hasta fin de mes al llegar') : 'pérdida sin límite';
        $open = $openOn ? "{$validated['max_open_trades']} trades abiertos como máximo" : 'trades abiertos sin límite';

        $looks = SizeLight::settings($account, \App\Services\RiskLimits::paces([(int) $account->id])[(int) $account->id]['monthly'] ?? null)['window'];
        $light = $request->boolean('size_light_enabled')
            ? 'semáforo encendido (' . ($request->boolean('size_light_auto') ? 'automático, ' : '') . "últimas {$looks}: ≥ +" . SizeLight::num((float) $validated['size_light_up_r'])
              . ' → ×' . SizeLight::num((float) $validated['size_light_up_mult']) . ', en negativo → ×' . SizeLight::num((float) $validated['size_light_down_mult']) . ')'
            : 'semáforo apagado (riesgo normal)';

        return back()->with('status', "Límites de {$account->label}: {$loss}; {$open}; {$light}. Valen desde la próxima orden.");
    }

    public function destroy(BrokerAccount $account)
    {
        Gate::authorize('viewRealTrading');

        if ($account->user_id !== auth()->id()) {
            abort(403);
        }

        if ($account->subscriptions()->exists()) {
            return back()->withErrors([
                'account' => 'No puedes eliminar una cuenta con suscripciones. Elimínalas primero.',
            ]);
        }

        // R-04: sin suscripciones puede quedar una operación viva o sin confirmar (se borró la suscripción antes)
        if ($account->hasLiveTrades()) {
            return back()->withErrors([
                'account' => 'No puedes eliminar una cuenta con operaciones abiertas o sin confirmar con el broker. Espera a que se cierren o se concilien.',
            ]);
        }

        $label = $account->label;
        $account->delete();

        return redirect()->route('trading.accounts')
            ->with('status', "Cuenta {$label} eliminada.");
    }
}
