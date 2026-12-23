-- p185 (D-114): enfoques de la búsqueda (los que marca el dueño: edge, cons, gain, wr, dd). NULL = búsqueda de antes de
-- p185 (sin enfoques: guarda todo lo que llega a +16 %). Idempotente; espera corta por el bloqueo.
SET lock_timeout = '10s';
ALTER TABLE param_search_runs ADD COLUMN IF NOT EXISTS focuses jsonb NULL;
