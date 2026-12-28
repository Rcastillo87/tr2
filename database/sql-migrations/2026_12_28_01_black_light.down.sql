-- p209 revertido: sin semáforo negro ni resultados por operación.
SET lock_timeout = '10s';
ALTER TABLE broker_accounts DROP CONSTRAINT IF EXISTS broker_accounts_black_check;
ALTER TABLE broker_accounts DROP COLUMN IF EXISTS black_enabled, DROP COLUMN IF EXISTS black_auto, DROP COLUMN IF EXISTS black_stop, DROP COLUMN IF EXISTS black_back;
ALTER TABLE paper_strategy_configs DROP COLUMN IF EXISTS r_stats;
DELETE FROM python_engine_state WHERE key = 'black_light';
