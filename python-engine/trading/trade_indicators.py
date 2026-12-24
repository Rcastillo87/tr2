"""
p198 (D-123): indicadores de la estrategia para la gráfica de una operación (Paper o Real). SOLO LECTURA.
Se calculan con el código y los parámetros congelados en la operación (config_snapshot) y las velas CERRADAS de su
temporalidad, con el mismo constructor que backtest, Paper y Real. Cada columna numérica que la estrategia agrega a las
velas es un indicador: así sirve para cualquier estrategia. Las que se mueven con el precio (medias, VWAP, bandas) van
sobre las velas; las demás (RSI, ADX…), abajo. Sin explicaciones: solo los valores que vio la estrategia.
"""
from __future__ import annotations

import json
import math

import numpy as np
import pandas as pd

from backtesting.lookahead import SKIP_COLS

WARMUP = 500        # velas antes de la entrada: las que cargan Paper y Real para decidir
BEFORE = 45         # las que muestra la gráfica antes de la entrada (App\Services\TradeChart::BEFORE)
AFTER = 30          # y después de la salida
MAX_BARS = 2100     # tope de velas a calcular (WARMUP + TradeChart::MAX_BARS + margen)
MAX_COLS = 12
SIGNAL_BACK = 3     # velas hacia atrás donde se busca la señal (la orden pudo salir unos minutos después)

NAMES = {'vwap': 'VWAP', 'rsi': 'RSI', 'adx': 'ADX', 'atr': 'ATR', 'macd': 'MACD', 'cci': 'CCI', 'mfi': 'MFI', 'obv': 'OBV',
         'ema': 'Media exp.', 'sma': 'Media', 'wma': 'Media pond.', 'ma': 'Media', 'hma': 'Media Hull', 'bb': '',
         'mid': 'media', 'middle': 'media', 'up': 'banda alta', 'upper': 'banda alta', 'lo': 'banda baja', 'lower': 'banda baja',
         'low': 'mínimo', 'high': 'máximo',
         'fast': 'rápida', 'slow': 'lenta', 'signal': 'señal', 'hist': 'histograma', 'vol': 'volumen', 'volume': 'volumen',
         'trend': 'tendencia', 'width': 'ancho', 'std': 'desviación', 'sd': 'desviación', 'avg': 'promedio', 'mean': 'promedio'}

# Osciladores y medidas: abajo aunque su número se parezca al precio (un RSI de 40 en una moneda de 38 dólares)
NOT_PRICE = {'rsi', 'adx', 'atr', 'macd', 'cci', 'mfi', 'obv', 'stoch', 'di', 'vol', 'volume', 'width', 'std', 'sd', 'hist', 'pct', 'ratio',
             'slope', 'z', 'zscore', 'score', 'dist', 'roc', 'mom', 'momentum', 'bars', 'count', 'strength'}


def label(col: str) -> str:
    """Nombre para la pantalla: 'ema_fast' → 'Media exp. rápida'. Lo que no se conoce queda como está en la estrategia."""
    parts = [w for w in str(col).split('_') if w]
    if len(parts) > 1 and len(parts[0]) <= 2 and parts[0].lower() not in NAMES and parts[1].lower() in NAMES:
        parts = parts[1:]   # prefijo propio de la estrategia: 'rc_up' → 'Banda alta'
    text = ' '.join(w for w in (NAMES.get(w.lower(), w) for w in parts) if w) or str(col)
    return text[0].upper() + text[1:]


def columns(df: pd.DataFrame, shown: pd.Series) -> list[dict]:
    """Indicadores de la estrategia: [{'key', 'label', 'pane': 'price' | 'sub'}]. `shown`: velas que se ven en la gráfica."""
    close = pd.to_numeric(df['close'], errors='coerce')
    out = []
    for col in df.columns:
        if col in SKIP_COLS or str(col).startswith(('signal', '_')) or df[col].dtype == bool:
            continue
        v = pd.to_numeric(df[col], errors='coerce').replace([np.inf, -np.inf], np.nan) if df[col].dtype != object else None
        if v is None or pd.api.types.is_datetime64_any_dtype(df[col]):
            continue
        s = v[shown].dropna()
        if len(s) < max(3, int(shown.sum() * 0.2)) or s.nunique() <= 2:   # vacía, constante o marca de sí / no
            continue
        near = ((s / close[s.index]) - 1).abs() < 0.35
        price = near.mean() >= 0.9 and not NOT_PRICE & set(str(col).lower().replace('%', '_pct').split('_'))
        out.append({'key': str(col), 'label': label(col), 'pane': 'price' if price else 'sub'})
    out.sort(key=lambda c: c['pane'] != 'price')
    return out[:MAX_COLS]


def _clean(v) -> float | None:
    v = float(v)
    return float(f'{v:.8g}') if math.isfinite(v) else None


def compute(params: dict, df: pd.DataFrame, side: str, entry: int, step: int) -> dict:
    """Puro. `df`: velas cerradas en orden, con time; `entry`: segundos de la entrada; `step`: segundos de la vela."""
    from backtesting.strategies.loader import build_strategy
    st = build_strategy(params)
    st.params = params
    raw = st.generate_signals(st.prepare(df.copy())).reset_index(drop=True)
    t = (pd.to_datetime(raw['time'], utc=True) - pd.Timestamp('1970-01-01', tz='UTC')) // pd.Timedelta(seconds=1)
    shown = t >= entry - (entry % step) - BEFORE * step
    cols = columns(raw, shown)
    for c in cols:
        c['values'] = [[int(a), x] for a, b in zip(t[shown], raw.loc[shown, c['key']]) if (x := _clean(b)) is not None]
    # la vela de la señal: la última cerrada al entrar, o una de las SIGNAL_BACK anteriores
    before = raw.index[t + step <= entry + 1]
    if not len(before):
        return {'cols': cols, 'signal': None}
    want = 1 if side != 'short' else -1
    sig = pd.to_numeric(raw.get('signal', pd.Series(0, index=raw.index)), errors='coerce').fillna(0)
    at = next((i for i in list(before[::-1])[:SIGNAL_BACK] if int(sig[i]) == want), None)
    i = before[-1] if at is None else at
    return {'cols': cols, 'signal': {
        'time': int(t[i]), 'found': at is not None, 'close': _clean(raw.at[i, 'close']),
        'values': [[c['label'], c['pane'], _clean(raw.at[i, c['key']])] for c in cols]}}


def snapshot_params(trade: dict) -> dict:
    """Parámetros congelados al abrir. Sin el código guardado (operaciones viejas), el de su configuración."""
    p = trade.get('config_snapshot')
    p = json.loads(p) if isinstance(p, str) else dict(p or {})
    if not (p.get('strategy_code') or '').strip():
        p['strategy_code'] = trade.get('live_code') or ''
    return {**p, 'symbol': trade['symbol'], 'interval': str(trade['interval'])}
