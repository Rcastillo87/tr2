-- Bajada de 2026_12_06_03 (p153): los motivos vuelven a los de p149 (los registros «bajo_minimo» quedan, sin revisar:
-- NOT VALID).
SET lock_timeout = '10s';
ALTER TABLE param_search_deletions DROP CONSTRAINT IF EXISTS param_search_deletions_reason_chk;
ALTER TABLE param_search_deletions ADD CONSTRAINT param_search_deletions_reason_chk
    CHECK (reason IN ('selection', 'before_run', 'rebuscar', 'tapada', 'pausada')) NOT VALID;
