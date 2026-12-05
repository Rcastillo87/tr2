<?php
/**
 * p143 (D-84, dueño 05-dic): pausar y encender Paper desde su pantalla.
 * S servicio PaperPause (con una base simulada en memoria, sin Laravel ni PostgreSQL — D-56):
 *   S1 pausar guarda la clave y es idempotente · S2 encender SIN borrar conserva las operaciones y quita la clave
 *   S3 encender BORRANDO: respaldo JSON con TODAS (cerradas y abiertas), las borra y quita la clave; configs intactas
 *   S4 si el respaldo falla no se borra nada y Paper sigue pausado · S5 sin operaciones: no crea respaldo
 * C controlador y rutas: solo administración (viewAnalysisTools) · mode keep|wipe validado · vuelve a la misma página
 * V pantalla: barra con PAUSADO, botón Pausar/Encender, SweetAlert de 3 opciones (borrar / solo encender / cancelar)
 * D diagnóstico: motivo «Paper pausado».
 * Uso: cd <raíz del proyecto> && php tests/Forensic/paper_pause_test.php
 * Antes del parche: FALLAN todas (no existe PaperPause ni las rutas).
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

namespace Illuminate\Support {
    if (! class_exists(Carbon::class, false)) {
        class Carbon extends \DateTimeImmutable
        {
            public static function parse($v, $tz = null): static
            {
                return new static($v, new \DateTimeZone($tz ?? 'UTC'));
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

    /** Base en memoria: python_engine_state, paper_trades y paper_strategy_configs (solo lo que usa PaperPause). */
    class FakeDb
    {
        public array $state = [];
        public array $trades = [];
        public array $configs = [['id' => 1, 'active' => true]];
        public array $sql = [];

        public function selectOne($sql, $b = [])
        {
            $this->sql[] = $sql;
            if (str_contains($sql, 'FROM python_engine_state')) {
                return isset($this->state[$b[0]]) ? (object) ['value' => $this->state[$b[0]]] : null;
            }
            $open = count(array_filter($this->trades, fn ($t) => $t->status === 'open'));

            return (object) ['open' => $open, 'closed' => count($this->trades) - $open];
        }

        public function affectingStatement($sql, $b = [])
        {
            $this->sql[] = $sql;
            if (str_contains($sql, 'ON CONFLICT (key) DO NOTHING') && ! isset($this->state[$b[0]])) {
                $this->state[$b[0]] = $b[1];

                return 1;
            }

            return 0;
        }

        public function statement($sql)
        {
            $this->sql[] = $sql;

            return true;
        }

        public function select($sql)
        {
            $this->sql[] = $sql;

            return array_values($this->trades);
        }

        public function delete($sql, $b = [])
        {
            $this->sql[] = $sql;
            if (str_contains($sql, 'FROM paper_trades')) {
                $n = count($this->trades);
                $this->trades = [];

                return $n;
            }
            $n = isset($this->state[$b[0]]) ? 1 : 0;
            unset($this->state[$b[0]]);

            return $n;
        }

        public function transaction(callable $cb)
        {
            $snap = [$this->state, $this->trades];
            try {
                return $cb();
            } catch (\Throwable $e) {
                [$this->state, $this->trades] = $snap;
                throw $e;
            }
        }
    }

    $file = "{$root}/app/Services/PaperPause.php";
    if (is_file($file)) {
        require_once $file;
        $db = new FakeDb();
        \Illuminate\Support\Facades\DB::$h = $db;
        $tmp = sys_get_temp_dir() . '/pp_test_' . getmypid();
        @mkdir($tmp);
        $svc = new \App\Services\PaperPause($tmp);
        $K = \App\Services\PaperPause::KEY;

        $a = $svc->pause(1);
        $b = $svc->pause(1);
        $check('S1: pausar guarda la clave paper_paused_at (fecha UTC) y una segunda vez no duplica', $a && ! $b
            && $K === 'paper_paused_at' && isset($db->state[$K]) && $svc->pausedAt() !== null
            && $svc->pausedAt()->getOffset() === 0, $db->state);

        $db->trades = [(object) ['id' => 1, 'status' => 'closed', 'pnl' => 5.0], (object) ['id' => 2, 'status' => 'open', 'pnl' => null],
                       (object) ['id' => 3, 'status' => 'closed', 'pnl' => -2.0]];
        $c = $svc->counts();
        $r = $svc->resume(false, 1);
        $check('S2: encender SIN borrar: conserva las 3 operaciones, quita la clave y no crea respaldo',
            $c === ['open' => 1, 'closed' => 2] && count($db->trades) === 3 && ! isset($db->state[$K]) && $r['backup'] === null
            && $svc->pausedAt() === null && ! glob("{$tmp}/*.json"), $r);

        $svc->pause(1);
        $r = $svc->resume(true, 1);
        $bk = $r['backup'] ? json_decode((string) file_get_contents($r['backup']), true) : null;
        $check('S3: encender BORRANDO: respaldo JSON con las 3 (cerradas y abiertas), todas borradas, clave quitada, configs intactas',
            $r['open'] === 1 && $r['closed'] === 2 && is_array($bk) && count($bk) === 3 && $db->trades === []
            && ! isset($db->state[$K]) && $db->configs === [['id' => 1, 'active' => true]]
            && in_array('LOCK TABLE paper_trades IN SHARE ROW EXCLUSIVE MODE', $db->sql, true), $r);

        $db->trades = [(object) ['id' => 9, 'status' => 'open']];
        $svc->pause(1);
        $bad = new \App\Services\PaperPause('/proc/no_se_puede/escribir');
        $err = null;
        try {
            $bad->resume(true, 1);
        } catch (\Throwable $e) {
            $err = $e->getMessage();
        }
        $check('S4: si el respaldo falla: error, NO se borra nada y Paper sigue pausado',
            $err !== null && count($db->trades) === 1 && isset($db->state[$K]), $err);

        $db->trades = [];
        $before = glob("{$tmp}/*.json");
        $r = $svc->resume(true, 1);
        $check('S5: borrar sin operaciones: enciende sin crear respaldo', $r['backup'] === null && ! isset($db->state[$K])
            && glob("{$tmp}/*.json") === $before);
        array_map('unlink', glob("{$tmp}/*.json") ?: []);
        @rmdir($tmp);
    } else {
        $check('S0: existe App\Services\PaperPause', false);
    }

    $ctl = (string) file_get_contents("{$root}/app/Http/Controllers/PaperTradingController.php");
    $routes = (string) file_get_contents("{$root}/routes/web.php");
    preg_match("/prefix\\('paper-trading'\\).*?\\}\\);/s", $routes, $pg);
    $check('C1: rutas POST pausar / encender en un grupo solo de administración (la sección Paper sigue solo GET)',
        str_contains($routes, "Route::middleware('can:viewAnalysisTools')->prefix('paper-control')->name('paper-control.')->group(function () {\n        Route::post('/pausar', [PaperTradingController::class, 'pause'])->name('pause');\n        Route::post('/encender', [PaperTradingController::class, 'resume'])->name('resume');")
        && isset($pg[0]) && ! preg_match('/Route::post/', $pg[0]));
    $check('C2: solo administración (viewAnalysisTools) en las dos acciones; mode keep|wipe validado; vuelve a la misma página',
        substr_count($ctl, "Gate::authorize('viewAnalysisTools');") >= 2 && str_contains($ctl, "'mode' => 'required|in:keep,wipe'")
        && str_contains($ctl, "->resume(\$mode === 'wipe', auth()->id())")
        && substr_count($ctl, 'return back()->with(') >= 3);

    $view = (string) file_get_contents("{$root}/resources/views/paper-trading/index.blade.php");
    $check('V1: barra con «PAUSADO desde» y botones Pausar / Encender solo para administración',
        str_contains($view, '⏸ PAUSADO desde') && str_contains($view, "@can('viewAnalysisTools')")
        && str_contains($view, '⏸ Pausar Paper') && str_contains($view, '▶ Encender Paper'));
    $check('V2: SweetAlert al encender con 3 opciones: Sí borrar (wipe) / No solo encender (keep) / Cancelar',
        str_contains($view, "confirmButtonText: 'Sí, borrar y encender'") && str_contains($view, "denyButtonText: 'No, solo encender'")
        && str_contains($view, "cancelButtonText: 'Cancelar'") && str_contains($view, "r.isConfirmed ? 'wipe' : 'keep'")
        && str_contains($view, 'if (r.isConfirmed || r.isDenied)'));
    $check('V3: muestra los mensajes de éxito y error', str_contains($view, "@if (session('status'))") && str_contains($view, "@if (session('error'))"));

    $diag = (string) file_get_contents("{$root}/app/Services/PaperDiagnostics.php");
    $check('D1: diagnóstico de Paper con el motivo «Paper pausado»', str_contains($diag, "'paper_paused'          => ['problem', 'Paper pausado'],"));

    echo "\nRESULTADO: " . ($fails === 0 ? 'TODO OK' : "{$fails} FALLA(N)") . "\n";
    exit($fails === 0 ? 0 : 1);
}
