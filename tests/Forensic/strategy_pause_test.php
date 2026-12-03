<?php
/**
 * p134: pausar / activar una estrategia desde la lista de Estrategias (dueño, 02-dic). PHP puro, sin Laravel.
 * P regla: con configs activas en Paper no se pausa (Strategy::hasActivePaper, antes de cambiar nada); activar siempre.
 * S búsqueda: una estrategia pausada no se puede buscar sola (ParamSearchService::start, antes de crear la búsqueda);
 *   «Buscar en todas» y Backtesting ya la saltaban (solo activas).
 * V pantalla: la etiqueta de estado es el interruptor (PATCH strategies.toggle, confirmación con SweetAlert como
 *   «Eliminar», p135); con Paper activa, candado sin formulario que explica por qué (SweetAlert); el botón Buscar de una
 *   pausada queda apagado y el script de los chips no lo reactiva.
 * Uso: cd <raíz del proyecto> && php tests/Forensic/strategy_pause_test.php
 */
declare(strict_types=1);

$root = getcwd();
$fails = 0;
$check = function (string $name, bool $ok, $d = '') use (&$fails): void {
    $fails += $ok ? 0 : 1;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
};
$read = fn (string $p) => (string) file_get_contents("{$root}/{$p}");

$ctl = $read('app/Http/Controllers/StrategyController.php');
preg_match('/public function toggle\(Strategy \$strategy\)\s*\{(.*?)\n    \}\n/s', $ctl, $m);
$t = $m[1] ?? '';
$p = fn (string $needle) => strpos($t, $needle);
$check('P0: existe StrategyController::toggle', $t !== '');
$check('P1: solo administrador (Gate manageUsers) y antes que todo', $t !== '' && $p("Gate::authorize('manageUsers')") === strpos(ltrim($t), "Gate::authorize('manageUsers')") + (strlen($t) - strlen(ltrim($t))));
$check('P2: con Paper activa no pausa: comprueba activa + hasActivePaper ANTES de cambiar y guardar',
    $p('if ($strategy->active && $strategy->hasActivePaper())') !== false
    && $p('if ($strategy->active && $strategy->hasActivePaper())') < $p('$strategy->active = !$strategy->active')
    && $p('if ($strategy->active && $strategy->hasActivePaper())') < $p('$strategy->save()'));
$guard = substr($t, (int) $p('if ($strategy->active && $strategy->hasActivePaper())'), 260);
$check('P3: el rechazo vuelve con error y explica qué hacer (sin guardar)', str_contains($guard, "return back()->with('error'")
    && str_contains($guard, 'tiene configuraciones activas en Paper. Desactívalas primero.') && ! str_contains($guard, 'save()'));
$check('P4: activar no se bloquea (la condición exige estar activa)', ! str_contains($t, 'if ($strategy->hasActivePaper())')
    && ! str_contains($t, '! $strategy->active && $strategy->hasActivePaper()'));
$check('P5: mensaje al pausar dice qué cambia', str_contains($t, "'pausada: no entra en las búsquedas ni en Backtesting'"));
$model = $read('app/Models/Strategy.php');
$check('P6: hasActivePaper cuenta configs activas por backtest de la estrategia y de legado por etiqueta',
    str_contains($model, "PaperStrategyConfig::where('active', true)") && str_contains($model, "\$b->where('strategy_id', \$this->id)")
    && str_contains($model, "whereNull('backtest_id')"));

$svc = $read('app/Services/ParamSearchService.php');
preg_match('/public function start\(Strategy \$strategy.*?\n    \}\n/s', $svc, $s1);
$st = $s1[0] ?? '';
$q = fn (string $needle) => strpos($st, $needle);
$check('S1: búsqueda individual de una pausada: DomainException ANTES de crear la búsqueda o encolar',
    $q('if (! $strategy->active) {') !== false && $q('if (! $strategy->active) {') < $q('ParamSearchRun::create(')
    && $q('if (! $strategy->active) {') < $q('RunParamSearchJob::dispatch(') && $q('if (! $strategy->active) {') < $q('$this->reapStale()'));
$check('S2: el mensaje dice que está pausada y cómo activarla', str_contains($st, 'está pausada: actívala en Estrategias para buscar.'));
$check('S3: «Buscar en todas» solo recorre activas', str_contains($svc, "foreach (Strategy::where('active', true)->orderBy('name')->get() as \$s)"));
$check('S4: Backtesting solo lista activas', str_contains($read('app/Http/Controllers/BacktestingController.php'),
    "\\App\\Models\\Strategy::where('active', true)->orderBy('name')->get()"));
$pctl = $read('app/Http/Controllers/ParamSearchController.php');
$check('S5: el controlador de búsqueda convierte la DomainException en respuesta (no error 500)',
    substr_count($pctl, 'catch (DomainException $e)') >= 2);

$v = $read('resources/views/strategies/index.blade.php');
$check('V1: con Paper activa: candado sin formulario de pausa; al tocarlo explica por qué (SweetAlert)',
    str_contains($v, '@if($s->active && count($papers) > 0)') && str_contains($v, 'onclick="blockPause(@js($s->name))"')
    && str_contains($v, 'Activa 🔒</button>') && str_contains($v, "title: 'No se puede pausar'")
    && str_contains($v, 'Desactívalas en Paper antes de pausarla.'));
$form = substr($v, (int) strpos($v, "route('strategies.toggle', \$s->id)") - 40, 1200);
$check('V2: interruptor = formulario PATCH a strategies.toggle con CSRF, enviado solo desde la confirmación',
    str_contains($v, '<form id="toggle-form-{{ $s->id }}" method="POST" action="{{ route(\'strategies.toggle\', $s->id) }}"')
    && str_contains($form, '@csrf') && str_contains($form, "@method('PATCH')") && str_contains($form, '<button type="button" onclick="confirmToggle(')
    && ! str_contains($form, 'type="submit"') && str_contains($v, "document.getElementById('toggle-form-' + id).submit();"));
$js0 = substr($v, (int) strpos($v, 'function confirmToggle('), 1500);
$check('V3: la confirmación es SweetAlert (como Eliminar), no la del navegador, y explica qué pasa al pausar',
    str_contains($js0, 'Swal.fire({') && str_contains($js0, 'if (result.isConfirmed)') && ! str_contains($v, 'return confirm(')
    && str_contains($js0, 'No entra en «Buscar en todas»') && str_contains($js0, 'No aparece en Backtesting')
    && str_contains($js0, "background: '#1f2937'"));
$check('V4: textos del interruptor y el nombre escapado antes de ir al html del aviso',
    str_contains($form, "'Activa ⏸' : 'Pausada ▶'") && str_contains($js0, 'name = escHtml(name);')
    && str_contains($v, "const escHtml = (t) => String(t).replace(/[&<>\"']/g"));
$check('V5: botón Buscar de una pausada apagado y marcado', str_contains($v, '@if(! $s->active) disabled data-sb-paused title="Estrategia pausada" @elseif($sbBusy)'));
$js = $read('resources/views/param-search/_index_script.blade.php');
$check('V6: al terminar una búsqueda el script no reactiva el botón de una pausada', str_contains($js, "if (btn && !btn.hasAttribute('data-sb-paused')) { btn.disabled = false;"));
$check('V7: la ruta PATCH strategies.toggle existe', str_contains($read('routes/web.php'), "Route::patch('/{strategy}/toggle', [\\App\\Http\\Controllers\\StrategyController::class, 'toggle'])->name('toggle')"));

echo $fails === 0 ? "RESULTADO: TODO OK\n" : "RESULTADO: {$fails} FALLO(S)\n";
exit($fails === 0 ? 0 : 1);
