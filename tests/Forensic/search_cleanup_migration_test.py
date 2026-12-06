"""
p149 (D-86): migraciones de la limpieza de búsquedas.
  2026_12_06_01 (antes del código): guarda — aborta si queda alguna búsqueda de un esquema anterior — y motivos
  «tapada» / «pausada». 2026_12_06_02 (después del código): quita pid, validation_symbols, focus, samples y seed.
Con PostgreSQL de pruebas (C5-04; si no, SKIP), en una transacción que se revierte.
Uso: cd python-engine && venv/bin/python ../tests/Forensic/search_cleanup_migration_test.py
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
up1, down1 = read('2026_12_06_01_search_cleanup_reasons.up.sql'), read('2026_12_06_01_search_cleanup_reasons.down.sql')
up2, down2 = read('2026_12_06_02_search_drop_columns.up.sql'), read('2026_12_06_02_search_drop_columns.down.sql')
COLS = ('pid', 'validation_symbols', 'focus', 'samples', 'seed')
check('A1: hay migraciones de ida y vuelta', all((up1, down1, up2, down2)))

if not require_test_db('B'):   # C5-04: nunca la base de producción
    pass
elif not all((up1, up2)):
    check('B0: hay migraciones para probar', False)
else:
    import asyncpg

    async def cols(c):
        return {r['column_name'] for r in await c.fetch(
            "SELECT column_name FROM information_schema.columns WHERE table_name = 'param_search_runs'")}

    async def main():
        c = await asyncpg.connect(test_dsn())
        tr = c.transaction()
        await tr.start()
        try:
            await c.execute(read('2026_12_05_02_param_search_deletions.up.sql'))
            await c.execute(read('2026_12_05_03_param_search_rerun.up.sql'))
            await c.execute(down2)   # parte del esquema de antes (con las columnas), aunque la base de pruebas ya las quitó
            st = await c.fetchval("INSERT INTO strategies (name) VALUES ('p149') RETURNING id")
            old = await c.fetchval("""INSERT INTO param_search_runs (strategy_id, status, intervals, search_symbols, results)
                                      VALUES ($1, 'done', '["60"]', '["ETHUSDT"]', '{"version": 4, "rows": []}') RETURNING id""", st)
            sp = c.transaction()
            await sp.start()
            err = None
            try:
                await c.execute(up1)
            except asyncpg.RaiseError as e:
                err = str(e)
            finally:
                await sp.rollback()
            check('B1: con una búsqueda de un esquema anterior (v4) la guarda aborta sin cambiar nada', err is not None and 'p149' in err, err)
            await c.execute("UPDATE param_search_runs SET results = '{\"version\": 5, \"rows\": []}', focus = 'wr' WHERE id = $1", old)
            await c.execute(up1)
            await c.execute(up1)
            await c.execute("INSERT INTO param_search_deletions (reason, run_id, row_id) VALUES ('tapada', $1, 'a'), ('pausada', $1, 'b')", old)
            n = await c.fetchval("SELECT count(*) FROM param_search_deletions WHERE run_id = $1", old)
            check('B2: todo v5 (aunque se buscó con enfoque «wr»): pasa la guarda, aplicada dos veces; acepta «tapada» y «pausada»', n == 2, n)
            await c.execute(up2)
            await c.execute(up2)
            left = await cols(c) & set(COLS)
            check('B3: quita pid, validation_symbols, focus, samples y seed (dos veces sin error)', not left, left)
            ok = await c.fetchval("""INSERT INTO param_search_runs (strategy_id, status, intervals, search_symbols, mode, sltp, months)
                                     VALUES ($1, 'queued', '["60"]', '["ETHUSDT"]', 'interval', 'both', 24) RETURNING id""", st)
            check('B4: una búsqueda nueva se crea sin esas columnas (lo que inserta el código nuevo)', ok is not None)
            await c.execute(down2)
            back = await cols(c) & set(COLS)
            check('B5: la bajada las devuelve (el código anterior vuelve a funcionar)', back == set(COLS), back)
            await c.execute(down1)
        finally:
            await tr.rollback()
            await c.close()

    asyncio.run(main())

print('\nRESULTADO:', 'TODO OK' if fails == 0 else f'{fails} FALLA(N)')
sys.exit(1 if fails else 0)
