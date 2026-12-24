-- p193: quita la anotación de los movimientos del SL (y lo anotado). Idempotente.
SET lock_timeout = '10s';
DROP TRIGGER IF EXISTS paper_trades_sl_move ON paper_trades;
DROP TRIGGER IF EXISTS paper_trades_sl_move_delete ON paper_trades;
DROP TRIGGER IF EXISTS real_trades_sl_move ON real_trades;
DROP TRIGGER IF EXISTS real_trades_sl_move_delete ON real_trades;
DROP FUNCTION IF EXISTS record_trade_sl_move();
DROP TABLE IF EXISTS trade_sl_moves;
