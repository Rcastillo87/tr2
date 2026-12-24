-- p186 revertido: sin semáforo de tamaño (el motor de p185 no lo lee).
SET lock_timeout = '10s';
ALTER TABLE broker_accounts DROP CONSTRAINT IF EXISTS broker_accounts_size_light_chk;
ALTER TABLE broker_accounts
    DROP COLUMN IF EXISTS size_light_enabled,
    DROP COLUMN IF EXISTS size_light_window,
    DROP COLUMN IF EXISTS size_light_up_r,
    DROP COLUMN IF EXISTS size_light_up_mult,
    DROP COLUMN IF EXISTS size_light_down_mult;
