-- p149 (D-86): antes del código. Comprueba que todas las búsquedas terminadas sean del esquema actual (resultados v5,
-- sin validación en otras monedas) y agrega los motivos de borrado de la limpieza («tapada», «pausada»). Si queda algo
-- de un esquema anterior, aborta sin cambiar nada. El enfoque (gain / wr / cons, de antes de la búsqueda unificada) NO
-- es incompatible: solo decidió cómo se buscó; sus resultados v5 se leen igual (dueño 06-dic: 100 de 105). Idempotente.
SET lock_timeout = '10s';
DO $$
DECLARE n integer;
BEGIN
    SELECT count(*) INTO n FROM param_search_runs
     WHERE (status = 'done' AND coalesce(results->>'version', '0') <> '5')
        OR (to_jsonb(param_search_runs) ? 'validation_symbols' AND to_jsonb(param_search_runs)->'validation_symbols' <> '[]'::jsonb);
    IF n > 0 THEN
        RAISE EXCEPTION 'p149: % búsqueda(s) de un esquema anterior (versión o validación): no se limpia nada', n;
    END IF;
END $$;
ALTER TABLE param_search_deletions DROP CONSTRAINT IF EXISTS param_search_deletions_reason_chk;
ALTER TABLE param_search_deletions ADD CONSTRAINT param_search_deletions_reason_chk
    CHECK (reason IN ('selection', 'before_run', 'rebuscar', 'tapada', 'pausada'));
