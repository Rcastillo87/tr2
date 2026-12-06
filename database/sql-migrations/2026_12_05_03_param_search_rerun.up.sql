-- p147 (D-86, 3 de 3): rebúsqueda. La búsqueda nueva recuerda cuál reemplaza; al terminar, la anterior se borra con
-- registro (motivo «rebuscar»), y cada registro dice qué búsqueda la reemplazó. Sin claves foráneas. Idempotente.
SET lock_timeout = '10s';
ALTER TABLE param_search_runs ADD COLUMN IF NOT EXISTS replaces_run_id bigint;
CREATE INDEX IF NOT EXISTS param_search_runs_replaces_idx ON param_search_runs (replaces_run_id) WHERE replaces_run_id IS NOT NULL;
ALTER TABLE param_search_deletions ADD COLUMN IF NOT EXISTS replaced_by_run_id bigint;
