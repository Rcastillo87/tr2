-- p209 (D-136): semáforo NEGRO por cuenta (opcional, apagado): deja de abrir cuando Paper va mucho peor de lo normal.
-- r_stats: resultado por operación del backtest de cada configuración, en veces lo arriesgado (n, promedio, desviación, flat). Idempotente.
SET lock_timeout = '10s';
ALTER TABLE broker_accounts ADD COLUMN IF NOT EXISTS black_enabled boolean NOT NULL DEFAULT false;
ALTER TABLE broker_accounts ADD COLUMN IF NOT EXISTS black_auto boolean NOT NULL DEFAULT true;
ALTER TABLE broker_accounts ADD COLUMN IF NOT EXISTS black_stop numeric(6,2) NOT NULL DEFAULT -10;
ALTER TABLE broker_accounts ADD COLUMN IF NOT EXISTS black_back numeric(6,2) NOT NULL DEFAULT -5;
ALTER TABLE paper_strategy_configs ADD COLUMN IF NOT EXISTS r_stats jsonb;
ALTER TABLE broker_accounts DROP CONSTRAINT IF EXISTS broker_accounts_black_check;
ALTER TABLE broker_accounts ADD CONSTRAINT broker_accounts_black_check CHECK (black_stop BETWEEN -100 AND -1 AND black_back BETWEEN -99 AND 50 AND black_back > black_stop);
