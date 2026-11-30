-- Bajada de 2026_11_30_02 (p130): quita los parámetros guardados de la búsqueda.
SET lock_timeout = '10s';
ALTER TABLE param_search_runs DROP COLUMN IF EXISTS strategy_config;
