<?php
/**
 * p162 (dueño 19-dic, D-97): la cuenta es el interruptor general y cada suscripción conserva su estado; el 🗑️ no se
 * ofrece con una operación abierta.
 *
 * P1 pausar o reanudar la cuenta no cambia el estado de ninguna suscripción (antes las pausaba todas y no las devolvía)
 * P2 pausada la cuenta no abre nada: el tick envía entries_allowed de la cuenta y el motor bloquea las entradas
 *    (las abiertas se siguen gestionando); así la línea quitada no era necesaria
 * P3 los mensajes dicen lo que pasa (sin «sus suscripciones fueron pausadas»)
 * P4 con operación viva el 🗑️ está deshabilitado y explica por qué; mismos estados que el bloqueo del servidor (R-04),
 *    que se conserva; una sola consulta por cuenta
 * P5 la lista avisa que la cuenta está pausada
 * Uso: php tests/Forensic/account_pause_subs_test.php (desde la raíz)
 */
$root = dirname(__DIR__, 2);
$read = fn (string $p) => (string) @file_get_contents("{$root}/{$p}");
$fails = 0;
$check = function (string $name, bool $ok) use (&$fails) {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $name . "\n";
    if (! $ok) { $fails++; }
};
$method = function (string $src, string $name): string {
    $p = strpos($src, "function {$name}(");
    if ($p === false) { return ''; }
    $b = strpos($src, '{', $p); $d = 0;
    for ($i = $b, $n = strlen($src); $i < $n; $i++) {
        if ($src[$i] === '{') { $d++; } elseif ($src[$i] === '}' && --$d === 0) { return substr($src, $p, $i - $p + 1); }
    }
    return '';
};

$ctl = $read('app/Http/Controllers/BrokerAccountController.php');
$tog = $method($ctl, 'toggleStatus');
$tick = $read('app/Jobs/RealTradingAccountTickJob.php');
$api = $read('python-engine/api/v1/real_trading.py');
$list = $read('resources/views/trading/partials/subscriptions_list.blade.php');
$coins = $read('resources/views/trading/partials/_sub_coins.blade.php');
$sub = $read('app/Http/Controllers/RealStrategySubscriptionController.php');
$model = $read('app/Models/RealStrategySubscription.php');

$check('P1: pausar o reanudar la cuenta no toca las suscripciones', $tog !== '' && ! str_contains($tog, 'subscriptions()')
    && ! preg_match("/update\(\['status'/", $tog) && str_contains($tog, "\$account->status = \$account->status === 'active' ? 'paused' : 'active';"));
$check('P2: cuenta pausada = sin entradas (tick con entries_allowed de la cuenta; el motor lo respeta)',
    str_contains($tick, "\$entriesAllowed = \$account->status === 'active';") && str_contains($tick, "'entries_allowed' => \$entriesAllowed,")
    && str_contains($api, 'entries_allowed = account.entries_allowed') && str_contains($api, 'entries_ok = entries_allowed and not kill')
    && str_contains($api, 'entries_allowed=entries_ok and sub.entries_allowed'));
$check('P3: mensajes de la cuenta sin «sus suscripciones fueron pausadas»', ! str_contains($ctl, 'fueron pausadas')
    && str_contains($tog, 'Cada suscripción conserva su estado.') && str_contains($tog, 'operan sus suscripciones activas.'));
$check('P4: 🗑️ deshabilitado con operación viva (mismos estados que el servidor, una consulta), y el servidor sigue bloqueando',
    str_contains($list, "\\App\\Models\\RealTrade::query()->whereIn('subscription_id', \$account->subscriptions->pluck('id'))")
    && str_contains($list, "->whereIn('status', \\App\\Models\\RealTrade::RECONCILE_STATUSES)")
    && str_contains($model, "->whereIn('status', RealTrade::RECONCILE_STATUSES)")
    && str_contains($list, "'liveSubs' => \$liveSubs")
    && (bool) preg_match('/@if \(isset\(\$liveSubs\[\(int\) \$sub->id\]\)\)\s*\{\{--[^}]*--\}\}\s*<button type="button" disabled/', $coins)
    && str_contains($coins, 'title="Tiene una operación abierta: podrás eliminarla cuando cierre"')
    && strpos($coins, '@else', strpos($coins, 'isset($liveSubs')) < strpos($coins, "route('trading.subscriptions.destroy'")
    && str_contains($method($sub, 'destroy'), 'if ($subscription->openTrades()->exists()) {'));
$check('P5: la lista avisa que la cuenta está pausada', str_contains($list, "@if (\$account->status !== 'active')")
    && str_contains($list, 'Cuenta pausada: ninguna suscripción abre operaciones nuevas'));

echo $fails === 0 ? "TODO OK\n" : "{$fails} FALLOS\n";
exit($fails === 0 ? 0 : 1);
