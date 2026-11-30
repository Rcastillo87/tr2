-- Bajada de 2026_11_30_01 (D-73): quita las columnas del cierre parcial en el TP.
SET lock_timeout = '10s';
ALTER TABLE real_trades
    DROP COLUMN IF EXISTS tp1_partial_time,
    DROP COLUMN IF EXISTS tp1_partial_price,
    DROP COLUMN IF EXISTS tp1_partial_size,
    DROP COLUMN IF EXISTS tp1_order_link_id,
    DROP COLUMN IF EXISTS tp1_order_id;
ALTER TABLE paper_trades
    DROP COLUMN IF EXISTS tp1_partial_funding,
    DROP COLUMN IF EXISTS tp1_partial_commission,
    DROP COLUMN IF EXISTS tp1_partial_net,
    DROP COLUMN IF EXISTS tp1_partial_time,
    DROP COLUMN IF EXISTS tp1_partial_price,
    DROP COLUMN IF EXISTS tp1_partial_size;
