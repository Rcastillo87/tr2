-- p140 (D-81): búsqueda unificada. Las búsquedas nuevas guardan focus = 'all' (sin enfoque: ganancia, win rate y
-- consistencia a la vez); las anteriores conservan 'gain' / 'wr' / 'cons'. Idempotente; espera corta por el bloqueo.
SET lock_timeout = '10s';
ALTER TABLE param_search_runs DROP CONSTRAINT IF EXISTS param_search_runs_focus_chk;
ALTER TABLE param_search_runs ADD CONSTRAINT param_search_runs_focus_chk CHECK (focus IN ('all', 'gain', 'wr', 'cons'));
ALTER TABLE param_search_runs ALTER COLUMN focus SET DEFAULT 'all';
