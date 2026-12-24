-- p196 (D-121): cuántas operaciones mira el semáforo, en automático (según los trades al mes de las suscripciones activas) o a
-- mano (size_light_window). Automático por defecto; una cuenta con un número puesto a mano (distinto de 25) sigue en manual.
-- Idempotente: solo decide el modo de cada cuenta la primera vez.
SET lock_timeout = '10s';
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'broker_accounts' AND column_name = 'size_light_auto') THEN
        ALTER TABLE broker_accounts ADD COLUMN IF NOT EXISTS size_light_auto boolean NOT NULL DEFAULT true;
        UPDATE broker_accounts SET size_light_auto = false WHERE size_light_window <> 25;
    END IF;
END $$;
