-- p194 revertido: vuelve a las últimas 15.
SET lock_timeout = '10s';
ALTER TABLE broker_accounts ALTER COLUMN size_light_window SET DEFAULT 15;
UPDATE broker_accounts SET size_light_window = 15 WHERE size_light_window = 25;
