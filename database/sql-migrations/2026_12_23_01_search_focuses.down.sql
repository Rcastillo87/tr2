-- p185 revertido: sin enfoques (las filas guardadas conservan 'focos' en sus resultados; no molesta).
SET lock_timeout = '10s';
ALTER TABLE param_search_runs DROP COLUMN IF EXISTS focuses;
