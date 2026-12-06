-- Bajada de 2026_12_06_01 (p149): los motivos vuelven a los de p146 (los registros «tapada» / «pausada» quedan, sin
-- revisar: NOT VALID).
SET lock_timeout = '10s';
ALTER TABLE param_search_deletions DROP CONSTRAINT IF EXISTS param_search_deletions_reason_chk;
ALTER TABLE param_search_deletions ADD CONSTRAINT param_search_deletions_reason_chk
    CHECK (reason IN ('selection', 'before_run', 'rebuscar')) NOT VALID;
