-- D-73 (p129): cierre parcial en el TP en Paper y Real. Todo nuevo y NULL: las operaciones de siempre no cambian.
--   tp1_partial_size / _price / _time: la parte cerrada en el TP (tamaño, precio ejecutado, hora). NULL = sin parcial.
--   paper_trades.tp1_partial_net / _commission / _funding: neto, comisión y funding de esa parte (Paper los calcula;
--     al cerrar el resto se suman en la misma operación, como el backtest).
--   real_trades.tp1_order_id / tp1_order_link_id: la orden límite «solo reducir» al precio del TP que deja Bybit
--     esperando. NULL = la operación usa el TP de siempre (cierra todo).
-- Idempotente; espera corta por el bloqueo.
SET lock_timeout = '10s';
ALTER TABLE paper_trades
    ADD COLUMN IF NOT EXISTS tp1_partial_size       numeric(20,8)  NULL,
    ADD COLUMN IF NOT EXISTS tp1_partial_price      numeric(20,8)  NULL,
    ADD COLUMN IF NOT EXISTS tp1_partial_time       timestamp      NULL,
    ADD COLUMN IF NOT EXISTS tp1_partial_net        numeric(20,8)  NULL,
    ADD COLUMN IF NOT EXISTS tp1_partial_commission numeric(20,8)  NULL,
    ADD COLUMN IF NOT EXISTS tp1_partial_funding    numeric(20,8)  NULL;
ALTER TABLE real_trades
    ADD COLUMN IF NOT EXISTS tp1_order_id      varchar(64)    NULL,
    ADD COLUMN IF NOT EXISTS tp1_order_link_id varchar(64)    NULL,
    ADD COLUMN IF NOT EXISTS tp1_partial_size  numeric(20,8)  NULL,
    ADD COLUMN IF NOT EXISTS tp1_partial_price numeric(20,8)  NULL,
    ADD COLUMN IF NOT EXISTS tp1_partial_time  timestamp      NULL;
