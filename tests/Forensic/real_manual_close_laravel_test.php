<?php
/**
 * p160 (D-95): cierre manual de una operación Real desde /trading (Laravel).
 * S estado del cierre (ManualCloseStatus, puro): cerrada · rechazada (sigue abierta) · sin confirmar · en curso; solo
 *   cuenta lo que pasó DESPUÉS del último pedido de cierre manual
 * C controlador: solo operaciones de cuentas propias, solo 'open', espera HTTP mayor que la espera del turno del motor,
 *   el motor decide el resto (202 / 404 / 409); el estado se consulta con el mismo control de dueño
 * R rutas dentro del grupo que exige viewRealTrading (admin e inversionista, D-46)
 * V pantalla: columna «Acción», botón solo en 'open', confirmación con «Cancelar» por defecto, sin nombre de estrategia
 *   para el inversionista (D-71), consulta del estado hasta 90 s y aviso de «sin confirmar»
 * Uso: php tests/Forensic/real_manual_close_laravel_test.php (desde la raíz)
 */
declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once "{$root}/app/Support/RealPnl.php";
require_once "{$root}/app/Support/ManualCloseStatus.php";
use App\Support\ManualCloseStatus as M;

$read = fn (string $p) => (string) @file_get_contents("{$root}/{$p}");
$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
$req = ['action' => 'manual_close_requested', 'data' => ['user_id' => 3]];
$t = fn (string $status, array $log, array $more = []) => $more + ['status' => $status, 'audit_log' => $log, 'exit_price' => null,
    'net_pnl' => null, 'pnl' => null, 'exit_reason' => null];

// ── S ──
$c = M::of($t('closed', [$req, ['action' => 'closed', 'data' => []]], ['exit_price' => '22.87', 'net_pnl' => '4.12', 'pnl' => '4.5', 'exit_reason' => 'manual_close']));
$check('S1 cerrada: precio de salida, neto (no bruto) y motivo', $c === ['state' => 'closed', 'exit_price' => 22.87, 'net_pnl' => 4.12, 'exit_reason' => 'manual_close'], $c);
$r = M::of($t('open', [$req, ['action' => 'close_rejected', 'data' => ['reason' => 'insufficient balance (110007)']]]));
$check('S2 Bybit rechazó y sigue abierta: «rechazada» con el motivo de Bybit', $r === ['state' => 'rejected', 'message' => 'insufficient balance (110007)'], $r);
$check('S3 orden no ejecutada con la posición viva: «rechazada»',
    M::of($t('open', [$req, ['action' => 'close_not_filled', 'data' => ['live_size' => 10]]]))['state'] === 'rejected');
$check('S4 un rechazo ANTERIOR al pedido no cuenta: «en curso»',
    M::of($t('open', [['action' => 'close_rejected', 'data' => ['reason' => 'viejo']], $req]))['state'] === 'closing');
$e = M::of($t('open', [$req, ['action' => 'manual_close_result', 'data' => ['closed' => false, 'error' => 'RuntimeError: x']]]));
$check('S5 falla inesperada del motor con la operación abierta: «rechazada» con el error', $e === ['state' => 'rejected', 'message' => 'RuntimeError: x'], $e);
$check('S6 Bybit no confirmó: pending_close con resultado → «sin confirmar»; sin resultado todavía → «en curso»',
    M::of($t('pending_close', [$req, ['action' => 'close_unconfirmed', 'data' => []], ['action' => 'manual_close_result', 'data' => ['closed' => false]]]))['state'] === 'unconfirmed'
    && M::of($t('pending_close', [$req]))['state'] === 'closing' && M::of($t('open', [$req]))['state'] === 'closing');
$check('S7 sin audit_log ni pedido: no se inventa nada', M::of($t('open', []))['state'] === 'closing' && M::of(['status' => 'orphaned'])['state'] === 'other');

// ── C ──
$ctl = $read('app/Http/Controllers/TradingController.php');
$py = $read('python-engine/api/v1/real_trading.py');
preg_match('/MANUAL_CLOSE_LOCK_WAIT = ([0-9.]+)/', $py, $m);
$check('C1 solo cuentas propias (cerrar y consultar)', substr_count($ctl, "BrokerAccount::where('id', \$trade->broker_account_id)->where('user_id', \$request->user()->id)") === 2);
$check('C2 solo operaciones abiertas; el motor vuelve a verificarlo con el turno tomado', str_contains($ctl, "if (\$trade->status !== 'open') {")
    && str_contains($py, "if trade.get('status') != 'open':"));
$check('C3 espera HTTP (20 s) mayor que la espera del turno en el motor', str_contains($ctl, '->timeout(20)->post(config(\'trading.python_engine_url\') . \'/v1/real/close-trade\'')
    && isset($m[1]) && (float) $m[1] < 20, $m[1] ?? null);
$check('C4 manda la cuenta, la operación y el usuario; 202 = en curso; 404/409 con el mensaje del motor; el resto 502',
    str_contains($ctl, "'trade_id' => \$trade->id,") && str_contains($ctl, "'user_id'  => \$request->user()->id,")
    && str_contains($ctl, "if (\$res->status() === 202) {") && str_contains($ctl, "in_array(\$res->status(), [404, 409], true) ? \$res->status() : 502"));
$check('C5 el cuerpo de un error del motor va al log sin claves (SafeLogBody)', str_contains($ctl, "'body' => SafeLogBody::of(\$res->body())"));
$check('C6 el estado se arma con ManualCloseStatus y el neto con RealPnl (D-60)', str_contains($ctl, 'ManualCloseStatus::of($trade->only(')
    && str_contains($read('app/Support/ManualCloseStatus.php'), "'net_pnl' => RealPnl::of(\$trade)"));

// ── R ──
$web = $read('routes/web.php');
$g = strpos($web, "Route::middleware('can:viewRealTrading')->prefix('trading')");
$end = strpos($web, '});', (int) $g);
$grp = $g === false ? '' : substr($web, $g, $end - $g);
$check('R1 rutas de cerrar y consultar dentro del grupo de Trading (viewRealTrading)', str_contains($grp, "Route::post('/trades/{trade}/close',")
    && str_contains($grp, "Route::get('/trades/{trade}/close-status',"));

// ── V ──
$v = $read('resources/views/trading/index.blade.php');
$check('V1 columna «Acción» y botón solo en operaciones open', str_contains($v, '<th class="py-2 px-3 text-right font-normal">Acción</th>')
    && str_contains($v, "@if (\$trade->status === 'open')") && str_contains($v, 'data-close-trade="{{ $trade->id }}"'));
$check('V2 confirmación con «Cancelar» por defecto y aviso de cierre total', str_contains($v, 'focusCancel: true') && str_contains($v, 'Se cierra <b>toda</b> la posición'));
$check('V3 el inversionista no ve el nombre de la estrategia (D-71)', str_contains($v, "@unless (\$hideStrategy ?? false) data-strategy="));
$check('V4 consulta el estado hasta 90 s; cerrada / rechazada / sin confirmar', str_contains($v, 'Date.now() - t0 < 90000')
    && str_contains($v, "st.state === 'closed'") && str_contains($v, "st.state === 'rejected'") && str_contains($v, 'Cierre enviado, sin confirmar'));
$check('V5 sin doble envío desde la pantalla (botón deshabilitado al confirmar)', str_contains($v, 'btn.disabled = true;')
    && str_contains($v, "if (b && !b.disabled) closeTradeFlow(b);"));
$check('V6 los datos que vienen de la página se escapan', str_contains($v, 'escHtml(d.symbol)') && str_contains($v, 'escHtml(st.message)'));

echo $fails === 0 ? "\nRESULTADO: TODO OK\n" : "\nRESULTADO: {$fails} FALLO(S)\n";
exit($fails ? 1 : 0);
