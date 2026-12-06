-- p153 (D-89): motivo de borrado «bajo_minimo» para las filas guardadas por búsquedas anteriores que no llegan a los
-- mínimos nuevos (+16 % en 24 meses y 45 operaciones por moneda ganadora; antes +5 % y 30). Idempotente.
SET lock_timeout = '10s';
ALTER TABLE param_search_deletions DROP CONSTRAINT IF EXISTS param_search_deletions_reason_chk;
ALTER TABLE param_search_deletions ADD CONSTRAINT param_search_deletions_reason_chk
    CHECK (reason IN ('selection', 'before_run', 'rebuscar', 'tapada', 'pausada', 'bajo_minimo'));
