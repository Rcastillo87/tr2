-- Bajada de 2026_12_06_02 (p149): vuelven las columnas con sus valores por defecto (el código anterior las escribe).
SET lock_timeout = '10s';
ALTER TABLE param_search_runs
    ADD COLUMN IF NOT EXISTS pid integer,
    ADD COLUMN IF NOT EXISTS validation_symbols jsonb DEFAULT '[]'::jsonb NOT NULL,
    ADD COLUMN IF NOT EXISTS focus character varying(8) DEFAULT 'all'::character varying NOT NULL,
    ADD COLUMN IF NOT EXISTS samples smallint DEFAULT 40 NOT NULL,
    ADD COLUMN IF NOT EXISTS seed integer DEFAULT 7 NOT NULL;
ALTER TABLE param_search_runs DROP CONSTRAINT IF EXISTS param_search_runs_focus_chk;
ALTER TABLE param_search_runs ADD CONSTRAINT param_search_runs_focus_chk CHECK (focus IN ('all', 'gain', 'wr', 'cons'));
ALTER TABLE param_search_runs DROP CONSTRAINT IF EXISTS param_search_runs_samples_check;
ALTER TABLE param_search_runs ADD CONSTRAINT param_search_runs_samples_check CHECK (samples >= 1 AND samples <= 200);
