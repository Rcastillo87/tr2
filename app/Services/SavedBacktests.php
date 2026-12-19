<?php

namespace App\Services;

use App\Helpers\RatingHelper;
use App\Models\Backtest;
use App\Support\BacktestBoard;
use App\Support\BacktestOrigin;
use App\Support\SearchLabels;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Collection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Historial de backtests (una sola vista, RQ-01.4 unificado en p55): backtests de todas las estrategias o de una,
 * con su estado en Paper. Filtros de estrategia, moneda, temporalidad, Paper y origen en SQL. p155 (dueño 09-dic):
 * diseño, orden y etiquetas de «Resultados de búsqueda» (App\Support\BacktestBoard): el orden y el filtro de etiquetas
 * dependen de métricas JSON, así que se resuelven en PHP sobre TODO el conjunto filtrado (tope MAX_SORTED) y luego se
 * pagina. El enriquecimiento usa DOS consultas agregadas (configs y trades Paper) y una de búsquedas, sin N+1.
 *
 * Estado en Paper de un backtest: «active» si alguna de sus configs está activa, «stopped» si tiene configs y
 * ninguna activa, «none» si no tiene configs.
 */
class SavedBacktests
{
    public const PER_PAGE = 50;
    public const PAPER = ['active' => 'Operando', 'stopped' => 'Detenido', 'none' => 'Sin implementar'];
    public const ORIGINS = ['search' => 'Búsqueda', 'manual' => 'Manual', 'unknown' => 'No registrado'];
    /** Tope de filas para ordenar en PHP (hoy hay decenas de backtests; el tope evita cargar sin límite). */
    public const MAX_SORTED = 2000;

    /** Filtros saneados desde la petición (valores fuera de lista = sin filtro). */
    public static function filters(array $in): array
    {
        $symbol = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($in['symbol'] ?? '')));
        $interval = preg_replace('/[^A-Za-z0-9]/', '', (string) ($in['interval'] ?? ''));
        $labels = array_values(array_intersect(array_keys(SearchLabels::LABELS), array_map('strval', (array) ($in['labels'] ?? []))));

        return [
            'strategy' => ctype_digit((string) ($in['strategy'] ?? '')) ? (int) $in['strategy'] : null,
            'paper'    => array_key_exists($in['paper'] ?? '', self::PAPER) ? $in['paper'] : null,
            'origin'   => array_key_exists($in['origin'] ?? '', self::ORIGINS) ? $in['origin'] : null,
            'symbol'   => $symbol !== '' ? substr($symbol, 0, 20) : null,
            'interval' => $interval !== '' ? substr($interval, 0, 4) : null,
            'labels'   => $labels,   // p155: etiquetas que debe cumplir (todas); p158: el filtro de pérdidas prolongadas se quitó (D-94)
        ];
    }

    public function query(array $f): Builder
    {
        $q = Backtest::query()->with('strategy:id,name')
            ->select(['id', 'strategy_id', 'symbols', 'interval', 'months', 'config_params', 'metrics', 'origin', 'origin_meta',
                      'created_at', 'updated_at']);
        $configs = fn ($active = null) => function ($s) use ($active) {
            $s->selectRaw('1')->from('paper_strategy_configs as c')->whereColumn('c.backtest_id', 'backtests.id');
            if ($active !== null) {
                $s->where('c.active', $active);
            }
        };

        if ($f['strategy'] !== null) {
            $q->where('strategy_id', $f['strategy']);
        }
        match ($f['paper']) {
            'active'  => $q->whereExists($configs(true)),
            'stopped' => $q->whereExists($configs())->whereNotExists($configs(true)),
            'none'    => $q->whereNotExists($configs()),
            default   => null,
        };
        match ($f['origin']) {
            'search', 'manual' => $q->where('origin', $f['origin']),
            'unknown'          => $q->whereNull('origin'),
            default            => null,
        };
        if ($f['interval'] !== null) {
            $q->where('interval', $f['interval']);
        }
        if ($f['symbol'] !== null) {
            // symbols es un arreglo JSON de textos; la moneda llega de la lista de la pantalla (valor exacto)
            $q->whereRaw('EXISTS (SELECT 1 FROM json_array_elements_text(backtests.symbols::json) s WHERE s = ?)', [$f['symbol']]);
        }

        return $q->orderByDesc('updated_at')->orderByDesc('id');
    }

    /** Monedas de los backtests guardados, para la lista del filtro. */
    public function symbols(): array
    {
        return array_map(fn ($r) => $r->s, DB::select(
            'SELECT DISTINCT s FROM backtests, json_array_elements_text(backtests.symbols::json) s ORDER BY s'));
    }

    /** Temporalidades de los backtests guardados, para la lista del filtro. */
    public function intervals(): array
    {
        return Backtest::query()->distinct()->orderBy('interval')->pluck('interval')->map(fn ($v) => (string) $v)->all();
    }

    /** p155: orden y etiquetas de «Resultados de búsqueda» sobre todo el conjunto filtrado; después se pagina. */
    public function page(array $f, int $page = 1): LengthAwarePaginator
    {
        $page = max(1, $page);
        $all = $this->enrich($this->query($f)->limit(self::MAX_SORTED)->get())
            ->filter(fn (array $r) => BacktestBoard::passes($r, $f['labels']))
            ->sort(fn (array $a, array $b) => BacktestBoard::compare($a, $b))->values();

        return (new Paginator($all->forPage($page, self::PER_PAGE)->values(), $all->count(), self::PER_PAGE, $page,
            ['path' => Paginator::resolveCurrentPath(), 'pageName' => 'page']))->withQueryString();
    }

    /**
     * p161 (D-96): tarjetas de unos backtests concretos, con las mismas filas del Historial, para Trading › Cuentas
     * (configuraciones suscritas y el modal «Agregar configuración»). Una sola pasada: las mismas consultas agregadas
     * de enrich() para todos los ids (sin N+1). Devuelve [backtest_id => fila]; un id inexistente no aparece.
     *
     * @param  iterable<int|string|null>  $ids
     * @return array<int, array>
     */
    public function cardsByIds(iterable $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', is_array($ids) ? $ids : iterator_to_array($ids, false)),
            fn (int $id) => $id > 0)));
        if ($ids === []) {
            return [];
        }

        return $this->enrich($this->query(self::filters([]))->whereIn('backtests.id', $ids)->limit(self::MAX_SORTED)->get())
            ->keyBy('id')->all();
    }

    /** Filas listas para la tarjeta: métricas, parámetros, origen, Trades/mes y estado/trades de Paper. */
    private function enrich(Collection $backtests): Collection
    {
        $ids = $backtests->pluck('id');
        $configs = $ids->isEmpty() ? collect() : DB::table('paper_strategy_configs')->whereIn('backtest_id', $ids)
            ->orderBy('id')->get(['id', 'backtest_id', 'symbol', 'active', 'preferred']);
        $trades = $configs->isEmpty() ? collect() : DB::table('paper_trades')
            ->whereIn('paper_strategy_config_id', $configs->pluck('id'))->where('status', 'closed')
            ->groupBy('paper_strategy_config_id')
            ->selectRaw('paper_strategy_config_id AS id, count(*) AS n, coalesce(sum(pnl_pct), 0) AS pnl_pct')
            ->get()->keyBy('id');
        $byBacktest = $configs->groupBy('backtest_id');
        // búsquedas que siguen existiendo (el enlace a una borrada daría 404)
        $runIds = $backtests->map(fn ($b) => $b->origin === BacktestOrigin::SEARCH ? (int) ($b->origin_meta['run_id'] ?? 0) : 0)
            ->filter()->unique()->values();
        $runs = $runIds->isEmpty() ? [] : DB::table('param_search_runs')->whereIn('id', $runIds)->pluck('id')
            ->map(fn ($v) => (int) $v)->flip()->all();
        // p146 (D-86): resultados borrados de su búsqueda (registro de auditoría): «resultado borrado», sin enlace
        $gone = $runIds->isEmpty() ? [] : DB::table('param_search_deletions')->whereIn('run_id', $runIds)->get(['run_id', 'row_id'])
            ->mapWithKeys(fn ($d) => [$d->run_id . '|' . $d->row_id => true])->all();

        $now = new \DateTimeImmutable();

        return $backtests->map(function (Backtest $b) use ($byBacktest, $trades, $runs, $gone, $now) {
            $cfgs = $byBacktest->get($b->id, collect());
            $active = $cfgs->where('active', true);
            $m = $b->metrics ?? [];
            $cp = $b->config_params ?? [];
            $n = self::normalized($m);
            $symbols = $b->symbols ?? [];
            $tpm = collect($symbols)->mapWithKeys(fn ($s) => [$s => StrategyConfigSync::tradesPerMonth($m, $cp,
                (int) $b->months, (string) $s, count($symbols))]);
            // p155: lo que muestra «Resultados de búsqueda», desde lo guardado (BacktestBoard)
            $months = BacktestBoard::months($m);
            $tramos = BacktestBoard::tramos($months);
            $rating = self::rating($m);
            $summary = BacktestBoard::summary($m, $n, $rating, $months, (int) $b->months);
            $meta = is_array($b->origin_meta) ? $b->origin_meta : null;
            $age = BacktestBoard::age($b->origin === BacktestOrigin::SEARCH && ! empty($meta['search_at'])
                ? (string) $meta['search_at'] : $b->updated_at?->toIso8601String(), $now);

            return [
                'id'          => $b->id,
                'date'        => $b->updated_at,
                'strategy'    => $b->strategy?->name ?? '—',
                'strategy_id' => $b->strategy_id,
                'symbols'     => $symbols,
                'interval'    => $b->interval,
                'months'      => (int) $b->months,
                'origin'      => $b->origin,
                'origin_text' => BacktestOrigin::describe($b->origin, $b->origin_meta),
                'run_id'      => $b->origin === BacktestOrigin::SEARCH ? (int) ($b->origin_meta['run_id'] ?? 0) : 0,
                'run_exists'  => isset($runs[(int) ($b->origin_meta['run_id'] ?? 0)]),
                'row_deleted' => $b->origin === BacktestOrigin::SEARCH && (! isset($runs[(int) ($b->origin_meta['run_id'] ?? 0)])
                    || isset($gone[(int) ($b->origin_meta['run_id'] ?? 0) . '|' . ($b->origin_meta['row_id'] ?? '')])),
                'rating'      => $rating,
                'wr'          => $n['wr'],
                'sharpe'      => (float) ($m['sharpe_ratio'] ?? 0),
                'ret_month'   => $n['ret'],
                'consist'     => $n['consist'],
                'pf'          => (float) ($m['profit_factor'] ?? 0),
                'trades'      => (int) ($m['total_trades'] ?? 0),
                'ret_total'   => $summary['total_return_pct'],
                // p155: SL/TP/BE/trailing/filtros/duración van en 'cfg' (etiquetas de color de la búsqueda); aquí el riesgo
                'params'      => ['risk' => $cp['risk_per_trade_pct'] ?? null],
                'tpm'         => $tpm->all(),
                'paper'       => $active->isNotEmpty() ? 'active' : ($cfgs->isNotEmpty() ? 'stopped' : 'none'),
                'config_ids'  => ($active->isNotEmpty() ? $active : $cfgs)->pluck('id')->all(),
                // p144 (D-85): monedas operando en Paper => ¿es la preferida de su moneda para Real?
                'preferred'   => $active->mapWithKeys(fn ($c) => [$c->symbol => (bool) $c->preferred])->all(),
                'paper_n'     => (int) $cfgs->sum(fn ($c) => $trades[$c->id]->n ?? 0),
                'paper_pnl'   => round((float) $cfgs->sum(fn ($c) => $trades[$c->id]->pnl_pct ?? 0), 2),
                // p155 (diseño de «Resultados de búsqueda»)
                'summary'     => $summary,
                'tramos'      => $tramos,
                'labels'      => BacktestBoard::labels($summary, $tramos, $meta),
                'loss_alert'  => SearchLabels::lossAlert($summary),
                'edge'        => ['pct' => SearchLabels::edge($summary), 'level' => SearchLabels::edgeLevel(SearchLabels::edge($summary))],   // p158 (D-94)
                'detail'      => BacktestBoard::bySymbol($m, array_map('strval', $symbols)),
                'cfg'         => $cp,
                'age'         => $age['age'],
                'age_days'    => $age['days'],
            ];
        });
    }

    /**
     * Métricas en %. Win rate y consistencia guardados como fracción (backtests antiguos, 0–1) pasan a %: un 1 % real
     * no es plausible. El retorno mensual NO se escala: siempre se guardó en % y un 0,71 % es un valor normal (escalarlo
     * lo mostraba como 71 %; ver bitácora p53).
     */
    public static function normalized(array $m): array
    {
        $pct = fn (float $v) => $v > 0 && $v <= 1 ? $v * 100 : $v;

        return [
            'wr'      => $pct((float) ($m['win_rate'] ?? 0)),
            'ret'     => (float) ($m['avg_monthly_pnl'] ?? 0),
            'consist' => $pct((float) ($m['consist_pct'] ?? 0)),
        ];
    }

    /** Misma calificación que la tarjeta del historial. */
    public static function rating(array $m): float
    {
        return RatingHelper::fromMetrics($m);   // D-70: siempre la fórmula vigente (no la calificación guardada)
    }
}
