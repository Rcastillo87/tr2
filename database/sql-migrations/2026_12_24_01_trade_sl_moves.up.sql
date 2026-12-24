-- p193 (D-118): cada movimiento del SL de una operación (Paper y Real), para la escalera de la gráfica.
-- Lo anota la base y no el motor: el SL se mueve desde más de diez sitios del código (break-even, trailing del bot y de Bybit,
-- volatilidad, TP parcial, reparaciones) y así no se escapa ninguno. Reglas:
--   · solo cuando el SL cambia de verdad (el UPDATE de cada minuto con el mismo SL no llama a la función);
--   · no cuenta fijar el SL al abrir en Real (orden pendiente o precio de entrada confirmado);
--   · si anotar falla, la operación sigue: el UPDATE del motor nunca se cae por esto (queda un WARNING en el log de la base).
-- Idempotente; espera corta por el bloqueo (crear el trigger frena las escrituras de esas tablas unos milisegundos).
SET lock_timeout = '10s';
CREATE TABLE IF NOT EXISTS trade_sl_moves (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    module varchar(5) NOT NULL,
    trade_id bigint NOT NULL,
    at timestamptz NOT NULL,
    old_sl numeric(20,8) NOT NULL,
    new_sl numeric(20,8) NOT NULL,
    why varchar(12) NOT NULL,
    CONSTRAINT trade_sl_moves_module_check CHECK (module IN ('paper', 'real')),
    CONSTRAINT trade_sl_moves_why_check CHECK (why IN ('break_even', 'trailing', 'volatility', 'repair', 'other'))
);
CREATE INDEX IF NOT EXISTS trade_sl_moves_trade_idx ON trade_sl_moves (module, trade_id, id);

CREATE OR REPLACE FUNCTION record_trade_sl_move() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    m varchar(5) := CASE TG_TABLE_NAME WHEN 'real_trades' THEN 'real' ELSE 'paper' END;
    moved_at timestamptz := now();
BEGIN
    BEGIN
        IF TG_OP = 'DELETE' THEN
            DELETE FROM trade_sl_moves WHERE module = m AND trade_id = OLD.id;
            RETURN NULL;
        END IF;
        IF m = 'real' THEN
            IF OLD.status = 'pending_open' OR NEW.original_sl IS DISTINCT FROM OLD.original_sl THEN
                RETURN NULL;
            END IF;
        ELSIF NEW.last_monitored_at IS DISTINCT FROM OLD.last_monitored_at AND NEW.last_monitored_at IS NOT NULL THEN
            moved_at := NEW.last_monitored_at AT TIME ZONE 'UTC';   -- el minuto evaluado (el motor pudo ir atrasado)
        END IF;
        INSERT INTO trade_sl_moves (module, trade_id, at, old_sl, new_sl, why) VALUES (m, NEW.id, moved_at, OLD.sl, NEW.sl,
            CASE WHEN NEW.vol_widened AND NOT OLD.vol_widened THEN 'volatility'
                 WHEN OLD.trailing_applied AND NOT NEW.trailing_applied THEN 'repair'
                 WHEN NEW.be_activated AND NOT OLD.be_activated AND NEW.trailing_applied = OLD.trailing_applied THEN 'break_even'
                 WHEN NEW.trailing_applied THEN 'trailing'
                 ELSE 'other' END);
    EXCEPTION WHEN OTHERS THEN
        RAISE WARNING 'trade_sl_moves: no se anotó el SL de % #%: %', TG_TABLE_NAME, OLD.id, SQLERRM;
    END;
    RETURN NULL;
END $$;

CREATE OR REPLACE TRIGGER paper_trades_sl_move AFTER UPDATE OF sl ON paper_trades
    FOR EACH ROW WHEN (OLD.sl IS DISTINCT FROM NEW.sl) EXECUTE FUNCTION record_trade_sl_move();
CREATE OR REPLACE TRIGGER paper_trades_sl_move_delete AFTER DELETE ON paper_trades
    FOR EACH ROW EXECUTE FUNCTION record_trade_sl_move();
CREATE OR REPLACE TRIGGER real_trades_sl_move AFTER UPDATE OF sl ON real_trades
    FOR EACH ROW WHEN (OLD.sl IS DISTINCT FROM NEW.sl) EXECUTE FUNCTION record_trade_sl_move();
CREATE OR REPLACE TRIGGER real_trades_sl_move_delete AFTER DELETE ON real_trades
    FOR EACH ROW EXECUTE FUNCTION record_trade_sl_move();
