<?php
/**
 * p144 (D-85, dueño 05-dic): estrategia preferida por moneda para Real, marcada desde el Historial de backtests.
 * S servicio PreferredConfig (base simulada en memoria, sin Laravel ni PostgreSQL — D-56):
 *   S1 marcar: queda preferida · S2 marcar otra de la MISMA moneda: la anterior deja de serlo (una por moneda) y se
 *   informa cuál era · S3 otra moneda no se toca · S4 tocar la preferida la desmarca · S5 solo configuraciones ACTIVAS
 *   (backtest detenido o sin esa moneda: error, nada cambia) · S6 holders(): «Estrategia (#backtest)», «— detenida»
 * C controlador y ruta: solo administración, moneda validada, vuelve a la misma página con el mensaje
 * V Historial: fila «Preferida en Real» con ★/☆ por moneda operando en Paper; confirmación SweetAlert con el cambio
 * Uso: cd <raíz del proyecto> && php tests/Forensic/preferred_config_test.php
 * Antes del parche: FALLAN todas.
 */
declare(strict_types=1);

namespace Illuminate\Support\Facades {
    if (! class_exists(DB::class, false)) {
        class DB
        {
            public static $h;

            public static function __callStatic($m, $a)
            {
                return self::$h->$m(...$a);
            }
        }
        class Log
        {
            public static function __callStatic($m, $a)
            {
            }
        }
    }
}

namespace {
    $root = getcwd();
    $fails = 0;
    $check = function (string $name, bool $ok, $d = '') use (&$fails): void {
        $fails += $ok ? 0 : 1;
        printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $d !== '' ? '  -> ' . json_encode($d, JSON_UNESCAPED_UNICODE) : '');
    };

    /** paper_strategy_configs en memoria, con la regla del índice único parcial (una preferida por moneda). */
    class FakeDb
    {
        public array $cfg = [];

        public function transaction(callable $cb)
        {
            $snap = $this->cfg;
            try {
                return $cb();
            } catch (\Throwable $e) {
                $this->cfg = $snap;
                throw $e;
            }
        }

        public function selectOne($sql, $b)
        {
            foreach ($this->cfg as $c) {
                if (str_contains($sql, 'WHERE backtest_id = ? AND symbol = ? AND active') && $c['backtest_id'] === $b[0]
                    && $c['symbol'] === $b[1] && $c['active']) {
                    return (object) $c;
                }
                if (str_contains($sql, 'WHERE symbol = ? AND preferred AND id <> ?') && $c['symbol'] === $b[0] && $c['preferred'] && $c['id'] !== $b[1]) {
                    return (object) $c;
                }
            }

            return null;
        }

        public function update($sql, $b)
        {
            if (str_contains($sql, 'SET preferred = false') && str_contains($sql, 'WHERE symbol = ? AND preferred AND id <> ?')) {
                foreach ($this->cfg as &$c) {
                    if ($c['symbol'] === $b[0] && $c['preferred'] && $c['id'] !== $b[1]) {
                        $c['preferred'] = false;
                    }
                }

                return 1;
            }
            foreach ($this->cfg as &$c) {
                if ($c['id'] === $b[1]) {
                    $c['preferred'] = (bool) $b[0];
                }
            }
            unset($c);
            $per = [];
            foreach ($this->cfg as $c) {
                if ($c['preferred'] && isset($per[$c['symbol']])) {
                    throw new \RuntimeException('unique violation');   // como el índice único parcial
                }
                $per[$c['symbol']] = $c['preferred'] ? true : ($per[$c['symbol']] ?? null);
            }

            return 1;
        }

        public function select($sql)
        {
            return array_values(array_map(fn ($c) => (object) ['symbol' => $c['symbol'], 'backtest_id' => $c['backtest_id'],
                'active' => $c['active'], 'name' => $c['name']], array_filter($this->cfg, fn ($c) => $c['preferred'])));
        }
    }

    $file = "{$root}/app/Services/PreferredConfig.php";
    if (is_file($file)) {
        require_once $file;
        $db = new FakeDb();
        \Illuminate\Support\Facades\DB::$h = $db;
        $mk = fn ($id, $bt, $sym, $active = true, $name = 'S') => ['id' => $id, 'backtest_id' => $bt, 'symbol' => $sym, 'active' => $active,
            'preferred' => false, 'name' => $name];
        $db->cfg = [$mk(1, 812, 'ETHUSDT', true, 'FSupertrend'), $mk(2, 812, 'BTCUSDT', true, 'FSupertrend'),
                    $mk(3, 790, 'ETHUSDT', true, 'Cruce'), $mk(4, 700, 'ETHUSDT', false, 'Vieja')];
        $pref = fn () => array_column(array_filter($db->cfg, fn ($c) => $c['preferred']), 'id');
        $svc = new \App\Services\PreferredConfig();

        $r = $svc->toggle(812, 'ETHUSDT', 1);
        $check('S1: marcar: la configuración #1 (backtest #812, ETHUSDT) queda preferida', $r['ok'] && $r['preferred'] === true
            && $pref() === [1] && $r['previous'] === null, $r);
        $r = $svc->toggle(790, 'ETHUSDT', 1);
        $check('S2: marcar otra de ETHUSDT: la anterior deja de serlo y se informa cuál era', $r['ok'] && $r['preferred'] === true
            && array_values($pref()) === [3] && ($r['previous']->id ?? null) === 1, $pref());
        $svc->toggle(812, 'BTCUSDT', 1);
        $check('S3: otra moneda no toca la de ETHUSDT (una preferida POR moneda)', array_values($pref()) === [2, 3], $pref());
        $r = $svc->toggle(790, 'ETHUSDT', 1);
        $check('S4: tocar la preferida la desmarca: ETHUSDT queda sin preferida', $r['ok'] && $r['preferred'] === false
            && array_values($pref()) === [2], $pref());
        $before = $db->cfg;
        $r1 = $svc->toggle(700, 'ETHUSDT', 1);
        $r2 = $svc->toggle(812, 'SOLUSDT', 1);
        $check('S5: solo configuraciones activas: backtest detenido o sin esa moneda dan error y no cambian nada',
            ! $r1['ok'] && ! $r2['ok'] && str_contains($r1['error'], 'no está operando ETHUSDT en Paper') && $db->cfg === $before, [$r1, $r2]);
        $db->cfg[3]['preferred'] = true;   // una preferida que quedó detenida
        $h = $svc->holders();
        $check('S6: holders(): «Estrategia (#backtest)» por moneda, y «— detenida» si su configuración ya no opera',
            ($h['BTCUSDT'] ?? null) === 'FSupertrend (#812)' && ($h['ETHUSDT'] ?? null) === 'Vieja (#700) — detenida', $h);
    } else {
        $check('S0: existe App\Services\PreferredConfig', false);
    }

    $ctl = (string) file_get_contents("{$root}/app/Http/Controllers/BacktestingController.php");
    $routes = (string) file_get_contents("{$root}/routes/web.php");
    $i = strpos($ctl, 'public function togglePreferred(');
    $body = $i === false ? '' : substr($ctl, $i, (int) strpos($ctl, "\n    }\n", $i) - $i);
    $check('C1: ruta POST en Backtesting (solo administración) y acción con permiso, moneda validada y back() con mensaje',
        str_contains($routes, "Route::post('/backtest/{backtest}/preferida', [\\App\\Http\\Controllers\\BacktestingController::class, 'togglePreferred'])->name('toggle-preferred');")
        && str_contains($body, "Gate::authorize('viewAnalysisTools');") && str_contains($body, "'symbol' => 'required|string|max:20'")
        && str_contains($body, '$preferred->toggle($backtest->id, $symbol, auth()->id())') && substr_count($body, 'return back()') === 3);
    $check('C2: el Historial recibe las preferidas actuales', str_contains($ctl, "'canSearch', 'preferredHolders'"));
    $saved = (string) file_get_contents("{$root}/app/Services/SavedBacktests.php");
    $check('C3: cada fila trae sus monedas ACTIVAS en Paper con su estado de preferida',
        str_contains($saved, "'preferred'   => \$active->mapWithKeys(fn (\$c) => [\$c->symbol => (bool) \$c->preferred])->all(),")
        && str_contains($saved, "->get(['id', 'backtest_id', 'symbol', 'active', 'preferred'])"));

    $view = (string) file_get_contents("{$root}/resources/views/backtesting/history.blade.php");
    $check('V1: «Prioridad en Real» (p155: antes «Preferida en Real») solo si hay monedas operando en Paper, con ★ (preferida) o ☆ por moneda',
        str_contains($view, "@if(!empty(\$r['preferred']))") && str_contains($view, 'Prioridad en Real:')
        && str_contains($view, "{{ \$isPref ? '★' : '☆' }} {{ str_replace('USDT', '', \$sym) }}") && str_contains($view, "route('backtesting.toggle-preferred', \$r['id'])"));
    $check('V2: confirmación SweetAlert que dice de quién a quién pasa la preferida, o que se quita',
        str_contains($view, "'La preferida de ' + sym + ' pasa de ' + holder + ' a ' + me + '.'")
        && str_contains($view, "sym + ' queda sin estrategia preferida: Real usa el orden de siempre.'")
        && str_contains($view, "const PREF_HOLDERS = @json(\$preferredHolders ?? []);")
        && str_contains($view, "if (result.isConfirmed) document.getElementById('pref-form-' + id + '-' + sym).submit();"));

    echo "\nRESULTADO: " . ($fails === 0 ? 'TODO OK' : "{$fails} FALLA(N)") . "\n";
    exit($fails === 0 ? 0 : 1);
}
