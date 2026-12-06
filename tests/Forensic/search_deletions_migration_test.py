"""
p146 (D-86, dueño 05-dic): registro de resultados de búsqueda borrados (param_search_deletions).
A. Estático: tabla sin claves foráneas (sobrevive a búsqueda, estrategia y usuario), motivos conocidos, índices;
   idempotente con espera corta; la de bajada la quita.
B. Con PostgreSQL de pruebas (C5-04; si no, SKIP), en una transacción que se revierte: aplicada dos veces; guarda un
   registro como el que arma SearchResultsCleaner::auditEntry; rechaza un motivo desconocido; sobrevive a borrar la
   búsqueda; la bajada la quita.
Uso: cd python-engine && venv/bin/python ../tests/Forensic/search_deletions_migration_test.py
Antes del parche: FALLAN A1–A2 (y B).
"""
import asyncio
import json
import os
import sys
from pathlib import Path

sys.path.insert(0, os.getcwd())
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))   # tests/Forensic/ (C5-04: barrera de base)
from test_db import require_test_db, test_dsn  # noqa: E402
ROOT = Path(__file__).resolve().parents[2]
fails = 0


def check(name, ok, detail=''):
    global fails
    fails += 0 if ok else 1
    print(('PASS ' if ok else 'FAIL ') + name + (f'  -> {detail}' if detail != '' else ''))


MIG = ROOT / 'database' / 'sql-migrations'
UP = MIG / '2026_12_05_02_param_search_deletions.up.sql'
DOWN = MIG / '2026_12_05_02_param_search_deletions.down.sql'
up = UP.read_text(encoding='utf-8') if UP.exists() else ''
down = DOWN.read_text(encoding='utf-8') if DOWN.exists() else ''
check('A1: tabla idempotente, sin claves foráneas, con motivos conocidos e índices; espera corta',
      'CREATE TABLE IF NOT EXISTS param_search_deletions' in up and 'REFERENCES' not in up
      and "CHECK (reason IN ('selection', 'before_run', 'rebuscar'))" in up
      and 'CREATE INDEX IF NOT EXISTS param_search_deletions_run_row_idx ON param_search_deletions (run_id, row_id);' in up
      and 'lock_timeout' in up)
check('A2: la de bajada la quita', 'DROP TABLE IF EXISTS param_search_deletions;' in down)

if not require_test_db('B'):   # C5-04: nunca la base de producción
    pass
elif not up:
    check('B0: hay migración para probar', False)
else:
    import asyncpg

    async def main():
        c = await asyncpg.connect(test_dsn())
        tr = c.transaction()
        await tr.start()
        try:
            await c.execute(up)
            await c.execute(up)
            n = await c.fetchval("SELECT count(*) FROM pg_indexes WHERE tablename = 'param_search_deletions'")
            check('B1: aplicada dos veces: tabla e índices una sola vez', n == 3, n)
            st = await c.fetchval("INSERT INTO strategies (name) VALUES ('d-86') RETURNING id")
            run = await c.fetchval("""INSERT INTO param_search_runs (strategy_id, status, intervals, search_symbols)
                                      VALUES ($1, 'done', '["60"]', '["ETHUSDT"]') RETURNING id""", st)
            await c.execute("""INSERT INTO param_search_deletions (user_id, reason, run_id, row_id, strategy_id, strategy_name,
                               "interval", symbols, metrics, cfg, backtest_id, run_at)
                               VALUES (3, 'selection', $1, 'a', $2, 'd-86', '60', $3, $4, $5, 812, now())""",
                            run, st, json.dumps(['ETHUSDT']), json.dumps({'total_return_pct': 48.2, 'labels': ['gain']}),
                            json.dumps({'sl_pct': 1.5}))
            await c.execute("DELETE FROM param_search_runs WHERE id = $1", run)
            await c.execute("DELETE FROM strategies WHERE id = $1", st)
            r = await c.fetchrow("SELECT * FROM param_search_deletions WHERE run_id = $1", run)
            check('B2: el registro sobrevive a borrar la búsqueda y la estrategia, con sus métricas y su backtest',
                  r is not None and r['row_id'] == 'a' and json.loads(r['metrics'])['total_return_pct'] == 48.2
                  and r['backtest_id'] == 812 and r['deleted_at'] is not None, dict(r) if r else None)
            bad = None
            sp = c.transaction()
            await sp.start()
            try:
                await c.execute("INSERT INTO param_search_deletions (reason, run_id, row_id) VALUES ('porque', 1, 'x')")
            except asyncpg.CheckViolationError as ex:
                bad = type(ex).__name__
            finally:
                await sp.rollback()
            check('B3: motivo desconocido: rechazado', bad == 'CheckViolationError', bad)
            await c.execute(down)
            gone = await c.fetchval("SELECT to_regclass('public.param_search_deletions')")
            check('B4: la de bajada la quita', gone is None, gone)
        finally:
            await tr.rollback()
            await c.close()

    asyncio.run(main())

print('\nRESULTADO:', 'TODO OK' if fails == 0 else f'{fails} FALLA(N)')
sys.exit(1 if fails else 0)
