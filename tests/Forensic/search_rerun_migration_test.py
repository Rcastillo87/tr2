"""
p147 (D-86 3 de 3, dueño 05-dic): rebúsqueda (param_search_runs.replaces_run_id, param_search_deletions.replaced_by_run_id).
A. Estático: columnas sin claves foráneas, índice parcial, idempotente con espera corta; la de bajada las quita.
B. Con PostgreSQL de pruebas (C5-04; si no, SKIP), en una transacción que se revierte (con p146 aplicada antes):
   aplicada dos veces; la rebúsqueda recuerda cuál reemplaza y el registro de borrado cuál la reemplazó; sobreviven a
   borrar la búsqueda anterior; la bajada las quita sin tocar el resto.
Uso: cd python-engine && venv/bin/python ../tests/Forensic/search_rerun_migration_test.py
Antes del parche: FALLAN A1–A2 (y B).
"""
import asyncio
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
UP = MIG / '2026_12_05_03_param_search_rerun.up.sql'
DOWN = MIG / '2026_12_05_03_param_search_rerun.down.sql'
P146 = MIG / '2026_12_05_02_param_search_deletions.up.sql'
up = UP.read_text(encoding='utf-8') if UP.exists() else ''
down = DOWN.read_text(encoding='utf-8') if DOWN.exists() else ''
check('A1: columnas idempotentes sin claves foráneas, índice parcial; espera corta',
      'ALTER TABLE param_search_runs ADD COLUMN IF NOT EXISTS replaces_run_id bigint;' in up
      and 'ALTER TABLE param_search_deletions ADD COLUMN IF NOT EXISTS replaced_by_run_id bigint;' in up
      and 'CREATE INDEX IF NOT EXISTS param_search_runs_replaces_idx ON param_search_runs (replaces_run_id) WHERE replaces_run_id IS NOT NULL;' in up
      and 'REFERENCES' not in up and 'lock_timeout' in up)
check('A2: la de bajada las quita', 'DROP COLUMN IF EXISTS replaces_run_id;' in down
      and 'DROP COLUMN IF EXISTS replaced_by_run_id;' in down and 'DROP INDEX IF EXISTS param_search_runs_replaces_idx;' in down)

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
            await c.execute(P146.read_text(encoding='utf-8'))
            await c.execute(up)
            await c.execute(up)
            n = await c.fetchval("SELECT count(*) FROM pg_indexes WHERE indexname = 'param_search_runs_replaces_idx'")
            check('B1: aplicada dos veces: el índice una sola vez', n == 1, n)
            st = await c.fetchval("INSERT INTO strategies (name) VALUES ('d-86r') RETURNING id")
            old = await c.fetchval("""INSERT INTO param_search_runs (strategy_id, status, intervals, search_symbols)
                                      VALUES ($1, 'done', '["60"]', '["ETHUSDT"]') RETURNING id""", st)
            new = await c.fetchval("""INSERT INTO param_search_runs (strategy_id, status, intervals, search_symbols, replaces_run_id)
                                      VALUES ($1, 'done', '["60"]', '["ETHUSDT"]', $2) RETURNING id""", st, old)
            await c.execute("""INSERT INTO param_search_deletions (reason, run_id, row_id, replaced_by_run_id)
                               VALUES ('rebuscar', $1, 'a', $2)""", old, new)
            await c.execute("DELETE FROM param_search_runs WHERE id = $1", old)
            r = await c.fetchrow("SELECT replaces_run_id FROM param_search_runs WHERE id = $1", new)
            d = await c.fetchrow("SELECT reason, replaced_by_run_id FROM param_search_deletions WHERE run_id = $1", old)
            check('B2: la rebúsqueda recuerda cuál reemplaza y el registro cuál la reemplazó; sobreviven a borrar la anterior',
                  r['replaces_run_id'] == old and d['reason'] == 'rebuscar' and d['replaced_by_run_id'] == new, (dict(r), dict(d)))
            await c.execute(down)
            cols = await c.fetchval("""SELECT count(*) FROM information_schema.columns
                                       WHERE column_name IN ('replaces_run_id', 'replaced_by_run_id')""")
            rows = await c.fetchval("SELECT count(*) FROM param_search_deletions WHERE run_id = $1", old)
            check('B3: la bajada quita las columnas y deja el resto (registros y búsquedas)', cols == 0 and rows == 1, (cols, rows))
        finally:
            await tr.rollback()
            await c.close()

    asyncio.run(main())

print('\nRESULTADO:', 'TODO OK' if fails == 0 else f'{fails} FALLA(N)')
sys.exit(1 if fails else 0)
