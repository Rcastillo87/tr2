-- p196 revertido: el semáforo vuelve a mirar siempre el número de la cuenta (size_light_window).
SET lock_timeout = '10s';
ALTER TABLE broker_accounts DROP COLUMN IF EXISTS size_light_auto;
