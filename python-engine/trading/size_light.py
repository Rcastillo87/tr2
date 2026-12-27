"""
p186 (dueño 23-dic, D-115): SEMÁFORO DE TAMAÑO por cuenta de Real.
Antes de cada orden, la cuenta suma el resultado de sus últimas `window` operaciones cerradas, en «veces lo arriesgado»
(R = neto ÷ (tamaño inicial × distancia al SL inicial)): una que tocó el stop vale −1, una que ganó el doble de lo
arriesgado +2. Con la suma:
  ≥ up_r  → el riesgo de la orden × up_mult   (van bien; por defecto ×1,5)
  < 0     → × down_mult                       (van en negativo; por defecto ×0,5)
  en medio → ×1 (riesgo normal)
Mientras la cuenta junta `window` cerradas decide con las últimas WARMUP (p194, D-119); con menos de esas, ×1.
Multiplica el riesgo de la suscripción (el propio si lo tiene, si no el de la configuración). Solo el tamaño de las
órdenes NUEVAS; las abiertas no cambian. Se apaga por cuenta (broker_accounts.size_light_enabled).
Medido el 23-dic (ml_lab/semaforo.py, 2066 operaciones de las 22 configuraciones activas): uno por cuenta mejora
ganancia ÷ caída frente al riesgo fijo en las 99 variantes probadas, en los 10 meses que la prueba no usó para elegir;
uno por configuración no (6 de 99). Con 15 / +2 / ×1,5 / ×0,5: +251 % contra +197 %, caída 11,5 % contra 15,9 %,
diciembre −8,2 % contra −12,6 %. Revisado el 24-dic con una posición por moneda (1695 operaciones): mirar 25 da ganancia ÷
caída 66 contra 46 con 15 y 34 sin semáforo; mirar 5, 50. La misma regla en Laravel: App\\Support\\SizeLight (pruebas: size_light_test.py).
"""

DEFAULTS = {'enabled': True, 'auto': True, 'window': 25, 'up_r': 2.0, 'up_mult': 1.5, 'down_mult': 0.5}
# Rangos válidos (los mismos CHECK de la base y la validación del formulario)
LIMITS = {'window': (5, 100), 'up_r': (0.0, 20.0), 'up_mult': (1.0, 3.0), 'down_mult': (0.1, 1.0)}

WARMUP = 5   # p194: cuántas mira mientras no hay `window` cerradas

# p196 (D-121): en automático, `window` = las operaciones de AUTO_DAYS días según los trades al mes de las suscripciones
# activas (avg_monthly_trades de cada configuración, de su backtest). ONE_PER_COIN: parte que queda con una posición por
# moneda. Las dos salen del estudio del 24-dic: 2070 operaciones → 1695; 25 era lo mejor con ~68 al mes ≈ 11 días.
AUTO_DAYS = 11
ONE_PER_COIN = 0.82
AUTO_RANGE = (5, 40)   # lo que probó el estudio

# Ajustes de la cuenta. size_light_monthly: suma de trades al mes de sus suscripciones activas (una configuración sin el dato
# cuenta como el promedio de las demás); NULL sin suscripciones o sin ningún dato: manda el número de la cuenta.
ACCOUNT_SQL = ("SELECT size_light_enabled, size_light_auto, size_light_window, size_light_up_r, size_light_up_mult, size_light_down_mult,"
               " (SELECT avg(c.avg_monthly_trades) * count(*) FROM real_strategy_subscriptions s"
               " JOIN paper_strategy_configs c ON c.id = s.paper_strategy_config_id AND c.active"   # detenida en Paper = no abre
               " WHERE s.broker_account_id = b.id AND s.status = 'active' AND NOT s.retire_on_close) AS size_light_monthly"
               " FROM broker_accounts b WHERE b.id = $1")

# Cerradas de la cuenta, de la más nueva a la más vieja. Solo las que guardan su SL inicial (original_sl): con el SL
# ya movido a break-even la distancia sería ~0 y el resultado en R, absurdo. Se piden de más por si alguna no sirve.
RECENT_SQL = ("SELECT COALESCE(net_pnl, pnl, 0) AS net, COALESCE(original_size, size) AS size, entry_price,"
              " original_sl AS sl FROM real_trades WHERE broker_account_id = $1 AND status = 'closed'"
              " AND exit_time IS NOT NULL AND original_sl IS NOT NULL ORDER BY exit_time DESC, id DESC LIMIT $2")


def trade_r(net, size, entry, sl) -> float | None:
    """Resultado de una operación en veces lo arriesgado; None si no se puede medir (sin tamaño o sin distancia)."""
    try:
        risk = float(size) * abs(float(entry) - float(sl))
        return float(net) / risk if risk > 0 else None
    except (TypeError, ValueError):
        return None


def auto_window(monthly, one_per_coin: float = ONE_PER_COIN) -> int | None:
    """Cuántas mirar según los trades al mes de las suscripciones; None si no se sabe. Paper: one_per_coin = 1."""
    try:
        n = float(monthly) * one_per_coin * AUTO_DAYS / 30
    except (TypeError, ValueError):
        return None
    return max(AUTO_RANGE[0], min(AUTO_RANGE[1], int(n + 0.5))) if n > 0 else None


def settings(row: dict | None, one_per_coin: float = ONE_PER_COIN) -> dict:
    """Ajustes de la cuenta con sus valores por defecto si faltan o están fuera de rango (columna nueva: nunca rompe)."""
    out = dict(DEFAULTS)
    if not row:
        return out
    if row.get('size_light_enabled') is not None:
        out['enabled'] = bool(row['size_light_enabled'])
    for key in ('window', 'up_r', 'up_mult', 'down_mult'):
        raw = row.get(f'size_light_{key}')
        try:
            val = float(raw)
        except (TypeError, ValueError):
            continue
        lo, hi = LIMITS[key]
        if lo <= val <= hi:
            out[key] = int(val) if key == 'window' else val
    if row.get('size_light_auto') is not None:
        out['auto'] = bool(row['size_light_auto'])
    if out['auto']:
        out['window'] = auto_window(row.get('size_light_monthly'), one_per_coin) or out['window']
    return out


def level(results: list, cfg: dict) -> dict:
    """
    Escalón con los resultados en R de la más nueva a la más vieja (los None no cuentan). Devuelve mult (multiplicador
    del riesgo), level ('up' | 'normal' | 'down' | 'warmup' | 'off'), total (suma de las que mira), n (cuántas mira) y
    have (cuántas cerradas hay, hasta `window`: menos de `window` = todavía decide con las últimas WARMUP).
    """
    if not cfg.get('enabled', True):
        return {'mult': 1.0, 'level': 'off', 'total': None, 'n': 0, 'have': 0}
    rs = [float(r) for r in results if r is not None][:int(cfg['window'])]
    have = len(rs)
    if have < WARMUP:
        return {'mult': 1.0, 'level': 'warmup', 'total': None, 'n': have, 'have': have}
    if have < int(cfg['window']):
        rs = rs[:WARMUP]
    total = round(sum(rs), 4)
    if total < 0:
        return {'mult': float(cfg['down_mult']), 'level': 'down', 'total': total, 'n': len(rs), 'have': have}
    if total >= float(cfg['up_r']):
        return {'mult': float(cfg['up_mult']), 'level': 'up', 'total': total, 'n': len(rs), 'have': have}
    return {'mult': 1.0, 'level': 'normal', 'total': total, 'n': len(rs), 'have': have}


def apply(base_risk_pct: float, light: dict) -> float:
    """Riesgo de la orden: el de la suscripción × el escalón, sin pasar de 100 (la regla de riesgo válido)."""
    return min(100.0, round(float(base_risk_pct) * float(light['mult']), 6))
