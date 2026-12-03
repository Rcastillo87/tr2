"""
Estrategias portadas de Freqtrade (p134): BinHV45 (15 m) e Ichimoku (docs/estrategias). Señales esperadas en series
sintéticas, sin mirar al futuro (la señal de la vela t es la misma con datos hasta t que con toda la serie), Paper
(últimas 500 velas) ≈ backtest, filtro de 30 m solo con velas ya cerradas, fechas en µs/ns/con zona horaria, solo largos
y parámetros inválidos. La paridad exacta con Freqtrade (TA-Lib + technical) se comprobó aparte en local.
Uso: cd python-engine && venv/bin/python ../tests/Forensic/binhv45_ichimoku_test.py
"""
import os, sys, json
sys.path.insert(0, os.getcwd())
import numpy as np, pandas as pd
from backtesting.strategies.loader import build_strategy
D = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', 'docs', 'estrategias') + os.sep
fails = 0
def check(name, ok, d=''):
    global fails; fails += 0 if ok else 1; print(('PASS ' if ok else 'FAIL ') + name + (f'  -> {d}' if d != '' else ''))

def frame(close, minutes, seed=1, start='2025-01-01'):
    close = np.asarray(close, float); n = len(close); r = np.random.default_rng(seed)
    op = np.r_[close[0], close[:-1]]
    hi = np.maximum(op, close) * (1 + r.uniform(0, 0.002, n)); lo = np.minimum(op, close) * (1 - r.uniform(0, 0.002, n))
    return pd.DataFrame({'time': pd.date_range(start, periods=n, freq=f'{minutes}min'), 'open': op, 'high': hi,
                         'low': lo, 'close': close, 'volume': r.uniform(900, 1100, n)})

def sig(P, df):
    s = build_strategy(P); return s.generate_signals(s.prepare(df))['signal'].to_numpy()

def prefix_bad(P, df, idxs):
    full = sig(P, df); return [t for t in idxs if sig(P, df.iloc[:t + 1])[-1] != full[t]]

def window_agree(P, df, idxs):
    full = sig(P, df); same = [sig(P, df.iloc[max(0, t - 499):t + 1])[-1] == full[t] for t in idxs]
    return sum(same) / len(same)

def noisy(n, minutes, seed, vol=0.006, crash_p=0.02):
    r = np.random.default_rng(seed)
    ret = r.normal(0, vol, n) + np.where(r.random(n) < crash_p, r.normal(-0.025, 0.01, n), 0)
    c = 100 * np.exp(np.cumsum(ret)); d = frame(c, minutes, seed)
    d['low'] = np.where(r.random(n) < 0.5, np.minimum(d['low'], d['close']), d['low'])
    return d

# ---------------- BinHV45 ----------------
B = dict(json.load(open(D + 'binhv45.config.json')), strategy_code=open(D + 'binhv45.py').read(), interval='15')
# subida suave y luego UNA vela de pánico que cierra en su mínimo bajo la banda inferior
c = 100 * np.exp(np.cumsum(np.full(400, 0.0004)))
c = np.r_[c, c[-1] * 0.97]
df = frame(c, 15); df.loc[400, 'low'] = df.loc[400, 'close'] * 0.9995
s = sig(B, df)
check('H1: la vela de pánico bajo la banda (en subida) da UNA entrada', s[400] == 1 and (s == 1).sum() == 1, list(np.nonzero(s)[0]))
# la misma vela después de una caída sostenida en 30 m: el filtro de tendencia la bloquea
d2 = 100 * np.exp(np.cumsum(np.full(400, -0.0012)))
d2 = np.r_[d2, d2[-1] * 0.97]
df2 = frame(d2, 15); df2.loc[400, 'low'] = df2.loc[400, 'close'] * 0.9995
s2 = sig(B, df2); s2off = sig(dict(B, trend_filter=False), df2)
check('H2: con caída en curso en 30 m el filtro bloquea; sin filtro entra', s2[400] == 0 and s2off[400] == 1, (s2[400], s2off[400]))
st = build_strategy(B); p = st.prepare(df2)
check('H3: en caída sostenida el filtro de 30 m marca 1', p['in_downtrend'].iloc[-1] == 1, p['in_downtrend'].iloc[-1])
# el filtro usa SOLO velas de 30 m cerradas: la vela de 15 m que abre una de 30 m usa la de 30 m anterior
z = frame(100 * np.exp(np.cumsum(np.full(240, -0.0012))), 15); z.loc[239, 'close'] = z.loc[238, 'close'] * 1.08
pz = build_strategy(B).prepare(z)
check('H4: filtro de 30 m sin mirar la vela de 30 m abierta (prefijo = serie completa)',
      pz['in_downtrend'].iloc[238] == build_strategy(B).prepare(z.iloc[:239])['in_downtrend'].iloc[-1]
      and pz['in_downtrend'].iloc[236] == 1, (pz['in_downtrend'].iloc[235:240].tolist()))
dn = noisy(3000, 15, 3)
bad = prefix_bad(B, dn, list(range(2000, 3000, 7)) + list(np.nonzero(sig(B, dn))[0]))
check('H5: sin mirar al futuro: señal en t igual con datos hasta t que con toda la serie', bad == [], bad[:5])
idx = sorted(set(list(range(1000, 3000, 9)) + list(np.nonzero(sig(B, dn))[0][np.nonzero(sig(B, dn))[0] > 600])))
ag = window_agree(B, dn, idx)
check('H6: Paper (últimas 500 velas) = backtest en >= 99 % de las velas (EMA/RSI parten distinto)', ag >= 0.99, round(ag, 4))
ref = sig(B, dn)
for name, conv in (('µs', 'datetime64[us]'), ('ns', 'datetime64[ns]')):
    dd = dn.copy(); dd['time'] = dd['time'].astype(conv)
    check(f'H7: fechas en {name}: mismas señales', (sig(B, dd) == ref).all())
dd = dn.copy(); dd['time'] = dd['time'].dt.tz_localize('UTC')
check('H8: fechas con zona horaria UTC: mismas señales', (sig(B, dd) == ref).all())
check('H9: el filtro de 30 m sí actúa en la serie ruidosa (no queda siempre en 0)',
      0 < build_strategy(B).prepare(dn)['in_downtrend'].mean() < 1)
s60 = sig(dict(B, interval='60'), noisy(1500, 60, 4, 0.012))
check('H10: en 1 h funciona (el filtro usa la propia vela) y nunca da -1', (s60 >= 0).all())
sb = build_strategy(dict(B, allow_short=True))
check('H11: solo largos aunque la config pida cortos', sb.allow_short is False and (ref >= 0).all() and (ref == 1).sum() > 0)
def ref_binhv45(d):
    """Referencia independiente escrita como Freqtrade: velas de 30 m por resample, merge con date + 30m - 15m."""
    def ema(x, n):
        o = np.full(len(x), np.nan); o[n - 1] = x[:n].mean()
        for i in range(n, len(x)): o[i] = 2 / (n + 1) * x[i] + (1 - 2 / (n + 1)) * o[i - 1]
        return o
    def rsi(x, n=14):
        o = np.full(len(x), np.nan); dl = np.diff(x); u, w = np.clip(dl, 0, None), np.clip(-dl, 0, None)
        au, ad = u[:n].mean(), w[:n].mean(); o[n] = 100 - 100 / (1 + au / ad)
        for i in range(n + 1, len(x)):
            au = (au * (n - 1) + u[i - 1]) / n; ad = (ad * (n - 1) + w[i - 1]) / n; o[i] = 100 - 100 / (1 + au / ad)
        return o
    c = d['close']; m = c.rolling(40).mean(); lower = m - 2 * c.rolling(40).std(ddof=0); delta = (m - lower).abs()
    inf = d.set_index('time').resample('30min', label='left', closed='left').agg({'close': 'last'}).dropna().reset_index()
    x = inf['close'].to_numpy(); e20, e50, r = ema(x, 20), ema(x, 50), rsi(x)
    with np.errstate(invalid='ignore'):
        inf['dt'] = ((x < e20) & (e20 < e50) & (r < 45)).astype(int)
    inf['dm'] = inf['time'] + pd.Timedelta('15min')
    dt = pd.merge_asof(d[['time']], inf[['dm', 'dt']], left_on='time', right_on='dm', direction='backward')['dt']
    e = ((dt == 0) & (delta > 0) & (lower.shift(1) > 0) & (delta > c * 0.007) & ((c - c.shift(1)).abs() > c * 0.0175)
         & ((c - d['low']).abs() < delta * 0.25) & (c < lower.shift(1)) & (c <= c.shift(1))
         & (d['volume'] < d['volume'].rolling(30).mean().shift(1) * 20) & (d['volume'] > 0))
    return e.astype(int).to_numpy()
tot = 0; diffs = []
for sd, vol, cp in ((20, 0.006, 0.02), (21, 0.01, 0.03), (22, 0.004, 0.05), (23, 0.01, 0.03)):
    dr = noisy(4000, 15, sd, vol, cp); dr['volume'] = np.where(np.arange(4000) % 97 == 0, dr['volume'] * 40, dr['volume'])
    a, b = sig(B, dr), ref_binhv45(dr); tot += int(b.sum()); diffs += list(np.nonzero(a != b)[0])
check('H13: mismas entradas que la referencia escrita como Freqtrade (banda anterior, 30 m cerrada, volumen)',
      diffs == [] and tot >= 10, (tot, diffs[:5]))
try:
    build_strategy(dict(B, bb_period=1)); check('H12: parámetros inválidos -> error claro', False)
except ValueError as ex:
    check('H12: parámetros inválidos -> error claro', 'BinHV45' in str(ex))

# ---------------- Ichimoku ----------------
I = dict(json.load(open(D + 'ichimoku.config.json')), strategy_code=open(D + 'ichimoku.py').read(), interval='60')
ru = np.random.default_rng(5)                                          # baja y luego sube con ruido (RSI < 70)
up = 100 * np.exp(np.cumsum(np.r_[ru.normal(-0.0005, 0.004, 300), ru.normal(0.002, 0.008, 150)]))
si = sig(I, frame(up, 60))
first = int(np.nonzero(si == 1)[0][0]) if (si == 1).any() else None
check('I1: la subida sobre la nube da entrada', first is not None and first > 300, first)
dn_i = np.r_[up, up[-1] * np.exp(np.cumsum(np.full(120, -0.006)))]
sd = sig(I, frame(dn_i, 60))
check('I2: al girar a la baja da salida -1 (nunca un corto)', (sd[len(up):] == -1).any() and sd.min() == -1)
sc = sig(dict(I, entry_mode='cross'), frame(up, 60)); ss = sig(I, frame(up, 60))
check("I3: entry_mode 'cross' entra solo en la primera vela; 'state' en cada vela que cumple",
      (sc == 1).sum() >= 1 and (sc == 1).sum() < (ss == 1).sum() and np.nonzero(sc == 1)[0][0] == np.nonzero(ss == 1)[0][0])
pi = build_strategy(I).prepare(frame(up, 60)); k = 400
hi, lo = pi['high'], pi['low']; j = k - 29
exp_a = ((hi.iloc[j - 19:j + 1].max() + lo.iloc[j - 19:j + 1].min()) / 2 + (hi.iloc[j - 59:j + 1].max() + lo.iloc[j - 59:j + 1].min()) / 2) / 2
check('I4: la nube A de hoy es la de hace displacement-1 velas (calculada en el pasado)', abs(pi['senkou_a'].iloc[k] - exp_a) < 1e-9)
ni = noisy(1500, 60, 9, 0.01, 0)
bad = prefix_bad(I, ni, list(range(300, 1500, 5)))
check('I5: sin mirar al futuro: señal en t igual con datos hasta t que con toda la serie', bad == [], bad[:5])
ag = window_agree(I, ni, list(range(600, 1500, 3)))
check('I6: Paper (últimas 500 velas) = backtest en >= 99 % de las velas (solo el RSI parte distinto)', ag >= 0.99, round(ag, 4))
check('I7: solo largos aunque la config pida cortos', build_strategy(dict(I, allow_short=True)).allow_short is False)
for bad_p in (dict(entry_mode='x'), dict(rsi_max=0), dict(senkou_b_period=430, displacement=30)):
    try:
        build_strategy(dict(I, **bad_p)); check(f'I8: parámetros inválidos {bad_p} -> error', False)
    except ValueError as ex:
        check(f'I8: parámetros inválidos {bad_p} -> error', 'Ichimoku' in str(ex))
cfg = json.load(open(D + 'ichimoku.config.json'))
check('I9: la config trae exit_on_opposite=true (la señal -1 cierra el largo)', cfg.get('exit_on_opposite') is True)

print('RESULTADO:', 'TODO OK' if fails == 0 else f'{fails} FALLO(S)')
sys.exit(1 if fails else 0)
