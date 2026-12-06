-- p146 (D-86): auditoría de resultados de búsqueda borrados (selección en «Resultados de búsqueda», o antes de ejecutar
-- una búsqueda nueva, o al rebuscar). Sin claves foráneas: el registro sobrevive aunque se borren la búsqueda, la
-- estrategia o el usuario. Nunca se borra desde la pantalla. Idempotente.
SET lock_timeout = '10s';
CREATE TABLE IF NOT EXISTS param_search_deletions (
    id bigserial PRIMARY KEY,
    deleted_at timestamp(0) with time zone DEFAULT now() NOT NULL,
    user_id bigint,
    reason character varying(16) NOT NULL,
    run_id bigint NOT NULL,
    row_id character varying(64) NOT NULL,
    strategy_id bigint,
    strategy_name character varying(255),
    "interval" character varying(8),
    symbols jsonb DEFAULT '[]'::jsonb NOT NULL,
    metrics jsonb,
    cfg jsonb,
    backtest_id bigint,
    run_at timestamp(0) with time zone,
    CONSTRAINT param_search_deletions_reason_chk CHECK (reason IN ('selection', 'before_run', 'rebuscar'))
);
CREATE INDEX IF NOT EXISTS param_search_deletions_run_row_idx ON param_search_deletions (run_id, row_id);
CREATE INDEX IF NOT EXISTS param_search_deletions_deleted_at_idx ON param_search_deletions (deleted_at);
