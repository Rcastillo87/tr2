# TR2 — Trading algorítmico

Plataforma de trading algorítmico sobre **Bybit (perpetuos USDT)**: backtesting honesto, búsqueda de configuraciones, paper trading y trading real con la misma lógica. Maneja dinero real: **ningún resultado se da por bueno sin probarlo**.

> Repositorio: `Rcastillo87/tr2` · Servidor: `srv685835` · Raíz: `/home/tr2/htdocs/tr2.srv685835.hstgr.cloud`

---

## Contenido

1. [Reglas de oro](#1-reglas-de-oro)
2. [Arquitectura](#2-arquitectura)
3. [Estructura del proyecto](#3-estructura-del-proyecto)
4. [Módulos](#4-módulos)
5. [Puesta en marcha y migración a otro servidor](#5-puesta-en-marcha-y-migración-a-otro-servidor)
6. [Operación diaria](#6-operación-diaria)
7. [Pruebas forenses](#7-pruebas-forenses)
8. [Cómo hacer cambios](#8-cómo-hacer-cambios)
9. [Diferencias conocidas y pendientes](#9-diferencias-conocidas-y-pendientes)

---

## 1. Reglas de oro

| Regla | En la práctica |
|---|---|
| **Cero asumir** | Todo cambio se valida con logs, pruebas forenses o consultas a la base. Si no se probó, no funciona. |
| **Backtest pesimista** | Peor escenario siempre: cero look-ahead, comisión 0.055 % por lado, slippage 0.05 % por lado, SL primero si en la misma vela se tocan SL y TP. |
| **Cero parámetros quemados** | Todo valor de la UI viaja intacto al motor; los umbrales operativos viven en `config/` y `.env`. |
| **Integridad de datos** | Si no hay velas de 1m que cubran el rango, no se usan. El collector **nunca borra** datos para "reparar"; solo la recarga y la invalidación explícitas borran, en una transacción y con registro (y copia de las velas) en `ohlcv_deletions`. |
| **Misma lógica en todos lados** | Backtest, paper y real usan el mismo constructor de estrategia y el mismo `compute_signals`. Toda lectura de velas pasa por `collectors/bars.py` (orden garantizado, aviso `[BARS]` si la base entregó algo desordenado). |
| **No romper el diseño** | Cambios de vistas solo con maqueta aprobada. |

---

## 2. Arquitectura

| Capa | Tecnología | Dónde corre |
|---|---|---|
| Web / UI | Laravel 13 · PHP 8.4 · Blade + Tailwind · SweetAlert2 | CloudPanel (Nginx + PHP-FPM) |
| Colas | Laravel Horizon · Redis | systemd `trading2-horizon` |
| Motor | FastAPI · Python 3.12 · Pandas/NumPy · asyncpg | systemd `trading2-engine` (`127.0.0.1:8002`, 1 worker) |
| Datos | PostgreSQL 16 + TimescaleDB 2.27 (`ohlcv_data` comprimida; `enable_ordered_append=off` y `plan_cache_mode=force_custom_plan` a nivel de base) | local |
| Exchange | Bybit v5 (`api.bybit.com`; demo en `api-demo.bybit.com`) | — |

```mermaid
flowchart LR
    B[(Bybit API)] -->|velas cada minuto| C[Collector · motor]
    C -->|UPSERT| D[(ohlcv_data · TimescaleDB)]
    W[Vigilante · cron 5 min] -.->|si se atrasa: corre el collector directo| C
    V[Validación diaria 04:00] -->|compara vs Bybit y repara| D
    U[UI Laravel] -->|parámetros| M[Motor FastAPI]
    D --> M
    M -->|backtest / búsqueda| U
    H[Horizon] -->|tick cada minuto| P[Paper]
    H -->|tick cada minuto| R[Real · Bybit]
    P --> M
    R --> M
    W -.-> A[Avisos 🔔]
    V -.-> A
```

**Laravel** es dueño de la UI, los usuarios, las colas y la programación de tareas. **Python** es dueño de toda la matemática: indicadores, señales, motor de backtest, paper, órdenes a Bybit y collector. Se hablan por HTTP interno con la cabecera `X-Internal-API-Key`.

---

## 3. Estructura del proyecto

```
app/
  Console/Commands/CollectorWatchdog.php   vigilante del collector (cron, sin Horizon)
  Http/Controllers/                        Backtesting, Strategy, ParamSearch, Notification, CollectorConfig, Trading…
  Jobs/                                    ticks de paper/real, collector, validación, búsquedas
  Services/                                ParamSearchService, BacktestFromSearch, StrategyConfigSync, SystemAlerts
  Notifications/SystemAlert.php            aviso en la plataforma (canal database)
config/trading.php                         URL del motor, clave interna, vigilante
database/sql-migrations/                   migraciones SQL numeradas (up/down) — se aplican a mano, en orden
database/schema/pgsql-schema.sql           estructura del esquema public (sin datos); regenerar: bash ops/schema_dump.sh > …
ops/                                       dbsql.sh, schema_dump.sh, search_audit.sh, ohlcv_rewrite_chunk.sh, datafix/, logrotate-tr2.conf
python-engine/
  main.py · start.py                       FastAPI (uvicorn 127.0.0.1:8002)
  api/v1/                                  backtest, paper_trading, real_trading, collector, broker, prices, regime
  backtesting/                             motor de backtest y estrategias base
  trading/                                 paper, real, risk_manager (kill switch)
  collectors/                              ohlcv_collector (Bybit), broker_resolver, bars (velas en orden), funding_collector
  tools/analysis/                          filter_audit (auditoría de filtros) y análisis manuales
  cli/                                     param_search, collector_validate, collector_repair, backfill_bybit
  db.py                                    pools asyncpg compartidos (backtest / live / json)
resources/views/                           Blade (param-search/, notifications/, layouts/bell*)
routes/web.php · routes/console.php        rutas y tareas programadas
tests/Forensic/                            pruebas forenses (ver §7)
docs/PROMPT_MAESTRO.md                     instrucciones para quien retome el proyecto (V7.8)
docs/BITACORA.md                           bitácora de cambios (incluye base de datos y servidor)
docs/CERTIFICACION_AUDITORIA.md            estado de los 70 hallazgos de las auditorías externas (parche y prueba de cada uno)
docs/DECISIONES_DUENO.md                   decisiones del dueño vigentes (consultar antes de preguntar; no se cambian sin su pedido)
docs/VALIDACION_AUDITORIA_INSTRUMENTOS.md  última validación (instrumentos: backtest, búsqueda, Paper, Real)
docs/FASE12_ESTADISTICA.md                 decisiones estadísticas de la Fase 12 (todas decididas: D-34, D-38, D-41, D-67)
docs/archive/                              documentos y resultados viejos
```

Los parches ya no dejan `.bak` dentro del proyecto: los originales quedan en `/root/patches/<parche>/orig/`.

---

## 4. Módulos

### Roles

| Rol | Ve |
|---|---|
| `admin` | Todo: estrategias, backtesting, búsqueda, data collector, usuarios, paper, real, avisos del sistema |
| `consultor` | Backtesting (herramientas de análisis) |
| `inversionista` | Paper y Real (su propia cuenta) |

**Usuarios: se inactivan, no se eliminan** (el borrado propio desde Perfil está deshabilitado). Inactivar (Usuarios) elimina sus suscripciones Real para que al reactivarlo elija de nuevo; las que tienen operaciones vivas siguen, **sin entradas**, hasta que esas operaciones terminen su ciclo (gestión y salida por señal opuesta) y luego se eliminan solas (cada 5 min), aunque el usuario ya esté reactivado. Un usuario inactivo nunca abre posiciones, aunque se inactive por SQL. Sus trades (historial) se conservan. Reglas completas: `docs/DECISIONES_DUENO.md` (D-02 a D-05).

### Backtesting (`/backtesting`)
- 24 meses de calendario completos hasta el último mes cerrado. Velas de 1m para las salidas cuando cubren el rango (≥ 98 %); si no, se descartan (regla de integridad). Una vela a la que le faltan minutos se evalúa como vela completa con SL primero (aviso en pantalla).
- **Hora de salida = minuto del evento** (con 1m). Una posición abierta al final del rango se muestra valorada al último cierre con motivo `end_of_data` y **no cuenta en las métricas** (D-35, aviso). Con huecos en las velas el backtest corre igual y el Log de Errores dice cuántos y el mayor (D-36).
- **Parámetros validados** con las mismas reglas en Laravel y Python (`python-engine/backtesting/request_rules.json`): se rechaza lo imposible (SL/TP fuera de 0–100 %, saldo o comisión negativos, modos o intervalos que no existen, trailing escalonado sin pasos) con un mensaje en español. El JSON de la estrategia editado en el formulario se **fusiona** con el de la estrategia (lo no escrito se conserva). La protección por volatilidad solo se envía si viene en el request; si no, manda el JSON.
- **Funding de Bybit** descontado en cada trade (pesimista: paga si la liquidación coincide con la entrada o la salida; cobra solo si cae estrictamente dentro).
- **Filtros de apertura:** régimen con **regímenes permitidos** (por defecto los de la estrategia; aviso si con la elección el filtro no bloquea nada), volumen mínimo, tendencia macro H4 (EMA 50) y **tendencia de BTC** (EMA 50 H4 de BTC; solo altcoins; sin velas de BTC no opera). Todos sin mirar al futuro.
- **Estrategias que miran el futuro** (R-21, p84): al crear o editar una estrategia, el smoke test compara cada vela calculada con todo el historial contra la misma vela calculada solo con las velas hasta ella (BTCUSDT H1 y H4, 100 velas); si cambia la señal o algún indicador, no se guarda y se muestra el motivo. Revisión diaria de todas las estrategias y configs activas (`backtesting/lookahead.py`; a mano: `tools/analysis/lookahead_probe.py --control tests/Forensic/fixtures/vwap_tendencia_19nov.py`).
- **SL y TP automáticos (D-45, p92–p93; opcionales y por separado):** en el formulario, «Stop Loss»: Fijo (%) o Automático (`sl_atr_mult` × ATR(14) / cierre de la vela de la señal, acotado a [`sl_min_pct`, `sl_max_pct`]); «Take Profit»: Fijo (%), Veces el SL (`tp_r_mult`) o Automático (`tp_atr_mult` × ATR). Con SL automático el break-even va en veces el SL (`be_r_mult`). Los % fijos quedan de respaldo (sin ATR). Mismo cálculo en backtest, Paper y Real (`backtesting/auto_levels.py`); la búsqueda puede probar Fijos (default), Automáticos o Los dos. Apagado general: `SLTP_AUTO_ENABLED=false` en `python-engine/.env` + reiniciar el motor (D-49).
- Estrellas = `RatingHelper::calculate(win rate, Sharpe, PF, retorno mensual, consistencia)` por moneda, promediadas.
- **Guardar** guarda en el historial. **Implementar en Paper** es la aprobación. Editar un backtest implementado sincroniza su config en Paper y Real (`StrategyConfigSync`); las posiciones abiertas conservan su `config_snapshot` hasta cerrar.

### Búsqueda de configuración (`/strategies` → 🔍 Buscar; resultados en «Resultados de búsqueda»)
- Prueba SL, TP, break-even, trailing, cierre parcial, filtros y duración con el mismo cargador de datos y el mismo motor que el backtest (`load_backtest_data`): **búsqueda = backtest**. Una sola búsqueda, sin enfoque (p140).
- **Por etapas** (`cli/staged_search.py`, D-75/D-87): 1 SL/TP en cuadrícula, con y sin trailing, eligiendo por zona; 2a–2c gestión (break-even, trailing, activación, cierre en el TP); 3a–3c filtros. Después compiten las configuraciones del **historial** de backtests, un **sorteo** de 200 configuraciones completas y un **refinamiento** de las mejores. ≈ 1.000 pruebas por moneda y temporalidad. En cada etapa pasan las 5 mejores por ganancia, por win rate y por consistencia.
- **Tres tramos** (D-38 1A): Elegir (primer 60 %, el único que elige), Validación (20 %, nunca elige) y Prueba final (último 20 %, solo informa). Un trade que cruza un corte no cuenta en ningún tramo (N-03; la fila dice cuántos).
- **Gana** en una moneda = gana al elegir **y** en la validación, con **45 operaciones o más** en los 24 meses. **Solo se guarda** lo que tiene **+16 % o más** en los 24 meses (D-89, fijo; antes +5 % y 30). Por temporalidad: se acepta si gana en ≥ 3/4 de las monedas, con métricas de todas.
- **Orden:** gana la prueba final → retorno → estrellas → consistencia → menor caída (p150).
- **Pantalla «Resultados de búsqueda»:** una tarjeta por configuración, con el mismo diseño que el Historial de backtests (`param-search/_cards.blade.php`, compartido); métricas con consistencia, PF, DD, Trades, Win rate, Sharpe y **Edge** por operación (retorno ÷ operaciones; verde ≥ 0,70 %, ámbar 0,30–0,69 %, rojo < 0,30 %; con Edge alto, etiqueta «🎯 Edge alto»). Los filtros de etiquetas muestran su umbral; sin filtro de pérdidas prolongadas (la alerta sigue en la tarjeta) (D-92, D-94).
- Corre en la cola `research` (1 proceso, `nice 19` + `ionice`). Al terminar borra (con respaldo y registro) lo tapado por ella y lo que no llega a los mínimos. ↻ Rebuscar desde 1 mes. Auditoría de cobertura: `ops/search_audit.sh` (p151).

### Paper trading (`/paper-trading`)
Tick cada minuto (`PaperTradingTickJob`, único). Misma estrategia, comisión, slippage y **funding** (`paper_trades.funding`) que el backtest. Entra al precio del tick (≤ 1–2 min después del cierre de vela). Decide si una señal ya se usó con la misma regla que el motor y guarda como hora de salida la del evento (minuto de 1m). Vigila SL/TP solo con minutos de 1m ya completos en la base (el siguiente ya está guardado: R-22, p83), y decide entradas solo con la vela completa (D-39, p76). No salta un hueco del 1m: espera la reparación y, si a las 26 h sigue, usa la vela completa con SL primero; si la serie de 1m entera lleva 26 h detenida, el tramo final también se evalúa así, vela a vela; si la fuente no tiene ninguna vela de 1m del símbolo, se evalúa así desde el principio (no hay reparación que esperar). Paridad verificable con `tools/analysis/compare_paper_vs_backtest.py --config <id>`. Cierre parcial en el TP (`tp1_close_pct`) igual que el backtest (D-73). **Pausar / encender** desde su pantalla (D-84): pausado no abre ni revierte y sigue vigilando las abiertas; al encender se puede borrar todo su historial (con respaldo JSON en `storage/app/paper_backups/`).

### Trading real (`/trading`)
- Cuentas Bybit por usuario (claves API con permisos de **Contratos: Órdenes + Posiciones**; nunca retiros). Cuentas demo = Bybit **Demo Trading** (`api-demo.bybit.com`).
- Tick cada minuto por cuenta (`RealTradingTickJob`), conciliación cada 5 min (`RealTradingReconcileJob`), circuit breaker por pérdida máxima cada minuto (también para operaciones dudosas vivas: cierra solo con certeza, D-68).
- **Pausar una suscripción** no abre nada más, pero su operación abierta termina el ciclo completo (incluida la salida por señal opuesta). Con la config Paper apagada, la operación sigue con SL/TP/BE/trailing/tiempo sin señal opuesta (`docs/DECISIONES_DUENO.md` D-03, D-05).
- SL/TP en el servidor de Bybit (trading-stop); BE, trailing y cierre por tiempo los gestiona el tick. El trailing fijo es nativo de Bybit y la DB solo toma su nivel cuando se activó (precio en el `activePrice`), como el backtest y Paper. En un cierre nativo de Bybit la hora de salida es la del closed-pnl. Misma regla de señal ya operada que Paper y el motor.
- Órdenes idempotentes (`orderLinkId` guardado antes de enviar; un `pending_open` se recupera preguntando por esa orden). Chequeo de liquidación al abrir.
- **Señal vencida** (D-76): no abre si pasaron más de 10 min desde el cierre de la vela de la señal o el precio ya recorrió más del 25 % del camino al TP (`señal vencida` en engine.log).
- **Cierre parcial en el TP** (D-73): orden límite «solo reducir» al precio del TP; con «trailing solo para el resto», el trailing nativo se arma cuando la parte se llena (D-82).
- **Suscripciones siguen a Paper** (D-69): implementar en Paper no agrega nada a Real; el dueño elige en «Agregar configuración». **Prioridad en Real** (D-85): si dos suscripciones de la misma moneda dan señal a la vez, abre la marcada con ★ en el Historial. El inversionista no ve nombres de estrategias (D-71, D-72).
- **Cerrar a mano** (D-95): botón «Cerrar» en las operaciones `open` de `/trading`; cierra toda la posición en Bybit con la lógica de siempre (`POST /v1/real/close-trade`, turno exclusivo de la cuenta), motivo `manual_close`, auditado; la suscripción sigue activa.
- **Plan de riesgo por cuenta** (D-137, `/trading/accounts`): tope de pérdida del mes, suscripciones con su riesgo (la suma de lo que gasta cada una no pasa del tope), semáforo de tamaño y semáforo negro. Pausa de 1–30 días al llegar al tope y máximo de trades abiertos (D-66). **Avisos de broker** (`broker_events`) en la campana del dueño.

### Data Collector (`/collector`)
- 12 monedas (BTC, ETH, SOL, XRP, ZEC, HYPE, ENA, DOGE, SUI, NEAR, 1000PEPE, LINK) × 1m, 5m, 15m, 1h, 2h, 4h, 1D = **84 series**, historia desde 2024-06-01 (BNB estuvo desactivada y volvió en diciembre: la lista vigente es la de `/collector`).
- Cada minuto: `CollectOhlcvDataJob` → `/v1/collector/run` (4 series en paralelo, UPSERT; nunca dos corridas a la vez).
- **Funding:** la reparación diaria de las 04:00 lo pone al día para las monedas activas; si una pasa de 30 h sin funding, aviso «Funding atrasado» en la campana (se cierra solo).
- **Vigilante** (`collector:watchdog`, cron cada 5 min, no depende de Horizon): revisa el motor, el atraso real de cada serie y si la cola corre el collector. Si algo se atrasa, corre el collector directo. Reinicia el motor o Horizon tras 3 revisiones seguidas con falla (máximo 1 vez cada 30 min por servicio) si está habilitado en `.env`.
- **Validación diaria 04:00 (America/Bogota)**: compara las últimas 300 velas cerradas de cada serie con Bybit y el historial completo (velas esperadas vs guardadas, sin `lag()`). Luego **repara** lo que falle: vuelve a descargar de Bybit y guarda con UPSERT, **nunca borra**, máximo 7 días por serie por pasada. Los días que Bybit tampoco tiene completos se registran en `storage/app/collector_bybit_gaps.json` y dejan de contar como huecos.

### Avisos (🔔 en la cabecera · `/avisos`)
- Tabla `notifications` (canal database, envío síncrono: no depende de Horizon). Retención 30 días.
- **Sistema** (collector, motor, cola, validación, reparación, búsquedas) → solo el **admin**. **Broker** → solo el **dueño de la cuenta** (`SystemAlerts::notifyUser`).
- Sin spam: un incidente avisa al abrirse y al cerrarse ("Duró X min"), no cada 5 minutos.

---

## 5. Puesta en marcha y migración a otro servidor

### Requisitos
Ubuntu 24.04 · PHP 8.4 (+ pgsql, redis, mbstring, xml, curl, zip) · Composer · Node 20+ · Python 3.12 + venv · PostgreSQL 16 + TimescaleDB 2.x · Redis · Nginx · cron.

### Pasos

```bash
# 1. Código
git clone git@github.com:Rcastillo87/tr2.git /home/tr2/htdocs/tr2.srv685835.hstgr.cloud
cd /home/tr2/htdocs/tr2.srv685835.hstgr.cloud
composer install --no-dev --optimize-autoloader
npm ci && npm run build

# 2. Entorno Laravel (copiar del servidor anterior o partir de .env.example)
cp .env.example .env && php artisan key:generate
#    Variables propias de TR2: PYTHON_ENGINE_URL, PYTHON_INTERNAL_API_KEY, SYMBOLS, INTERVALS,
#    ALLOW_INVESTOR_DEMO_ACCOUNTS, WATCHDOG_RESTART_ENGINE, WATCHDOG_RESTART_HORIZON
#    (opcionales: WATCHDOG_FAILS_TO_RESTART, WATCHDOG_RESTART_COOLDOWN_S, WATCHDOG_QUEUE_STALE_S, WATCHDOG_SERIES_GRACE_S)

# 3. Motor Python (su propio python-engine/.env: copiar del servidor anterior)
cd python-engine && python3.12 -m venv venv && venv/bin/pip install -r requirements.txt && cd ..

# 4. Base de datos: restaurar un respaldo (pg_dump) o crear desde cero
php artisan migrate --force
for f in database/sql-migrations/*.up.sql; do bash ops/dbsql.sh -v ON_ERROR_STOP=1 -1 -f "$f"; done   # en orden (por nombre)
# Ajustes de la base (como postgres; ver docs/BITACORA.md):
runuser -u postgres -- psql -c "ALTER DATABASE trading2 SET timescaledb.enable_ordered_append = off" -c "ALTER DATABASE trading2 SET plan_cache_mode = force_custom_plan"
runuser -u postgres -- psql -c "ALTER SYSTEM SET maintenance_work_mem = '256MB'" -c "ALTER SYSTEM SET autovacuum_work_mem = '128MB'" -c "SELECT pg_reload_conf()"
```

**Migraciones SQL** (`database/sql-migrations/`, cada una con su `.down.sql`):

| # | Qué hace |
|---|---|
| 01 | Identidad de configs para Auto-Sync |
| 02 | `vol_widened` en trades |
| 03 | Elimina IG (respaldado aparte) |
| 04 | Compresión TimescaleDB de `ohlcv_data` (segmentby broker, symbol, interval; política 14 días) |
| 05 | Quita `credentials_extra` |
| 06 | `param_search_runs` (búsquedas) |
| 07 | Una búsqueda corriendo en todo el sistema y una por estrategia |
| 08 | `notifications` (avisos) |
| 10-27 01 | `broker_events` (avisos de broker) |
| 10-27 02 | `real_trades.order_link_id` (órdenes idempotentes) |
| 10-27 03 | Límites de riesgo por cuenta |
| 10-27 04 | `funding_rates`, `funding_coverage` |
| 10-27 05 | `paper_trades.funding` |
| 10-27 06 | `param_search_runs.focus` y `mode` (búsqueda v3) |
| 11-10 01 | `ohlcv_deletions`: registro de cada borrado de velas (recarga / invalidación) con las velas borradas |
| 11-10 02 | `paper_eval_state`, `paper_eval_log`: diagnóstico de Paper (RQ-01.5) |
| 11-10 03 | `backtests.origin`, `origin_meta`: origen del backtest; recupera los creados desde búsquedas (RQ-01.3) |
| 11-13 01 | `real_strategy_subscriptions.retire_on_close`: suscripciones que se eliminan al terminar su operación (D-04, p62) |
| 11-20 01 | `paper_trades` y `real_trades`.`strategy_code_md5`: huella del código de la estrategia de cada operación, generada desde el snapshot (MEJ-002, p86) |
| 11-20 02 | `real_trade_executions` (partes de Bybit de cada operación Real) y `real_trades.executions_status` (MEJ-004, p89) |
| 11-20 03 | `real_trades.funding`: funding de Bybit separado de la comisión, como Paper (positivo = pagado; R-24, p90) |
| 11-23 01 | `param_search_runs.sltp`: qué SL/TP prueba cada búsqueda (fixed · auto · both; D-45, p93) |
| 11-23 02 | `real_strategy_subscriptions.risk_override_pct`: CHECK NULL o 0 < r ≤ 100 (C5-20, D-52, p98) |
| 11-24 01 | Opciones de los límites de riesgo: «sin límite», pausa de N días y periodo al reanudar (D-66, p111) |
| 11-30 01 | Cierre parcial en el TP en Paper y Real: `tp1_partial_*`, orden «solo reducir» de Real (D-73, p129) |
| 11-30 02 | `param_search_runs.strategy_config`: parámetros de la estrategia con los que corrió la búsqueda (p130) |
| 12-04 01 | `param_search_runs.focus` admite `all` (búsqueda unificada, D-81, p140; la columna se quita en 12-06 02) |
| 12-05 01 | `paper_strategy_configs.preferred` + índice único parcial por moneda (prioridad en Real, D-85, p144) |
| 12-05 02 | `param_search_deletions`: auditoría de resultados de búsqueda borrados, sin FK (D-86, p146) |
| 12-05 03 | `param_search_runs.replaces_run_id` y `param_search_deletions.replaced_by_run_id` (↻ Rebuscar, p147) |
| 12-06 01 | Guarda de esquema y motivos «tapada» / «pausada»; **antes** del código de p149 |
| 12-06 02 | Quita `pid`, `validation_symbols`, `focus`, `samples`, `seed` de `param_search_runs`; **después** del código de p149 |
| 12-06 03 | Motivo de borrado `bajo_minimo` (mínimos +16 % / 45, D-89, p153) |

```bash
# 5. Datos: 2 años de velas (si no se restauró la base)
cd python-engine && nohup nice -n 10 venv/bin/python -m cli.backfill_bybit --days 730 > ../storage/logs/backfill.log 2>&1 &
venv/bin/python cli/collector_validate.py            # debe terminar en "TODO OK"

# 6. Servicios systemd (User=root, Restart=always, RestartSec=5)
#    trading2-engine : WorkingDirectory=…/python-engine · ExecStart=…/python-engine/venv/bin/python start.py
#    trading2-horizon: WorkingDirectory=… · ExecStart=/usr/bin/php artisan horizon
systemctl enable --now trading2-engine trading2-horizon

# 7. Programador (crontab de root)
* * * * * cd /home/tr2/htdocs/tr2.srv685835.hstgr.cloud && php artisan schedule:run >> /dev/null 2>&1

# 8. Logs
cp ops/logrotate-tr2.conf /etc/logrotate.d/tr2
```

### Comprobación final

```bash
systemctl is-active trading2-engine trading2-horizon redis-server postgresql
curl -s http://127.0.0.1:8002/health
php artisan schedule:list            # 14 tareas (ver §6)
php artisan collector:watchdog --dry # "motor OK · series atrasadas 0"
```

---

## 6. Operación diaria

### Tareas programadas (`routes/console.php`, horas en UTC)

| Frecuencia | Tarea |
|---|---|
| cada minuto | `CollectOhlcvDataJob`, `PaperTradingTickJob`, `RealTradingTickJob`, `CircuitBreakerMaxLossJob`, `broker:events` (avisos de broker, en segundo plano) |
| cada 5 min | `RealTradingReconcileJob`, `collector:watchdog` (en segundo plano, sin Horizon), `inactive-users-purge` (elimina las suscripciones de usuarios inactivos cuyas operaciones ya terminaron) |
| cada 15 min | `DetectMarketRegimeJob` |
| cada 3 h (minuto 10) | `ohlcv-overlap-check`: lotes comprimidos solapados en las velas (solo lectura, aviso; p117) |
| 09:00 UTC (04:00 Bogotá) | `collector-validate-daily` (valida y repara) |
| 09:15 UTC (04:15 Bogotá) | `strategies-lookahead-audit`: ¿alguna estrategia o config activa mira el futuro? (p84; aviso en «Validación») |
| 09:30 UTC (04:30 Bogotá) | `alerts-prune` (borra avisos de más de 30 días) |
| 04:35 Bogotá | `broker-events-prune` |

### Colas (Horizon)

| Supervisor | Conexión / cola | Para qué |
|---|---|---|
| `supervisor-1` | `redis` / `high`, `default` | ticks, collector (timeout 60–80 s, `retry_after` 90 s) |
| `supervisor-research` | `redis-research` / `research` (1 proceso) | búsquedas (timeout 25.500 s, tope 420 min), validación (1.200 s) y crear backtests desde la búsqueda (3.900 s); `retry_after` 25.800 s |

### Comandos frecuentes

```bash
cd /home/tr2/htdocs/tr2.srv685835.hstgr.cloud

systemctl restart trading2-engine        # motor (nunca uvicorn a mano ni fuser)
systemctl restart trading2-horizon       # tras cambiar Jobs. ⚠️ mata la búsqueda en curso
php artisan view:clear                   # tras tocar vistas
php artisan config:clear                 # tras tocar config/ o .env

bash ops/dbsql.sh                        # psql con las credenciales del .env (sin imprimirlas)
bash ops/dbsql.sh -c "SELECT id, status FROM param_search_runs WHERE status IN ('queued','running');"

php artisan collector:watchdog --dry                       # diagnóstico del collector
php artisan search:limpiar [--pausadas]                    # búsquedas tapadas / fallidas viejas (y de estrategias pausadas) con respaldo
bash ops/search_audit.sh "Estrategia" MONEDA TEMPORALIDAD  # auditoría de cobertura de la búsqueda (solo lectura)
cd python-engine
venv/bin/python cli/collector_validate.py [--solo BTCUSDT]   # validar contra Bybit
venv/bin/python cli/collector_repair.py --dry-run            # qué repararía (sin escribir)
venv/bin/python cli/collector_repair.py [--solo X] [--max-days 7]
venv/bin/python cli/param_search.py --help                   # búsqueda por consola
```

### Kill switch (detiene toda entrada nueva en paper y real)
Fila en `risk_controls` con `reason = 'kill_switch_manual'` y `active = true`. El SQL exacto para activarlo y desactivarlo está en el docstring de `python-engine/trading/risk_manager.py` (se usa ese, no uno escrito a mano).

### Logs
`python-engine/logs/engine.log` · `storage/logs/laravel.log` · `storage/logs/horizon.log` — rotación diaria, 14 días, máx. 50 MB (`ops/logrotate-tr2.conf`, `copytruncate`).

---

## 7. Pruebas forenses

En `tests/Forensic/`. Las `.py` se corren desde `python-engine/` (`venv/bin/python ../tests/Forensic/<archivo>`); las `.php` desde la raíz (`php tests/Forensic/<archivo>`).

| Prueba | Qué garantiza |
|---|---|
| `backtest_form_payload_test.php`, `backtest_payload_chain_test.php/.py` | Los parámetros de la UI llegan intactos al motor |
| `backtest_elements_test.py --strategy all` | ~25 escenarios por estrategia (SL/TP/BE/trailing/filtros) |
| `backtest_coverage_test.py` | Fuente de datos por cobertura real; 1m solo si cubre el rango |
| `engine_rules_test.py`, `bt_compare_test.py` | Reglas del motor y comparación entre versiones |
| `paper_parity_test.py`, `real_parity_test.py`, `strategy_parity_test.py` | Backtest = paper = real con las mismas velas |
| `strategy_vectorize_test.py`, `strategy_signal_diag.py` | Señales vectorizadas idénticas; embudo de señales |
| `autosync_sync_test.php` | Editar un backtest implementado sincroniza paper/real |
| `live_broker_test.py` | Selección del broker en vivo y bloqueo por datos viejos |
| `bybit_sign_test.py`, `real_demo_roundtrip.py` | Firma de Bybit; ida y vuelta real en **demo** (solo `api-demo.bybit.com`) |
| `collector_upsert_test.py`, `collector_integrity_test.py` | Collector: UPSERT y datos idénticos a Bybit |
| `param_search_summary_test.php` | Métricas de la búsqueda = historial de backtest |
| `param_search_v3_test.py`, `param_search_v3_laravel_test.php`, `param_search_cache_test.py` | Búsqueda v3: enfoques, regla de aceptación, modos, caché de 1m |
| `engine_speed_parity_test.py [--real]` | Motor optimizado = motor de referencia (`reference/engine_v3_ref.py`) |
| `bars_order_test.py [--db]` | Velas en orden: la base las entrega ordenadas (sin avisos `[BARS]`) en backtest, vivo y collector |
| `filters_v2_test.py` | Regímenes permitidos y tendencia de BTC: exactos, sin mirar al futuro, sin datos no opera |
| `funding_test.py` | Funding pesimista en los bordes |
| `risk_limits_test.py`, `risk_limits_laravel_test.php`, `risk_plan_test.php`, `risk_plan_db_test.php` | Límites y plan de riesgo por cuenta (las que usan base, solo en una que termine en «test») |
| `broker_events_test.py`, `broker_events_drain_test.php`, `broker_event_messages_test.php` | Avisos de broker |
| `bybit_order_idempotency_test.py`, `real_recovery_test.py` | Órdenes idempotentes y recuperación de `pending_open` |
| `signal_reuse_test.py` | Señal ya operada y hora de salida como el motor (Paper y Real, sondas A y B, paridad con 1m) |
| `minute_gap_test.py`, `minute_coverage_test.py` | Huecos de 1m en Paper y velas incompletas en el backtest (homologados) |
| `end_of_data_test.py`, `exit_time_test.py` | Posición abierta al final del rango; hora de salida del backtest |
| `volatility_json_test.py`, `backtest_payload_volatility_test.php` | La volatilidad del JSON no se pisa |
| `snapshot_code_test.py` | Snapshot sin `strategy_code` |
| `funding_refresh_test.py`, `funding_alert_test.php` | Funding al día y aviso de atraso |
| `request_rules_test.py`, `config_merge_test.php` | Validación de parámetros (Laravel = Python) y fusión del JSON editado |
| `compare_tool_test.py` | Comparador Paper vs backtest |
| `real_close_settle_test.py`, `real_close_accounting_test.py` | Cierre Real liquidado con el closed-pnl de Bybit (neto, costos, funding, hora); `pnl_pct` neto |
| `real_reconcile_statuses_test.php`, `real_reconcile_selector_test.php`* | `pending_open` entra en la reconciliación aunque la cuenta esté pausada |
| `real_concurrency_test.py` | Tick, circuit breaker y reconciliación con turno exclusivo por cuenta; cierre reclamado |
| `minute_tail_test.py` | Final sin velas de 1m con la serie detenida (Paper) |
| `secrets_exposure_test.py`, `safe_log_body_test.php` | Las claves del broker no salen en un 422 del motor ni en `laravel.log`; el motor no usa el `APP_KEY` de Laravel (R-05, R-07) |
| `live_trades_delete_static_test.php`, `real_config_gate_test.php`* (sección G) | No se borra una suscripción ni una cuenta con operaciones abiertas o sin confirmar (`orphaned`) (R-04) |
| `dashboard_prices_static_test.php` | Precios del dashboard: una consulta acotada para todas las monedas (R-03, D-126); una falla de precios en vivo no se guarda en caché (R-15) |
| `search_speed_parity_test.py` | La búsqueda rápida da lo mismo que la regla minuto a minuto y no prueba menos (D-127) |
| `overview_test.php` | Vista general por perfil: fechas de Colombia, sumas, curva y caída, calendario, meses, riesgo y qué recibe cada perfil (D-126) |
| `manual_position_test.py` | Con una posición manual en la moneda el bot no abre; al cerrarse evalúa la señal vigente (D-19). D-18 en `broker_events_test.py` D4–D5 |
| `backtest_gaps_test.py` | Huecos en las velas: el backtest corre igual y el Log de Errores dice cuántos y el mayor, con fechas (D-36) |
| `tp_cleanup_test.py` | TP2–TP4 eliminados (D-31): sin residuos, `calculate_tp1` igual al TP1 anterior, JSON y pedidos viejos se ignoran |
| `real_exit_reason_test.py` | Motivo de salida según la orden de cierre de Bybit (TP/SL con deslizamiento, trailing nativo) y reclasificación de los `closed_other` (R-16) |
| `real_close_detect_test.py` | Cierres hechos por Bybit: el monitor busca el closed-pnl desde la apertura y la conciliación calcula el motivo de salida (R-09) |
| `queue_timeouts_static_test.php` | En todos los trabajos en cola: espera HTTP < timeout del trabajo < `retry_after` de su conexión (R-08) |
| `backtest_offloop_test.py` | `/backtest/run` simula en un hilo y de a uno: el motor sigue atendiendo Real y Paper mientras corre un backtest; mismo resultado (R-06) |
| `live_prices_parallel_test.py` | `/v1/prices` pide las monedas a Bybit en paralelo con una conexión: 11 monedas en ~0,3 s en vez de ~3,3 s (R-15) |
| `real_sub_entries_test.py`, `user_deactivation_static_test.php`, `real_config_gate_test.php`* (sección E) | Usuario inactivo: nunca abre; sus operaciones vivas terminan su ciclo sin entradas; suscripciones eliminadas al inactivar y al terminar; borrado propio bloqueado |
| `real_tick_results_test.php` | Tick Real omitido (cuenta ocupada) registrado como aviso, no como `TypeError`; el tick espera su turno (con `real_concurrency_test`) |
| `real_native_trailing_sync_test.py` | Trailing nativo de Real: solo se sincroniza activado; SL ficticio reparado; circuit breaker sin falsos cierres (casos reales #91 y #93) |
| `paper_no_minute_source_test.py` | Paper con la fuente sin ninguna vela de 1m del símbolo: velas del intervalo con SL primero |
| `strategy_label_test.php`, `strategy_identity_test.php`* | Configs identificadas por id, no por etiqueta |
| `flag_normalization_test.py` | Flags booleanos normalizados (`"false"` en texto no activa un filtro) |
| `backtest_delete_rules_test.php`, `backtest_delete_test.php`* | Borrado seguro de un backtest y su auditoría |
| `engine_hardening_test.py` | Clave interna que falla cerrada; `add-symbol` validado; fechas en UTC |
| `quality_gate_test.py` | «Lista para Paper» = métricas + calidad de datos/costos |
| `is_oos_attribution_test.py` | Tramos de la búsqueda sin trades que cruzan el corte y al capital inicial |
| `collector_deletion_test.py` | El collector borra solo por recarga/invalidación, en una transacción y con registro |
| `strategy_config_types_test.php` | El JSON editado de la estrategia conserva los tipos de su config |
| `paper_eval_test.py` | Diagnóstico de Paper: motivo de cada evaluación, filtro que anuló la señal, historial agrupado; mismos trades con y sin registro |
| `broker_limits_scope_test.py` | Los límites por cuenta no son parámetros de estrategia ni de Paper (RQ-01.6) |
| `backtest_origin_test.php`, `backtest_origin_save_test.php`* | Origen del backtest (manual / búsqueda), fijado al crear; el navegador no puede declararlo (RQ-01.3) |
| `search_create_rules_test.php`, `search_create_guard_test.php`* | «Crear en historial»: fila disponible otra vez si se borró su backtest; sin duplicados por doble clic (RQ-01.2) |
| `rq01_screens_static_test.php`, `rq01_screens_test.php`* | Pantallas RQ-01: Trades/mes y Paper en Estrategias, origen y ancla en Historial, insignias de la búsqueda |
| `saved_backtests_test.php`, `saved_backtests_screen_test.php`* | Historial de backtests (vista única): filtros en SQL, orden sobre todo el conjunto, estado y trades de Paper sin N+1, cifras contra SQL independiente (RQ-01.4) |
| `opposite_rule_config_test.py` | Salida por señal opuesta pedida en el JSON de la estrategia: Paper/Real la leen igual que el backtest |
| `new_strategies_test.py` | Estrategias BNF y Ruptura de triángulos (`docs/estrategias`): señales, sin mirar al futuro, Paper = backtest, SL por swing |
| `paper_diagnostics_test.php`, `paper_diagnostics_screen_test.php`* | Diagnóstico de Paper en pantalla: motivo por config, filtro que anuló la señal, configs sin evaluar (RQ-01.5) |
| `real_manual_close_test.py`, `real_manual_close_laravel_test.php` | Cierre manual en /trading: solo `open` y de cuentas propias, turno de la cuenta, sin doble orden, estado cerrada / rechazada / sin confirmar, auditoría (D-95) |
| `accounts_cards_test.php` | Trading › Cuentas con las tarjetas del Historial: una pasada de datos, inversionista sin configuración (sí riesgo), mismas funciones, estado de monedas y del botón de agregar (D-96) |
| `account_pause_subs_test.php` | Pausar o reanudar la cuenta no cambia el estado de sus suscripciones; 🗑️ deshabilitado con operación abierta (D-97) |
| `accounts_filters_test.php` | Trading › Cuentas: orden por moneda y prioridad, filtros (afuera para todas las cuentas y en el modal) sin nombres para el inversionista, acordeón por cuenta (D-98) |
| `search_consistency_active_test.py` | La búsqueda cuenta la consistencia sobre los meses con operaciones (guarda las operaciones por mes) (D-105) |
| `listing_minute_test.py` | Moneda nueva: el backtest opera desde la primera vela con velas de 1m; sin 1m completas, aviso «NO CONFIABLE» y la búsqueda no la prueba (D-100) |
| `consistency_active_months_test.php` | Consistencia sobre los meses con operaciones, la misma en todos lados (D-105) |
| `trade_config_modal_test.php` | Ventana «Configuración usada al abrir»: cambios, formato, solo admin, un ⚙ por operación (D-104) |
| `search_label_order_static_test.php` | Orden por etiqueta en el orden de clic (D-103) |
| `backtest_result_card_test.php` | El resultado del backtest usa la tarjeta del Historial y compara guardado / ahora; trailing en las etiquetas (D-101) |
| `untrusted_backtest_view_test.php` | El botón del Log de Errores avisa «resultado NO CONFIABLE»; nada se bloquea (D-100) |
| `search_edge_labels_test.php` | Edge por operación (cálculo, bordes, color, etiqueta y filtro «Edge alto»), etiquetas con su umbral y sin filtro de pérdidas prolongadas (D-94) |
| `search_board_cards_test.php` | «Resultados de búsqueda» con las tarjetas del Historial, Win rate y Sharpe, sin perder funciones; un solo lugar para el diseño (D-92) |
| `trades_per_month_test.php` | Trades/mes de cada config Paper: por moneda, sin el cierre forzado, sobre el rango real; conteos incoherentes se descartan (RQ-01.1) |

\* Integración: Laravel + base real dentro de una transacción que se revierte; corren al instalar su parche.

Regresión oficial (113 Python + 81 PHP, al 28-dic, desde p210): lista en `docs/CERTIFICACION_AUDITORIA.md`.

---

## 8. Cómo hacer cambios

1. `git status` antes de tocar nada; leer el estado real del archivo.
2. Parches: instalador pegable en SSH (`pNN_instalar.sh`) con el diff en base64 y su md5, `git apply --check`, md5 de origen y final por archivo, respaldo en `/root/patches/pNN/orig/`, regresión completa con reversión automática, reinicios seguros, verificación en `engine.log` y commit + push. **Abortan sin escribir** si el origen no es el esperado, dicen «YA APLICADO» la segunda vez y retoman una corrida cortada («APLICADO SIN TERMINAR»).
3. Validar: `php -l` (PHP), `venv/bin/python -m py_compile` (Python), `php artisan view:cache` (Blade).
4. Probar (prueba forense o consulta), y solo entonces `git add -A && git commit`.
5. Si algo falla: `git checkout -- <archivo>` o restaurar el `.bak_NN`.
6. Vistas: maqueta aprobada antes de tocar Blade; después `php artisan view:clear`.
7. Nunca imprimir claves API ni secretos en consola o logs.

---

## 9. Diferencias conocidas y pendientes

**Backtest vs paper/real**
- El backtest entra al open de la vela siguiente; paper/real al precio del tick (≤ 1–2 min después).
- Salida por tiempo máximo: en Paper con la hora de proceso (tick siguiente); el comparador lo tolera (5 min).
- BE, trailing ATR y cierre por tiempo: por vela de 1m en el backtest, por tick (1 min) en vivo.
- Real: slippage real de Bybit y cantidad redondeada al paso del símbolo.

**Mantenimiento de la base**
- La compresión automática de TimescaleDB (cada 12 h) puede dejar **lotes solapados** en fragmentos donde el collector reparó huecos; la lectura ordenada sale desordenada. Detectar: lo revisa solo `php artisan ohlcv:overlap-check` cada 3 h (aviso «Velas: lotes comprimidos solapados», con el fragmento). Arreglar (root, sin búsquedas en curso, lejos de 05:38 / 17:38 UTC): `bash ops/ohlcv_rewrite_chunk.sh <fragmento>` — respalda sus velas en `/root/patches/ohlcv_rewrite/` y las reescribe en una transacción que solo se confirma si quedan idénticas. El escudo `bars_frame` protege los resultados mientras tanto (aviso `[BARS]` en el log).

**Pendientes**
- Lista vigente y orden: «▶ Próxima sesión» al inicio de `docs/BITACORA.md` y §9 de `docs/PROMPT_MAESTRO.md`; preguntas
  abiertas al dueño en «Pendientes de decisión» de `docs/DECISIONES_DUENO.md`.
- Medir slippage de altcoins en demo (`real_demo_roundtrip.py` con SOL, SUI, LINK).
- Decidido y fuera de esta lista: Fase 12 (todo decidido: D-34, D-38, D-41, D-67); `trading2-horizon` como root
  (se queda, D-64); funding en pantalla (pospuesto hasta que el dueño lo pida, D-90).

Bitácora de decisiones, commits y cambios de base/servidor: `docs/BITACORA.md`.
