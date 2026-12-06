-- p149 (D-86): DESPUÉS del código nuevo (que ya no las usa). Columnas sin uso de param_search_runs: pid (nadie la
-- leía), validation_symbols (validación en otras monedas, quitada), focus (enfoque: las búsquedas nuevas son «unificada» desde p140; el de las anteriores ya nada lo usa),
-- samples y seed (sorteo de los modos de consola, quitados). Idempotente.
SET lock_timeout = '10s';
ALTER TABLE param_search_runs DROP CONSTRAINT IF EXISTS param_search_runs_focus_chk;
ALTER TABLE param_search_runs DROP CONSTRAINT IF EXISTS param_search_runs_samples_check;
ALTER TABLE param_search_runs
    DROP COLUMN IF EXISTS pid,
    DROP COLUMN IF EXISTS validation_symbols,
    DROP COLUMN IF EXISTS focus,
    DROP COLUMN IF EXISTS samples,
    DROP COLUMN IF EXISTS seed;
