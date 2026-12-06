"""
p153 (D-89): migración 2026_12_06_03 — motivo de borrado «bajo_minimo» (filas guardadas por búsquedas anteriores con
+5 % y 30 operaciones que no llegan a los mínimos nuevos, +16 % y 45). Idempotente; la bajada vuelve a los motivos de
p149 sin revisar los registros que ya existen (NOT VALID).
Con PostgreSQL de pruebas (C5-04; si no, SKIP), en una transacción que se revierte.
Uso: cd python-engine && venv/bin/python ../tests/Forensic/search_min_reason_migration_test.py
Antes del parche: FALLAN todas.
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
read = lambda n: (MIG / n).read_text(encoding='utf-8') if (MIG / n).exists() else ''   # noqa: E731
up, down = read('2026_12_06_03_search_min_reason.up.sql'), read('2026_12_06_03_search_min_reason.down.sql')
check('A1: hay migración de ida y vuelta', bool(up and down))
check('A2: los motivos son los del código (SearchResultsCleaner::REASONS)',
      "('selection', 'before_run', 'rebuscar', 'tapada', 'pausada', 'bajo_minimo')" in up
      and "['selection', 'before_run', 'rebuscar', 'tapada', 'pausada', 'bajo_minimo']"
      in (ROOT / 'app' / 'Services' / 'SearchResultsCleaner.php').read_text(encoding='utf-8'))

if not require_test_db('B'):   # C5-04: nunca la base de producción
    pass
elif not (up and down):
    check('B0: hay migraciones para probar', False)
else:
    import asyncpg

    async def insert(c, run, reason):
        sp = c.transaction()
        await sp.start()
        try:
            await c.execute("INSERT INTO param_search_deletions (reason, run_id, row_id) VALUES ($1, $2, 'x')", reason, run)
            await sp.commit()
            return True
        except asyncpg.CheckViolationError:
            await sp.rollback()
            return False

    async def main():
        c = await asyncpg.connect(test_dsn())
        tr = c.transaction()
        await tr.start()
        try:
            await c.execute(read('2026_12_05_02_param_search_deletions.up.sql'))
            await c.execute(down)   # parte de los motivos de p149, aunque la base de pruebas ya tenga los nuevos
            check('B1: antes de la migración «bajo_minimo» no se acepta', not await insert(c, 1, 'bajo_minimo'))
            await c.execute(up)
            await c.execute(up)
            check('B2: aplicada dos veces: acepta «bajo_minimo» y los motivos de antes',
                  await insert(c, 1, 'bajo_minimo') and await insert(c, 1, 'tapada') and await insert(c, 1, 'selection'))
            check('B3: sigue rechazando un motivo desconocido', not await insert(c, 1, 'otro'))
            await c.execute(down)
            n = await c.fetchval("SELECT count(*) FROM param_search_deletions WHERE reason = 'bajo_minimo'")
            check('B4: la bajada deja los registros «bajo_minimo» (NOT VALID) y vuelve a rechazar el motivo nuevo',
                  n == 1 and not await insert(c, 1, 'bajo_minimo'), n)
            await c.execute(up)
        finally:
            await tr.rollback()
            await c.close()

    asyncio.run(main())

print('\nRESULTADO:', 'TODO OK' if fails == 0 else f'{fails} FALLA(N)')
sys.exit(1 if fails else 0)
