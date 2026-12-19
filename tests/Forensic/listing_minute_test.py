"""
p166 (dueño 19-dic, D-100): backtests confiables con velas de 1 minuto.
L1 moneda nueva (HYPE: H4 desde las 12:00, 1m desde las 12:55): se opera desde la primera vela con 1m; no si ya cubren,
   si el recorte pasa de 7 días, si falta el final o hay huecos
L2 load_backtest_data: moneda nueva → 1m desde ahí y trade_from, sin «NO CONFIABLE»; sin 1m → vela grande marcada y
   aviso «NO CONFIABLE» en el Log de Errores; historia completa → igual que antes (sin trade_from)
L3 _simulate: no opera antes de trade_from; la vela grande es problema de calidad (no lista para Paper)
L4 la búsqueda no prueba lo que no tiene velas de 1m completas y avisa en su registro
Sin base de datos. Uso: cd python-engine && venv/bin/python ../tests/Forensic/listing_minute_test.py
"""
import asyncio
import os
import sys
from datetime import datetime, timedelta, timezone

sys.path.insert(0, os.getcwd())

import numpy as np  # noqa: E402
import pandas as pd  # noqa: E402

import api.v1.backtest as api  # noqa: E402
from collectors.broker_resolver import SourceCoverage  # noqa: E402

fails = 0


def check(name, ok, detail=''):
    global fails
    fails += 0 if ok else 1
    print(('PASS ' if ok else 'FAIL ') + name + (f'  -> {detail}' if detail != '' else ''))


UTC = timezone.utc
H4, M1 = timedelta(hours=4), timedelta(minutes=1)
L0 = datetime(2024, 12, 5, 12, 0, tzinfo=UTC)          # primera vela H4 de la moneda
END = datetime(2025, 1, 31, tzinfo=UTC)
START = datetime(2024, 12, 1, tzinfo=UTC)              # lo pedido (antes de que cotizara)
times = pd.date_range(L0, END - H4, freq='4h', tz='UTC')


def src(first, last=END - M1, bars=None, interval='1'):
    step = M1 if interval == '1' else H4
    n = bars if bars is not None else int((last + step - first) / step)
    return SourceCoverage('bybit', 'HYPEUSDT', interval, START, END, first, last, n)


# ── L1: función pura ──
f = api.listing_trade_from
s55 = src(L0 + timedelta(minutes=55))
check('L1a HYPE: 1m desde las 12:55 → se opera desde la vela H4 de las 16:00', f(times, L0, END, s55) == L0 + H4, f(times, L0, END, s55))
check('L1b si las velas de 1m ya cubren desde el inicio (también con 1 minuto de tolerancia): no se recorta',
      f(times, L0, END, src(L0)) is None and f(times, L0, END, src(L0 + M1)) is None)
check('L1c recorte de más de 7 días: no (queda vela grande y se avisa)', f(times, L0, END, src(L0 + timedelta(days=8))) is None)
check('L1d con 7 días exactos de recorte se acepta (la vela de 1m empieza a la hora de una vela H4)',
      f(times, L0, END, src(L0 + timedelta(days=7))) == L0 + timedelta(days=7))
check('L1e si al 1m le falta el final: no', f(times, L0, END, src(L0 + timedelta(minutes=55), last=END - timedelta(days=3))) is None)
check('L1f con huecos (completitud baja): no', f(times, L0, END, src(L0 + timedelta(minutes=55), bars=1000)) is None)
check('L1g sin velas de 1m: no', f(times, L0, END, None) is None)
check('L1h tope del recorte: 7 días', api.MAX_LISTING_TRIM == timedelta(days=7))

# ── L2: load_backtest_data con fuentes falsas ──
main_df = pd.DataFrame({'time': times, 'open': 1.0, 'high': 1.01, 'low': 0.99, 'close': 1.0, 'volume': 1.0})


async def load_with(minute_first, minute_last=END - M1, main=main_df):
    msrc = src(minute_first, minute_last) if minute_first is not None else None
    loaded = {}

    async def _resolve(pool, symbol, interval, a, b):
        if interval == '240':
            return SourceCoverage('bybit', symbol, '240', a, b, main['time'].iloc[0].to_pydatetime(),
                                  main['time'].iloc[-1].to_pydatetime(), len(main))
        return msrc if interval == '1' else None

    async def _load(pool, symbol, interval, broker, a, b):
        if interval == '1':
            loaded['1m_from'] = a
            t = pd.date_range(max(a, minute_first), min(b, minute_last + M1) - M1, freq='1min', tz='UTC')
            return pd.DataFrame({'time': t, 'open': 1.0, 'high': 1.0, 'low': 1.0, 'close': 1.0, 'volume': 1.0})
        return main

    async def _funding(*a, **k):
        from collectors.funding_collector import FundingData
        return FundingData('HYPEUSDT', np.array([], dtype='datetime64[ns]'), np.array([], dtype=float), START, END), []

    api.resolve_backtest_source, api.load_ohlcv, api.load_funding = _resolve, _load, _funding
    d = await api.load_backtest_data(None, 'HYPEUSDT', '240', START, END, macro=False)
    return d, loaded


d, ld = asyncio.run(load_with(L0 + timedelta(minutes=55)))
check('L2a moneda nueva: carga 1m desde la primera vela operable y marca trade_from',
      d.minute_df is not None and d.trade_from == L0 + H4 and ld.get('1m_from') == L0 + H4, (d.trade_from, ld))
check('L2b moneda nueva: sin «NO CONFIABLE» y sin marca de vela grande',
      not d.coarse_exits and not any('NO CONFIABLE' in w for w in d.warnings), d.warnings)
d2, _ = asyncio.run(load_with(None))
check('L2c sin velas de 1m: vela grande marcada y aviso «NO CONFIABLE» en el Log de Errores',
      d2.minute_df is None and d2.coarse_exits and d2.trade_from is None
      and any(w.startswith('NO CONFIABLE: velas de 1 minuto de HYPEUSDT') and 'puede salir optimista' in w for w in d2.warnings),
      d2.warnings)
d3, _ = asyncio.run(load_with(L0 + timedelta(days=10)))
check('L2d recorte de más de 7 días: vela grande y «NO CONFIABLE»', d3.coarse_exits and d3.minute_df is None)
full = main_df.copy()
full_times = pd.date_range(START - 500 * H4, END - H4, freq='4h', tz='UTC')
full = pd.DataFrame({'time': full_times, 'open': 1.0, 'high': 1.01, 'low': 0.99, 'close': 1.0, 'volume': 1.0})
d4, ld4 = asyncio.run(load_with(START - 600 * H4, main=full))
check('L2e moneda con historia completa: igual que antes (1m desde el inicio, sin trade_from ni aviso)',
      d4.minute_df is not None and d4.trade_from is None and not d4.coarse_exits and ld4.get('1m_from') == START
      and not any('NO CONFIABLE' in w for w in d4.warnings), (d4.trade_from, ld4))

# ── L3: _simulate ──
CODE = ("class S(BaseStrategy):\n    def generate_signals(self, df):\n        df = df.copy()\n"
        "        df['signal'] = 0\n        df.iloc[::6, df.columns.get_loc('signal')] = 1\n        return df\n")
rng = np.random.default_rng(5)
n = len(times)
close = 1 + np.cumsum(rng.normal(0, 0.01, n))
sim_df = pd.DataFrame({'time': times, 'open': np.r_[close[0], close[:-1]], 'high': close * 1.01, 'low': close * 0.99,
                       'close': close, 'volume': 1.0})
req = api.BacktestRequest(strategy='x', strategy_code=CODE, symbol='HYPEUSDT', interval='240', start_date='2024-12-01',
                          end_date='2025-01-30', sl_pct=2.0, tp_pct=4.0, be_pct=99.0, max_duration=0, regime_filter=False,
                          commission_pct=0.055, slippage_pct=0.02, volume_filter=False)
st, en = api.parse_range(req.start_date, req.end_date)
eff = L0 + 5 * H4
r = api._simulate(req, api.BacktestData(df=sim_df, macro_df=None, minute_df=None, warnings=[], coverage={}, trade_from=eff), st, en, [])
first = min(pd.Timestamp(t['entry_time']) for t in r['trades']) if r['trades'] else None
r0 = api._simulate(req, api.BacktestData(df=sim_df, macro_df=None, minute_df=None, warnings=[], coverage={}), st, en, [])
first0 = min(pd.Timestamp(t['entry_time']) for t in r0['trades']) if r0['trades'] else None
check('L3a no se opera antes de trade_from (y sin trade_from se opera desde el inicio)',
      first is not None and first >= pd.Timestamp(eff) and first0 is not None and first0 < pd.Timestamp(eff), (first, first0))
rc = api._simulate(req, api.BacktestData(df=sim_df, macro_df=None, minute_df=None, warnings=[], coverage={}, coarse_exits=True), st, en, [])
check('L3b la vela grande es problema de calidad: no lista para Paper (decide el dueño con el aviso)',
      rc['quality_ok'] is False and any('vela grande' in q for q in rc['quality_reasons']) and rc['ready_for_paper'] is False,
      rc['quality_reasons'])
check('L3c sin vela grande no aparece ese problema', not any('vela grande' in q for q in r0['quality_reasons']))
check('L3d data_quality_issues: el parámetro nuevo es opcional (llamadas viejas siguen igual)',
      api.data_quality_issues(0.02, 0.055, True, []) == [] and api.data_quality_issues(0.02, 0.055, True, [], True) != [])

# ── L4: la búsqueda ──
import cli.param_search as ps  # noqa: E402


async def fake_load(pool, sym, iv, start, end, macro, minute_cache=None, btc_macro=False):
    if sym == 'NOMIN':
        return api.BacktestData(df=main_df, macro_df=None, minute_df=None, warnings=[], coverage={}, coarse_exits=True)
    return api.BacktestData(df=main_df, macro_df=None, minute_df=main_df, warnings=[], coverage={},
                            trade_from=L0 + H4 if sym == 'HYPEUSDT' else None)


orig = ps.load_backtest_data
ps.load_backtest_data = fake_load
logs = []
try:
    asyncio.run(ps._load(None, ['NOMIN', 'HYPEUSDT', 'BTCUSDT'], ['240'], START, END, logs.append))
finally:
    ps.load_backtest_data = orig
check('L4a sin velas de 1m completas: la búsqueda no la prueba y lo dice', ps.DATA.get(('NOMIN', '240')) is None
      and any('NOMIN' in x and 'sin velas de 1m completas: no se prueba' in x for x in logs), logs)
check('L4b moneda nueva: se prueba y el registro dice desde cuándo', ps.DATA.get(('HYPEUSDT', '240')) is not None
      and any('HYPEUSDT' in x and 'primera vela con 1m' in x for x in logs), logs)
check('L4c historia completa: se prueba sin notas', ps.DATA.get(('BTCUSDT', '240')) is not None
      and any(x.strip() == f"BTCUSDT: 240={len(main_df)}" for x in logs), logs)
src_ps = open(ps.__file__, encoding='utf-8').read()
check('L4d la búsqueda opera desde trade_from', 'trade_from=max(start, data.trade_from) if data.trade_from else start' in src_ps)

print(f"\nRESULTADO: {'TODO OK' if fails == 0 else f'{fails} FALLO(S)'}")
sys.exit(1 if fails else 0)
