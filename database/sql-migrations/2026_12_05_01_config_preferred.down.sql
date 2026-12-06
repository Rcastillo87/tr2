-- Bajada de 2026_12_05_01 (p144): sin preferidas (Real vuelve al orden de siempre).
SET lock_timeout = '10s';
DROP INDEX IF EXISTS paper_strategy_configs_preferred_symbol_uq;
ALTER TABLE paper_strategy_configs DROP COLUMN IF EXISTS preferred;
