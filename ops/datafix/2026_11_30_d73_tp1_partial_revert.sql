-- Vuelta atrás de 2026_11_30_d73_tp1_partial.sql (D-73, p129): cada config vuelve a los parámetros de antes
-- (old_params del registro 'p129 D-73'), solo si nadie la cambió después (params = new_params). Deja su registro.
BEGIN;
SET LOCAL lock_timeout = '10s';
WITH c AS (
    SELECT DISTINCT ON (paper_strategy_config_id) id, paper_strategy_config_id, backtest_id, symbol, old_params, new_params
      FROM strategy_config_changes
     WHERE source = 'p129 D-73' AND action = 'updated'
     ORDER BY paper_strategy_config_id, id DESC
), upd AS (
    UPDATE paper_strategy_configs p
       SET params = c.old_params, updated_at = now()
      FROM c
     WHERE p.id = c.paper_strategy_config_id AND p.params = c.new_params
 RETURNING p.id
), log AS (
    INSERT INTO strategy_config_changes (paper_strategy_config_id, backtest_id, symbol, action, old_params, new_params,
                                         changed_keys, source)
    SELECT c.paper_strategy_config_id, c.backtest_id, c.symbol, 'updated', c.new_params, c.old_params,
           ARRAY['tp1_close_pct'], 'p129 revertir'
      FROM c JOIN upd u ON u.id = c.paper_strategy_config_id
 RETURNING paper_strategy_config_id
)
SELECT c.paper_strategy_config_id AS id, c.symbol,
       CASE WHEN l.paper_strategy_config_id IS NULL THEN 'NO restaurada (cambiada después: revisar a mano)'
            ELSE 'restaurada' END AS estado
  FROM c LEFT JOIN log l ON l.paper_strategy_config_id = c.paper_strategy_config_id
 ORDER BY 1;
COMMIT;
