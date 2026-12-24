-- p186 (D-115): semáforo de tamaño por cuenta de Real. Encendido por defecto con los valores de la prueba del 23-dic:
-- mira las últimas 15 operaciones cerradas; si suman ≥ +2 veces lo arriesgado, riesgo × 1,5; en negativo, × 0,5.
-- Idempotente; espera corta por el bloqueo. Los CHECK son los mismos rangos del formulario y del motor.
SET lock_timeout = '10s';
ALTER TABLE broker_accounts
    ADD COLUMN IF NOT EXISTS size_light_enabled boolean NOT NULL DEFAULT true,
    ADD COLUMN IF NOT EXISTS size_light_window smallint NOT NULL DEFAULT 15,
    ADD COLUMN IF NOT EXISTS size_light_up_r numeric(5,2) NOT NULL DEFAULT 2,
    ADD COLUMN IF NOT EXISTS size_light_up_mult numeric(4,2) NOT NULL DEFAULT 1.5,
    ADD COLUMN IF NOT EXISTS size_light_down_mult numeric(4,2) NOT NULL DEFAULT 0.5;
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'broker_accounts_size_light_chk') THEN
        ALTER TABLE broker_accounts ADD CONSTRAINT broker_accounts_size_light_chk CHECK (
            size_light_window BETWEEN 5 AND 100 AND size_light_up_r BETWEEN 0 AND 20
            AND size_light_up_mult BETWEEN 1 AND 3 AND size_light_down_mult BETWEEN 0.1 AND 1);
    END IF;
END $$;
