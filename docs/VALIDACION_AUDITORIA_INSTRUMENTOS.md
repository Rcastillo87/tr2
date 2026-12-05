# Auditoría de instrumentos — backtest, búsqueda, Paper y Real (05-dic)

> Pedido del dueño (05-dic): «auditar cada instrumento usado en backtesting… que de verdad haga lo que debería y no
> esté inflando ningún resultado… también en búsqueda, Paper y Real… dame una tabla con los campos, el resultado y su
> validación». **Método (PROMPT_MAESTRO §6.0):** lectura del código (motor `backtesting/engine.py`, `metrics.py`,
> `api/v1/backtest.py`, `cli/param_search.py`, `trading/paper_trader.py`, `trading/real_trader.py`,
> `base_strategy.py`) y medición de solo lectura en el servidor (`lectura_intravela.sh`, 05-dic). Clasificación:
> **defecto**, **sugerencia** o **refutado**. Arreglos en p141 (D-82), instalado el 05-dic (`ff15ed5`).

## Conclusión
El backtest **no infla de forma importante**. La búsqueda usa el mismo motor, la misma carga de velas
(`load_backtest_data`) y los mismos costos (comisión 0,055 %, slippage 0,05 %) que el backtest de la pantalla; Paper
aplica la misma regla minuto a minuto. Hallazgos: **2 defectos** (D-1 Real, D-2 búsqueda) y **2 sugerencias**
aprobadas (S-1 Real, S-3 15m/30m). Todos en p141.

## Tabla por campo

| Campo | Backtest / búsqueda | Paper | Real | Validación |
|---|---|---|---|---|
| Señal de entrada (código) | Entrada al open de la vela siguiente; guardia de «mira el futuro» al guardar y diaria (R-21) | Mismo `compute_signals`, velas cerradas | Igual + descarta señales viejas (D-76) | ✅ refutado (no infla); Real puede operar algo menos |
| Solo largos / cortos | `allows_side` | Igual | Igual | ✅ |
| Régimen (ADX, ambiguo, permitidos) | `classify_regime` con todo el historial | Últimas 500 velas (ADX ya convergió) | Igual que Paper | ✅ |
| Macro H4 / BTC | Solo H4 cerradas | Igual | Igual | ✅ |
| Volumen | `compute_signals` | Igual | Igual | ✅ |
| SL fijo / ATR | `with_levels` por config (la caché de señales de la búsqueda no comparte niveles ATR) | Igual | Igual | ✅; el stop se llena en el nivel + slippage (salto de precio despreciable en cripto) |
| TP fijo / R / ATR | SL y TP en la misma sub-vela: SL primero (pesimista) | Igual | Bybit | ✅ |
| Cierre parcial en el TP | Al tocar; sin 1m el resto sigue desde la vela siguiente | Igual | Orden límite (tocar ≠ llenar; paga maker) | ⚠️ mínimo, no se corrige |
| Break-even | Minuto a minuto | Igual | Precio actual + extremos de 1m desde la entrada | ✅ |
| Trailing fijo + activación | Minuto a minuto | Igual | Nativo de Bybit (tick a tick) | ✅ |
| Trailing ATR / escalonado | Mecha de cada minuto | Igual | Solo el precio del momento, una vez por minuto | ⚠️ **S-1** (p141) |
| Trailing solo para el resto (fijo) | Espera al parcial | Espera | **Se armaba al abrir** | ❌ **D-1** (p141) |
| Trailing solo para el resto (ATR) | Espera | Espera | Espera | ✅ |
| Duración máxima / solo en ganancia | Al cierre de la vela | Igual | Igual (precio actual) | ✅ |
| Señal opuesta | `opposite_exit_rule` | Igual | Igual | ✅ |
| Protección por volatilidad (JSON) | Misma regla | Igual | Igual | ✅ |
| Comisión | Entrada y salida | Igual | Real de Bybit | ✅ (parcial: backtest pesimista) |
| Slippage | En contra en cada ejecución | Igual | Precio real | ✅ |
| Funding | Pesimista en los bordes | Real | Real | ✅ |
| Riesgo por operación | 1 % del saldo, compuesto, tope de apalancamiento | Igual | Misma fórmula sobre el saldo real | ✅ |
| Velas de 1m dentro de la vela | Desde 1h; **15m/30m con vela completa** | Siempre 1m | 1m / Bybit | ⚠️ **S-3** (p141): medido abajo |
| Métricas | Sin `end_of_data` (D-35); Sharpe diario; ganadora = neto > 0 | — | — | ✅ |
| «Drawdown bajo» / DD de la búsqueda | Caída solo con cierres | — | — | ❌ **D-2** (p141) |

## Medición intravela (servidor, 05-dic, 6 meses, BTC y ETH, 10 estrategias activas)
Diferencia de retorno «vela completa − con 1m» (positivo = la vela completa infla):

| Temporalidad | Config | Media | Infla / baja (> 0,5 pp) | Peor |
|---|---|---|---|---|
| 15m | la de la estrategia | −0,10 pp | 0 / 2 de 20 | — |
| 15m | BE 1 % + trailing fijo 1 % | +0,37 pp | 5 / 1 de 20 | FSupertrend ETH +2,7 |
| 1h | la de la estrategia | +0,58 pp | 6 / 2 de 20 | +4,96 |
| 1h | BE + trailing | +1,50 pp | 8 / 2 de 20 | FSupertrend ETH +10,75 |

1h ya usaba 1m en backtest y búsqueda (la fila mide qué pasaría sin 1m: confirma que hace falta). Con datos
sintéticos (paseo aleatorio) la vela completa salía 0,4 pp **peor**; con velas reales el trailing con vela completa sube
el SL con el máximo y no revisa la mecha contraria de la misma vela → algo optimista. Por eso S-3.

## Hallazgos y arreglos (p141)
- **D-1 · Defecto (Real).** Trailing fijo (nativo) + «trailing solo para el resto» + orden parcial: `open_trade` armaba
  el trailing de Bybit al abrir; backtest y Paper lo mueven solo después del parcial. La búsqueda de p140 prueba esa
  combinación (fijo 1/1,5/2,5 %). Arreglo: `native_trailing_waits()`; al abrir no se arma; el monitor lo arma cuando
  la parte se llena (`_arm_native_after_partial`, sin activePrice si el TP ya pasó la activación → Bybit lo activa
  enseguida, como el backtest desde el minuto siguiente) y reintenta cada ciclo hasta que Bybit lo acepte
  (registro `trailing_native_armed`). Antes del parcial no se lee ni se sincroniza el trailing nativo.
- **D-2 · Defecto leve (búsqueda).** «Drawdown bajo» y la columna «DD máx» usaban la caída de cierres; el motor ya
  calcula la flotante (`max_drawdown_floating_pct`, con la operación abierta). Arreglo: la búsqueda guarda `ddf`;
  `summarize()` da `max_drawdown_floating_pct` (búsquedas anteriores: la de cierres); etiqueta y columna la usan. La
  calificación (estrellas, D-70) no cambia: sigue igual que la pantalla de backtest.
- **S-1 · Sugerencia aprobada (Real).** Trailing ATR/escalonado del bot: precio = el más favorable entre el actual y la
  mecha de las velas de 1m cerradas de los últimos 3 min (`TRAIL_LOOKBACK`; nunca antes de la entrada ni, con trailing
  solo para el resto, antes del parcial). Si ese SL ya no protege (el precio volvió), el del precio actual.
- **S-3 · Sugerencia aprobada (backtest/búsqueda).** `load_backtest_data` carga 1m para toda temporalidad mayor que
  1m (antes desde 1h). La caché de 1m de la búsqueda se comparte entre temporalidades (mismo rango). Cada prueba de
  15m cuesta ≈ 4 veces la de 1h (medido): la estimación de la ventana de búsqueda para 15m pasa de 3 a 5 min por moneda.
- **Sin cambio:** parcial con orden límite (tocar ≠ llenar), stop sin salto de apertura, ADX con 500 velas en vivo.

## Pruebas
`audit_p141_test.py` (A1–A6, T1–T3, V1–V2, B1) y `search_floating_dd_test.php` (F1–F6): fallan con el código
anterior; mutaciones 17/17; regresión completa.
