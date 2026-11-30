-- D-73 (p129), decisión del dueño 30-nov: cierre parcial del 50 % en el TP en las 6 configs que mejoraron en las dos
-- mitades de 24 meses y en el total (compare_partial.py, prueba de solidez): DOGE #59, ETH #68, BNB #77, BTC #81,
-- PEPE #88, BTC #89. Las demás no cambian.
--   tp1_close_pct = 50. Sin trailing propio: trailing por ATR 2,5× SOLO para el resto, después del parcial
--   (trailing_after_tp1), igual que la comparación. Con trailing propio: se conserva el suyo.
-- Paper y Real leen la misma config: aplica a los dos desde la PRÓXIMA entrada (las abiertas siguen con lo suyo).
-- Cada cambio queda en strategy_config_changes (old_params = como estaba: p129_revertir lo restaura). Idempotente: una
-- config que ya tiene tp1_close_pct no se toca. Una sola transacción.
BEGIN;
SET LOCAL lock_timeout = '10s';
WITH old AS (
    SELECT id, backtest_id, symbol, params
      FROM paper_strategy_configs
     WHERE id IN (59, 68, 77, 81, 88, 89) AND NOT (params ? 'tp1_close_pct')
       FOR UPDATE
), upd AS (
    UPDATE paper_strategy_configs p
       SET params = o.params || jsonb_build_object('tp1_close_pct', 50)
                   || CASE WHEN COALESCE(o.params->>'trailing_mode', '') = ''
                           THEN jsonb_build_object('trailing_mode', 'atr', 'trailing_atr_mult', 2.5, 'trailing_after_tp1', true)
                           ELSE '{}'::jsonb END,
           updated_at = now()
      FROM old o
     WHERE p.id = o.id
 RETURNING p.id, p.params
), log AS (
    INSERT INTO strategy_config_changes (paper_strategy_config_id, backtest_id, symbol, action, old_params, new_params,
                                         changed_keys, source)
    SELECT o.id, o.backtest_id, o.symbol, 'updated', o.params, u.params,
           ARRAY(SELECT k FROM jsonb_object_keys(u.params) k WHERE NOT (o.params ? k) ORDER BY k), 'p129 D-73'
      FROM old o JOIN upd u ON u.id = o.id
 RETURNING paper_strategy_config_id
)
SELECT o.id, o.symbol, COALESCE(o.params->>'trailing_mode', 'ninguno') AS trailing_antes,
       u.params->>'tp1_close_pct' AS tp1_close_pct, u.params->>'trailing_mode' AS trailing_ahora,
       COALESCE(u.params->>'trailing_after_tp1', 'false') AS trailing_solo_tras_parcial
  FROM old o JOIN upd u ON u.id = o.id JOIN log l ON l.paper_strategy_config_id = o.id
 ORDER BY o.id;
COMMIT;
