-- p144 (D-85): estrategia preferida por moneda para Real. Si dos suscripciones de la misma moneda dan señal a la vez,
-- Real evalúa primero la de la configuración preferida. Una sola preferida por moneda (índice único parcial).
-- Idempotente; espera corta por el bloqueo.
SET lock_timeout = '10s';
ALTER TABLE paper_strategy_configs ADD COLUMN IF NOT EXISTS preferred boolean DEFAULT false NOT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS paper_strategy_configs_preferred_symbol_uq ON paper_strategy_configs (symbol) WHERE preferred;
