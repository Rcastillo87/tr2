"""
D-73 (p129): la migración de columnas del cierre parcial y el cambio de las 6 configs (50 % en el TP).
A. Estático: la migración solo agrega columnas NULL (idempotente) y la bajada las quita; el cambio toca solo las 6 configs
   de la decisión, en una transacción, deja registro y tiene su vuelta atrás.
B. Con PostgreSQL de pruebas (C5-04; si no, SKIP), en una transacción que se revierte:
   migración dos veces sin error y bajada · el cambio pone 50 % y, sin trailing propio, ATR 2,5× solo tras el parcial;
   con trailing propio lo conserva; otra config no cambia; una que ya lo tiene no se toca; idempotente; registro en
   strategy_config_changes · la vuelta atrás deja los parámetros exactos de antes y no pisa una config cambiada después.
Uso: cd python-engine && venv/bin/python ../tests/Forensic/d73_datafix_test.py
"""
import asyncio
import json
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
UP = (MIG / '2026_11_30_01_tp1_partial.up.sql').read_text(encoding='utf-8')
DOWN = (MIG / '2026_11_30_01_tp1_partial.down.sql').read_text(encoding='utf-8')
FIX = (ROOT / 'ops' / 'datafix' / '2026_11_30_d73_tp1_partial.sql').read_text(encoding='utf-8')
REV = (ROOT / 'ops' / 'datafix' / '2026_11_30_d73_tp1_partial_revert.sql').read_text(encoding='utf-8')
code = lambda s: '\n'.join(l for l in s.splitlines() if not l.lstrip().startswith('--'))  # noqa: E731

add_lines = [l.strip() for l in code(UP).splitlines() if 'ADD COLUMN' in l]
adds = [re.match(r'ADD COLUMN IF NOT EXISTS (\w+)', l).group(1) for l in add_lines
        if re.search(r'\sNULL[,;]$', l)]
drops = re.findall(r'DROP COLUMN IF EXISTS (\w+)', code(DOWN))
check('A1: la migración agrega 11 columnas NULL (sin default ni NOT NULL) y la bajada quita las mismas',
      len(adds) == 11 and 'NOT NULL' not in code(UP) and 'DEFAULT' not in code(UP) and sorted(adds) == sorted(drops),
      (adds, drops))
check('A2: el cambio toca solo las 6 configs de la decisión, en una transacción, idempotente y con registro',
      'id IN (59, 68, 77, 81, 88, 89)' in FIX and "NOT (params ? 'tp1_close_pct')" in FIX
      and code(FIX).strip().startswith('BEGIN;') and code(FIX).strip().endswith('COMMIT;')
      and 'INSERT INTO strategy_config_changes' in FIX and "'p129 D-73'" in FIX)
check('A3: la vuelta atrás restaura old_params solo si la config no cambió después', 'p.params = c.new_params' in REV
      and 'SET params = c.old_params' in REV)


def body(sql: str) -> str:
    """El cuerpo sin BEGIN/COMMIT/SET LOCAL (la prueba corre dentro de su propia transacción, que se revierte)."""
    keep = [l for l in sql.splitlines() if l.strip() not in ('BEGIN;', 'COMMIT;') and not l.startswith('SET LOCAL')]
    return '\n'.join(keep)


async def db_part():
    import asyncpg
    conn = await asyncpg.connect(test_dsn())
    tr = conn.transaction()
    await tr.start()
    try:
        await conn.execute(UP)
        await conn.execute(UP)
        cols = await conn.fetchval("SELECT count(*) FROM information_schema.columns WHERE column_name LIKE 'tp1_%'"
                                   " AND table_name IN ('paper_trades', 'real_trades')")
        check('B1: migración dos veces sin error: 11 columnas', cols == 11, cols)
        await conn.execute("SET LOCAL session_replication_role = replica")   # sin backtests de verdad (FK)
        base = dict(sl_pct=1.0, tp_pct=2.0, strategy_code='x')
        rows = {59: base, 68: dict(base, trailing_mode='fixed', trailing_distance_pct=1.0), 70: base,
                77: dict(base, tp1_close_pct=50)}
        for i, p in rows.items():
            await conn.execute("INSERT INTO paper_strategy_configs (id, display_name, strategy_class, symbol, interval,"
                               " params, backtest_id) VALUES ($1, 'c', 'DynamicStrategy', $3, '240', $2::jsonb, 1)",
                               i, json.dumps(p), f'X{i}')
        out = await conn.fetch(body(FIX))
        got = {r['id']: json.loads(r) if isinstance(r, str) else r for r in
               [dict(x) for x in await conn.fetch("SELECT id, params FROM paper_strategy_configs ORDER BY id")]}
        par = {i: (json.loads(v['params']) if isinstance(v['params'], str) else v['params']) for i, v in got.items()}
        check('B2: sin trailing propio: 50 % y ATR 2,5× solo tras el parcial', par[59] == dict(
            base, tp1_close_pct=50, trailing_mode='atr', trailing_atr_mult=2.5, trailing_after_tp1=True), par[59])
        check('B3: con trailing propio: 50 % y conserva el suyo', par[68] == dict(rows[68], tp1_close_pct=50), par[68])
        check('B4: otra config no cambia y una que ya lo tiene no se toca', par[70] == base and par[77] == rows[77],
              (par[70], par[77]))
        check('B5: la salida lista las 2 cambiadas', [r['id'] for r in out] == [59, 68], [dict(r) for r in out])
        again = await conn.fetch(body(FIX))
        log = await conn.fetch("SELECT paper_strategy_config_id, changed_keys FROM strategy_config_changes"
                               " WHERE source = 'p129 D-73' ORDER BY 1")
        check('B6: idempotente y con registro (claves nuevas)', again == [] and [r[0] for r in log] == [59, 68]
              and list(log[0][1]) == ['tp1_close_pct', 'trailing_after_tp1', 'trailing_atr_mult', 'trailing_mode'],
              [tuple(r) for r in log])
        await conn.execute("UPDATE paper_strategy_configs SET params = params || '{\"sl_pct\": 3}'::jsonb WHERE id = 68")
        rev = await conn.fetch(body(REV))
        p59 = await conn.fetchval("SELECT params FROM paper_strategy_configs WHERE id = 59")
        p59 = json.loads(p59) if isinstance(p59, str) else p59
        check('B7: vuelta atrás: #59 con los parámetros exactos de antes; #68 (cambiada después) no se pisa',
              p59 == base and [(r['id'], r['estado'][:2]) for r in rev] == [(59, 're'), (68, 'NO')],
              (p59, [dict(r) for r in rev]))
        await conn.execute(DOWN)
        left = await conn.fetchval("SELECT count(*) FROM information_schema.columns WHERE column_name LIKE 'tp1_%'"
                                   " AND table_name IN ('paper_trades', 'real_trades')")
        check('B8: la bajada quita las columnas', left == 0, left)
    finally:
        await tr.rollback()
        await conn.close()


if require_test_db('B (base de pruebas)'):
    asyncio.run(db_part())
print('TODO OK' if fails == 0 else f'{fails} FALLOS')
sys.exit(1 if fails else 0)
