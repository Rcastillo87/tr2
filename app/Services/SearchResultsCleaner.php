<?php

namespace App\Services;

use App\Models\ParamSearchRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Borrar resultados de búsqueda (p146, D-86, dueño 05-dic), sin perder la trazabilidad:
 *  - por selección en «Resultados de búsqueda» (filas sueltas o todas las del filtro);
 *  - antes de ejecutar una búsqueda nueva, los resultados anteriores de esa estrategia en las mismas monedas y
 *    temporalidades que la búsqueda va a probar («Sí, borrar y ejecutar»);
 *  - (p147) al rebuscar, las que ya no cumplen.
 * Se borra la FILA de la búsqueda (esa configuración, con sus monedas); el resto de la búsqueda queda. Si la búsqueda se
 * queda sin nada que mostrar, se borra entera. Cada fila borrada deja un registro en param_search_deletions (quién,
 * cuándo, por qué, estrategia, monedas, métricas, configuración y su backtest si lo tenía). Los backtests ya creados,
 * Paper y Real NO se tocan.
 */
class SearchResultsCleaner
{
    public const REASONS = ['selection', 'before_run', 'rebuscar'];

    public function __construct(private readonly ParamSearchService $service)
    {
    }

    /**
     * Borra filas: $items = [['run' => id, 'row' => id], ...].
     * @return array{rows: int, runs_deleted: int, skipped: int}
     */
    public function deleteRows(array $items, ?int $userId, string $reason, ?int $replacedBy = null): array
    {
        if (! in_array($reason, self::REASONS, true)) {
            throw new \InvalidArgumentException("motivo de borrado no válido: {$reason}");
        }
        $byRun = [];
        foreach ($items as $it) {
            $byRun[(int) $it['run']][(string) $it['row']] = true;
        }
        $out = ['rows' => 0, 'runs_deleted' => 0, 'skipped' => 0];
        foreach ($byRun as $runId => $rowIds) {
            DB::transaction(function () use ($runId, $rowIds, $userId, $reason, $replacedBy, &$out) {
                $run = ParamSearchRun::with('strategy:id,name')->whereKey($runId)->lockForUpdate()->first();
                if (! $run || $run->isActive()) {   // ya no existe, o está corriendo: no se toca
                    $out['skipped'] += count($rowIds);

                    return;
                }
                $shown = [];
                foreach ($this->service->displayRows($run, 'survivors') as $r) {
                    $shown[(string) $r['id']] = $r;
                }
                $results = (array) $run->results;
                [$results, $removed] = self::removeRows($results, array_keys($rowIds));
                $out['skipped'] += count($rowIds) - count($removed);
                if ($removed === []) {
                    return;
                }
                $runInfo = ['id' => $run->id, 'strategy_id' => $run->strategy_id, 'strategy' => $run->strategy?->name,
                            'at' => ($run->finished_at ?? $run->created_at)?->toIso8601String()];
                DB::table('param_search_deletions')->insert(array_map(
                    fn (array $raw) => self::auditEntry($runInfo, $raw, $shown[(string) $raw['id']] ?? null, $userId, $reason, $replacedBy), $removed));
                $run->results = $results;
                $run->save();
                $out['rows'] += count($removed);
                $left = array_filter($this->service->displayRows($run, 'survivors'), fn ($r) => ! empty($r['creatable']));
                if ($left === []) {
                    $run->delete();   // sin nada que mostrar: la búsqueda se borra entera (sus filas ya quedaron registradas)
                    $out['runs_deleted']++;
                }
            });
        }
        Log::info("[BUSQUEDA] Resultados borrados ({$reason}) por el usuario #{$userId}: {$out['rows']} fila(s), "
            . "{$out['runs_deleted']} búsqueda(s) vacías borradas, {$out['skipped']} omitida(s)");

        return $out;
    }

    /**
     * p147 (D-86) al terminar bien una rebúsqueda: la búsqueda anterior se borra con registro (motivo «rebuscar», con la
     * que la reemplazó). Lo que sigue cumpliendo ya está en la nueva con sus métricas actualizadas; lo que no, desaparece;
     * lo nuevo aparece. Devuelve las cuentas para el aviso, o null si no es una rebúsqueda terminada.
     * @return ?array{kept: int, dropped: int, added: int, old_missing: bool}
     */
    public function supersede(ParamSearchRun $new): ?array
    {
        if (! $new->replaces_run_id || $new->status !== 'done') {
            return null;
        }
        $creatable = fn (ParamSearchRun $r) => array_values(array_filter($this->service->displayRows($r, 'survivors'), fn ($x) => ! empty($x['creatable'])));
        $newRows = $creatable($new);
        $old = ParamSearchRun::find($new->replaces_run_id);
        if (! $old || $old->isActive()) {   // ya se borró (a mano) mientras tanto: todo lo de la nueva es nuevo
            return ['kept' => 0, 'dropped' => 0, 'added' => count($newRows), 'old_missing' => true];
        }
        $oldRows = $creatable($old);
        $cmp = self::compareRerun($oldRows, $newRows);
        $all = array_map(fn ($r) => ['run' => $old->id, 'row' => (string) $r['id']],
            array_values(array_filter((array) ($old->results['rows'] ?? []), fn ($r) => is_array($r) && isset($r['id']))));
        if ($all !== []) {
            $this->deleteRows($all, $new->user_id, 'rebuscar', $new->id);   // al quedar vacía, deleteRows la borra entera
        } else {
            $old->delete();   // no tenía filas: no queda nada que mostrar
        }

        return $cmp + ['old_missing' => false];
    }

    /**
     * Compara la búsqueda anterior con la rebúsqueda por (temporalidad, monedas): se mantiene / ya no cumple / nueva.
     * @return array{kept: int, dropped: int, added: int}
     */
    public static function compareRerun(array $oldRows, array $newRows): array
    {
        $k = fn (array $r) => (string) ($r['interval'] ?? '') . '|' . implode(',', (function ($c) { sort($c); return $c; })(self::coins($r)));
        $old = array_count_values(array_map($k, $oldRows));
        $new = array_count_values(array_map($k, $newRows));
        $kept = 0;
        foreach ($old as $key => $n) {
            $kept += min($n, $new[$key] ?? 0);
        }

        return ['kept' => $kept, 'dropped' => count($oldRows) - $kept, 'added' => count($newRows) - $kept];
    }

    /**
     * Resultados anteriores (filas que se muestran) de esas estrategias en las monedas y temporalidades que se van a
     * buscar. $strategyIds null = todas las activas. Solo búsquedas terminadas.
     * @return list<array{run: int, row: string, strategy_id: int, strategy: string, interval: string, coins: list<string>, run_at: ?string}>
     */
    public function previous(?array $strategyIds, array $symbols, array $intervals): array
    {
        $q = ParamSearchRun::with('strategy:id,name,active')->where('status', 'done')
            ->whereHas('strategy', fn ($s) => $s->where('active', true));
        if ($strategyIds !== null) {
            $q->whereIn('strategy_id', $strategyIds);
        }
        // p148: primero solo las columnas livianas; el JSON de resultados se lee únicamente de las búsquedas que probaron
        // alguna de esas temporalidades y monedas (antes se resumían todas: ~70 s con «Buscar en todas»)
        $ivs = array_map('strval', $intervals);
        $syms = array_map('strval', $symbols);
        $ids = $q->orderByDesc('id')->get(['id', 'strategy_id', 'intervals', 'search_symbols'])
            ->filter(fn (ParamSearchRun $r) => self::mayMatch((array) $r->intervals, (array) $r->search_symbols, $ivs, $syms))
            ->pluck('id')->all();
        $out = [];
        $runs = $ids === [] ? [] : ParamSearchRun::with('strategy:id,name,active')->whereIn('id', $ids)->orderByDesc('id')->get();
        foreach ($runs as $run) {
            foreach ($this->service->displayRows($run, 'survivors') as $r) {
                if (! empty($r['creatable']) && self::matches($r, $symbols, $intervals)) {
                    $out[] = ['run' => $run->id, 'row' => (string) $r['id'], 'strategy_id' => $run->strategy_id,
                              'strategy' => $run->strategy->name, 'interval' => (string) $r['interval'], 'coins' => self::coins($r),
                              'run_at' => ($run->finished_at ?? $run->created_at)?->toIso8601String()];
                }
            }
        }

        return $out;
    }

    // ── Puras (se prueban sin base) ─────────────────────────────────────────────────────────────────────────────

    /** Monedas de una fila: la suya (por moneda) o las que quedan (por temporalidad, varias). */
    public static function coins(array $row): array
    {
        return ($row['symbol'] ?? null) !== null ? [(string) $row['symbol']] : array_values(array_map('strval', (array) ($row['survivors'] ?? [])));
    }

    /** p148: ¿esa búsqueda probó alguna de esas temporalidades y alguna de esas monedas? (sin leer sus resultados) */
    public static function mayMatch(array $runIntervals, array $runSymbols, array $intervals, array $symbols): bool
    {
        return array_intersect(array_map('strval', $runIntervals), $intervals) !== []
            && array_intersect(array_map('strval', $runSymbols), $symbols) !== [];
    }

    /** ¿La búsqueda nueva vuelve a probar esta fila? Misma temporalidad y al menos una de sus monedas. */
    public static function matches(array $row, array $symbols, array $intervals): bool
    {
        return in_array((string) ($row['interval'] ?? ''), array_map('strval', $intervals), true)
            && array_intersect(self::coins($row), array_map('strval', $symbols)) !== [];
    }

    /**
     * Quita filas del JSON de resultados de una búsqueda (y su estado de «crear», que ya no aplica).
     * @return array{0: array, 1: list<array>} [resultados nuevos, filas quitadas (crudas)]
     */
    public static function removeRows(array $results, array $rowIds): array
    {
        $ids = array_flip(array_map('strval', $rowIds));
        $keep = $removed = [];
        foreach ((array) ($results['rows'] ?? []) as $row) {
            if (is_array($row) && isset($ids[(string) ($row['id'] ?? '')])) {
                $removed[] = $row;
            } else {
                $keep[] = $row;
            }
        }
        $results['rows'] = $keep;
        foreach ($removed as $row) {
            if (isset($results['created'][(string) $row['id']])) {
                $results['removed_created'][(string) $row['id']] = $results['created'][(string) $row['id']];   // queda la pista
                unset($results['created'][(string) $row['id']]);
            }
        }

        return [$results, $removed];
    }

    /** Registro de auditoría de una fila borrada (con lo que mostraba la pantalla, si se mostraba). */
    public static function auditEntry(array $run, array $raw, ?array $shown, ?int $userId, string $reason, ?int $replacedBy = null): array
    {
        $m = $shown['summary'] ?? [];
        $created = $shown['created'] ?? null;

        return [
            'deleted_at'    => gmdate('Y-m-d H:i:sP'),
            'user_id'       => $userId,
            'reason'        => $reason,
            'run_id'        => (int) $run['id'],
            'row_id'        => (string) $raw['id'],
            'strategy_id'   => $run['strategy_id'] ?? null,
            'strategy_name' => $run['strategy'] ?? null,
            'interval'      => isset($raw['interval']) ? (string) $raw['interval'] : null,
            'symbols'       => json_encode(self::coins($shown ?? $raw)),
            'metrics'       => $m ? json_encode(array_intersect_key($m, array_flip(['total_return_pct', 'consist_pct', 'profit_factor',
                'max_drawdown_floating_pct', 'max_drawdown_pct', 'total_trades', 'win_rate', 'rating'])) + ['labels' => $shown['labels'] ?? []]) : null,
            'cfg'           => isset($raw['cfg']) ? json_encode($raw['cfg']) : null,
            'backtest_id'   => ($created['status'] ?? null) === 'done' && ($created['backtest_id'] ?? null) ? (int) $created['backtest_id'] : null,
            'run_at'        => $run['at'] ?? null,
            'replaced_by_run_id' => $replacedBy,   // p147: la búsqueda que la reemplazó (al rebuscar)
        ];
    }

    /**
     * Para el aviso antes de ejecutar: agrupa por estrategia, moneda y temporalidad, con las búsquedas de donde salen.
     * @return list<array{strategy: string, coins: string, interval: string, runs: list<int>, rows: int, run_at: ?string}>
     */
    public static function groupPrevious(array $previous): array
    {
        $g = [];
        foreach ($previous as $p) {
            $k = $p['strategy'] . '|' . implode(',', $p['coins']) . '|' . $p['interval'];
            $g[$k] ??= ['strategy' => $p['strategy'], 'coins' => implode(', ', $p['coins']), 'interval' => $p['interval'],
                        'runs' => [], 'rows' => 0, 'run_at' => $p['run_at']];
            $g[$k]['rows']++;
            if (! in_array($p['run'], $g[$k]['runs'], true)) {
                $g[$k]['runs'][] = $p['run'];
            }
        }

        return array_values($g);
    }
}
