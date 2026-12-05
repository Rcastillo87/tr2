-- Bajada de 2026_12_04_01 (p140): las búsquedas unificadas quedan como 'gain' (se ordenaban por retorno) y vuelve la
-- restricción de los tres enfoques.
SET lock_timeout = '10s';
ALTER TABLE param_search_runs DROP CONSTRAINT IF EXISTS param_search_runs_focus_chk;
UPDATE param_search_runs SET focus = 'gain' WHERE focus = 'all';
ALTER TABLE param_search_runs ALTER COLUMN focus SET DEFAULT 'gain';
ALTER TABLE param_search_runs ADD CONSTRAINT param_search_runs_focus_chk CHECK (focus IN ('gain', 'wr', 'cons'));
