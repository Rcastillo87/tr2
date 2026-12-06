"""
p144 (D-85, dueño 05-dic): estrategia preferida por moneda para Real.
A. Estático: la migración agrega paper_strategy_configs.preferred (false por defecto) y un índice único parcial por
   moneda (una sola preferida); idempotente; la de bajada lo quita. El job de Real ordena las suscripciones con la
   preferida primero y luego por id; el motor las evalúa en ese orden (no las reordena).
B. Con PostgreSQL de pruebas (C5-04; si no, SKIP), en una transacción que se revierte: migración aplicada dos veces;
   las configuraciones existentes quedan sin preferida; dos preferidas de la misma moneda se rechazan (otra moneda sí);
   el ORDER BY EXACTO del job pone primero la suscripción de la configuración preferida.
Uso: cd python-engine && venv/bin/python ../tests/Forensic/preferred_config_test.py
Antes del parche: FALLAN A1–A4 (y B).
"""
import asyncio
import os
import re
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
UP = MIG / '2026_12_05_01_config_preferred.up.sql'
DOWN = MIG / '2026_12_05_01_config_preferred.down.sql'
up = UP.read_text(encoding='utf-8') if UP.exists() else ''
down = DOWN.read_text(encoding='utf-8') if DOWN.exists() else ''
IDX = 'paper_strategy_configs_preferred_symbol_uq'
check('A1: columna preferred (false por defecto) e índice único parcial por moneda; idempotente, espera corta',
      'ADD COLUMN IF NOT EXISTS preferred boolean DEFAULT false NOT NULL' in up
      and f'CREATE UNIQUE INDEX IF NOT EXISTS {IDX} ON paper_strategy_configs (symbol) WHERE preferred' in up
      and 'lock_timeout' in up)
check('A2: la de bajada quita índice y columna', f'DROP INDEX IF EXISTS {IDX}' in down
      and 'DROP COLUMN IF EXISTS preferred' in down)
job = (ROOT / 'app' / 'Jobs' / 'RealTradingAccountTickJob.php').read_text(encoding='utf-8')
m = re.search(r"PREFERRED_FIRST = '(.*?)'\s*\.\s*'(.*?)';", job, re.S)
ORDER = (m.group(1) + m.group(2)) if m else None
check('A3: el job de Real ordena: preferida de su moneda primero, luego por id',
      ORDER is not None and "->orderByRaw(self::PREFERRED_FIRST)->orderBy('real_strategy_subscriptions.id')" in job, ORDER)
eng = (ROOT / 'python-engine' / 'api' / 'v1' / 'real_trading.py').read_text(encoding='utf-8')
check('A4: el motor evalúa las suscripciones en el orden recibido (no las reordena)',
      'for sub in account.subscriptions:' in eng and not re.search(r'sort(ed)?\([^)]*subscriptions', eng))

if not require_test_db('B'):   # C5-04: nunca la base de producción
    pass
elif not (up and ORDER):
    check('B0: hay migración y orden para probar', False)
else:
    import asyncpg
    DB_DSN = test_dsn()

    async def main():
        c = await asyncpg.connect(DB_DSN)
        tr = c.transaction()
        await tr.start()
        try:
            st = await c.fetchval("INSERT INTO strategies (name) VALUES ('d-85') RETURNING id")
            async def cfg(sym):   # cada una de su backtest (una configuración por backtest y moneda)
                bt = await c.fetchval("""INSERT INTO backtests (strategy_id, symbols, interval, months, config_params,
                                         strategy_snapshot) VALUES ($1, '[]', '60', 24, '{}', '{}') RETURNING id""", st)
                return await c.fetchval("""INSERT INTO paper_strategy_configs (display_name, strategy_class, symbol, interval,
                                           params, backtest_id) VALUES ('d-85', 'X', $1, '60', '{}', $2) RETURNING id""", sym, bt)
            a = await cfg('D85USDT')
            await c.execute(up)
            await c.execute(up)
            b = await cfg('D85USDT')
            e = await cfg('E85USDT')
            n = await c.fetchval("SELECT count(*) FROM pg_indexes WHERE indexname = $1", IDX)
            pre = await c.fetchval("SELECT preferred FROM paper_strategy_configs WHERE id = $1", a)
            check('B1: aplicada dos veces: un índice; la configuración que ya existía queda sin preferida', n == 1 and pre is False, (n, pre))
            await c.execute("UPDATE paper_strategy_configs SET preferred = true WHERE id = $1", b)
            await c.execute("UPDATE paper_strategy_configs SET preferred = true WHERE id = $1", e)
            dup = None
            sp = c.transaction()
            await sp.start()
            try:
                await c.execute("UPDATE paper_strategy_configs SET preferred = true WHERE id = $1", a)
            except asyncpg.UniqueViolationError as ex:
                dup = type(ex).__name__
            finally:
                await sp.rollback()
            check('B2: una sola preferida por moneda (la segunda de D85USDT se rechaza; otra moneda sí puede)', dup == 'UniqueViolationError', dup)
            usr = await c.fetchval("INSERT INTO users (name, email, password) VALUES ('d-85', 'd-85@test.invalid', 'x') RETURNING id")
            acc = await c.fetchval("INSERT INTO broker_accounts (user_id, account_type, label) VALUES ($1, 'demo', 'd-85') RETURNING id", usr)
            subs = []
            for cf in (a, b):   # la de «a» se crea primero: sin preferida saldría primera
                subs.append(await c.fetchval("""INSERT INTO real_strategy_subscriptions (user_id, strategy, symbol, broker_account_id,
                                                paper_strategy_config_id) VALUES ($1, 'd-85', 'D85USDT', $2, $3) RETURNING id""",
                                             usr, acc, cf))
            got = [r['id'] for r in await c.fetch(f"SELECT id FROM real_strategy_subscriptions WHERE broker_account_id = $1 "
                                                  f"ORDER BY {ORDER}, real_strategy_subscriptions.id", acc)]
            check('B3: con el ORDER BY del job, la suscripción de la preferida va primero aunque se creó después', got == [subs[1], subs[0]], got)
            await c.execute("UPDATE paper_strategy_configs SET preferred = false WHERE id = $1", b)
            got = [r['id'] for r in await c.fetch(f"SELECT id FROM real_strategy_subscriptions WHERE broker_account_id = $1 "
                                                  f"ORDER BY {ORDER}, real_strategy_subscriptions.id", acc)]
            check('B4: sin preferida: el orden de siempre (por creación)', got == subs, got)
            await c.execute(down)
            gone = await c.fetchval("""SELECT count(*) FROM information_schema.columns WHERE table_name = 'paper_strategy_configs'
                                       AND column_name = 'preferred'""")
            check('B5: la de bajada quita la columna (y el índice con ella)', gone == 0, gone)
        finally:
            await tr.rollback()
            await c.close()

    asyncio.run(main())

print('\nRESULTADO:', 'TODO OK' if fails == 0 else f'{fails} FALLA(N)')
sys.exit(1 if fails else 0)
