<?php

namespace App\Http\Controllers;

use App\Models\BrokerAccount;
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
