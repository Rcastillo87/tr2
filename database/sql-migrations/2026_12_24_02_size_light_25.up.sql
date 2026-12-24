-- p194 (D-119): el semáforo de tamaño mira las últimas 25 cerradas (estudio del 24-dic); mientras las junta, las últimas 5
-- (regla en el código). Pasan a 25 las cuentas con el valor anterior (15) y las que se pusieron en 5 para empezar ya; otro
-- número elegido a mano se respeta. Idempotente.
SET lock_timeout = '10s';
ALTER TABLE broker_accounts ALTER COLUMN size_light_window SET DEFAULT 25;
UPDATE broker_accounts SET size_light_window = 25 WHERE size_light_window IN (5, 15);
