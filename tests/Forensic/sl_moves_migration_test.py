"""
p193 (D-118): la base anota cada movimiento del SL (trade_sl_moves) con un trigger en paper_trades y real_trades.
A: archivos (sin base): ida y vuelta; el motor no escribe esa tabla (la única fuente es el trigger).
B: con PostgreSQL de pruebas (C5-04; si no, SKIP), en una transacción que se revierte:
   B1 aplicar dos veces no falla · B2 Paper: hora del minuto evaluado, motivo y SL de antes/después · B3 el mismo SL no se anota
   B4 Real: no cuenta fijar el SL al abrir (pendiente o confirmación); sí break-even, trailing, reparación y volatilidad
   B5 si anotar falla, el UPDATE del motor pasa igual · B6 borrar la operación borra lo suyo · B7 la bajada quita todo
Uso: cd python-engine && venv/bin/python ../tests/Forensic/sl_moves_migration_test.py
"""
import asyncio
import datetime as dt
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
    print(('PASS ' if ok else 'FAIL ') + name + (f'  -> {detail}' if detail != '' and not ok else ''))


MIG = ROOT / 'database' / 'sql-migrations'
read = lambda n: (MIG / n).read_text(encoding='utf-8') if (MIG / n).exists() else ''   # noqa: E731
up, down = read('2026_12_24_01_trade_sl_moves.up.sql'), read('2026_12_24_01_trade_sl_moves.down.sql')
engine = [p for p in (ROOT / 'python-engine').rglob('*.py') if 'venv' not in p.parts and 'trade_sl_moves' in p.read_text(encoding='utf-8')]
check('A1: hay migración de ida y vuelta, con espera corta por el bloqueo', up.count('lock_timeout') == 1 and down.count('lock_timeout') == 1)
check('A2: el motor no escribe trade_sl_moves (una sola fuente: el trigger)', bool(up) and engine == [], engine)

if not require_test_db('B'):
    pass
elif not (up and down):
    check('B0: hay migraciones para probar', False)
else:
    import asyncpg

    async def main():
        c = await asyncpg.connect(test_dsn())
        tr = c.transaction()
        await tr.start()
        try:
            await c.execute(up)
            await c.execute(up)
            check('B1: aplicada dos veces, cuatro triggers', await c.fetchval(
                "SELECT count(*) FROM pg_trigger WHERE tgfoid = 'record_trade_sl_move'::regproc") == 4)
            t0 = dt.datetime(2026, 12, 24, 10, 0)
            await c.execute("INSERT INTO paper_trades (id, strategy, symbol, \"interval\", side, entry_price, sl, tp, be_level, size, entry_time)"
                            " VALUES (900001, 'x', 'SOLUSDT', '240', 'long', 100, 97, 110, 103, 1, $1)", t0)
            await c.execute("INSERT INTO real_trades (id, user_id, strategy, symbol, \"interval\", side, entry_price, sl, tp, be_level, size, entry_time, status)"
                            " VALUES (900001, 1, 'x', 'SOLUSDT', '240', 'long', 100, 97, 110, 103, 1, $1, 'pending_open')", t0)

            async def moves(m):
                return [(float(r['old_sl']), float(r['new_sl']), r['why']) for r in await c.fetch(
                    "SELECT * FROM trade_sl_moves WHERE module = $1 AND trade_id = 900001 ORDER BY id", m)]

            async def paper(sl, be, trail, vol, minute):   # el mismo UPDATE que hace el motor cada minuto
                await c.execute("UPDATE paper_trades SET sl = $1, be_activated = $2, trailing_applied = $3, vol_widened = $4,"
                                " last_monitored_at = $5 WHERE id = 900001", sl, be, trail, vol, t0 + dt.timedelta(minutes=minute))
            await paper(97, False, False, False, 1)
            check('B3: el mismo SL no se anota', await moves('paper') == [])
            await paper(100, True, False, False, 60)
            await paper(100, True, False, False, 61)
            await paper(103, True, True, False, 120)
            await paper(101, True, True, True, 180)
            at = [r['at'] for r in await c.fetch("SELECT at FROM trade_sl_moves WHERE module = 'paper' ORDER BY id")]
            got = await moves('paper')
            check('B2: Paper: break-even, trailing y volatilidad, con la hora del minuto evaluado (UTC)',
                  got == [(97, 100, 'break_even'), (100, 103, 'trailing'), (103, 101, 'volatility')]
                  and at[0] == (t0 + dt.timedelta(minutes=60)).replace(tzinfo=dt.timezone.utc), (got, at))

            real = lambda sql, *a: c.execute(f"UPDATE real_trades SET {sql} WHERE id = 900001", *a)   # noqa: E731
            await real('sl = 96')
            await real("status = 'open', sl = 96.5, original_sl = 96.5")
            await real('sl = 96.4, original_sl = 96.4')
            opened = await moves('real')
            await real('sl = 100, be_activated = true')
            await real('sl = 104, trailing_applied = true')
            await real('sl = 105, trailing_applied = true')
            await real('sl = 96.4, trailing_applied = false')
            got = await moves('real')
            check('B4: Real: abrir no cuenta; break-even, dos de trailing y la reparación sí', opened == [] and got == [
                (96.4, 100, 'break_even'), (100, 104, 'trailing'), (104, 105, 'trailing'), (105, 96.4, 'repair')], (opened, got))

            await c.execute('ALTER TABLE trade_sl_moves RENAME TO trade_sl_moves_x')
            await real('sl = 101')
            await c.execute('ALTER TABLE trade_sl_moves_x RENAME TO trade_sl_moves')
            check('B5: si anotar falla, el SL de la operación se guarda igual',
                  float(await c.fetchval('SELECT sl FROM real_trades WHERE id = 900001')) == 101 and len(await moves('real')) == 4)

            await c.execute('DELETE FROM paper_trades WHERE id = 900001')
            check('B6: borrar la de Paper borra lo suyo y no lo de Real con el mismo número', await moves('paper') == [] and len(await moves('real')) == 4)
            await c.execute(down)
            await c.execute(down)
            await real('sl = 102')
            check('B7: la bajada quita tabla, función y triggers, y el SL se sigue guardando',
                  await c.fetchval("SELECT to_regclass('trade_sl_moves') IS NULL AND to_regproc('record_trade_sl_move') IS NULL"))
        finally:
            await tr.rollback()
            await c.close()

    asyncio.run(main())

print('\nRESULTADO:', 'TODO OK' if fails == 0 else f'{fails} FALLA(N)')
sys.exit(1 if fails else 0)
