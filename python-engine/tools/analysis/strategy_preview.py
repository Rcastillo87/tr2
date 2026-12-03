#!/usr/bin/env python3
"""
Vista previa de una estrategia NUEVA antes de guardarla en la pantalla (solo lectura): la misma prueba de «mira el
futuro» y el mismo smoke test que hace el guardado (BTC H1 y H4, ETH H1, últimos 90 días), más combinaciones extra.
Sirve para saber, antes de pegar el código en «Nueva Estrategia», si el guardado la aceptará y cuántas operaciones da.
No escribe nada: ni estrategias, ni backtests, ni configs.

Uso (desde python-engine/):
  venv/bin/python tools/analysis/strategy_preview.py --code ../docs/estrategias/binhv45.py \
      --config ../docs/estrategias/binhv45.config.json [--extra BTCUSDT:15,ETHUSDT:15] [--days 90]
Código de salida: 0 = el guardado la aceptaría · 1 = la rechazaría (mira el futuro / sin operaciones) · 2 = error.
"""
import argparse
import asyncio
import json
import os
import sys
from datetime import datetime, timedelta, timezone

sys.path.insert(0, os.getcwd())

SAVE_MATRIX = ["BTCUSDT:60", "BTCUSDT:240", "ETHUSDT:60"]   # = ValidateStrategyRequest.matrix (guardado)


async def trades_for(code: str, config: dict, combo: str, days: int) -> str:
    from api.v1.backtest import BacktestRequest, run_backtest
    symbol, _, interval = combo.partition(':')
    end = datetime.now(timezone.utc).date() - timedelta(days=1)
    start = end - timedelta(days=days - 1)
    req = BacktestRequest(strategy='vista-previa', strategy_code=code, strategy_config=config, symbol=symbol,
                          interval=interval, start_date=start.isoformat(), end_date=end.isoformat(),
                          walk_forward=False, monthly_breakdown=False)
    try:
        out = await run_backtest(req)
    except Exception as e:   # noqa: BLE001 - se informa y se sigue con la próxima combinación
        return f"error ({str(getattr(e, 'detail', e))[:120]})"
    m = out['result']['metrics']
    return f"{int(m['total_trades'])} operaciones · retorno {m.get('total_return_pct')} % (parámetros por defecto)"


async def main(argv=None) -> int:
    ap = argparse.ArgumentParser(description='Vista previa de una estrategia nueva (solo lectura)')
    ap.add_argument('--code', required=True)
    ap.add_argument('--config', required=True)
    ap.add_argument('--extra', default='', help='combinaciones extra símbolo:intervalo separadas por coma')
    ap.add_argument('--days', type=int, default=90)
    a = ap.parse_args(argv)
    from dotenv import load_dotenv
    load_dotenv(os.path.join(os.getcwd(), '.env'))
    from api.v1.backtest import BACKTEST_SLOT, get_pool
    from backtesting import lookahead
    from db import close_pools
    code = open(a.code, encoding='utf-8').read()
    config = json.load(open(a.config, encoding='utf-8'))
    pool = await get_pool()
    try:
        reason = await lookahead.guard_code(pool, BACKTEST_SLOT, code, config, SAVE_MATRIX)
    finally:
        await pool.close()
    print(f"== {os.path.basename(a.code)}")
    print('Mira el futuro: ' + ('NO (aprobada)' if reason is None else f'RECHAZO: {reason}'))
    save_trades = 0
    extra = [c.strip() for c in a.extra.split(',') if c.strip() and c.strip() not in SAVE_MATRIX]
    for combo in SAVE_MATRIX + list(dict.fromkeys(extra)):
        txt = await trades_for(code, config, combo, a.days)
        print(f"  {combo:14} {'(guardado)' if combo in SAVE_MATRIX else '(extra)   '} {txt}")
        if combo in SAVE_MATRIX and txt[0].isdigit():
            save_trades += int(txt.split()[0])
    await close_pools()
    ok = reason is None and save_trades > 0
    print('Guardado: ' + ('la pantalla la ACEPTARÍA' if ok else 'la pantalla la RECHAZARÍA'
                          + ('' if reason is not None else ' (ninguna operación en BTC H1/H4 ni ETH H1)')))
    return 0 if ok else 1


if __name__ == '__main__':
    try:
        sys.exit(asyncio.run(main()))
    except Exception as e:   # noqa: BLE001
        print(f'No se pudo hacer la vista previa: {e}')
        sys.exit(2)
