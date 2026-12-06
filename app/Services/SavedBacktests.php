<?php

namespace App\Services;

use App\Helpers\RatingHelper;
use App\Models\Backtest;
use App\Support\BacktestOrigin;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Collection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Historial de backtests (una sola vista, RQ-01.4 unificado en p55): backtests de todas las estrategias o de una,
 * con su estado en Paper. Filtros en SQL. Orden reciente en SQL; por calificación o Trades/mes (dependen de métricas
 * JSON) se ordena en PHP sobre TODO el conjunto filtrado (tope MAX_SORTED) y luego se pagina.
 * Cada página se enriquece con DOS consultas agregadas (configs y trades Paper), sin N+1.
 *
 * Estado en Paper de un backtest: «active» si alguna de sus configs está activa, «stopped» si tiene configs y
 * ninguna activa, «none» si no tiene configs.
 */
class SavedBacktests
{
    public const PER_PAGE = 50;
    public const PAPER = ['active' => 'Operando', 'stopped' => 'Detenido', 'none' => 'Sin implementar'];
    public const ORIGINS = ['search' => 'Búsqueda', 'manual' => 'Manual', 'unknown' => 'No registrado'];
    public const SORTS = ['recent', 'rating', 'tpm'];
    /** Tope de filas para ordenar en PHP (hoy hay ~30 backtests; el tope evita cargar sin límite). */
    public const MAX_SORTED = 2000;

    /** Filtros saneados desde la petición (valores fuera de lista = sin filtro). */
    public static function filters(array $in): array
    {
        $symbol = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($in['symbol'] ?? '')));

        return [
            'strategy' => ctype_digit((string) ($in['strategy'] ?? '')) ? (int) $in['strategy'] : null,
            'paper'    => array_key_exists($in['paper'] ?? '', self::PAPER) ? $in['paper'] : null,
            'origin'   => array_key_exists($in['origin'] ?? '', self::ORIGINS) ? $in['origin'] : null,
            'symbol'   => $symbol !== '' ? substr($symbol, 0, 20) : null,
            'sort'     => in_array($in['sort'] ?? '', self::SORTS, true) ? $in['sort'] : 'recent',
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

    public function page(array $f, int $page = 1): LengthAwarePaginator
    {
        $page = max(1, $page);
        if ($f['sort'] === 'recent') {
            $p = $this->query($f)->paginate(self::PER_PAGE, ['*'], 'page', $page)->withQueryString();

            return $p->setCollection($this->enrich($p->getCollection()));
        }
        $key = $f['sort'] === 'rating' ? 'rating' : 'tpm_sort';
        $all = $this->enrich($this->query($f)->limit(self::MAX_SORTED)->get())->sortByDesc($key)->values();

        return (new Paginator($all->forPage($page, self::PER_PAGE)->values(), $all->count(), self::PER_PAGE, $page,
            ['path' => Paginator::resolveCurrentPath(), 'pageName' => 'page']))->withQueryString();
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

        return $backtests->map(function (Backtest $b) use ($byBacktest, $trades, $runs, $gone) {
            $cfgs = $byBacktest->get($b->id, collect());
            $active = $cfgs->where('active', true);
            $m = $b->metrics ?? [];
            $cp = $b->config_params ?? [];
            $n = self::normalized($m);
            $symbols = $b->symbols ?? [];
            $tpm = collect($symbols)->mapWithKeys(fn ($s) => [$s => StrategyConfigSync::tradesPerMonth($m, $cp,
                (int) $b->months, (string) $s, count($symbols))]);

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
                'rating'      => self::rating($m),
                'wr'          => $n['wr'],
                'sharpe'      => (float) ($m['sharpe_ratio'] ?? 0),
                'ret_month'   => $n['ret'],
                'consist'     => $n['consist'],
                'pf'          => (float) ($m['profit_factor'] ?? 0),
                'trades'      => (int) ($m['total_trades'] ?? 0),
                'ret_total'   => (float) ($m['total_return_pct'] ?? 0),
                'params'      => ['sl' => $cp['sl_pct'] ?? null, 'tp' => $cp['tp_pct'] ?? null, 'be' => $cp['be_pct'] ?? null,
                                  // D-45: cómo se calcula cada nivel (fijo «1.5%» o automático «ATR ×2 (0.8–5%)»)
                                  'sl_label' => \App\Support\LevelsLabel::sl($cp), 'tp_label' => \App\Support\LevelsLabel::tp($cp),
                                  'be_label' => \App\Support\LevelsLabel::be($cp), 'auto' => \App\Support\LevelsLabel::isAuto($cp),
                                  'dur' => $cp['max_duration'] ?? null, 'risk' => $cp['risk_per_trade_pct'] ?? null],
                'tpm'         => $tpm->all(),
                'tpm_sort'    => $tpm->filter(fn ($v) => $v !== null)->sum(),
                'paper'       => $active->isNotEmpty() ? 'active' : ($cfgs->isNotEmpty() ? 'stopped' : 'none'),
                'config_ids'  => ($active->isNotEmpty() ? $active : $cfgs)->pluck('id')->all(),
                // p144 (D-85): monedas operando en Paper => ¿es la preferida de su moneda para Real?
                'preferred'   => $active->mapWithKeys(fn ($c) => [$c->symbol => (bool) $c->preferred])->all(),
                'paper_n'     => (int) $cfgs->sum(fn ($c) => $trades[$c->id]->n ?? 0),
                'paper_pnl'   => round((float) $cfgs->sum(fn ($c) => $trades[$c->id]->pnl_pct ?? 0), 2),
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
