"""
Métricas de evaluación para Backtesting y Paper Trading V2
"""

import numpy as np
import pandas as pd

END_OF_DATA = 'end_of_data'


def counted_trades(trades: list[dict]) -> list[dict]:
    """Trades que cuentan en las métricas: todos menos la posición que seguía abierta al final del rango
    (exit_reason 'end_of_data'). Decisión del dueño D-35 (19-nov): se muestra, marcada, pero no suma."""
    return [t for t in trades if t.get('exit_reason') != END_OF_DATA]


def r_stats(trades: list[dict], risk_pct: float) -> dict | None:
    """p209 (D-136): resultado por operación en veces lo arriesgado (R = % del saldo al abrir ÷ riesgo por operación): n, avg, sd y flat
    (cuánto se mueve si dejara de ganar: los aciertos achicados hasta promedio cero, las pérdidas enteras). None sin operaciones."""
    rs = np.array([t['pnl_pct'] for t in counted_trades(trades)], dtype=float) / float(risk_pct or 1.0)
    if not len(rs):
        return None
    up, down = rs[rs > 0].sum(), -rs[rs <= 0].sum()
    flat = np.where(rs > 0, rs * (min(1.0, down / up) if up > 0 else 1.0), rs)
    return {'n': len(rs), 'avg': round(float(rs.mean()), 4), 'sd': round(float(rs.std()), 4), 'flat': round(float(np.sqrt((flat ** 2).mean())), 4)}


def calculate_metrics(trades: list[dict], initial_balance: float = 10000.0) -> dict:
    """
    Calcula métricas de rendimiento a partir de una lista de trades cerrados (sin el 'end_of_data': D-35).

    Cada trade debe tener al menos:
        - pnl (float)        -> ganancia/pérdida en moneda
        - pnl_pct (float)    -> ganancia/pérdida en %
        - regime (str)       -> régimen de mercado al momento de entrada
    """

    trades = counted_trades(trades)
    if not trades:
        return _empty_metrics()

    # p200: con arreglos de numpy (la búsqueda llama a esto miles de veces); mismos números que con pandas
    # (tests/Forensic/reference/metrics_ref.py)
    pnl = np.array([t['pnl'] for t in trades], dtype=float)
    win = pnl > 0
    wins, losses = pnl[win], pnl[~win]
    total_trades = len(pnl)

    win_rate = len(wins) / total_trades * 100
    gross_profit = wins.sum()
    gross_loss   = abs(losses.sum())
    profit_factor = (gross_profit / gross_loss) if gross_loss > 0 else float('inf') if gross_profit > 0 else 0.0
    avg_win  = wins.mean() if len(wins) else 0.0
    avg_loss = losses.mean() if len(losses) else 0.0

    # Promedios en % reales (relativos al balance en el momento del trade),
    # para no confundir con el monto absoluto en USDT (que crece por compounding)
    avg_win_pct = avg_loss_pct = 0.0
    if 'pnl_pct' in trades[0]:
        pct = np.array([t['pnl_pct'] for t in trades], dtype=float)
        avg_win_pct  = pct[win].mean() if len(wins) else 0.0
        avg_loss_pct = pct[~win].mean() if len(losses) else 0.0

    # Expectancy: ganancia promedio esperada por operación
    expectancy = pnl.mean()

    # Equity curve para Sharpe y Drawdown
    equity = np.concatenate([[float(initial_balance)], initial_balance + np.cumsum(pnl)])
    sharpe_ratio = _daily_sharpe(trades, pnl, initial_balance)

    # Max Drawdown
    running_max = np.maximum.accumulate(equity)
    max_drawdown = abs(((equity - running_max) / running_max * 100).min())

    # Win rate por régimen (si está disponible)
    win_rate_by_regime = {}
    regimes = [t.get('regime') for t in trades]
    for regime in dict.fromkeys(r for r in regimes if r is not None):
        mask = np.array([r == regime for r in regimes])
        n, w = int(mask.sum()), int((mask & win).sum())
        win_rate_by_regime[regime] = {"trades": n, "win_rate": round(w / n * 100, 2), "pnl": round(float(pnl[mask].sum()), 2)}

    final_balance = float(equity[-1])
    total_return_pct = (final_balance - initial_balance) / initial_balance * 100

    return {
        "total_trades":      total_trades,
        "winning_trades":    len(wins),
        "losing_trades":     len(losses),
        "win_rate":          round(win_rate, 2),
        "profit_factor":     round(profit_factor, 2) if profit_factor != float('inf') else None,
        "avg_win":           round(float(avg_win), 2),
        "avg_loss":          round(float(avg_loss), 2),
        "avg_win_pct":       round(float(avg_win_pct), 2),
        "avg_loss_pct":      round(float(avg_loss_pct), 2),
        "expectancy":        round(float(expectancy), 2),
        "sharpe_ratio":      round(float(sharpe_ratio), 2),
        "max_drawdown_pct":  round(float(max_drawdown), 2),
        "total_pnl":         round(float(pnl.sum()), 2),
        "total_funding":     round(sum(float(t.get('funding') or 0.0) for t in trades), 2),  # + = pagado
        "gross_profit":      round(float(gross_profit), 4),   # para el PF combinado de varios símbolos
        "gross_loss":        round(float(gross_loss), 4),
        "total_return_pct":  round(float(total_return_pct), 2),
        "initial_balance":   initial_balance,
        "final_balance":     round(final_balance, 2),
        "win_rate_by_regime": win_rate_by_regime,
    }


def _daily_sharpe(trades: list[dict], pnl: np.ndarray, initial_balance: float) -> float:
    """
    Sharpe con retornos PERIODICOS (diarios), no por trade: anualizar por trade con sqrt(252) asume un trade por dia
    habil, lo cual infla el Sharpe ~2-3x cuando hay pocos trades por anio. Cuentan todos los días del período (los días
    sin cierres, 0 %): sin esto solo veía días con operaciones y salía inflado.
    """
    if len(trades) < 2 or 'exit_time' not in trades[0]:
        return 0.0
    try:
        times = [t['exit_time'] for t in trades]
        if not all(hasattr(x, 'toordinal') for x in times):
            times = list(pd.to_datetime(pd.Series(times)))
        days = np.array([x.toordinal() for x in times])
        daily = np.bincount(days - days.min(), weights=pnl)
        if len(daily) < 2:
            return 0.0
        equity_prev = initial_balance + np.concatenate([[0.0], np.cumsum(daily)[:-1]])
        returns = daily / equity_prev
        std = returns.std(ddof=1)
        return float(np.clip(returns.mean() / std * np.sqrt(365), -100, 100)) if std > 1e-8 else 0.0
    except Exception:
        return 0.0


def _empty_metrics() -> dict:
    return {
        "total_trades": 0,
        "winning_trades": 0,
        "losing_trades": 0,
        "win_rate": 0.0,
        "profit_factor": None,
        "avg_win": 0.0,
        "avg_loss": 0.0,
        "avg_win_pct": 0.0,
        "avg_loss_pct": 0.0,
        "expectancy": 0.0,
        "sharpe_ratio": 0.0,
        "max_drawdown_pct": 0.0,
        "total_pnl": 0.0,
        "total_funding": 0.0,
        "total_return_pct": 0.0,
        "initial_balance": 0.0,
        "final_balance": 0.0,
        "win_rate_by_regime": {},
    }
