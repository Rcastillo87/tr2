<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Pausa de Paper (p143, D-84, dueño 05-dic). Solo Paper: Real sigue igual (el kill switch global frena los dos).
 * Pausado = existe la clave KEY en python_engine_state (valor: momento de la pausa, UTC). El motor la lee en cada tick:
 * no abre operaciones nuevas ni reversas; las abiertas se siguen vigilando (SL, TP, trailing, duración, señal opuesta).
 * Al encender se puede borrar TODO el historial de Paper (operaciones cerradas y abiertas) con respaldo JSON previo en
 * storage/app/paper_backups; las configuraciones no se tocan.
 */
class PaperPause
{
    public const KEY = 'paper_paused_at';
    public const BACKUP_DIR = 'app/paper_backups';

    /** @param string|null $backupDir carpeta de respaldos (por defecto storage/app/paper_backups; las pruebas usan otra) */
    public function __construct(private ?string $backupDir = null)
    {
    }

    public function pausedAt(): ?Carbon
    {
        $row = DB::selectOne('SELECT value FROM python_engine_state WHERE key = ?', [self::KEY]);

        return $row === null ? null : Carbon::parse($row->value, 'UTC');
    }

    public function pause(?int $userId): bool
    {
        $done = DB::affectingStatement(
            'INSERT INTO python_engine_state (key, value, updated_at) VALUES (?, ?, now()) ON CONFLICT (key) DO NOTHING',
            [self::KEY, gmdate('Y-m-d\TH:i:s\Z')]);
        if ($done > 0) {
            Log::info("[PAPER] Paper pausado por el usuario #{$userId}");
        }

        return $done > 0;
    }

    /** @return array{open: int, closed: int} operaciones de Paper (para el aviso de «borrar») */
    public function counts(): array
    {
        $r = DB::selectOne("SELECT count(*) FILTER (WHERE status = 'open') AS open, count(*) FILTER (WHERE status <> 'open') AS closed FROM paper_trades");

        return ['open' => (int) $r->open, 'closed' => (int) $r->closed];
    }

    /**
     * Enciende Paper. Con $wipe borra todas las operaciones de Paper ANTES de encender (con respaldo), en una sola
     * transacción: si el respaldo o el borrado fallan, Paper sigue pausado y no se borra nada.
     * @return array{open: int, closed: int, backup: ?string}
     */
    public function resume(bool $wipe, ?int $userId): array
    {
        return DB::transaction(function () use ($wipe, $userId) {
            $out = ['open' => 0, 'closed' => 0, 'backup' => null];
            if ($wipe) {
                // Nadie escribe operaciones de Paper mientras se respalda y se borra (el tick espera a que termine)
                DB::statement('LOCK TABLE paper_trades IN SHARE ROW EXCLUSIVE MODE');
                $rows = DB::select('SELECT * FROM paper_trades ORDER BY id');
                if ($rows) {
                    $dir = $this->backupDir ?? storage_path(self::BACKUP_DIR);
                    if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
                        throw new \RuntimeException('no se pudo crear la carpeta de respaldos');
                    }
                    $path = $dir . '/paper_trades_' . gmdate('Ymd_His') . '.json';
                    $fh = @fopen($path, 'x');   // nunca sobrescribe un respaldo
                    $json = json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
                    if ($fh === false || $json === false || fwrite($fh, $json) !== strlen($json)) {
                        throw new \RuntimeException("no se pudo escribir el respaldo {$path}");
                    }
                    fclose($fh);
                    $out['backup'] = $path;
                    $out['open'] = count(array_filter($rows, fn ($r) => $r->status === 'open'));
                    $out['closed'] = count($rows) - $out['open'];
                    DB::delete('DELETE FROM paper_trades');
                }
            }
            DB::delete('DELETE FROM python_engine_state WHERE key = ?', [self::KEY]);
            Log::info("[PAPER] Paper encendido por el usuario #{$userId}" . ($wipe
                ? " con historial borrado ({$out['closed']} cerradas, {$out['open']} abiertas; respaldo {$out['backup']})" : ''));

            return $out;
        });
    }
}
