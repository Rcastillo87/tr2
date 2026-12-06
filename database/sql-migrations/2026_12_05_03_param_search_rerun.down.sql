-- Bajada de 2026_12_05_03 (p147): se pierde qué búsqueda reemplazó a cuál.
SET lock_timeout = '10s';
DROP INDEX IF EXISTS param_search_runs_replaces_idx;
ALTER TABLE param_search_runs DROP COLUMN IF EXISTS replaces_run_id;
ALTER TABLE param_search_deletions DROP COLUMN IF EXISTS replaced_by_run_id;
