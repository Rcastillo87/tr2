<?php

namespace App\Http\Controllers;

use App\Models\BrokerAccount;
use App\Models\RealStrategySubscription;
use Illuminate\Support\Facades\Gate;

class RealStrategySubscriptionController extends Controller
{
    // Agregar, quitar y cambiar el riesgo: RiskPlanController (p210)

    public function toggle(BrokerAccount $account, RealStrategySubscription $subscription)
    {
        Gate::authorize('viewRealTrading');

        if ($account->user_id !== auth()->id() || $subscription->broker_account_id !== $account->id) {
            abort(403);
        }

        $activating = $subscription->status !== 'active';
        if ($activating && $subscription->retire_on_close) {
            // D-04 (usuario inactivado) y D-63 (estrategia eliminada): se elimina al cerrar su operación abierta
            return back()->withErrors(['subscription' => 'Esta suscripción se eliminará cuando cierre su operación abierta'
                . ' (su usuario fue inactivado, o su configuración salió de Paper o fue eliminada). Después podrás agregarla de nuevo.']);
        }

        // 24-nov: ya no se pausa en silencio otra suscripción de la misma moneda (parecía que el botón no cambiaba
        // nada); el motor abre una sola posición por moneda y cuenta (real_trader: has_open_trade + Bybit).
        $subscription->status = $activating ? 'active' : 'paused';
        $subscription->save();

        $name = $this->label($subscription);

        return back()->with('status', $subscription->status === 'active'
            ? "Estrategia \"{$name}\" activada."
            : "Estrategia \"{$name}\" pausada.");
    }

    /**
     * Eliminar una suscripcion (solo sin operaciones vivas ni sin confirmar: openTrades(), R-04).
     */
    public function destroy(BrokerAccount $account, RealStrategySubscription $subscription)
    {
        Gate::authorize('viewRealTrading');

        if ($account->user_id !== auth()->id() || $subscription->broker_account_id !== $account->id) {
            abort(403);
        }

        if ($subscription->openTrades()->exists()) {
            return back()->withErrors([
                'subscription' => 'No puedes eliminar una suscripción con operaciones abiertas o sin confirmar con el broker. Espera a que se cierren o se concilien.',
            ]);
        }

        $name = $this->label($subscription);
        $subscription->delete();

        return back()->with('status', "Suscripción \"{$name}\" eliminada.");
    }

    /** D-72: el inversionista no ve nombres de estrategias (Config #N · moneda · temporalidad). */
    private function label(RealStrategySubscription $subscription): string
    {
        return auth()->user()?->isInversionista()
            ? \App\Support\StrategyLabel::anon([(int) $subscription->paper_strategy_config_id], [(string) $subscription->symbol], (string) $subscription->interval)
            : (string) $subscription->strategy;
    }
}
