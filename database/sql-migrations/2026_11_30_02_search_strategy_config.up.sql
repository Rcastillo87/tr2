-- p130: la búsqueda guarda los parámetros propios de la estrategia con los que corrió (strategy_config), para crear
-- los backtests con esos mismos valores y avisar si la estrategia se editó después. NULL = búsqueda anterior a p130.
-- Idempotente; espera corta por el bloqueo.
SET lock_timeout = '10s';
ALTER TABLE param_search_runs ADD COLUMN IF NOT EXISTS strategy_config jsonb NULL;
