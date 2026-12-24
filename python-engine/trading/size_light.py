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

DEFAULTS = {'enabled': True, 'window': 25, 'up_r': 2.0, 'up_mult': 1.5, 'down_mult': 0.5}
# Rangos válidos (los mismos CHECK de la base y la validación del formulario)
LIMITS = {'window': (5, 100), 'up_r': (0.0, 20.0), 'up_mult': (1.0, 3.0), 'down_mult': (0.1, 1.0)}

WARMUP = 5   # p194: cuántas mira mientras no hay `window` cerradas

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


def settings(row: dict | None) -> dict:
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
