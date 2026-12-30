# Bitácora de cambios — TR2

> Registro cronológico de lo que cambió, por qué y cómo se verificó. Lo más reciente arriba.
> Incluye los cambios que **no viven en git** (configuración de la base, datos, servidor): sin esta bitácora se perderían.
> Horas en UTC salvo que se indique. Commits en `main` de `github.com/Rcastillo87/tr2`.

---

## ▶ Próxima sesión (empezar aquí)
**Estado al 30-dic: `main` = `a2806f5` (p218, instalado); p219 (tarjeta del inversionista: cómo va y cómo le fue) encima.** Real empezó de cero el 28-dic: Bybit Demo es de un usuario
inversionista y opera el grupo AZUL (D-138, ver «Después del ciclo 6»). Decisiones
vigentes: `docs/DECISIONES_DUENO.md` (hasta D-143). Regresión: 113 Python + 85 PHP.

**Lo que rige hoy**
- **Riesgo (D-134):** cada suscripción de Real lleva su riesgo (las 10 de Bybit Demo, 0,5 %; D-138). Se agregan,
  se quitan y se les cambia el riesgo en el **plan de la cuenta** (D-137, p210): tope de pérdida del mes y una barra que suma lo que gasta cada una. Los 42 backtests, al 1 % (corridos y
  guardados el 26-dic). Paper tiene el suyo, 0,3 % para todas, con su propio semáforo (D-135): **el riesgo del backtest no llega ni a Paper ni a Real**.
- **Semáforo (D-115, D-119, D-121):** encendido en todas las cuentas; cuántas mira es automático (11 días de sus suscripciones) y 5 mientras las junta;
  suma de +2 o más → ×1,5; suma negativa → ×0,5. Bybit Demo: tope del mes 8 % desde el 28-dic (D-138); trades abiertos sin límite (lo eligió el dueño).
- **Semáforo negro (D-136, p209):** opcional por cuenta y apagado. Con él, la cuenta no abre si Paper va mucho peor de lo normal para sus estrategias y vuelve sola.
- **Estrategias:** las lleva el dueño (D-125); no volver a preguntar por NEAR #65, BNF, BinHV45 ni Ichimoku. En enero él decide «Tendencia con
  cortos» (#14) con el backtest que incluya diciembre (PF ≥ 1,2, diciembre en positivo en la mayoría de las monedas y ganancia en el total) y prueba
  «Ruptura tras compresión» (#15).

**Por hacer**
0. **Fin de enero: el duelo en vivo (D-138).** Comparar AZUL, ROJO y VERDE con las operaciones de Paper abiertas desde el 29-dic (mismo riesgo, una por moneda, sin semáforo) y ver
   si Bybit Demo se parece a lo que AZUL hizo en Paper. No armar más grupos con los mismos 24 meses: ya no distinguen. Los guiones siguen en `/root/ml_lab`.
1. **Medir la búsqueda rápida en el servidor (p200).** La muestra del instalador (SOL, 4 h, 60 configuraciones, 14.951 operaciones) dio lo mismo pero **sin ganar
   tiempo: 12,3 → 12,1 s**, contra 2,5 a 3,7 veces en local. Causa sin comprobar; sospecha: en esa estrategia pesa el cálculo de las señales, que p200 no
   toca y que la muestra repite mucho (el sorteo combina filtros). Primero comparar `elapsed_s` de la próxima búsqueda con una igual de antes; si no
   mejora, medir cuánto tardan las señales antes de proponer nada.
2. **Vigilar en vivo:** con cuánto para y vuelve el negro cuando Paper junte 33 cerradas (23 el 28-dic; si el «vuelve» queda muy alto, a mano) y si la barra del plan se parece a lo que
   pierden los meses malos; que la próxima operación de Paper abra con su riesgo y su semáforo (al cierre del 26-dic: 🔴 = 0,15 %; la etiqueta de la operación lo dice);
   que la próxima operación de Real abra con el semáforo vigente (🔴 = 0,15 %); el primer cierre parcial en Bybit Demo
   (`tp1_partial_order` / `tp1_partial_filled`, libro de ejecuciones `ok`); cuántas señales salta Real por vencidas (`señal vencida` en engine.log).
3. **Opcional, solo si el dueño lo pide:** base `tr2test` en el servidor (D-65), funding en pantalla (D-90),
   `composer remove phpoffice/phpspreadsheet` (D-88).
4. **Idea a futuro, sin compromiso (no empezarla sin que el dueño la pida):** operar mercados distintos de cripto, empezando por el oro. Medido el 28-dic; ver «Otros mercados».
5. **Manual del dueño:** pegar `docs/PROMPT_MAESTRO.md` (V7.8) en las instrucciones del proyecto «Ruben Castillo» de claude.ai (el 24-dic están vacías).

**Para tener en cuenta:** los backtests guardados antes de D-70 (25-nov) salen sin tramos ni alerta y con retorno «≈» hasta volver a guardarlos; no hay
operaciones ni búsquedas anteriores al 02-dic (D-78); los `.env` quedan 664 dentro de `/home/tr2` 770 (no poner 600).

---

## 2026-11-13 (Bogotá) — Validación del Informe Maestro de Auditoría (13-nov)

## Después del ciclo 6

### Tarjeta del inversionista: cómo va y cómo le fue — p219 · D-143 (30-dic) · no toca la base ni el motor
- **Por qué:** al dueño le gustaba más la tarjeta anterior a p218 (métricas, tramos, etiquetas), que p218 quitó sin mostrarle antes cómo quedaba. Comparó tres versiones y pidió algo mejor.
- **Ahora, en «Gestionar cuentas» y en el paso 2 del plan:** moneda y botones · **cómo va en su cuenta** (dinero, ganadas y lo abierto a precio de hace un minuto) · **el pasado con su riesgo**, con el
  del backtest al lado («+30,4 % (+62,1 % al 1 %)») · los meses en barras y los tramos · etiquetas. Sharpe y Edge, en «Más datos». En el plan, el pasado cambia al mover el riesgo.
- **Código:** `_investor_card` para el inversionista y `_config_card` solo para administración (comparten `_card_filter`); `App\Support\AtRisk` (llevar un resultado a otro riesgo),
  `App\Services\SubscriptionLive` (cómo van, dos consultas por pantalla). Se borraron `PlainPast` y `_plain_past`. De paso, el 🗑️ ya no se sale de la tarjeta y A5 de `accounts_cards_test`, que
  p218 había dejado a medias por un comentario mal puesto, vuelve a probar todo.
- **Ojo:** «cómo va» cuenta las operaciones de la suscripción actual: si se quita y se vuelve a agregar, empieza de cero.

### Diciembre: Paper copia bien al backtest, y los dos pierden — 30-dic · solo lectura, sin parche
- **Medido** (`/root/ml_lab/comparar.py`): 23 operaciones cerradas en los dos, Paper −14,3 R y backtest −14,2 R. 27 de 37 con gemela (se pedía 80 %): una por el corte de la prueba; las otras 9,
  probablemente porque el backtest ya tenía otra abierta (sin comprobar una por una).
- **Backtest de las 23 activas:** de mayo a noviembre, +62 R al mes con 40 % ganadas; diciembre, el primer mes que no conocían, **−15 R con 17 %** (16 de 94). Estos 10 días: entre los peores 3,4 de cada 100.
- **Semáforo negro:** en automático volvía en +12,7 (con Paper empatando, 23 de cada 100 tandas; se pedían 25). El dueño lo enciende en Bybit Demo, **a mano: para en −5, vuelve en 0**, para probarlo.
- **A fin de enero** (reglas puestas antes de ver los números): `/root/seguir_negro.sh` dice si las que no abrió habrían perdido (ayudó) o ganado (estorbó); y se repite `comparar.py` con enero:
  30 R o más, diciembre pudo ser un mal mes; de 0 a 30, menos de lo prometido; en pérdida, cambiar la forma de escoger. Propuesto por mí; falta que el dueño confirme esta última regla. Sin dinero real mientras.

### «Gestionar cuentas» en palabras para el inversionista — p218 · D-142 (30-dic) · no toca la base ni el motor
- **Problema (captura del dueño, 28-dic):** el inversionista veía la tarjeta técnica del Historial, con la ganancia del backtest al 1 % por operación (+163 %) cuando su cuenta arriesga 0,5 %,
  «Paper no cambia» y un aviso amarillo cuando dos configuraciones comparten moneda.
- **Ahora, solo para él:** «Ganó en 19 de 24 meses · Peor caída: cerca de 8,3 % arriesgando 0,5 %», con el riesgo de su cuenta (`App\Support\PlainPast`), y lo demás en «Ver detalle», también en
  palabras. Dice que el pasado no garantiza lo que viene. La ganancia del backtest no se muestra. Las que comparten moneda van juntas: «Se turna con la otra: solo una abre a la vez».
  Lo mismo en la ventana del plan. Quita el orden por puntaje; pausar, eliminar, riesgo y filtros siguen iguales. Administración no cambia.
- **La caída es aproximada:** es la del backtest llevada al otro riesgo encadenando pérdidas (16 % al 1 % → 8,3 % al 0,5 %), por configuración y no de la cuenta entera.

### Ruptura de la primera hora (video) y «falsa ruptura» — 30-dic · medido y descartado, sin parche
- **Origen:** un video sobre la ruptura del rango de los primeros 15 minutos con un hueco de precio invertido. No se probó tal cual: con un stop de 0,3 % los costos suben del 33 % al 57 % los
  aciertos necesarios para no perder. Se probó la variante para cripto: el precio rompe el rango, vuelve a entrar y se opera el regreso.
- **Medido** (`/root/ml_lab/falsa.py`, regla escrita antes; 13 monedas, velas de 15 min de 2021 a 2026, 192 variantes, 9 semestres a ciegas, 1.358 operaciones):

  | Examen | Resultado |
  |---|---|
  | Por operación, con costos | −0,104 R (sin costos, +0,019 R) |
  | Semestres en ganancia | 3 de 9; los dos de 2026 en pérdida |
  | Monedas en ganancia | 2 de 13 (NEAR y ENA) |
  | Contra entradas al azar | gana al 32 % |
  | Variantes en ganancia con costos | 3 de 192 |

- Era distinta de las que hay (la más parecida, Reversión a la Media, +0,23), pero **no pasó ninguno de los cinco exámenes: no se crea la estrategia.**

### Las líneas de la estrategia, también para el inversionista y sin nombres — p217 · D-141 (30-dic) · no toca la base ni el motor
- **Pedido del dueño:** con p216, «Ver en 4h» no le servía al inversionista: solo cambiaba las velas. Se le explicó que las líneas salen del código de cada estrategia con sus valores y que la de
  «Tendencia con cortos» casi muestra la regla; decidió mostrarlas todas, porque sin nombres ni números cuesta interpretarlas.
- **Ahora:** las mismas líneas, colores y sitio, como «Guía 1», «Guía 2»…; sin su número al pasar el mouse, sin el recuadro de la señal ni su marca. `TradeIndicators::guides` arma la respuesta de cero en
  el servidor: los nombres no llegan al navegador. Solo operaciones de Real de sus cuentas. El consultor sigue sin ellas.
- **Límite conocido:** los puntos de cada línea sí se envían (hacen falta para dibujarla).
- El filtro de las cuentas internas del VWAP (p199) pasó del navegador al servidor, para los dos perfiles.

### Indicadores de la gráfica: nota corta y «Ver en 4h» para todos — p216 · D-140 (30-dic) · no toca la base ni el motor
- El dueño no entendió los avisos (salían dos pegados). La media de 20 y el RSI 14 dicen ahora solo **«Solo de guía»**.
- **«Ver en 4h»** (la temporalidad de la operación) sale para todos cuando se mira otra; en administración, además, ahí aparecen los indicadores de la estrategia. Al inversionista siguen sin
  mostrársele: con las líneas y los precios se deducen la regla y los valores que usa.

### Los datos de abajo de la gráfica, también iguales — p215 · D-140 (30-dic) · no toca la base ni el motor
- **El dueño comparó PEPE en Paper y en Real:** el dibujo coincidía, pero los datos de abajo tenían nombres, orden y casillas distintos (p214 no los igualó).
- **Ahora:** las mismas casillas y en el mismo orden para los dos (con «Ganancia protegida», «Semáforo al abrir», «Riesgo usado» y «Por qué cerró»); lo de administración (break-even, tipo de mercado
  y señal → entrada) va siempre al final. La insignia dice «Cerrada» y el motivo va abajo. T16 exige que los datos del inversionista sean el comienzo exacto de los de administración.
- Se borró la función aparte del inversionista y dos parámetros sin uso que venían de p193.

### Una sola gráfica para todos y por qué la cuenta no abre — p214 · D-140 (30-dic) · no toca la base ni el motor
- **Pedido del dueño:** la gráfica de Paper (administración) y la del inversionista no se parecían; que sean la misma, sin lo de la estrategia, y que el inversionista sepa por qué su cuenta no opera
  (semáforo negro).
- **Error de p213:** el inversionista veía el SL como una sola línea en su último valor, como si siempre hubiera estado ahí (ZEC #205 parecía nacer en la entrada). Ahora ve el SL inicial y la misma escalera.
- **Igual para los dos:** velas, BTC, marcas (con la parte cerrada y dónde tocaba el TP), TP, SL inicial y escalera, frases, resultado en %, media de 20 y RSI 14. La prueba T16 compara las dos respuestas.
- **Solo administración:** nombre, indicadores de la estrategia y vela de la señal, break-even, tipo de mercado, precio de la señal y la R (al lado del %). Las marcas y frases de administración pasan de R a %.
- **Aviso «no está abriendo operaciones nuevas»** en Trading del inversionista (`App\Support\NoEntryNotice`), con el motivo en palabras: pausada, sin suscripciones, tope del mes, en pausa por pérdida,
  abiertas al límite, semáforo negro, saldo o una operación por confirmar. Usa el estado de `RiskLimits::evaluate`. La leyenda del semáforo suma el ⚫ y dice si está encendido.

### Trading del inversionista — p213 · D-139 (30-dic) · no toca la base ni el motor
- **Pedido del dueño:** al entrar como inversionista no se veía con qué semáforo abrió cada operación, ni una leyenda que lo explicara, ni TP y SL en la gráfica, ni indicadores.
- **Qué cambia para el inversionista:** etiqueta del semáforo en abiertas y cerradas, el de ahora arriba y una leyenda; motivo de cierre en palabras (`App\Support\TradeText`); en la
  gráfica, líneas y valores de TP y SL, semáforo y riesgo usado, por qué cerró, «Ganancia protegida» si el SL ya deja 0,2 % o más, y RSI 14 y media de 20 velas **de referencia** (los calcula el
  navegador con las velas, iguales para todas las operaciones). Los indicadores de la estrategia no se muestran: con ellos se deduce cómo opera.
- **Para todos:** aviso en el borde de la gráfica si el TP o el SL no caben (antes la línea no se veía y nada lo decía) y decimales según el precio en las tablas de Trading y Paper
  (1000PEPE salía 0.01 en entrada, SL y TP).
- **Sigue oculto:** nombre e indicadores de la estrategia, break-even, movimientos del SL, resultados en R, tipo de mercado, precio de la señal y qué pasó después de salir.

### Semáforo de Real decidido con Paper — 30-dic · medido y descartado, sin parche
- **Idea del dueño:** que el semáforo de cada cuenta se decida siempre con las operaciones de Paper, para que una cuenta nueva no arranque sin historial.
- **Medido** (`/root/ml_lab/origen.py`, regla escrita antes; 2.331 cuentas de mentira: AZUL, ROJO, VERDE y 60 al azar, con 37 fechas de inicio, 6 meses, una señal perdida de cada diez):

  | | Hoy (la propia cuenta) | Paper, las mismas configuraciones | Paper, todas | Sin semáforo |
  |---|---|---|---|---|
  | Ganancia ÷ caída a 6 meses | 11,46 | 10,83 | 10,44 | 9,90 |
  | Caída promedio | −6,4 % | −7,0 % | −7,8 % | −5,8 % |
  | 10 % de los peores primeros meses | −3,6 % | −4,9 % | −5,3 % | −3,7 % |

- **Resultado:** conserva el 94 % de lo de hoy (la regla pedía 95 %) y empeora los malos comienzos: Paper suele venir en verde y la cuenta nueva arranca arriesgando de más (0,67 % contra 0,56 %).
  Abrir en blanco las primeras 5 protege, y lo típico son 9 días. Con historial, los dos dan el mismo color el 85 % de las veces. **El semáforo sigue mirando la propia cuenta.**

### Parejas por moneda, grupos y plan del inversionista — 28-dic · D-138 · solo base de datos, sin código
- **Pedido del dueño:** comprobar si la segunda estrategia de una moneda de verdad complementa a la primera, sabiendo que en Real solo cabe una operación por moneda; que la ★ esté en la
  mejor; y escoger un grupo de monedas que en 24 meses no haya perdido ninguno, con dos grupos compitiendo, para el perfil inversionista.
- **Medido** (`/root/ml_lab/grupos.py`, `estrella.py`, `duelo.py`, `tercero.py`; reglas escritas antes; dic-24 a nov-26, 0,3 % fijo, sin semáforo, las 25 activas):
  - **Parejas:** se complementan PEPE, DOGE, ENA, NEAR y ZEC; dudosas BTC (la mejor: de 8 meses malos a 3), LINK, SOL y SUI; se estorban BNB (#126 sola +21,5 %, con #127 +11,2 %) y
    ETH (#154 encontró la moneda ocupada 58 de 58 veces).
  - **★:** solo decide cuando dos dan señal a la vez, y casi nunca pasa: moverla cambia poco. Bien puesta en 6 monedas, pareja en BTC, LINK y SOL.
  - **Duelo** (dos grupos de 4 a 6 monedas sin repetir): los dos con 0 meses en pérdida de 24. Gana AZUL 4 a 1:

    | | ROJO: BTC DOGE ENA LINK NEAR XRP | AZUL: PEPE ETH HYPE SOL SUI ZEC | VERDE: BTC ETH SOL SUI XRP ZEC |
    |---|---|---|---|
    | Ganancia | +177,8 % | +177,6 % | +194,4 % |
    | Peor caída | −4,8 % | −6,2 % | −7,7 % |
    | Diciembre | −1,7 % | −0,4 % | +1,1 % (se usó para escoger) |
    | Diciembre, lo que no conocían | −2,3 % (8) | −3,1 % (10) | −2,9 % (10) |

  - **A ciegas, escoger grupo no fue mejor que el azar:** los escogidos perdieron en 8 % de los meses y los sacados al azar en 6 %. Un grupo limpio en 24 meses no garantiza nada;
    lo que parece ayudar es repartir entre varias monedas. Pedir que el último mes no salga mal dio casi lo mismo (+91,1 % contra +90,2 % en 12 meses).
- **Aplicado en la base:** ★ de SUI de #135 a #150 y de ENA de #140 (ya detenida) a #157; BNB #127 y ETH #154 fuera de Paper (de 25 a 23 activas; #127 tenía una operación abierta, que
  sigue hasta su SL o TP). Bybit Demo: plan con AZUL (#129, #130, #153, #138, #119, #151, #135, #150, #122, #147), tope 8 %, 0,5 % por operación, barra 7,27 %, semáforo encendido, negro
  apagado, abiertas sin límite. Con 0,5 % la peor caída del pasado habría sido −10,3 %.

### Idea a futuro: otros mercados (oro, bolsa, empresas, divisas) — 28-dic · sin parche, no se desarrolla
- **Pedido del dueño:** dejarlo anotado como posible cambio, no necesariamente para hacer.
- **Se puede por la misma conexión:** Bybit los ofrece como contratos USDT (`category=linear`, `symbolType` = `commodity`, `ETF`, `stock`, `forex`), igual que las criptos.
- **Medido en el servidor** (`revisar_mercados.sh`, solo datos públicos; regla escrita antes: 18 meses o más se puede probar, 9 a 18 historia corta, menos de 9 muy nuevo; mínimo
  5 millones USDT al día y 0,05 % de spread). 343 contratos distintos de cripto:

  | Grupo | Contratos | Se puede probar | Historia corta | Muy nuevo | Poco dinero |
  |---|---|---|---|---|---|
  | Oro, plata, petróleo | 10 | 1 (XAUT) | 3 (XAU, XAG, CL) | 1 | 5 |
  | Divisas | 4 | 0 | 0 | 0 | 4 |
  | Fondos de bolsa (ETF) | 71 | 0 | 0 | 8 | 63 |
  | Empresas | 258 | 0 | 0 | 16 | 242 |

- **El oro es el mejor candidato:** XAUUSDT mueve 158 millones al día (BNB, 21), tiene 10 meses y se parece poco a Bitcoin (+0,36; ETH +0,87). XAUTUSDT (oro en token) tiene 21 meses y
  20 millones; PAXGUSDT, 33 meses pero 3,7 millones. El petróleo (CLUSDT) va por su lado (−0,05), con 9 meses.
- **Divisas, descartadas por ahora:** unos 0,1 millones al día y 0,6 % de movimiento diario. **Empresas y ETF:** 8 meses o menos.
- **Cuidados:** el fin de semana casi no se mueven (oro 0,5 % contra 2,0 % entre semana); las estrategias se eligieron con criptos y habría que buscarlas de nuevo.
- **Sin comprobar:** si funcionan en la cuenta Demo y desde Colombia, y la comisión. Metales, petróleo y acciones piden firmar un acuerdo con la cuenta principal: por la web de Bybit, nunca por
  API (la clave necesitaría permisos de transferencia o retiro).
- **Cuándo volver a mirar:** hacia septiembre de 2027 XAUUSDT llega a 18 meses. Si el dueño lo pide antes: buscar con XAUTUSDT y dejarlo solo en Paper.

### Real en cero y cuenta demo de un inversionista — 28-dic · solo base de datos, sin código
- **Pedido del dueño:** ver cómo funciona la plataforma desde un perfil inversionista.
- **Limpieza de Trading:** 7 operaciones abiertas cerradas en Bybit Demo (#182, 183, 186, 190, 198, 201, 202); borradas 25 suscripciones y 26 operaciones de Real. **El historial de Real empieza de
  cero** (no hubo respaldo, por decisión del dueño). Paper intacto (33 operaciones), igual que los backtests.
- **Usuarios:** el administrador se llama «Administrador», con correo nuevo y sin cuentas; «Ruben Castillo» es ahora un usuario inversionista y dueño de Bybit Demo, con la misma clave del
  administrador (conviene cambiar una). El plan de Bybit Demo se guardó el mismo día (D-138).
- **p210 instalado:** `5fd1400`; el motor no se reinició.

### Plan de riesgo por cuenta — 28-dic · D-137 · p210 (sin migración; no reinicia el motor)
- **Pedido del dueño:** empezar por la pérdida máxima tolerable del mes, agregar suscripciones hasta llegar a ese tope, elegir el riesgo por operación (pocas con más o muchas con
  menos), editar sin repetir todo; «si código obsoleto, se borra». Aprobó los esquemas («procede»).
- **Pantalla:** el panel «Plan de riesgo» reemplaza «Límites de riesgo»; ventana de cuatro pasos (`plan_modal`, `public/js/risk-plan.js`) que se pide al abrir. Si no cabe: bajar todas, quitar,
  o entrar con menos riesgo; «Calcular por mí» da el riesgo parejo más alto que cabe. Al editar, «antes / ahora».
- **La barra** (`App\Services\RiskPlan`): gasto = riesgo × 0,5 × √(operaciones al mes × `flat`²), y se **suma**. Prueba (`/root/ml_lab/barra.py`, regla escrita antes, riesgo fijo): 600 cuentas al azar;
  como si nada ganara, llegan al tope 1 de cada 19 meses (3 a 5 suscripciones, 1 de 9; 11 a 20, 1 de 167: ahí exagera). Contar cuáles pierden juntas no pasó (1 de 11 con las del 24-dic; se pedía 1 de 12).
- **Guardar:** todo o nada; el servidor vuelve a sumar y rechaza lo que pase del tope. La que se quita con operación abierta sale al cerrarla; las pausadas cuentan y siguen pausadas.
- **Datos:** las cuentas «sin límite» de pérdida pasan a tope 12 % (Bybit Demo; el anterior queda en `/root/patches/p210/topes.txt`).
- **Se quitó:** la ventana «Agregar configuración», «Añadir todas», «Riesgo de todas…», el ✎ de cada moneda, el formulario de límites, sus cinco rutas y métodos, `RealRisk::parse` / `byCoin`,
  `RiskLimits::light`, seis funciones de JavaScript que ya no usaba nadie y `real_risk_override_test` (lo vigente pasó a `risk_plan_test`). El motor conserva «pérdida sin límite» (D-66), sin uso desde la pantalla.

### Semáforo negro: Real deja de abrir cuando Paper va muy mal — 28-dic · D-136 · p209 (migración; reinicia el motor)
- **Pedido del dueño:** otro color, «el negro», para no operar; que lo decida Paper porque nunca para; con cuánto parar y volver, calculado con las estrategias, su win rate y
  sus operaciones; opcional, y que la pantalla explique qué pasa si se activa.
- **Regla:** `trading/black_light.py`. Suma en R de las últimas cerradas de Paper (~11 días) contra lo que se espera de esas configuraciones según su backtest. Para bajo −1,5 movimientos
  normales, vuelve en −0,5. A mano: dos números. Es un motivo más de `entry_limit_reason`, después de los límites de siempre; si no se puede calcular, se opera normal.
- **Datos:** el backtest devuelve `r_stats` (n, promedio, desviación y `flat`, en R) y la configuración lo guarda; el instalador lo llenó para las activas corriendo su backtest.
- **Estado:** lo escribe el motor en `python_engine_state` (`black_light`) en cada ciclo; Laravel (`App\Services\BlackLight`) solo lo muestra.
- **Estudio** (`/root/ml_lab/nucleo.py`, solo lectura; regla escrita antes): mar → dic-2026, ganancia 101 % de la de siempre, peor caída 6,5 → 5,5 %, diciembre +2,2 → +7,1 %; con las
  configuraciones del 24-dic, 96 %, 5,8 → 4,9 % y −1,3 → +1,2 %. 4 paradas, 44 días: pocos casos. No sirvieron: riesgo propio por configuración, colores calculados ni todo junto.
- **Ojo:** lo esperado sale del backtest, que suele ser mejor que lo real: si Paper rinde menos que el backtest puede tardar en volver. Revisarlo con operaciones reales.
- **Error de los estudios desde el 23-dic (corregido):** `tope.py`, `semaforo.py` y `nucleo.py` tomaban R = pnl ÷ 100, pero el backtest arriesga 1 % del saldo **que va creciendo**:
  inflaba lo reciente de las que más ganan (pérdida promedio 1,44; corregida, 0,99). Repetido con riesgo fijo (`corrige.py`): el semáforo de 25 se sostiene (ganancia ÷ caída
  64,1 contra 47,9 sin semáforo) y las pausas de D-130 siguen descartadas. En los próximos estudios usar `pnl_pct` ÷ riesgo.

### Paper con su propio riesgo y el semáforo de Real — 26-dic · D-135 · p207 (reinicia el motor; sin migración)
- **Pedido del dueño:** que Paper se parezca más a lo que hace Real: el mismo semáforo, con las mismas opciones y valores por defecto, y un riesgo para todas las
  configuraciones, 0,3 % por defecto. Los backtests siguen al 1 %.
- **Motor:** `trading/paper_size.py` da el riesgo base y el escalón al abrir; la regla es la de `size_light.py`. Ajustes en `python_engine_state` (clave `paper_size`, JSON;
  sin ella, los de por defecto). La foto de la operación guarda `risk_per_trade_pct` (usado), `risk_base_pct` y `size_light_mult`, como Real. Si la lectura falla: 0,3 % × 1.
- **Automático en Paper:** los mismos 11 días, sin el recorte de «una posición por moneda» (Paper abre una por configuración).
- **R de Paper:** la tabla guarda el último SL; el inicial sale del % de la señal o del fijo (igual que la gráfica). Las ensanchadas por volatilidad no cuentan.
- **Pantalla:** semáforo de ahora, «Riesgo 0,3 % ✎» y con cuánto abre la próxima; el panel comparte campos con Límites de riesgo (`partials/_size_light_fields`, `_size_light_js`) y
  la validación (`SizeLight::rules`, `fromForm`, `savedText`). Solo administración.
- **Error corregido:** el dinero de una operación de Paper con cierre parcial en el TP sumaba esa parte dos veces en la gráfica y en la Vista general (el motor ya la incluye).
- La ventana ⚙ ya no compara el riesgo de la operación con el de la configuración: desde D-134 y D-135 no sale de ahí.
- **Backtests al 1 % (D-134):** corridos y guardados los 42 el 26-dic (`/root/riesgo_uno.sh`); Real igual en las 22 suscripciones.
- **Instalado el 26-dic 20:39 (Bogotá):** `089ed06`, 80 PHP + 112 Python en 5 min 48 s, motor reiniciado y respondiendo (27-dic 01:39:29 UTC). Con los datos reales, motor y
  pantalla dicen lo mismo: 0,3 % · 🔴 ×0,5 · últimas 5: −3,42 · 18 de 30 cerradas · la próxima abre con 0,15 %. Automático: 30 operaciones (22 configuraciones activas, ~83 al mes).
- **Al comparar Paper en dólares:** desde esta fecha arriesga 0,15–0,45 % por operación, antes 1 %. Las cifras de antes y después no se comparan en dinero, sí en R.

### El riesgo de Real es de la suscripción; backtests y Paper al 1 % — 26-dic · D-134 · p206
- **Pedido del dueño:** todos los backtests al 1 % con sus estadísticas guardadas; al suscribir, 0,3 % por defecto y un campo para que el usuario decida. «Eso no cambia
  nada en la operación real».
- **p206:** `RealRisk::of()` reemplaza a `effective()`: sin valor, 0,3 % (`DEFAULT`), nunca el del backtest; el tick envía siempre un número al motor (el motor no cambia).
  Agregar una o todas pasa por el mismo método (`subscribe`), con el riesgo validado antes de crear. La ventana de agregar trae el campo con 0,3 y cuánto arriesgaría la
  cuenta si todas sus monedas abren a la vez (con el semáforo). Vacío = 0,3 %. La tarjeta dice «Backtest al N %» para no confundirlo con el de la cuenta.
- **Datos, antes del código:** a cada suscripción sin riesgo propio se le escribió el que ya usaba (el de su configuración: 0,3 %, o 0,6 % en ZEC · Cruce), y se comprobó una por
  una que el riesgo no cambió. Revertir p206 **no** borra esos valores (con los backtests al 1 %, vacío volvería a ser 1 % en Real).
- **Backtests:** script aparte `/root/riesgo_uno.php` (simular | aplicar), por el mismo camino de la pantalla y con pausas (lección del 22-dic). No arranca si alguna
  suscripción no tiene riesgo propio.

### Buscar con 12 meses y examinar en los 3 siguientes: medido; nada que implementar — 26-dic · D-133 · p205 (solo documentos)
- **Preguntas** (`/root/ml_lab/avance.py`, solo lectura, 51 min; regla escrita antes de ver números): ¿la elegida sigue ganando?, ¿conviene mirar cuántas de las 200
  variantes del grupo ganaron?, ¿conviene rebuscar cada 3 meses? 90 grupos sin nada activo, 200 variantes al azar, 4 rondas (exámenes dic-25 → nov-26).
- **Buscar: no queda demostrado.** 231 elegidas: 39 % ganó en su examen, −382,9 R (−0,091 por operación); solo ganó la primera ronda (+31,4 R). Le fue algo mejor que
  al promedio de su grupo (−0,116), pero solo en el 86 % de los sorteos (se pedía 95).
- **Mirar el grupo: descartado.** Solo 20 elegidas venían de un grupo sano (se pedían 30), y les fue peor (−0,170 contra −0,082).
- **Rebuscar cada 3 meses: descartado.** Renovar −305,3 R, quedarse con la primera −363,4 R; 74 % de los sorteos. Las dos pierden.
- **Hasta dónde vale:** variantes al azar sin el refinamiento de la búsqueda, 12 meses en vez de 24, y solo grupos que el dueño no opera (pudo haberlos descartado por
  malos). No mide sus configuraciones activas. Lo que sí deja: **ganar en los meses con que se elige no asegura los siguientes**; el juez es lo que pasa después (Paper).

### Mediciones de p204 en el servidor — 26-dic
- Peor de 3: Paper 2.311 → 119 ms · Cuentas 1.034 → 132 · Trading 1.036 → 346 · Data collector 1.247 → 5 (sus datos, 1.461, llegan después) · precios de Paper 2.665 → 416.
- Datos de «Resultados de búsqueda» (7.253 filas, iguales a las de antes): 13.250 → 4.871 KB; 8 mediciones entre 913 y 1.495 ms (antes 3.123). Los 2.483 ms del instalador no se
  repitieron.

### Pantallas más livianas y aviso de carga — 26-dic · D-132 · p204 (sin base de datos, sin motor)
- **Medido en el servidor antes** (peor de 3): datos de «Resultados de búsqueda» 3.123 ms y 13,2 MB; Paper 2.311 ms (2.221 esperando precios); Data collector 1.247;
  Trading 1.036; Cuentas 1.034; las demás, menos de 200. nginx ya comprime (br).
- **Resultados de búsqueda:** las filas de cada búsqueda se calculan una vez y se guardan en archivos hasta que su fila cambie (`xmin`) o cambie el código que las
  arma; viaja solo lo que la pantalla usa (`SearchResultsBoard::compact` / `unpack`). En local, 2.211 filas: 1.400 → 280 ms y 3.946 → 831 KB, iguales campo por campo.
  **Error corregido:** después de crear un backtest la página volvía a pedir la tabla entera cada 6 s hasta cerrarla (`pending` nunca se vaciaba); ahora consulta
  solo los estados (`/strategies/resultados/creadas`) y se detiene al terminar.
- **Sin esperar al motor al abrir:** Paper y Trading pintan y el navegador pide los precios; Data collector recibe sus datos aparte (`/collector/datos`). Cuentas
  consultaba el saldo del broker (con las claves) y **ninguna vista lo usaba**: se quitó.
- **Precios compartidos 10 s** (`LivePrices`): antes se buscaban en Redis `price:*`, que nadie escribe. Paper pide todas las monedas en paralelo (antes de a una por
  `/v1/paper/open`). Solo para mostrar: órdenes, cierres y vigilancia no pasan por ahí. Con la pestaña oculta no se pide nada.
- **Aviso de carga** (`public/js/ui-loading.js`): barra y círculo en enlaces y formularios; mientras carga no sale otro pedido; se libera a los 15 s o al volver «atrás».
- **SweetAlert** una vez y local (11.26.29); `app.js` una vez. **`.env`:** `APP_DEBUG=false` y `APP_URL` con la dirección real (era `http://localhost`: los avisos de la
  revisión diaria enlazaban ahí). El instalador guarda solo esas dos líneas para poder revertir.
- **No guardar la configuración en caché** (`config:cache`): las pruebas cambian la base por variables de entorno y con esa caché se ignorarían (D-56).

### Etiqueta «Prueba de suerte» (Monte Carlo): medida y descartada — 26-dic · D-131 · p203 (solo documentos)
- **Idea del dueño:** calificar cada backtest (Firme / Dudosa / Pudo ser suerte) comparándolo con entradas al azar y remuestreando sus operaciones. Diseño visto
  sobre las pantallas reales; no se programó.
- **Prueba 1** (`/root/ml_lab/suerte.py`, 206 configuraciones): la regla aprobó, pero **no vale**: 19 de las 20 Firmes eran las activas, escogidas viendo también los 10
  meses que se medían; de las no elegidas hubo 1 Firme y perdió. Error de la regla, no de los datos. Las 22 activas: 19 Firmes, 2 Dudosas (#140, #127), 1 con pocas (#141).
- **Prueba 2, limpia** (`suerte2.py`; imita una búsqueda del 1-mar-2026 en 44 grupos sin nada activo: las 5 que más ganaron de 200 al azar, 209 configuraciones): en los
  10 meses siguientes siguió ganando el 23 % de las Firmes, el 25 % de las Dudosas y el 24 % de las Suerte. **No distingue. Descartada.** Ganarle al azar se pareció
  poco a lo que pasó después (+0,22); la ganancia de los 15 meses, nada (−0,11).
- **Lección:** ganar mucho en el periodo con que se elige no anticipa nada por sí solo. Los grupos eran monedas y temporalidades que hoy no se operan y la
  prueba no usó los tramos de Validación ni Prueba final: no mide la búsqueda completa. Tardaba 3 s por backtest (la más lenta, 13 s).

### Pausas al estilo Freqtrade y NautilusTrader: medidas y descartadas — 26-dic · D-130 · p202 (solo documentos)
- **Pedido:** revisar 5 sugerencias (ProtectionEngine, RiskEngine previo a la orden, estado `REDUCING` con cooldown, optimizador de la pausa, modelo de régimen).
- **Ya existían:** cuenta en pausa que sigue gestionando lo abierto (D-97), límite del mes con pausa y máximo de abiertas (D-66), riesgo y tamaño máximo por
  operación, señal vencida (D-76). **Ya medidos sin ventaja:** pausa por caída y freno de BTC (D-109), tope de posiciones (D-119), otros usos de ML (D-107 a D-109).
- **Estudio** (`/root/ml_lab/pausas.py`, solo lectura; regla fijada antes de ver los números): 37 formas encima del semáforo de 25, con las 2070 operaciones del
  24-dic. Hoy, en los 10 meses que la prueba no vio: ganancia ÷ caída 23,5. Espera tras un SL 9,1 a 22,5 (0 de 5 mejoran); varios SL en la
  cuenta 3,9 a 24,9 (3 de 18: las tres de «6 SL en 24 h», que casi no se activan); varios SL en la moneda 14,1 a 19,4 (0 de 6); caída de la cuenta
  6,0 a 21,0 (0 de 8). Ninguna familia cumple la regla. En 36 de 37, las señales bloqueadas sumaban ganancia.
- **Por qué no elegir con diciembre:** esperar 96 h tras un SL deja diciembre en −0,3 % (hoy −5,7 %), pero baja la ganancia de los 10 meses de +222 % a +118 %.

### Cierre de la sesión del 24-dic — D-129 · p201 (solo documentos)
- p199 (`0bdab29`) y p200 (`1fab528`) instalados con TODO OK. El recuadro «Listo para dinero real» se explicó con boceto y el dueño lo descartó.
- El dueño sigue por su cuenta con lo pendiente. Sin parches por instalar.

### Búsqueda más rápida, con las mismas pruebas — 24-dic · D-127 · p200
- **Qué era lento:** en cada backtest de la búsqueda se volvía a calcular lo que no depende de la configuración (régimen, ADX, ATR, fechas, minutos de cada
  vela), las métricas pasaban por pandas y el trailing recorría la misma vela una vez por cada movimiento del SL.
- **Cambio:** `BacktestEngine(shared=…)` calcula una vez por moneda y temporalidad; `_quiet` descarta de un vistazo las velas donde no puede pasar nada (con el
  máximo y el mínimo de sus minutos); `_trail_sweep` resuelve el trailing fijo o ATR en una pasada; métricas y meses con numpy. En la búsqueda por
  temporalidad, `CandleStore` guarda las velas en `/var/tmp` (carpeta privada que se borra) y se leen de la base una sola vez por moneda, no en cada etapa.
- **No cambia:** cuántas configuraciones se prueban, cómo se eligen ni ningún resultado. Una estrategia que cambia las velas calcula lo suyo aparte.
- **Medido en local, datos simulados de 24 meses:** búsqueda completa de 2 monedas en 4 h, código de p199 contra p200: por moneda 1.968 pruebas, 85 → 26 s; por
  temporalidad 2.036 pruebas, 88 → 28 s; el resultado guardado, idéntico en las dos. Leyendo de PostgreSQL
  (con `run-id`, 2 monedas): por temporalidad 250 → 67 s, por moneda 159 → 65 s, también idéntico.
- **En el servidor (instalación, 24-dic 18:10):** 111 Python + 79 PHP en 5 min 51 s; con SOL en 4 h y 60 configuraciones, resultados idénticos pero 12,3 → 12,1 s:
  **la mejora medida en local no se vio**. Queda por medir con una búsqueda completa (ver «Por hacer»).
- **Pruebas:** `search_speed_parity_test` (nueva: 380 backtests y 6.000 velas sueltas contra la regla minuto a minuto; métricas contra la versión de antes en
  `reference/metrics_ref.py`) y `engine_speed_parity_test`. Regresión 111 Python + 79 PHP. Motor reiniciado (comparte el cálculo del backtest).
- **Revisión general del 24-dic:** ninguna pantalla repite consultas (máximo 3 iguales; 20 en Trading). No se corren dos búsquedas a la vez: el servidor tiene 2
  núcleos y le quitaría CPU al motor. Bitácora, prompt y README puestos al día (pendientes viejos, BNB, decisión D-128).

### Vista general por perfil — 24-dic · D-126 · p199
- **Datos:** `Overview::for` (caché 30 s por usuario y cuenta) y cuentas puras en `OverviewStats`. El mercado sale de una consulta con
  límite de tiempo; una falla del motor no se guarda. Precios y 24 h en vivo por el canal público de Bybit, con respaldo cada minuto.
- **Corregido de p192:** en Paper con cierre parcial, la gráfica sumaba dos veces la parte cerrada al calcular R.
- **Ajuste de p198:** la gráfica ya no muestra las cuentas internas del VWAP (precio típico, acumulados, desviación).
- **Pruebas:** por primera vez con Laravel completo en local (PHP 8.4, PostgreSQL, Chrome; tres perfiles, escritorio y celular): encontró
  un error 500 a la segunda visita (la caché no devuelve objetos), corregido antes de entregar. `overview_test` (nueva); mutaciones 19/19.
  Regresión 110 Python + 79 PHP. El motor no cambia ni se reinicia.

### Indicadores en la gráfica y notas de ayuda — 24-dic · D-123, D-124 · p198
- **Indicadores:** `GET /v1/trade-indicators/{módulo}/{id}` en el motor (solo SELECT; velas cerradas; 500 de historia como en vivo;
  en un hilo y de a uno; ~20 ms en la prueba local). Laravel comprueba administración y cuenta propia y lo pide una vez por operación, y
  de nuevo cuando cierra otra vela. Osciladores abajo por nombre, aunque su número se parezca al precio. Si la estrategia
  falla, la gráfica sigue sin indicadores.
- **Notas:** `partials/_help_note` en Estrategias, Paper y Cuentas.
- **Corregido de p196:** el ritmo del semáforo automático contaba suscripciones con su configuración detenida en Paper, que
  no abren (`scopeRunnable`); ya no.
- **Pruebas:** `trade_indicators_test` (nueva), T13–T14 de `trade_chart_test`, L10 de `size_light_test`; ruta del motor contra
  PostgreSQL local y ventana en Chrome (administración, inversionista, celular, estrategia que falla); mutaciones 10/10.
  Regresión 110 Python + 78 PHP. Motor reiniciado.

### Gráfica en vivo — 24-dic · D-122 · p197
- **p197:** WebSocket público de Bybit (`tickers.X`, `kline.TF.X` y `kline.TF.BTCUSDT`) desde el navegador; un dibujo por cuadro
  aunque lleguen muchos datos; ping cada 20 s, conexión muda 30 s = reconexión con espera creciente (1–30 s). Si faltan velas
  (pestaña dormida) se piden al servidor. El refresco de 30 s ya no redibuja si no cambió nada (SL, marcas o cierre).
- **Dato:** al cerrar una parte en el TP, `size` no cambia ni en Real ni en Paper: el flotante en vivo resta `tp1_partial_size`.
- **Pruebas:** T12 de `trade_chart_test`; ventana en Chrome con un Bybit simulado (sube, baja, vela nueva, hueco, corte, cambio de
  temporalidad, cierre sin conexiones abiertas, inversionista); mutaciones 5/5. La conexión real a Bybit se comprueba en el
  navegador del dueño. Sin cambios en la base ni en el motor.

### Semáforo automático según las suscripciones — 24-dic · D-121 · p196
- **p196:** columna `broker_accounts.size_light_auto` (automático por defecto; una cuenta con otro número a mano sigue en manual).
  El motor calcula la ventana en la misma lectura de la cuenta (`size_light.ACCOUNT_SQL`, con `avg_monthly_trades` de
  `paper_strategy_configs`); Laravel, con la misma cuenta (`RiskLimits::paces`), una consulta para todas las cuentas. En «Límites de
  riesgo» › Editar: Automático / Manual (escribir el número pasa a manual); guardar conserva el número.
- **Pruebas:** L10 de `size_light_test`, W8 de `size_light_laravel_test`; motor y Laravel ejecutados contra la misma base local con
  resultado igual en 3 cuentas; formulario abierto en Chrome; mutaciones 10/10. Regresión 109 Python + 78 PHP. Motor reiniciado.

### Semáforo en la lista de Trading — 24-dic · D-120 · p195
- **p195:** etiqueta del semáforo de ahora por cuenta activa arriba de las abiertas y, junto a cada moneda, la del semáforo con
  que abrió (de `config_snapshot`: `size_light_mult`, `risk_base_pct`, `risk_per_trade_pct`). Lo decide el servidor
  (`viewAnalysisTools`). Una consulta más por página (`RiskLimits::lights`). BTC #192 y NEAR #193 (24-dic 15:01) son las primeras
  con el dato (×1: abrieron minutos antes de reiniciar el motor con p194).
- **Pruebas:** W7 de `size_light_laravel_test`; fragmentos compilados y ejecutados con casos reales; mutaciones 5/5. Regresión PHP 78.
  Sin cambios en la base ni en el motor.

### Semáforo de 25 y tope por dirección descartado — 24-dic · D-119 · p194
- **Estudio** (`/root/ml_lab/tope.py` y `semaforo2.py`, resultado en `pruebas_resultado.txt`): 2070 operaciones de las
  configuraciones activas, 1695 con una posición por moneda. La prueba con que se eligió 15 (p186) no respetaba esa regla.
  15 no pasó la revisión (acierta 92 %, gana a riesgo fijo en 3 de 4 semestres); pasaron 3, 25 y 30. Aviso: las
  configuraciones se escogieron mirando casi todo el periodo, y al elegir sin ver el futuro salían 8 y 10.
- **p194:** ventana 25 por defecto (migración: pasan las cuentas en 15 o 5) y `WARMUP` = 5 en el motor y en Laravel; la
  etiqueta dice «últimas 5: −2,47 · 11 de 25 cerradas». «Si todas abren a la vez» × semáforo. Gráfica: si el trailing cerró a
  mejor precio que el último SL guardado (ETH #191 y Paper #539: 1.535,57 guardado, salida ~1.545), el último escalón es la salida.
- **Pruebas:** casos nuevos en `size_light_test`, `size_light_laravel_test` (con la cuenta 11 real) y T11 de
  `trade_chart_test`; mutaciones 12/12. Regresión 109 Python + 78 PHP. Motor reiniciado.

### Cada movimiento del SL — 24-dic · D-118 · p193
- **p193:** tabla `trade_sl_moves` y trigger `record_trade_sl_move()` en `paper_trades` y `real_trades` (migración
  `2026_12_24_01`). Se eligió la base y no el motor porque el SL se escribe desde más de diez sitios. Solo se dispara si el SL
  cambia; en Real no cuenta fijarlo al abrir; en Paper la hora es la del minuto evaluado; un error al anotar queda como
  WARNING y no tumba el UPDATE del motor. Borrar una operación borra sus movimientos.
- **Gráfica:** `TradeChart::staircase` (un punto por vela, el último), «El SL se movió: N veces» y el SL de cada vela al pasar
  el cursor. Operación abierta antes de p193: empieza en el primer movimiento guardado y lo dice.
- **Límite:** si Paper mueve el SL y cierra en la misma pasada del motor, ese último movimiento no queda (tampoco quedaba
  en la operación).
- **Pruebas:** `sl_moves_migration_test` (9 casos, con PostgreSQL local; en el servidor la parte con base se salta, D-56) y
  T10 de `trade_chart_test`; mutaciones 12/12. Regresión 109 Python + 78 PHP. El motor no cambia ni se reinicia.

### Gráfica de velas de cada operación — 24-dic · D-117 · p192
- **Pedido:** ver las velas de cada operación abierta o cerrada con todos sus valores, en Paper y Real; el inversionista
  también, sin el nombre ni la configuración de la estrategia.
- **p192:** `App\Services\TradeChart` (solo lectura: la operación y `ohlcv_data`; 9 consultas como máximo) y dos rutas
  `/trades/{id}/chart`. El recorte por rol se hace en el servidor (`viewAnalysisTools`); en Real, solo cuentas de quien mira.
  Mejor y peor momento con velas de 1m, sin el minuto de la salida; TP y SL en el mismo minuto = SL. Ventana con
  lightweight-charts 4.2.3 (versión y huella fijas; se baja al abrir la primera gráfica; respaldo en unpkg), ◀ ▶ entre las
  operaciones de la página, velas después de salir, línea de BTC y actualización cada 30 s en las abiertas.
- **Corregido de paso:** en Paper, la ventana ⚙ mostraba mal el SL original de las estrategias que ponen su propio SL
  (usaba el fijo de la configuración y no `signal_sl_pct`).
- **Límite:** el recorrido del SL se ve como inicial y final; los pasos intermedios no se guardan todavía.
- **Pruebas:** `trade_chart_test` (11 casos); mutaciones 16/16; consultas ejecutadas en una base local `trade_chart_test` con
  datos inventados y ventana abierta en Chrome (administración, inversionista, celular, sin librería). Regresión PHP 78. Sin cambios en
  la base ni en el motor; Horizon no se reinicia.

### Las etiquetas ordenan — 24-dic · D-116 · p187
- **Pedido:** que las etiquetas dejen de filtrar y ordenen por lo seleccionado, con la Prueba final como orden de
  siempre y último desempate, en todas las pantallas donde están.
- **p187:** `SearchLabels::sortValues` (valor de orden de cada etiqueta, mayor = mejor; caída en negativo; ganancia y
  caída por cada 1 % de riesgo; sin dato = al final) y `compareBy`. Historial: las etiquetas llegan en el orden marcado y
  ordenan todo el conjunto antes de paginar (se quitó `BacktestBoard::passes`). «Resultados de búsqueda»: solo el enfoque
  filtra; `cmpByLabels` usa `sortv` del servidor (sort estable = Prueba final al empatar). Trading › Cuentas: `accSort`
  reordena las tarjetas dentro de su lista (`data-f-sort`), sin ocultarlas; sin etiquetas, el orden con que llegaron.
  Las tres muestran «Ordenar por (en el orden que marques)» y el número de cada una (①, ②…). Prueba nueva
  `label_sort_test` (13 casos, con el ejemplo A/B/C del dueño); mutaciones 7/7; actualizadas `search_labels`,
  `search_edge_labels`, `search_label_order_static`, `backtest_history_board`, `saved_backtests`, `accounts_filters`.
  Regresión 108 Python + 77 PHP. Horizon reiniciado (sus trabajos usan `SavedBacktests` y `BacktestBoard`).
- **p188 (mismo día, el dueño lo revisó):** los botones seguían mostrando el umbral («> 30 %») y el segundo orden no se
  notaba (con valores exactos casi nunca hay empate); en Cuentas el último desempate era el orden de la página y las
  tarjetas quedaban mal puestas al reacomodarse (el lugar se calculaba después de ordenar). Ahora: `SearchLabels::SORTS`
  (nombre y sentido, sin umbral; ⚡ para el Edge también en las etiquetas de las tarjetas), `SORT_STEP` (tramos) y
  `'_final'` (Prueba final exacta, último desempate en las tres). Comprobado ejecutando el orden de Cuentas con tarjetas
  de prueba (A/B/C del dueño y quitar todas = orden original). `label_sort_test` 17 casos; mutaciones 4/4.
- **p189 (a prueba: «hago pruebas; si me convence lo dejamos, sino volvemos a como estaba antes»):** el primer orden seguía
  opacando al resto. `SearchLabels::scores` (nota 0–100 por puesto y promedio con `SCORE_DECAY` 0,8) en el Historial, sobre
  todo el conjunto filtrado; la misma cuenta en el navegador (`SB.scores`) para Resultados de búsqueda y Cuentas. Se
  quitaron `compareBy`, `sortRaw`, `SORT_STEP` y `cmpByLabels`. Cuentas: ordenar ya no cuenta como filtro en el resumen de
  la cuenta. Comprobado ejecutando: 400 listas al azar servidor contra navegador, 0 diferencias; Cuentas con el ejemplo A–E
  del dueño. `label_sort_test` reescrito (17 casos); mutaciones 7/7. Para volver al filtro: parche nuevo que deshaga
  p187–p189 (`p189_revertir` solo vuelve a p188).
- **p190 («me gustó, pero creo que quitas el orden por defecto de Prueba final»):** con puntajes casi no hay empates y la
  Prueba final (solo desempate) desaparecía al marcar algo; en Cuentas el orden por defecto era por moneda (D-98) y no la
  Prueba final; y la pantalla ya no lo decía. Ahora `SearchLabels::withFinal` / `SB.withFinal` la suman siempre de última;
  `sortButton` muestra «① 🧱 Prueba final (por defecto)» o «③ … (siempre al final)»; Cuentas ordena por ella sin nada marcado.
  La cabecera decía «Retorno ↓» sin que ese fuera el orden: quitada la flecha. Paridad servidor/navegador: 400 listas, 0
  diferencias. `label_sort_test` 21 casos; mutaciones 4/4.
- **p191 («no pedí una etiqueta nueva; pedí que no se perdiera el orden por defecto y siguiera siendo relevante»):** se quita
  el botón 🧱 Prueba final (era el de Robustez, renombrado en p188). Mismo orden que p190: `withFinal` suma '_final' de
  última; las tarjetas muestran solo las notas de lo marcado. La etiqueta «Robustez alta» de las tarjetas sigue.

### Semáforo de tamaño en Real — 23-dic · D-115 · p186
- **Pedido:** el dueño propuso bajar el riesgo por rachas (1 → 0,6 tras 3 perdidas → 0,3 tras 2 más; y al revés con 3 y 2
  ganadas) y pidió muestrear para hallar los mejores puntos de quiebre.
- **Prueba** (`/root/ml_lab/semaforo.py`, solo lectura, por línea de comandos, 4 min): las 2066 operaciones de las 22
  configuraciones activas (dic-2024 → 22-dic-2026) en una cuenta; 199 semáforos (rachas L/W, «plata» de las últimas N con
  umbral T, tres juegos de escalones, por configuración o por cuenta); se eligen con 15 meses y se miden en los 10 que no vio.
  **Por cuenta mejora ganancia ÷ caída en 99 de 99; por configuración, en 6 de 99.** Mejor familia: plata de las últimas
  15 (21–23 contra 12,4 fijo). La regla del dueño por cuenta también mejora (41,3 contra 34,9 en todo el periodo). Escalones
  0,45 / 0,3 / 0,15: +251 % / caída 11,5 % / diciembre −8,2 % contra +197 % / 15,9 % / −12,6 % (los totales están inflados:
  configuraciones elegidas mirando casi todo el periodo; vale la comparación). Con 1 / 0,6 / 0,3 diciembre −16,8 %.
- **p186:** `trading/size_light.py` (regla pura) y `RealTrader.size_light` (lee los ajustes y las últimas cerradas con SL
  inicial de la cuenta; si falla, ×1). `open_trade` multiplica el riesgo validado antes de calcular el tamaño; la foto de
  la operación guarda `risk_per_trade_pct` (el usado), `risk_base_pct` y `size_light_mult`, y la auditoría «opened» el
  escalón. Columnas `broker_accounts.size_light_*` (encendido, 15, 2, 1,5, 0,5; CHECK de rangos). Panel «Límites de
  riesgo»: etiqueta 🟢/⚪/🔴 con la suma de las últimas 15 (App\Support\SizeLight, la misma regla; una consulta para todas
  las cuentas) y cuadro «Semáforo de tamaño» en Editar (encender o apagar pide confirmación). Pruebas nuevas
  `size_light_test` (20 casos) y `size_light_laravel_test` (13); mutaciones 12/12. Regresión 108 Python + 76 PHP. Motor
  reiniciado (sin órdenes pendientes).
- **Revisado y descartado el mismo día** (documento de opciones del dueño): bajar tamaño al perder y pausar estrategias ya
  estudiados (no mejoraban); semáforo de régimen global (ya hay filtro por configuración, y apagaría las de tendencia);
  pasar a demo al perder X % (ya existe la pérdida máxima con pausa). Tope por dirección: pendiente (el dueño duda: las
  operaciones duran horas y la señal bloqueada se pierde por D-76).

### Enfoques en la búsqueda — 23-dic · D-114 · p185
- **Pedido:** volver a «máxima ganancia, mayor consistencia, máximo win rate, drawdown bajo» y que la búsqueda se
  concentre en los marcados; temporalidades una o varias; «¿Cómo quieres buscar?» → «en grupo o separadas». El dueño:
  antes «las de alto winrate no estaban acá sino en alta ganancia».
- **Por qué fallaban antes (código e historial):** desde D-75 el enfoque solo cambiaba el orden de las etapas (mismas
  pruebas); la regla de guardado era de ganancia (+16 %) y botaba a los especialistas; con SL fijo el TP nunca es menor que
  el SL; la lista no decía qué enfoque encontró cada una.
- **Prueba** (`/root/ml_lab/enfoques.py`, solo lectura, por línea de comandos; la misma búsqueda de TR2 en 10 configuraciones
  activas, una vez como hoy, una por enfoque y win rate con TP < SL; las 3 mejores medidas en los 10 meses que no vio;
  38 min): cada enfoque escoge configuraciones distintas (0 % en común entre win rate, drawdown y el resto; 30 % ganancia–
  consistencia) y cumple lo suyo: win rate 59,5 % (contra 23,5 % del de ganancia), caída 3,2 % (contra 11,7 %), Edge 0,16
  y +3,5 %; consistencia a medias (50 %). **Máxima ganancia fue la peor después (−0,7 %)**: lo que más gana al principio
  no se repite. Buscar por separado ≈ igual o peor que escoger dentro de la búsqueda de hoy (consistencia +1,4 % contra
  +5,0 %; edge 0,16 contra 0,22). TP < SL: win rate 66,9 % pero −0,5 % y PF 1,06 (no se agrega). Con el +16 % se
  guardaban 0/30 de drawdown bajo y 7/30 de win rate. ML para buscar: ya probado (Optuna 69 % contra 76 %), no se usa.
- **p185:** una sola búsqueda (la de siempre); al terminar, cada enfoque marcado guarda sus 10 mejores por moneda y
  temporalidad (o grupo y temporalidad) con su medida en «elegir» (`staged_search.pick_by_focus`; `value` gana 'dd' y
  'edge'; `choose_stats` trae la caída). Regla opción b (`focus_ok` / `SearchFocuses::relaxed`): Edge, Consistencia y
  Ganancia con +16 %; Win rate y Drawdown bajo sin él, con PF ≥ 1,2; todos con 45 operaciones y ganar en los dos tramos.
  Columna `param_search_runs.focuses` (jsonb; NULL = de antes: guarda como siempre). Ventana: enfoques a marcar (Edge,
  Consistencia y Ganancia por defecto), «Monedas: en grupo / separadas», temporalidades una o varias en los dos (separadas:
  solo las elegidas con datos de todas las monedas). «Resultados de búsqueda»: filtro por enfoque y «Encontrada por».
  ↻ Rebuscar: con sus enfoques (las de antes, con los de por defecto). El tiempo no cambia con los enfoques. Pruebas
  nuevas `search_focuses_test` (15 casos) y `search_focuses_laravel_test` (21 casos); mutaciones 12/12; actualizadas
  `search_unified`, `search_rerun`, `search_cleanup`, `search_labels`, `search_board_cards`, `search_min_return`,
  `search_speed` (D-81 «sin enfoque» queda reemplazada). Regresión 107 Python + 75 PHP; Horizon reiniciado.
- **También del 23-dic (sin parche):** #15 «Ruptura tras compresión» creada con un script (`crear_ruptura.sh`, mismo camino
  que Nueva Estrategia). Prueba `estrategias_dic.py`: las monedas que más caen cuando cae BTC son 1000PEPE, NEAR, SUI y
  SOL (1,3 a 1,6 veces BTC); las que menos, HYPE, ZEC y BNB; NEAR −28,8 % en diciembre. Ninguna estrategia deshabilitada
  ayuda en meses de caída (con su configuración por defecto); Ruptura floja en diciembre (2 de 13 monedas); Tendencia
  +2,1 % en diciembre, 12 de 13 monedas, parecido −0,35 con la cartera.

### «Tendencia con cortos» en el motor de TR2; nueva «Ruptura tras compresión» — 23-dic · D-113 · p184
- **#14 creada con un script** (`crear_estrategia.sh`: llama a `StrategyController::store`, el mismo camino del botón
  Estrategias → Nueva Estrategia, con la prueba del código con el motor). El dueño preguntó por qué fuera de la pantalla:
  quedó en la misma tabla y con los mismos controles; debió preguntarse antes si prefería cargarla él.
- **Backtest con el motor de TR2, config fija** (`/root/ml_lab/tendencia_bt.py`, por línea de comandos: no ocupa el motor
  web que atiende a Real; 13 monedas, 1D, SL 18 %, TP 90 %, BE 99, sin trailing/tiempo/filtros, da vuelta; dic-2024 →
  22-dic-2026; 1 % por operación): 817 operaciones, win rate 32 %, PF 1,23, 10 de 13 monedas ganando (pierden XRP, DOGE,
  HYPE), +43,6 % sumado, diciembre 2026 +25,4 %; con SL 10 % +89,9 %, con 30 % +28,2 %, en 4h +33 % (8 de 13): no depende
  del SL; 1D es el intervalo. Parecido −0,35 con la cartera; en diciembre (0,3 %) cartera −9,9 %, tendencia +7,6 %; juntas
  el peor mes pasa de −9,9 % a −2,3 %.
- **Errores de instrucciones corregidos:** «break-even 0» activa el break-even al entrar (sin break-even = 99, como la
  búsqueda); el TP debe ser menor que 100 (90 %); la casilla del formulario se llama «Cierre por señal opuesta» (sección
  «Cierres adicionales»; en el motor es close_on_opposite: cierra y abre la contraria) y **manda sobre el JSON**: el
  primer backtest del dueño sin marcarla dio 94 operaciones, win rate 9 %, −14,3 %.
- **Backtest del dueño en el formulario** (13 monedas, 1D, SL 17 %, TP 90 %, sin BE, sin trailing, sin límite de duración,
  señal opuesta, 0,3 %): 805 operaciones, win rate 31 %, PF 1,11, +6,5 % (suma), 2,4 ★, Edge 0,03 % por 1 % de riesgo.
  Coincide con la prueba sin diciembre (el formulario corta el 30-nov). Diferencia con la prueba larga (+230 %): allí cada
  moneda usaba 1/13 de la cuenta sin stop y el periodo era 2022 → hoy (incluye 2022 y diciembre); aquí 0,3 % con SL 17 %
  usa menos del 2 % de la cuenta por moneda (~4× menos) en dic-2024 → nov-2026. El dueño: «no me convence… para eso está
  el backtest». Acordado: decidir con el backtest de enero (con diciembre) y criterios fijados hoy (ver Estado).
- **Búsqueda con estas estrategias:** el buscador apaga «Cierre por señal opuesta» en 3 de cada 4 pruebas
  (`staged_search.BASE` y el sorteo) y su ajuste manda: solo cuentan las filas con la etiqueta «Señal opuesta».
- **p184:** estrategia nueva **«Ruptura tras compresión»** (`docs/estrategias/ruptura_compresion.py` + `.config.json`):
  bandas de 40 velas a 2 desviaciones; si el ancho estuvo entre el 20 % más angosto de 120 velas en las últimas 5 y el
  cierre rompe la banda, entra en esa dirección; stop de la señal (`signal_sl_pct`, que Paper y Real también usan) hasta
  la media al entrar, entre 1 % y 25 %. Diferencia con la prueba larga: allí salía al volver a la media día a día. La
  rotación (mejor sola) no encaja en el diseño por moneda. Prueba nueva `ruptura_compresion_test` (14 casos, motor real
  incluido; mutaciones 8/8); `tendencia_cortos_test` T10 con BE 99 y TP 90. Regresión 106 Python + 74 PHP; sin reinicios.

### Estrategias que ganen cuando la cartera pierde; nueva «Tendencia con cortos» — 23-dic · D-112 · p183
Pedido del dueño: «no encuentro una forma de ganar en rachas malas como diciembre… hoy tengo 10/10 pérdidas».
Scripts aparte en `/root/ml_lab` (solo lectura).
- **Prueba 1 (`defensa.py`):** las 22 configs activas casi no se parecen mes a mes (correlación 0,08), pero en diciembre
  14 de 22 perdieron juntas: las compras dejaron −41 % y los cortos +8 % (con 1 % por operación). Defendieron FSupertrend
  (+1,4 %) y EMA/Donchian (+1,2 %); las que más perdieron, Cruce de Medias (−20,6 %) y VWAP (−11,7 %); la mejor,
  FSupertrend · ETH · 1D (+15,5 %). Tendencia con cortos (30/60/90 días, 13 monedas): ganó en diciembre y se parece poco
  a la cartera; con 60 días elegidos antes de junio ganó ~+31 % de junio a diciembre. (La prueba justa con la cartera del
  1-jun no se pudo hacer: `pasado.jsonl` se borró en la limpieza.)
- **Revisión de las 5 recomendaciones del dueño:** reversión a la media (ya es la familia más grande y la que más se parece
  a la cartera: no compensa), rotación y rupturas (medir), continuación por retrocesos y selección dinámica (baja: no
  atacan diciembre / ya probado sin ventaja).
- **Prueba larga (`diarias.py`):** velas diarias públicas de Bybit 2020→2026, 13 monedas, costos y funding (las compras
  pagan, los cortos no cobran), sin apalancamiento; en cada semestre desde 2022 los parámetros se eligen SOLO con lo
  anterior. Tendencia: +230 % (+27 %/año), 7/10 semestres, 2022 +8,9 %, dic-26 +8,4 %, parecido 0,00 a BTC y 0,12 a la
  cartera, eligió 30 días los 10 semestres, peor caída 51 %. Rotación: +213 %, 8/10, 2022 +37 %, pero dic-26 −5,9 %.
  Ruptura tras compresión: +130 %. Reversión de corto plazo: −79 % (descartada). BTC comprado y mantenido: +4 %.
  Mezclada con la cartera (jun → dic): la tendencia baja el peor mes de −9,9 % a −6,5 % y diciembre a −1,2 %.
  Sesgos a tener en cuenta: solo las 13 monedas que existen hoy (supervivencia); la tendencia es nerviosa (usar con poco
  tamaño). **Corrección de medida:** en estos estudios el % de la cartera se calculó dividiendo entre la cuenta inicial
  cada resultado de configuraciones que en su backtest crecían con interés compuesto: los % de la cartera (p. ej. el −10 %
  de diciembre y los de protección del 22-dic) salen inflados; no afecta a las candidatas ni a las comparaciones de un
  mismo estudio. Corregir en la próxima medición.
- **p183:** estrategia nueva **«Tendencia con cortos»** en `docs/estrategias/tendencia_cortos.py` + `.config.json` (se
  carga desde Estrategias → Nueva Estrategia, como BNF y Triángulo; el motor no cambia): señal continua = signo del
  retorno de `lookback_days` días (30) con banda muerta opcional; con `close_on_opposite` da vuelta la posición en cada
  cambio de tendencia y vuelve a entrar tras un stop mientras la tendencia siga. 1D (probado), 4h y 2h; en 1h/15m no da
  señales (más de 450 velas). Recomendado: SL de catástrofe amplio, TP amplio, sin BE, sin trailing, sin cierre por
  tiempo, sin filtros, riesgo bajo. La rotación no encaja en el diseño por moneda de TR2 (proyecto aparte).
  Prueba nueva `tendencia_cortos_test` (15 casos, motor real incluido; mutaciones 8/8). Regresión 105 Python + 74 PHP;
  sin reinicios.

### Investigación ML fase 2: cierre (documento del dueño del 22-dic) — 23-dic · p181
Estado de cada punto del pedido «Nueva fase de investigación ML» (criterio del dueño: solo se implementa lo que demuestre
ventaja medible; si las reglas sencillas siguen siendo mejores, se conservan):
- **1. Revisión de los experimentos anteriores:** hecha (sin informe aparte). Limitaciones encontradas: el evaluador ML salía
  inflado porque reconocía moneda y estrategia (con monedas no vistas bajaba a 59–65 %); la primera prueba de protección
  usaba configs elegidas mirando ese mismo periodo (se repitió con las elegidas el 1-jun); hay una sola fecha de corte.
- **2A. Optuna:** hecho; no mejora (5 primeras que siguen ganando 69 % frente a 76 % de la búsqueda actual). No se adopta (D-110).
- **2B. Puntaje de robustez sin ML:** hecho en parte; no mejora (55–62 % frente a 67 %); medir bien las vecinas pediría
  backtests nuevos y no se ve rentable (D-110).
- **2C. Modelos especializados:** no se hicieron. Cambio de régimen: ya probado con reglas (freno de BTC) sin ventaja;
  riesgo de cartera: resuelto por tamaño (0,3 %); configs robustas: el ML ya falló y sin información nueva no se repite.
- **2D. Protección de la cartera:** hecho; los frenos no protegen de forma confiable en la prueba justa; protege el tamaño:
  0,3 % aplicado (D-109, D-110).
- **3. Metodología:** meses que la elección no vio y costos reales en todo; falta validar con varios periodos (las velas de
  1 m completas empiezan a fines de 2024 para muchas monedas).
- **4. Restricciones:** cumplidas (todo en `/root/ml_lab`, prioridad baja, Optuna en un entorno aparte, sin tocar la
  plataforma). El incidente de 10 min del 22-dic fue del script de riesgo, no de la investigación (D-110).
- **5. Informe:** el dueño pidió solo actualizar la bitácora (23-dic); no se hace documento aparte.
- **Conclusión:** ningún ML ni método nuevo superó lo actual; lo que mejoró la plataforma fue simple: 0,3 % de riesgo
  (D-110) y medir Edge, etiquetas y estrellas por cada 1 % de riesgo (D-111).

### Edge, etiquetas y estrellas por cada 1 % de riesgo — 23-dic · D-111 · p180
- **Resto del Historial a 0,3 % (dueño: «también se vuelven a correr, las calificaciones dependen de correr el backtest»):**
  `/root/riesgo_config.php aplicar resto 20` (alcance «resto» = los no implementados; 20 s de pausa entre backtests por la
  lección del tick; sin respaldo, a pedido del dueño): 18 guardados, ninguno con otros cambios. Total: 40 backtests.
- **Problema (dueño):** «el valor de Edge bajó mucho; lo que antes estaba sobre 0,7 ya no vale nada, no lo puedo tomar como
  referencia». La cuenta era correcta (retorno ÷ operaciones) pero dependía del riesgo: a 0,3 % cada operación gana ~0,3×.
  Lo mismo «Ganancia alta» (> 30 %) y «Drawdown bajo» (≤ 10 %, que se regalaba), y la nota de la caída de las estrellas
  (subía sola). Propuesta del dueño: «que el Edge se divida entre el riesgo actual, así tenemos un valor global; igual con
  la ganancia en las estrellas».
- **Cambio (p180):** lo que crece con el riesgo se mide **por cada 1 % de riesgo** (÷ `risk_per_trade_pct` del backtest; 1 %
  si falta): Edge, «Ganancia alta», «Drawdown bajo» y la nota de la caída de las estrellas. No se tocan PF, win rate, meses
  positivos ni «retorno ÷ caída» (no dependen del riesgo). Comprobado con un caso real: VWAP · SOL, 1,04 %/mes y caída
  2,88 % a 0,3 % → 3,47 % y 9,60 % por 1 % (a 1 % eran 3,48 % y 9,32 %). La ganancia y la caída reales se muestran igual.
  Donde: `RatingHelper::riskOf/detail/inputs/fromMetrics` (las monedas heredan el riesgo), `SearchLabels::edge/for/riskOf`,
  `BacktestBoard::summary` (`risk_pct`), `SavedBacktests::cardFor` (Historial, Cuentas, ventana ⚙, comparación),
  `StrategyConfigSync` (`star_rating`), lista de Estrategias y resultado del backtest (también al abrir uno guardado).
  Pantalla: junto al Edge, «por 1 % de riesgo» solo si el riesgo no es 1 %; la explicación del Edge lo dice. Las búsquedas
  corren con 1 %: no cambian. Prueba nueva `risk_normalized_metrics_test` (20 casos; mutaciones 11/11);
  `rating_unified_test` D2/D3/D5 con las líneas nuevas. Regresión 74 PHP (no cambia Python); sin reinicios.

### Riesgo desde la configuración; investigaciones B y A; incidente de 10 min sin manejo en Real — 22/23-dic · D-110 · p179
- **El riesgo sale de la configuración del Historial (dueño):** «el riesgo se configura en la configuración del Historial;
  de ahí pasa a Real… actualice los valores en configuración, corras el backtest y guardes». Cómo se hizo:
  1. Primero, como puente, el 22-dic ~18:26 se puso a mano en la base el riesgo propio de las 22 suscripciones
     (`risk_override_pct` = 0,30 y 0,60 en ZEC Cruce): con p178 instalado el valor no se había guardado y Real seguía en 1 %.
  2. Script aparte `/root/riesgo_config.php` (modos `simular` y `aplicar`, como el dueño de `storage/`): a cada backtest
     implementado le cambia el riesgo, lo vuelve a correr y lo guarda por el mismo camino que la pantalla
     (`executeAjax` → `saveBacktest`, con firma), y la sincronización de siempre actualiza Paper y Real. Seguridad: si
     además del riesgo cambiaba cualquier otro ajuste, no guardaba ese backtest. Simulación: 22 de 22 listos, ninguno con
     otros cambios, mismas operaciones; retorno y caída a ~0,3× (ZEC Cruce a 0,6×). Aplicado: 22 guardados, cada uno
     «1 actualizada» en Paper/Real; respaldo en `storage/app/riesgo_config/respaldo_20261222_234709.json`.
  3. Al final vació el riesgo propio de la suscripción solo donde ya era igual al de su configuración (22): Real toma el de
     la configuración y nunca pasó por el 1 %. El botón «Riesgo» de Trading › Cuentas (p178) se queda para excepciones;
     una suscripción nueva toma el riesgo de su configuración (sin «riesgo por defecto por cuenta»: idea descartada).
- **Incidente (lección):** los backtests del script pasan por el motor (1 worker). Durante la tanda de guardado (22 seguidos,
  ~25 s cada uno) el tick de Real se atrasó: alerta «Trading real sin gestionar posiciones» a las 18:50 (cuenta #11) y
  «gestionando de nuevo» a las 19:00 (hora Bogotá), justo al terminar la tanda. ~10 min sin break-even, trailing ni cierre
  por tiempo del bot (las posiciones siguieron con su SL/TP en Bybit). **Regla:** las tandas de backtests por el motor se
  corren con pausas entre uno y otro, o sin posiciones abiertas en Real.
- **Investigación B · puntaje de robustez sin ML** (`/root/ml_lab/robustez.py`, sobre la búsqueda «como el 1-jun», 17
  búsquedas, 1.954 configs, medido jun → dic): las 5 primeras por la Prueba final (D-107) siguieron ganando el 67 % (típico
  +5,1 %); vecinas, Prueba final + vecinas, parejo + vecinas, robustez completa y solo parejo, entre 55 % y 62 % (típico
  +2,0 a +3,9 %); al azar 53 %. Mediana de vecinas: 1 (solo están las aceptadas), así que la idea no se pudo medir bien sin
  backtests nuevos. Pista sin confirmar: con una sola por búsqueda, «solo parejo» perdió menos (−6,6 % frente a −30,1 %).
  Aviso: con la primera de cada búsqueda la cartera jun → dic perdió con todas las reglas (por eso importa el 0,3 %).
- **Investigación A · Optuna** (`/root/ml_lab/optuna_lab.py`, entorno aparte `/root/ml_lab/venv_opt` que ve las
  librerías del motor sin tocarlas; 8 combinaciones como el 1-jun, mismo presupuesto que la búsqueda actual, ~970 pruebas;
  58 min): 5 primeras que siguen ganando: búsqueda actual **76 %** (típico +6,0 %), Optuna 69 % (+3,6 %), Optuna con la
  mitad 68 % (+1,8 %), al azar 69 % (+2,0 %). Optuna encuentra más «Elegir» (+37 % frente a +33 %) y 3× más aceptadas pero
  rinden menos después (configuraciones de suerte); ahorra poco tiempo (2,1 frente a 2,8 min). No se adopta.
- **C:** los modelos especializados no se hacen (ver el cierre de la fase 2).

### Protección de la cartera: frenos medidos y descartados; riesgo en Real por estrategia — 22-dic · D-109 · p178
Pedido del dueño (tras el −10 % de diciembre): «necesito mucha más protección y seguridad ante meses como estos»; antes,
«¿y si un ML decide cuándo abrir y cerrar, sin las estrategias?». Todo medido con scripts aparte en `/root/ml_lab`
(solo lectura), con el motor, los costos y las velas de 1m de la plataforma, simulando **una sola cuenta compartida como
en Real** (cada operación arriesga el 1 % de la cuenta; resultados sumados, sin interés compuesto).
- **ML que opera solo** (`velas_export.py`, `ml_opera.py`; 13 monedas, velas de 1 h, 12 h de tenencia, costos 0,21 %,
  aprende hasta el 22-dic-2025 y se mide después): 8.996 operaciones, 47 % ganadoras, **−33,3 %** en 13 meses y pierde con
  todos los umbrales; las estrategias, en el mismo periodo, +26,95 % (optimista); comprar y mantener −7,19 %. Descartado.
- **Frenos** (`proteccion.py`, `proteccion2.py`): no abrir compras si BTC (o la moneda) cayó X % en 7 días; pausa de N días
  si la cuenta perdió L % en 7 días (al reanudar cuenta de cero); mitad de tamaño con volatilidad 1,5×; tope de abiertas;
  y combinaciones. Con las 22 de hoy (dic-2024 → ayer, optimista) «BTC 10 %» parecía ideal (peor mes −10,4 % → +0,1 %),
  pero en la **prueba justa** (la primera de la lista de cada búsqueda hecha como el 1-jun-2026, medida jun → dic, meses
  que no vio; 913 operaciones) ningún freno protege de forma confiable: sin frenos −18,3 % y caída máx. 87 %; «BTC 10 %»
  queda igual (salva 7,5 en meses malos y cuesta 7,5 en buenos); las pausas casi todas empeoran (cortan los rebotes); el
  plan que se iba a construir, «BTC 10 % + pausa 15 % · 7 días», es la peor fila (−72,9 %, caída 110,7 %); achicar con
  volatilidad empeora en las dos. **El parche de frenos se canceló** (el dueño, 22-dic).
- **Lo que sí protege es el tamaño:** con 21–22 estrategias en una cuenta y 1 % por operación (el riesgo actual), el peor
  mes de la prueba justa fue −30,3 %; todo escala en proporción. El dueño acepta como máximo −10 % en un mes → **0,3 %**
  (peor mes −9,1 % en la prueba justa; oct → dic +16 % en la justa y +61 % con las de hoy).
- **Riesgo diferenciado** (`riesgo.py`; elige con jun → sep, comprueba con oct → dic contra un control con el mismo riesgo
  total repartido igual): dar más a las más sólidas gana poco (+1 a +8 puntos en la justa, −1 a +3,5 con las de hoy) y
  depende de una sola estrategia; el ranking cambia (la n.º 1 de la justa perdió −11 % después). La única sólida en las
  dos: **Cruce de Medias Móviles · ZEC · 4 h** (+27 % y +17 % después). Decisión: todas 0,3 % y esa 0,6 %.
- **p178:** no había pantalla para el riesgo propio de Real (`real_strategy_subscriptions.risk_override_pct`, que el motor
  ya usaba: `RealTrader.subscription_risk`). Ahora en Trading › Cuentas cada moneda suscrita muestra «Riesgo X %» (o «(config.)»)
  y se cambia con SweetAlert (0,05–2 %; vacío = el de la configuración); «Riesgo de todas…» lo aplica a toda la cuenta; arriba,
  «Si todas abren a la vez: X % de la cuenta» (una posición por moneda; solo las activas). Rige desde la próxima operación
  (el dueño eligió no achicar las abiertas). Paper y el motor no cambian. Regla en `App\Support\RealRisk` (la del motor),
  rutas `trading.subscriptions.risk` / `risk-all`. Prueba nueva `real_risk_override_test` (29 casos; mutaciones 10/10);
  `investor_accounts_labels_test` C1 cuenta también el mensaje de riesgo. Regresión 73 PHP (no cambia Python); sin reinicios.
- **Instalador (lección):** si una prueba de la regresión fallaba sin escribir nada en su salida, el `grep` vacío del
  resumen cortaba el instalador (`set -e`) **antes de volver atrás** y dejaba los archivos del parche sin commit. Venía de
  los instaladores anteriores (nunca ocurrió: todas sus regresiones dieron TODO OK). Corregido en p178 (`|| true` en el
  resumen) y probado en una copia: con una prueba rota restaura todo y no hace commit.

### Cerrar antes las operaciones que van ganando y se dan la vuelta: medido y descartado — 22-dic · D-108
Pedido del dueño: «una vez abierta una operación, ¿se puede saber si va ganando y se va a revertir, para cerrarla antes de
que cierre en negativo, usando ML?». Medido con scripts aparte (`/root/ml_lab/devolucion.py`, `devolucion_casos.py`,
`devolucion_ml.py`; solo lectura): backtest de 24 meses de las 22 configuraciones activas con el motor de la plataforma y
el recorrido minuto a minuto (velas de 1m) de cada operación.
- **Sí pasa mucho:** 1.991 operaciones, 1.244 perdedoras; el 59 % de las perdedoras llegó a +1 % a favor (−98.337 USDT),
  el 41 % a +2 % (−62.815), el 26 % a +3 %, el 13 % a +5 %. En Paper hay solo 7 cerradas con ese dato (3 llegaron a +1 %).
- **Reglas fijas «si llegó a +X %, que no cierre por debajo de +Y %»** (simuladas minuto a minuto, contando también las
  que se habrían cortado camino al TP): las 8 variantes pierden frente a hoy, de −35.559 a −149.575 USDT (p. ej. +2 % →
  piso +0,3 %: mejora 510 operaciones pero corta 333 que iban al TP: −84.714). Lo que se salva es poco; lo que se corta
  es la ganancia grande.
- **ML (HistGradientBoosting; en cada momento en que llega a +1/+2/+3 % decide «cerrar ya» o «dejar correr»; entradas:
  minutos hasta ahí, lo que falta al TP, movimiento de 15 min / 1 h / 4 h, rango de la última hora, hora, día, lado,
  régimen, estrategia, moneda, temporalidad; aprende con operaciones hasta el 14-nov-2025 y se mide con las 743
  posteriores):** pierde con todos los umbrales (−7.049 a −68.264 USDT), acierta 50–59 % (casi al azar) y cuanto menos
  interviene menos pierde. «Cerrar siempre» en +1/+2/+3 %: −96.187 / −79.378 / −73.468. Máximo posible sabiendo el
  futuro: +116.061 (la plata existe, pero no se puede anticipar con lo que se sabe en el momento).
- **Decisión (D-108):** no se agrega cierre anticipado (ni regla ni ML); las salidas siguen con SL, TP, BE y trailing de
  cada configuración. Las pérdidas después de ir ganando son el precio de dejar correr a las ganadoras.

### Investigación de ML y nuevo orden de la lista (p176) — 22-dic · D-107
Todo con scripts aparte en `/root` y `/root/ml_lab` (solo lectura; herramientas de ML instaladas aparte, en
`/root/ml_lab/venv`: scikit-learn 1.5.2), sin tocar la plataforma. El dueño trajo un plan para integrar ML (evaluador
de estrategias, Optuna, filtro de entradas, cierres, aprendizaje continuo). Se revisó: el documento decía ~500.000
configuraciones por moneda (son ~1.000 por moneda y temporalidad, p150); filtro de entradas y cierres por ML
descartados (D-99 ya mostró que «predecir» entradas no funcionó); se propuso medir primero.
- **Revisión de las frágiles (`/root/fragiles.php`):** #131 ya no existe; #133, #118, #93 y #137 reoptimizadas por el dueño
  y pausadas, sanas frente a las otras 22 activas; solo #93 va de más a menos (1.ª mitad +67 %, 2.ª +25 %). Sin cambios.
- **¿Lo que la búsqueda ve al elegir anticipa la Prueba final? (`/root/medir_seleccion.php`, 170 búsquedas, 18.795
  aceptadas):** solo el 52 % siguió ganando; las 5 primeras por «Elegir + Validación» el 37 %; cuanto más ganó en
  «Elegir», menos siguió ganando (63 % → 40 %): premia a las suertudas.
- **Experimento de ML (HistGradientBoosting, entradas = lo que se sabe al elegir):** 80 % en búsquedas que no vio, pero
  inflado (lo que más mira es moneda y estrategia: todas las Pruebas finales caen en meses parecidos); con monedas que no
  vio, 59–65 %.
- **Diciembre (futuro real de todas las búsquedas; `diciembre.py`, 152 búsquedas, 3.588 corridas):** todo perdió (~−1 %);
  ML +0,46 y Prueba final +0,37 puntos sobre el azar; la lista de entonces −0,18.
- **Datos viejos (`pasado.py`: la búsqueda de la pantalla repetida como el 1-jun-2026, 24 meses o 18 si no hay 1m desde
  jun-2024; 21 de 22 combinaciones, 1.973 aceptadas; futuro jun → 21-dic):** las 5 de arriba por Prueba final 67 %
  (+5,1 %); orden de entonces 56 % (+3,3 %); ML 56 % (+2,5 %); al azar 54 % (+0,7 %); todas 44 % (−1,3 %).
- **Fallas propias en el camino (corregidas):** pedir velas hasta hoy (las de 1m de hoy están incompletas: la regla p166
  no corre nada) → hasta ayer; reusar señales guardadas de otro periodo (`SIGNAL_CACHE`) → `ps.drop_data`.
- **Decisión (D-107):** la lista (y el Historial) ordenan por ganancia en la Prueba final; el ML no se implementa por
  ahora. Para repetir: `/root/ml_lab/prueba_pasado.sh` y `prueba_diciembre.sh` (solo lectura).
- **p176:** `SearchResultSummary::compareRows` (Prueba final ↓; sin Prueba final al final), texto del orden en la pantalla,
  `cli/search_audit.py` ordena igual. Pruebas: `search_board_test` O1/O1b/W11, `backtest_history_board_test` A11,
  `search_coverage_test` O1/O1b (fallan con la regla anterior). Regresión 72 PHP + 104 Python (cambia un archivo Python).

### Ventana ⚙ de la operación rediseñada: compacta, abierta ≠ cerrada, más información (p174) — 22-dic · D-106
- **Pedido del dueño (tras instalar p173):** más compacta, mejor diseño, más información y que se distinga bien una
  operación abierta de una cerrada (estaba mezclado). Maqueta con los cuatro casos (Paper/Real × abierta/cerrada)
  aprobada: «me encanta, procede». Los botones duplicados en Real ya los había quitado p173.
- **Cambio:** `trades/_config_modal` nuevo (encabezado con insignia abierta que late o cerrada con su duración; arriba
  PnL flotante o resultado neto; barra SL → TP con entrada, ahora / salida y, en Paper, mejor y peor punto; tres cajas
  niveles · ejecución · dinero; configuración y parámetros como etiquetas; cambios del Historial en una franja; error de
  la orden en Real). `TradeConfigView` agrega el precio actual (Redis `price:SÍMBOLO`, si no el endpoint de precios con
  3 s), la cuenta (solo id, broker, tipo y nombre: nunca las claves), el SL original y la duración, con funciones puras
  (`floating`, `trackPos`, `priceAt`, `duration`, `originalSl`).
- **Dinero:** Paper registra el cierre y el TP1 por separado (cada uno neto): neto = cierre + TP1, bruto = neto +
  comisiones + funding de los dos; Real trae `pnl` / `net_pnl` del total (Bybit).
- **Pruebas:** `trade_config_modal_test` T6 (flotante, barra en largos y cortos, mejor/peor, duración, SL original) y T7
  (abierta ≠ cerrada, cuentas sin claves, mejor/peor solo Paper); mutaciones 7/7; render local de los cuatro casos en
  escritorio y teléfono. Regresión PHP 72 (no cambia Python). Sin reinicios (solo la vista y su servicio, que Horizon no usa).
- **Instalación (22-dic, ~14:55 UTC):** sobre p173 (`4bdca7e`); 72 PHP TODO OK en 4 s; commit `a79d570`, push OK.
  Pendiente: que el dueño lo vea en pantalla (una abierta y una cerrada, en Paper y en Real).

### Consistencia sobre los meses con operaciones y ventana «Configuración usada al abrir» (p173) — 20/22-dic · D-105 · D-104
Los dos cambios los empezó el dueño en el VPS (20-dic, sin commit) y se terminaron y empaquetaron el 22-dic.
- **Consistencia (D-105).** Pedido: «un mes sin operaciones no se debe contar: 24 meses con 3 sin operar son 21»; las
  estrellas dependen de ella. Ya estaba en pantallas, estrellas y guardado (versión del VPS); se completó:
  - **Una sola regla** (`BacktestMonths::isActive` / `activeConsistency`): un mes cuenta si operó alguna moneda; es
    positivo si la suma de las monedas es > 0. La usan el controlador (lo que se guarda), el resultado del backtest, el
    Historial / tarjetas (`BacktestBoard::summary`) y la búsqueda; las estrellas (`RatingHelper`) llevan la misma regla
    escrita (no depende de otras clases). Antes había cuatro copias del cálculo.
  - **Guardados viejos:** la tarjeta y la comparación tomaban la consistencia **guardada** (regla vieja) mientras el
    Historial mostraba la nueva; ahora `cardFor` usa la recalculada desde los meses (sin meses: la guardada). Un mes
    sin el dato de operaciones (backtests muy viejos) cuenta, como antes: si no, su consistencia caía a 0.
  - **Tarjeta compartida** (`_config_card`: Trading › Cuentas, resultado del backtest) mostraba el % nuevo con el conteo
    viejo («88 % · 15/24»); ahora «positivos/activos», como el Historial y la búsqueda.
  - **Búsqueda (con OK del dueño):** guarda las operaciones de cada mes (`mn`) junto al retorno (`m`); la consistencia
    de cada fila y la que decide qué pasa de etapa (`choose_stats`, objetivo «consistencia») usan la regla nueva
    (`staged_search.active_months` / `consistency`). Búsquedas anteriores sin `mn`: un mes con retorno 0 = sin operar.
  - **Lo que no cambia:** el promedio mensual sigue sobre todos los meses; la consistencia guardada en
    `paper_strategy_configs.consistency_pct` se actualiza al volver a sincronizar cada config (las pantallas ya la
    recalculan al leer).
- **Ventana «Configuración usada al abrir» (D-104).** Botón ⚙ en cada operación de Paper y de Trading (solo admin) con la
  copia congelada al abrir, estrellas, ★ Preferida, etiquetas, Edge, niveles, parámetros y qué cambió después en el
  Historial. Correcciones sobre la versión del VPS: **Paper daba error 500** (`Gate` sin importar en
  `PaperTradingController`); en Trading las abiertas tenían **dos** ⚙ y las **cerradas ninguno**; listas anidadas en los
  parámetros rompían la vista; `null == 0` en PHP ocultaba cambios (p. ej. BE vacío → 0); sin copia congelada se mostraba
  vacío (ahora la config viva, avisado). La lógica quedó en `App\Services\TradeConfigView` (antes duplicada en los dos
  controladores), la tarjeta es la del Historial (`cardFor`), y el botón y el JavaScript en un parcial cada uno.
- **Pruebas:** nuevas `consistency_active_months_test.php` (C1–C5), `search_consistency_active_test.py` (S1–S5) y
  `trade_config_modal_test.php` reescrita (T1–T5, antes solo buscaba textos); las tres fallan con la versión del VPS;
  mutaciones 17/17. Ajustadas: `rating_unified_test` (cargaba solo RatingHelper), `investor_hides_strategies_test` (celda
  con ⚙). Se suma a la regresión `search_label_order_static_test` (p172, no estaba en la lista). Render local de la
  ventana en escritorio y teléfono. **El instalador reinicia Horizon** (toca clases que usan sus trabajos, lección del
  19-dic) si no hay una búsqueda corriendo.
- **Instalación (22-dic, 14:35 UTC):** desde los cambios sin commit del VPS (guardados en `/root/patches/p173/vps_wip/`);
  regresión 72 PHP + 104 Python TODO OK en 12 min 7 s; Horizon reiniciado (14:35:46 UTC); commit `4bdca7e`, push OK.

### Orden por etiqueta en orden de clic en «Resultados de búsqueda» (p172) — 19-dic · D-103
- **Pedido del dueño:** al filtrar por una etiqueta, que ordene por esa etiqueta; si se pulsan varias, la primera pulsada = criterio primario.
- **Cambio (solo JS en `param-search/board.blade.php`):** `SORT_FIELD` (campo por etiqueta) + `SORT_DIR` (`dd` ascendente, resto descendente) + `cmpByLabels` que recorre `labOn` (Set, preserva orden de inserción) como criterio en cascada. `render()` aplica `shown.sort(cmpByLabels)` cuando hay etiquetas activas. Empate final → orden original del servidor (sort estable). En `labelBar` se muestra `ordenado: X → Y ·` antes de `Mostrando X de Y`.
- **No cambia:** filtro, paginación, PHP, Historial de backtests (descartado por el dueño), ni el orden por defecto cuando no hay etiquetas.
- **Pruebas:** `php -l` OK; `tests/Forensic/search_label_order_static_test.php` verifica que `SORT_FIELD` cubre todas las etiquetas de `SearchLabels::LABELS` y que `render()` aplica el sort.
- **Archivos:** `resources/views/param-search/board.blade.php`, `tests/Forensic/search_label_order_static_test.php`.

### Resultado del backtest guardado visible al abrir la edición (p171) — 19-dic · D-102
- **Pedido del dueño:** al guardar un backtest y luego editarlo, ver los resultados del guardado sin tener que volver a correrlo.
- **Cambio:** en `BacktestingController@run`, si viene `?backtest_id=N`, se arma un `$savedResult` (misma forma que el AJAX: `strategy`, `interval`, `symbols_list`, `aggregate_metrics`, `individual_results`, `save_payload`) a partir de `Backtest::metrics/config_params/symbols/strategy_snapshot` y se pasa a `run.blade.php`. La vista renderiza el parcial `backtesting.partials.results` dentro de `#results-container` **en carga**, con `'preloaded' => true`; el `DOMContentLoaded` estiliza las etiquetas del resultado guardado. En `results.blade.php`, el formulario «Guardar en Historial» se oculta cuando `$preloaded` (ya está guardado). Al pulsar «Ejecutar», el AJAX reemplaza el contenedor como antes y vuelve a mostrar «Guardar» + comparación guardado/ahora (D-101).
- **No** se toca el flujo de guardado ni la firma: `$savedResult` no necesita `signature`.
- **Pruebas:** `php -l` OK; vista probada en pantalla (backtest #224 abierto, tarjeta visible sin ejecutar). **No requiere reinicio de Horizon** (solo controlador y vistas; no toca clases de jobs).
- **Archivos:** `app/Http/Controllers/BacktestingController.php`, `resources/views/backtesting/run.blade.php`, `resources/views/backtesting/partials/results.blade.php`.

### «Crear en historial» fallaba por Horizon con la clase vieja (p158) — 19-dic · sin cambios de código
- **Síntoma:** en «Resultados de búsqueda» (#433, Cruce de Medias · HYPE · 4h, fila `HYPEUSDT-240-721`), al crear en historial el badge quedaba en «✗ No se creó · reintentar»; el motor sí corría (200 OK; 77 trades, WR 35.06 %, PF 2.47).
- **Causa:** `results.created` guardó `Call to undefined method App\Support\SearchLabels::edge() (View: backtesting/partials/results.blade.php)`. `SearchLabels::edge()` existe desde p158 (05:42 UTC) y PHP-FPM lo veía (la pantalla mostraba Edge), pero `trading2-horizon` llevaba desde el 4-dic 21:47 UTC sin reiniciar: los workers tenían la clase vieja en memoria. El job `CreateBacktestsFromSearchJob` (cola `research`) llama a `SavedBacktests::cardFor()` → `SearchLabels::edge()` y fallaba.
- **Solución:** `systemctl restart trading2-horizon` (19:04 UTC) y reintentar. A los 58 s: `status: done`, backtest **#224** (HYPEUSDT 4h, 77 trades, WR 35.06 %, Sharpe 1.68, PF 2.47).
- **Lección (regla nueva):** si el parche toca clases PHP usadas por jobs de Horizon (`app/Support/*`, `app/Services/*`, `app/Jobs/*`), el instalador debe reiniciar Horizon (`systemctl restart trading2-horizon`) y verificar `ActiveEnterTimestamp`; que la web se vea bien no basta.

### Sin las filas CONSOLIDADO / GUARDADO / COMPARATIVO en el resultado del backtest (p170) — 19-dic · D-101
- **Pedido del dueño (tras ver p168):** «tengo dos comparadores; me gustó el tuyo, es más completo: quita esas tres filas».
  Preguntó por el rating en la comparación: ya estaba (fila «Estrellas»); no se cambió.
- **Cambio:** la tabla «Resumen por moneda» deja solo la fila de cada moneda; se quitan CONSOLIDADO (el total ya está en
  la tarjeta), GUARDADO (PREVIO) y COMPARATIVO (la columna «Contra lo guardado» las reemplaza) y su cálculo. La nota del
  DD consolidado (C5-12, D-62) queda bajo la tabla con varias monedas: el DD de la tarjeta es el de la peor moneda.
- **Pruebas:** `backtest_drawdown_columns_static_test` (una fila de plantilla, DD de la tarjeta = el del controlador,
  nota C5-12), `rating_unified_test` D2/E3 y `backtest_result_card_test` R4 ajustadas; fallan con la vista de p168 y sin la
  nota. Render local sin las filas; regresión PHP local 69 OK.
- p169 (`d69dc62`) corrió 68 pruebas PHP en vez de 69 (lista copiada de p167, sin `backtest_result_card_test`); solo
  cambiaba la bitácora. Corregido desde p170.

### Resultado del backtest con la tarjeta del Historial y comparación con lo guardado (p168) — 19-dic · D-101
- **Pedido del dueño:** «Resultados» mostraba poca información frente al Historial y «Resultados de búsqueda»; maqueta
  aprobada; luego pidió ver la comparación guardado / actual de lo más relevante. Con su OK, también el trailing.
- **Cambio (solo pantalla):** el resumen usa la tarjeta del Historial (`trading.partials._config_card`) armada con
  `SavedBacktests::cardFor`, la misma función que arma el Historial (se extrajo de `enrich`, sin base ni Laravel). Las
  métricas que se guardan se calculan una vez (`$saveMetrics`) y alimentan el formulario y la tarjeta: lo que se ve antes
  de guardar es lo que mostrará el Historial. Última columna: editando un guardado, 11 filas guardado / ahora / cambio
  (`SavedBacktests::compare`: más es mejor salvo la caída; operaciones por mes sin «mejor»; sin «−0»); backtest nuevo,
  sus operaciones por mes. La línea «Configuración» se reemplaza por las etiquetas de color (`SB.cfgTags`), dibujadas al
  insertar el resultado; un trailing fijo de 1 % o menos va en ámbar. Tablas, filas GUARDADO / COMPARATIVO, guardado,
  Paper y sincronización sin cambios.
- **Pruebas:** nueva `backtest_result_card_test.php` (R1–R5; falla con el código anterior); mutaciones 13/13;
  `levels_laravel_test` V3 y `rating_unified_test` E4 ajustadas (miraban la línea «Configuración» y el armado viejo de
  las métricas). Render local con Blade real: escritorio y teléfono, con y sin backtest guardado. Regresión PHP (69).
- **Instalación (19-dic, 16:34 UTC):** sobre p167 (`2a6b1c8`); regresión 69 PHP TODO OK en 5 s (no cambia Python);
  prueba nueva R1–R5 PASS; commit `fc55a6f`, push OK; sin reinicios. Simulado antes: instalación, «YA APLICADO», sin
  p167 (se detiene sin escribir), prueba que falla (restaura los archivos sin commit), revertir y revertir dos veces.
- **Visto por el dueño** con un backtest guardado: aprobado; pidió quitar las filas viejas (p170).

### Verificación de p166 en pantalla y pendientes — 19-dic (sin cambios de código)
- **#134 (backtest #218)** vuelto a correr en la pantalla: −27,96 %, 964 operaciones, 41,49 % ganadas, PF 0,72, sin aviso
  «NO CONFIABLE» (usó velas de 1m): igual que el diagnóstico. Causa de la diferencia con el +100 % guardado: trailing fijo
  de 1 % activo desde la entrada; con vela grande el trailing se medía desde el máximo de cada vela H4 (capturaba casi
  toda la subida), con 1m se ve que HYPE se mueve más de 1 % en minutos y el trailing cierra enseguida. El trailing no
  aparece en la línea «Configuración» del resultado (mejora opcional propuesta).
- **#128 (backtest #196)** vuelto a correr: +56,05 %, 74 operaciones, 33,78 % ganadas, PF 1,94, caída 6,31 %, 4,8 estrellas:
  igual que el diagnóstico; se queda.
- **Búsquedas de HYPE:** todas las anteriores a p166 se hicieron con vela grande (HYPE empezó a cotizar dentro del periodo):
  su ranking favorecía trailing ajustado y break-even. Se recomendó volver a correr FSupertrend 72h y Cruce de Medias en
  HYPE H4; las demás monedas ya usaban velas de 1m (diagnóstico de las 23).

### Backtests confiables con velas de 1 minuto; #134 pausada (p166) — 19-dic · D-100
- **Revisión de filtros** (script suelto `/root/revision_filtros.py`, solo lectura; resultado en
  `/root/revision_filtros_19dic.txt`): por cada config activa, la config tal cual contra +BTC, +Macro H4 y los dos, sobre
  las mismas velas (24 meses hasta el 18-dic). Regla fija: mejora si sube el retorno, no empeora la caída y gana en las
  dos mitades. **24 de 25 quedan igual**: los filtros empeoran casi todas (p. ej. #93 DOGE 15m +131 % → +20 % con BTC y
  +3 % con macro; #113 ETH H2 +29 % → +11 % con macro). Reversión a la Media en H4 con Macro H4 da 0 operaciones (el
  filtro mira las mismas velas H4 y siempre contradice la entrada en la banda). La única que «mejora» es la #134 con
  +BTC (−26,1 → −22,4 %), pero sigue perdiendo: no se aplica. Ninguna config cambió.
- **Hallazgo #134:** su backtest guardado (+100 %, 602 operaciones, 59,8 % ganadas) no se reproducía con velas de 1m
  (−26 %, 918, 41,7 %). Los parámetros de Paper/Real son idénticos a los del backtest (sin problema de sincronización).
  Causa (`/root/diag134_19dic.txt`): HYPE empezó a cotizar el 05-dic-2024 12:00 y sus velas de 1m empiezan a las 12:55;
  por la Regla de oro 4 (1m en todo el rango o en nada) el backtest se simuló con vela grande los 24 meses, y ese modo
  —tenido por «pesimista»— infló el resultado (break-even/trailing dentro de la vela).
- **Diagnóstico de las 25 activas** (`/root/diag_1m.py`, `/root/diag_1m_19dic.txt`): repite cada backtest guardado; **23 OK**
  (con 1m y se reproducen); **#134** vela grande +100 % → con 1m **−28 %**; **#128** vela grande +80,9 % → con 1m
  **+56,1 %** (mismas 74 operaciones, PF 2,25 → 1,94, misma caída: se queda).
- **p166 (D-100):** `listing_trade_from` (moneda nueva: se opera desde la primera vela con 1m, hasta 7 días de recorte),
  `BacktestData.trade_from` (pantalla, búsqueda y herramientas), `coarse_exits` + aviso «NO CONFIABLE» en el Log de
  Errores y problema de calidad; la búsqueda salta lo que no tiene 1m; el botón del Log dice «resultado NO CONFIABLE».
  Sin bloqueos (decide el dueño). Al instalar se pausa la **#134** con el camino de «Detener» (auditado; si tuviera
  operación abierta, sus suscripciones quedan «terminando su operación»).
- **Pruebas:** `listing_minute_test.py` (L1–L4: recorte, tope de 7 días, final corto, huecos, historia completa igual que
  antes, no opera antes de `trade_from`, calidad, búsqueda) y `untrusted_backtest_view_test.php` (U1–U3); mutaciones
  12/12 (una decimotercera, «sin revisar si ya cubren», sobrevivía: se reforzó L1b). Regresión completa (cambia
  Python) y reinicio del motor.
- **Pendiente del dueño:** volver a guardar el backtest #196 de la **#128** (Historial → Editar → Ejecutar → Guardar) para
  que su config muestre el resultado real (≈ +56 %); opera igual (mismos parámetros).

### p164 retirado y commit borrado; sesión del 19-dic anotada (p165) — 19-dic · D-99
- **Pedido del dueño:** revertir la herramienta de calidad de señal (p164, `ca24fca`), **borrar el commit** del historial y
  anotar todo lo de la sesión, incluida la última investigación.
- **Cómo:** `main` vuelve a `0d61155` (p163) y encima va este commit de documentación; empuje con
  `--force-with-lease` contra `ca24fca` (si alguien hubiera empujado otra cosa, no pisa nada). El commit borrado queda
  respaldado en `/root/patches/p165/p164.bundle` por si hiciera falta recuperarlo (`p165_revertir.sh`). El código queda
  idéntico byte a byte a p163 (el instalador lo verifica): regresión PHP; la Python de p163 sigue valiendo. Sin
  reinicios (el motor nunca cargó la herramienta). Los resultados quedaron en `/root/calidad_senal_19dic.txt` y `.json`.
- **Por qué se hizo como patch:** al pedir «ármalo» se trató como código del proyecto sin preguntar; el dueño lo
  esperaba como prueba. Para análisis de un solo uso, preguntar antes: script suelto en `/root` o herramienta en el
  repositorio.

### Sesión del 19-dic — análisis de riesgo (sin cambios de código salvo p164, retirado)
- **Diciembre por Edge (3–18 dic):** Real Demo 40 operaciones, 9 ganadas, −7.073 USDT (comisiones 701); Paper 46, 9
  ganadas, −2.117 USDT. En 15m: 11 operaciones y 0 ganadas (−3.972). Configs con ≥ 10 operaciones al mes: 12 y 0
  ganadas. Los backtests de Edge alto también perdieron (un SL cada uno). BTC cayó de ~60k a ~42k entre el 3 y el 5-dic.
  Patrimonio al inicio del mes 164.193,80 USDT: la pérdida fue ≈ −4,3 % (no −15 %, cifra corregida en la sesión).
- **Cuenta 11 (demo):** una posición por moneda activa; límite de pérdida mensual (5 %) y máximo de operaciones
  abiertas (3) **apagados a propósito** por el dueño para ver el comportamiento sin límites; pico de 9 abiertas a la vez.
- **8 operaciones de «FSupertrend — HYPE H2» sin config** (ids 126–151, 11–15 dic, −1.902 USDT): la config se borró
  después; no queda nada operando.
- **Fragilidad de las configs activas:** muy frágiles #134, #131, #133, #118, #93, #137; frágiles #119, #124, #136,
  #113, #116, #75, #98; sólidas #129, #109, #135, #123, #128, #117, #126, #130, #110, #127, #114 (#122 con 15,6 % de
  caída flotante). Solo 6 de 25 usan la tendencia de BTC y 3 la macro H4. El dueño se encarga de las acciones.
- **Tamaño de posición (conversación):** martingala descartada (con Win rate 30–45 % y rachas de 11–12 pérdidas,
  quiebra casi segura; tabla de probabilidades por Win rate). Pros, contras y ejemplos de anti-martingala, bajar por
  racha, tamaño por Edge, por volatilidad y piramidar: ninguna convenció al dueño.
- **Calidad de señal (D-99):** herramienta p164 (ya retirada) sobre 4.255 operaciones del backtest de las 25 configs
  activas (01-ene-2025 → 18-dic-2026) más 34 de Paper y 29 de Real cerradas. Por clase: favorable 823 ops, 0,088 %/op
  (t −4,54); normal 2.370, 0,319 %; incierto 1.062, 0,422 % (t +2,32). Por factor ganan más las entradas con BTC en
  contra (t 3,55), macro H4 en contra (t 3,8), en lateral ADX < 20 (t 3,02) y después de una pérdida (t 2,48); la
  volatilidad alta sale algo peor sin ser concluyente (t −1,16). Tamaño 1,5 / 1 / 0,5: retorno 1.277 → 1.089 %, caída
  −29,9 → −31,3 %, peor en las dos mitades; en diciembre ayudó un poco (caída del mes −26,3 → −23,3 %); mejora el
  retorno en 9 de 25 configs. En vivo (pocas operaciones, todas de diciembre) la macro H4 a favor sale mejor (t ≈ 2):
  al revés que el backtest. **Conclusión: no sirve ni para subir ni para bajar; no se implementa.**
- **Hallazgos:** config **#134 (HYPE H4) pierde −29,7 % en el backtest hasta ayer** (918 operaciones, caída −32 %): la
  única activa en negativo, ya la más frágil; revisar o sacar de Paper/Real. En diciembre la suma de las 25 configs en
  backtest da −20,7 %: fue el mercado, no una config.
- **Alternativa propuesta (pendiente):** no predecir sino limitar el riesgo abierto a la vez (en diciembre llegaron a
  ser 9 operaciones = 9 % expuesto a un solo movimiento): tope de riesgo total abierto (3–5 %), tope de longs a la vez,
  límite mensual (D-66, ya existe) y menos configs del mismo estilo o monedas correlacionadas. Medirlo antes con la
  cartera completa (operaciones superpuestas en el tiempo); falta que el dueño diga si como script suelto o en el
  repositorio.

### Filtros, orden por moneda y prioridad, y acordeón en Trading › Cuentas (p163) — 19-dic · D-98
- **Pedido del dueño:** filtros en «Agregar configuración» y en Trading › Cuentas, sin nombres de estrategias para el
  inversionista. Respuestas: «Añadir todas» tal cual (todas); orden por moneda y después la prioridad; el filtro de las
  suscripciones afuera, porque con otro broker aparecen otras suscripciones; acordeón por cuenta (el dueño recordaba que
  quedó pendiente de versiones anteriores; no estaba escrito en DECISIONES, BITACORA ni en el historial del repositorio),
  desplegadas al cargar y sin recordar nada. Maqueta aprobada.
- **Orden:** `App\Support\CoinPriorityOrder` (puro): primera moneda A → Z, la ★ de esa moneda primero (D-85), id. El modal
  (`TradingController::accounts`, con `preferred` por grupo) y la lista (con las monedas suscritas en la cuenta) lo usan.
- **Filtros (en la página, sin servidor):** `accBuildBar` arma las opciones con los datos de las tarjetas (`data-f-coins`,
  `data-f-iv`, `data-f-labels`, `data-f-acc` y, solo admin, `data-f-sid`); Estado mira las filas de moneda (con la moneda
  elegida si la hay); etiquetas con su umbral (`SearchLabels::defs`), todas a la vez; aviso sin resultados; se rearma tras
  agregar por AJAX y al cerrar el modal; el del modal se limpia al abrirlo. Sin `localStorage`.
- **Acordeón:** botón en el encabezado (`aria-expanded`), cuerpo `acc-body-N`; resumen `acc-sum-N` con las mismas
  unidades que «Configuraciones suscritas (N)».
- **Pruebas:** `accounts_filters_test.php` (F1–F10, con el orden probado con datos; con el código anterior falla;
  mutaciones 12/12). `accounts_cards_test` A1 ajustada (el orden del modal cambió por esta decisión). Render local con
  Blade real (admin e inversionista, dos cuentas, 1280 y 390 px): filtros, acordeón, modal y refresco por AJAX simulados;
  la página del inversionista no lleva ningún nombre de estrategia. Regresión según D-93: solo PHP. Sin reinicios.

### La cuenta no cambia el estado de sus suscripciones; 🗑️ deshabilitado con operación abierta (p162) — 19-dic · D-97
- **Reporte del dueño:** (1) pausar la cuenta cambiaba el estado de todas las suscripciones: debe haber un interruptor general
  (la cuenta) y uno individual (cada suscripción), y los estados se mantienen; (2) suscripciones pausadas que «no se activaban»;
  (3) no eliminar suscripciones con operaciones abiertas.
- **Clasificación:** (1) **defecto**: `toggleStatus` pausaba todas las activas al pausar la cuenta y al reanudar no las
  devolvía. La línea sobraba: la cuenta pausada ya bloquea entradas en el motor (`entries_allowed` de la cuenta). (2)
  **mismo defecto**: las seis pausadas de la cuenta 11 (165, 166, 170, 172, 173, 174) no tenían nada que impidiera activarlas
  (sin `retire_on_close`, Paper activa, usuario activo, sin operaciones vivas); quedaron así por una pausa de la cuenta. El
  dueño las reactivó a mano. (3) **refutado como defecto** (el servidor ya lo bloquea en el botón, al eliminar la estrategia y
  al eliminar la cuenta; el dueño confirmó que nunca se eliminó una con operación abierta) y **sugerencia** aplicada: el 🗑️
  deshabilitado con la explicación.
- **Cambios:** `BrokerAccountController::toggleStatus` sin tocar suscripciones y con mensajes nuevos; la lista consulta una
  vez por cuenta las suscripciones con operación viva (mismos estados que `openTrades()`) y avisa si la cuenta está pausada.
- **Pruebas:** `account_pause_subs_test.php` (P1–P5; con el código anterior falla; mutaciones 7/7). Regresión según D-93: solo
  PHP. Sin reinicios.
- **p160 aceptado (19-dic):** el dueño cerró a mano una operación de la cuenta Demo con «Cerrar» y quedó bien.

### Trading › Cuentas con las tarjetas del Historial (p161) — 19-dic · D-96
- **Pedido del dueño:** mejorar «Configuraciones suscritas» y el modal «Agregar configuración» con los elementos de las listas
  de `strategies/resultados` y `backtesting/history`, sin cambiar su configuración ni su funcionamiento; ocultar al
  inversionista los valores de configuración y el nombre de la estrategia; mejorar cómo se ve el estado de cada suscripción.
  Respuestas: el riesgo por operación sí se le muestra al inversionista; sin funciones nuevas (nada de casillas). Maqueta
  aprobada («me encantó, procede»), con la tarjeta agregada en gris hasta cerrar el modal.
- **Datos:** `SavedBacktests::cardsByIds` arma las filas del Historial para unos backtests concretos con las mismas consultas
  agregadas (sin N+1). `TradingController::accounts` lo llama una vez para la lista y el modal, y ordena el modal como el
  Historial (`BacktestBoard::compare`; sin backtest guardado, al final). La lista refrescada por AJAX calcula sus tarjetas sola.
- **Vistas:** `trading/partials/_config_card` (tarjeta de cinco columnas con los estilos de `param-search._cards`),
  `_sub_coins` (cada moneda con borde y etiqueta de estado y los mismos formularios), `_add_config_button` (mismo formulario
  de agregar) y `_account_cards_css` (todo bajo `.acc-*`). El modal pierde la grilla SL/TP/BE/duración/riesgo y las cuatro
  notas de estrellas; la configuración del admin se ve con `SB.cfgTags`, y para el inversionista el JSON no se escribe.
  JS: «Agregando…» con el botón bloqueado (sin doble envío), «✓ Agregada a la cuenta», restauración si falla, contadores de
  disponibles y «Añadir todas» oculto sin disponibles; al cerrar el modal salen las agregadas, como antes.
- **Pruebas:** `accounts_cards_test.php` (A1–A10; con el código anterior falla; mutaciones 14/14). Ajustadas a la nueva
  estructura: `investor_accounts_labels_test` (L4), `real_subscriptions_flow_test` (D5–D8: lista + `_sub_coins`),
  `levels_laravel_test` (V3: SL/TP con `SB.cfgTags`) y `rating_unified_test` (D4: estrellas desde `SavedBacktests`).
  Render local con Blade real (admin e inversionista, 1280 y 390 px, flujo de agregar simulado). Regresión según D-93: solo
  PHP (no cambia el motor). Sin reinicios.

### Cierre manual de operaciones Real en /trading (p160) — 19-dic · D-95
- **Pedido del dueño (requerimiento del 19-dic, punto 5):** botón «Cerrar» en cada operación abierta con confirmación; orden al
  broker, cierre registrado (motivo, usuario, hora, resultado); error del broker en la ventana sin cerrar la operación; doble
  clic sin cierre duplicado; no se borra. Respuestas (19-dic): cierre total; admin e inversionista, cada uno lo suyo; la
  suscripción sigue activa; demo y real. Maqueta aprobada («sí está bien, procede»), con título «Acción» en la columna.
- **Motor:** `POST /v1/real/close-trade` → `start_manual_close`: toma el turno exclusivo de la cuenta (espera 10 s; ocupada =
  409), verifica que la operación sea de esa cuenta (404) y esté `open` (409), audita `manual_close_requested` con el usuario y
  lanza en segundo plano `RealTrader.close_trade(trade, 'manual_close')` (la misma de siempre: reclamo open → pending_close,
  orden reduceOnly, cancela la parcial del TP, liquida con el closed-pnl y audita); al terminar audita `manual_close_result` y
  suelta el turno. Responde 202 enseguida.
- **Laravel:** `TradingController::closeTrade` (solo cuentas del usuario y `open`; espera HTTP 20 s) y `closeStatus`
  (`App\Support\ManualCloseStatus`: cerrada / rechazada / sin confirmar / en curso, solo con lo auditado después del último
  pedido; neto con `RealPnl`). Vista: columna «Acción», botón solo en `open`, confirmación con «Cancelar» por defecto, sin nombre
  de estrategia para el inversionista, consulta del estado cada 3 s hasta 90 s; «manual close» en la ayuda de razones de cierre.
- **Pruebas:** `real_manual_close_test.py` (motor, 7 casos) y `real_manual_close_laravel_test.php` (estado, controlador, rutas,
  pantalla); con el código anterior fallan; mutaciones 13/13. Regresión según D-93: PHP y Python (cambia el motor).
- **Instalación:** reinicio del motor solo sin operaciones Real `pending_open` / `pending_close` (espera hasta 2 min) y con
  `/health` OK; Horizon no se reinicia (no cambian trabajos en cola).
- **Aceptado (19-dic):** el dueño cerró a mano una operación de la cuenta Demo y quedó bien.

### Edge por operación, etiquetas con su umbral y sin filtro de pérdidas (p158) — 19-dic · D-94
- **Pedido del dueño (requerimiento del 19-dic, puntos 2–4, aclarado en el chat):** Edge = retorno total ÷ operaciones como un
  valor más de «Métricas» en las dos listas, con el número en verde (≥ 0,70 %), ámbar (0,30–0,69 %) o rojo (< 0,30 %); solo
  con Edge alto, la etiqueta «🎯 Edge alto», que filtra; los botones de filtro con el umbral de cada etiqueta; fuera el filtro
  «Solo con pérdidas prolongadas» (la alerta queda en la tarjeta). Sin estrellas ni orden nuevos.
- **Datos antes de fijar los umbrales (lectura de solo lectura, 19-dic):** 41 backtests guardados: alto 14 (0,71–2,00 %,
  mediana 1,01), medio 17 (0,34–0,68, mediana 0,44), bajo 10 (0,08–0,27, mediana 0,21); todos con riesgo 1 % por operación
  (el Edge es comparable entre ellos).
- **Código:** `SearchLabels::edge()` / `edgeLevel()` (el nivel se decide con el valor redondeado que se ve: 0,695 → 0,70 alto),
  `EDGE_HIGH_PCT = 0.70`, `EDGE_MID_PCT = 0.30`, etiqueta `edge` en `LABELS` y en `for()`; `SearchLabels::defs()` da cada
  etiqueta con su umbral, armado con las mismas constantes que la deciden. `displayRows` y `SavedBacktests` entregan
  `edge` (valor y nivel); `BacktestBoard::passes()` sin el parámetro de pérdidas; `SavedBacktests::filters()` sin `loss` (una
  dirección vieja con `loss=1` se ignora). Vistas: Edge en «Métricas» con `.hb-edge.high|mid|low` (en `param-search/_cards`);
  botones de filtro con «(umbral)»; sin el botón de pérdidas. En el Historial, un backtest anterior a D-70 muestra «≈» en el Edge.
- **Pruebas:** `search_edge_labels_test.php` (nueva; con el código anterior falla; mutaciones 12/12). Ajustadas:
  `search_labels_test` (E0 con `edge`; base con 100 operaciones para que el Edge no llegue a alto en los casos de umbral; V2,
  V6), `backtest_history_board_test` (A12, B1, B2, C3) y `saved_backtests_test` (L1–L3). Arnés con Playwright de
  «Resultados de búsqueda» (1280 y 390 px): 28/28. Regresión según D-93: solo PHP (no cambia Python).
- Solo PHP, vistas y documentos: sin migración ni reinicios.

### «Resultados de búsqueda» con las tarjetas del Historial (p159) — 19-dic · D-92
- **Pedido del dueño (requerimiento del 19-dic, punto 1):** que `/strategies/resultados` se vea como `/backtesting/history`,
  sin agregar ni quitar funciones, y con las dos estadísticas que faltaban: Win rate (estaba solo como texto chico bajo
  «Trades») y Sharpe (no se mostraba). Maqueta interactiva (tabla actual vs tarjetas, computador y celular) aprobada el 18-dic.
- **Hallazgo:** los datos ya llegaban a la pantalla: `summarize()` da `win_rate`, `sharpe_ratio` (promedio de las monedas,
  guardado por la búsqueda) y `avg_monthly_pnl`. Solo cambia la vista; el servidor, el motor y la búsqueda no se tocan.
- **Código:** `param-search/_cards.blade.php` (nuevo): los estilos de las tarjetas, movidos tal cual desde
  `backtesting/history.blade.php` (un solo lugar para el diseño), más la tarjeta elegida (`.hb-row.sel`, borde morado sin
  tapar la bandera) y la casilla junto al nombre (`.hb-pick`). `param-search/board.blade.php`: la tabla y las tarjetas de
  celular se reemplazan por una tarjeta por configuración (configuración con casilla, monedas, detalle por moneda y estrellas
  · retorno y promedio al mes · métricas · tramos con barras y «cruza un corte» · búsqueda con bandera, periodo y avisos ·
  estado en el historial y ↻ Rebuscar; abajo configuración de color, origen, «mismo resultado», etiquetas y alerta).
- **Pruebas:** `search_board_cards_test.php` (nueva; con el código anterior 6 fallos; mutaciones 12/12). Se ajustan las que
  fijaban la tabla (`search_board_test` W7, `search_labels_test` V3, `search_floating_dd_test` F5,
  `staged_search_laravel_test` V4, `search_three_segments_static_test` tramos, `rq01_screens_static_test` H1/B1,
  `search_cleanup_test` U2) y las que buscaban los estilos dentro del Historial (`backtest_history_board_test` C2, H1): mismo
  dato, en la tarjeta o en el parcial. Arnés con Playwright (vista real con los endpoints simulados, 1280 y 390 px): 22/22,
  sin errores de consola ni desborde. Regresión 101 Python + 62 PHP.
- **Primera instalación (19-dic) revertida sola por el instalador:** falló `collector_ingest_test` P1, ajena a la pantalla. Causa: la prueba usaba una fecha fija (03-nov); desde el 15-dic la serie quedaba a más de 999 velas de 1h y `update()` tomaba el camino de ponerse al día (`catch_up`), que no usa el doble de prueba y bajaba velas reales de Bybit (a una base simulada: nada llegó a la base real). Arreglo: fechas relativas a hoy y verificación de que se usó el doble (`len(asked) == 1`); con la fecha fija falla, con la nueva pasa. El collector no cambia.
- **Instalador más rápido (D-93):** regresión según lo que cambia (aquí PHP y Python, porque cambia una prueba `.py`), de a 2 en paralelo, con avance y duración.
- Solo vistas y pruebas: sin migración, sin reinicio del motor ni de Horizon (cachés de vistas y `php -l` de cada vista compilada).

### Documentación al día (p157) — 18-dic
- **Pedido del dueño:** «actualiza las md». Revisión de todos los `.md` contra el código de `main` = p156 (`a3e3ba2`).
- **PROMPT_MAESTRO → V7.7:** cabecera y versión; §4 con los tiempos de las colas (research 25.500 < 25.800 s desde
  p132; decía 11.100 < 11.400), tablas nuevas (`param_search_deletions`, `python_engine_state`) y el volcado del
  esquema ya al día desde p121; §7 con el estado al 18-dic y dos tandas nuevas (ciclo 6, p114–p126; p127–p156); §8 con
  la lección de research corregida y 11 lecciones nuevas; §9 con los pendientes vigentes (eran los del 24-nov).
- **README:** `ops/` sin `backtest_from_search.php` (quitado en p149) y con `search_audit.sh`, `ohlcv_rewrite_chunk.sh`
  y `datafix/`; Paper (cierre parcial, pausar), Real (circuit breaker D-68, señal vencida D-76, cierre parcial D-73,
  D-69, prioridad D-85, límites D-66); las 10 migraciones del 24-nov al 06-dic; 14 tareas programadas (decía 12; faltaba
  `ohlcv-overlap-check`); tiempos de research; regresión 101 + 61 (decía 86 + 41); pendientes sin lo ya decidido
  (Fase 12, Horizon como root D-64, funding D-90).
- **DECISIONES:** la cabecera apuntaba a `VALIDACION_AUDITORIA_13NOV.md` (quitado en p152); dos preguntas abiertas nuevas
  en «Pendientes de decisión» (pausar BinHV45, Ichimoku y BNF; boceto CFG-06/07/09). Ninguna decisión cambia.
- **FASE12:** estado final al inicio (nada por decidir) y marcas de D-34 y D-67 en sus secciones.
- **Bitácora («▶ Próxima sesión»):** mandaba cargar BinHV45 e Ichimoku, ya probadas y descartadas el 05-dic; la tarea
  manual dice V7.7.
- Solo documentación: sin cambios de código, base ni servicios; sin reinicios.

### Tendencias largas, opción B: herramienta de comparación (p127) — 30-nov
- **Pregunta del dueño:** en una tendencia larga el TP cierra toda la posición y se pierde el resto. Opciones explicadas:
  A TP parcial + trailing (no existe hoy: TP1 cierra el 100 %), B sin TP solo trailing (se puede probar ya), C TP que pasa
  a trailing con fuerza de tendencia, D reentrar. Decisión: «procede» con el camino prudente: probar B con datos y, si
  promete, construir A con su comparación controlada.
- **Nuevo:** `tools/analysis/compare_exits.py` (solo lectura, baja prioridad): cada config dos veces con las mismas velas;
  solo cambia la salida: actual vs sin TP (99 %, el máximo que acepta el pedido) + trailing de la config o 2,5×ATR
  (`--trail-atr`). Mismas métricas y resumen que C6-07. Ninguna config cambia.
- **Prueba:** `compare_exits_test.py` (nueva: solo cambian TP y trailing; trailing propio se respeta; TP automático también
  se quita; con tendencia sintética «tendencia» no cierra por TP y gana más por operación); mutaciones 5/5; regresión
  86 + 41.
- **Resultado (servidor, 30-nov; 20 configs, 24 meses, trailing de la config o 2,5×ATR):** retorno: tendencia 10, actual
  10; profit factor: tendencia 11, actual 8; caída máxima: actual 13, tendencia 5 (sin TP la caída sube). Gana mucho sin TP
  en PEPE #88 (19 → 149 %), SUI #82, XRP #83, NEAR #86, DOGE #59, ZEC #73, LINK #75; pierde mucho en SOL #70 (31 → −2 %),
  BTC #89 (27 → −15 %), BNB #87 (39 → 0,5 %), ETH #84, DOGE #74. Conclusión: no sirve para todas; las tendencias largas
  existen en la mitad de las configs → la opción A (TP parcial + trailing) es la que puede tomar lo mejor de las dos.
- **ROI (consulta):** es la rentabilidad sobre lo invertido; TR2 ya la muestra como retorno de la cuenta (Demo: +10,52 %
  al 25-nov). El ROI por posición de Bybit es sobre el margen (multiplicado por el apalancamiento) y no sirve para
  comparar.

### Tendencias largas, opción A en backtest: cierre parcial en el TP (p128) — 30-nov · D-73
- **Decisión del dueño:** «Construir A en backtest primero»: solo backtest + comparación al 50 % (también 30 % y 70 %);
  Paper/Real solo si gana, con otra decisión.
- **Motor (`backtesting/engine.py`):** `tp1_close_pct` (por defecto 100 = como siempre, mismos trades bit a bit). Con menos:
  al tocar el TP se cierra ese % (precio, comisión y funding de esa parte), lo cerrado se suma al saldo, el SL del resto pasa
  a la entrada (`be_activated`), el TP se quita y el resto sigue con el trailing. Todo queda en **un solo trade**
  (tamaño total, salida = promedio ponderado, PnL sumado, `tp1` original, campos `tp1_partial_size/price/time`); el
  motivo de salida es el del resto (`trailing_stop`, `break_even`…). Con 1m el resto sigue desde el minuto siguiente al
  del TP; sin 1m, desde la vela siguiente (no se sabe qué pasó en la vela después del TP). El funding posterior al
  parcial lo paga solo lo que sigue abierto. Abierto al final: `end_of_data` con el parcial incluido, fuera de las
  métricas (D-35). `trailing_after_tp1`: el trailing empieza solo después del parcial (para las configs sin trailing:
  antes del TP todo es como hoy).
- **Pedido y reglas:** `BacktestRequest.tp1_close_pct` / `trailing_after_tp1`; `request_rules.json` (Laravel y Python):
  «Cierre parcial en el TP (%)» > 0 y ≤ 100. La pantalla no lo envía: nada cambia para el usuario.
- **Herramienta:** `tools/analysis/compare_partial.py` (solo lectura, baja prioridad, una config a la vez, mismas velas):
  actual vs TP 30/50/70 % (`--pcts`); el resto con el trailing de la config o 2,5×ATR desde el parcial (`--trail-atr`).
  Resumen: cada % contra actual por métrica, la mejor por config y retornos por moneda.
- **Pruebas:** `partial_tp_test.py` (nueva; falla con el código viejo): 100 % igual que siempre, 30/50/70 %, long y short,
  con y sin 1m, trailing en tendencia, interruptor, costos y funding por parte, fin de datos, validación; mutaciones
  12/12. `compare_partial_test.py` (nueva): mutaciones 5/6 (la que vive, quitar la copia de las velas, es equivalente:
  el motor ya las copia). Regresión 88 + 41.
- **Sin reinicio:** el motor en marcha sigue con el código anterior (mismo comportamiento: nadie envía el parámetro);
  la herramienta corre en un proceso aparte con el código nuevo.

### Sesión del 02-dic — resumen
| Parche | SHA | Qué cambió | Decisión |
|---|---|---|---|
| p134 | `30e4506` | BinHV45 e Ichimoku (Freqtrade) en `docs/estrategias/`; pausar estrategias sin Paper activa; vista previa de estrategias nuevas | D-77 |
| p135 | `69568f6` | Pausar/activar con la ventana SweetAlert de «Eliminar»; el candado explica por qué | D-77 |
| p136 | `c94bf02` | «Resultado» del historial = lo que muestran las pestañas; la búsqueda ya no guarda lo que no llega a +5 % | D-74 · D-58 |
| p137 | `0a77056` | Bitácora: limpieza de datos del dueño (búsquedas, operaciones, backtests a «Manual»); sin código | D-78 |
| p138 | `d513de0` | Las búsquedas ya no se borran solas (antes: últimas 10); historial de 20 en 20 | D-79 |
| p139 | `5989f45` | Etiquetas en los resultados de búsqueda, alerta de pérdidas prolongadas y filtros; «Destacadas» en el historial | D-80 |
| p140 | `3fde6e5` | Búsqueda unificada (sin «¿Qué buscas?») y mucho más amplia: todas las herramientas del formulario de backtest | D-81 |
| p141 | `ff15ed5` | Auditoría de instrumentos: Real arma el trailing fijo del resto al llenarse el parcial; trailing ATR de Real con la mecha de 1m; 1m también en 15m/30m; «Drawdown bajo» con la caída flotante | D-82 |
| p142 | `a0bb9f6` | Pantalla de backtest: «← Volver» regresa a la página exacta de donde se vino (con sus filtros); «Implementar en Paper» se queda en el Historial | D-83 |
| p143 | `a9381d7` | Pausar / encender Paper desde su pantalla (solo Paper); al encender, opción de borrar todo su historial con respaldo | D-84 |
| p144 | `872acbe` | Estrategia preferida por moneda para Real (★ en el Historial): decide cuál abre si dos de la misma moneda dan señal a la vez | D-85 |
| p145 | `399c613` | «Resultados de búsqueda»: todas las búsquedas juntas con filtros por estrategia, moneda y temporalidad; reemplaza la página de cada búsqueda | D-86 |
| p146 | `b6865dc` | Borrar resultados seleccionados (o todos los del filtro), aviso al ejecutar con resultados anteriores y auditoría de borrados | D-86 |
| p147 | `7088e97` | ↻ Rebuscar (desde 1 mes): relanza la búsqueda completa y al terminar la reemplaza (se mantiene / ya no cumple / nueva, con registro) | D-86 |
| p148 | `106c92b` | «Resultados de búsqueda» de ~60 s a menos de 1 s (el JSON se leía varias veces por fila); aviso al ejecutar con prefiltro; panel de avance de las búsquedas en curso | D-86 |
| p149 | `572e828` | Limpieza de búsquedas: código, columnas y datos en desuso fuera (tapadas, de estrategias pausadas, fallidas viejas; con respaldo y registro); el aviso al ejecutar ya no falla en silencio; indicador de carga | D-86 |
| p150 | 6228f7c | La búsqueda abarca lo que hacía bien la vieja y más: etapa 1 con y sin trailing, historial, sorteo de configuraciones completas y refinamiento; orden «gana la prueba final → retorno → estrellas» | D-87 |
| p151 | 3df4bac | Auditoría de cobertura de la búsqueda: compara la búsqueda con una completa de ≈ 9.300 configuraciones en un caso real (solo lectura) | D-87 |
| p152 | 2aeff73 | Limpieza general: código, rutas, vistas, comandos y endpoints del motor sin uso; exportación a Excel y documentos viejos | D-88 |
| p153 | d9b7335 | Mínimos de la búsqueda +16 % y 45 operaciones (no se guarda lo que no llega; lo guardado antes, borrado con respaldo); operaciones que cruzan un corte en cada fila; «código anterior» en Paper | D-89 |
| p154 | 09f0051 | Documentación al día tras la revisión de p140–p153: README y PROMPT_MAESTRO con la búsqueda actual (etapas, historial, sorteo, mínimos +16 % / 45); lista de la regresión de CERTIFICACION (101 + 60) | — |
| p155 | 44d985a | Historial de backtests con el diseño de «Resultados de búsqueda»: orden, banderas, etiquetas y su filtro, tramos, configuración de color; dos líneas por backtest; «Prioridad en Real» | D-91 |
| p156 | (este) | Bitácora al día: estado al 09-dic tras p155 y pendientes | — |

### Historial de backtests con el diseño de «Resultados de búsqueda» (p155) — 09-dic · D-91
- **Pedido del dueño:** la lista del Historial con la estructura de «Estrategias y Backtesting › Resultados de búsqueda»
  (columnas, orden, banderas y etiquetas con su filtro), sin quitar funciones; trades con promedio mensual y ganancia
  promedio al mes; boceto de dos líneas aprobado («está más organizado, procede»).
- **Hallazgo al revisar:** cada backtest ya guarda sus meses por moneda (`metrics.individual_results`, D-70) y su retorno
  total; no hizo falta guardar nada nuevo. Los guardados antes de D-70 no los tienen: tramos, alerta y detalle por moneda
  en «—» y retorno «≈» (promedio × meses) hasta volver a guardarlos (opción (a) del dueño).
- **Código:** `App\Support\BacktestBoard` (puro): meses consolidados, detalle por moneda, tramos 60/20/20 de los meses
  (24 meses: 1–14 / 15–19 / 20–24), resumen con las claves de la búsqueda, etiquetas (`SearchLabels::for`; «Robustez»
  solo si la foto de su búsqueda la tenía, p146), bandera (fecha de la búsqueda de origen; manual: la del backtest),
  orden (`SearchResultSummary::compareRows`) y filtro. `SavedBacktests`: filtros de temporalidad, etiquetas y pérdidas
  prolongadas; sin selector de orden; orden y filtro sobre todo el conjunto filtrado y después la página. Vista nueva
  (`backtesting/history.blade.php`) con los estilos y ayudas de la búsqueda (`param-search._styles`/`_helpers`).
  «Preferida en Real» se muestra como «Prioridad en Real» (misma función, D-85).
- **Pruebas:** `backtest_history_board_test.php` (nueva; código anterior 10 FALLOS; mutaciones 22/22); se ajustan
  `saved_backtests_test` (filtros y orden), `preferred_config_test` V1, `rq01_screens_static_test` H1/H3,
  `levels_laravel_test` V3 y la de integración `saved_backtests_screen_test` F6; regresión completa.

### Revisión tras los cortes de conexión y documentación al día (p154) — 06-dic
- **Revisión (solo lectura, `revisar_p140_153.sh`, 06-dic 18:30 UTC):** p140 `3fde6e5` · p141 `ff15ed5` · p142 `a0bb9f6`
  · p143 `a9381d7` · p144 `872acbe` · p145 `399c613` · p146 `b6865dc` · p147 `7088e97` · p148 `106c92b` · p149 `572e828`
  · p150 `6228f7c` · p151 `3df4bac` · p152 `2aeff73` · p153 `d9b7335`: cada commit en la historia y su `instalar.log` en
  TODO OK. HEAD = origin/main, sin archivos a medias (el corte durante p152 se retomó con el mismo instalador). Base:
  estructura idéntica a `database/schema/pgsql-schema.sql` (motivo `bajo_minimo`, sin columnas viejas de búsqueda).
  Motor activo con `/health`, Horizon activo, rutas de Laravel cargan, engine.log sin errores en 2 h.
- **p153 en el servidor:** limpieza de lo guardado bajo los mínimos: 1.343 filas borradas con registro; respaldo
  `storage/app/search_backups/busquedas-20261206-181953-fa3bea.json`.
- **Documentos:** README y PROMPT_MAESTRO describían la búsqueda v3 (enfoques, 2/3–1/3, 30 operaciones, +5 %): ahora la
  actual (etapas, historial, sorteo y refinamiento; tres tramos; 45 operaciones y +16 %, D-89; orden de p150).
  CERTIFICACION: la lista de la regresión pasa de la del 13-nov (86 + 41) a la vigente (101 Python + 60 PHP).

### Mínimos de la búsqueda, trades que cruzan un corte y «código anterior» (p153) — 06-dic · D-89
- **Pedido del dueño:** «quiero que por lo menos el filtro se suba a 16 de rentabilidad y 45 trades»; «no son filtros,
  es para que no guardes búsquedas que no cumplan con estos requisitos mínimos; no editable». No se habían quitado: eran
  fijos por dentro (+5 % en 24 meses, D-58; 30 operaciones por moneda, D-74) y la pantalla nueva ya no los decía.
- **Motor:** `MIN_TOTAL_RETURN_PCT` 5 → 16 y `MIN_TRADES` 30 → 45 (`cli/param_search.py`: una moneda con menos de 45 no
  gana; lo de menos de +16 % no se guarda); etapa 1 `STAGE_MIN_TRADES` 18 → 27 (60 % de 45). La búsqueda corre aparte:
  sin reinicio del motor.
- **Laravel:** `ParamSearchService::MIN_TOTAL_RETURN_PCT = 16`, `MIN_TRADES = 45` (`passesMinTrades`: cada moneda
  ganadora con 45+; `meetsMinimums`; `belowMinimums`); la pantalla, el modal y el aviso al terminar dicen los mínimos
  desde las mismas constantes. «Orden» en la pantalla corregido a lo de p150 (gana la prueba final → retorno →
  estrellas → consistencia → menor caída).
- **Lo guardado antes (supuesto, el dueño no contestó):** las filas bajo los mínimos se borran con `search:limpiar`
  (respaldo JSON completo antes; registro de cada fila con sus métricas, motivo nuevo `bajo_minimo`, migración
  `2026_12_06_03`); la búsqueda que queda sin nada que mostrar se borra entera. Backtests, Paper y Real no se tocan.
- **Pantallas (pendientes de auditoría, boceto aprobado 06-dic):** cada fila dice cuántas operaciones cruzan un corte
  entre tramos (N-03; no cuentan en ninguno), solo si hay alguna; en Paper, las operaciones abiertas cuya config ya tiene
  otro código de estrategia llevan «código anterior» (siguen con el código con que abrieron). Funding en pantalla:
  pospuesto (D-90).
- **Pruebas:** `search_minimums_screens_test.php` y `search_min_reason_migration_test.py` (nuevas); se ajustan las que
  fijaban +5 % / 30 (`search_min_return_test`, `staged_search_test` D1–D3 y E1b, `search_result_summary_test`,
  `search_unified_test`, `search_board_test` W11, `search_cleanup_test`, `search_cleaner_test`); regresión completa.

### Limpieza general (p152) — 06-dic · D-88
- **Pedido del dueño:** «no quiero código obsoleto» (revisión de todo el proyecto, solo lectura, 06-dic); aprobado
  «si no lo uso, quítalo»; Excel y documentos viejos: «no lo necesito, quítalo».
- **Laravel:** vistas `welcome`, `layouts/navigation` y el componente `regime-badge` (nadie las usaba);
  `CollectorConfigController::toggleActive` (sin ruta); rutas `POST /backtesting/run` (el formulario usa la AJAX),
  `/backtesting/data-range` y la redirección `/backtesting/guardados` con sus métodos; el modelo `RiskControl` (la tabla
  la usa solo el motor, kill switch); la exportación a Excel (`exportExcel`, `App\Exports\BacktestMonthlyExport`;
  el paquete `phpoffice/phpspreadsheet` queda en composer.json: quitarlo pide `composer remove`, opcional).
- **Correcciones de una sola vez ya aplicadas** (0 pendientes en el servidor, 06-dic): comandos `real:executions-backfill`,
  `real:costs-split`, `real:reclassify-exits` y sus endpoints del motor. La regla de motivo de salida y el libro de
  ejecuciones del tick siguen igual.
- **Motor:** endpoints que nadie llamaba en 30 días (registro del servicio, 06-dic): `/collector/initial-load`,
  `/collector/status`, `/collector/coverage`, `/collector/symbols`, `/paper/summary`, `/paper/trades/{estrategia}`,
  `/real/period-pnl` (módulo entero) y `/backtest/data-range`. Se reinicia el motor (corre como servicio).
- **Documentos:** fuera `docs/01–03` (julio), `RESULTADOS_CICLO_07NOV`, `VALIDACION_AUDITORIA_13NOV`, `_CICLO5`,
  `_CICLO6` y `PENDIENTES_AUDITORIA` (cerrados; su resumen y SHA están aquí). README y PROMPT_MAESTRO apuntan a la
  bitácora y a la validación vigente.
- **Pruebas:** `project_cleanup_test.php`; se ajustan las que fijaban lo quitado (`execution_ledger_test` C2/C5,
  `real_exit_reason_test` R1, `break_even_reason_test` Q7, `saved_backtests_test` W5, `quality_gate_test` X1,
  `backtest_drawdown_columns_static_test` Excel); regresión completa.

### Auditoría de cobertura (p151) — 06-dic · D-87
- **Para qué:** saber si «la mejor» de la búsqueda es de verdad la mejor o hay otras que no se probaron (dueño).
- **Qué hace** (`cli/search_audit.py`, `ops/search_audit.sh`): para UNA estrategia, moneda y temporalidad corre la
  búsqueda de la pantalla (etapas, historial, sorteo, refinamiento) y una COMPLETA del núcleo: todos los SL/TP × 4
  break-even × (sin trailing | cada trailing × cada activación) ≈ 9.300, y a las 50 mejores por «elegir» sus filtros
  de a uno y el cierre parcial. Cada configuración se evalúa una vez. Informe: la mejor de cada una con la regla de la
  pantalla (gana al elegir y en la validación, +5 %, orden gana la final → retorno) y con la de elegir (primer 60 %);
  en qué puesto queda la de la búsqueda en la completa, brecha en puntos y cuántas de las 10 mejores probó la búsqueda.
  Solo lee (velas, estrategia, historial); prioridad mínima; JSON en `/root/search_audits/`.
- **Uso:** `tmux new -s auditoria` → `bash ops/search_audit.sh "Reversión a la Media" 1000PEPEUSDT 240`
  (4h ≈ 15–20 min; 1h ≈ el doble; 15m mucho más: empezar por 4h y 1h).
- **Pruebas:** `search_audit_test.py` (núcleo, comparación pura, de punta a punta con cuadrícula chica); falla con el
  código anterior; regresión completa.

### La búsqueda abarca más (p150) — 06-dic · D-87
- **Caso del dueño:** el backtest #162 (Reversión a la Media · PEPE 4h, de una búsqueda vieja con enfoque «wr»:
  SL 3 % · TP 9 % · trailing ATR ×3 · volumen) da +61,2 %, 79 % de meses positivos, PF 2,41, caída 6,2 %, 4,8★; lo mejor
  de la búsqueda nueva #360: +33,8 %, 54 %, 3,9★. El dueño lo corrió también con los parámetros originales de la
  estrategia y sigue ganando. Mismo periodo (dic-24 a nov-26). Por tramos (sus meses): elegir ~+30, validación ~+7,
  prueba final ~+12: gana en los tres, también en el que elige la búsqueda nueva.
- **Causa:** todas sus piezas están en la cuadrícula, pero la etapa 1 elige SL/TP SIN gestión: sin trailing ganan los TP
  lejanos (las 5 mejores de #360 tienen TP 15–18 %); SL 3 / TP 9 no entra en las 5 mejores de ningún objetivo y nunca
  llega a la etapa del trailing, donde sería la mejor. La búsqueda vieja sorteaba configuraciones COMPLETAS (40–60) y la
  encontró por suerte. Espacio total ≈ 10–15 millones de configuraciones por moneda y temporalidad; se prueban ≈ 600.
- **Cambio** (`cli/staged_search.py`, `cli/param_search.py::staged_plan`): (1) etapa 1 también con trailing ATR ×3
  (270 en vez de 135; familias «…+tr» para las zonas); (2) **historial**: las configuraciones de los backtests guardados
  de esa estrategia, temporalidad y moneda (hasta 30) compiten como una más; (3) **sorteo**: 200 configuraciones
  completas al azar con las opciones de las etapas (reproducible por búsqueda); (4) **refinamiento**: 2 rondas con
  los vecinos (SL y TP un paso, trailing vecino, los cuatro break-even) de las mejores de TODO lo probado. Unas 1.000
  pruebas por moneda y temporalidad (antes ≈ 600): estimación ×1,75 (`MINUTES_PER_COIN`, `TESTS_PER_UNIT = 1000`).
  Cada fila dice de dónde salió («Del historial #162», «Sorteo», «Refinamiento»).
- **Orden de la tabla** (dueño: «como lo veas más pertinente, eso sí prioriza ganancia»): primero las que ganan también
  en la prueba final, y entre ellas retorno ↓, estrellas ↓, consistencia ↓, menor caída (`compareRows`).
- **Siguiente:** p151, auditoría de cobertura (casos reales contra una búsqueda completa de ≈ 10.000 configuraciones).
- **Pruebas:** `staged_search_test` (A1b, P1–P4, C7–C9: la configuración #162 del historial aparece tal cual, etapa 1 con
  trailing, sorteo completo), `search_coverage_test.php`; se ajustan el orden (`search_board_test` O1) y la estimación.

### Limpieza de búsquedas (p149) — 05-dic · D-86
- **Pedido del dueño:** «no quiero código obsoleto ni tablas o campos; si cambiamos a este esquema y lo viejo no sirve,
  no pasa nada». Revisado contra el servidor: 105 búsquedas, todas v5, ninguna con validación en otras monedas.
  Primera instalación abortada por la guarda: también exigía enfoque «unificada» y 100 se buscaron con enfoque
  (gain / wr / cons). El enfoque no es incompatible (solo decidió cómo se buscó): la guarda ya no lo mira.
- **Datos:** `php artisan search:limpiar [--pausadas]` (`SearchResultsCleaner::purge`): borra las búsquedas tapadas (una
  más nueva de la misma estrategia volvió a probar TODAS sus monedas y temporalidades: ninguna fila se veía), las
  fallidas o canceladas de más de un día y, con `--pausadas`, las de estrategias pausadas. Antes de borrar, respaldo
  JSON completo en `storage/app/search_backups`; cada fila queda en `param_search_deletions` (motivos nuevos «tapada»
  y «pausada»). El instalador lo corre una vez con `--pausadas`; después, cada búsqueda que termina bien limpia lo
  tapado de su estrategia (`RunParamSearchJob::purgeShadowed`). Backtests, Paper y Real no se tocan.
- **Columnas fuera** (`param_search_runs`): `pid` (nadie la leía), `validation_symbols`, `focus`, `samples`, `seed`.
  Migración `2026_12_06_01` ANTES del código (guarda: aborta si queda una búsqueda que no sea v5 o con validación en
  otras monedas; motivos nuevos) y
  `2026_12_06_02` DESPUÉS del código (quita las columnas).
- **Código fuera:** enfoques (`FOCUSES`, `FOCUS_SORT`, «foco» en el origen del backtest), compatibilidad con
  resultados v1–v4 (`robusta`/`validada`, ramas por versión), endpoints de la página vieja (resultados de una
  búsqueda, eliminar búsqueda entera), `estimateMinutes`, `ParamSearchService::delete`, `countsBySymbol`, el modo
  «survivors/all» de las monedas, estilos sin uso (enfoque, pestañas, historial, KPIs), en el motor los modos de
  consola (`--validar`, búsqueda por consola, espacios por enfoque, `sample_configs`, `evaluate` de dos tramos,
  `aggregate`, `other_symbols`), `ops/backtest_from_search.php`, y en las filas guardadas `discarded`, `oos_ok`, `m1`.
  `param_search_v3_test` (probaba los espacios por enfoque) se reemplaza por `search_engine_v5_test`.
- **Arreglos:** el aviso «Ya hay resultados» ya no sigue en silencio si la consulta falla (pregunta «Ejecutar sin
  borrar / Cancelar»; así se lanzó la #362 sin preguntar cuando la consulta tardaba > 60 s); indicador de carga en
  «Resultados de búsqueda»; al terminar sin rentables, el aviso dice por qué (las que más se acercaron);
  «Crear en historial» manda de a 5 por pedido (con más de 5 filas de una búsqueda daba error).
- **Pruebas:** `search_cleanup_test.php`, `search_engine_v5_test.py`, `search_cleanup_migration_test.py`; fallan con el
  código anterior; mutaciones 14/14; se ajustan las pruebas estáticas que fijaban el código quitado; regresión completa.

### Rapidez y panel de avance (p148) — 05-dic · D-86
- **Medido en el servidor (dueño):** la pantalla tardaba 58,7 s (1.439 filas) y el aviso «Ya hay resultados» con «Buscar
  en todas» 73,2 s; la ventana quedaba quieta sin decir nada.
- **Causa:** el cast `array` de Eloquent decodifica el JSON de resultados ENTERO en cada `$run->results`, y
  `displayRows` lo leía unas 6 veces por fila (versión, monedas, «se puede crear», mínimo de retorno), además de
  resumir cada fila 3 veces. Con 100 búsquedas de ~120 KB: miles de decodificaciones por carga.
- **Arreglo:** `displayRows` lee el JSON una vez por búsqueda y resume cada fila una vez (`rowSymbols`,
  `creatableRule`, `versionOf`); la pantalla lee el JSON una vez por búsqueda; el aviso (`previous`) mira primero solo
  temporalidades y monedas de cada búsqueda (`mayMatch`) y lee el JSON solo de las que coinciden. Mismo resultado
  (comparado fila por fila con el código anterior): 50 búsquedas × 60 filas de 11,8 s a 0,11 s en local.
- **Panel de avance** (como la página vieja): por búsqueda en curso, barra, backtests hechos de cuántos, nota de etapa,
  tiempo, faltante estimado, etapas ✓ ● ○ y Cancelar; las de la cola con su turno. Consulta liviana cada 4 s
  (`/strategies/resultados/activas`, sin filas); cuando una termina, aviso (rentables, o falló / cancelada) y la tabla
  se recarga una vez. La ventana de buscar dice «⏳ Revisando resultados anteriores…» / «⏳ Lanzando…».
- **Pruebas:** `search_speed_test.php` (modelo simulado que cuenta lecturas del JSON); fallan con el código anterior;
  mutaciones 13/13; se ajustan 5 pruebas estáticas al código nuevo; regresión completa.

### ↻ Rebuscar (p147) — 05-dic · D-86 (3 de 3)
- **Pedido del dueño:** «volver a lanzar la configuración global de la búsqueda y actualizar los estatus: borrar las que
  no y agregar nuevas»; Paper y Real no se tocan («yo decido qué poner»); que se habilite después de 1 mes.
- **Pantalla:** en la columna de la búsqueda, «↻ Rebuscar» (habilitado cuando la bandera deja el verde, 30 días;
  antes, «↻ en N d» deshabilitado); confirmación que explica qué pasa; mientras corre, «↻ rebuscando (#N)…» y la barra
  de arriba dice «↻ Rebúsqueda de #N».
- **Qué hace:** `ParamSearchService::rerun` relanza la configuración COMPLETA (estrategia, modo, monedas, temporalidades,
  enfoque, SL/TP) con el código y los parámetros actuales de la estrategia; la búsqueda nueva guarda
  `replaces_run_id` (migración `2026_12_05_03`). No dos a la vez de la misma. Al terminar BIEN, `RunParamSearchJob`
  llama a `SearchResultsCleaner::supersede`: la anterior se borra con registro (motivo «rebuscar»,
  `replaced_by_run_id` = la nueva). Lo que sigue cumpliendo queda en la nueva con sus métricas actualizadas, lo que
  no desaparece, lo nuevo aparece; aviso «N se mantienen · M ya no cumplen · K nuevas» (por temporalidad y monedas).
  Si falla o se cancela, la anterior queda igual. Backtests, Paper y Real no se tocan.
- **Pruebas:** `search_rerun_test.php` y `search_rerun_migration_test.py` (PostgreSQL de pruebas); fallan con el código
  anterior; mutaciones 15/15; regresión completa.

### Borrar resultados con trazabilidad (p146) — 05-dic · D-86 (2 de 3)
- **Borrar seleccionadas** («Resultados de búsqueda»): casilla por fila y «Seleccionar las N del filtro» (todas las
  páginas); «🗑 Borrar seleccionadas (N)» con confirmación (resultados, estrategias, monedas, cuántos tienen backtest).
  Se borra la FILA de la búsqueda; el resto de la búsqueda queda; si se queda sin nada que mostrar, se borra entera
  (`App\Services\SearchResultsCleaner`, transacción con la búsqueda bloqueada; las que están en curso no se tocan).
- **Al ejecutar** (una estrategia o «Buscar en todas»): si hay resultados en las monedas y temporalidades que la búsqueda
  va a probar (`plannedIntervals`; por moneda, las temporalidades con datos), ventana «Sí, borrar y ejecutar / No, solo
  ejecutar / Cancelar». «Sí» borra solo DESPUÉS de encolar y solo de esa estrategia (en «todas», de las encoladas).
- **Trazabilidad:** tabla `param_search_deletions` (migración `2026_12_05_02`, sin claves foráneas: sobrevive a la
  búsqueda, la estrategia y el usuario): quién, cuándo, motivo (selection / before_run / rebuscar), búsqueda, fila,
  estrategia, temporalidad, monedas, métricas y etiquetas, configuración y su backtest. Borrar una búsqueda entera
  (API) también registra. El backtest creado desde una búsqueda guarda la foto de lo que mostraba (`origin_meta.snapshot`)
  y el Historial la describe («al crearlo: retorno … · consistencia … · PF … · DD … · N op.») y marca «resultado borrado»
  sin enlace. Backtests, Paper y Real nunca se tocan.
- **Pruebas:** `search_cleaner_test.php` y `search_deletions_migration_test.py` (PostgreSQL de pruebas); fallan con el
  código anterior; mutaciones 15/15; regresión completa. Se ajustan `search_unified` U4 (cuerpo con `delete_previous`),
  `saved_backtests` W2 (4 consultas: + borrados) y `rq01_screens_static` H2 (sin enlace si el resultado se borró).

### «Resultados de búsqueda» (p145) — 05-dic · D-86 (1 de 3)
- **Pedido del dueño:** buscar estrategias, categorizarlas y al final decidir cuál usar, sin abrir búsqueda por
  búsqueda; elegir una moneda (o una estrategia) y ver todo lo que salió, con la más rentable primero. «Búsquedas de
  esta estrategia» queda obsoleta. Requerimiento completo en D-86; entrega en 3 parches (p145 pantalla, p146 borrar
  seleccionadas + aviso al ejecutar + auditoría, p147 rebúsqueda y banderas).
- **Pantalla** (`strategies/resultados`, `ParamSearchController::board`/`boardData`, `App\Services\SearchResultsBoard`):
  - filtros estrategia / moneda / temporalidad en la dirección (se conservan al volver); etiquetas y alerta de p139;
  - de cada estrategia + temporalidad + moneda cuenta la búsqueda MÁS RECIENTE que la probó; estrategias pausadas fuera;
    filas tal como las da la búsqueda (`ParamSearchService::displayRows`, movido del controlador), las de varias monedas
    enteras con detalle por moneda; sin repetidas; 50 por página;
  - columna «Búsqueda» con #, fecha, fechas de los 24 meses y de cada tramo, y bandera de antigüedad (punto y borde de la
    fila: < 1 mes, 1–3 meses naranja, > 3 meses rojo); avisos de código o parámetros cambiados;
  - búsquedas en cola o en curso arriba, con avance y «Cancelar»; «Crear en historial» por búsqueda.
- **Orden único** (`SearchResultSummary::compareRows`, también en la lista de cada búsqueda): retorno ↓, consistencia ↓,
  PF ↓, menor caída (flotante) ↑, estrellas ↓.
- **Se quitó:** la página de cada búsqueda (`param-search/show`, su dirección lleva a «Resultados» filtrada por su
  estrategia: avisos, Historial y Estrategias siguen funcionando) con «Búsquedas de esta estrategia», su paginación
  (p138) y «Destacadas» (p139). Estrategias: botón «📊 Resultados de búsqueda» y el estado de cada estrategia abre la
  pantalla filtrada. «← Volver» del backtest reconoce la pantalla.
- **Pruebas:** `search_board_test.php` (orden, armado puro, cableado) nueva; ajustadas las que leían la página vieja
  (`search_labels`, `search_floating_dd`, `search_min_return`, `search_result_summary`, `search_unified`,
  `search_period_labels`, `search_three_segments_static`, `staged_search_laravel`, `rq01_screens_static`,
  `search_history_paging`); mutaciones 13/13; regresión completa.

### Estrategia preferida por moneda para Real (p144) — 05-dic · D-85
- **Pedido del dueño:** Real admite varias suscripciones de la misma moneda; si dos quieren abrir a la vez, abría la
  primera de la lista. Que abra la que él prefiera, marcada desde el Historial de backtests; una sola por moneda.
- **Hallazgo:** el job de Real (`RealTradingAccountTickJob`) mandaba las suscripciones sin orden (en la práctica, el de
  creación) y el motor las evalúa en ese orden; la primera que abre bloquea la moneda (una posición por moneda y cuenta).
- **Cambio:** columna `paper_strategy_configs.preferred` (migración `2026_12_05_01_config_preferred`, índice único
  parcial por moneda: una sola preferida). El job ordena: preferida de su moneda primero, luego por id
  (`PREFERRED_FIRST`); el motor no cambia. Solo decide empates: si ya hay una posición abierta de otra estrategia de esa
  moneda, la preferida espera a que se cierre (dueño). Aplica a todas las cuentas de Real; Paper no cambia.
- **Pantalla:** en el Historial, fila «Preferida en Real» con ★/☆ por cada moneda operando en Paper (solo
  configuraciones activas, dueño). SweetAlert dice de quién a quién pasa la preferida, o que se quita
  (`App\Services\PreferredConfig`). Solo administración.
- **Pruebas:** `preferred_config_test.py` (migración, índice único y el ORDER BY exacto del job contra PostgreSQL de
  pruebas) y `preferred_config_test.php` (servicio con base simulada, controlador, ruta y vista): fallan con el código
  anterior; mutaciones 11/11; regresión completa.

### Pausar y encender Paper (p143) — 05-dic · D-84
- **Pedido del dueño:** pausar Paper desde su pantalla; al encender, una ventana pregunta si se borra el historial de
  Paper (operaciones cerradas y abiertas): «Sí, borrar y encender» / «No, solo encender» / «Cancelar».
- **Cómo funciona:** solo Paper (Real sigue igual; el kill switch global frena los dos y sigue existiendo, sin
  pantalla). Pausado = clave `paper_paused_at` en `python_engine_state` (sin migración). El motor la lee en cada tick
  (`RiskManager.is_paper_paused`): no abre operaciones nuevas ni reversas; las abiertas se siguen vigilando (SL, TP,
  trailing, duración, cierre por señal opuesta). Motivo en el diagnóstico: «Paper pausado».
- **Encender borrando** (`App\Services\PaperPause::resume`): en una transacción con la tabla bloqueada, respaldo JSON de
  TODAS las operaciones en `storage/app/paper_backups/paper_trades_<fecha>.json` y luego el borrado; si el respaldo
  falla no se borra nada y Paper sigue pausado. Las configuraciones no se tocan. Solo administración.
- **Pruebas:** `paper_pause_test.py` (P1–P5, motor) y `paper_pause_test.php` (S1–S5 con base simulada en memoria, sin
  PostgreSQL —D-56—; C, V, D): fallan con el código anterior; mutaciones 13/13; regresión completa.
- **BinHV45 e Ichimoku (D-77):** cargadas y probadas; descartadas por el dueño («ya son pésimas»). Lectura del 05-dic:
  Ichimoku −23 % a −60 % en 6 meses (BTC/ETH, 15m/1h); BinHV45 2–3 operaciones en 6 meses (pensada para 1–5 min en
  Freqtrade). Recomendado pausarlas con el candado de Estrategias.

### Volver sin perder filtros (p142) — 05-dic · D-83
- **Pedido del dueño:** «← Volver al Historial» de la pantalla de backtest llevaba siempre a `/backtesting/history/{estrategia}`
  y se perdían los filtros; «que vuelva a la página de donde vino». «Implementar en Paper» llevaba a «Estrategias y
  Backtesting»; que se quede en la misma página.
- **Cambio:** `App\Support\ReturnLink::resolve()` toma la dirección anterior (`url()->previous()`): si es del mismo sitio
  (http/https) y no es la propia pantalla de backtest ni la raíz, el enlace vuelve a ESA dirección (Historial con filtros
  y página, la búsqueda, Estrategias u otra), con su texto; si no, el destino de siempre. `implementPaper` termina con
  `back()` y el mensaje, como «Detener» y «Eliminar». Sin cambio de diseño; no toca el motor.
- **Pruebas:** `return_link_test.php` (R1–R7, I1): falla con el código anterior; mutaciones 9/9; regresión completa.

### Auditoría de instrumentos: backtest, búsqueda, Paper y Real (p141) — 05-dic · D-82
- **Pedido del dueño:** auditar cada campo del backtest en backtest, búsqueda, Paper y Real: que haga lo que debe y no
  infle resultados. Detalle, tabla por campo y medición: `docs/VALIDACION_AUDITORIA_INSTRUMENTOS.md`.
- **Conclusión:** no hay inflación importante; la búsqueda usa el mismo motor, velas y costos que el backtest. Medición
  en el servidor (10 estrategias, BTC/ETH, 6 meses): 15m con vela completa +0,37 pp de media solo con BE + trailing.
- **Arreglos:** D-1 (Real) trailing fijo + «solo para el resto»: se arma al llenarse el parcial, no al abrir · D-2
  (búsqueda) «Drawdown bajo» y «DD máx» con la caída flotante · S-1 (Real) trailing ATR/escalonado con la mecha de 1m
  de los últimos 3 min · S-3 velas de 1m también en 15m y 30m (backtest y búsqueda); la estimación de la búsqueda
  para 15m sube de 3 a 5 min por moneda (cada prueba ≈ 4 veces la de 1h).
- **Pruebas:** `audit_p141_test.py` y `search_floating_dd_test.php` (nuevas); fallan con el código anterior;
  mutaciones 17/17; regresión completa.
- **Instalado** 05-dic (`ff15ed5`): regresión 94 Python + 49 PHP en el servidor, motor reiniciado sin errores en
  engine.log, Paper vigilando sus 2 posiciones abiertas, Horizon reiniciado.

### Búsqueda unificada y más amplia (p140) — 04-dic · D-81
- **Pedido del dueño (punto 1 del requerimiento):** quitar «¿Qué buscas?» (ganancia / win rate / consistencia) y que
  una sola búsqueda recorra un rango mucho más amplio que cubra lo de los tres, con todas las herramientas del
  formulario de backtest actual, sin nada retirado. «No importa» el tiempo (el dueño buscará con 1–2 monedas).
- **Hallazgo:** desde p132 los tres enfoques probaban exactamente las mismas opciones; solo cambiaba el orden con que
  pasaban de etapa. Los textos de las tarjetas («objetivos amplios», «break-even temprano», «filtros de régimen») y de
  la ventana («40 combinaciones», «16 y 8 meses», tiempo) eran de la búsqueda al azar de antes (defecto de p132).
- **Revisión contra el formulario (`backtesting/run.blade.php`, 39 campos):** se incluyen todas sus herramientas; se
  dejan fuera las retiradas o sin pantalla (trailing escalonado —cerrado en F-04—, horario, fin de semana, horas/días
  bloqueados, TP2–TP4, protección por volatilidad, que vive en el JSON) y lo que no decide si gana (riesgo, comisión,
  slippage, saldo). Los parámetros propios de la estrategia quedan fuera (propuesta del asistente; se puede agregar
  como etapa aparte). Cada herramienta nueva corre igual en Paper y Real (base_strategy / auto_levels compartidos;
  `trailing_after_tp1` en los tres desde p129).
- **Etapas (`cli/staged_search.py`):** 1) SL fijo 0,5–5 % (10) × TP 1–6 veces el SL (9), SL ATR 1–3 (5) × TP 1–4 veces el
  SL (5) y × TP ATR 1,5–4 (4) = 135, por zona; 2a) BE sin / ⅓ / ½ / al ganar lo arriesgado × trailing sin / ATR 1,5·2·3 /
  fijo 1·1,5·2,5 %; 2b) activación 0 / 1 %; 2c) cierre en el TP 70/50/30 × trailing solo para el resto; 3a) filtros de a
  uno (régimen si sirve, macro, volumen, BTC, señal opuesta, duración 24/48/96 siempre o solo en ganancia); 3b) juntos
  (una duración); 3c) ajustes: ADX 20/30, ambiguo = tendencia, quitando un régimen permitido, volumen 50 / ×1,5.
  En cada etapa pasan las **5 mejores por ganancia + 5 por win rate (PF ≥ 1,2) + 5 por consistencia**, sin repetir
  (`best_union`); un filtro «mejora» si sube algún objetivo sin bajar la ganancia. ≈ 600 pruebas por moneda y
  temporalidad (antes ≈ 100): con datos sintéticos, 400–560.
- **Búsquedas nuevas = `focus 'all'`** (migración `2026_12_04_01_param_search_focus_all`, con bajada); el servidor lo
  fija siempre. Sin el filtro «PF ≥ 1,2» del enfoque win rate (lo marca la etiqueta ⚖️). Las de antes se muestran con su
  enfoque. Resultados ordenados por retorno; las etiquetas de p139 filtran.
- **Ventana:** sin «¿Qué buscas?»; «Qué se prueba» con las etapas reales; la regla real (Elegir 1–14 y Validación 15–19,
  +5 % en 24 meses, la Prueba final no descarta); estimación por moneda y temporalidad (`MINUTES_PER_COIN`, aproximada:
  corregir con las primeras búsquedas reales). Crear desde la búsqueda lleva los regímenes permitidos; las etiquetas de
  configuración muestran trailing solo para el resto, cierre solo en ganancia y ajustes de régimen.
- **Pruebas:** `staged_search_test.py` reescrita (A1–A9, B1–B8, C, D, E1–E3) y `search_unified_test.php` (nueva: U1–U7,
  M1–M4, C1–C2, T1); ajustes en `staged_search_laravel_test` (T4, V1) y `levels_laravel_test` (S2). Fallan con el código
  anterior; mutaciones 11/11. Regresión completa.

### Etiquetas, alerta de pérdidas prolongadas y filtros en la búsqueda (p139) — 04-dic · D-80
- **Pedido del dueño (requerimiento «Mejora del módulo Param Search», puntos 2–5):** etiquetas automáticas, no
  excluyentes, por configuración; alerta independiente de pérdidas prolongadas; filtros combinables; sin volver a
  correr búsquedas. El punto 1 (unificar las tres búsquedas) va en un parche aparte: toca el motor de búsqueda.
- **Decisiones del dueño:** umbrales fijos dentro del sistema (`App\Support\SearchLabels`): 💰 Ganancia alta > 30 % ·
  🎯 Win Rate ≥ 55 % · 📅 Consistencia > 70 % · 🛡️ Drawdown ≤ 10 % · ⚖️ PF ≥ 1,5 · 🧱 Robustez = gana en la prueba final
  y todos sus vecinos de zona ganan. Fuera «Muestra suficiente» (la búsqueda ya descarta por mínimo de operaciones) y
  «Equilibrada». Alerta ⚠️ = 3 o más meses SEGUIDOS en negativo (un mes en 0 la corta; en «por temporalidad», la suma
  de las monedas que quedan, como la consistencia). Filtro de etiquetas = cumple TODAS. Las estrellas se quedan.
- **Cómo:** se calculan al mostrar, con lo guardado (`summarize()` da `loss_streak`; los resultados llevan `labels` y
  `loss_alert`): valen para las búsquedas viejas y un cambio de umbral se aplica a todas. Pantalla de resultados (v3):
  barra de filtros (moneda —en «por temporalidad»; en «por moneda» ya están las pestañas—, etiquetas, alerta) con
  «Mostrando X de Y», chips bajo cada configuración (tabla y tarjetas). Historial: la columna «Enfoque» pasa a
  «Destacadas» (cuántas configuraciones tienen cada etiqueta y cuántas la alerta, contando lo mismo que la pantalla).
- **Pruebas:** `search_labels_test.php` (E0–E8 bordes de cada umbral, L1–L4 racha y alerta, S1–S3, V1–V6; falla con el
  código anterior); lógica de filtros probada en node (6 combinaciones); mutaciones 8/8. Regresión completa.

### Las búsquedas ya no se borran solas; historial paginado (p138) — 04-dic · D-79
- **Defecto (dueño):** al lanzar una búsqueda, `ParamSearchService::start()` llamaba `prune()` y quedaban solo las
  últimas 10 terminadas por estrategia: las más viejas, con todos sus resultados, se borraban sin avisar (los backtests
  creados desde ellas se conservaban). La pantalla mostraba solo esas 10.
- **Cambio manual en producción (revertido):** el dueño había subido el límite a 20 y paginado de 20 en 20 directo en el
  servidor (3 archivos sin commit). Con el borrado todavía activo la página 2 nunca se llenaba. Se guardó en
  `/root/respaldos/cambios_manuales_20261204_220207.diff` y se devolvieron los 3 archivos a p137.
- **Corrección:** sin `prune()` ni `KEEP_PER_STRATEGY`; una búsqueda solo se borra con «Eliminar» (una, no activa) o al
  borrar su estrategia. Historial completo de la estrategia, más nueva primero, de `HISTORY_PER_PAGE = 20` en 20
  (`paginate()->withQueryString()`); título con el total y «« Anterior · Página X de Y · Siguiente »» con el estilo de
  la pantalla (idea del dueño; boceto aprobado).
- **Pruebas:** `search_history_paging_test.php` (N1–N4, G1–G3, V1–V5; falla con el código anterior); mutaciones 6/6.
  Regresión completa.


### Limpieza de datos pedida por el dueño (sin código; anotada en p137) — 02-dic · D-78
- **Pedido:** borrar las búsquedas y las operaciones de Paper y Real (las abiertas, cerrando antes la Real en Bybit, y
  después también el historial de cerradas); dejar estrategias y configuraciones; todos los backtests como «Manual».
- **Antes (lectura 21:25 Bogotá):** 80 búsquedas (terminadas); 20 backtests, todos de origen «Búsqueda» y con config;
  Paper abierta #408 BTCUSDT short (Cruce de Medias, cfg #89); Real abierta #124 BTCUSDT short 0,285 (cuenta Demo 11,
  misma config); Real cerradas 36.
- **Real #124:** cerrada en Bybit Demo con el cierre del motor (`RealTrader.close_trade`, motivo `manual_close`) desde un
  script de una vez (`cerrar_124.sh`: solo cuenta Demo, claves descifradas dentro del proceso y nunca impresas):
  salida 59.285,9, neto **+96,74 USDT**. (Se había empezado un comando permanente «cerrar ya», `real:close-trade`; el
  dueño lo canceló: no se instaló.)
- **Borrado 1 (`limpieza_02dic.sh`, 02:41 UTC):** 80 búsquedas, Paper #408, Real #124 (con sus ejecuciones y avisos);
  20 backtests a `origin='manual'`, `origin_meta=NULL`. Respaldo `/root/respaldos/limpieza_20261203_024106.json`.
- **Borrado 2 (`borrar_historial_02dic.sh`, 02:43 UTC):** todas las operaciones cerradas de Paper y de Real (Real: 36),
  con sus ejecuciones y avisos; las vivas no se tocan. Respaldo `/root/respaldos/historial_20261203_024323.json`.
- **Después:** Paper 0 · Real 0 · backtests no manuales 0 · configuraciones 20 · estrategias 10 (sin cambios). Las
  búsquedas nuevas lanzadas después (10 al verificar) son ya del código de p136.
- **Efecto:** las pantallas de Paper, Trading y el panel empiezan de cero; la comparación Paper vs Real vs backtest del
  30-nov queda solo en esta bitácora y en el respaldo. El saldo de Bybit no cambia (ya incluye esas operaciones).
- **Ambos scripts:** todo en una transacción (o todo o nada), respaldo 600 que nunca pisa uno anterior, y no borran
  una operación Real que siga abierta. Probados en `tr2test` antes de usarlos.


### «Resultado» del historial = pestañas de la búsqueda (p136) — 02-dic · D-74
- **Defecto (dueño, búsqueda #230 de BNF):** el historial decía «DOGE 65 · ENA 7 · 1000PEPE 6» y las pestañas al
  abrirla 27 · 6 · 3. El historial (p130) contaba las filas con +5 % en 24 meses, pero la pantalla además muestra solo
  las que se pueden crear y junta en una las de **mismo resultado** («≡ también … (mismo resultado)»: misma
  temporalidad, retorno, operaciones, consistencia, PF y caída). En 1000PEPE cada fila tenía su gemela.
- **Corrección:** `SearchResultSummary::countsBySymbol` con el filtro `creatable` y la clave `sameResultKey` (los mismos
  campos que `dedupe()` de la pantalla; la prueba C9 avisa si uno cambia sin el otro). No cambia lo que se muestra al
  abrir una búsqueda ni lo que se crea; solo el número del historial.
- **Además (dueño: «si no cumple el filtro principal, no lo guardes»):** la búsqueda (`cli/param_search.py`,
  `keep_min_return`) ya no guarda las filas que ganan en los dos tramos pero no llegan a +5 % en 24 meses (D-58, mismo
  mínimo que la pantalla: `MIN_TOTAL_RETURN_PCT = 5.0` en los dos lados, la prueba D2 lo compara). Guarda cuántas
  quedaron fuera (`passed_both`, `below_min_return`) para el motivo «N ganan en los dos tramos, pero ninguna llega a
  +5 %». Las búsquedas anteriores no cambian (la pantalla sigue filtrándolas al mostrar).
- **Pruebas:** `search_result_summary_test.php` A4–A6, C6 y C9 y `staged_search_test.py` D1–D3 (fallan con el código
  anterior); mutaciones 10/10. Regresión completa.

### Estrategias de Freqtrade a TR2 (BinHV45, Ichimoku) y pausar estrategias (p134) — 02-dic · D-77
- **Pedido del dueño:** respaldar Freqtrade (configs y estrategias) y ver qué migrar; «la Nostalgia (NFI) no se podía
  migrar». Respaldo en `/root/respaldos/` (solo lectura del proyecto; Docker de Freqtrade intacto): completo
  `freqtrade_20261202_2251.zip` (322 MB) y liviano `freqtrade_codigo_20261202_2254.zip` (1 MB, claves borradas; bajado
  a Windows por `scp`).
- **Revisión (código + notas del dueño en Freqtrade):** NFI X6 no se puede migrar (≈70 000 líneas, 5 m con 4
  temporalidades + 5 de BTC, recompras DCA, stop −50 %; TR2 es una entrada con SL/TP). **wtc: defecto grave, mira el
  futuro** (`MinMaxScaler.fit_transform` sobre todo el historial). Ichis: stop 1 % en 1 h; GodStra/Zeus/DevilStra/Freqai
  sobreajustadas o sin pruebas; 5 m (TrendFollowing, KAMACCIRSI, Schism, FReinforced) no existe en TR2; EmaCross,
  Donchian, MeanReversion, VwapReversion ya están en TR2. **FSupertrend:** la de TR2 se queda (5 configs, +17 a +72 % en
  24 meses, stop 1,5–3 %); la de Freqtrade (+281 %) gana por un ROI que baja con el tiempo, arriesga −26,5 % por
  operación y sin SOL/SUI da +1,5 % (frágil). Idea anotada: «TP que baja con el tiempo» (no existe en TR2).
- **Migradas (código en `docs/estrategias/`, se cargan en Estrategias → Nueva Estrategia):**
  - `binhv45.py`: vela de pánico que perfora la Bollinger inferior (40, 2σ), solo largos, en 15 m. Filtro de caída en
    30 m con velas de 30 m YA cerradas (la de 15 m que cierra a la vez que una de 30 m la usa; si no, la anterior). El
    filtro bajista de 1 h (EMA 200) no cabe en las 500 velas de Paper → «Tendencia macro H4» de TR2 (opción a del dueño).
    ROI escalonado → TP + cierre parcial + duración máxima (lo elige la búsqueda). Sin cooldown/StoplossGuard.
  - `ichimoku.py`: IchimokuStrategy (20/60/120/30, nube desplazada como `technical`, sin chikou), solo largos, salida por
    señal (-1 con `exit_on_opposite`); `entry_mode` 'state' (como Freqtrade) o 'cross'. En Freqtrade perdía por sus
    salidas (stop 4 %, ROI a 0 en 2 h); las salidas las elige la búsqueda.
- **Paridad con Freqtrade (local, TA-Lib 0.8.3 + technical 1.5.3, 5 series cada una):** mismas señales vela a vela
  (BinHV45 12–18 entradas por serie, Ichimoku 472–906 entradas y todas las salidas). Encontró un defecto propio antes de
  instalar: con pandas 3 las fechas llegan en µs y el filtro de 30 m quedaba apagado; ahora se calcula en segundos.
- **Pausar estrategias (dueño: «solo se puede bloquear si no tiene alguna en Paper»):** la etiqueta de estado de la
  lista es el interruptor (⏸ / ▶, con confirmación). Con configs ACTIVAS en Paper muestra 🔒 y el servidor lo rechaza
  (`hasActivePaper`); activar siempre se puede. Pausada: fuera de «Buscar en todas» y de Backtesting (ya era así) y
  ahora tampoco se puede buscar sola (defecto: la búsqueda individual no lo revisaba). Paper/Real no cambian (cada config
  guarda su código).
- **Corrección p135 (dueño: «pedí que usara Swal»):** p134 puso la confirmación del navegador; ahora pausar/activar usa
  la misma ventana SweetAlert que «Eliminar» y el candado 🔒 explica al tocarlo por qué no se puede pausar. Solo la
  pantalla (`strategies/index.blade.php`) y su prueba; mutaciones 6/6. Instalado p134 = `30e4506`.
- **Ranking (lectura 02-dic):** VWAP Tendencia es la que gana en Paper (43 ops, 51 %, +1.843 USDT); Cruce de Medias
  6 ops 0 ganadas −547 (muestra chica: revisar al llegar a 15); **BNF: 0 configs en Paper tras 10 búsquedas → candidata a
  pausar**; Triángulo, la siguiente a vigilar.
- **Pruebas:** `binhv45_ichimoku_test.py` (nueva: señales esperadas, filtro de 30 m sin la vela abierta, referencia
  escrita como Freqtrade, prefijo = serie completa, Paper 500 velas ≥ 99 %, fechas µs/ns/UTC, solo largos, parámetros
  inválidos; mutaciones 10/10, la de fechas con pandas 3) y `strategy_pause_test.php` (nueva; mutaciones 8/8). Además,
  de punta a punta con el motor y la prueba de «mira el futuro» del guardado sobre velas sintéticas en `tr2test`
  (`tools/analysis/strategy_preview.py`, nueva: dice antes de pegar el código si el guardado la aceptará). Regresión
  93 Python + 45 PHP.
- **Real vs Paper vs Backtest (conclusión de la lectura del 30-nov, pendiente de anotar):** Paper reproduce el backtest
  (9/9 entradas); Real solo se apartó por ejecución (límite de 3 abiertas ya apagado; entrada tardía, corregida en D-76).
  Las diferencias chicas vienen de niveles calculados sobre el precio real de cada uno, detección de salidas, redondeo
  del lote y comisiones reales. Muestra chica: repetir la lectura cada 1–2 semanas.
- **Siguiente:** cargar las dos estrategias en la pantalla, búsqueda por etapas de cada una y prueba de las dos mitades;
  solo si pasan, a Paper. Luego, si sirven: MomentumBreakout 4h; «TP que baja con el tiempo».

### Sesión del 30-nov — resumen (después del ciclo 6)
| Parche | SHA | Qué cambió | Decisión |
|---|---|---|---|
| p127 | `c395cff` | Tendencias largas, opción B: herramienta `compare_exits.py` (sin TP + trailing). Resultado mixto | — |
| p128 | `0c8633d` | Opción A en el backtest: cierre parcial en el TP (`tp1_close_pct`) y `compare_partial.py` (30/50/70) | D-73 |
| p129 | `801e6a9` | Opción A en Paper y Real (orden límite «solo reducir» en Bybit); 6 configs al 50 % (las sólidas en las dos mitades) | D-73 |
| p130 | `210c337` | Búsqueda: «Resultado» por moneda con +5 %, motivo sin resultados, parámetros de la estrategia guardados, avisos de VWAP en diario | D-74 |
| p131 | `4caae3d` | «Cierre en el TP» en el backtest manual y en los creados desde la búsqueda | D-73 |
| p132 | `9a13e96` | Búsqueda por etapas (SL/TP por zonas → gestión → cierre en el TP → filtros) | D-75 |
| p133 | (este) | Real no abre señales vencidas (10 min / 25 % hacia el TP); bitácora de la sesión | D-76 |

### Paper vs Real vs Backtest y señal vencida (p133) — 30-nov · D-76
- **Lectura (30-nov, cada config desde su último ajuste, máx. 60 días):** Paper ≈ backtest con los parámetros de hoy:
  SOL #70 +3,63 / +3,63 %, ZEC #73 +0,88 / +0,87, LINK #75 −1,16 / −1,16, XRP #83 −1,11 / −1,11; entradas que coinciden
  9 de 9 (ENA #67: el backtest hace 1 más porque la config está inactiva). Totales: Paper 9 ops +2,91 %, Real 5 ops
  −2,45 %, backtest 10 ops +4,63 %. DOGE #59, ETH #68, BNB #77 y PEPE #88 se ajustaron hoy (16:25, D-73): sin operaciones
  aún. **DOGE #59 y ETH #68 están inactivas** (el 50 % no se prueba en vivo hasta activarlas).
- **Real ≠ Paper, por dos operaciones:** ZEC 23-nov 20:01: Real no abrió (máximo de 3 abiertas, entonces activo; ya
  había ENA, DOGE y ETH de la misma vela); hoy ese límite está apagado. SOL 24-nov: Paper entró 12:01 a 70,78 y salió
  por TP; Real entró a las 15:59 a 69,06 (casi 4 h tarde, con una sola abierta: no fue el límite) y salió por SL.
- **Defecto (D-76):** Real abría la señal de la última vela cerrada mientras no cerrara la siguiente, aunque llegara
  horas tarde y con el movimiento hecho. Ahora `stale_signal_reason`: más de 10 min después del cierre de la vela o el
  precio ya recorrió más del 25 % del camino al TP desde el cierre de la vela de la señal (solo hacia el TP) = no se
  abre (tampoco la reversa) y queda en el registro (`señal vencida…`, engine.log WARNING y resumen del tick). La
  diferencia normal de entrada Real − Paper es de −43 a +62 s (lectura de la mañana): 10 min no corta entradas normales.
- **Pruebas:** `signal_freshness_test.py` (nueva): reglas puras y `check_new_signals` con reloj fijo (abre a los 2 min,
  no a los 30, no con el precio pasado del 25 %, sí en contra, sin reversa vencida); mutaciones 7/7. Las 8 pruebas de
  Real con velas falsas que dependen del reloj desactivan D-76 explícitamente (se prueba aparte). Regresión completa.

### Búsqueda por etapas (p132) — 30-nov · D-75
- **Pedido del dueño:** el sorteo de 40 combinaciones al azar no lo convence; quiere empezar por un buen SL/TP y que
  pruebe todas las opciones (incluido el cierre en el TP de D-73), sin elegir por defecto.
- **Motor (`cli/staged_search.py`, puro; `param_search.run_mode`):** etapas 1 (SL/TP en cuadrícula, por zona), 2a
  (BE × trailing), 2b (cierre en el TP 70/50/30 con trailing), 3a (filtros de a uno; régimen solo si la estrategia
  limita regímenes), 3b (juntos los que mejoraron). Pasan 3 por etapa; ordenan con «elegir» según el enfoque (retorno;
  % de ganadas con PF ≥ 1,2; % de meses positivos) y con un mínimo de 18 operaciones en «elegir». Por moneda: todas las
  etapas con la moneda cargada una vez. Por temporalidad: cada etapa ordena con la suma de todas las monedas (una
  carga por moneda y etapa). Filas = toda configuración probada que pasa la validación de siempre (accept), con
  `meta` (etapa, zona «k de n vecinos ganan», filtro probado). Resultado v5 (`staged`). Consola: sin cambios.
- **Laravel:** ventana sin «SL y TP a probar» (siempre `both`); resultados con «Cierre en el TP» y etiquetas de etapa,
  zona y filtro; tope 420 min, job y Horizon 25.500 s, retry_after 25.800 s, «crear» colgado a las 9 h; estimación ×2,5.
- **Pruebas:** `staged_search_test.py` (nueva: etapas, zonas, orden, de punta a punta por moneda y por temporalidad con
  datos sintéticos) y `staged_search_laravel_test.php` (nueva): mutaciones 12/12. `search_three_segments_test` R1/R2 y
  `levels_laravel_test` S1/S2 ajustadas a la estructura nueva. Regresión completa.

### «Cierre en el TP» en el backtest manual (p131) — 30-nov · D-73
- **Formulario de backtest:** «Cierre en el TP» (100 % todo, como siempre · 70 · 50 · 30 %) y, con menos de 100, la
  casilla «Trailing solo para el resto, después del cierre». Carga lo guardado del backtest. Con 100 % el payload es el
  de siempre (mismo hash); con menos lleva `tp1_close_pct` (y `trailing_after_tp1`), que llegan a la config al guardar y
  activar: Paper y Real ya lo aplican (p129). Así guardar el backtest ya no borra el cierre parcial si se elige.
- **Desde la búsqueda:** el backtest creado lleva el % de la configuración encontrada (para la búsqueda por etapas).
- **Ojo con las 6 configs de D-73:** sus backtests guardados se hicieron al 100 %: al cargarlos el campo dice 100 %;
  para volver a guardarlos sin perder el 50 % hay que elegir 50 % (y la casilla en BNB #77, PEPE #88, BTC #89).
- **Pruebas:** `backtest_partial_tp_form_test.php` (nueva): mutaciones 6/6. Regresión completa.

### Búsqueda: «Resultado» por moneda, parámetros de la búsqueda y diario (p130) — 30-nov · D-74
- **Pedido del dueño:** la columna «Resultado» del historial no cuadraba con lo que se ve al abrir la búsqueda, y la
  quiere por moneda («2 de BTC, 3 de DOGE»); la búsqueda y el backtest creado desde ella no coincidían; en diario no
  aparece nada.
- **«Resultado» (defecto):** mostraba el conteo de la búsqueda (`survivors`) sin el filtro de +5 % de D-58, que solo
  se aplicaba al abrirla. Ahora cuenta lo que se muestra (`meetsMinReturn`), por moneda; sin nada, «Ninguna con +5 %» y
  el motivo (`SearchResultSummary`).
- **Búsqueda ≠ backtest (defecto de diseño, lectura 30-nov):** la búsqueda guardaba la huella del código pero no los
  parámetros propios de la estrategia; el backtest se creaba con los del día. En 6 de los últimos 10 backtests creados
  desde la búsqueda la estrategia se había editado después (slow_period 22.2/20.3 → 21, vwap_std_entry 1.1 → 1,
  window 90 → 80; código igual en todos). Ahora la búsqueda guarda `strategy_config` al empezar (migración
  `2026_11_30_02`), el backtest creado desde ella la usa (como el cuadro «Parámetros de la estrategia») y el historial y
  los resultados avisan si cambió (anteriores a p130: «la estrategia se editó después de esta búsqueda»).
- **Diario sin resultados (no es defecto, D-74):** en las 8 búsquedas en diario, 6 estrategias descartaron todo por
  menos de 30 operaciones en 24 meses (media 5–15); FSupertrend y Cruce de Medias, por perder en un tramo. Las VWAP
  calculan por día: en diario no dan señal (VWAP Tendencia: 200 configuraciones, 0 operaciones). Se mantiene el mínimo
  y se explica; aviso en el formulario de backtest (diario + VWAP) y en el resultado con 0 operaciones.
- **Pruebas:** `search_result_summary_test.php` (nueva): conteo, motivos, parámetros cambiados, aviso de diario y
  cableado; mutaciones 11/11. `backtest_origin_test` W4 acepta el parámetro nuevo de `run()`. Regresión completa.

### Tendencias largas: prueba de solidez y opción A en Paper y Real (p129) — 30-nov · D-73
- **Comparación de 24 meses (p128):** retorno: TP 30 % gana en 13/20, 50 % en 13, 70 % en 11; suma 683 → 777 / 726 /
  675 %. Mucho más estable que la opción B (SOL, BTC #89 y BNB #87 ya no se hunden).
- **Prueba de solidez (mitades nov-24→oct-25 y nov-25→oct-26):** solo 6 configs ganan en las dos mitades y en el total:
  DOGE #59, ETH #68, BNB #77, BTC #81, PEPE #88, BTC #89 (el 50 % es el único sólido en las 6). En las otras 14 la mejora
  de los 24 meses venía de una sola mitad (p. ej. SUI #82: pierde en la 1.ª, gana en la 2.ª). **Decisión: 50 % a las 6.**
- **Diferencia de 1 minuto Paper vs Real (lectura, 25 pares):** no es un retraso fijo: Real − Paper entre −43 y +62 s
  (media 3 s). Es una carrera de las tareas de cada minuto (velas, Paper, Real): la que llega antes de que se guarde la
  vela cerrada entra en el minuto siguiente. Real entró a mejor precio en 18 de 25 (+0,05 % de media: el deslizamiento
  que Paper se descuenta). Sugerencia, no defecto: no se toca.
- **Paper:** la misma regla del motor: al tocar el TP cierra la parte (precio con deslizamiento, comisión y funding de
  esa parte), la guarda en la operación con el SL del resto en la entrada, y el resto sigue desde el minuto siguiente;
  el cierre del resto suma la parte (salida promedio, un solo trade). Sin TP para el resto; `trailing_after_tp1`.
- **Real:** al abrir, si la config lo pide y la posición se puede partir al lote de Bybit, el TP de Bybit queda en 0 y se
  deja una orden LÍMITE «solo reducir» (GTC) por la parte al precio del TP (se ejecuta aunque el bot esté entre ciclos;
  comisión maker). Si no se puede partir o Bybit la rechaza: TP de siempre (auditoría `tp1_partial_skipped` /
  `_failed`). El monitor ve la orden ejecutada → guarda la parte y sube el SL del resto a la entrada con TP 0
  (`tp1_partial_filled`); cancelada sin ejecutar → vuelve el TP de siempre (`tp1_partial_lost`). La alineación SL/TP
  usa TP 0 para esas operaciones. Al cerrar: la orden que espera se cancela (antes de la orden del bot) y el cierre suma
  todos los tramos del closed-pnl desde la apertura (cerradas por Bybit o por el bot). Libro de ejecuciones: con orden
  parcial toma todas las órdenes del closed-pnl.
- **Base:** migración `2026_11_30_01_tp1_partial` (11 columnas NULL en `paper_trades` / `real_trades`), esquema
  regenerado. Configs: `ops/datafix/2026_11_30_d73_tp1_partial.sql` (una transacción, respaldo CSV, registro en
  `strategy_config_changes` con `source` «p129 D-73»; vuelta atrás `..._revert.sql`).
- **Pruebas:** `tp1_partial_live_test.py` (nueva, falla con el código viejo): Paper P1–P5, Real apertura O1–O4, monitor
  M1–M4, cierres C1–C2, libro L1; mutaciones 16/16. `d73_datafix_test.py` (nueva): migración, cambio de configs,
  idempotencia, registro y vuelta atrás exacta. Regresión completa.

## Ciclo 6 — informe de mejoras del 24-nov (versión `542b6f4`)

### Cierre del ciclo 6 (25-nov) — parches instalados y verificados
| Parche | SHA | Punto | Qué cambió | Decisión |
|---|---|---|---|---|
| p114 | `7d5956e` | C6-03 (P1) | El circuit breaker también vigila operaciones dudosas vivas; cierra solo con certeza, si no avisa | D-68 |
| p115 | `0cd5811` | C6-01 (P2) | La cola del libro de ejecuciones no deja atrás a las operaciones nuevas | — |
| p116 | `f9bcfe6` | C6-02 (P2) | El panel de riesgo dice «Esperando saldo base» / «Operación sin confirmar» como el motor | — |
| p117 | `c3946eb` | C6-05 (P2) | Revisión automática (solo lectura, cada 3 h) de lotes comprimidos solapados en las velas | — |
| p118 | `373c3ef` | C6-05 (P2) | Reparación con respaldo de 2 fragmentos de octubre: 339.794 velas idénticas antes y después | — |
| p119 | `c707bd4` | C6-07 (P2) | Herramienta de comparación SL/TP fijo vs automático (misma config, mismas velas) | D-45 |
| p120 | `7b7ed7c` | Dueño | Suscripciones Real siguen a Paper: sin pausadas automáticas, fuera de Paper = fuera de Real, estado por moneda | D-69 |
| p121 | `7f9c636` | C6-06 (P3) | Esquema regenerado (6 columnas de D-66) y `schema_sync_test`; regla en PROMPT_MAESTRO §6.5 | — |
| p122 | `4f53e69` | C6-04 (P3) | Fechas reales de cada tramo de la búsqueda y período hasta el último día que cuenta | — |
| p123 | `40cb550` | Dueño | Backtest: «24 meses» son 24, un solo retorno, DD guardado, sin CONSOLIDADO con 1 moneda; estrellas con una sola fórmula | D-70 |
| p124 | `97d8702` | Dueño | El inversionista no ve nombres de estrategias (dashboard y Trading) | D-71 |
| p125 | `b8f159f` | Dueño | Trading — Cuentas: el inversionista ve «Config #N · moneda · temporalidad» | D-72 |
| p126 | (este) | — | Cierre: bitácora y validación del ciclo 6 | — |

- **C6-07, resultado (25-nov):** con las 15 configs y 24 meses, el SL/TP fijo gana en retorno en 12 y en profit factor en
  11; el automático baja la caída en 9. El dueño pasó a automático solo LINK #64, PEPE #69 y SUI #79 (desde la pantalla
  del backtest); el resto sigue fijo.
- **Estrellas (D-70):** de 1,8–2,4 (fórmula vieja) a 2,4–4,6; mismas en backtest, historial, Estrategias, búsqueda, Paper y
  Real.
- **Operación:** los backtests de las configs se volvieron a correr y guardar con los 24 meses reales y el DD (dueño,
  25-nov).
- **Verificaciones en el servidor:** regresión 85 Python + 41 PHP en TODO OK en cada instalación; 120 vistas compiladas y
  revisadas con `php -l`; revisión de velas «Sin lotes comprimidos solapados»; dashboard dibujado como el inversionista
  (sin la sección de estrategias).
- **Pruebas nuevas del ciclo:** `circuit_breaker_unresolved_test`, `execution_ledger_fairness_test`,
  `ohlcv_overlap_check_test`, `ohlcv_overlap_command_test`, `ohlcv_rewrite_chunk_test`, `compare_levels_test`,
  `real_subscriptions_flow_test`, `schema_sync_test`, `search_period_labels_test`, `rating_unified_test`,
  `investor_hides_strategies_test`, `investor_accounts_labels_test` (más ajustes en `risk_limit_options_test`).

### Trading — Cuentas sin nombres de estrategias para el inversionista (p125, D-72) — 25-nov · instalado `b8f159f`
- **Dashboard (D-71):** el dueño reportó que seguía viendo «Estrategias — paper trading»; la lectura dibujó el dashboard
  como el inversionista (usuario #2): «no se ve» → era la página guardada en el navegador.
- **Fix:** `StrategyLabel::anon` («Config #74 · DOGEUSDT · H4») en lista, aviso de misma moneda, confirmaciones, mensajes
  y modal para el inversionista.
- **Prueba:** `investor_accounts_labels_test.php` (nueva; código anterior 7 FALLOS); `real_subscriptions_flow_test` D7
  sigue la etiqueta; mutaciones 4/4; regresión 85 + 41.

### El inversionista no ve nombres de estrategias (p124, D-71) — 25-nov · instalado `97d8702`
- **Pedido del dueño:** ocultar al perfil inversionista la sección de estrategias del dashboard y, en su pantalla de
  trading, el filtro y la columna de estrategia. Solo eso (el resumen de Paper del dashboard queda como está).
- **Fix:** `@unless` por rol en las dos vistas; `TradingController` ignora `?strategy=` para el inversionista.
- **Prueba:** `investor_hides_strategies_test.php` (nueva; código anterior 5 FALLOS); mutaciones 4/4; regresión 85 + 40.

### Backtest: un solo retorno y estrellas unificadas (p123, D-70) — 25-nov · instalado `40cb550`
- **Servidor:** estrellas de las 15 configs = la tabla aprobada (2,4–4,6); #74 DOGE da 3,3 (no 3,5) porque la estrella de la
  config es la de su backtest, que promedia todas sus monedas.
- **Reportado por el dueño (capturas PEPE y SOL):** totales que no cuadran, CONSOLIDADO con una moneda, estrellas.
- **Validado:** «24 meses» corría 23 (`subMonths` desde el 31-oct cae en dic-2024: «10/23 meses»); la moneda mostraba el
  retorno real (SOL 30,01 %) y el consolidado y el acumulado mensual la suma de los % por operación (27,91 %); al guardar,
  el formulario rehacía las métricas sin el DD (los 15 backtests guardados sin DD); la fórmula de estrellas estaba copiada
  en 5 lugares y con umbrales de 20 %/mes y Sharpe 4 (todas las configs entre 1,8 y 2,4).
- **Fix:** D-70 (a)–(e). Las estrellas se calculan siempre con la fórmula vigente: no hay datos que recalcular; la
  columna `star_rating` de cada config se actualiza al volver a guardar su backtest.
- **Después de instalar:** volver a correr y guardar los backtests de las configs para tener los 24 meses reales y el DD.
- **Prueba:** `rating_unified_test.php` (nueva; código anterior 12 FALLOS; reproduce la tabla aprobada); mutaciones 12/12;
  `saved_backtests_test` L5 y `vwap_metrics_fix_test` A1–A6 cambian por la decisión (la datafix D-43 es histórica);
  regresión 85 Python + 39 PHP en TODO OK.

### Ciclo 6 · C6-04: fechas reales de cada tramo de la búsqueda (p122) — 25-nov · instalado `4f53e69`
- **Servidor:** LINK #64 y PEPE #69 en automático (SL 2×ATR [0,8–5 %], TP 2× el SL, BE 1× el SL) desde el backtest; SUI #79 seguía fijo en la lectura de cierre.
- **Fix (boceto aprobado):** debajo de «Elegir / Validar / Prueba final» van sus fechas, desde los cortes guardados de cada
  búsqueda (`App\Support\SearchPeriodLabels`); el encabezado termina en el último día que cuenta (31-oct, no 1-nov).
  D-58 sin cambios.
- **C6-07 (resultado, 25-nov):** el fijo gana en retorno en 12 de 15 configs; el dueño pasa a automático solo LINK #64,
  PEPE #69 y SUI #79 desde la pantalla del backtest (D-45).
- **Prueba:** `search_period_labels_test.php` (nueva); mutaciones 7/7; regresión 85 + 38.

### Ciclo 6 · C6-06: esquema regenerado y prueba de sincronía con las migraciones (p121) — 24-nov · instalado `7f9c636`
- **Validado:** p111 (D-66) no regeneró `database/schema/pgsql-schema.sql`: faltaban 6 columnas y una restricción de
  `broker_accounts`; nada lo detectaba.
- **Fix:** `schema_sync_test.py` (migraciones ⊆ volcado) y p121 regenera el volcado en el servidor antes de la regresión.
  Regla en PROMPT_MAESTRO §6.5.
- **Prueba:** contra `pg_dump` local completo 0 faltantes; quitando 2 objetos, detectados; mutaciones 6/6.

### Suscripciones Real siguen a Paper (p120, D-69) — 24-nov · instalado `7b7ed7c`
- **Reportado por el dueño:** al implementar en Paper la config aparecía en Real «elegida pero pausada» y no cambiaba de
  estado; quitarla de Paper debía quitarla de Real; eliminar usaba el `confirm()` del navegador.
- **Validado (código + lectura 24-nov 00:29 UTC):** `ensureSubscriptions` creaba una suscripción PAUSADA en todas las
  cuentas; la cuenta 11 tiene «una posición por moneda» y 3 monedas con dos configs (DOGE #116/#121, LINK #97/#118, ENA
  #124/#129): activar una pausaba en silencio la otra (y «Agregar todas» no aplicaba la regla); la lista mostraba un solo
  estado por backtest (el de la primera moneda). Detener / eliminar en Paper dejaba la suscripción en Real. Editar ya
  actualizaba los dos (misma config, 03-nov). Hoy: 14 activas, 0 pausadas creadas solas (no hay datos que limpiar).
- **Fix:** D-69 (a)–(d). El motor ya impide dos posiciones de la misma moneda en la cuenta (`has_open_trade` + Bybit).
- **Prueba:** `real_subscriptions_flow_test.php` (nueva; código anterior 16 FALLOS); `backtest_delete_rules_test` B7–B8 y
  `strategy_delete_rules_test` E1 cambian por la decisión; mutaciones 10/10; regresión 84 Python + 37 PHP en TODO OK.

### Ciclo 6 · C6-07: herramienta de comparación SL/TP fijo vs automático (p119) — 24-nov · instalado `c707bd4`
- **Validado:** 0 usos del modo automático (72 búsquedas, 14 configs, 15 backtests: todos fijos). «Los dos y comparar» compara
  configs distintas (competencia, D-45), no la misma config con los dos modos.
- **Nuevo:** `tools/analysis/compare_levels.py` (solo lectura, baja prioridad): cada config dos veces con las mismas velas,
  solo cambia el SL/TP; métricas del informe y resumen por métrica y por moneda. Decisión del dueño: «Comparar mis 14 configs».
- **Prueba:** `compare_levels_test.py` (nueva); mutaciones 9/10 (1 equivalente); regresión 84 + 36.

### Ciclo 6 · C6-05 (parte 2): reparación con respaldo de los 2 fragmentos solapados (p118) — 24-nov · instalado `373c3ef`
- **Servidor:** 169.897 + 169.897 velas idénticas (10 s y 7 s); «Sin lotes comprimidos solapados»; aviso cerrado.
- **Nuevo:** `ops/ohlcv_rewrite_chunk.sh <fragmento>` + `database/sql/ohlcv_rewrite_chunk.sql`: respaldo csv.gz de las
  velas del fragmento y `decompress_chunk` + `compress_chunk` en una transacción que solo se confirma con las velas
  idénticas (número y md5); si no, se deshace. Reutilizable cuando la revisión de p117 vuelva a avisar.
- **Instalador:** repara `_hyper_1_123_chunk` y `_hyper_1_124_chunk` si siguen avisados; sin búsquedas, sin la compresión
  corriendo, lejos de 05:38 / 17:38 UTC; vuelve a revisar al final. Vuelta atrás del código: `p118_revertir.sh`; las velas
  no cambian (respaldo en `/root/patches/ohlcv_rewrite/`).
- **Prueba:** `ohlcv_rewrite_chunk_test.py` (nueva); mutaciones 7/8 (1 equivalente); regresión 83 + 36.

### Ciclo 6 · C6-05: revisión automática de lotes comprimidos solapados (p117) — 24-nov · instalado `c3946eb`
- **Validado:** 12 series con lotes solapados en `_hyper_1_123_chunk` y `_hyper_1_124_chunk` (8 y 15-oct; BNB, BTC, ETH,
  SOL en 1m y 5m), comprimidos después del arreglo del 28-oct; 64 `[BARS]` hoy (SOL/1, BNB/1). Se ordenan al leer.
- **Parte 1:** `ohlcv:overlap-check` (solo lectura, cada 3 h) + `database/sql/ohlcv_overlap_batches.sql`. Vuelta atrás: `p117_revertir.sh`.
- **Parte 2 (aprobada, parche aparte):** reescribir esos 2 fragmentos (`decompress_chunk` + `compress_chunk`) con respaldo.
- **Prueba:** dos nuevas (PostgreSQL de pruebas y PHP); mutaciones 10/10; regresión 82 + 36.

### Ciclo 6 · C6-02: el panel de riesgo dice lo mismo que el motor (p116) — 24-nov · instalado `f9bcfe6`
- **Validado:** sin saldo base del mes (D-51) o con una operación dudosa (D-50) el motor no abre y el panel decía «Opera normal».
- **Fix:** estados `waiting_baseline` y `unresolved` en `RiskLimits::evaluate` y el panel, en el orden del motor. Vuelta atrás: `p116_revertir.sh`.
- **Prueba:** `risk_limit_options_test.php` (+9); código anterior 6 FALLOS; mutaciones 6/6; regresión 81 + 35.

### Ciclo 6 · C6-01: la cola del libro de ejecuciones no deja atrás a las nuevas (p115) — 24-nov · instalado `0cd5811`
- **Validado:** se tomaban las 20 pendientes más antiguas y se descartaban después las que esperaban su reintento: con
  20 esperando, las nuevas no entraban (hasta ~24 h). Lectura: 0 en cola (latente).
- **Fix:** exclusión en la consulta (`NOT (id = ANY($3))`, `LIMIT 2`); limpieza de la memoria de esperas. Vuelta atrás: `p115_revertir.sh`.
- **Prueba:** `execution_ledger_fairness_test.py` (nueva); código anterior 4 FALLOS; mutaciones 6/6; regresión 81 + 35.

### Ciclo 6 · C6-03: circuit breaker también para operaciones dudosas vivas (p114, D-68) — 24-nov · instalado `7d5956e`
- **Validado:** el circuit breaker solo revisaba `open` (y elegía cuentas con `open`/`pending_close`): una `pending_open`
  vieja u `orphaned` viva quedaba fuera de la segunda red. Lectura: nunca hubo operaciones dudosas (latente).
- **Fix:** `_circuit_breaker_unresolved` + `identify_unresolved_position` (cierra solo con certeza; si no, aviso
  `unresolved_unprotected`); el job elige también cuentas con dudosas. Vuelta atrás: `p114_revertir.sh`.
- **Prueba:** `circuit_breaker_unresolved_test.py` (nueva); código anterior 15 FALLOS; mutaciones 11/11; regresión 80 + 35.

### Cierre del ciclo 5 (24-nov) — parches instalados y verificados
| Parche | SHA | Punto | Qué cambió | Decisión |
|---|---|---|---|---|
| p95 | `859f817` | C5-14..17 | Parciales canceladas, apertura sin guardar, huérfanas supervisadas, protección confirmada al adoptar | D-50 |
| p96 | `038e8d9` | C5-18 | Sin saldo inicial del mes no se abre; aviso a los 10 min | D-51 |
| p97 | `3478b66` | C5-19, C5-10 | Tamaño con el último precio y saldo; SL/TP confirmados tras 34040 | — |
| p98 | `3853d5d` | C5-20 | Riesgo por suscripción validado (CHECK en la base) | D-52 |
| p99 | `3f31b10` | C5-01 | Libro de ejecuciones: «ok» solo si todo cuadra; «no sé» = reintento | D-53 |
| p100 | `599521a` | C5-07 | Conciliación sin fallos escondidos; aviso `real_reconcile` | D-54 |
| p101 | `d4ca055` | C5-02 | «No se pudo probar» no es «aprobada» (mirar el futuro) | D-55 |
| p102 | `637821f` | C5-04, C5-09 | Ninguna prueba toca producción; matriz de permisos sin defecto | D-56 |
| p103 | `0786a92` | C5-03 | Sugerencia rechazada: filtro +5 % en 24 meses y textos de la búsqueda | D-58 |
| p104 | `fbc71cf` | C5-06 | El comparador dice qué versión compara | D-59 |
| p105 | `c9cb836` | C5-08 | Un solo criterio (neto) en los números de Real | D-60 |
| p106 | `c7f9090` | C5-11 | Un aviso por posición manual y aviso de cierre | D-61 |
| p107 | `48580b1` | C5-12 | DD del consolidado rotulado «peor moneda»; vistas revisadas con `php -l` | D-62 |
| p108 | `a0d664f` | C5-13 | Borrar estrategia sin error 500; esquema regenerado; Horizon sigue como root | D-63, D-64 |
| p109 | `be9296a` | DEMO | Script de pruebas en Bybit Demo (parte Bybit, sin base) | D-65 |
| p110 | `fb535f2` | DEMO | Script corregido (valor mínimo de la orden); Demo 28/28 | — |
| p111 | `386a243` | C5-21 | Pausa de N días al llegar a la pérdida máxima y «sin límite» | D-66 |
| p112 | (este) | — | Cierre: bitácora, PROMPT_MAESTRO V7.6 | — |

Sin arreglo (validados): C5-05 (sin exposición), C5-09 (sin defecto). Verificaciones en el servidor: `role_matrix_test`
(61 rutas·método), `strategy_delete_test` (10/10), Demo 28/28 (evidencia en `/root/patches/demo/`).

### Ciclo 5 · C5-21: límites de riesgo con pausa de N días y «sin límite» (p111, D-66) — 24-nov · instalado `386a243`
- **Hallazgo** de la prueba Demo: base del límite mensual (patrimonio total 178.118) ≠ base del tamaño (USDT 53.799). El
  dueño mantiene el patrimonio total y pide la pausa de N días (1–30, conteo de cero al reanudar, respetada al cambiar
  de mes) y «sin límite» en pérdida y trades abiertos (boceto aprobado).
- **Fix:** motor (`loss_window`, `entry_limit_reason`, `ensure_loss_pause_end` en cada ciclo), Laravel (`RiskLimits::evaluate`,
  panel, formulario, avisos, vigilante), migración `2026_11_24_01`, interruptor `RISK_LIMIT_OPTIONS_ENABLED`.
- **Prueba:** código anterior FALLA; mutaciones 19/19; regresión 79 Python + 35 PHP en TODO OK.

### Ciclo 5 · DEMO: corrección del script de Demo (p110) — 24-nov · instalado `fb535f2`
- **Primera corrida en el VPS (cuenta 11, ADAUSDT):** DEMO-02 FALLA y nada más se probó; sin posición abierta. Causa: el
  script usaba el lote mínimo (1 ADA ≈ 0,65 USDT) y Bybit exige además un valor mínimo por orden (5 USDT); la orden se
  rechazó y la simulación de «respuesta perdida» tapaba el rechazo. Defecto del script, no del bot (sus órdenes reales
  superan ese mínimo). Tampoco guardaba la evidencia al detenerse a mitad.
- **Corrección:** cantidad = la mínima que Bybit acepta (lote y `minNotionalValue`, +20 %); la respuesta solo se «pierde»
  si Bybit aceptó la orden (si no, se ve el rechazo y su motivo); evidencia siempre. Verificado contra el Bybit simulado
  con el valor mínimo: la versión anterior reproduce el fallo del VPS; la nueva, TODO OK.

### Ciclo 5 · DEMO: pruebas de aceptación en Bybit Demo, parte Bybit (p109, D-65) — 24-nov · instalado `be9296a`
- **Decisión:** sin base de pruebas en el servidor; desde el VPS solo contra Bybit Demo (ADAUSDT, cantidad mínima).
- **Script:** `tests/Forensic/demo_c5_bybit.py` (DEMO-01, 02, 03, 05, 06, 09, 10 con el código real del bot; sin base:
  `asyncpg` bloqueado). Las partes con base: `real_unresolved_test`, `risk_limits_test`, `real_recovery_test`,
  `real_reconcile_visibility_test`. Verificado aquí contra un Bybit simulado (27 comprobaciones en TODO OK).
- C5-13 verificado en el servidor: `strategy_delete_test.php` 10/10 PASS (transacción revertida).

### Ciclo 5 · C5-13: infraestructura heredada; borrar una estrategia; esquema (p108, D-63, D-64) — 24-nov · instalado `a0d664f`
- **Validado (lectura 24-nov 06:34 UTC):** Horizon y `schedule:run` como root (sin problemas; el vigilante reinicia
  servicios con `systemctl`: queda así, D-64); permisos sin problema (lo que escribe la web es de `tr2`; 9 archivos de
  root inofensivos); TimescaleDB con una política de compresión, 58 corridas, 0 fallas, 0 fragmentos parciales y
  0 `[BARS]` en `engine.log`; esquema guardado con 20 de 30 tablas (26-oct); borrar una estrategia con configs detenidas
  daba error 500 (FK RESTRICT de `paper_strategy_configs.backtest_id`); 3 suscripciones sin config que no operan (se
  dejan).
- **Fix (D-63):** `App\Support\StrategyDeletionPlan` (puro) + `StrategyConfigSync::deleteStrategy` (una transacción):
  con Paper operando o una búsqueda en curso no borra; si no, borra búsquedas, backtests, configs y lo de Paper de esas
  configs (también abiertas) y sus suscripciones (las que tienen una operación Real viva: pausadas y `retire_on_close`);
  nunca toca operaciones Real; auditoría `deleted` por config (`strategy_delete`). Esquema: `ops/schema_dump.sh`
  (solo estructura de public, con las hypertables y políticas como comentario), regenerado por el instalador.
- **Prueba:** `strategy_delete_rules_test.php` (nueva, en la regresión); código anterior 13 FALLOS; mutaciones 11/11 (una
  duodécima, «ignora el bloqueo», sobrevivía por `false < n` en PHP: se reforzó C2); `strategy_label_test` D1 busca la
  comprobación de Paper en el servicio (se movió, no cambió). Integración a mano: `strategy_delete_test.php`
  (transacción revertida). Regresión 78 Python + 34 PHP en TODO OK.

### Ciclo 5 · C5-12: rótulo «peor moneda» en el DD del consolidado (p107, D-62) — 24-nov · instalado `48580b1`
- **Validado:** el DD del CONSOLIDADO es el peor de las monedas (D-38 4A, D-41) con el mismo encabezado que las monedas.
  Excel refutado (es por moneda; la ruta no está enlazada en ninguna pantalla). Sugerencia aceptada con boceto.
- **Cambio:** solo texto en `results.blade.php`. Vuelta atrás: `p107_revertir.sh`.
- **Prueba:** `backtest_drawdown_columns_static_test` +7; vista anterior 4 FALLOS; mutaciones 8/8; regresión 78 + 33 en TODO OK.
- **Instalador:** `view:cache` puede terminar bien con un PHP compilado inválido (lo mostró la simulación); desde p107 se
  revisa además cada vista compilada con `php -l` y, si alguna falla, se vuelve atrás. Los instaladores anteriores solo
  miraban el código de salida (sus vistas cargan bien en producción).

### Ciclo 5 · C5-11: posiciones manuales, un aviso por posición y aviso de cierre (p106, D-61) — 24-nov · instalado `c7f9090`
- **Validado:** el aviso se deduplicaba por moneda + lado + precio (una manual nueva al mismo precio no avisaba; agregar
  a una abierta repetía el aviso) y no se registraba el cierre. Lectura: 0 posiciones manuales en la historia: latente.
- **Fix:** `manual_position_actions` + evento `manual_position_closed`. Vuelta atrás: `p106_revertir.sh`.
- **Prueba:** `broker_events_test` D5–D14 y D10b; código anterior 7 FALLOS; mutaciones 10/10; regresión 78 + 33 en TODO OK.

### Ciclo 5 · C5-08: un solo criterio (neto) para los números de Real (p105, D-60) — 23-nov · instalado `c9cb836`
- **Validado:** filtro con el bruto y KPI con el neto; salto a bruto si la suma neta da 0; Dashboard con el bruto.
  Lectura: 13 cerradas sin diferencias de signo: latente.
- **Fix:** `App\Support\RealPnl` en Trading y Dashboard. Vuelta atrás: `p105_revertir.sh`.
- **Prueba:** `real_pnl_criteria_test.php` (nueva); código anterior 4 FALLOS; mutaciones 9/9; regresión 78 + 33 en TODO OK.

### Ciclo 5 · C5-06: el comparador dice qué versión compara (p104, D-59) — 23-nov
- **Instalado:** `fbc71cf` (24-nov ~00:45 UTC): regresión 78 + 32 en TODO OK; sin reinicios.
- **Validado:** defecto menor de la herramienta: `--latest-only` podía presentar la versión anterior como vigente; los
  cambios de la config incluían activar / desactivar. Sin efecto en Paper, Real ni la base.
- **Fix:** versión de cada tramo y de la config de hoy, «vigente» / «NO es la vigente» y aviso si la config cambió después
  de la última operación; solo cambios de parámetros. Vuelta atrás: `p104_revertir.sh`.
- **Prueba:** `compare_tool_test` (+7); código anterior falla; mutaciones 9/9; regresión 78 + 32 en TODO OK.

### Ciclo 5 · C5-03: prueba final de la búsqueda — sugerencia rechazada por el dueño (D-58) — 23-nov
- **Validado:** la aceptación (mínimo de operaciones) y el orden usan los 24 meses, prueba final incluida; la pantalla
  decía que la prueba final «no eligió ni aceptó». Lectura: 144 de 1.287 ganadoras y la 1.ª en 24 de 62 búsquedas
  dependen de la prueba final.
- **Decisión (D-58):** el dueño mantiene los 24 meses (como el backtest) y rechaza la sugerencia; pide filtro ≥ +5 % en
  24 meses (todas las búsquedas, sin aviso), «Retorno 24 m» antes de los tramos y un texto que diga lo cierto
  (maqueta aprobada). Lección: clasificar defecto / sugerencia / refutado (PROMPT_MAESTRO §8).
- **Instalado:** `0786a92` (24-nov 00:21 UTC): regresión 78 + 32, vistas compilan, motor y Horizon reiniciados, 0 errores.
- **Implementado (p103):** `MIN_TOTAL_RETURN_PCT = 5` en `ParamSearchService` (results() salta y creatable() rechaza),
  columna «Retorno 24 m» antes de los tramos, barra y textos que dicen qué se evalúa. Prueba `search_min_return_test`
  (nueva); código anterior 9 FALLOS; mutaciones 9/9; regresión 78 + 32 en TODO OK. Vuelta atrás: `p103_revertir.sh`.

### Ciclo 5 · C5-05: cobertura de la reparación de VWAP Tendencia — sin arreglo pendiente — 23-nov
- **Validado:** la herramienta de p80 no exigía cobertura mínima, dejaba en aviso otras versiones y no tocaba los
  backtests guardados (lo que copia «Implementar en Paper»). Lectura: 0 código viejo en estrategias, 11 configs, 11
  backtests y operaciones abiertas (huella `2cf17fbe`). Sin arreglo; lección en el PROMPT_MAESTRO.

### Ciclo 5 · C5-04: ninguna prueba toca una base que no sea de pruebas (p102, D-56) — 23-nov
- **Instalado:** `637821f` (23-nov ~23:10 UTC): regresión 78 + 31 en TODO OK; las 6 pruebas con base se saltaron en el
  servidor (comprobado por el instalador). Sin reinicios.
- **Validado (más grave que el informe):** desde p92 la regresión del instalador veía la base de producción (el motor
  carga su `.env` al importarse). `vwap_metrics_fix_test` creaba y borraba en producción una estrategia, configs de
  Paper (una activa) y ~135.000 velas falsas (D43USDT) en cada instalación; otras 3 corrían en transacción revertida.
  Lectura: 0 rastros en la base y en los logs.
- **Fix:** barrera única `tests/Forensic/test_db.py` en las 14 pruebas con base + `test_db_guard_static_test` que la
  vigila; regresión local con `tr2test`. Incluye `role_matrix_test.php` (C5-09). Vuelta atrás: `p102_revertir.sh`.
- **Prueba:** con base no «…test» se saltan sin conectarse; con `tr2test` corren completas; vigilancia contra lo
  anterior 8 FALLOS; mutaciones 12/12; regresión 78 + 31 en TODO OK.

### Ciclo 5 · C5-09: matriz dinámica de permisos y aislamiento — validado sin defecto — 23-nov
- **Prueba:** `role_matrix_test.php` (nueva, integración en el servidor, transacción revertida): 61 rutas·método × 5
  perfiles + aislamiento entre inversionistas. Servidor: TODO OK (visitante 61, inactivo 61, denegadas 93, abiertas 41),
  0 usuarios de prueba antes y después. Sin fix; la prueba entra al repo con p102.

### Ciclo 5 · C5-02: «no se pudo probar» no es «aprobada» en la protección contra mirar el futuro (p101, D-55) — 23-nov
- **Instalado:** `d4ca055` (23-nov 22:25 UTC): regresión 77 + 31, motor y Horizon reiniciados, 0 errores.
- **Validado:** al guardar se aprobaba sin velas o con error de la estrategia; la revisión diaria cerraba el aviso con
  configs sin evaluar. Lectura: 18 de 18 evaluadas, velas de sobra: nunca ocurrió.
- **Fix:** al guardar, las 2 combinaciones obligatorias (sin velas o con error → no se guarda, con el motivo); revisión
  diaria con «sin evaluar» y su aviso; el aviso de «mira el futuro» no se cierra con alguna sin evaluar. Vuelta atrás:
  `p101_revertir.sh`.
- **Prueba:** `lookahead_guard_test` (B5/B6 actualizados, +6), `lookahead_audit_static_test` (+3); código anterior falla;
  mutaciones 10/10; regresión 77 + 31 en TODO OK.

### Ciclo 5 · C5-07: la conciliación de Real no esconde fallos (p100, D-54) — 23-nov
- **Instalado:** `599521a` (23-nov 21:29 UTC): regresión 77 + 31, motor y Horizon reiniciados, 0 errores; 13 cerradas,
  3 abiertas, 0 huérfanas.
- **Validado:** errores dentro de un 200 que Laravel no leía (válido); huérfanas distinguidas por el texto (válido en
  parte); cierre sin closed-pnl ya cubierto por p95 (válido en parte). Lectura: 0 errores y 0 huérfanas: latente.
- **Fix:** cuentas aisladas; errores visibles (`errors`, `pending`, `complete`); aviso `real_reconcile` con 10 min de
  fallos y aviso al normalizarse; marca fija de huérfana. Vuelta atrás: `p100_revertir.sh`.
- **Prueba:** 2 pruebas nuevas (Python y PHP), `real_recovery_test` P5 ajustado; código anterior falla; mutaciones
  16/16; regresión 77 + 31 en TODO OK.

### Ciclo 5 · C5-01: libro de ejecuciones de Bybit solo «ok» si todo cuadra (p99, D-53) — 23-nov
- **Instalado:** `3f31b10` (23-nov 20:28 UTC): regresión 76 + 30, motor y Horizon reiniciados, 0 errores; 13 cerradas
  `ok` con funding y las 3 abiertas del día ya `open_ok` con la regla nueva.
- **Validado:** los 5 puntos del informe están en el código («ok» con diferencias; no se volvían a pedir partes; 10
  páginas sin confirmar el cursor; closed-pnl de una página y error = «no hay»; comisión faltante = 0). Lectura: 13 de
  13 operaciones cuadran exactas, 26 partes con comisión, 0 errores: nunca ocurrió (fix preventivo).
- **Fix:** `ok` solo con cantidad, precio y comisiones verificados; se vuelve a pedir lo incompleto (cada 10 min); error
  o respuesta incompleta de Bybit = «no sé»; 24 h con diferencias → `mismatch` y aviso `executions_mismatch`; sin
  verificar no se separan los costos. Neto y saldo sin cambio. Vuelta atrás: `p99_revertir.sh`.
- **Prueba:** `execution_ledger_test` (+19 casos), `broker_event_messages_test`; código anterior falla; mutaciones 19/19;
  regresión 76 + 30 en TODO OK.

### Ciclo 5 · C5-20: riesgo por suscripción blindado y modo One-Way (p98, D-52) — 23-nov
- **Instalado:** `3853d5d` (23-nov ~19:20 UTC; la SSH se cortó durante la regresión pero el instalador terminó: TODO OK,
  CHECK en la base, motor y Horizon activos, 6 suscripciones activas con 1 %).
- **One-Way:** ya corregido (D-11, REAL-08): Hedge = apertura rechazada entera + aviso; 0 rechazos en la historia.
- **Riesgo propio por suscripción:** sin validación ni pantalla; 0 o negativo = deja de abrir en silencio. Lectura: 0 de
  11 suscripciones lo usan; todas las configuraciones activas con 1 %. Latente.
- **Fix (p98, D-52 «Blindarlo»):** el motor valida el riesgo (0 < r ≤ 100) antes de tocar Bybit; inválido → no abre y
  avisa `open_rejected`. CHECK en la base (migración `2026_11_23_02`). Vuelta atrás: `p98_revertir.sh` (también quita
  el CHECK).
- **Prueba:** `real_sizing_test` V1–V13, `subscription_risk_check_test` (nueva, PostgreSQL); código anterior 3 FALLOS +
  excepción; mutaciones 9/9; regresión 76 + 30 en TODO OK.

### Ciclo 5 · C5-19 y C5-10: tamaño con el último precio y SL/TP confirmados tras 34040 (p97) — 23-nov
- **Instalado:** `3478b66` (23-nov 17:46 UTC): regresión 75 + 30, motor y Horizon reiniciados, 0 errores; sin
  operaciones Real abiertas (no aplicaba esperar tick Real); 0 dudosas; cuenta 11 con saldo del mes.
- **C5-19 (válido en la forma, impacto despreciable):** medido en las 13 operaciones Real: riesgo real 0,9989–1,0013 %
  contra 1 %. Fix: con movimiento > 0,5 % se recalcula el tamaño (último precio y saldo); el historial guarda el riesgo
  previsto y el real.
- **C5-10 (válido, riesgo bajo):** 34040 ya no se da por bueno sin leer la posición: se confirman SL y TP (± un paso).
- **Prueba:** `real_tick_size_test` S2–S2e, `real_sizing_test` Z1–Z4; código anterior 7 FALLOS; mutaciones 6/6;
  regresión 75 + 30 en TODO OK.

### Ciclo 5 · C5-18: sin saldo inicial del mes no se abre (p96, D-51) — 23-nov
- **Instalado:** `038e8d9` (23-nov 16:47 UTC): regresión 75 + 30, motor y Horizon reiniciados, 0 errores; cuenta 11 con
  saldo inicial de 2026-11 (`saldo_del_mes_ok = t`), sin bloqueo; 0 operaciones dudosas.
- **Validado:** `ensure_month_baseline` no guarda el saldo si Bybit no da el patrimonio (reintenta cada tick) y,
  mientras tanto, `entry_limit_reason` dejaba abrir sin aplicar el límite mensual; también con la cuenta ausente de la
  base. Hoy la cuenta 11 tiene saldo del mes: afecta a los primeros minutos de un mes o a una cuenta nueva si Bybit falla.
- **Fix (D-51):** sin saldo inicial válido del mes vigente (límite > 0) → sin entradas; cuenta ausente → sin entradas;
  aviso del vigilante a los 10 min del día 1. Las abiertas siguen gestionándose.
- **Prueba:** `risk_limits_test` L5 actualizado (fijaba lo anterior) + L7–L9; código anterior 5 FALLOS; mutaciones 4/4;
  regresión 75 + 30 en TODO OK.

### Ciclo 5 · P0 de Real: parciales canceladas, apertura sin guardar y huérfanas (p95, C5-14..17, D-50) — 23-nov
- **Instalado:** `859f817` (23-nov 16:10 UTC). Lectura previa: cuenta 11 (demo, máx. 3, mensual 5 %, con saldo del mes);
  12 cerradas y 1 abierta; nunca hubo `failed`/`orphaned`/`pending_*` ni adopciones o descartes (fix preventivo); 3
  `protection_failed` del 19-nov (R-17) y 8 `reconcile_closed`. Tras instalar: 0 operaciones dudosas.
- **Inicio del ciclo 5.** Informe recibido el 23-nov (base p91). Validación punto por punto en
  `docs/VALIDACION_AUDITORIA_CICLO5.md` (pendientes y resueltos en listas separadas).
- **C5-14 (válido en parte):** la apertura ya miraba la posición antes que el estado de la orden; la recuperación
  (`_recover_pending_opens`) y la `orphaned` de apertura sin posición marcaban `failed` una orden `Cancelled` con
  parte ejecutada, y la conciliación trataba luego la posición viva como manual (D-18). Fix: `executed_qty`
  (cumExecQty): adoptar con el tamaño real de Bybit o liquidar; nunca `failed` con cantidad ejecutada.
- **C5-15 (válido):** apertura ejecutada sin poder guardar → `open_trade` ya no devuelve «abierta»; aviso
  `open_unconfirmed`; la fila `pending_open` bloquea entradas y se concilia en ~1 min.
- **C5-16 (válido):** `orphaned` cuenta en el máximo de operaciones; **D-50** (sin entradas con una operación dudosa);
  el tick adelanta la conciliación (`Cache::add`, una por minuto); aviso `real_unresolved` a los 15 min.
- **C5-17 (válido, P1, misma función):** la adopción informa `protected` según Bybit; historial `adopted` con tamaños.
- **Prueba:** `real_unresolved_test.py` (19 casos; reutiliza los dobles de `real_parity_test` y `real_recovery_test`).
  Código anterior: 10 FALLOS. Mutaciones 9/9. Las 10 pruebas de Real existentes, sin cambios. Regresión **75 Python +
  30 PHP** en TODO OK. El instalador incluye la lectura del estado de Real (pedida a las 09:18 y no corrida).

### Claves del SL/TP automático renombradas: choque con TrianguloRuptura (p94, D-45) — 23-nov
- **Instalado:** `45073e9` (23-nov 15:41 UTC): ninguna estrategia guardada usa los nombres nuevos; regresión 74 + 30
  en el servidor; vistas compilan; motor y Horizon reiniciados, 0 errores; 0 configs con modo automático y 0 backtests
  con las claves de p93.
- **Hallazgo (instalando p93):** la comprobación del instalador contó 1 estrategia con `sl_mode`. TrianguloRuptura
  (#10) usa su propia clave `sl_mode` («swing» | «fixed»: SL en el último swing), la misma que eligió p93 para el modo
  del SL. Lectura del código (`self.sl_mode = params.get('sl_mode', 'swing')` en su `__init__`, después de la base):
  **Paper y Real no cambiaron** (la estrategia pisa el atributo con su valor y «swing» no es un modo automático: su SL
  por señal pasa igual). **Sí se rompió:** la validación nueva rechazaba los backtests, búsquedas y guardados de
  TrianguloRuptura (`'swing'` no válido), y «TP veces el SL» con SL fijo le habría enviado `sl_mode: fixed`.
  La estrategia está en `docs/estrategias/`: se debió revisar antes de elegir los nombres.
- **Fix:** claves `sl_level_mode` y `tp_level_mode` (atributos con el mismo nombre). `sl_tp_mode` de p92 sigue valiendo.
  Ninguna config ni backtest usaba las de p93.
- **Protección:** `auto_levels_test` K1–K4 (TrianguloRuptura real del repositorio: conserva «swing», pasa la
  validación, sigue en swing con «TP veces el SL»; ninguna estrategia del repositorio usa los nombres nuevos) y el
  instalador revisa las estrategias guardadas en el servidor antes de aplicar (aborta si alguna usa esos nombres).
  Código de p93: FALLA (rechaza el JSON de TrianguloRuptura). Regresión 74 Python + 30 PHP en TODO OK.

### SL y TP automáticos por separado: formulario, búsqueda y pantallas (p93, D-45) — 23-nov
- **Instalado:** `ab269d4` (23-nov 15:20 UTC): regresión 74 + 30 en el servidor, migración (72 búsquedas → «fixed»),
  vistas compilan, motor y Horizon reiniciados, 0 errores. La comprobación final encontró el choque de p94.
- **Decisión (23-nov):** SL y TP independientes («sepáralos»: un solo modo confundía). Maquetas aprobadas: formulario
  con dos menús (Stop Loss: Fijo / Automático; Take Profit: Fijo / Veces el SL / Automático) y bloque «SL y TP a
  probar» en la búsqueda (Fijos por defecto, Automáticos, Los dos y comparar).
- **Motor:** `auto_levels` con `sl_mode` y `tp_mode`. TP «veces el SL» sobre el SL que usa la operación (automático,
  de la estrategia o el fijo: también sin ATR); TP automático = `tp_atr_mult` × ATR; BE en veces el SL solo con SL
  automático. `sl_tp_mode: 'atr'` de p92 sigue valiendo (= SL automático + TP veces el SL); ninguna config lo usaba.
- **Laravel:** `BacktestPayload::levels` agrega al payload solo lo que usan los modos elegidos (Fijo + Fijo = payload y
  hash idénticos a antes); de ahí `config_params` → Paper y Real. Formulario con los dos menús (los % de hoy pasan a
  «respaldo» en modo automático) y aviso «SL automático con TP fijo». `LevelsLabel` muestra «ATR ×2 (0.8–5%)»,
  «2 × SL», «1 × SL» en cuentas de Real, historial y resultados de backtest, y el Excel nombra los campos nuevos. Un
  backtest creado desde la búsqueda conserva sus claves (`BacktestFromSearch`).
- **Búsqueda:** migración `2026_11_23_01` (`param_search_runs.sltp`, default `fixed`). `param_search.sample_configs`
  con `sltp`: «fixed» sortea exactamente igual que antes; «auto» / «both» usan un sorteo aparte (las fijas no cambian);
  resultados con las claves automáticas y etiquetas azules.
- **Prueba:** `auto_levels_test.py` (36 casos: +SL/TP por separado, compatibilidad p92, búsqueda) y
  `levels_laravel_test.php` (nueva, 21 casos: payload, etiquetas, formulario, búsqueda, migración). Código de p92:
  FALLA. Mutaciones 11/11 (una más resultó equivalente y se quitó la condición que sobraba). Regresión **74 Python +
  30 PHP** en TODO OK.

### SL/TP automáticos por ATR, fase 1 (p92, D-45, D-49) — 20-nov
- **Instalado:** `bd75f53` (23-nov 14:34 UTC; el primer intento se detuvo en una consulta informativa del instalador
  con una columna mal escrita, `config_params` en vez de `params`, sin reiniciar ni hacer commit; el instalador
  corregido retomó). 0 estrategias y 0 configs con el modo; motor reiniciado, 0 errores.
- **Decisiones (D-45):** SL % = k × ATR(14)/cierre de la vela de la señal, topes mínimo/máximo ajustables; TP = R × SL;
  break-even en «veces el SL»; orden automático → SL de la estrategia → fijo. Lectura previa: de las 8 estrategias,
  solo TrianguloRuptura propone su SL (`signal_sl_pct`).
- **Código:** `backtesting/auto_levels.py` (un cálculo para los tres) escribe `signal_sl_pct` / `signal_tp_pct` /
  `signal_be_pct` por vela; `BaseStrategy.with_levels` lo llaman el backtest, Paper y Real después de
  `compute_signals` (el caché de señales del buscador no cambia). Backtest, Paper (`open_trade`) y Real (`open_trade`,
  recálculo con el precio y con el `avgPrice`, snapshot, adopción de la conciliación) aplican los % al precio de
  entrada; sin % de la señal, TP y BE fijos como antes. Campos en `request_rules.json` (Laravel y Python) y en
  `BacktestRequest` (solo si se envían), validados también dentro del JSON de la estrategia.
- **Vuelta atrás (D-49):** modo `fixed` por defecto; `SLTP_AUTO_ENABLED=false` en `python-engine/.env` + reinicio del
  motor lo apaga en todo el sistema; `p92_revertir.sh` deja el código como antes. Sin migraciones.
- **Hallazgo en la regresión:** `paper_parity_test` salía con código 0 aunque fallaran casos, y desde p83 (R-22) 10
  casos fallaban sin que la regresión lo viera: el fixture no tenía el minuto siguiente que R-22 exige (en producción
  el collector siempre lo escribe; el código de Paper estaba bien). Corregido el fixture y el código de salida de 4
  pruebas (`paper_parity`, `real_parity`, `strategy_parity`, `engine_rules`); `auto_levels_test` E1 vigila que toda
  prueba de la lista salga ≠ 0 si falla. El doble de `open_trade` de `real_opposite_test` pasa a la firma real.
- **Prueba:** `auto_levels_test.py` (nueva, 25 casos: cálculo, topes, orden, sin ATR, interruptor, sin mirar el
  futuro, backtest fijo idéntico, niveles iguales en backtest / Paper / Real, snapshot y adopción, validación).
  Código anterior: FALLA. Mutaciones 12/12. Regresión **74 Python + 29 PHP** en TODO OK.

### Documentación alineada y estados de Real (p91) — 20-nov
- **Instalado:** `6073506` (20-nov). Verificación de p90: 12/12 con funding, comisiones 389,78, funding 1,7575,
  descuadre 0,0000.
- La lista «Documentación desalineada» de la validación estaba vieja en 3 de 4 puntos (verificado: el prompt ya era
  V7.4, la tabla de migraciones del README ya estaba en orden y el `.env.example` ya dice «NO poner 600»).
- `PROMPT_MAESTRO` → **V7.5**: cambios p81–p90, fuentes únicas nuevas, 8 lecciones nuevas y pendientes al día (se
  quitó el p84 que había quedado en la sección de V7.2).
- **MEJ-010:** diagrama de estados de `real_trades.status` y reglas de cada transición en `docs/02_TECHNICAL.md` §12,
  leídos del código (`open_trade`, monitor, cierre reclamado, conciliación 0/1/2a/2b).
- **D-48:** el dueño descarta el respaldo de la base fuera del VPS.
- Solo documentación: sin pruebas nuevas ni reinicios.

### Comisión y funding de Real por separado (p90, R-24) — 20-nov
- **Instalado:** `e81d01c` (20-nov 19:44 UTC): regresión 73 + 29 en el servidor, motor reiniciado, 0 errores. Vista
  previa: 12/12 con el neto confirmado por Bybit; funding de las 6 que cruzaron liquidaciones igual a lo medido
  (redondeo ≤ 0,0001), las otras 6 en 0; funding neto 1,7575 USDT pagados. `--apply` corrido por el dueño el 20-nov;
  el instalador de p91 lo verifica (operaciones con funding y descuadre bruto − comisión − funding − neto).
- **Hallazgo** (con el libro de p89): en 6 de 12 operaciones la comisión de Bybit (suma de las partes) no era la
  registrada (diferencias de −2,72 a +1,30 USDT). La registrada era bruto − neto de Bybit, y el closed-pnl de Bybit
  también descuenta el **funding**. Demostrado con datos públicos de Bybit (tasa y mark de cada liquidación, cantidad
  de la operación): las 6 cuadran al centavo; las otras 6 no cruzaron ninguna liquidación (diferencia 0,0000). ENA
  liquida cada **4 h** (las demás cada 8 h). Funding: pagado 5,00, cobrado 3,24, neto 1,76 USDT pagados (comisiones reales 389,78; registradas 391,53).
- **Corrección de lo dicho en la conversación:** Paper y el backtest **sí** descuentan funding desde el 27-oct
  (`paper_trades.funding`); solo Real lo mezclaba con la comisión.
- **Fix (D-47):** migración `2026_11_20_03` (`real_trades.funding`, positivo = pagado). El libro, al tener las dos
  patas, confirma el neto con el closed-pnl de Bybit de las órdenes de cierre y guarda `commission` = comisiones
  de las partes y `funding` = bruto − neto − comisiones; si el neto registrado no es el de Bybit (estimado) no separa
  y deja el motivo (`costs_split`) en el historial. Neto, PnL y saldo no cambian. Históricas:
  `php artisan real:costs-split` (vista previa) / `--apply`. Pantallas sin cambio.
- **Prueba:** `execution_ledger_test.py` +A10–A13, C4–C5, B11–B15 (vista previa, reparto, sin repetir, neto
  estimado, lectura vieja). Código anterior: FALLA. Mutaciones 7/7 (signo, sin control del neto, sin guarda
  `funding IS NULL`, closed-pnl sin filtrar por orden, comisión = bruto − neto, sin historial). Regresión 73 Python +
  29 PHP en TODO OK. Además, la parte B de la prueba solo corre en una base cuyo nombre termina en «test» (aplica
  DOWN/UP de las migraciones).

### Libro de ejecuciones de Bybit (p89, MEJ-004) y R-23 — 20-nov
- **Instalado:** `9b769b2` (20-nov 17:33 UTC): regresión 73 + 29 en el servidor, motor reiniciado, 0 errores. Vista
  previa y `--apply` del historial: **12/12 coinciden** con Bybit (una parte por pata, cantidad y precio iguales a lo
  registrado; R-10 sin casos), 10 órdenes de cierre completadas (las 2 restantes ya las tenía: cierres del bot),
  0 sin orden de cierre; 24 partes guardadas (comisiones 195,92 apertura + 193,85 cierre).
- **Lectura previa** (`lectura_mej004`, 20-nov): 12 operaciones Real, todas cerradas (09-nov → 19-nov), cuenta 11 demo;
  12/12 con número de orden de apertura, **solo 2/12 con el de cierre** (R-23: los cierres hechos por Bybit no lo
  guardaban); ninguna cerró en varios tramos (`original_size` = `size`).
- **Libro:** tabla `real_trade_executions` (cada parte de Bybit: precio, cantidad, comisión, maker/taker, hora) y
  `real_trades.executions_status`. `trading/execution_ledger.py`: pide a `/v5/execution/list` las partes de la orden
  de apertura y de las de cierre (la guardada o las de cada tramo del closed-pnl), con ventana ± 1 h; controla
  cantidad = tamaño (R-10, sin tocar la apertura: D-16) y precio promedio = entrada/salida; deja
  `executions_recorded` (o `executions_missing` si 24 h después del cierre Bybit no las dio) en el historial y
  completa `close_order_id` si falta (R-23). Solo lectura de Bybit; nunca frena el tick (try/except).
- **Cuándo:** el tick Real registra hasta 2 operaciones pendientes por cuenta y ciclo (las nuevas al abrir y al
  cerrar). Las anteriores a p89 quedan `historical` y las registra `php artisan real:executions-backfill`
  (vista previa) / `--apply`.
- **Prueba:** `execution_ledger_test.py` (nueva): lectura de partes, resumen, controles, y en PostgreSQL con Bybit
  simulado los dos tipos de cierre, llenado parcial, sin respuesta, `missing`, sin duplicados, vista previa,
  selección del tick y migración. Con el código anterior: FALLA. Mutaciones 6/6. Regresión 73 Python + 29 PHP en TODO OK.

### Limpieza de código sin usar (p88) — 20-nov
- La lista de «código muerto» de la validación del 13-nov estaba desactualizada: p72 ya había quitado el registro de
  usuarios, `CORSMiddleware` y el `datetime` repetido (corregida la lista).
- **Medido de nuevo** (pyflakes y revisión de `use` en PHP): motor — `asyncpg` en `api/v1/collector.py`,
  `real_trading.py` y `regime.py`; `HTTPException` en `main.py`; `os` en `regime_detector.py`; `numpy` en
  `regime_indicators.py`; `sys` y `Path` en `cli/download_binance_vision.py` (más una variable sin usar y f-strings
  sin variables en dos herramientas). Laravel — `Auth` en `ProfileController`, `Request` en `DashboardController`, y
  `PaperTradingController` usaba el nombre completo de `PaperStrategyConfig` aunque lo importaba.
- Comentario de Real que decía «SL/TP provisional (5%/10%)»: es historia (así era en junio); ahora dice «entonces
  5%/10%; hoy 2%/4%, D-13».
- **Pruebas nuevas** para que no vuelvan: `unused_imports_test.py` (AST sobre todo `python-engine/`) y
  `unused_uses_static_test.php` (app/ y routes/). Con el código anterior: FALLAN. Regresión 72 Python + 29 PHP en
  TODO OK. Sin cambio de comportamiento.
- Instalación de p88 el 20-nov 16:32 UTC (`30800eb`): 18 archivos; motor reiniciado, /health y tick de Paper 200, 0
  errores en `engine.log`.

### Permisos por rol (p87, R-02, D-46) — 20-nov
- **Decisión del dueño (20-nov):** Dashboard todos (con sus bloques por permiso); Paper admin y consultor (solo mirar);
  Real admin e inversionista; backtesting, búsquedas, estrategias, collector y usuarios solo admin.
- **Antes:** Paper = admin + inversionista; backtesting = admin + consultor (el consultor podía implementar, detener,
  borrar y editar backtests, y su guardado sincronizaba Paper → Real: R-02); el menú mostraba «Estrategias» al
  consultor aunque la ruta era solo admin (403).
- **Cambio:** `User::canViewPaperTrading` = admin, consultor; `canViewAnalysisTools` = solo admin. Rutas, Gates, menú y
  dashboard ya usaban esos métodos (sin cambio de vistas). Se quita el límite de 8 meses de Paper del inversionista
  (ya no ve Paper).
- **Prueba:** `role_access_static_test.php` (nueva): matriz completa, rutas protegidas, Paper solo GET, Gates, controlador,
  menú y dashboard. Con el código anterior: 2 FALLOS. Regresión 71 Python + 28 PHP en TODO OK.
- Instalación de p87 el 20-nov (`a1e9ed6`): 1 admin (todo) y 1 inversionista (Dashboard y Real); 0 consultores.

### Huella del código en cada operación (p86, MEJ-002) — 20-nov
- p85 instalado el 20-nov 15:18 UTC (`44736a6`): rechazo al guardar comprobado en el servidor (código viejo de VWAP →
  400 «mira el futuro»: 5 señales y vwap_std_dev en 95 de 100 velas) y revisión diaria de punta a punta: 18 revisadas,
  ninguna mira el futuro.
- **MEJ-002:** columna generada `strategy_code_md5` = md5(`config_snapshot->>'strategy_code'`) en `paper_trades` y
  `real_trades` (migración `2026_11_20_01_trade_code_md5`, con bajada). La calcula PostgreSQL (también para las
  históricas) y no la escribe nadie: sin cambio en el motor. El comparador muestra el código de cada tramo
  («código 979d8dec» = VWAP Tendencia viejo). `lock_timeout` 10 s para no frenar los ticks.
- **Prueba:** `code_md5_test.py` (nueva): migración, INSERT del motor sin la columna, misma huella en Python y en la base
  (con acentos), recálculo, NULL, no escribible, idempotente y reversible (transacción revertida). Mutaciones 3/3.
  Regresión 71 Python + 27 PHP en TODO OK.
- **D-45 (20-nov):** SL/TP automáticos opcionales (p. ej. por ATR) quedan como requisito a futuro, después de lo pendiente.
- Instalación de p86 el 20-nov (`ebe2e75`): migración aplicada, 0 huellas distintas. Versiones: Paper 979d8dec (VWAP
  Tendencia viejo, ya no está en Estrategias) 37 operaciones 28-oct → 19-nov; dcaf7991 (Tendencia EMA/Donchian) 1; Real
  979d8dec 12 operaciones 09-nov → 19-nov. Todas las de VWAP Tendencia se abrieron con el código viejo (en vivo opera
  igual que el corregido: p80); las primeras con el corregido aparecerán con otra huella.

### Protección contra estrategias que miran el futuro (p84, D-44) — 20-nov
- **Prueba** (`backtesting/lookahead.py`, la de `lectura_lookahead`): misma vela inicial; cada una de las últimas N velas
  calculada con todas las velas y solo con las velas hasta ella; se comparan señal y cada columna numérica (filtros H4
  de la plataforma apagados). La CPU va en un hilo y de a una con los backtests (`BACKTEST_SLOT`, R-06).
- **Al guardar:** `/v1/strategies/validate` (smoke test, el que llama `StrategyController` con 120 s) corre la prueba en
  BTCUSDT H1 y H4 (100 velas) **antes** de los backtests; si mira el futuro → 400 con el motivo (la pantalla lo muestra
  en «Falló el Smoke Test: …»: sin cambio de vista). Sin velas o si la estrategia falla, decide el smoke test.
- **A diario:** `/v1/strategies/lookahead-audit` (configs activas con su código congelado + estrategias sin config activa
  con ese código, 150 velas) y el comando `strategies:lookahead-audit` (04:15 Bogotá): incidente en «Validación» (categoría
  existente) al aparecer una y aviso de recuperado al resolverse; si el motor no responde, solo se registra.
- **A mano:** `tools/analysis/lookahead_probe.py [--control …]` (usa el mismo módulo).
- **Pruebas:** `lookahead_guard_test.py` (nueva: viejo VWAP, shift(-1), corregido; rechazo al guardar sin correr el backtest;
  sin datos / estrategia rota → decide el smoke test; 2 combinaciones; revisión diaria) y
  `lookahead_audit_static_test.php` (nueva). Con el código anterior: FALLA. Mutaciones 6/6. Regresión 70 Python +
  27 PHP en TODO OK.
- Instalación de p84 el 20-nov 14:31 UTC (`b9cf73d`): regresión y reinicio bien, pero la revisión de punta a punta
  dio **HTTP 500**. Causa (error mío): en `api/v1/backtest.py` el `get_pool()` local ya es el pool de backtests y no
  recibe parámetros; lo llamé con `'backtest'` → `TypeError`. Afectaba también al **guardado de estrategias** (el smoke
  test respondía 500). La prueba no lo vio porque su base simulada aceptaba ese parámetro. Además el instalador lo dejó
  como aviso en vez de detenerse.
- **p85 (corrección):** `get_pool()` sin parámetro en los dos puntos; la prueba usa una base simulada con la MISMA firma
  que la real y lo comprueba (B0): con el código de p84 falla. Verificado contra PostgreSQL local: revisión diaria y
  rechazo al guardar (400 «mira el futuro»). El instalador ahora comprueba en el servidor el rechazo al guardar
  (código viejo de VWAP → 400) y que la revisión diaria responda; si no, vuelve al código anterior.

### Paridad corrida 5 (`lectura_paridad5`, solo lectura, código corregido) y R-22 confirmado — 19-nov
- **Con el código corregido** (8 configs, 05-nov → ayer): las «solo backtest» de R-21 desaparecen. **ETH 9-nov queda
  explicado** (era R-21: ahora se empareja con Paper, SL a +1 min). Quedan:
  - 3 «solo Paper» (DOGE 12-nov, ENA 11-nov, ETH 17-nov): señal solo con la vela incompleta = **D-39** (corregido en p76).
  - 1 «solo backtest» (SOL 10-nov 12:00): Paper seguía con #357 abierta porque cerró su TP 118 min tarde (R-22).
  - Horas de salida: Paper sale después que el backtest al mismo nivel en casi todas; antes (−4 a −19 min) solo por
    la diferencia de precio de entrada (Paper entra al precio vivo: §5.10).
- **R-22 (P2, confirmado):** de 16 cierres de Paper por SL/TP fijos desde el 05-nov, **7 salieron tarde** respecto del
  primer minuto de 1 m que toca el nivel en los datos guardados: 3 a +1 min, 3 a +2 min y 1 a +27 min (ZEC #351); más
  el TP de SOL #357 (+118 min) que hizo perder la operación del 10-nov 12:00. **Causa:** el monitor de Paper toma como
  cerrado el minuto en cuanto pasa su hora (`time <= now − 1 min`), pero el collector guarda el minuto en formación y lo
  completa en la pasada siguiente (lo mismo que D-39 con la vela operada). Paper evalúa ese minuto con datos parciales
  y su punto de control lo deja atrás: el toque de los segundos que faltaban no se ve nunca. Real no se afecta (SL/TP
  en Bybit; el trailing nativo usa el máximo acumulado de 1 m, que se relee cada minuto).
- **Arreglo (p83, «procede» del dueño 19-nov):** `paper_trader.final_minutes`: el monitor lee los minutos hasta ahora y
  evalúa solo los que ya tienen el siguiente en la base (el último se deja para el próximo ciclo; si la serie lleva 26 h
  detenida, el último ya es final: N-02 sin cambios). Espera máxima: 1 minuto más. La hora de salida sigue siendo la
  del minuto del toque.
- **Prueba:** `minute_final_test.py` (nueva): el caso del servidor (minuto del toque llega incompleto → antes quedaba
  abierta; ahora cierra con la hora del toque), el «+1 min», collector atrasado y caso normal. Con el código anterior:
  7 FALLOS. Mutaciones 5/5. `paper_no_minute_source_test`, `minute_tail_test` y `minute_gap_test`: sus datos de prueba
  ahora incluyen el minuto en formación, como lo guarda el collector (T4: el punto de control con el collector atrasado
  queda un minuto antes, 10:36, porque el 10:37 todavía no es final). Regresión 69 Python + 26 PHP en TODO OK.
- Instalación de p83 el 19-nov 22:26 UTC: 10 archivos; regresión 69 Python + 26 PHP en TODO OK; motor reiniciado,
  /health y tick de Paper 200, 0 errores en `engine.log`; 4 posiciones de Paper vigiladas (punto de control 2,6 min
  atrás: el minuto final más el ciclo); tick Real gestionado. `main` = `3a289e1`.

### ¿Alguna otra estrategia mira el futuro? y paridad corrida 4 (`lectura_lookahead`, solo lectura) — 19-nov
- **Prueba** (`tools/analysis/lookahead_probe.py`): misma vela inicial; resultado con todas las velas contra resultado
  con las velas solo hasta cada una de las últimas 150; se comparan señal y cada columna de la estrategia. **Control**:
  el código viejo de VWAP Tendencia se detecta (4 señales y `vwap_std_dev`/bandas en 125 de 150 velas).
- **Resultado:** 19 unidades (11 configs activas y las 7 estrategias sin config activa): **ninguna mira el futuro**.
  R-21 era el único caso.
- **Paridad corrida 4** (herramienta de p81, 05-nov → ayer, 8 configs): sigue con «solo backtest» porque los trades de
  Paper se abrieron antes de p80 y su snapshot trae el código viejo: el comparador repite el backtest con ese código
  (que mira el futuro). Corrida 5: con el código corregido (en vivo da lo mismo, p80) y la causa de cada diferencia.
- **Hallazgo nuevo a confirmar (R-22):** en las cerradas emparejadas, Paper sale casi siempre **1 minuto después** que el
  backtest al mismo nivel (14:41 vs 14:40, 14:25 vs 14:24…). Hipótesis: el monitor de Paper toma como cerrado el minuto
  de 1 m en cuanto pasa su hora, aunque el collector todavía no haya guardado su versión final (lo mismo que D-39 con la
  vela operada): ese minuto se evalúa incompleto y el punto de control lo deja atrás. Si el toque solo estaba en los
  últimos segundos del minuto y el precio no vuelve, Paper no cerraría. Corrida 5 lo mide sobre todos los cierres.

### Números de VWAP Tendencia recalculados con el código corregido (p82, D-43) — 19-nov
- **Decisión del dueño (19-nov):** corregir métricas y estrellas guardadas (alcance: los 24 backtests de la estrategia y
  sus 13 configs de Paper); apagar alguna config queda para después de ver los números en pantalla.
- **Por qué tanta diferencia:** la regla de entrada exige que el cierre cruce el VWAP **y** quede dentro de la banda
  (VWAP ± 1,5 desviaciones del día). Con la desviación de TODO el día, la banda ya «sabía» cuánto se iba a mover el
  precio en las horas siguientes: en los días que después se movían mucho (días de tendencia, los que ganan en una
  estrategia de tendencia) la banda era ancha y dejaba entrar. En vivo, al cierre de la vela, la desviación solo tiene
  las velas del día hasta ese momento (en H4, 1 a 6): en la primera vela del día no existe (una sola vela) y en las
  siguientes es más chica, así que muchas de esas entradas no pasan. Por eso se van ~40 % de las operaciones y
  justo las ganadoras (6 de 8 en la paridad del 19-nov).
- **Buscador de configuraciones:** ya alineado desde p80 (lee el código de la tabla `strategies`). Las búsquedas
  guardadas de VWAP Tendencia hechas antes se marcan «código desactualizado» y no permiten crear backtests
  (`ParamSearchRun::isOutdated`); hay que repetirlas para elegir parámetros con el código corregido.
- **Arreglo:** `ops/datafix/2026_11_19_d43_vwap_metrics.py`. Repite cada backtest guardado con su código viejo y con el
  corregido (mismos datos, parámetros y funding guardado); exige que el viejo dé exacto lo guardado (si uno no se
  reproduce, no aplica nada). En una transacción: métricas corregidas en `backtests.metrics` (anteriores en
  `r21_previous`) y el código corregido en `config_params` y `strategy_snapshot` (implementar un backtest viejo ya no
  devuelve el código viejo a Paper); en las configs, columnas de métricas, estrellas y trades/mes con la cuenta de
  `StrategyConfigSync` (sin tocar params, estado ni `strategy_config_changes`, que es el historial de parámetros y lo
  usa el comparador para cortar tramos). Respaldo JSON en `/root/patches/p82/`.
- **Prueba:** `vwap_metrics_fix_test.py` (nueva): columnas y estrellas iguales al PHP real (`metricAttributes`,
  `tradesPerMonth`, `RatingHelper`), consolidado, reproducción, y de punta a punta en PostgreSQL 16 local (no aplica si
  uno no se reproduce, solo lectura sin `--apply`, aplica, params/estado intactos, respaldo, «YA APLICADO», sin p80 →
  código 2). Mutaciones 8/8. Regresión 68 Python + 26 PHP en TODO OK.
- Instalación de p82 el 19-nov: 7 archivos; regresión 68 Python + 26 PHP en TODO OK; **24 de 24 backtests reproducen
  exacto lo guardado** con el código viejo; aplicado: 24 backtests y 13 configs (params y estado sin cambio). Activas,
  estrellas: DOGE 3,2→1,8 · BTC 2,8→2,4 · LINK 2,6→1,8 · NEAR 2,2→1,4 (−2,65 %) · ENA 2,2→1,8 · ETH 2,6→2,4 · 1000PEPE
  3,0→2,0 · SOL 3,0→2,0 · XRP 3,2→2,2 · SUI 3,4→2,0 · ZEC 2,2→2,2. `main` = `d5ef724`.

### Comparador Paper vs backtest: hasta el último día completo y un tramo por snapshot (p81, MEJ-003) — 19-nov
- **Problema** (corrida 1 de la paridad, 19-nov): `compare_paper_vs_backtest.py` pedía el backtest hasta HOY; con el día
  en curso el 1 m del rango queda incompleto y el backtest evalúa todo el rango con vela grande y SL primero. Además,
  si la config cambió de parámetros, usaba el snapshot del primer trade para todo el rango y solo avisaba.
- **Arreglo:** el rango termina en **ayer UTC** (último día completo); un `--end` de hoy o posterior se recorta con aviso,
  también en la lectura de Paper. **Un tramo por snapshot** (`snapshot_segments`): trades consecutivos con los mismos
  parámetros congelados; cada tramo corre su propio backtest con sus parámetros hasta el fin del rango (la operación
  sigue con sus parámetros, como en Paper) y compara solo las entradas de su ventana. Límite entre tramos: el cambio
  de la config registrado en `strategy_config_changes` entre el último trade de uno y el primero del siguiente (el más
  reciente); sin registro, la entrada del primer trade del tramo nuevo. Unos parámetros que vuelven forman un tramo
  nuevo. `--latest-only` compara solo el tramo vigente. El JSON trae el total, las filas con su `snapshot` y los
  tramos. Solo herramienta de análisis: no cambia el motor, Paper ni Real (sin reinicio).
- **Prueba:** `compare_tool_test.py` ampliada (fin en ayer, recorte con aviso, tramos con cambio registrado / sin
  registro / A→B→A, trade sin snapshot, un backtest por tramo con sus ventanas, JSON, `--latest-only`, sin trades
  hasta ayer → código 2). Con el código anterior: FALLA. Mutaciones 9/9. Regresión 67 Python + 26 PHP en TODO OK.
- **Lectura `lectura_vwap_rebacktest`** (solo lectura, 19-nov): repite los backtests guardados de VWAP Tendencia con
  su código viejo y con el corregido (mismos datos y parámetros; sesión de base en solo lectura; funding sin
  descarga) y compara métricas y estrellas por backtest y por config de Paper. **Resultado (24 backtests, 13 configs):**
  el código viejo reproduce **exacto** las métricas guardadas en los 24 (la repetición es fiel). Con el corregido, cerca
  del 40 % de las operaciones de cada backtest desaparecen (no existían en vivo). Configs activas (retorno guardado →
  corregido · estrellas): DOGE #59 56,9 → 12,3 % · 3,2 → 1,8; BTC #61 25,4 → 14,2 · 2,8 → 2,4; LINK #64 42,3 → 3,6 ·
  2,6 → 1,8; NEAR #65 32,6 → −2,7 · 2,2 → 1,4; ENA #67 44,9 → 16,9 · 2,2 → 1,8; ETH #68 47,1 → 25,0 · 2,6 → 2,4;
  1000PEPE #69 34,2 → 7,4 · 3,0 → 2,0; SOL #70 80,4 → 27,9 · 3,0 → 2,0; XRP #71 42,8 → 11,5 · 3,2 → 2,2; SUI #72
  50,2 → 9,6 · 3,4 → 2,0; ZEC #73 39,8 → 35,2 · 2,2 → 2,2. Inactivas: ETH #62 40,8 → 12,9; HYPE #63 16,4 → −1,2.
  Paper y Real no cambian de comportamiento (siempre operaron las señales reales); lo inflado eran las métricas y
  estrellas mostradas. Qué hacer con ellas: decisión del dueño (pendiente).
- Instalación de p81 el 19-nov: 6 archivos; regresión 67 Python + 26 PHP en TODO OK; sin reinicios. `main` = `ba04199`.

### Paridad Paper vs backtest con datos reales (MEJ-003) y VWAP Tendencia sin mirar el futuro (p80, R-21, D-42) — 19-nov
- **Corrida 1** (`lectura_paridad`, 10 configs): inválida. La herramienta pide el backtest hasta HOY; la vela principal
  en formación deja el rango de 1 m «incompleto» y el backtest usa vela grande y SL primero en TODO el rango (horas de
  salida en la apertura de la vela, operaciones extra por cierres pesimistas). Los backtests del formulario no se
  afectan (terminan en el último mes completo). Pendiente: que la herramienta corte en la última vela cerrada y
  separe por snapshot de parámetros (se hizo a mano en la corrida 2).
- **Corrida 2** (hasta ayer, solo el último snapshot de cada config): 14 operaciones emparejadas, 14 con el mismo motivo;
  hora de salida igual o a 1–6 min (Paper revisa por minuto); 4 solo en Paper y 10 solo en el backtest.
- **Corrida 3** (causas): solo Paper DOGE 12-nov, ENA 11-nov y ETH 17-nov = vela incompleta (D-39, ya corregido en p76);
  8 solo backtest con «sin señal» en vivo = **R-21**: la banda `vwap_std_dev` usaba todas las velas del día (6 de 8
  ganadoras); 2 de 1000PEPE = config apagada; ETH 9-nov sin explicar (primer día del rango, antes del registro de
  Paper). SL del 17-nov 21:00 (ETH, XRP, SOL antes en Paper): el precio tocó el SL de Paper; el del backtest quedó unos
  centavos más lejos por la diferencia de entrada (0,06 %). Correcto.
- **Revisión de las 8 estrategias** (`lectura_estrategias`): solo VWAP Tendencia mira el futuro. VWAP Reversión,
  Reversión a la Media, EMA/Donchian, Cruce de Medias, FSupertrend, Triángulo y BNF usan ventanas móviles, EWM o
  desplazamientos hacia atrás (EWM/Supertrend dependen del inicio de la ventana: diferencia conocida 5.1, no futuro).
- **Arreglo (D-42):** `ops/datafix/2026_11_19_r21_vwap_std.py` cambia una línea del código guardado: la desviación
  del día **hasta cada vela** (`expanding().std()`), con la misma sangría y fin de línea. Antes de aplicar verifica con
  datos reales que, en cada vela de los últimos días de cada config de Paper con ese código, el backtest nuevo dé la
  misma señal que Paper/Real; si una sola difiere, no aplica. Aplica en una transacción: tabla `strategies` y la copia
  de cada config de Paper (historial en `strategy_config_changes`, source `p80 R-21`). Exige la huella `979d8dec`.
  En vivo no cambia nada; el backtest y la búsqueda de VWAP Tendencia dan desde ahora lo que Paper puede repetir.
  Los backtests y búsquedas guardados de VWAP Tendencia quedan con el código viejo (las búsquedas ya marcan «el código
  cambió»): **repetirlos antes de volver a implementar uno** (implementar un backtest viejo devolvería el código viejo
  a la config de Paper).
- **Pruebas:** `vwap_no_lookahead_test.py` (nuevo; código del 19-nov en `tests/Forensic/fixtures`): el viejo da señales
  que en vivo no existen; el nuevo coincide en cada vela con lo que ve Paper; parche de una línea con `\n` y `\r\n`,
  idempotente; mutaciones 4/4. Datafix probado en PostgreSQL 16 local: verificación, aplicación, historial, huella
  distinta rechazada y segunda corrida «YA APLICADO».
- Instalación de p80 el 19-nov: 9 archivos; regresión 67 Python + 26 PHP en TODO OK. Verificación con datos reales
  (15 días, 13 configs): **0 diferencias** entre el backtest nuevo y lo que vio Paper en cada vela. En las 11 activas,
  31 señales reales y **35 señales del backtest viejo que en vivo no existían** (LINK 6, ENA 8; HYPE apagada 10).
  Huella 979d8dec → 2cf17fbe; 13 configs actualizadas, 0 con el código viejo. `main` = `9e6f568`.

### Historial a «break-even» y texto de ayuda de «Razón de cierre» (p79, D-40) — 19-nov
- **Decisión del dueño (19-nov):** corregir las operaciones ya cerradas que la regla D-40 llama `break_even` (al instalar
  p78: Paper #342 y #379, Real #100) y actualizar el texto de ayuda (maqueta aprobada 19-nov).
- **Corrección:** `ops/datafix/2026_11_19_d40_break_even.sql`, misma regla que `stop_exit_reason`; idempotente; solo
  `exit_reason`. Real deja `exit_reason_corrected` (de `stop_loss` a `break_even`) en `audit_log`; **Paper no tiene
  historial por operación**: el valor anterior (`stop_loss`) de #342 y #379 queda registrado aquí y en la salida del
  instalador. Probado en PostgreSQL 16 local con casos de control (sin BE, BE con stop alejado, trailing, abierta).
- **Texto de ayuda** (`trading/index.blade.php`, «Columnas — Historial»): cada motivo actual tal como se ve en la tabla,
  con su significado; sin TP2–TP4 ni `reconciled_sl_tp_bybit`. `exit_reason_help_static_test.php` (nuevo) lee los
  motivos del motor y falla si aparece uno sin explicar; mutaciones 5/5.
- Instalación de p79 el 19-nov: 8 archivos; regresión 66 Python + 26 PHP en TODO OK; vistas compiladas; corrección:
  Real #100, Paper #379 (ETHUSDT) y #342 (SUIUSDT) de `stop_loss` a `break_even`; 0 pendientes. `main` = `f1c6eb2`.

### Cierre en break-even con nombre propio (p78, D-40) y backtest sin cartera (D-41) — 19-nov
- **D-40:** el stop que el break-even dejó en la entrada (o mejor) y nada alejó después se llama `break_even` en
  backtest, Paper y Real. Regla única `backtesting/exit_reasons.stop_exit_reason(side, sl, entrada, be_activado,
  trailing)`: trailing manda → `trailing_stop`; BE con el stop en la entrada o mejor → `break_even`; si la protección por
  volatilidad alejó el stop después del BE, es pérdida real → `stop_loss`. Real: el StopLoss de Bybit pasa por la misma
  regla (también la regla por precio y `real:reclassify-exits`). El drawdown flotante (p75) también corta la caída en el
  stop del break-even. Aviso de cierre: «break-even». Las tablas de operaciones lo muestran como «break even» (ya
  reemplazan «_» por espacio). **No cambia ningún precio ni resultado.**
- Paridad con la referencia V3: 1714 cierres en break-even se nombran `break_even` (la referencia, `stop_loss`); todo lo
  demás idéntico. `engine_speed_parity_test` acepta solo ese par, con el BE activado.
- **D-41:** el dueño decide que el backtest se queda como está (cada moneda por separado, CONSOLIDADO como hoy) y que
  las protecciones de cuenta existen solo en Real: se descarta el simulador de cartera (Fase 12 · 2A).
- **Pruebas:** `break_even_reason_test.py` (nuevo: regla común con 8 casos, backtest por los dos caminos del motor,
  drawdown flotante, Paper con 1 m, Real con la orden de Bybit de ETH #100, reclasificación, aviso) — falla con el código
  anterior; mutaciones 9/9. Regresión 66 Python + 25 PHP en TODO OK.
- **Sin tocar:** el texto de ayuda de `trading/index.blade.php` («Razón de cierre — stop_loss · take_profit_1-4 · …
  reconciled_sl_tp_bybit») está desactualizado desde p69/p71; se corrige con maqueta si el dueño lo pide. Las operaciones
  ya cerradas conservan su motivo; el instalador cuenta cuántas cumplen la regla (corregirlas es decisión del dueño).
- Instalación de p78 el 19-nov: 15 archivos; regresión 66 Python + 25 PHP en TODO OK; motor reiniciado 19:46:34 UTC,
  tick de Paper 200, 0 errores, tick Real gestionado. `main` = `origin/main` = `58d79b1`. Ya cerradas que la regla
  llamaría `break_even`: Paper #342 y #379, Real #100 (sin tocar).

### Fase 12 · 1A — Búsqueda en tres tramos (p77, D-38)
- **Qué decidió el dueño (19-nov):** 60 % elegir · 20 % validar (filtra como el «último tercio» de antes) · 20 % prueba
  final que **solo informa**. Maqueta aprobada el 19-nov.
- **Lectura previa (19-nov):** md5 de `param_search.py`, `ParamSearchService.php` y `param-search/show.blade.php` = repo;
  61 búsquedas guardadas (todas v3, 2/3 + 1/3), ninguna en curso; 27 backtests creados desde búsquedas (su enlace no
  depende de los tramos).
- **Motor (`cli/param_search.py`, modo `--run-id`):** `segment_cuts` (60 % y 80 % del período) y `evaluate_segments`
  (N tramos sin trades repetidos: el que cruza un corte no cuenta en ninguno, N-03). Se acepta con elegir + validación,
  como antes; la prueba final se guarda en cada fila (`test`) y en el resultado (`period.test`, `test_ok`), versión 4.
  Los modos de consola siguen con dos tramos: `evaluate` delega en `evaluate_segments` con un corte (300/300
  configuraciones idénticas al código anterior con datos sintéticos).
- **Pantalla:** barra «Elegir · Validar · Prueba final» con los meses; columnas «Elegir 14 m · Validación 5 m · Prueba
  final 5 m» (la prueba final en verde/rojo; nunca saca a nadie de la lista); KPI «También ganan en la prueba final».
  Búsquedas anteriores: idénticas a hoy («Primeros 16 m / Últimos 8 m», sin barra), verificado ejecutando la vista con
  datos v3 y v4. Diferencia con la maqueta: la lista ya mostraba solo las que pasan la validación, así que la columna
  «Validación» muestra su retorno (como hoy «Últimos 8 m») en vez de «✓ gana».
- **Pruebas:** `search_three_segments_test.py` (nuevo: cortes, tres tramos sin repetir trades, la prueba final no
  acepta ni rescata, promedio de todas las monedas, v3 sigue leyéndose, `--run-id` v4) y
  `search_three_segments_static_test.php` (nuevo: barra, columnas, colores, KPI, v3 intacta, controlador): fallan con el
  código anterior; mutaciones 8/8. `param_search_v3_test` y `is_oos_attribution_test`: textos/fuente actualizados
  («validación»; `evaluate_segments`).
- Instalación de p77 el 19-nov: 14 archivos; regresión 65 Python + 25 PHP en TODO OK; vistas Blade compiladas sin
  errores; sin reinicios (la búsqueda es un proceso aparte). `main` = `origin/main` = `e0e8630`.

### Cierre en break-even de ETH #100 (19-nov, solo lectura)
- Venta a 1780,28 (16:00 UTC), SL 1806,98, BE 1753,58, trailing desde 1748,23. 17:06 BE activado (SL → 1780,28); mínimo
  1749,60 a las 17:18 (faltaron 1,37 para el trailing); 17:32 Bybit cerró en el SL a 1780,35: bruto −1,37, neto −43,55
  USDT (comisiones), −0,08 %. Paper #379 igual (−0,11 %). Correcto; se llama «stop_loss» porque la orden de Bybit es
  StopLoss y backtest/Paper tampoco distinguen el break-even. Nombre propio: decisión del dueño pendiente.

### Fase 12 · 4A — Drawdown flotante (p75, D-38)
- **Qué pidió el dueño (19-nov):** medir también la caída que el capital sufre **con la operación abierta**, no solo
  al cerrarla; se muestran los dos. Maqueta aprobada el 19-nov: columnas «DD cerrado» y «DD flotante» en la tabla
  «Resumen por moneda» del backtest, después de «Retorno».
- **Motor (`backtesting/engine.py`):** mientras hay posición, en cada vela se toma el peor precio contra la posición
  (low en largos, high en cortos) **solo hasta el minuto de la salida** cuando la salida se resolvió con velas de 1 m;
  si la salida es por SL o trailing, el peor punto se topa en ese nivel (no se pierde más que el stop). Saldo + PnL en
  ese punto contra el pico de capital → drawdown flotante. El pico avanza con el cierre de cada vela y con cada saldo
  cerrado. La posición `end_of_data` no entra (D-35). `metrics.max_drawdown_floating_pct` = max(flotante, cerrado).
- **Equivalencia:** motor viejo vs nuevo en 190 configuraciones / 38.139 trades: trades y métricas idénticos; la única
  diferencia es el campo nuevo. Flotante ≥ cerrado en las 190; mayor en 151. Velocidad igual (~11 s).
- **Pantalla:** CONSOLIDADO = el peor drawdown de las monedas (el controlador lo calcula y lo guarda con el backtest);
  fila GUARDADO con «—» en backtests guardados antes de p75 (no traen el dato; nunca se muestra 0); COMPARATIVO en
  verde si el drawdown baja. Excel exportado: fila «Max drawdown flotante (%)».
- **Pruebas:** `floating_drawdown_test.py` (nuevo: TP tras caída, tope en SL, `end_of_data` fuera, minutos después de
  la salida fuera, corto, salida por señal opuesta, sin trades) — falla con el código anterior; mutaciones 5/5.
  `backtest_drawdown_columns_static_test.php` (nuevo: 13 columnas en encabezado y en las 4 filas, origen de cada dato,
  «—» sin dato, consolidación = máximo, Excel) — 11 FALLOS con el código anterior; mutaciones 6/6.
  `engine_speed_parity_test.py` ignora solo el campo nuevo al comparar con la referencia V3. Regresión 61 Python +
  24 PHP en TODO OK.
- **No cambia:** ningún otro número del backtest, la búsqueda de parámetros («DD máx» sigue siendo el cerrado), Paper
  ni Real.
- Primer intento de instalación (19-nov 16:25 UTC) **revertido por el instalador**: errores en `engine.log` de DOGE #99
  (R-17, no de p75). Se instaló p76 primero y p75 se regeneró sin cambios de contenido sobre `dba7ba4`.
- Instalación de p75 el 19-nov (~17:23 UTC): 14 archivos; regresión 64 Python + 24 PHP en TODO OK; vistas Blade
  compiladas sin errores; motor reiniciado 17:23:22 UTC, tick de Paper 200, 0 errores. `main` = `origin/main` = `4ae90c2`.

### Vela incompleta, decimales de Bybit y motivos de Real (p76, D-39) — 19-nov
- **Origen:** al instalar p75 (19-nov 16:25 UTC) el instalador encontró errores en `engine.log` y **revirtió todo**
  (servidor intacto en `7d16563`, motor con el código anterior). Los errores no eran de p75: DOGEUSDT #99. Con las
  lecturas `lectura_34040`, `lectura_aperturas`, `lectura_link`, `lectura_ventana` y `lectura_vela_final` (solo lectura)
  aparecieron cuatro problemas, todos anteriores a p75.
- **R-17 · Decimales de Bybit (DOGE #99):** la estrategia calculó TP 0.0562272; Bybit lo guarda al paso de precio
  (0.00001) = 0.05622. El monitor lo veía desalineado (tolerancia 0,01 % de la entrada = 0.0000059 < un paso), pedía
  cambiarlo cada minuto y Bybit respondía 34040 «not modified»; el bot lo tomaba como fallo: falsa «protección
  fallida» al abrir y **31 ERROR en 31 minutos**. La posición siempre estuvo protegida (SL 0.05974 / TP 0.05622).
  Arreglo: 34040 = ya vigente (éxito); la alineación usa la tolerancia de un paso de precio (`priceFilter.tickSize`, de
  la misma consulta del lote, caché 6 h); sin paso conocido, la tolerancia de siempre.
- **R-18 · Vela incompleta (D-39):** a las 16:00 Paper abrió 5 y Real 2. XRP y ZEC no están suscritas en Real
  (correcto). **LINK** sí: Paper vio venta y Real «sin señal». Se descartaron posición manual, límite (2 de 3), vela
  atrasada, régimen y largo de la ventana (la señal es la misma con 200 a 5000 velas). Causa medida: el collector
  guarda la vela en formación y la completa en su primera pasada **después** del cierre; Paper evaluó a las 16:00:17
  con la vela H4 12:00 de LINK sin su último minuto (close 9,028 → señal −1) y Real, segundos después, con la vela
  completa (close 9,019 → señal 0). Rearmada con los minutos guardados: hasta 15:57/15:58/15:59 = venta; completa = sin
  señal. DOGE y ETH dan venta en todos los cortes (por eso coincidieron). Arreglo (decisión del dueño D-39): Paper y
  Real deciden solo con la vela completa = cuando la vela **siguiente** ya está en la base (el collector escribe las
  dos en la misma sentencia); si no, esperan al minuto siguiente. Vale también para las velas H4 de la tendencia
  macro y de BTC. Motivo en Paper: `candle_pending` («Esperando la vela completa»). El backtest no cambia.
- **Paper #378 (LINK, venta, 16:00):** abierta con la vela incompleta; **se deja abierta** y sigue su ciclo (decisión
  del dueño 19-nov). Cuenta en la comparación Paper vs backtest como una diferencia explicada.
- **R-19 · Resumen de Real en `laravel.log`:** buscaba «ABIERTA»/«ERROR» al comienzo del texto y el motor responde
  «SÍMBOLO: ABIERTA …»: nunca contó aperturas ni errores (16:00: «nuevas:0» con dos aperturas). La prueba vieja
  (`real_tick_results_test` R4) tenía el error escrito como esperado; corregida.
- **R-20 · Motivo de no abrir:** Real lo calculaba y se perdía. Ahora `[REAL-SEÑAL]` en `engine.log`, solo cuando
  cambia (una línea por suscripción y vela).
- **Hallazgo sin tocar (R-21, decisión del dueño pendiente):** en el código de la estrategia VWAP Tendencia,
  `vwap_std_dev = groupby('date')['typical'].transform('std')` usa todas las velas del día; en el backtest incluye
  velas posteriores a la señal (mira el futuro); en vivo no existen todavía. Puede inflar el backtest.
- **Pruebas:** `candle_final_test.py` (nuevo; 6 FALLOS con el código anterior), `real_tick_size_test.py` (nuevo; 4),
  `real_signal_reason_test.py` (nuevo; 2), `real_tick_results_test.php` R4/R7 (3), `paper_diagnostics_test.php` (el
  motivo nuevo tiene grupo y texto). Mutaciones 10/10 detectadas (incluida «un paso exacto» con coma flotante). Regresión 63 Python + 23 PHP en TODO OK.
- Instalación de p76 el 19-nov (~17:10 UTC): 17 archivos; regresión 63 Python + 23 PHP en TODO OK; motor reiniciado
  17:10:28 UTC y Horizon 17:11:35, tick de Paper 200, **0 errores y 0 respuestas 34040** en `engine.log`; primeros
  `[REAL-SEÑAL]`: ENA/NEAR/LINK sin señal, DOGE/ETH con posición, BTC régimen no permitido. `main` = `origin/main` = `dba7ba4`.

### D-18 y D-19 — Posiciones abiertas a mano en Bybit (p74)
- **Decisiones del dueño (19-nov):** D-18 se ignoran (ni se adoptan ni se gestionan); D-19 mientras exista una manual
  en una moneda suscrita el bot no abre en esa moneda; al cerrarse, abre solo si la señal sigue vigente. Los usuarios
  no operan a mano: es una protección.
- **Lectura del servidor (19-nov):** md5 = repo; **0** adopciones de posiciones sin registro en toda la historia; 0
  operaciones Real abiertas; 0 bloqueos de entrada por posición no registrada en `engine.log`.
- **Antes:** la conciliación (paso 3) creaba una fila `orphaned` para cualquier posición de Bybit sin registro en un
  símbolo suscrito y la adoptaba con el SL/TP de la estrategia (`reconcile_adopted`, `kind=untracked`).
- **Cambio:** el paso 3 ya no adopta: registra `manual_position_ignored` (nuevo evento, aviso «Posición manual
  ignorada» en el panel) **una vez por posición** (símbolo, lado y precio de entrada) y la informa en
  `results.manual_ignored`. Las posiciones propias del bot sin confirmar (`pending_open`, `orphaned` de apertura)
  se siguen recuperando como antes: tienen fila desde antes de enviar la orden.
- **D-19 ya se cumplía** (`check_new_signals`: «posicion abierta en Bybit (no registrada en DB)» antes de mirar la
  señal; al cerrarse, la señal de la última vela cerrada): queda vigilado por una prueba.
- **Pruebas:** `broker_events_test.py` D4 (aviso y sin fila en `real_trades`) y D5 (sin aviso repetido): 3 FALLOS con
  el código anterior; mutación «sin deduplicar» detectada. `manual_position_test.py` (nuevo, D-19): con la manual no
  abre ni mira la señal; sin ella evalúa la última vela cerrada. `broker_event_messages_test.php`: el evento nuevo
  tiene texto y nivel. Regresión 60 Python + 23 PHP en TODO OK.
- Instalación de p74 el 19-nov (~15:53 UTC): 12 archivos; regresión 60 Python + 23 PHP en TODO OK; motor reiniciado
  15:53:30 UTC, tick de Paper 200, 0 errores. `main` = `origin/main` = `7d16563`.

### D-35 y D-36 — Fin del backtest fuera de las métricas y aviso de huecos (p73)
- **Decisiones del dueño (19-nov):** D-35 la posición abierta al final del backtest no cuenta en las métricas; D-36
  con huecos el backtest corre igual y el aviso va al «Log de Errores» aunque la completitud supere el 98 %; D-37 se
  mantiene «< 98 % = no apto para Paper».
- **D-35:** `metrics.counted_trades()` (todos menos `exit_reason = 'end_of_data'`) en `calculate_metrics` (backtest,
  ventanas, búsqueda), `build_monthly_breakdown` y `segment_stats` (último tramo de la búsqueda). El motor sigue
  mostrando la posición valorada al último cierre, pero ya no la agrega a la curva de capital. Aviso: «… NO cuenta en
  las métricas (D-35)». Trades/mes ya la excluía (p49).
- **D-36:** `candle_gaps()` (huecos internos dentro del rango pedido: primera y última vela faltante y cuántas) y
  `gaps_warning()`; `load_backtest_data` agrega el aviso a `warnings` (el botón «Ver Log de Errores»), con cuántos
  huecos, cuántas velas faltan y el mayor con fechas. Solo fuentes sin sesiones de mercado. No entra en
  `data_problems`: no cambia la aptitud para Paper (D-37).
- **Pruebas:**
  - `end_of_data_test.py` pasa a la regla D-35: 0 trades y curva sin moverse con solo la posición final; con un
    cierre normal antes, solo ese cuenta; el mensual y el último tramo de la búsqueda tampoco la cuentan; aviso nuevo.
    6 FALLOS con el código anterior. Mutaciones 3/3 (métricas, mensual, tramo). Una cuarta (dejar que el saldo interno
    sume la posición final) era **equivalente** (es la última operación; ese saldo ya no se usa): se simplificó el
    código en vez de agregar una opción.
  - `backtest_gaps_test.py` (nuevo): 3 huecos con 14 velas faltantes (98,6 % completo) → aviso con «3 hueco(s)»,
    «14 vela(s)» y el mayor con fechas; sin huecos sin aviso; el calentamiento no cuenta; fechas sin zona = UTC; con
    `load_backtest_data`: el aviso llega a `warnings`, sin aviso de cobertura (D-37) y los datos completos. Con el
    código anterior falla; mutaciones 3/3.
  - `engine_speed_parity_test.py`: la comparación con la referencia V3 ya no recorta la curva (el motor no agrega la
    posición final) y exige que las métricas vengan sin ella.
  - Regresión 59 Python + 23 PHP en TODO OK.
- Instalación de p73 el 19-nov (~15:34 UTC): 13 archivos; regresión 59 Python + 23 PHP en TODO OK; motor reiniciado
  15:34:28 UTC, tick de Paper 200, 0 errores. `main` = `origin/main` = `819bd39`.

### p72 — Limpieza y documentación (cierre de la validación del 13-nov)
- **Código muerto fuera:** `RegisteredUserController`, la vista `auth/register.blade.php` y su prueba Breeze
  (`tests/Feature/Auth/RegistrationTest.php`): sin ruta desde hace tiempo (`welcome.blade.php` ya pregunta
  `Route::has('register')`, no cambia nada visible); import `CORSMiddleware` sin uso en `main.py`; `datetime`
  importado dos veces en `api/v1/collector.py`.
- **Se conservan a propósito:** las comprobaciones de la clave interna en cada endpoint Real, además del middleware
  global: defensa en profundidad, sin costo (quitarlas cambiaba firmas usadas por 12 pruebas).
- **Bybit:** `CreateByTrailingProfit` → `trailing_stop` en el mapa de respaldo de `close_trigger_reason` (es el que
  manda Bybit, visto en #93); caso agregado a `real_exit_reason_test.py`.
- **Documentos:** `PROMPT_MAESTRO` V7.4 (p46–p72, fuentes únicas nuevas, 10 lecciones, pendientes);
  `VALIDACION_AUDITORIA_13NOV.md` con filas viejas corregidas (A-1.2.6 cerrado por evidencia, R-01 corregido,
  MEJ-001 cumplido, TST-08 a 0,3 %) y la sección «Lo que falta de la auditoría»; `PENDIENTES_AUDITORIA.md` marcado
  histórico; README: tabla de migraciones en orden y con la de p62; `python-engine/.env.example`: permisos como en
  el servidor (664 dentro de `/home/tr2` 770, no 600).
- **Pruebas:** regresión 58 Python + 23 PHP en TODO OK.
- Instalación de p72 el 19-nov (~14:58 UTC): 13 archivos; regresión 58 Python + 23 PHP en TODO OK; motor reiniciado
  14:58:33 UTC, tick de Paper 200, 0 errores. `main` = `origin/main` = `b7a24ed`.

### D-31 — Limpieza de TP2, TP3 y TP4 (p71)
- **Decisión del dueño (13-nov):** limpiar los residuos; las columnas de la base se conservan. Ejecutada el 19-nov
  («procede»).
- **Lectura del servidor (19-nov, solo lectura):** md5 de los 8 archivos = repo. **0** filas con `tp2/3/4_pct`
  numérico en todas las columnas JSON/texto de `strategies`, `paper_strategy_configs`, `backtests`,
  `param_search_runs`, `real_strategy_subscriptions` y `strategy_config_changes`; **0** operaciones (10 Real, 33
  Paper) con niveles TP2–4 guardados; **0** con PnL parcial; **0** cierres `take_profit_2..4`.
- **Cambio:**
  - Motor: `BaseStrategy.calculate_tp1` reemplaza `calculate_tp_levels`/`calculate_tp2` (misma fórmula y redondeo
    del TP1); sin atributos `tp2_pct…tp4_pct` (un JSON viejo que los traiga se ignora); los trades del backtest ya
    no llevan `tp2/tp3/tp4`. La referencia V3 de la prueba de paridad recibe la misma limpieza.
  - `request_rules.json` y `BacktestRequest` sin `tp2/3/4_pct` (un pedido viejo con ellos pasa y se ignora).
  - Paper y Real: no calculan ni guardan TP2–4; `_levels` devuelve `(sl, tp, be)`; fuera `realized_pnl_partial`
    (nunca se llenaba) y el parámetro `partial_pnl` de `close_figures`. La regresión encontró un uso que el
    inventario por texto no veía (`sl, tp, _, _, _, be = trader._levels(...)` en `_adopt_position`): corregido.
  - Laravel: `RealTrade` sin `tp2/3/4` en fillable/casts; el Excel del backtest sin las filas «Take Profit 2/3/4 %».
  - Herramientas de análisis y 8 pruebas: fixtures sin TP2–4.
  - **No se tocan:** las columnas de la base, ni las dos pantallas (solo esconden esas claves de configs viejas).
- **Equivalencia:** el motor anterior y el nuevo, en las 190 configuraciones sintéticas de la prueba de paridad
  (con y sin 1m, funding, trailing): **38.139 trades idénticos** salvo las claves quitadas; 0 diferencias.
- **Pruebas:** `tp_cleanup_test.py`: sin residuos en motor/trading/API/CLI/herramientas/Laravel; reglas y
  `BaseStrategy` sin TP2–4; `calculate_tp1` = fórmula anterior (long/short, precios chicos y grandes) y None sin
  `tp_pct`; JSON y pedido viejos se aceptan e ignoran; trades con `tp1` y sin `tp2/3/4`. Con el código anterior
  falla. Regresión 58 Python + 23 PHP en TODO OK.
- **Lección:** un inventario por texto (`grep tp2`) no ve los usos posicionales (`_, _, _`); la regresión completa
  sí. Al cambiar la forma de una tupla, buscar también las llamadas a la función.
- Instalación de p71 el 19-nov (~14:27 UTC): 27 archivos; regresión 58 Python + 23 PHP en TODO OK; motor reiniciado
  14:27:34 UTC (tick de Paper 200, 0 errores en `engine.log`); sin operaciones Real abiertas; Horizon 14:28:40 UTC.
  `main` = `origin/main` = `d946062`.

### R-16 — Motivo de salida según la orden de cierre de Bybit (p70)
- **Origen:** la corrección D-15 (p69) dejó 4 de 6 en `closed_other`; con #94 y #98, **6 de 10 cierres** decían
  `closed_other`. La regla por precio (salida contra SL/TP de la DB) no reconoce TP/SL ejecutados a mercado con
  deslizamiento (#92 short: salida 0,13080 con TP 0,1307109; #85 short: 0,07026 con SL 0,0702678) ni el trailing
  nativo de Bybit, cuyo SL móvil no está en la DB (#93, #95). Pedido del dueño: «procede» (18-nov).
- **Dato de Bybit:** cada tramo del closed-pnl trae el `orderId` de la orden de cierre; en el historial de órdenes esa
  orden dice qué la disparó (`stopOrderType`: TakeProfit, StopLoss, TrailingStop, Partial…; respaldo `createType`).
  El closed-pnl y el historial de órdenes responden **7 días** si no se pasa ventana, y aceptan como máximo 7 días.
- **Cambio:**
  - `close_trigger_reason()` y `last_close_order_id()` (puras) en `real_trader.py`; `BybitClient.get_close_order()`
    (historial de órdenes, ventana ±3 días alrededor del cierre); `get_closed_pnl_history(..., end_time_ms=)` con
    ventana opcional (sin ella, igual que antes).
  - `settle_exchange_close` (cierres hechos por Bybit: monitor, conciliación, cierre ya hecho) usa primero el motivo
    de la orden; sin dato, la regla por precio de siempre. Queda `exit_reason_source` (bybit/price, orderId,
    stopOrderType, createType) en el historial. Un StopLoss cuyo SL había movido el trailing del bot es
    `trailing_stop`, como en la regla por precio.
  - Reclasificación de los históricos: endpoint `POST /v1/real/reclassify-exits` (solo lee de Bybit; con
    `apply` actualiza solo filas que siguen en `closed_other` y deja `exit_reason_corrected`) y comando
    `php artisan real:reclassify-exits [--apply]` (las claves viajan al motor como en cada tick). Sin dato de Bybit
    la fila no se toca. PnL y saldo no cambian.
- **Pruebas:** `real_exit_reason_test.py` (sin DB ni Bybit): tabla de motivos; orden del último tramo; #92 →
  `take_profit_1` (por precio era `closed_other`) consultando la orden cerca de la hora del cierre; #93 →
  `trailing_stop`; cierre manual → regla por precio con fuente `price`; cliente sin la consulta → regla por precio;
  endpoint sin `apply` no escribe, con `apply` solo la fila con dato y con la guarda; ventana ≤ 7 días hasta el
  cierre; sin ventana igual que antes. Con el código anterior falla (no existen las funciones); mutaciones 5/5.
  Regresión 57 Python + 23 PHP en TODO OK.
- Instalación de p70 el 18-nov (~22:16 UTC): regresión 57 Python + 23 PHP en TODO OK; motor reiniciado 22:16:36 UTC,
  0 errores. Reclasificación (prueba y luego aplicada), **6 de 6 con dato de Bybit**: #85 StopLoss → `stop_loss`;
  #92, #94, #95 TakeProfit → `take_profit_1`; #93 TrailingStop → `trailing_stop`; #98 StopLoss → `stop_loss`.
  Motivos de las 10 cerradas: 4 `take_profit_1`, 3 `stop_loss`, 2 `circuit_breaker_max_loss`, 1 `trailing_stop`;
  ninguna `closed_other`. `main` = `origin/main` = `b4234dc`.
- **Nota:** Bybit informa `createType = CreateByTrailingProfit` para el trailing (no `CreateByTrailingStop`, que es lo
  que figura en el mapa de respaldo). No afectó porque `stopOrderType = TrailingStop` manda; se agrega al mapa en el
  próximo parche.

### R-09 — Cierres de Bybit marcados «huérfanos» y motivo de salida perdido (p69)
- **Evidencia del servidor (18-nov, solo lectura):** de 10 operaciones Real cerradas, **6 pasaron por `orphaned`**
  (#85, #92, #93, #95, #96, #97): **todos** los cierres hechos por Bybit (SL/TP/trailing) que detectó el monitor. La
  conciliación los recuperó 3–4 min después con PnL y saldo correctos (de Bybit), pero con la etiqueta fija
  `reconciled_sl_tp_bybit`: se perdía el motivo real. Las otras 4: 2 por circuit breaker (cierre del bot) y 2
  `closed_other` liquidadas por el monitor.
- **Descartado con datos:** zona horaria (base, sistema y conexión del motor en `Etc/UTC`; columnas `timestamp`
  sin zona, sin disparadores). En el historial de las 6 no hay eventos en las 2 h previas al cierre.
- **Causas en el código:**
  1. El monitor buscaba el closed-pnl desde `updated_at`; los otros 4 puntos de liquidación (cierre del bot, cierre ya
     hecho, conciliación de abiertas y de `pending_open`) buscan desde `entry_time`. Cualquier escritura posterior al
     cierre dejaba el tramo fuera.
  2. El monitor detecta el cierre a los 4–38 s y reintenta una vez a los 3 s; si Bybit aún no publicó el tramo, el
     trade pasa a `orphaned` (correcto: no se inventa el PnL). La conciliación lo recupera, pero **forzaba** el
     motivo `reconciled_sl_tp_bybit` en vez de calcularlo.
- **Cambio:**
  - `real_trader._monitor_single_trade`: `since_ms = epoch_ms(entry_time)` (como los demás).
  - `reconcile` 2a: sin etiqueta fija; `settle_exchange_close` calcula el motivo con el precio de salida contra SL/TP
    (la regla del monitor) y queda `close_recovered` en el historial.
  - **Decisión del dueño D-15:** se corrigen las 6 históricas con la misma regla
    (`ops/datafix/2026_11_18_r09_exit_reason.sql`: idempotente, deja `exit_reason_corrected` con el valor anterior,
    no toca PnL ni saldo). Probado en PostgreSQL local con `audit_log` `json` y `jsonb`: long bajo SL → stop_loss,
    short sobre SL con trailing → trailing_stop, short bajo TP → take_profit_1, entre SL y TP → closed_other; una
    segunda corrida no cambia nada.
  - **R-10 queda para después** (D-16): no ocurrió nunca.
- **Pruebas:** `real_close_detect_test.py` (sin DB ni Bybit; el cliente falso filtra el closed-pnl por `since` como
  Bybit): updated_at posterior al cierre → se liquida con `stop_loss`; busca desde la apertura; un tramo de una
  operación anterior del mismo símbolo y precio no se mezcla; sin tramo todavía → `orphaned`; la conciliación no fija
  la etiqueta, busca desde la apertura y deja `close_recovered`. **5 FALLOS** con el código anterior; mutaciones 4/4.
  Regresión 56 Python + 23 PHP en TODO OK.
- Instalación de p69 el 18-nov (~21:45 UTC): regresión 56 Python + 23 PHP en TODO OK; motor reiniciado 21:45:35 UTC,
  tick de Paper 200, 0 errores en `engine.log`; sin operaciones Real abiertas. Corrección D-15 (`UPDATE 6`):
  #85, #92, #93, #95 → `closed_other`; #96 → `take_profit_1`; #97 → `stop_loss`. Ninguna queda con la etiqueta vieja.
  `main` = `origin/main` = `6688580`.
- **Observación (abre R-16):** 4 de las 6 quedaron `closed_other` porque la regla por precio no reconoce cierres
  cuyo precio de ejecución quedó apenas del lado «equivocado» del nivel: #85 short salió en 0,07026 con SL 0,0702678
  (0,01 % antes del SL); #92 short salió en 0,13080 con TP 0,1307109 (TP ejecutado a mercado con deslizamiento);
  #93 y #95, entre SL y TP: casi seguro el trailing nativo de Bybit (su SL móvil no estaba en la DB). La misma regla
  ya clasificaba así a #94 y #98. El motivo exacto lo tiene Bybit en la orden de cierre (`stopOrderType`).

### R-08 — La conciliación ya no puede «caducar» en la cola (p68)
- **Hallazgo:** `RealTradingReconcileJob` tenía `timeout` 120 s y esperaba al motor 90 s, pero la conexión `redis`
  da por perdido un trabajo a los 90 s (`retry_after`). Una conciliación de más de 90 s volvía a la cola mientras
  seguía corriendo; con `tries = 1` la copia terminaba fallida (`MaxAttemptsExceeded`). No había doble ejecución
  posible en el motor (turno exclusivo por cuenta), pero sí registros falsos de falla.
- **Lectura del servidor (18-nov, solo lectura):** md5 = repo; `REDIS_QUEUE_RETRY_AFTER` sin definir (90). Ninguna
  conciliación fallida ni con tiempo agotado (`failed_jobs`, `horizon.log`, `laravel.log`, 0 cuentas ocupadas en
  `engine.log`). Sí hay **2 `CollectOhlcvDataJob` con `MaxAttemptsExceeded` del 26-oct**: el mismo mecanismo, en
  una versión anterior del collector (hoy cumple la regla: 75 < 80 < 90). Fix **preventivo**.
- **Cambio:** conciliación con trabajo **85 s** y espera HTTP **75 s** (antes 120 y 90): HTTP < trabajo <
  `retry_after`, como los demás trabajos. El motor tarda mucho menos (espera de turno 20 s + Bybit).
- **Pruebas:**
  - `queue_timeouts_static_test.php` (PHP puro, para **todos** los trabajos): lee `retry_after` de cada conexión,
    reconoce los trabajos de la conexión de búsquedas y verifica HTTP < trabajo < `retry_after` en los 10. Con el
    código anterior falla la conciliación; mutaciones 2/2 (collector 95 s, HTTP del tick de Paper 70 s). Queda como
    guardia para trabajos futuros.
  - Regresión 55 Python + 23 PHP en TODO OK.
- Instalación de p68 el 18-nov (~21:01 UTC): regresión 55 Python + 23 PHP en TODO OK; solo se reinició Horizon
  (21:01:29 UTC); el motor no se tocó. `main` = `origin/main` = `e61119f`.

### R-06 — El backtest ya no congela al motor (p67)
- **Hallazgo:** `/backtest/run` hacía la simulación (CPU) en el event loop del único proceso del motor: mientras
  corría, quedaban en espera el tick Real, el circuit breaker, la conciliación y Paper.
- **Medición en producción (13-nov, proceso aparte, XRP 2h, 24 meses):** congela **1,64 s** seguidos; la misma
  simulación en un hilo, **0,01 s**. Frecuencia baja (7 backtests en 14 días, todos el 31-oct): **P3**. Los 29
  timeouts de ese día no eran de backtests sino del dashboard (R-15).
- **Cambio (`api/v1/backtest.py`):** la parte de CPU (estrategia, simulación continua, métricas, ventanas y desglose
  mensual) pasa a `_simulate()` y corre con `asyncio.to_thread`; la carga de datos sigue asíncrona. Un backtest a la
  vez (`BACKTEST_SLOT`, semáforo de 1): si llegan dos, el segundo espera su turno sin bloquear el loop. Resultado y
  errores (400/500) iguales. Las búsquedas de parámetros ya corrían en un proceso aparte (`cli/param_search.py`).
- **Pruebas:**
  - `backtest_offloop_test.py` (sin DB; simulación con ~0,8 s de CPU en Python puro): loop libre (máximo 0,01 s
    seguidos contra 0,80 s con el código anterior), resultado idéntico al motor normal, dos backtests a la vez corren
    de a uno, el 400 se mantiene. 2 FALLOS con el código anterior; mutaciones 2/2 (semáforo de 2, sin hilo).
  - Las pruebas del endpoint ya existentes (`end_of_data_test`, `quality_gate_test`, `bt_compare_test` y demás)
    siguen en TODO OK: regresión 55 Python + 22 PHP.
- Instalación de p67 el 18-nov (~20:22 UTC): regresión 55 Python + 22 PHP en TODO OK; solo se reinició el motor
  (20:22:29 UTC); tick de Paper 200; 0 errores en `engine.log`; sin operaciones Real abiertas. `main` = `origin/main`
  = `cbf06e0`.

### R-15 — El dashboard se quedaba sin precios en vivo (p66; hallazgo nuevo del 13-nov)
- **Cómo apareció:** al buscar timeouts del motor para R-06, `laravel.log` (desde el 12-nov 23:58) tenía **29**, todos
  `Dashboard livePrices: cURL error 28 … after 3002 milliseconds`. Ninguno de backtests.
- **Medición en producción (13-nov, solo lectura):**
  - `/v1/prices` con las 11 monedas activas, 5 veces: **3,28 / 3,42 / 3,44 / 3,79 / 4,86 s**. El dashboard espera
    3 s: falla prácticamente siempre.
  - Bybit directo: 1 moneda ≈ 0,29 s (conexión 3 ms, TLS 28 ms); todas en un pedido 0,30–1,62 s y ~696 KB.
- **Causa:** `get_current_prices` pedía las monedas **de a una**, con una conexión nueva cada vez: 11 × ~0,3 s.
  Además `livePrices` guardaba en caché 60 s también la respuesta vacía de una falla: la pantalla quedaba un minuto
  sin precios aunque el motor ya respondiera.
- **Cambio:**
  - `trading/bybit_client.py`: `get_current_prices` hace un pedido por símbolo, **todos en paralelo** con un solo
    cliente HTTP (timeout 5 s por pedido), sin repetidos; los que fallan se omiten, como antes. No se usa el listado
    completo (700 KB). `get_current_price` (Paper) igual que antes, con el mismo código de lectura.
  - `DashboardController::livePrices`: guarda 60 s solo una respuesta con precios; con caché vacía vuelve a pedir.
    Límite de 3 s sin cambios. La vista no cambia.
- **Pruebas:**
  - `live_prices_parallel_test.py` (Bybit simulado, 0,3 s por pedido): 11 monedas en 0,30 s (el código anterior:
    **3,31 s**, como en producción), 11 pedidos simultáneos con 1 conexión, errores e inexistentes omitidos,
    repetidos, lista vacía, `get_current_price` intacto. 3 FALLOS con el código anterior. Mutaciones 3 de 4; la
    cuarta (quitar el `None` de «inexistente») es equivalente: el `IndexError` cae en el mismo `except` y devuelve
    `None`.
  - `dashboard_prices_static_test.php` amplía con L1–L3 (sin `Cache::remember`, guarda solo con precios, 3 s). 3
    FALLOS con el código anterior; mutaciones 2/2.
  - Regresión 54 Python + 22 PHP en TODO OK.
- Instalación de p66 el 18-nov (~19:34 UTC): regresión 54 Python + 22 PHP en TODO OK. `/v1/prices` con las 11
  monedas: **antes 3,41 / 3,34 / 3,87 s → después 0,39 / 0,35 / 0,34 s**, 11 precios recibidos. Solo se reinició
  el motor (19:34:38 UTC); tick de Paper 200; 0 errores en `engine.log`. Sin operaciones Real abiertas en ese
  momento: no aplicaba esperar un tick Real gestionado. `main` = `origin/main` = `2717b91`.

### R-05 y R-07 — Claves del broker: sin APP_KEY en el motor y sin claves en los 422 ni en el log (p65)
- **Lectura del servidor (13-nov, solo lectura, sin mostrar valores):** md5 de los 8 archivos = repo. El `.env` del
  motor **tiene** `APP_KEY` con valor (51 caracteres). `api_secret`/`api_key` aparecen **0 veces** en `laravel.log`,
  `horizon.log` y `engine.log`; 0 respuestas 422 registradas: no hubo fuga.
- **R-05 (código muerto con acceso a claves):** `trading/laravel_crypt.py` (descifraba con el `APP_KEY` de Laravel) y
  `RealTrader.get_active_subscriptions` (leía `api_key`/`api_secret` cifrados de la base) no los usaba nadie: Laravel
  envía las credenciales ya descifradas en cada pedido. Eliminados; `APP_KEY` sale de `python-engine/.env.example`.
  **El `APP_KEY` que hoy está en el `.env` del motor no se toca desde el instalador** (archivo fuera de git, del
  dueño): ya no lo lee nadie y puede borrarse a mano.
- **R-07 (claves en un 422):** el 422 por defecto de FastAPI repite lo recibido en `input`; en un pedido Real con un
  campo faltante eso es la cuenta completa, con `api_key` y `api_secret`, y los 3 jobs Real escribían la respuesta
  en `laravel.log`.
  - `main.py`: manejador de `RequestValidationError` que responde lo mismo (`loc`, `msg`, `type`, `ctx`) sin `input`.
    Para todo el motor; Laravel no usa `input` en ningún lado.
  - Defensa en Laravel: `App\Support\SafeLogBody` tapa `api_key`, `api_secret`, `secret`, `password` y `token`
    (JSON o texto) y recorta a 2000 caracteres; la usan `RealTradingAccountTickJob`, `RealTradingReconcileJob` y
    `CircuitBreakerMaxLossJob` para el cuerpo de una respuesta no exitosa.
- **Pruebas:**
  - `secrets_exposure_test.py` (sin DB ni red, con el `main.app` real): 422 de `/real/tick`, `/real/reconcile` y
    `/real/circuit-breaker-max-loss` sin la clave ni el secreto y con `loc`/`msg`/`type`; control: con el 422 por
    defecto el secreto sí salía. R-05: sin el módulo, sin el método, sin `APP_KEY` en el ejemplo y ningún `.py` lee
    `APP_KEY`. **11 FALLOS** con el código anterior; mutaciones 4/4.
  - `safe_log_body_test.php` (PHP puro): la forma real del 422 de FastAPI, JSON con espacios y comillas escapadas,
    texto plano, variantes de nombre, respuesta sin claves intacta, recorte, y que los 3 jobs no registren el cuerpo
    crudo. Sin la clase, falla; mutaciones 5/5.
  - Regresión 53 Python + 22 PHP en TODO OK.
- Instalación de p65 el 13-nov (~21:35 UTC): regresión 53 Python + 22 PHP en TODO OK; autoload de `SafeLogBody` OK;
  integración completa TODO OK como tr2 (A–G, Z1 intacta). Motor 21:35:21 y Horizon 21:35:34 UTC reiniciados; tick
  de Paper 200; 0 errores en `engine.log`; tick Real 21:36:11 gestionado (2 monitoreadas, 0 errores).
  Aviso: el `.env` del motor aún tiene `APP_KEY` (sin uso; borrado manual pendiente del dueño).
  `main` = `origin/main` = `96335d0`.

### R-04 — No borrar suscripción ni cuenta con operaciones sin confirmar (p64)
- **Hallazgo:** `openTrades()` de la suscripción no contaba `orphaned` y `BrokerAccountController::destroy` solo
  exigía que la cuenta no tuviera suscripciones. Secuencia posible: borrar la suscripción con una operación sin
  confirmar y después la cuenta. La conciliación recupera las `orphaned` con las claves de la cuenta: sin cuenta
  (`broker_account_id` → NULL), la operación quedaba huérfana para siempre.
- **Lectura del servidor (13-nov, solo lectura):** md5 de los 4 archivos = repo; 2 operaciones `open` en la cuenta 11;
  **0 `orphaned` en toda la historia** y 0 operaciones vivas sin cuenta. Fix **defensivo**: nada que reparar.
- **Cambio:** «operación viva» = `RealTrade::RECONCILE_STATUSES` (`pending_open`, `open`, `pending_close`,
  `orphaned`) también aquí, como en el borrado de backtests y la inactivación de usuarios (p62).
  - `RealStrategySubscription::openTrades()` usa esa lista.
  - `BrokerAccount::hasLiveTrades()` (nuevo); `BrokerAccountController::destroy` lo revisa antes de borrar.
  - Mensajes: «…con operaciones abiertas o sin confirmar con el broker. Espera a que se cierren o se concilien.» Se
    muestran con el aviso de errores que ya tiene la pantalla de cuentas: la vista no cambia.
  - En Real no cambia nada de lo que opera: solo se bloquean dos borrados.
- **Pruebas:**
  - `live_trades_delete_static_test.php` (PHP puro): 3 FALLOS con el código anterior. Mutaciones: 3 de 4 las detecta
    la prueba estática; la cuarta (chequeo anulado con `false &&`) solo la ve la integración (G2).
  - `real_config_gate_test.php` sección **G** (Laravel + base real, transacción revertida): llama a los controladores
    reales. G1: suscripción con una operación pasada a `orphaned` → no se elimina (control: con el filtro anterior se
    habría eliminado). G2: cuenta sin suscripciones con esa operación → no se elimina. G3 (control positivo): sin
    operaciones vivas la cuenta sí se elimina.
  - Regresión 52 Python + 21 PHP en TODO OK.
- Instalación de p64 el 13-nov (~21:13 UTC): regresión 52 Python + 21 PHP en TODO OK; integración completa TODO OK
  como tr2 (A–G, Z1 intacta: 8 suscripciones, 15 configs, 28 backtests). G1 con la operación #92 pasada a `orphaned`
  dentro de la transacción: la suscripción #92 no se elimina (control: con el filtro anterior sí); G2 la cuenta #11
  no se elimina; G3 sin operaciones vivas sí. Sin reinicios (`opcache.validate_timestamps=1`).
  `main` = `origin/main` = `35d9d11`.

### R-03 — Precios del dashboard: consulta acotada al último día (p63)
- **Hallazgo de la auditoría:** el dashboard pedía las 2 últimas velas de 1m de cada moneda con `ROW_NUMBER()` sobre
  toda la serie.
- **Severidad corregida con la medición del servidor (13-nov, solo lectura):** la primera estimación (2,2 s por moneda,
  P1) venía de PostgreSQL local sin TimescaleDB. En producción: 86,8 ms de planificación + 298,5 ms de ejecución
  (~0,39 s por moneda, ~4 s con las 11 monedas cada vez que vence la caché del dashboard) contra 5,6 ms + 0,23 ms
  acotada. **P1 → P2.**
- **Diferencia de precios en la lectura:** se debía a la vela de 1m en formación entre una consulta y otra, no a la
  consulta nueva. Por eso la equivalencia se compara en **una sola sentencia SQL** (misma foto de la base).
- **Cambio:** `DashboardController::lastTwoMinuteCloses()` filtra `time > now() - interval '1 day'` con
  `ORDER BY time DESC LIMIT 2`. Si en el último día hay menos de 2 velas (collector detenido o recién reanudado), repite
  sin límite de tiempo: **el resultado es siempre el mismo que antes** (mismas filas, mismo orden). La vista no cambia.
- **Pruebas:**
  - `dashboard_prices_static_test.php` (PHP puro: ejecuta el método contra un DB falso). 2 FALLOS con el código
    anterior; mutaciones 6/6 (sin respaldo, umbral 1, sin LIMIT, sin acotar, símbolo concatenado, orden ascendente).
  - Equivalencia local con datos sintéticos: normal, detenido (0 velas en el día), reanudado (1 vela) y moneda sin
    datos, iguales a la consulta anterior; el control demuestra que sin el respaldo «reanudado» y «detenido» darían
    otro resultado.
  - Regresión 52 Python + 20 PHP en TODO OK.
  - En el instalador: antes de copiar, compara anterior vs nueva para todas las monedas activas en una sola sentencia;
    si alguna difiere, no instala.
- Instalación de p63 el 13-nov (~20:50 UTC):
  - Equivalencia en producción, una sola sentencia: 11 de 11 monedas iguales, 0 distintas.
  - Tiempos medidos (1000PEPEUSDT): anterior 90,7 ms de planificación + 801,7 ms de ejecución; nueva 7,4 ms + 2,1 ms.
  - Regresión 52 Python + 20 PHP en TODO OK. PHP-FPM con `opcache.validate_timestamps=1`: sin reinicios.
  - `main` = `origin/main` = `dd9bca6`.

### U-1 a U-3 y R-01 — Usuarios inactivos, suscripciones pausadas y registro de decisiones del dueño (p62)
- **Pedidos del dueño (13-nov), registrados en `docs/DECISIONES_DUENO.md`** (nuevo, regla D-01: no se cambian sin su
  pedido; consultarlo antes de preguntar):
  - **D-02:** los usuarios se inactivan, no se eliminan; borrado propio bloqueado.
  - **D-03:** una suscripción pausada con operación abierta termina el ciclo completo, incluida la señal opuesta, sin
    entradas. **Reemplaza la decisión del 03-nov (BP-02) solo para la pausa.** Antes de cambiarla se le confirmó al
    dueño el choque y el efecto en Real.
  - **D-04:** inactivar elimina las suscripciones; las que tienen operaciones vivas se eliminan al cerrar, aunque se
    reactive.
  - **D-05:** la config Paper apagada sigue como estaba (sin señal opuesta).
- **Validación contra el código:**
  - La pausa al inactivar bloqueaba entradas (A5 en el servidor).
  - **U-1:** la selección no miraba `users.is_active`; inactivar por SQL no bloqueaba.
  - **U-2:** la pausa iba fuera de una transacción.
  - **U-3:** `ensureSubscriptions` creaba suscripciones para inactivos.
  - Una suscripción pausada no viajaba al motor, así que su trade perdía la señal opuesta.
  - **R-01:** borrado propio activo, con CASCADE a los trades Real.
- **Cambio:**
  - **Servicio:** `App\Services\UserDeactivation`, en una transacción. Las suscripciones sin operaciones vivas se
    eliminan; las que tienen quedan `paused` + `retire_on_close` (columna nueva, migración
    `2026_11_13_01_subscription_retire`). `purgeFinished` (cada 5 min) las elimina al cerrar, aunque el usuario esté
    activo, y la pantalla no deja reactivarlas.
  - **Selección:** `runnable()` exige usuario activo. `windingDown()` (pausada o de usuario inactivo, con config activa
    y trades abiertos) viaja con `entries_allowed=false`; el motor lo respeta por suscripción.
  - **Defensa:** el motor anuncia `sub_entries` en `/health` y Laravel solo envía suscripciones sin entradas si el
    motor lo confirma. Un motor anterior las trataría con entradas.
  - `ensureSubscriptions` excluye a los usuarios inactivos.
  - **R-01:** `ProfileController::destroy` queda bloqueado con mensaje, sin tocar la vista.
- **Primer intento (13-nov 19:2x UTC) revertido por su propia prueba de integración** (error de la prueba, no del
  código). La sección E reutilizaba la variable `$before` de los conteos iniciales y la comprobación Z1 comparó contra
  ella. Los conteos «después» eran los de siempre (8 suscripciones, 15 configs, 28 backtests): la base quedó intacta.
  El instalador revirtió sin reiniciar ni hacer commit. La prueba quedó corregida (`$subsBefore`/`$subsAfter`).
- **Segundo intento (13-nov ~20:00 UTC, v2) revertido también por la prueba** (`FALLOS: 1`, base intacta: Z1 PASS).
  A5 seguía exigiendo la regla anterior a D-03: «suscripción pausada → NO viaja». La suscripción del fixture es la
  94, con la operación #93 abierta: por D-03 viaja sin entradas, y F3 lo confirmó en la misma corrida. A5 se divide
  en A5a (pausada **con** operación abierta: viaja sin entradas) y A5b (pausada **sin** operación: no viaja). Se
  revisaron las demás pruebas que mencionan la pausa (reconciliación, avisos de broker): ninguna exigía la regla
  vieja. **Lección:**
  1. Al cambiar una regla de negocio, buscar en TODAS las pruebas (también las de integración) las que exigen la
     anterior.
  2. El instalador muestra la salida **completa** de la integración: el filtro por secciones ocultó la línea A5.

  Además exige código 0 **y** la última línea `TODO OK` (el simulador mostró que un `FALLOS` con código 0 habría
  pasado).
- Instalación de p62 (v3) el 13-nov:
  - Migración `retire_on_close` aplicada antes del código.
  - Regresión 52 Python + 19 PHP en TODO OK.
  - Integración `real_config_gate_test` completa en TODO OK, como tr2 y con transacción revertida (Z1 PASS).
  - Motor 20:21:30 y Horizon 20:21:33 UTC reiniciados; tick de Paper 200; 0 errores en `engine.log`.
  - Tick Real gestionado a las 20:22:12; `inactive-users-purge` programada; `/health` con `sub_entries`.
  - Usuarios: admin con 8 suscripciones activas y 2 trades vivos; inversionista sin suscripciones.
  - `main` = `origin/main` = `140e22b`.
- **Pruebas:**
  - `real_sub_entries_test.py` (6 casos; 1 FALLO con el código anterior; mutaciones 3/3).
  - `user_deactivation_static_test.php` (8 FALLOS con el código anterior).
  - `real_config_gate_test.php` (integración, transacción revertida):
    - **E:** usuario inactivo: control con el filtro anterior, inactivo por SQL, operaciones vivas sin entradas,
      eliminar/pausar/marcar, historial intacto, limpieza, `ensureSubscriptions`, reactivar.
    - **F:** pausa manual con operación abierta viaja sin entradas, con control de la regla anterior; una suscripción
      marcada no se reactiva; la limpieza la elimina con el usuario activo; defensa sin `sub_entries`.
    - **B1:** el SQL crudo incluye `users.is_active`.
- **Entorno local:** la integración no puede correr aquí (Laravel 13 usa Symfony 8, que exige PHP 8.4, y el entorno
  local tiene 8.3). Corre en el instalador; si falla, revierte.

### R-14 — El tick Real se omitía minuto tras minuto; el omitido rompía `array_filter` (p61)
- **Síntoma (13-nov 17:16 UTC):** aviso «Trading real sin gestionar posiciones: #11 (hace 3 min)», y p60 no reparó
  #93 en la instalación. En `laravel.log`, cada minuto desde al menos las 17:10 (antes de p60):
  `RealTradingAccountTickJob: error (cuenta 11) — array_filter(): Argument #1 ($array) must be of type array, string
  given`. Solo pasó el tick de las 17:13:12, justo tras el reinicio del motor.
- **Causa:**
  1. Desde N-07 (p36), tick, circuit breaker y conciliación comparten el turno exclusivo de la cuenta. El circuit
     breaker espera hasta 15 s, pero el tick **no esperaba**: con la cuenta ocupada se omitía. Los dos se programan cada
     minuto desde el mismo `schedule:run` y llegan juntos, así que el omitido se repetía.
  2. El omitido respondía `{"signals": "texto"}` y `logAccountResults` le pasaba ese texto a `array_filter`
     (`TypeError`): un tick omitido aparecía como error de PHP. El vigilante, con razón, no lo contaba como gestionado.
- **Hipótesis descartada con evidencia:** la consulta de `resolve_live_broker` (1m, `ORDER BY time DESC LIMIT 1`)
  tarda 28 ms y la de extremos 0,6 ms; no era lentitud del circuit breaker por p60.
- **Cambio:**
  - `api/v1/real_trading.py`: el tick espera su turno hasta `TICK_LOCK_WAIT` = 15 s; si se agota, responde
    `{"skipped": …}` con WARNING en `engine.log`. N-07 intacto: nunca corre en paralelo.
  - `App\Support\RealTickResults` (PHP puro) interpreta la respuesta, incluida la forma vieja `signals` como texto;
    `RealTradingTickJob::logAccountResults` solo escribe sus líneas. El formato del resumen no cambia.
- **Prueba:**
  - `real_concurrency_test.py`: L3 cambia a «el tick espera y corre después del circuit breaker»; L3b cubre el plazo
    agotado y el plazo < 60 s. **3 FALLOS** con el código anterior, que reproduce la respuesta de producción.
  - `real_tick_results_test.php`: el control R0 reproduce el `TypeError`. Sin la clase, falla.
  - Mutaciones 6/6:

    | Mutación | Fallos |
    |---|---|
    | Tick sin espera | 1 |
    | Omitido como `signals` | 1 |
    | Tick sin turno | 5 |
    | Sin `skipped` | 1 |
    | Sin `is_array` | 1 |
    | Job sin delegar | 1 |

- **Alcance medido en la instalación (ticks omitidos por día en `laravel.log`):**

  | Día | 09-nov | 10-nov | 11-nov | 12-nov | 13-nov |
  |---|---|---|---|---|---|
  | Ticks omitidos | 75 | 279 | 274 | 284 | 245 |

  Unos 275 de 1440 minutos al día (~19 %) desde p36 (N-07, instalado el 09-nov). El tick no se omitía siempre, así
  que la gestión se retrasaba con frecuencia, pero no se perdía del todo.
- Instalación de p61 el 13-nov: regresión 51 Python + 18 PHP en TODO OK; autoload de `RealTickResults` OK; integración
  `real_config_gate_test` TODO OK (como tr2); motor 17:46:23 y Horizon 17:46:26 UTC reiniciados; tick de Paper 200;
  0 errores en `engine.log`; primer tick Real gestionado a las 17:47:11 (`monitoreadas:2`), 0 `array_filter` nuevos;
  `main` = `origin/main` = `53be807`.

### R-12 — Trailing nativo «sincronizado» antes de activarse; circuit breaker prematuro (p60)
- **Hallazgo** (investigación de INV-006, ETHUSDT): la contabilidad del trade #91 cuadra al centavo con Bybit (el
  «36,1998» del informe era la comisión, no la cantidad). La causa del cierre era otra. Con `trailing_mode='fixed'` el
  monitor leía `get_native_trailing_level()` (`triggerPrice` de la orden `TrailingProfit` Untriggered) y lo guardaba
  como SL vivo con `trailing_applied=true` desde el primer ciclo. Antes de la activación ese valor es
  `activePrice ± trailingStop`:
  - #86: 2055,5224 + 20,932 = 2076,45;
  - #91: 2019,31606 + 20,5633 = 2039,87;
  - #93: 1896,25182 + 19,3101 = 1915,56, sincronizado 47 s después de abrir.

  La DB quedaba con un SL 0,8 % en zona de ganancia y el circuit breaker (referencia = SL vivo, tolerancia 1 % × 1,2)
  cerraba con +0,39 %/+0,42 % en contra, con el SL real de Bybit al 1,5 %: #86 −200,91 y #91 −174,82 USDT (demo).
  Efecto secundario: con el SL ficticio el BE se marcaba sin mover el SL en Bybit. Backtest y Paper solo activan el
  trailing con ganancia > buffer (1,8 %): divergencia sistemática en Real.
- **Cambio** (`real_trader.py`): `_native_trailing_activated()` (precio actual o extremo de 1m cerradas ≥ `activePrice`,
  recalculado con `compute_native_trailing_params` y el mismo buffer que al abrir). El monitor sincroniza solo con
  activación y con un nivel que protege y mejora el SL; un `trailing_applied` sin activación se repara al `stopLoss` de
  Bybit **antes** del BE y de la alineación (`_repair_native_sync`, auditoría `trailing_sync_repaired`). El circuit
  breaker usa el SL vivo como referencia de trailing solo si está activado.
- **Prueba:** `real_native_trailing_sync_test.py` (11 casos con los precios reales de #91 y #93). Con el código anterior:
  **7 FALLOS**, incluido C1 (reproduce el cierre de #91 por circuit breaker). Mutaciones (7/7):

  | Mutación | Fallos |
  |---|---|
  | Sin comprobar la activación en el monitor | 3 |
  | Ignorar el buffer configurado | 4 |
  | Sin reparación | 3 |
  | Sin exigir que proteja | 1 |
  | Sin exigir que mejore | 1 |
  | Circuit breaker sin comprobar la activación | 1 |
  | Extremo equivocado | 2 |

- **R-13:** `real_config_gate_test.php` (integración), sección D, al día con la firma de `destroyBacktest` (p40b) y sus reglas
  (`RECONCILE_STATUSES` y trade Paper abierto). En el servidor fallaba por `ArgumentCountError` (13-nov).
- **Lección (mutaciones):** una mutación del mismo tamaño restaurada en el mismo segundo deja vivo el `.pyc` mutado
  (Python lo valida por mtime y tamaño) y la corrida siguiente da falsos fallos. Las mutaciones se corren con
  `python -B`, sin caché de bytecode.
- Instalación de p60 el 13-nov: regresión 51 Python + 17 PHP en TODO OK; integración `real_config_gate_test` TODO OK (D1/D2 PASS con real=1 paper=1, como tr2); motor reiniciado 17:13:27 UTC, tick de Paper 200, 0 errores; `main` = `origin/main` = `ce21154`. #93 **no** se reparó en los 3 min de espera: el tick de la cuenta 11 se estaba omitiendo (R-14, p61). Se reparó con uno de los ticks que sí pasaron antes de p61: al instalar p61, #93 ya tenía `sl` = 1959,97 (el `stopLoss` de Bybit, redondeado al tick de 0,01) y `trailing_applied` = f. **p60 validado en producción.**

Detalle punto por punto, sondas y decisiones pendientes: `docs/VALIDACION_AUDITORIA_13NOV.md`. Base: `7375e5e` (p58).
Regresión local antes de tocar nada: 49 Python + 17 PHP en TODO OK. Confirmado en producción: FK `users →
broker_accounts / real_strategy_subscriptions / real_trades` = CASCADE; 1 admin, 1 inversionista, 0 consultores.

### A-01 — Paper sin ninguna serie de 1m del símbolo (auditoría §3.5, p59)
- **Antes:** si `resolve_live_broker(símbolo, '1')` devolvía `None` (la fuente no tiene ninguna vela de 1m del símbolo),
  el monitor dejaba un WARNING y nunca evaluaba SL/TP: la posición quedaba sin gestión salvo el cierre por tiempo. N-02
  (p35) cubría la serie detenida, no la inexistente.
- **Ahora:** `_no_minute_source_path()` evalúa las velas CERRADAS del intervalo operado desde el punto de control con SL
  primero (regla del backtest sin 1m, BP-03 y N-02); sin velas del intervalo, ERROR explícito. La conversión vela →
  sub-vela queda en `_candle_path()`, compartida con el respaldo de N-02. Docstring de `monitor_open_trades` alineado
  con el orden real (SL → TP1 → BE → trailing).
- **Lectura previa (13-nov):** md5 de `paper_trader.py` = el del repo; 0 trades Paper abiertos; ningún símbolo activo
  sin serie de 1m: el fix es defensivo.
- **Prueba:** `paper_no_minute_source_test.py` (9 casos; **8 FALLOS** con el código anterior). Mutaciones: sin respaldo
  (8), ignorar el punto de control (1), `exit_time` antes de la entrada (1), incluir la vela sin cerrar (3).
  `minute_gap_test` y `minute_tail_test` siguen en TODO OK. Regresión: 50 Python + 17 PHP.
- **De paso:** `.gitignore` ignora `docs/**/__pycache__/` (la carga de `docs/estrategias/` dejaba `.pyc` sin seguimiento).
- **Instalador:** probado en simulador con 7 escenarios (aplicar, «YA APLICADO», push caído y retoma, corte y retoma, regresión que falla, origen distinto, errores tras el reinicio). El simulador detectó que la primera versión decía «YA APLICADO» con el push fallido: ahora exige el commit en `origin/main`.
- Instalación de p59 el 13-nov: regresión 50 Python + 17 PHP en TODO OK; motor reiniciado 16:27:23 UTC, tick de Paper 200, 0 errores en `engine.log`; `main` = `origin/main` = `904154d`.

## 2026-11-10 (Bogotá) — RQ-01: gestión de configuraciones y diagnóstico de Paper

### Validación del requerimiento contra el código (`a0fa1a3`)
- **RQ-01.1** (configs Paper bajo cada estrategia): parcial. Hay fila desplegable con métricas, por backtest y solo activas. Falta Trades/mes (`avg_monthly_trades` existe pero ningún código la llena), el enlace al backtest exacto y los conteos Paper.
- **RQ-01.2** (estado «migrada» en la búsqueda): parcial. `results.created.<fila>` + «✓ Creado #id» + índice único `backtests.hash`. Falta el enlace, reconciliar al borrar el backtest (hoy queda «Creado» y bloqueada) y la guarda en el servidor.
- **RQ-01.3** (origen del backtest): no existe.
- **RQ-01.4** (listado global): no existe (`backtesting/index.blade.php` es una vista sin uso).
- **RQ-01.5** (diagnóstico de Paper): el motivo por config ya se calculaba en cada tick, pero solo llegaba como texto a `laravel.log`.
- **RQ-01.6** (protecciones por broker fuera de Paper/Real): **cumple**. Los límites por cuenta viven en `broker_accounts` y solo los lee Real al abrir (`broker_limits_scope_test.py`).
- **RQ-01.7** (ciclo de vida): **cumple** (CFG-01 a 05, p34, p40b); las referencias de búsqueda al borrar entran con RQ-01.2.
- Supuestos (sin respuesta pendiente): RQ-01.6 = límites por cuenta; RQ-01.4 = una fila por backtest guardado con su estado en Paper.

### RQ-01.5 — Diagnóstico de Paper persistido (p48)
- Cada config termina el tick con un motivo normalizado (14 códigos, ver `02_TECHNICAL` §11) y el mismo texto de siempre para Laravel. La única excepción: «sin senal» ahora dice qué filtro la anuló (`filter_blocked`).
- `compute_signals` anota, solo si se le pide, la señal de la última vela tras la estrategia y cada filtro, sin cambiar el resultado. Una estrategia con `compute_signals` propio deja la traza vacía y no se rompe.
- Tablas `paper_eval_state` (última decisión por config) y `paper_eval_log` (agrupado por config, vela y motivo, con la cantidad de evaluaciones; 30 días). En H4 son unas pocas filas por config al día, no una por minuto. Un fallo del registro solo deja un aviso.
- **Prueba:** `paper_eval_test.py` (22 casos): cada motivo, el filtro que bloquea, la agrupación, el fallo del registro, `compute_signals` idéntico con y sin traza, y **los mismos 16 trades con y sin registro** en 150 velas × 3 ticks. Con el código anterior se corta (no hay registro). Mutaciones: no registrar (corta), fallo del registro que corta el tick (corta), una fila por tick (2 fallos). La mutación «culpar al primer filtro en 0» resultó equivalente y se simplificó `blocking_filter`.
- Falta la pantalla (con maqueta).
- Instalación de p47 el 10-nov (informe de resultados del 3.er ciclo, solo documentación): `main` = `21b8a66`.
- Instalación de p48 el 10-nov: `main` = `06f1212`. A las 22:28 UTC `paper_eval_state` ya tenía las 11 configs activas: 9 `no_signal`, 2 `regime_blocked` (#61 BTC, #69 PEPE).

### RQ-01.1 — Trades/mes de cada config Paper (p49)
- **Antes:** `avg_monthly_trades` existía, pero ningún código la llenaba: la columna estaba vacía en todas las configs.
- **Cambio:** el backtest guarda por moneda los trades que cerró la estrategia (`metrics.trades_by_symbol`) y cuántos cerró el final del rango (`closed_at_end`). `saveBacktest` los descarta si no cuadran con `total_trades` firmado (`consistentTradeCounts`). Al crear o llenar la config, `tradesPerMonth()` divide los trades de **esa moneda** por el rango real (`end_date − start_date`, días / 30,4375; si faltan fechas, `audited_months`). Con menos de medio mes o datos inválidos queda NULL (N/D), nunca 0 inventado.
- **Por qué por moneda:** en un backtest de 3 monedas, el total ÷ meses daría a cada config el triple de su frecuencia real.
- **Datos existentes:** el instalador llena las configs cuyo backtest es de **una** moneda (total − cierre forzado, si se conoce, ÷ meses del rango). Las multimoneda guardadas antes de p49 quedan N/D hasta que se vuelva a guardar su backtest: no hay forma honesta de repartir el total.
- **Prueba:** `trades_per_month_test.php` (15 casos). Con el código anterior: 11 fallos. Mutaciones (todas detectadas): total del backtest con cualquier cantidad de monedas, sin descontar el cierre forzado, meses pedidos en vez del rango real, aceptar conteos que no suman el total.
- Falta en pantalla: la columna Trades/mes en la fila de configs, con maqueta.
- Instalación de p49 el 10-nov: `main` = `10f4f61`. Trades/mes con valor: 0/15 → **15/15** (todas las configs vienen de backtests de una moneda).

### RQ-01.3 — Origen de cada backtest (p50)
- **Antes:** nada distinguía un backtest guardado a mano de uno creado desde una búsqueda; el único rastro era `results.created` dentro de la búsqueda, y se pierde si la búsqueda se borra.
- **Cambio:** `backtests.origin` (`manual` | `search`, CHECK en la base) y `origin_meta` (foto de la búsqueda: id, fila, foco, modo, monedas elegidas, fecha de la búsqueda y de la creación; sin FK). Se fija **solo al crear**; un re-test no lo cambia. El origen «search» llega por un atributo interno de la petición que pone `BacktestFromSearch`, no por un campo del formulario: el navegador no puede declararlo. `App\Support\BacktestOrigin` es la única fuente (validación de la foto y texto de pantalla).
- **Datos existentes:** la migración recupera como `search` (marcados `recovered`) los backtests que «Crear en historial» dejó en `results.created` con estado `done`; si uno figura en varias búsquedas gana la creación más antigua. El resto queda NULL = «Origen no registrado»: no se inventa «manual».
- **Orden de instalación:** la migración corre **antes** de aplicar el código (columnas nulas: el código anterior las ignora), para que ningún guardado falle entre la aplicación y el final del instalador. Se agregó la clave `pre` al generador de instaladores.
- **Prueba:** `backtest_origin_test.php` (14 casos; 5 fallos con el código anterior; mutaciones detectadas: run_id como texto, foto sin filtrar claves, origen reescrito en cada guardado, origen leído del formulario) y `backtest_origin_save_test.php` (integración por el `saveBacktest` real, transacción revertida: manual, intento del navegador, búsqueda, re-test en ambos sentidos, CHECK de la base, recuperados que coinciden con su búsqueda). Migración probada en PostgreSQL 16 local: dos corridas (idempotente), recuperación con duplicados y datos basura, `down`.
- Falta en pantalla la línea de origen, con maqueta.
- Instalación de p50 el 11-nov: `main` = `5ca81c7`. De 28 backtests, **27 recuperados** como creados desde búsquedas (coinciden con `results.created`); 1 queda «Origen no registrado». Integración: 7 PASS.

### RQ-01.2 — «Crear en historial» sin estados falsos ni duplicados (p51)
- **Antes:** `results.created` se leía tal cual. Si se borraba el backtest, la fila seguía en «✓ Creado #id» y no se podía volver a crear; si el job moría, la fila quedaba en «Creando…» para siempre. El servidor no revisaba si la fila ya estaba creada o en curso: un doble clic, otra pestaña o una llamada directa encolaba otra creación.
- **Cambio:** la lectura se concilia con la base (`createdStates()`): backtest borrado → `deleted` (disponible); en curso por más de 5 h → `error` (disponible). `create()` bloquea la búsqueda, rechaza con 409 lo ya creado o en curso, y reserva las filas con un token antes de encolar; el job solo crea las filas reservadas con su token (o sin reserva, para los jobs encolados antes de p51) y libera las suyas si muere. Un solo lugar escribe `results.created` (`markCreated`). `token` es una propiedad no promovida con valor por defecto: un job serializado antes de p51 se lee con `token = null`.
- **Pantalla:** sin cambios de Blade. «deleted» no muestra insignia y la fila se puede elegir; la reserva se ve como «Creando…» y mantiene el refresco; un rechazo llega como mensaje de error. La insignia «backtest borrado» queda para la maqueta.
- **Prueba:** `search_create_rules_test.php` (16 casos; 7 fallos con el código anterior; mutaciones detectadas: no mirar si el backtest existe, en curso sin límite de tiempo, sin bloqueo de la búsqueda, job que no salta filas ajenas, done que no bloquea) y `search_create_guard_test.php` (integración por `results()`, `create()` y el job reales, cola falsa y creador doble, transacción revertida).
- Instalación de p51 el 11-nov: `main` = `5c5ab53`. Integración 9 PASS. 1 fila «creada» cuyo backtest ya no existía volvió a quedar disponible.
- Maquetas de pantalla RQ-01 (Trades/mes, origen, insignias de búsqueda, backtests guardados, diagnóstico de Paper) presentadas al dueño el 11-nov y aprobadas («procede, no cambies mucho el diseño»). Se implementan en 3 parches, sin tocar el estilo existente: p52 (pantallas existentes), p53 (backtests guardados), p54 (diagnóstico de Paper).

### Pantallas RQ-01, parte 1: pantallas existentes (p52)
- **Estrategias** (fila desplegada de cada backtest en Paper): se agregan al final de la misma línea Trades/mes (por moneda si el backtest tiene varias; N/D con explicación al pasar el cursor), abiertos · cerrados de Paper y el enlace «Backtest #id ↗» a `history#bt-<id>`. Los conteos salen de UNA consulta agregada (`count(*) FILTER`, índice `paper_trades_config_status_index`).
- **Historial:** cada tarjeta lleva `id="bt-<id>"` (la tarjeta enlazada se resalta con `:target`), el número de backtest, una línea «Origen» (`BacktestOrigin::describe`; enlace a la búsqueda solo si existe y el usuario puede verla) y Trades/mes como 6.ª columna de parámetros, calculado con `StrategyConfigSync::tradesPerMonth` (la misma regla que las configs).
- **Búsqueda:** una sola función de insignia para las dos vistas de resultados: «✓ Creado #id ↗» enlaza al historial; «Backtest #id borrado · disponible» (ámbar); «En cola…» para la reserva; «✗ No se creó · reintentar».
- **Prueba:** `rq01_screens_static_test.php` (7 casos, 7 fallos con el código anterior; regresión) y `rq01_screens_test.php` (integración: renderiza las 3 vistas con la base real y backtests de prueba de cada origen, transacción revertida; la primera corrida de p52 se revirtió porque la prueba no compartía `$errors` con las vistas como hace el middleware web: era la prueba, no la pantalla; la segunda, porque la prueba cortaba cada tarjeta en su propio atributo `class` y la dejaba vacía: también de la prueba). El JS de la búsqueda se verificó con `node --check` y la insignia con 9 casos en node.
- Instalación de p52 el 11-nov: `main` = `0e85584`, a la tercera corrida. Las dos primeras las revirtió el instalador por errores **de la prueba** (no compartía `$errors` como el middleware web; luego recortaba cada tarjeta en su propio atributo `class`). Integración: 13 PASS.

### RQ-01.4 — Backtests guardados (p53)
- **Pantalla nueva** `/backtesting/guardados` (permiso `viewAnalysisTools`), con un botón «Backtests guardados» en la cabecera de Estrategias; no se tocó el menú. Una fila por backtest de todas las estrategias: número (enlace a su tarjeta del historial), estrategia, monedas e intervalo, origen (enlace a la búsqueda si existe), calificación, retorno promedio mensual, Trades/mes, estado en Paper (Operando / Detenido / Sin implementar, con los números de config) y trades cerrados · P&L % de Paper. Filtros: estrategia, estado en Paper, origen, moneda; orden por reciente (SQL) o por calificación / Trades/mes dentro de la página. 50 por página.
- **Rendimiento:** filtros en SQL (`EXISTS` sobre las configs); la página se completa con 2 consultas agregadas (configs de los backtests de la página; trades cerrados por config). Sin N+1.
- `App\Services\SavedBacktests` concentra filtros, consulta y cálculo; la calificación usa la misma regla que la tarjeta del historial.
- **Fix de paso (historial):** la tarjeta multiplicaba por 100 el retorno promedio mensual cuando era ≤ 1 en valor absoluto, suponiendo que era una fracción. Siempre se guardó en %: un 0,71 % se mostraba como 71 % y además inflaba la calificación calculada (la guardada en `metrics.rating` no cambia). Ahora no se escala; win rate y consistencia sí siguen pasando de fracción a % (un 1 % real no es plausible).
- **Prueba:** `saved_backtests_test.php` (13 casos; con el código anterior 6 fallos) y `saved_backtests_screen_test.php` (integración: compara estado en Paper, trades y P&L de cada backtest con SQL independiente, cada filtro con su conteo real, el retorno 0,71 %, y renderiza la pantalla).
- Instalación de p53 el 11-nov: `main` = `8f5b7b8`. Integración 13 PASS: 29 backtests (11 operando, 4 detenidos, 14 sin implementar; 27 de búsqueda, 1 sin origen; el manual era el de prueba).

### RQ-01.5 — Diagnóstico de Paper en pantalla (p54)
- **Sección desplegable** «Diagnóstico» en Paper Trading, antes de Posiciones abiertas (no se agregó pantalla ni menú). Cabecera con contadores por grupo y la hora de la última evaluación; se abre sola si hay problemas. Una fila por config activa: decisión, régimen, vela evaluada (y velas disponibles), motivos de las últimas 24 h, y «Ver»: el texto del motor y la traza de la señal paso a paso con el filtro que la anuló marcado.
- `App\Services\PaperDiagnostics`: 2 consultas (estado de las configs activas; historial 24 h agregado por motivo). Grupos: problemas (kill switch, error de estrategia, collector atrasado, datos insuficientes, sin precio, **sin evaluar en 15 min**, sin evaluar todavía) primero, luego régimen, señal anulada, posición abierta, operaron, sin señal. La regla del filtro que anuló es la de `paper_trader.blocking_filter`.
- Si el diagnóstico falla (tabla, datos), Paper Trading se muestra igual sin la sección y queda un aviso en el log.
- **Prueba:** `paper_diagnostics_test.php` (10 casos; 4 fallos con el código anterior; mutaciones detectadas: cualquier 0 posterior marcado como «anuló», un motivo del motor sin texto; D5 lee los motivos de `paper_trader.py`, así que un motivo nuevo del motor sin texto en pantalla rompe la regresión) y `paper_diagnostics_screen_test.php` (integración: filas = configs activas, motivo = `paper_eval_state`, traza con filtro que anuló, config sin evaluar hace 2 h como problema, suma de 24 h, render de Paper Trading; transacción revertida).
- Instalación de p54 el 11-nov: `main` = `feea8c0`. Integración 7 PASS. Ese momento: 8 sin señal, 2 bloqueadas por régimen, 1 con posición abierta. **RQ-01 completo** (resumen en el proyecto: `claude/RQ-01_CIERRE.md`).

### Historial y Backtests guardados: una sola vista (p55, pedido del dueño el 11-nov)
- **Corrección de enfoque:** p53 había creado «Backtests guardados» como pantalla aparte del Historial; el dueño aclaró que eran la misma vista y solo cambiaba el filtro. Maqueta 6 del lienzo aprobada («si déjalo así»): diseño de tarjeta del Historial, más compacto, con la información de Guardados y los mismos filtros; Moneda pasa a lista.
- `/backtesting/history/{strategy?}`: una vista para todas las estrategias; con `{strategy}` abre la misma vista con esa estrategia filtrada (los enlaces existentes siguen sirviendo, incluido `#bt-<id>`). `/backtesting/guardados` redirige con sus filtros. Se quitó el botón «Backtests guardados» de Estrategias y la vista `saved`.
- **Tarjeta en 3 filas** (antes ~9): (1) número, fecha, monedas/intervalo/meses, estrategia, origen corto con enlace a la búsqueda solo si existe, estado en Paper con config y acciones (Detener o Implementar/Eliminar, Probar de nuevo); (2) calificación con estrellas, WR, Sharpe, Ret/mes, Consistencia, PF, Trades/mes, Paper cerrados · P&L; (3) línea de configuración SL/TP/BE/Duración/Riesgo, trades y retorno total. Se quitaron las estrellas por métrica.
- **Filtros:** Estrategia, Estado en Paper, Origen, Moneda (lista con las monedas de los backtests guardados; coincidencia exacta), Orden. El orden por calificación o Trades/mes ahora se aplica a todo el conjunto filtrado (tope 2.000) y no solo a la página.
- **Pruebas:** `rq01_screens_static_test`, `saved_backtests_test` (W5: una vista, redirección, sin botón ni vista aparte; W6: orden global), `rq01_screens_test` y `saved_backtests_screen_test` (F3 lista de monedas y filtro exacto, F6 orden global sin perder filas, P0 redirección) actualizadas. La primera corrida la revirtió el instalador porque P1 seguía buscando el enlace `#bt-<id>` de la vista Guardados en vez del ancla `id="bt-<id>"` de la tarjeta: error de la prueba.
- Instalación de p55 el 11-nov: `main` = `4b55d2d` (segunda corrida). Integración: 15 + 13 PASS.
- **p56:** vuelve a la cabecera de Estrategias el botón para ver el historial de todas las estrategias, ahora «Historial de backtests» (abre la vista única sin filtro). p55 lo había quitado junto con «Backtests guardados».
- Instalación de p56 el 11-nov: `main` = `de37022`. Integración 13 PASS. **Cierre de RQ-01** (p48–p56): resumen en `docs/PENDIENTES_AUDITORIA.md` §0 y en el proyecto (`claude/RQ-01_CIERRE.md`).
- Instalación de p57 el 11-nov (solo documentación): `main` = `a7227ca`.

### Estrategias nuevas: BNF y Ruptura de triángulos (p58)
- **Pedido:** fichas «Ruptura de triángulos» (md) y «BNF / Kotegawa» (xlsx). Código y JSON de configuración en `docs/estrategias/` (se cargan desde Estrategias → Nueva Estrategia).
- **BNF** (`bnf_sobreventa.py`): compra el pánico (desviación ≤ −6 % de la SMA de 25 días y caída ≥ 4 % en 6 velas; solo la primera vela), sale al recuperar la mitad del camino desde la desviación de la entrada (señal −1 con `exit_on_opposite`), solo largos (forzado en el código). SMA y no EMA para que Paper (500 velas) calcule lo mismo que el backtest; por eso solo 2h/4h/1D (en 1h la media necesita 600 velas y la estrategia no da señales).
- **Triángulo** (`triangulo_ruptura.py`): pivotes confirmados con `pivot_bars` de retraso (sin sesgo de futuro), rectas por mínimos cuadrados, ≥ 2 toques por lado, convergencia, volumen decreciente, ruptura con volumen; entrada agresiva o con retesteo. **SL de la ficha** (bajo el último mínimo de la figura / del pullback) por la columna `signal_sl_pct` que el motor ya respeta en backtest, Paper y Real; TP fijo (`tp_pct`). Corrección al análisis previo: se había dicho que el motor no admitía SL por señal; sí lo admite (`signal_sl_pct`).
- **Smoke test al guardar:** la primera versión del BNF (umbrales −12 % / −8 %) no abrió operaciones en los últimos 90 días de BTC H1/H4 y ETH H1 y la pantalla no la dejó guardar. Se bajaron los valores por defecto a −6 % / −4 % (punto de partida para monedas grandes; la búsqueda ajusta por moneda). La salida pasó a medirse desde la desviación real de la entrada (antes, desde el umbral: con una entrada a −16 % la salida quedaba lejos).
- **Fix encontrado (paridad):** `opposite_exit_rule` (Paper y Real) leía `exit_on_opposite`/`close_on_opposite` solo del nivel de arriba de los parámetros, mientras el backtest los toma también del JSON de la estrategia. Una estrategia que pide `exit_on_opposite` en su JSON (el BNF) salía por señal opuesta en el backtest y no en Paper/Real. Ahora lee `strategy_config` debajo de los parámetros, como `build_strategy`.
- **Pruebas:** `opposite_rule_config_test.py` (11 casos; 6 fallos con el código anterior, incluida la paridad con el backtest) y `new_strategies_test.py` (23 casos: señales esperadas, prefijo = serie completa, últimas 500 velas = serie completa, SL por swing, parámetros inválidos, solo largos en BNF). Además, en local: prueba de sesgo de futuro con 12 triángulos sintéticos (una mutación que usa pivotes sin confirmar fue detectada) y corrida por el motor de backtest real (BNF sale por señal opuesta; el triángulo respeta su SL por swing).

## 2026-11-09 (Bogotá) — Auditoría del 07-nov: validación y fixes (3.er ciclo)

### Resumen para el dueño
- **Informe:** `TR2_Actualizacion_Auditoria_Con_Hallazgos_Originales_2026-11-07` + matriz CSV. Recupera los textos de REAL-05 y CFG-01, 02, 06–09 y agrega N-01 a N-16.
- **Validación contra el código (`1e867d5`):** todos los hallazgos son reales, con estas precisiones: **N-04** no habilita ni bloquea nada (`passed` solo llega a la celda «Aprobado» del Excel), así que baja a P3; **N-13** se cierra por análisis (el SL/TP se recalcula con el precio de ejecución: el riesgo real = riesgo × precio real ÷ precio estimado, un desvío del tamaño del slippage); **N-09** es más grave de lo que dice el informe: `display_name` = estrategia + símbolo + intervalo, y dos backtests de la misma combinación comparten nombre.
- **Diagnóstico en producción (solo lectura, 09-nov 14:19 UTC):** 0 cierres Real sin PnL; 0 `pending_open`; 2 trades Real (1 abierto, 1 cerrado); 1 cuenta (11, demo, activa); **nombre repetido: «VWAP Tendencia — ETHUSDT H4» = #68 (activa) y #62**; 0 trades Paper sin config; flags siempre booleanos (15 configs); 0 trades Paper abiertos; servidor, base y motor en UTC; `INTERNAL_API_KEY` con valor en `python-engine/.env`.

### N-05 — Cierre Real sin liquidación (p33)
- **Antes:** si `close_trade()` encontraba la posición ya cerrada en Bybit (SL/TP nativo, liquidación o cierre manual entre el monitor y la orden), marcaba `closed` con `exit_reason='reconciled'`, sin precio, PnL ni comisión, con la hora del proceso y sin exigir el estado abierto. El límite mensual toma ese PnL nulo como 0.
- **Ahora:** se liquida con el closed-pnl de Bybit desde la apertura (`settle_exchange_close`: precio, PnL neto, comisión = bruto − neto, hora de Bybit; motivo deducido del precio). Si Bybit todavía no lo indexó, **no se cierra sin cifras**: devuelve `False`, queda en la auditoría (`close_unconfirmed` / `pnl_pending`) y el próximo ciclo o la reconciliación lo liquidan. Todos los llamadores ya tratan `False` como «reintentar» (la señal opuesta no abre la reversa).
- `epoch_ms()` compartido entre `real_trader` y `/real/reconcile` (antes había una copia local).
- **Prueba:** `real_close_settle_test.py` (18 casos). Con el código anterior: **12 FALLOS**. Mutaciones: motivo del llamador (2 fallos), «sin closed-pnl devuelve True» (1 fallo).

### N-01 — `pending_open` fuera de la reconciliación (p34)
- **Antes:** `RealTradingReconcileJob` enviaba al motor las cuentas activas con suscripciones activas y, de las demás, solo las que tenían trades `open`/`pending_close`/`orphaned`. Una cuenta pausada (a mano o por el circuit breaker) o sin suscripciones, cuyo único trade quedara en `pending_open` por un reinicio a mitad de la apertura, nunca se reconciliaba. Si la orden se había llenado en Bybit, la posición quedaba solo con el SL/TP provisional y sin gestión.
- **Ahora:** una sola lista, `RealTrade::RECONCILE_STATUSES` (`pending_open`, `open`, `pending_close`, `orphaned`), que usa el selector. Al adoptarse, el trade pasa a `open` y el tick de la cuenta lo gestiona aunque la cuenta esté pausada.
- **Pruebas:** `real_reconcile_statuses_test.php` (PHP puro, en la regresión: 12 casos; **8 FALLOS** con el código anterior). `real_reconcile_selector_test.php` (Laravel + base real, en una transacción revertida, con `Http::fake`): corre en la instalación; incluye el control con el selector anterior.
- Instalación de p33 el 09-nov: regresión 44 en TODO OK; motor reiniciado, tick de Paper 200, 0 errores; `main` = `01fc216`.

### N-02 — Final sin velas de 1m en Paper (p35)
- **Antes:** el monitor solo trataba como hueco un minuto faltante **entre** velas presentes (BP-03). Si la serie de 1m se detenía, no había velas nuevas: `_minute_path` ni se llamaba (`if bars else []`) y el SL/TP del trade abierto no se evaluaba nunca, aunque las velas del intervalo sí siguieran llegando.
- **Ahora:** `_stale_minute_tail()`: cuando ya pudo cerrar una vela completa del intervalo después del último minuto evaluado, se consulta la última vela de 1m de la fuente. Si tiene más de `PAPER_MINUTE_GAP_WAIT_HOURS` (26 h), el final [primer minuto sin evaluar, ahora) se cubre con las velas **cerradas** del intervalo y SL primero (la regla de BP-03 y del backtest sin 1m). El plazo se mide en la serie, no en el punto de control: una vez detenida, cada vela nueva se evalúa al cerrar, sin otra espera de 26 h. Con 1m solo atrasado (< 26 h) se espera en silencio; en el caso normal no hay consultas extra.
- **Prueba:** `minute_tail_test.py` (10 casos; **7 FALLOS** con el código anterior). Mutaciones: sin comprobar que la serie está detenida (1 fallo), plazo desde el punto de control (2), la cola también espera 26 h desde su inicio (1), consulta en cada tick (1). `minute_gap_test.py` (BP-03) sigue en TODO OK; su doble de base agrega `fetchval`.
- Instalación de p34 el 09-nov: regresión 45 en TODO OK; Horizon reiniciado (6 procesos); integración contra la base real: S1–S5 PASS (el selector anterior no enviaba la cuenta: reproduce N-01); `main` = `9adecbb`.

### N-07 — Tick, circuit breaker y reconciliación sobre la misma cuenta (p36)
- **Antes:** solo el tick tomaba el candado de la cuenta. El circuit breaker (cada minuto) y la reconciliación (cada 5 min) podían correr a la vez que el tick sobre los mismos trades: dos procesos enviando el cierre del mismo trade (el segundo, rechazado por Bybit al ser `reduceOnly`), o la reconciliación marcando `orphaned` un trade que el tick acababa de cerrar (sus UPDATE de estado eran `WHERE id = $1`, sin exigir el estado). Además, `close_trade` pasaba a `pending_close` sin comprobar que siguiera `open`.
- **Ahora:**
  - `_exclusive(account_id, espera, trabajo)`: un turno por cuenta para los tres. El tick se omite si la cuenta está ocupada (como antes); el circuit breaker espera hasta 15 s y la reconciliación hasta 20 s, por debajo de los timeouts HTTP de sus jobs (25 s y 90 s). Si se agota, la cuenta queda para el próximo ciclo, con aviso en el log. Cuentas distintas no se esperan entre sí.
  - El cierre se **reclama**: `open` → `pending_close` solo `AND status = 'open'`; si otro ya lo reclamó, no se envía orden. El registro final exige `pending_close`; los pasos a `orphaned` (monitor y reconciliación) exigen `open`/`pending_close` y el paso a `failed` de un huérfano exige `orphaned`.
  - Como un `pending_close` ya no se puede volver a reclamar, el monitor (que corre con el turno de la cuenta) devuelve a `open` un `pending_close` sin confirmar cuya posición sigue viva; así los reintentos siguen como antes.
- El candado es de memoria: vale porque el motor corre como **un solo proceso** (el instalador lo verifica en `ExecStart` y revierte si hay `--workers` > 1).
- **Prueba:** `real_concurrency_test.py` (16 casos, con tiempos reales; **12 FALLOS** con el código anterior). Mutaciones: circuit breaker sin turno (3 fallos), reclamo sin exigir `open` (1), monitor sin devolver a `open` (1), ignorar el reclamo fallido (1), tick que espera en vez de omitirse (1).
- Instalación de p35 el 09-nov: regresión 46 en TODO OK; motor reiniciado, tick de Paper 200, 0 errores; `main` = `1734f98`.

### N-06 + N-16 — Contabilidad y hora del cierre Real normal (p37)
- **Antes:** tras el Filled de la orden de cierre, la comisión se estimaba con la tasa taker (0,055 % de entrada y salida), el funding no se descontaba, `exit_time` era la hora del proceso y `pnl_pct` era el PnL **bruto** sobre el saldo previo (la pantalla mostraba el USDT neto al lado de un % bruto; Paper usa el neto).
- **Ahora:** se consulta el closed-pnl de esa orden (3 intentos, 2 s entre ellos): neto = `closedPnl` de Bybit (ya descuenta comisiones y funding), `commission` = bruto − neto, `exit_time` = hora del cierre en Bybit. Si no aparece: comisión estimada y `exit_time` = ejecución de la orden (`updatedTime`). `pnl_pct` = neto / saldo previo, también en el camino de posición ya cerrada. Las cifras salen de una sola función (`close_figures`); la auditoría `closed` dice de dónde salieron (`figures`) y, si Bybit informa `openFee`/`closeFee`, separa `fees` y `funding`.
- **Datos:** el único trade Real cerrado recalcula su `pnl_pct` con el neto (la instalación imprime antes y después).
- **Prueba:** `real_close_accounting_test.py` (13 casos; **11 FALLOS** con el código anterior). Mutaciones: `pnl_pct` bruto (3), hora del proceso (2), sin hora de la orden (1), un solo intento (2), funding sin separar (1).
- Instalación de p36 el 09-nov (modo reanudación: una corrida anterior se cortó): regresión 47 en TODO OK; motor en un solo proceso; reiniciado, tick de Paper 200, 0 errores; `main` = `bf4fce0`.

### N-09 — Identidad de configs por id, no por etiqueta (p38)
- **Antes:** la etiqueta «estrategia — símbolo intervalo» se usaba como identidad en tres lugares:
  - `StrategyConfigSync::renameReferences`, al renombrar una config, reasignaba los trades Paper abiertos `WHERE config = X OR strategy = etiqueta_vieja`. Con dos configs de la misma etiqueta (**hay una en producción: «VWAP Tendencia — ETHUSDT H4», #68 y #62**), el trade abierto de una pasaba a la otra; la primera quedaba «sin trade» y podía abrir otro.
  - `StrategyController::destroy` buscaba configs activas con `LIKE 'Nombre%'`: «VWAP» quedaba bloqueada por una variante activa de «VWAP Tendencia», y `%`/`_` del nombre eran comodines.
  - Los filtros de Paper usaban `LIKE 'Nombre%'` (sin separador): «VWAP» mostraba los trades de «VWAP Tendencia». Real ya usaba `' —%'`.
- **Ahora:** `renameReferences` reasigna por nombre solo trades de legado **sin** `paper_strategy_config_id`. `Strategy::hasActivePaper()` compara por el `strategy_id` del backtest (por la etiqueta exacta solo configs de legado sin backtest). `App\Support\StrategyLabel` arma la etiqueta (`compose`) y el patrón de filtro (`likePrefix`: nombre exacto + separador, con `% _ \` escapados), usado por los filtros de Paper y Real y por el borrado.
- El motor Paper ya indexaba sus configs por id (`config_map[cfg['id']]`); la documentación decía `display_name` y se corrigió.
- **Pruebas:** `strategy_label_test.php` (PHP puro, en la regresión: 16 casos; **10 FALLOS** con el código anterior). `strategy_identity_test.php` (Laravel + base real, transacción revertida): dos configs con la misma etiqueta y un trade de cada tipo, con el control del criterio anterior; y una estrategia cuyo nombre es prefijo de otra con config activa.
- Instalación de p37 el 09-nov: regresión 48 en TODO OK; motor reiniciado, tick de Paper 200, 0 errores; `pnl_pct` neto en los 2 trades Real cerrados (#85: −0,9956 → −1,0540; #86: −0,3285 → −0,4020); `main` = `7abfa89`.

### N-10 — Flags booleanos normalizados (p39)
- **Antes:** solo `allow_short`, `close_on_opposite` y `exit_on_opposite` pasaban por `as_flag`. `regime_filter`, `volume_filter`, `macro_trend_filter`, `hour_filter`, `weekend_filter` y `max_duration_profit` tomaban el valor crudo, y `btc_trend_filter` usaba `bool()`. Un `"false"` o `"0"` guardado como texto en los params activaba el filtro en Paper y Real (el backtest no, porque Pydantic convierte). El diagnóstico del 09-nov mostró que hoy todos están guardados como booleanos: es defensa.
- **Ahora:** los 7 flags pasan por `as_flag(valor, default)` en `BaseStrategy.__init__`. `tools/analysis/filter_audit.py` también (usaba `bool()`).
- **Prueba:** `flag_normalization_test.py` (33 casos: los 10 flags con textos falsos, verdaderos y null, más el efecto en los filtros horario, de fin de semana y de BTC; **21 FALLOS** con el código anterior). Mutaciones: un flag sin `as_flag` (4), `bool()` (2), default cambiado (1).
- Instalación de p38 el 09-nov: regresión 49 en TODO OK; Horizon reiniciado; integración contra la base real S1–S5 PASS (reproduce los dos casos con el criterio anterior); `main` = `387d646`.

### CFG-05 — Borrado seguro de un backtest (p40)
- **Antes:** `destroyBacktest` bloqueaba solo con config activa o con trades Real `open`/`pending_open`/`pending_close`, fuera de la transacción. No miraba trades Paper abiertos de configs ya detenidas (siguen gestionándose hasta cerrar) ni trades Real `orphaned` (su reconciliación necesita la config; FK `SET NULL`). No dejaba rastro del borrado.
- **Ahora:** `StrategyConfigSync::deleteBacktest()` (el controlador solo delega). Dentro de la transacción, con las configs bloqueadas, no borra si hay config activa, trade Paper abierto o trade Real en `RealTrade::RECONCILE_STATUSES` (la lista de p34, que incluye `orphaned`). Al borrar: pausa las suscripciones Real activas, deja una fila `deleted` por config en `strategy_config_changes` (fuente `backtest_delete`, parámetros en `old_params`) y borra. Las FK de esa tabla son `ON DELETE SET NULL` (consultado en producción el 09-nov): al borrar, la fila pierde `paper_strategy_config_id` y `backtest_id`; por eso la identidad de lo borrado va en `new_params.deleted` = `{config_id, backtest_id, display_name}`. Las 18 filas de historial que hoy no tienen config son borrados anteriores sin ese dato.
- **Visto de paso:** borrar una **estrategia** borra sus backtests en cascada (FK `ON DELETE CASCADE`) sin pasar por estas reglas; sus configs sobreviven con `backtest_id` nulo y sus trades siguen gestionándose. Queda documentado. La tabla de rutas de `02_TECHNICAL` y `03_AI_CONTEXT` lista un `PaperStrategyConfigController` que ya no existe: se corrige en el parche de documentación.
- **Pruebas:** `backtest_delete_rules_test.php` (PHP puro, en la regresión: 12 casos; **12 FALLOS** con el código anterior). `backtest_delete_test.php` (Laravel + base real, transacción revertida): trade Paper abierto, Real `orphaned` y config activa bloquean (con el control del criterio anterior); sin nada vivo borra, pausa suscripciones y audita.
- **Primer intento (p40) revertido por su propia prueba de integración:** la prueba buscaba la fila `deleted` por `paper_strategy_config_id`, que la FK `SET NULL` deja nulo al borrar. El instalador revirtió todo (`main` siguió en `bd904e9`). Corregido en **p40b** (lápida en `new_params`).
- Instalación de p39 el 09-nov: regresión 50 en TODO OK; motor reiniciado, tick de Paper 200, 0 errores; `main` = `bd904e9`.

### N-12, N-14, N-15 — Endurecimiento del motor (p41)
- **N-12 (antes):** el middleware de `main.py` comparaba `request.headers.get(...) != os.getenv('INTERNAL_API_KEY')`. Sin la variable y sin la cabecera daba `None == None` y el pedido pasaba. La exposición es baja (el motor solo escucha en 127.0.0.1), pero el criterio fallaba abierto. **Ahora:** `api/internal_auth.py` (`key_ok`, `hmac.compare_digest`); sin clave configurada, todo salvo `/health` recibe 503 y queda un CRITICAL al arrancar; con clave, cabecera ausente, vacía o distinta → 401. En producción la clave está definida (diagnóstico del 09-nov), así que no cambia nada en operación.
- **N-14 (antes):** `/collector/add-symbol` aceptaba cualquier texto como intervalo o símbolo y contaba `INSERT 0 0` (ya existía) como insertado. **Ahora:** intervalos de `request_rules.json` (la misma lista que el backtest y Laravel), sin repetir; símbolo normalizado a mayúsculas y `^[A-Z0-9]{2,20}$`; `inserted` = filas nuevas. Los errores son 400 con texto, que Laravel muestra tal cual.
- **N-15 (antes):** `/collector/backfill` e `/collector/invalidate` leían una fecha sin zona con la zona del proceso. El servidor está en UTC (diagnóstico del 09-nov), así que no había error en producción. **Ahora:** `utc_datetime()`: sin zona = UTC; con zona, convertida.
- **Visto de paso:** `/collector/invalidate` borra un rango de `ohlcv_data` (con `confirm=True`). Junto con la recarga, es la otra excepción a «el collector nunca borra»; entra en la decisión de N-11.
- **Entorno local:** se instaló `fastapi==0.115.0`, la versión del servidor (había 0.162 y la app no arrancaba con `add_event_handler`).
- **Prueba:** `engine_hardening_test.py` (18 casos, con la app completa vía `TestClient` y la zona del proceso en Bogotá; con el código anterior, 8 FALLOS y luego se corta porque `utc_datetime` no existe). Mutaciones: sin el 503 (2), vacío == vacío pasa (1), contar `INSERT 0 0` (1), fecha sin zona en la zona del proceso (2).
- Instalación de p40b el 10-nov: regresión 51 en TODO OK; Horizon reiniciado; integración contra la base real 10/10 PASS (incluye la lápida en `new_params`); `main` = `474c162`.

### N-04 — «Lista para Paper» con compuerta de calidad (p42)
- **Antes:** `ready_for_paper` = `passed` = solo métricas. Un backtest con slippage 0, comisión menor que la real, sin funding o con huecos en las velas principales podía salir «Aprobada». El efecto práctico era acotado: `passed`/`ready_for_paper` no habilita ni bloquea nada en la aplicación; solo se ve en la celda «Aprobada» del Excel exportado.
- **Ahora:** `data_quality_issues()` lista las condiciones **optimistas**: slippage 0, comisión < 0,055 % (taker de Bybit), funding no disponible y avisos de cobertura o huecos de las velas principales (`BacktestData.data_problems`). `evaluate_for_paper(metrics, calidad)` devuelve `passed` (métricas, sin cambios), `quality_ok`, `quality_reasons` y `ready_for_paper` = las dos. Los motivos de calidad van también en `pass_reasons` («Calidad: …»). El Excel muestra «Aprobada» con `ready_for_paper` (resultados anteriores: `passed`). Las condiciones pesimistas no bloquean.
- **Prueba:** `quality_gate_test.py` (15 casos: la función y `/backtest/run` completo con datos sintéticos; **13 FALLOS** con el código anterior). Mutaciones: `ready` ignora la calidad (1), sin revisar funding (3), sin pasar los huecos (3), comisión solo si es 0 (2).
- La sección de `/backtest/run` de `02_TECHNICAL` describe todavía un `WalkForwardValidator` que ya no se usa: se marcó como histórica y se reescribe en el parche de documentación.
- Instalación de p41 el 10-nov: regresión 52 en TODO OK; motor reiniciado, tick de Paper 200 (confirma que Laravel envía la clave interna), 0 errores; `main` = `b64b4ce`.

### Decisiones del dueño (10-nov)
- **N-03: (a)** corregir ya la atribución de los tramos, aparte de Fase 12.
- **N-11: (a)** el collector puede borrar solo en la recarga y la invalidación explícitas, con re-verificación y registro de lo borrado; el Prompt rector se actualiza en consecuencia.

### N-03 — Trades que cruzan el corte en/fuera de muestra (p43)
- **Antes:** `segment_stats` asignaba cada trade por `entry_time`: uno que abría antes del corte y cerraba después contaba **entero** en el tramo de elección, aunque su resultado dependiera de precios posteriores al corte. Además, la simulación es continua: el PnL del último tramo venía en USDT con el tamaño del saldo ya ganado (o perdido) en los primeros 2/3, y su retorno se dividía por el capital inicial.
- **Ahora:** en el tramo de elección cuentan los trades que abren **y cierran** antes del corte; los que cruzan no cuentan en ninguno y se informan en `cross` (en `seg_view` y `seg_sum`, que guarda la búsqueda). En el último tramo (`last=True`) cuentan todos los que abren en él, incluido el cierre `end_of_data`. El PnL de cada trade en los tramos es `pnl_pct × INITIAL`; PF y drawdown de los tramos salen de ese PnL. Las métricas del periodo completo (estrellas, `/backtest/run`) no cambian.
- **Efecto:** las búsquedas nuevas pueden aceptar o rechazar distinto en el borde; las guardadas no se recalculan. La pantalla de resultados no muestra `cross` todavía (cambiar la vista requiere tu autorización y un mockup).
- **Prueba:** `is_oos_attribution_test.py` (11 casos, incluidos los bordes «cierra justo en el corte» y «abre justo en el corte»; con el código anterior, **8 FALLOS** y se corta). Mutaciones: sin llevar al capital inicial (2), el último tramo también corta (4), el que cruza suma igual (3). `param_search_v3_test` sigue en TODO OK.
- Instalación de p42 el 10-nov: la salida recibida fue la de una segunda corrida («YA APLICADO»); verificado después: `main` = `origin/main` = `c193ee3`.

### N-11 — Cuándo y cómo borra el collector (p44, opción a)
- **Antes:** el Prompt rector decía «el collector nunca borra», pero había dos caminos que borraban velas: la recarga (sobrantes que Bybit ya no tiene, tras re-verificar) y `/collector/invalidate` (un rango, con `confirm=True`). La recarga borraba en lotes de 1.000 **confirmados uno por uno**: una cancelación a mitad dejaba la mitad borrada y el mensaje decía «no se eliminó nada». Ninguno dejaba registro de lo borrado.
- **Ahora:** una sola puerta, `collectors/deletion_log.delete_bars()`, con orígenes `reload` e `invalidate` únicamente. Lee las velas (o, con más de 50.000, su rango) y las borra con un `DELETE` simple, todo en **una transacción** junto con su registro en `ohlcv_deletions` (origen, motivo, cantidad, rango y las velas, para restaurarlas). Una cancelación o un error revierte todo. El mensaje de la recarga cortada dice lo que de verdad pasó. `ohlcv_data` es una hypertable comprimida: el diseño evita `DELETE … RETURNING` sobre chunks comprimidos.
- `/collector/invalidate` recibe las fechas como instantes UTC con zona: `ohlcv_data.time` es `timestamptz`. Corrige el comentario de p41, que la llamaba «timestamp» y pasaba la fecha sin zona.
- **Migración:** `database/sql-migrations/2026_11_10_01_ohlcv_deletions.up.sql` (idempotente; `.down.sql` la quita). La aplica el instalador antes de reiniciar el motor.
- **Prueba:** `collector_deletion_test.py` (14 casos, con la base en memoria de `collector_reload_test`, que ahora tiene transacción con rollback real). Con el código anterior, **6 FALLOS**: un corte en el 2.º lote dejó **1.200 de 1.500** velas borradas y sin registro. Mutaciones: sin transacción (2), sin registro (5), cualquier origen (1), guardar siempre las velas (1).
- Instalación de p43 el 10-nov: regresión 54 en TODO OK; motor reiniciado, tick de Paper 200, 0 errores; `main` = `352ca33`.

### N-08 — Tipos del JSON de la estrategia (p45)
- **Antes:** el JSON editado de la estrategia (`strategy_config_override`) solo se revisaba como JSON válido y se fusionaba (F-05). Un `"20"` en texto donde la estrategia espera un número, o un `"false"` en texto donde espera un booleano, llegaba tal cual al motor. La validación F-03 cubre solo los campos del formulario.
- **Ahora:** `BacktestPayload::configOverrideError(base, override)`, antes de `mergeConfig`. Cada clave que la estrategia ya tiene en su config guardada debe conservar el tipo, en profundidad (número finito, booleano, texto, lista con el tipo de su primer elemento, objeto), y el error nombra la ruta (`rsi.levels[1]`). Las claves nuevas se siguen aceptando (F-05: el código de la estrategia puede leer parámetros que no están en su config por defecto); `null` en la base admite cualquier valor.
- La instalación lista, solo como información, las estrategias que guardan números como texto en su config (el formulario los reenviaría como número y serían rechazados).
- **Prueba:** `strategy_config_types_test.php` (PHP puro, en la regresión: 14 casos; **14 FALLOS** con el código anterior). Mutaciones: sin revisar booleanos (2), aceptar números en texto (3), no bajar a objetos anidados (2). `config_merge_test.php` (F-05) sigue en TODO OK.
- Instalación de p44 el 10-nov: regresión 55 en TODO OK; migración `ohlcv_deletions` aplicada (12 columnas); motor reiniciado, tick de Paper 200, 0 errores; `main` = `c45cd42`.

### Cierre del ciclo y documentación (p46)
- **Resultado del 3.er ciclo (09–10 nov):** 16 hallazgos nuevos validados contra el código y en la base: 15 corregidos (p33–p45, uno por parche, cada uno con prueba antes/después, mutaciones y regresión) y N-13 cerrado por análisis. Las decisiones del dueño fueron N-03 (a) y N-11 (a). Un parche (p40) lo revirtió su propia prueba de integración y salió corregido como p40b. Regresión: de 43 (p32) a **56** (45 Python + 11 PHP), más 4 pruebas de integración contra la base real.
- **Documentación:** `CERTIFICACION_AUDITORIA.md` reescrita (70 hallazgos: los 54 originales clasificados, sin «falta el texto», + N-01 a N-16 con parche, commit y prueba); `PENDIENTES_AUDITORIA.md` pasa a ser la lista vigente; `PROMPT_MAESTRO.md` → **V7.3** (fuentes únicas nuevas, motor con 1 worker obligatorio, pruebas de integración en la instalación, lecciones); `FASE12` revisado; `README` (pruebas nuevas, regresión 45 + 11, documentos de auditoría, volcado del esquema desactualizado); `02_TECHNICAL` y `03_AI_CONTEXT` sin el `PaperStrategyConfigController` retirado.
- Instalación de p45 el 10-nov: regresión 56 en TODO OK; Horizon reiniciado (6 procesos); ninguna estrategia guarda números como texto en su config; `main` = `d22b684`.
- Instalación de p46 el 10-nov: regresión 56 en TODO OK; solo documentación, sin reinicios; `main` = `a0fa1a3`. Proyecto «Ruben Castillo» en claude.ai actualizado (certificación, pendientes, Fase 12, Prompt V7.3; V7.2 retirada).
- **Resultados para el auditor (p47):** `docs/RESULTADOS_CICLO_07NOV.md` (método, diagnóstico en producción, evidencia por hallazgo: fallos antes del fix, mutaciones, integración y commit instalado; desviaciones).

## 2026-11-09 (Bogotá) — /trading caía con error 500: `[]->firstWhere()` en la vista

### Resumen para el dueño
- **Síntoma (09-nov):** `GET /trading` → «Call to a member function firstWhere() on array» en `resources/views/trading/index.blade.php:229`.
- **Causa:** en las líneas 230 (trades abiertos) y 346 (trades cerrados) la etiqueta DEMO/REAL de la cuenta usaba `[]->firstWhere('id', $trade->broker_account_id)`, un método sobre un array literal, que es un error fatal en PHP 8. Lo dejó una edición anterior: el controlador conserva cuatro líneas vacías en el arreglo de la vista. Solo se ejecuta **dentro del bucle de trades de Real**: con 0 trades nunca falló (lectura del 05-nov: 0 trades de Real); con el primer trade de la cuenta 11 la página se cayó.
- **Corrección:** las dos líneas usan `$filterOptions['accounts']`, las cuentas del usuario (`id, label, account_type, broker`) que el controlador ya entrega y la vista ya usa en el filtro. **Sin cambio visual**: la etiqueta vuelve a mostrar el tipo real de la cuenta.
- **Prevención:** `tests/Forensic/blade_static_test.php` revisa **todas** las vistas (58) buscando métodos sobre `[]` o `null` literal, que `php -l` no detecta, y entra en la regresión.

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `resources/views/trading/index.blade.php` (2 líneas); `tests/Forensic/blade_static_test.php` (nuevo) | La prueba nueva da 3 PASS; con la vista anterior, **2 FALLOS** (las dos líneas). Expresión regular comprobada: marca `[]->x(` y `null->x(`, no `null?->x(`. `view:cache` en la instalación. Regresión en TODO OK |

### Cambios fuera de git
- Instalado con **p32** el 09-nov: regresión 43 en TODO OK; cachés de Laravel limpiadas como `tr2`; Horizon reiniciado; motor **no** reiniciado (sin cambios de Python). `main` subido (`cea6472..1e867d5`). El dueño confirmó que `/trading` carga con los trades de la cuenta 11.

---

## 2026-11-06 (Bogotá) — Cierre de la sesión de fixes: certificación para el auditor y opciones de la fase 12

### Resumen para el dueño
- **Fixes 1 a 11 de la auditoría del 05-nov: instalados** (p19 a p29). Regresión: 36 Python + 6 PHP en TODO OK en el servidor.
- **`docs/CERTIFICACION_AUDITORIA.md`:** los 54 hallazgos (49 de la 1.ª auditoría + 5 nuevos) con estado, parche, prueba y sección de la bitácora, para que el auditor los certifique uno por uno: 35 corregidos, 8 por diseño o documentados, 2 cerrados por datos, NUEVO-04/05 en la fase 12. **Faltan 7 textos** (REAL-05, CFG-01, 02, 06–09): no están transcritos en el repositorio; con su texto se verifican como el resto.
- **`docs/FASE12_ESTADISTICA.md`:** opciones con costo y efecto para holdout (NUEVO-04), cartera (NUEVO-05), walk forward, drawdown flotante y tamaño con costos. Orden recomendado: drawdown flotante → tres tramos → costos en el tamaño (toca Real) → cartera → renombrar el walk forward. **Nada se programa sin la elección del dueño.**
- **Pendiente del dueño:** la corrida del comparador (p28) sobre las configs activas de Paper; y la propuesta de Horizon sin root (`PENDIENTES_AUDITORIA.md`).

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `docs/CERTIFICACION_AUDITORIA.md`, `docs/FASE12_ESTADISTICA.md` (nuevos); bitácora y pendientes al día | Solo documentación. Números de parche verificados contra la bitácora (donde no hay número registrado dice «ver bitácora»). Totales cuadran (54). Regresión en TODO OK |

### Cambios fuera de git
- Instalado con **p30** el 06-nov (solo documentación, 4 archivos; sin reinicios): regresión 42 en TODO OK; `main` subido (`291da9b..fcea3f5`). La actualización del resto de la documentación (README, `PROMPT_MAESTRO` V7.2, 01/02/03, «Próxima sesión») va en **p31**.
- Instalado con **p31** el 06-nov (solo documentación, 6 archivos): regresión 42 en TODO OK; `main` subido (`fcea3f5..cea6472`).
- Copias en el proyecto «Ruben Castillo» de claude.ai: `claude/PROMPT_MAESTRO_V7.2.md`, `claude/CERTIFICACION_AUDITORIA.md`, `claude/FASE12_ESTADISTICA.md`, `claude/PENDIENTES_AUDITORIA.md`. Las instrucciones del proyecto se reemplazan a mano por el contenido de `PROMPT_MAESTRO` V7.2.

---

## 2026-11-06 (Bogotá) — Formulario: JSON editado se fusiona (F-05); F-02 y F-04 cerrados (stepped sin pasos se rechaza)

### Resumen para el dueño
- **F-05 (auditoría del 05-nov).** El JSON de la estrategia editado en el formulario **reemplazaba** toda la configuración: una clave omitida se perdía. **Lectura (06-nov):** 0 de 28 backtests usaron JSON editado (ni parcial ni completo), así que el defecto existía pero nunca afectó nada.
  - **Ahora (el dueño eligió fusionar):** `BacktestPayload::mergeConfig()` fusiona el JSON sobre la config de la estrategia por **clave de primer nivel**. Lo omitido se conserva; una lista u objeto escrito se reemplaza entero (predecible). Un JSON inválido sigue rechazándose antes. El backtest guarda la config completa resultante.
- **F-02 (intervalo 30m).** El selector **no usa** la lista de etiquetas: muestra `CollectorConfig::activeIntervals()`, que hoy son 1, 5, 15, 60, 120, 240 y D. **30m no aparece**: cerrado por datos. Desde p27 un 30 enviado a mano se rechaza con un error claro. La etiqueta `'30' => '30m'` queda sin efecto.
- **F-04 (trailing escalonado).** El modo `stepped` necesita `trailing_steps` y **ninguna de las 6 estrategias los tiene**: agregarlo al selector crearía un modo que no hace nada. **Cerrado por diseño (decisión del dueño)**, con una regla en `request_rules.json` que aplican Laravel y Python: `stepped` sin pasos (en el payload o en el JSON) se rechaza con «El trailing escalonado necesita pasos (trailing_steps) en el JSON de la estrategia: sin pasos no hace nada.». Si un día se quiere usar, se diseña su editor de pasos con maqueta.
- **La vista no cambia.**

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `app/Services/BacktestPayload.php` (`mergeConfig()`, regla `requires_when`); `BacktestingController.php` (fusiona); `backtesting/request_rules.json` y `.py` (regla de pasos) | `tests/Forensic/config_merge_test.php` (8 casos: parcial conserva, clave nueva, lista y objeto se reemplazan enteros, completo = igual, sin config, el controlador fusiona, JSON inválido se rechaza antes) y `request_rules_test.py` (+5 casos: stepped sin pasos, con pasos en payload o JSON, listas vacías). Antes del cambio: **3 + 2 FALLOS**. 7 mutaciones detectadas (una tras agregar el caso de pasos vacíos en el JSON). Regresión en TODO OK |

### Cambios fuera de git
- **p29, primera corrida cortada** (06-nov ~20:46 UTC): el diff se aplicó pero el pegado no llegó completo; no corrieron las pruebas, los reinicios ni el commit (HEAD seguía en `56e80bc` con 8 archivos modificados; el PHP nuevo ya respondía en la web sin regresión). Se completó con el instalador regenerado en **modo «aplicado sin terminar»**: regresión 42 en TODO OK, cachés de Laravel como `tr2`, autoload OK, Horizon reiniciado (8 procesos), motor reiniciado, tick de Paper `200`, 0 errores en `engine.log`, `main` subido (`56e80bc..291da9b`).

### Lecciones (instalación)
- Un pegado largo puede llegar incompleto. El md5 protege lo que se **escribe**, pero una corrida puede cortarse **después** de aplicar. Los instaladores detectan ahora «aplicado sin terminar» (md5 final + HEAD todavía en el commit anterior): no reaplican ni pisan los respaldos y siguen con pruebas, reinicios y commit (probado en el simulador en los dos modos).
- La salida esperada se escribe sin bloque de código: un bloque parece un comando y llegó a pegarse en la terminal (sin efecto: «command not found»).

---

## 2026-11-06 (Bogotá) — Comparador Paper vs backtest rehecho: paridad de eventos por config (BP-06)

### Resumen para el dueño
- **Auditoría del 05-nov.** `tools/analysis/compare_paper_vs_backtest.py` no servía para certificar las configs actuales:
  - fechas por defecto invertidas (16-oct → 15-oct: rango vacío);
  - solo conocía clases viejas (falla con `DynamicStrategy`, que son todas);
  - no mandaba `strategy_code`;
  - `int('D')` se caía;
  - buscaba los trades de Paper por **nombre**;
  - comparaba el **PnL absoluto**, que no es comparable (Paper dimensiona con saldo fijo y el backtest con el acumulado);
  - no conocía `end_of_data`;
  - no comparaba la hora de salida.
- **Ahora (herramienta de línea de comandos, no la usa la pantalla):** `--config <id>`.
  - Usa los **parámetros congelados** del snapshot de los trades del rango (con `strategy_code`); si la config cambió dentro del rango, avisa.
  - Fechas por defecto: del primer trade de Paper a hoy.
  - Empareja por **(lado, vela de entrada)** y compara motivo, **hora exacta de salida** (tolerancia de 5 min solo en `time_exit`, que Paper ejecuta en el tick siguiente), Δ de precios (≤ 0,3 %) y **PnL %**.
  - Paper abierta frente a `end_of_data` = «abierta», no divergencia.
  - Código de salida 0/1/2 y `--json-out`.
- **Criterio acordado** (`PENDIENTES_AUDITORIA.md` §3.5): paridad de reglas y eventos, no de PnL.

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `tools/analysis/compare_paper_vs_backtest.py` (reescrito, funciones puras + E/S separada) | `tests/Forensic/compare_tool_test.py`: 25 casos en PASS (emparejamiento por lado y vela, motivo y hora distintos, tolerancia de `time_exit`, abierta vs `end_of_data`, lados distintos no se emparejan, resumen, velas `D` y 240 alineadas a 00:00 UTC, payload con `strategy_code` y `strategy_config` del snapshot, fechas por defecto, cambio de snapshot, `main()` de punta a punta con códigos 0/1/2, sin PnL absoluto; **con salidas reales de Paper simulado y del motor: 34 de 34 iguales, 0 divergencias**). Antes del cambio: FALLA. 8 mutaciones detectadas. Regresión en TODO OK |

### Cambios fuera de git
- Instalado con **p28** el 06-nov: regresión 41 en TODO OK; motor reiniciado; tick de Paper `200`; 0 errores en `engine.log`; `main` subido (`8c1ac16..56e80bc`). La corrida del comparador sobre las configs reales queda pendiente del dueño (comando en la sesión; resultado a registrar aquí).

---

## 2026-11-06 (Bogotá) — Validación de los parámetros del backtest, mismas reglas en Laravel y Python (F-03)

### Resumen para el dueño
- **Auditoría del 05-nov.** Se aceptaban valores imposibles: riesgo, SL, TP, comisión o saldo negativos, y modos desconocidos. El controlador solo validaba el slippage y el trailing fijo mínimo; `BacktestRequest` no tenía rangos.
- **Criterio:** se rechaza lo **imposible** (precio ≤ 0, porcentajes fuera de rango, modos o intervalos que no existen), no lo imprudente. `be_pct = 99` («sin break-even», convención de la búsqueda) sigue siendo válido.
- **Lectura real (06-nov):** todos los valores guardados (configs Paper, 28 backtests, snapshots de trades, estrategias) caen dentro de los rangos; 0 con ADX lateral > tendencia. **Nada guardado se rechaza.**
- **Ahora:**
  - **Una sola fuente de reglas:** `python-engine/backtesting/request_rules.json` (rangos, enteros, opcionales, modos, intervalos del motor y la regla cruzada ADX lateral ≤ tendencia).
  - **Laravel** (`BacktestPayload::validate`, en el controlador antes de llamar a Python, para la pantalla y el backtest desde la búsqueda) devuelve el primer error en español, p. ej. «Riesgo por operación (%): debe ser mayor que 0 y menor o igual que 100 (recibido: -1).». Meses: entero entre 1 y 60.
  - **Python** (`BacktestRequest`, `model_validator`) aplica las mismas reglas como última defensa para cualquier llamador (422).
- **Parte de motor de F-02:** el intervalo 30 (que muestra la pantalla) ahora da un error claro en vez de convertirse en 60 sin aviso. Quitarlo de la vista queda para F-02, con maqueta.

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `backtesting/request_rules.json` y `request_rules.py` (nuevos); `api/v1/backtest.py` (validador); `app/Services/BacktestPayload.php` (`validate()`); `BacktestingController.php` (valida cada payload y los meses) | `tests/Forensic/request_rules_test.py`: 50 casos en PASS. La **misma tabla** pasa por Python y por Laravel (`php`), con 44 casos de aceptar o rechazar en los límites, NaN, infinito, enteros, opcionales, modos, intervalo 30 y numérico, y ADX cruzado; mensaje exacto en español; **valores guardados en producción aceptados**; defaults válidos; el controlador valida antes de llamar a Python. Antes del cambio: **47 FALLOS**. 8 mutaciones detectadas (dos casos agregados tras mutaciones no detectadas: intervalo numérico y saldo infinito). Regresión en TODO OK |

### Cambios fuera de git
- Instalado con **p27** el 06-nov: regresión 40 en TODO OK; `php -l`; cachés de Laravel como `tr2`; autoload de `App\Services\BacktestPayload` OK; Horizon reiniciado con `systemctl` (6 procesos); motor reiniciado; tick de Paper `200`; 0 errores en `engine.log`; `main` subido (`e9951b2..8c1ac16`).

---

## 2026-11-06 (Bogotá) — Funding de Bybit al día en la reparación diaria y aviso si se atrasa (C-12)

### Resumen para el dueño
- **Auditoría (03-nov y 05-nov).** El funding de Bybit solo se descargaba a demanda (backtest y cierre de Paper). Lectura del 03-nov: atraso entre 9 h y **6 d 21 h** según la moneda. El backtest avisa en pantalla si falta; Paper solo deja log; Real no depende (usa `closedPnl` de Bybit).
- **Ahora (plan de §3.7, la opción más liviana):**
  - La reparación diaria de las 04:00 (`cli/collector_repair.py`, cola research) pone al día el funding de cada moneda activa del collector **desde lo ya cubierto** (`load_funding`, ~1 consulta por moneda), **antes** de la auditoría histórica. El resultado trae `funding`: por moneda, cobertura, atraso en horas y error.
  - Un fallo de Bybit o una excepción en una moneda se informa y no frena las demás ni la reparación.
  - Una moneda con más de **30 h** sin cubrir (`FUNDING_STALE_HOURS`) abre el aviso **«Funding atrasado: N moneda(s)»** en la campana (`SystemAlerts`, incidente `funding_stale`), que se **cierra solo** al ponerse al día. La simulación (`--dry-run`) y la validación sin reparación no tocan el aviso.
  - Paper sin cambios.
- **En la instalación:** una corrida del refresco deja las monedas activas al día.

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `cli/collector_repair.py` (`refresh_funding()`, paso en `run()`, línea FUNDING en la salida); `app/Services/SystemAlerts.php` (incidente `funding_stale`) | `tests/Forensic/funding_refresh_test.py` (12 casos: desde `covered_to` hasta ahora, al día sin errores, fallo y excepción no frenan, atraso 165 h, sin cobertura desde 2024-06-01 y `lag None`, dry-run, `--solo`, integrado en `run()` **antes de la auditoría**, umbral 30 h) y `tests/Forensic/funding_alert_test.php` (7 casos: abre con monedas, horas, umbral y errores; «sin datos»; se resuelve; sin sección o simulación no toca; el resto no cambia). Antes del cambio: **1 + 4 FALLOS**. 8 mutaciones detectadas. Regresión en TODO OK |

### Cambios fuera de git
- Instalado con **p26** el 06-nov: regresión 39 en TODO OK; `php -l`; cachés de Laravel como `tr2`; **Horizon reiniciado con `systemctl`** (7 procesos); corrida inicial del funding: **12 monedas, 0 errores, ninguna atrasada**; motor reiniciado; tick de Paper `200`; 0 errores en `engine.log`; `main` subido (`247fd27..e9951b2`).

---

## 2026-11-06 (Bogotá) — Snapshot sin strategy_code: se usa el código de la config viva (BP-07)

### Resumen para el dueño
- **Auditoría del 05-nov.** Si el `config_snapshot` de un trade abierto no traía `strategy_code`, `build_strategy` fallaba:
  - **Paper** saltaba la posición en cada ciclo: **sin SL/TP**.
  - **Real** saltaba la gestión del bot (break-even, trailing, volatilidad, duración); el SL/TP de Bybit seguía activo.
- **Lectura real (06-nov):** 0 trades de Paper o Real con snapshot sin código, 0 sin snapshot, 0 configs sin código y 0 apariciones del error en todos los logs. **Riesgo teórico hoy.** El dueño eligió la defensa barata.
- **Ahora:**
  - Si al snapshot le falta el código (o está en blanco), se toma **solo el código** de la config viva (Paper: la config activa del trade; Real: la de la suscripción, nueva columna `live_strategy_code` en las dos consultas de trades abiertos).
  - Los parámetros siguen siendo los **congelados**, y queda un `WARNING` en `engine.log`.
  - Sin config viva, el error de siempre.
  - Un snapshot con código usa el suyo.

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `trading/paper_trader.py` (`_trade_params`); `trading/real_trader.py` (`_trade_strategy`, `live_strategy_code`) | `tests/Forensic/snapshot_code_test.py`: 11 casos en PASS (Paper cierra por SL con los parámetros congelados, sin el slippage de la config viva; aviso; sin config viva igual que antes; snapshot con código usa el suyo; código en blanco = faltante; Real construye la estrategia con `sl_pct` congelado; aviso; sin código vivo, `None`; las dos consultas traen la columna). Antes del cambio: **8 FALLOS**. 6 mutaciones detectadas. Regresión en TODO OK |

### Cambios fuera de git
- Instalado con **p25** el 06-nov: regresión 37 en TODO OK; motor reiniciado; tick de Paper `200`; 0 errores en `engine.log`; `main` subido (`c2e29ca..247fd27`).

---

## 2026-11-06 (Bogotá) — Backtest: la hora de salida es la del evento (NUEVO-02)

### Resumen para el dueño
- **Auditoría del 05-nov.** Con 1m, una salida por SL/TP/trailing se guardaba con la **apertura de la vela grande** (en H4, un SL a las 03:47 quedaba a las 00:00), aunque el motor ya conocía el minuto (`m0`, que usaba para el funding). Desde p19 Paper guarda el minuto del evento, así que backtest y Paper tenían horas distintas para la misma salida.
- **Ahora:** `exit_time = inicio de exit_span`, la misma fuente que el funding:
  - con 1m, el minuto que disparó la salida;
  - salidas al cierre (tiempo máximo, volatilidad), el cierre de la vela (sin cambios);
  - sin 1m o con la vela incompleta (NUEVO-01), la apertura de la vela, momento desconocido, igual que Paper (sin cambios).
- El minuto del 1m venía **sin zona horaria**; ahora se guarda en UTC, como `entry_time` y el resto de las salidas.
- **Ninguna métrica cambia.** Solo el Sharpe usa `exit_time` (PnL por día UTC), y el minuto cae siempre en el día de su vela. Walk forward, desglose mensual y el corte 2/3 de la búsqueda usan `entry_time`. Cambia la hora que se muestra y se exporta, y el comparador (BP-06) puede comparar horas exactas.

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `backtesting/engine.py` (`exit_time = exit_span[0]`, en UTC); `engine_speed_parity_test.py` (la referencia V3 guarda la vela: se acepta el minuto solo dentro de esa vela; **11.027 salidas** pasan al minuto); `minute_coverage_test.py` (TP por 1m en su minuto); `signal_reuse_test.py` (la paridad Paper vs motor ahora exige **la misma hora exacta**) | `tests/Forensic/exit_time_test.py`: 8 casos en PASS (SL y TP con 1m en su minuto, UTC, sin 1m y respaldo = apertura, salida al cierre = cierre, **métricas idénticas** a las calculadas con la hora de la vela, minuto dentro de su vela). Antes del cambio: **2 FALLOS** (los de 1m). 3 mutaciones detectadas (una cuarta resultó equivalente y se simplificó el código). Regresión en TODO OK |

### Cambios fuera de git
- Instalado con **p24** el 06-nov: regresión 36 en TODO OK; motor reiniciado; tick de Paper `200`; 0 errores en `engine.log`; `main` subido (`2ebbbd2..c2e29ca`).

---

## 2026-11-06 (Bogotá) — La protección por volatilidad del JSON ya no se pisa con valores por defecto (F-01)

### Resumen para el dueño
- **Auditoría del 05-nov.** El formulario de Backtesting no tiene campos de volatilidad, pero `BacktestingController` mandaba **siempre** `volatility_protection_mode = null`, `×2.5` y `1.0 %`. Python toma como «enviado» todo lo que llega (`exclude_unset`), así que esos valores **pisaban el JSON de la estrategia**. Ese payload se guarda como `config_params` y con él se implementan las configs de Paper/Real, así que el defecto se propagaba.
- **La búsqueda imitaba el defecto a propósito:** `param_search.py` (`UI_FIXED`: «lo que la pantalla envía siempre») y `BacktestFromSearch` (`'none'`).
- **Lectura real (06-nov):** 0 de 6 estrategias con volatilidad en su JSON; 0 de 28 backtests guardados con el JSON pisado; 0 configs de Paper afectadas; 0 con volatilidad activa. **El defecto nunca afectó un resultado.**
- **Ahora:**
  - `App\Services\BacktestPayload::volatility()` manda la volatilidad **solo si vino en el request**; `'none'` = apagada explícita. Si no vino, manda el JSON.
  - La búsqueda (`UI_FIXED = {}`) y `BacktestFromSearch` dejan de forzarla: la pantalla, la búsqueda y el backtest lanzado desde la búsqueda la tratan igual.
- **Sin cambios visibles hoy**, porque ninguna estrategia la define. Si una la define en su JSON, se respeta en todos lados.
- **Instalación:** cambia PHP, así que se agregan `php -l`, cachés de Laravel limpiadas **como el dueño de `storage/`** (no root), verificación del autoload de la clase nueva y `horizon:terminate` (solo sin búsquedas activas) para que los workers carguen el código nuevo.

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `app/Services/BacktestPayload.php` (nuevo); `BacktestingController.php` (sin defaults de volatilidad); `BacktestFromSearch.php` (sin `'none'`); `cli/param_search.py` (`UI_FIXED = {}`) | `tests/Forensic/backtest_payload_volatility_test.php` (10 casos: sin campos no se envía nada, `'none'` = null, valores enviados viajan, vacíos = no enviados, el controlador usa el servicio sin defaults, el formulario de la búsqueda no trae volatilidad) y `tests/Forensic/volatility_json_test.py` (6 casos: pantalla sin campos → JSON, `'none'` apaga, enviado pisa, sin JSON → apagada, **la búsqueda respeta el JSON**). Antes del cambio: **4 + 2 FALLOS**. 6 mutaciones detectadas. Regresión en TODO OK |

### Cambios fuera de git
- Instalado con **p23** el 06-nov: regresión 35 en TODO OK; `php -l`; cachés de Laravel (config/route/view) limpiadas como `tr2`; autoload de `App\Services\BacktestPayload` OK; **Horizon NO se reinició**: `trading2-horizon` corre como **root** y `horizon:terminate` lanzado como `tr2` no pudo enviarle la señal, sin mostrar error (`ActiveEnterTimestamp` seguía en 03-nov 20:19). Se reinició a mano el 06-nov **18:45:22 UTC** con `systemctl restart trading2-horizon`, sin búsquedas activas (6 procesos). Mientras tanto, el único efecto posible fue que un backtest lanzado desde la búsqueda siguiera forzando `'none'`, sin impacto: ninguna estrategia usa volatilidad. Desde p25 el instalador usa `systemctl restart` y verifica que cambie la hora de arranque; motor reiniciado; tick de Paper `200`; 0 errores en `engine.log`; `main` subido (`eec81a5..2ebbbd2`).

---

## 2026-11-06 (Bogotá) — Backtest: la posición abierta al final del rango se cierra con end_of_data (BP-04)

### Resumen para el dueño
- **Auditoría del 05-nov.** Si al terminar el rango quedaba una posición abierta, el motor calculaba las métricas sin ella: no aparecía en trades, balance ni métricas. Si iba perdiendo, el backtest y cada combinación de la búsqueda salían mejor de lo real. Reproducido: con el código anterior el trade desaparece (9 fallos de la prueba nueva). En la batería sintética de paridad del motor ocurre en **27 resultados**.
- **Ahora (opción a, elegida por el dueño):**
  - Se cierra al **cierre de la última vela**, con motivo `end_of_data`, slippage en contra, comisión y funding hasta ese cierre, como cualquier salida.
  - Cuenta en trades, balance, curva de capital y métricas. El resultado trae `closed_at_end`.
  - La pantalla avisa: «1 posición seguía abierta al final del rango: se cerró al último cierre (motivo end_of_data…)».
- **Búsqueda de parámetros:** usa el mismo motor, así que ahora también ve ese trade. Las búsquedas ya guardadas no cambian; las nuevas pueden diferir en el último trade de cada combinación.
- **Paper/Real:** no cambian. Ahí la posición sigue viva y la cierran sus reglas. Las pruebas de paridad Paper/Real vs motor comparan sin ese último trade del motor.

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `backtesting/engine.py` (cierre `end_of_data`, `closed_at_end`); `api/v1/backtest.py` (aviso); `engine_speed_parity_test.py` (la referencia V3 congelada descarta la posición: se compara sin ese único último trade, con las métricas recalculadas, y se exige que aparezca); `paper_opposite_test.py` y `real_opposite_test.py` (paridad sin el `end_of_data` del motor) | `tests/Forensic/end_of_data_test.py`: 13 casos en PASS (long y short con slippage del lado correcto, `exit_time` = cierre de la última vela, comisión de entrada y salida, `bars_open`, métricas y equity, funding del tramo abierto, sin posición al final no cambia nada, entrada en la última vela, reversa + short abierto, aviso y trade en `/backtest/run`). Antes del cambio: **9 FALLOS**. Las 3 pruebas ajustadas pasan también con el código viejo. 7 mutaciones detectadas. Regresión en TODO OK, ahora con `param_search_v3_test` |

### Cambios fuera de git
- Instalado con **p22** el 06-nov: regresión 33 en TODO OK; motor reiniciado; tick de Paper `200`; 0 errores en `engine.log` desde el reinicio; `main` subido (`fd21778..eec81a5`).

---

## 2026-11-05 (Bogotá) — Backtest: vela con minutos de 1m faltantes = vela completa con SL primero (NUEVO-01)

### Resumen para el dueño
- **Auditoría del 05-nov.** El backtest usa el 1m si cubre al menos el **98 %** del rango (`MIN_COMPLETENESS`). Dentro de ese rango, una vela grande a la que le faltaban minutos se evaluaba **solo con los minutos presentes**: un SL tocado en los que faltan no se veía. Reproducido: con el SL en los minutos faltantes el trade no cerraba, quedaba abierto hasta el final del histórico y desaparecía del resultado (eso es BP-04).
- **Historial:** el 98 % y la regla «no mezclar» vienen de `aea032b` (26-oct, «1m solo si cubre todo el rango»). El 98 % nació como umbral para **reportar** huecos. «No mezclar» evita dos criterios cuando el 1m empieza tarde, no trata un minuto suelto que falta.
- **Lectura real (05-nov), 24 meses:** 2 horas con 1m incompleto en total. HYPE tiene 1 (faltan 55 min); BNB tiene 1 (26 min, fuera del collector); las otras 11 monedas tienen 0.
- **Ahora (opción 1, elegida por el dueño):**
  - Una vela grande a la que le falta cualquier minuto se evalúa como **vela completa con SL primero**, igual que sin 1m y que Paper ante un hueco permanente (p20): backtest y Paper homologados.
  - El resto del rango sigue con 1m. El umbral del 98 % para usar o descartar el 1m entero no cambia.
  - La pantalla avisa: «Aviso: N vela(s) de X con minutos de 1m faltantes: evaluadas con vela completa y SL primero (pesimista)». El resultado trae `minute_fallback_bars`.
- **Costo:** ninguno. El motor ya calculaba los minutos de cada vela; es una comparación vectorial.
- **Efecto:** con los datos actuales solo cambia una vela de HYPE, y solo si en esa hora había una posición abierta. La búsqueda de parámetros usa el mismo motor (mismo resultado que un backtest de la pantalla).

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `backtesting/engine.py` (`m_full` por vela, `minute_fallback_bars`); `api/v1/backtest.py` (aviso) | `tests/Forensic/minute_coverage_test.py`: 10 casos en PASS (1m completo sin cambios, SL en minutos faltantes, TP en los minutos con SL en la vela gana el SL, vela incompleta sin toque sigue, conteo solo del tramo operado incluida la vela sin minutos, sin 1m, **homologación con Paper**: mismo motivo, precio y hora; aviso en `/backtest/run`). Antes del cambio: **8 FALLOS**. 5 mutaciones detectadas. `engine_speed_parity_test` (referencia del motor V3) y `param_search_v3_test` en TODO OK. Regresión en TODO OK |

### Cambios fuera de git
- Instalado con **p21** el 05-nov: regresión 31 en TODO OK; motor reiniciado; tick de Paper `200`; 0 errores en `engine.log` desde el reinicio; `main` subido (`dc0a5c8..fd21778`).

---

## 2026-11-05 (Bogotá) — Paper no salta un hueco dentro del 1m (BP-03)

### Resumen para el dueño
- **Qué decía la auditoría:** sin velas de 1m, Paper no evalúa SL/TP. **Verificado en el código:** sin 1m (o con el 1m atrasado) Paper **no pierde** los minutos. No avanza su punto de control y los evalúa en orden cuando el collector se pone al día, con el precio del nivel y la hora real (p19). Usar la vela grande en ese caso empeoraría la paridad, porque el backtest del mismo tramo sí tendrá el 1m.
- **El hueco real:** si al 1m le faltaban minutos **en medio**, la consulta `time > punto de control` traía los minutos siguientes y Paper **saltaba el hueco en silencio**. Un SL dentro del hueco se perdía para siempre, aunque la reparación lo llenara después (el punto de control ya había pasado).
- **Lectura real (05-nov):** 0 días con 1m incompleto en 30 días en las 11 monedas activas de Paper; 0 avisos «sin velas de 1m» en todos los logs. **Riesgo teórico hoy.** El 1m atrasado ya lo vigila el vigilante del collector (C-06) y los huecos la validación de las 04:00 (C-03/C-04).
- **Ahora (opción 1, elegida por el dueño):**
  - Paper evalúa solo los minutos **seguidos** desde su punto de control. Ante un hueco **se detiene antes**, deja `[ERROR]` en `engine.log` con el tramo faltante y espera la reparación; cuando se llena, sigue y evalúa esos minutos.
  - Si a las **26 h** (`PAPER_MINUTE_GAP_WAIT_HOURS`; ya pasó una reparación de las 04:00) el hueco sigue, lo cubre con las velas del intervalo operado **completas y SL primero**, la misma regla por sub-vela que el motor sin 1m. La salida queda con la hora de inicio de la vela, como el backtest.
  - Sin vela de respaldo, sigue esperando (nunca salta). Una guarda impide un bucle sin fin si el respaldo no avanzara.
- **Caso normal sin cambios:** sin hueco no hay consultas extra ni avisos. El hueco se detecta con los minutos que ya trae el monitor.
- **No cambia:** Real (su SL/TP vive en Bybit), el backtest (su caso es NUEVO-01, fix 3) y la regla de entradas.

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `trading/paper_trader.py`: `split_at_minute_gap()`, `_minute_path()`, `_gap_candles()`; el monitor recorre esa ruta; `MINUTE_GAP_WAIT` desde `.env`; `python-engine/.env.example`; `tests/Forensic/paper_parity_test.py` (el arnés entrega 1m completo, sin huecos, como producción) | `tests/Forensic/minute_gap_test.py`: 18 casos en PASS (regla de corte, punto de control con segundos, hueco reciente: se detiene y avisa sin consultas extra, **hueco reparado con el SL adentro: cierra en ese minuto**, hueco permanente: SL con vela completa y hora de la vela, sin toque sigue, sin doble evaluación, sin vela de respaldo espera, dos huecos con plazos distintos, caso normal sin cambios, plazo 26 h). Antes del cambio: **15 FALLOS** (con el código viejo el SL del hueco reparado se pierde). `paper_parity_test` con el arnés nuevo: TODO OK antes y después (arnés fiel). 7 mutaciones detectadas (una destapó un bucle sin fin, ahora con guarda). Regresión en TODO OK |

### Cambios fuera de git
- Instalado con **p20** el 05-nov: regresión 30 en TODO OK; motor reiniciado; tick de Paper `POST /v1/paper/tick 200` con el código nuevo; 0 errores en `engine.log` desde el reinicio (verificación nueva, probada con un `[ERROR]` simulado); `main` subido (`a373996..dc0a5c8`).

---

## 2026-11-05 (Bogotá) — Señal ya operada como el motor y hora de salida del evento (NUEVO-03, BP-08, BP-05)

### Resumen para el dueño
- **Auditoría del 05-nov.** Paper y Real decidían si una señal ya se había usado con `entry_time >= apertura de la vela de la señal`. Esa regla venía de BP-02 (`c8d1223`), que solo trataba la salida por señal opuesta; no era un diseño deliberado (bitácora, «Próxima sesión» punto 8: sondas A y B). Dos divergencias con el motor:
  - **A:** trade abierto y cerrado por SL dentro de la misma vela, y esa vela cierra con señal nueva → el motor entra en el open siguiente; Paper/Real **no entraban**.
  - **B:** señal vieja de la misma dirección ignorada (había posición) y SL a mitad de la vela siguiente → el motor no la usa; Paper/Real **reabrían con la señal vieja**, a un precio que el backtest nunca usó. En Real era dinero.
- **Ahora (Paper y Real, mismo SQL):** la señal de la vela que cierra en T abre solo si en T no había posición y nadie entró desde T: `entry_time >= T OR exit_time >= T` bloquea. Las filas `error`/`failed` de Real (sin `exit_time`) solo cuentan por `entry_time`, como antes (una entrada fallida no reintenta la misma señal).
- **La regla depende de que `exit_time` sea la hora del evento:**
  - **Paper (BP-05):** antes guardaba la hora de proceso. Ahora guarda el minuto de 1m que tocó el SL/TP/trailing, el cierre de ese minuto en la protección por volatilidad, y **T** (cierre de la vela de la señal, como el motor) en la salida por señal opuesta, también para el funding. `time_exit` sigue con la hora de proceso.
  - **Real:** el cierre nativo de Bybit (SL/TP/trailing) guardaba la hora de detección del monitor. Ahora guarda el `updatedTime` del closed-pnl (el último tramo); sin hora, `now()` como antes. Las salidas por orden propia y la conciliación no cambian.
- **Lectura real (05-nov):** 0 de 12 trades de Paper y 0 de 0 de Real con una reentrada en la misma vela de un cierre SL/TP: el defecto existía pero todavía no había ocurrido.
- **Efecto visible:** en Paper, la hora de salida puede quedar hasta ~2 min antes que con el código anterior; en Real, la hora de Bybit. Solo la usan la pantalla (orden y duración) y `RiskLimits` (pérdida del mes), que queda más exacto.

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `trading/paper_trader.py` (regla de señal ya operada; `exit_time` = inicio de `exit_span`; salida por señal opuesta con T); `trading/real_trader.py` (misma regla; `bybit_close_time()`; `close_trade(exit_time=…)` con `COALESCE($9::timestamp, now())`); `tests/Forensic/sqlfake.py` (las pruebas ejecutan el SQL real sobre SQLite en memoria); `paper_opposite_test.py` y `real_opposite_test.py` usan `sqlfake` | `tests/Forensic/signal_reuse_test.py`: 20 casos en PASS (sondas A y B en Paper y Real, bordes en T, 3 ticks por vela, `exit_time` del SL y de la señal opuesta, señal consumida por `exit_on_opposite`, fila `error` de Real, hora de Bybit con 2 tramos y sin hora, **paridad completa Paper vs motor con 1m**: 31/34/33 operaciones con 9–11 entradas justo tras SL/TP, mismas operaciones y `exit_time` del evento). Antes del cambio: **16 FALLOS** (los 4 restantes son guardas que pasan igual). Las pruebas viejas con el arnés de SQL real pasan con el código viejo (arnés fiel). 9 mutaciones detectadas. Regresión en TODO OK |

### Lecciones
- Las bases simuladas que reconocen una consulta por su texto se quedan viejas cuando cambia el SQL: ahora se ejecuta el SQL real (`sqlfake.py`).
- Una regla que compara contra `exit_time` exige que `exit_time` sea la hora del evento, no la del proceso.

### Lecciones (instalación)
- El motor **no escribe en el journal**: escribe en `python-engine/logs/engine.log` (systemd `StandardOutput=append`, rotado por logrotate). La línea «errores del motor desde el reinicio: 0» del instalador p19 usaba `journalctl` y no verificaba nada; se rehízo a mano sobre `engine.log` (sin errores). Desde p20 los instaladores leen `engine.log`.
- Las líneas de acceso de uvicorn (`INFO: 127.0.0.1 … POST /v1/paper/tick`) no llevan hora: para filtrar por hora usar solo las líneas del logger de la app.

### Cambios fuera de git
- Instalado con **p19** el 05-nov: regresión 29 en TODO OK; `trading2-engine` reiniciado **20:52:28 UTC**; tick de Paper con el código nuevo (trade abierto actualizado); `engine.log` sin `Traceback` ni `[ERROR]`; `/v1/paper/tick` respondiendo 200; `main` subido (`bb78810..a373996`).

---

## 2026-11-03 (Bogotá) — En vivo, la fuente de velas es solo Bybit (C-11)

### Resumen para el dueño
- `resolve_live_broker` (Paper, Real y régimen) elegía, entre **todas** las fuentes de `ohlcv_data`, la de vela más reciente. Era así desde que IG era una segunda fuente en vivo; IG ya no existe.
- **Lectura real (03-nov):** hay 2 fuentes, `bybit` y `binance_vision` (Binance **spot** importado a mano: 52 series de 10 monedas, del 2024-06-01 al **2026-09-30**; de 1m solo XRPUSDT). Todas las monedas con estrategia activa en Paper tienen su 1m de Bybit activo: **hoy no había efecto**.
- **El riesgo:** las entradas exigen vela fresca (Binance Vision nunca pasa), pero el SL/TP de Paper, el funding de Paper y el break-even de Real leen el 1m **sin exigir fresca**. Si faltaba el 1m de Bybit (p. ej. tras el antiguo «Recargar», o al desactivar el 1m de una moneda con posiciones) tomaban binance_vision: sin velas nuevas, **el SL/TP no se evaluaba y no salía aviso**. Verificado antes del fix: sin 1m de Bybit se elegía `binance_vision` y Real leía sus velas.
- **Ahora** (decisión del dueño: la opción más liviana) en vivo se usa **solo `LIVE_VENUE_BROKER` (bybit)**, con **una sola consulta** (antes: lista de fuentes + una subconsulta por fuente). Sin velas de Bybit o atrasadas: igual que antes, no se opera; en posiciones abiertas sale el aviso existente «sin velas de 1m; SL/TP no evaluados». Retirado `list_brokers` (ya sin uso).
- **El backtest no cambia:** sigue eligiendo la fuente con más cobertura (Bybit desempata), así que binance_vision sigue aportando la historia antigua de esas 10 monedas.

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `collectors/broker_resolver.py`: `resolve_live_broker` solo con `LIVE_VENUE_BROKER` y una consulta; fuera `list_brokers` y su caché | `tests/Forensic/live_source_test.py`: 13 casos en PASS (caso normal, 1 consulta, sin 1m de Bybit, Bybit más vieja que binance_vision, fresca/atrasada y límites de 3 velas, otra fuente más reciente, hora sin zona, sin velas, break-even de Real, backtest sin cambios); antes del cambio 5 FALLOS (elegía `binance_vision` u «otra», Real leía velas de binance_vision); 5 mutaciones detectadas. Regresión en TODO OK |

### Cambios fuera de git
- Instalado con **p18**: 25 pruebas Python + 3 PHP en TODO OK; `trading2-engine` activo desde **Tue 2026-11-03 21:47:22 UTC** sin errores; **lectura real `live_broker_test.py`: las 11 configs activas de Paper con `fuente=bybit` y 1m=bybit**; `main` subido (`a1f6a0d..ac76228`).

---

## 2026-11-03 (Bogotá) — Collector: «Recargar completo» re-verifica sin borrar la serie (C-10); cierre de C-07 a C-09

### Resumen para el dueño
- **C-10 (vigente, corregido):** el botón «🔄 Recargar completo» hacía `DELETE` de **toda la serie** y después la descargaba de nuevo **dentro de la petición**. Verificado antes del fix: con Bybit cortando en la 3.ª consulta, una serie de 3.609 velas quedó en **0 durante la recarga y en 1.000 al terminar** (se perdió el 72 %). Mientras duraba: Paper y Real no abrían (dato viejo), las posiciones abiertas perdían el 1m que usan para SL/TP, los backtests leían un hueco, la corrida de cada minuto lanzaba una segunda carga en paralelo, Laravel cortaba a los 600 s (una serie de 1m tarda más) y el `DELETE` descomprimía todos los chunks de la serie. Además borraba la historia anterior a los 730 días (ENA, DOGE y 1000PEPE tienen desde 2024-06-01) que la carga ya no recuperaba. No había decisión de diseño detrás (entró con el panel el 21-10) y contradecía la regla «el collector nunca borra para reparar».
- **Ahora** (decisión del dueño: la opción más liviana) re-verifica **toda la serie** contra Bybit con la misma comparación de la auditoría C-03 (ventanas de 1.000 velas, 5 campos, ritmo 0,2 s), desde la vela más vieja guardada o el inicio del histórico hasta la última vela cerrada:
  - corrige con el UPSERT solo lo distinto o faltante (normalmente 0 escrituras);
  - **velas sobrantes** (en la base y no en Bybit): se eliminan esas fechas exactas, **solo al final y solo si todas las ventanas se compararon sin error y no quedó nada sin corregir**; una ventana que Bybit devuelve vacía no elimina nada (se reporta);
  - **nunca vacía la serie**: Paper, Real, backtests y la corrida de cada minuto siguen leyendo datos válidos; la vela en formación no se toca;
  - corre **en segundo plano**, **una a la vez** (una segunda devuelve 409 con la que está en curso); la pantalla muestra el avance cada 5 s («Ventana X de Y · velas comparadas · corregidas») y al final «X comparadas · Y corregidas · Z sobrantes eliminadas», o por qué se detuvo. Si la página se abre con una recarga en curso, retoma el avance.
  - Diálogo nuevo (aprobado): «Re-verificar todo el histórico contra Bybit y corregir diferencias. La serie no se borra; solo se eliminan velas que Bybit no tiene, y solo si la verificación termina completa.» Sigue pidiendo CONFIRMAR.
- `/collector/invalidate` (borrar un rango) **no cambia**: es una herramienta deliberada con CONFIRMAR y el hueco lo rellenan la corrida de cada minuto o la auditoría nocturna.
- **C-07** (el vigilante mide frescura, no integridad): cerrado **por diseño**: el vigilante es de frescura (cada 5 min, barato); la integridad la cubren la validación diaria, la auditoría histórica (C-03) y el aviso si la validación no corre (C-06). **C-08** (el panel «ok» es solo frescura): **ya resuelto** en la pantalla, que muestra aparte el resultado de la validación contra Bybit. **C-09** (`initial_load` con una sola vela da la serie por cargada): cerrado **con datos reales**: la serie corta (HYPE) es corta porque Bybit la listó el 2024-12-05 (su primera vela diaria); las otras 77 series tienen los 2 años; los huecos internos los repara C-03.

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `reverify_series` en `cli/collector_audit.py` (`audit_window` devuelve además `extra_times`); `/collector/reload` en segundo plano con estado (`/collector/reload-status`) y candado; Laravel `reload` (timeout 15 s, 409) y `reloadStatus` (ruta `collector.reload-status`); diálogo y avance en `data-collector/index.blade.php` | `tests/Forensic/collector_reload_test.py`: 23 casos en PASS (corrupta, faltante y sobrante corregidas; vela en formación intacta; la serie nunca baja de tamaño; avance; corte a mitad sin pérdida ni borrado; 403; ventana vacía de Bybit; diferencias sin corregir; sin confirm; intervalo inválido; respuesta inmediata; 409; estado; resultado; diálogo; timeout); antes del cambio: 3.609 → 0 → 1.000 velas; 6 mutaciones detectadas. Regresión en TODO OK |

### Cambios fuera de git
- Instalado con **p17**: 24 pruebas Python + 3 PHP en TODO OK; rutas `collector.reload` y `collector.reload-status` activas; `trading2-engine` activo desde **Tue 2026-11-03 21:37:14 UTC** sin errores; estado real de la recarga responde (`running: false`); `main` subido (`169d30d..a1f6a0d`).

---

## 2026-11-03 (Bogotá) — Collector: el vigilante comprueba que la validación diaria corra (C-06)

### Resumen para el dueño
- C-06 tenía tres partes: (1) corrupción histórica con conteo completo → **resuelta por C-03**; (2) atraso largo que tarda muchas pasadas (máx. 7 días por serie) → **resuelta en la práctica** por C-05 (cola de la serie) y C-03 (huecos intermedios); (3) **el vigilante no comprobaba que la validación diaria corriera** → vigente, corregida aquí.
- Antes: si el job de las 04:00 dejaba de correr (cola `research` trabada, programador detenido), nadie se enteraba; la pantalla seguía mostrando el último resultado (se guarda 30 días) y tampoco corrían la reparación ni la auditoría. Solo había aviso si el job arrancaba y fallaba.
- Ahora el vigilante (cada 5 min, sin costo: lee el resultado guardado) abre el incidente **«La validación diaria del collector no corre»** si la última tiene más de **26 h** o no hay registro, y lo cierra solo cuando vuelve a correr. Umbral en `config/trading.php` (`WATCHDOG_VALIDATION_STALE_H`).

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `CollectorWatchdog::checkDailyValidation` y `validationStaleness` (lógica pura); `validation_stale_h` en `config/trading.php` y `.env.example` | `tests/Forensic/collector_watchdog_validation_test.php` (PHP puro): 8 casos en PASS (2 h, 25 h, 27 h, sin registro, fecha ilegible, sin fecha, umbral configurable, formato real del job); antes del cambio 1 FALLO; 4 mutaciones detectadas |

### Cambios fuera de git
- Instalado con **p16** (sin reinicios: el vigilante corre por cron): 23 pruebas Python + 3 PHP en TODO OK; **corrida real del vigilante en `--dry`: «validación diaria: al día»**; `main` subido (`e91d946..169d30d`).

---

## 2026-11-03 (Bogotá) — Collector: carga inicial y puesta al día por ventanas, sin bloquear al resto (C-05)

### Resumen para el dueño
- La carga inicial de una serie nueva descargaba **730 días completos en memoria** y guardaba todo **al final** (1m ≈ 1,05 M velas, ~1.050 páginas). Corría **dentro de la corrida de cada minuto**: al agregar una moneda desde la pantalla, la corrida tardaba varios minutos con el candado tomado y **las 84 series dejaban de actualizarse** (Paper y Real sin velas nuevas de 1m). Si el motor se reiniciaba en medio, se perdía todo. Verificado antes del fix: un corte a mitad de la carga deja **0 velas guardadas**.
- Ahora una serie nueva o atrasada **avanza hacia adelante por ventanas de 1.000 velas y guarda cada una al llegar**; como máximo **~20 s por corrida** (la siguiente sigue desde la última vela guardada). Si la moneda se listó hace poco, salta el tiempo anterior con **una sola consulta diaria** en vez de ~1.000 ventanas vacías.
- **Prioridad:** cada corrida actualiza primero las series al día (1 consulta cada una, como siempre) y usa el tiempo que sobra (hasta 60 s de corrida) para las que se ponen al día. **Agregar una moneda ya no detiene al resto.** `/collector/run` informa `catching_up` (series poniéndose al día y cuánto les falta).
- Una serie de 1m nueva (2 años) queda completa en ~25 min; una interrupción se retoma sola y el histórico queda continuo desde el inicio (resuelve buena parte de C-09).

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `OhlcvCollector.fetch_window`, `catch_up`, `_first_listed`; `initial_load` y `update` por ventanas con `deadline`; `run_all` prioriza las series al día y da presupuesto a las atrasadas; `catching_up` en `/collector/run` | `tests/Forensic/collector_catchup_test.py`: 12 casos en PASS (carga por ventanas con presupuesto, salto al listado, completa y continua en varias corridas, memoria acotada, corte y retoma sin huecos, caso normal = 1 consulta, prioridad en la corrida, presupuesto de la corrida); antes del cambio un corte dejaba 0 velas; 5 mutaciones detectadas. Regresión en TODO OK |

### Lecciones
- Un reloj como valor por defecto de un parámetro (`clock=time.monotonic`) se fija al **definir** la función: no se puede sustituir en las pruebas y compara relojes distintos. Resolverlo en cada llamada (`clock = clock or time.monotonic`).

### Cambios fuera de git
- Instalado con **p15**: 23 pruebas Python + 2 PHP en TODO OK; **consulta real a Bybit**: ventana hacia adelante de BTCUSDT 1m = 10 velas continuas y en orden (20:54–21:03 UTC); `trading2-engine` activo desde **Tue 2026-11-03 21:04:47 UTC**; `main` subido (`43808e4..e91d946`).

---

## 2026-11-03 (Bogotá) — Collector: barrera única contra velas inválidas (C-04)

### Resumen para el dueño
- La ingesta guardaba velas sin validarlas: de los 6 caminos que escriben (descarga automática, carga inicial, reparación diaria, auditoría histórica, importación manual y backfill) solo el backfill validaba, y de forma incompleta (sin NaN/infinito ni horario). Verificado antes del fix: `low > high`, volumen negativo, NaN y vela fuera de horario se guardaban.
- Ahora hay **una sola barrera en `save_bars`** (el único punto de escritura, así cubre los 6 caminos): números finitos, `low > 0`, `low ≤ min(open, close)`, `high ≥ max(open, close)`, `high ≥ low`, `volume ≥ 0` y hora alineada a su intervalo. Volumen 0 y precio plano siguen siendo válidos.
- Una vela inválida **no se guarda** (log con el ejemplo; nunca se corrige un precio por cuenta propia); si deja un hueco, la validación diaria lo marca. El backfill usa la misma regla (`valid_bar` compartida).

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `bar_problem()` / `valid_bar()` en `ohlcv_collector.py`; `save_bars` descarta y registra las inválidas (`last_rejected`); `backfill_bybit.py` usa la regla compartida | `tests/Forensic/collector_ingest_test.py`: 23 casos en PASS (12 tipos de vela inválida, 6 válidas incluidas volumen 0 / precio plano / 1D / 4h, tanda mezclada, descarga automática, backfill); antes del cambio las 4 inválidas de la sonda se guardaban; 5 mutaciones detectadas. Regresión en TODO OK |

### Cambios fuera de git
- Instalado con **p14**: 22 pruebas Python + 2 PHP en TODO OK; **lectura real: 0 velas inválidas en los últimos 7 días** (los datos de Bybit no chocan con la barrera); `trading2-engine` activo desde **Tue 2026-11-03 20:42:53 UTC**; `main` subido (`936fdf9..43808e4`).

---

## 2026-11-03 (Bogotá) — Collector: auditoría histórica rotativa vela por vela contra Bybit (C-03)

### Resumen para el dueño
- La validación diaria comparaba con Bybit **solo las últimas 300 velas**; del resto del histórico solo contaba velas y horario. Verificado antes del fix: con una vela vieja corrupta (close 999) la validación devuelve **ok = True** (300 comparadas de 3.500). El backtest usa todo el histórico (sobre todo el 1m, que decide SL/TP dentro de cada vela).
- Histórico real (validación del 03-nov): **~18,2 M velas** en 84 series (1m 13,97 M · 5m 2,84 M · 15m 0,96 M · 1h 241 k · 2h 122 k · 4h 62 k · 1D 10 k) = ~18.220 consultas por vuelta completa.
- Ahora la reparación diaria (04:00) termina con una **auditoría rotativa**: ventanas de 1.000 velas, de la más vieja hacia adelante, comparando los 5 campos; cursor por serie entre noches (`storage/app/collector_audit_cursor.json`); por turnos entre series; **1.500 consultas por noche** (~5 min; todo el histórico cada **~12 días**), configurable con `COLLECTOR_AUDIT_BUDGET` en `python-engine/.env`. Decisión del dueño: la opción más liviana.
- **Repara sola** lo distinto o faltante con el UPSERT del collector (nunca borra; decisión del dueño); **sobrantes se reportan, no se borran**. Una serie con diferencias que no se pudieron reparar cuenta como falla (incidente de la campana); si la auditoría encuentra o repara algo llega «Auditoría histórica del collector».
- Como máximo una vuelta por serie y noche (el presupuesto sobrante pasa a las demás); nunca toca la zona de recientes (la cubre el chequeo de las últimas 300); se detiene por presupuesto, por tiempo (1.000 s del proceso) o si Bybit bloquea (403).
- `python-engine/.env.example`: quitados `SYMBOLS` / `INTERVALS` (sin efecto desde C-01) y agregado `COLLECTOR_AUDIT_BUDGET=1500`.

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `cli/collector_audit.py` (`run_audit`, cursor); `collector_repair.py` la ejecuta (`--audit-budget`, 0 = no auditar) y la integra en el resultado; `SystemAlerts` avisa hallazgos | `tests/Forensic/collector_audit_test.py`: 21 casos en PASS (vela vieja corrupta y faltante reparadas, sobrante no borrado, cursor y vuelta completa, zona de recientes intacta, turnos, simulación, escritura fallida, tiempo, 403, serie corta, cursor en disco, integración); `collector_validation_alert_test.php` con 3 casos nuevos; 6 mutaciones detectadas. Regresión en TODO OK |

### Cambios fuera de git
- Instalado con **p13**: 21 pruebas Python + 2 PHP en TODO OK; **simulación real de solo lectura** (BTCUSDT, 5 consultas): 7/7 series OK y **5.000 velas antiguas comparadas con Bybit, 0 diferencias**; Horizon reiniciado de forma ordenada (1569225 → 1573050); motor sin reinicio; `main` subido (`23b6b20..936fdf9`). La primera auditoría real corre el 04-nov a las 04:00.

---

## 2026-11-03 (Bogotá) — Collector: reintentos acotados ante fallos transitorios de Bybit (C-02)

### Resumen para el dueño
- La descarga automática hacía **un solo intento**: un 429, un 5xx o una caída de red marcaba la serie con error en esa corrida (sonda: 1 petición y falla, aunque la siguiente habría respondido bien). No se perdían datos (la corrida siguiente recupera desde la última vela), pero la serie quedaba un minuto atrasada y, si Bybit cortaba, se hacían 84 peticiones fallidas por minuto.
- Ahora (`collectors/bybit_http.py`): hasta **3 intentos** con espera 1 s / 2 s + azar; respeta `Retry-After` hasta 5 s; reintenta red, 429, 5xx y los códigos de límite de Bybit (10006, 10018); **no** reintenta el 403 (IP bloqueada: insistir lo empeora) ni errores de parámetros.
- **Corte de corrida:** un 403 o 3 series seguidas limitadas cortan el resto (`omitida: límite de tasa…`, campo `aborted` en `/collector/run`); el minuto siguiente vuelve a intentar.
- **Ajuste encontrado al revisar el peor caso:** el cliente de la corrida usaba 30 s de timeout; con reintentos, una serie colgada podía tardar ~93 s (> 75 s de la corrida). Ahora 10 s por petición: peor caso ~33,5 s.
- La reparación diaria (`collector_repair.py`) usa la misma función y hereda los reintentos. El backfill manual conserva su política larga (CLI sin presupuesto).

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `collectors/bybit_http.py` (`get_json`, `BybitRateLimited`, `BybitRequestError`); `fetch_from_bybit` lo usa; `run_all` con corte por límite de tasa y timeout de 10 s; `aborted` en `/collector/run` | `tests/Forensic/collector_retry_test.py`: 20 casos en PASS (429, Retry-After, 5xx, red, timeout, 403, parámetros, 10006, corte de corrida, presupuesto, timeout de la corrida); antes: sonda con un 429 → 1 petición y la serie falla; 6 mutaciones detectadas. Regresión en TODO OK |

### Lecciones
- En pruebas de mutación, al restaurar un archivo hay que **borrar `__pycache__`**: una mutación del mismo tamaño en el mismo segundo deja el bytecode mutado en caché y la prueba sigue viendo la mutación (pasó con `attempts=3` → `1`). No afecta al servidor (git escribe con mtime nuevo).

### Cambios fuera de git
- Instalado con **p12**: 20 pruebas Python + 2 PHP en TODO OK, `trading2-engine` activo desde **Tue 2026-11-03 19:45:05 UTC**, `main` subido (`a006334..23b6b20`).

---

## 2026-11-03 (Bogotá) — Collector: una sola fuente de series (C-01)

### Resumen para el dueño
- Si `collector_configs` quedaba **sin series activas** o **la base fallaba**, el collector descargaba una lista fija del `.env` (`SYMBOLS` / `INTERVALS`; por defecto BTC, ETH, SOL × 1m/5m/15m/1h/2h = **15 series**) que ni el vigilante, ni el panel, ni el validador supervisaban. El detector de régimen tenía el mismo respaldo (BTC/ETH/SOL), aunque su propio comentario decía que la lista fija se abandonó por desincronizarse. Resto de junio, no una decisión.
- El validador con 0 series daba **«TODO OK»** (0 de 0) y la campana cerraba el incidente como «todo OK».
- Ahora: **0 series → no se descarga nada**; **base caída → ese ciclo no corre** (error en el log; el vigilante avisa si los datos se atrasan); el validador y la campana dicen **«sin series activas»**.
- Extra: `/collector/run` no cerraba el pool de conexiones cuando fallaba; ahora sí.
- **Impacto hoy: ninguno** (84 series activas). `SYMBOLS` / `INTERVALS` quedan sin efecto si existen en el `.env`.

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `OhlcvCollector.get_active_configs` y `RegimeDetector.get_active_symbols` sin respaldo; `collector_validate.py` falla con 0 series; `SystemAlerts::validationResult` abre incidente con 0 series; `/collector/run` cierra el pool en `finally` | `tests/Forensic/collector_configs_test.py`: 11 casos en PASS, antes 7 FALLOS; `collector_validation_alert_test.php` (PHP puro): 4 casos, antes 2 FALLOS; 4 mutaciones detectadas. Regresión: suites Python y PHP en TODO OK |

### Cambios fuera de git
- Instalado con **p11**: 19 pruebas Python + 2 PHP en TODO OK, `trading2-engine` activo desde **Tue 2026-11-03 19:25:34 UTC**, Horizon reiniciado de forma ordenada (proceso 1410170 → 1569225), `main` subido (`481da82..a006334`).

---

## 2026-11-03 (Bogotá) — REAL-12 a REAL-15: decisiones documentadas e IG retirado

### Resumen para el dueño
- **REAL-12 (`risk_override_pct`):** por diseño (27-jun, `f4bb1c8`: demo con 0,1 %, mainnet 1 %). El riesgo efectivo ya queda en el snapshot de cada trade. Lectura 03-nov: **ninguna suscripción lo usa**; riesgo efectivo = el de la config (1 %, HYPE 0,5 %), igual que el backtest. No hay pantalla para editarlo.
- **REAL-13 (trigger `LastPrice`):** correcto para la paridad: el backtest simula con el último precio negociado (velas de `/v5/market/kline`); `MarkPrice` dispararía en otros precios.
- **REAL-14 (herramientas del bot dependen del tick):** inherente (Bybit no tiene BE, trailing ATR/escalonado, volatilidad ni duración nativos). Mitigado: SL/TP y trailing fijo nativos en Bybit, vigilante del tick real (aviso si una cuenta con posiciones pasa 180 s sin tick) y aviso de REAL-01.
- **REAL-15 (IG):** el alta solo acepta Bybit y `ig_client.py` (305 líneas, 08-jul) no lo importaba nadie: **retirado** (regla 11). Queda en git (`ba402fd`).
- Sin cambio de comportamiento: **no hace falta reiniciar el motor**.

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | Comentarios de diseño (REAL-13 en `set_trading_stop`), `docs/02_TECHNICAL.md` (REAL-12/13/14/15), `ig_client.py` eliminado | `grep`: ningún archivo lo referenciaba; `compileall` del motor OK; 21 suites Python y la PHP en TODO OK |

---

## 2026-11-03 (Bogotá) — Trailing con buffer 0 (REAL-10) y lote real de la moneda (REAL-11)

### Resumen para el dueño
- **REAL-10 no era un fallo:** la auditoría dice que Real usa 0,3 % con buffer 0 y que difiere de Paper/Backtest. No difiere: desde el 26-oct (`33c0b1f`) el backtest y Paper aplican el mismo 0,3 % mínimo (sonda: los tres activan en 100,3 para un Long a 100). El 0,3 % tiene motivo (`3e5052d`, 08-jul: Bybit rechaza un trailing que se activa justo en la entrada; el trade BTC #8 quedó ~4 h sin el SL/TP de su estrategia). Solo se cambió que Real use la **constante compartida** en vez de un `0.003` suelto (dos sitios).
- **REAL-11 sí era un fallo (falla segura):** si fallaba la consulta del lote, Real usaba `0.001 / 0.001` inventado; con DOGE/ENA (paso 1), NEAR/LINK (0,1) o 1000PEPE (100) Bybit rechazaba la orden y se perdía la entrada.
- Ahora el lote real se guarda **6 h por entorno y moneda**; si Bybit falla se usa el **último dato real**; sin ninguno **no se envía la orden** y llega «Orden rechazada en Bybit» con el motivo. Una consulta menos a Bybit en casi todas las aperturas.
- **Bug extra encontrado:** el redondeo al paso perdía un paso por coma flotante (0,3 con paso 0,1 → 0,2): órdenes un poco más chicas de lo calculado. Corregido (`floor_to_step`).

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `NATIVE_TRAILING_MIN_BUFFER_PCT` en Real; `BybitClient.get_lot_size` (caché 6 h, último dato real, `None` sin dato); `open_trade` no opera sin lote y avisa; `floor_to_step`; `get_min_qty` solo para scripts demo; `rp.FakeClient.get_lot_size` en el arnés de pruebas | `tests/Forensic/real_lot_trailing_test.py`: 19 casos en PASS (activación igual en backtest/Paper/Real con buffer 0 / 0,5 / 1 y por `open_trade`, caché, falla con y sin dato previo, entornos, redondeo, apertura sin lote y con paso 1); antes del cambio el lote caído daba `(0.001, 0.001)` y el redondeo 0,2; 5 mutaciones detectadas. Regresión: 21 suites Python y la PHP en TODO OK |

### Cambios fuera de git
- Instalado con **p09**: 18 pruebas Python + 1 PHP en TODO OK, `trading2-engine` activo desde **Tue 2026-11-03 18:42:38 UTC**, `main` subido (`632b2af..3f84fdb`).

---

## 2026-11-03 (Bogotá) — Permisos de la clave API (REAL-09)

### Resumen para el dueño
- El alta de una cuenta solo comprobaba que la clave **leyera el saldo**: aceptaba claves de **solo lectura** (después cada orden la rechazaba Bybit) y claves **con permiso de retiro** (contra la regla del proyecto: Contratos → Órdenes + Posiciones, nunca retiros). Verificado antes del fix: ambas devolvían `valid = True`.
- Además, la información de permisos que ya se leía (`/v5/user/query-api`) no se mostraba en ninguna pantalla y su regla de «puede operar» buscaba una clave (`UnifiedTrade`) que Bybit ya no envía.
- **Ahora el alta rechaza**, con mensaje claro en el formulario, una clave de solo lectura, sin Contratos → Órdenes o Posiciones, o **con retiros**; si no se pueden leer los permisos, no registra («Intenta de nuevo»).
- **Cuentas ya registradas** (decisión del dueño, opción A): se revisan **una vez al día**; si la clave tiene un problema llega el incidente «Permisos de la clave API a revisar» y **la cuenta sigue operando**. Al reemplazarla llega «Permisos de la clave API correctos».
- Lectura 03-nov de la cuenta 11: lectura y escritura, Contratos → `Order` y `Position` (correcto); el grupo `Wallet` no se leía todavía (la primera revisión diaria tras instalar dirá si hay retiros). **La clave vence en 85 días** (Bybit las vence a los 90 si no tienen IP fija): candidata a un aviso de vencimiento.

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `api_permission_problems()` (regla única en `bybit_client.py`); `validate-credentials` exige permisos; `account-info` con la regla correcta y el grupo `Wallet`; `BybitClient.get_api_key_info()`; revisión diaria `_track_permissions` en el tick Real (reintenta a la hora si Bybit no responde, nunca frena el tick); eventos `api_permissions_bad` / `api_permissions_ok` con textos | `tests/Forensic/real_permissions_test.py`: 26 casos en PASS (regla, alta, información, revisión diaria); antes del cambio el alta aceptaba solo lectura y retiro; 5 mutaciones detectadas. `broker_event_messages_test.php` con los textos nuevos y 18 eventos con aviso. Regresión: 20 suites Python y la PHP en TODO OK |

### Cambios fuera de git
- Instalado con **p08**: 17 pruebas Python + 2 PHP en TODO OK, `trading2-engine` activo desde **Tue 2026-11-03 17:26:17 UTC**, `main` subido (`45e11ef..632b2af`).

---

## 2026-11-03 (Bogotá) — Modo de posición One-Way (REAL-08): falla segura y aviso claro

### Resumen para el dueño
- La auditoría dice que el bot asume el modo One-Way sin comprobarlo: **es cierto**. No hay una decisión registrada al respecto; es una suposición del código desde junio.
- **Falla de forma segura:** si una cuenta estuviera en modo Hedge, Bybit rechaza la **apertura** («position idx not match position mode»), así que nunca queda una posición abierta a medias ni sin protección. El aviso «Orden rechazada en Bybit» ya llegaba (uno por hora y moneda); el circuit breaker trata ese código (`10001`) como no crítico.
- Ahora el aviso **explica qué hacer**: «La cuenta está en modo Hedge y TR2 opera en One-Way: cámbiala en Bybit (Derivados → Ajustes → Modo de posición → One-Way)».
- Decisión del dueño (03-nov): el bot **no** cambia el modo de la cuenta (es configuración del dueño en Bybit, igual criterio que el apalancamiento en REAL-07). Motivo escrito en `set_trading_stop`. Sigue en revisión con el dueño.

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `BrokerEventMessages::open_rejected` agrega la explicación cuando Bybit rechaza por modo de posición; comentario de diseño en `set_trading_stop` | `broker_event_messages_test.php`: rechazo por Hedge explica cómo pasar a One-Way y otros rechazos no; antes del cambio 1 FALLO. Regresión: 19 suites Python y la PHP en TODO OK |

### Cambios fuera de git
- Instalado con **p07** junto con REAL-07: 15 pruebas Python + 2 PHP en TODO OK, `trading2-engine` activo desde **Tue 2026-11-03 17:12:13 UTC**, `main` subido (`30b0a20..45e11ef`).

---

## 2026-11-03 (Bogotá) — `max_leverage` en Real (REAL-07): correcto por diseño, con paridad del tope

### Resumen para el dueño
- La auditoría dice que `max_leverage` no configura el apalancamiento en Bybit: **es cierto y es a propósito**. `max_leverage` limita el **tamaño** (nocional ≤ saldo × `max_leverage`), igual que el backtest; el apalancamiento de la cuenta lo configura el dueño en Bybit. El bot lo lee, lo guarda por trade y, si el SL quedaría más allá de la liquidación, cierra y avisa (decisión del 28-oct, commit `d2d463e`). Llamar a `set-leverage` pisaría la configuración del dueño en Bybit. Motivo escrito en `open_trade`.
- **Divergencia nueva encontrada por la prueba (no estaba en la auditoría):** con `max_leverage` 0 o `null`, el backtest usa 1x; Real no abría nada (0) o fallaba con excepción al abrir (`null`). Corregido: Real usa la misma lectura que el motor (`getattr(strategy, 'max_leverage', 1.0) or 1.0`). Con las configs actuales (sin el campo → 1x) el tamaño no cambia.

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `RealTrader.open_trade`: tope de nocional con la lectura del motor; comentario de diseño de REAL-07 | `tests/Forensic/real_sizing_test.py`: tamaño Real = motor en 8 casos (riesgo manda, tope 1x / 3x / 0,5x, sin campo, 0, `null`, texto); antes del cambio 2 FALLOS (0 y `null`). Regresión: 19 suites Python en TODO OK |

### Cambios fuera de git
- Instalado con p07 junto con REAL-08 (motor reiniciado Tue 2026-11-03 17:12:13 UTC).

---

## 2026-11-03 (Bogotá) — Saldo de Real explícito (REAL-06) y REAL-02 se mantiene por diseño

### Resumen para el dueño
- **REAL-06 (saldo):** el código buscaba primero `availableToWithdraw`, que Bybit devuelve vacío en cuentas unificadas desde el 09-01-2025, y **por casualidad** caía en `walletBalance` (saldo realizado), que es justo la base correcta. Ahora lo lee explícitamente y deja escrito por qué.
- **No se siguió la recomendación de la auditoría** (usar el saldo libre `totalAvailableBalance`): con posiciones abiertas bajaría y cada entrada nueva saldría más chica que en el backtest. Si falta margen, Bybit rechaza y llega el aviso «Orden rechazada en Bybit».
- Bug real que se cierra: con colateral en otra moneda (USDT en 0) tomaba un campo de margen de órdenes como saldo (ej. 5 USDT). Ahora usa el saldo total de la cuenta.
- **Con la cuenta 11 (USDT) el resultado es idéntico** al de antes.
- **REAL-02 (SL/TP provisional 2 % / 4 %):** revisado con el dueño y **se mantiene por diseño**. Motivo: en junio, con el SL/TP de la estrategia dentro de la orden, Bybit rechazaba aperturas (`10001` stopLoss/takeProfit) y las posiciones quedaban huérfanas; el provisional se puso «para garantizar aceptación» (commit `3170f98`, 2026-06-28). Dura segundos y, si el definitivo falla, llega el aviso de REAL-01. El motivo quedó escrito en el código (`place_market_order`) y en `docs/02_TECHNICAL.md` para que ninguna auditoría futura lo trate como fallo.
- Confirmado con el dueño: editar un backtest implementado actualiza Paper y Real en el siguiente minuto (Real lee la misma config); quitarlo de Paper detiene las entradas Real y **la posición Real abierta sigue hasta su SL/TP** (opción A, sin cambios).
- Lectura de base 03-nov: ninguna config tiene `allow_short` / `close_on_opposite` / `exit_on_opposite` guardados como texto (0 filas): la lectura tolerante de banderas no cambia ninguna config actual. Real sin trades todavía; 8 suscripciones en la cuenta 11 (demo).

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `BybitClient.get_balance`: `walletBalance` de USDT, si no `totalWalletBalance`; sin `availableToWithdraw` ni `totalOrderIM`; `None` = no se pudo saber, `0.0` = sin saldo. Comentario de diseño de REAL-02 en `place_market_order`; `docs/02_TECHNICAL.md` actualizado | `tests/Forensic/real_balance_test.py`: 11 casos en PASS; antes del parche 4 FALLOS (B1 y B2, cuenta USDT, pasan antes y después: mismo resultado); 3 mutaciones detectadas. Regresión: 18 suites Python y la PHP en TODO OK |

### Cambios fuera de git
- Reiniciar `trading2-engine` (sin búsquedas ni órdenes Real `pending_*`).

---

## 2026-11-03 (Bogotá) — Aviso cuando Bybit no acepta el SL/TP de la estrategia (REAL-01)

### Resumen para el dueño
- Si Bybit rechazaba el SL/TP de la estrategia al abrir, la posición quedaba con el **stop provisional de la orden (2 % / 4 %)** y nadie se enteraba: solo una línea en el log. El monitor ya reintentaba alinearlo cada minuto, pero si seguía fallando lo hacía en silencio.
- Verificado antes del fix con una sonda: apertura → `open_trade` devuelve éxito, la fila queda `open` con el SL/TP de la estrategia que no está en Bybit, cero avisos y la auditoría solo dice `opened`; monitor → reintenta, falla y no deja log, error ni aviso.
- Ahora es un **incidente en la campana**: «SL/TP de la estrategia no instalado» (error, uno por trade, no se repite cada minuto) y «SL/TP de la estrategia instalado» cuando el monitor lo logra o si lo corriges a mano en Bybit.
- Decisión del dueño (03-nov): **solo avisar** (opción A). El bot no cierra la posición por esto; sigue con el stop provisional y reintenta cada minuto.

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | Eventos `protection_failed` / `protection_restored` (`broker_events.py` y textos en `BrokerEventMessages.php`, modo incidente `open` / `resolve` por trade); auditoría `sl_tp_final_failed`, `sl_tp_realign_failed` y `sl_tp_realigned`; el estado del incidente se lee de `audit_log` (sobrevive a reinicios); el monitor deja log de error si Bybit rechaza el realineado y ya no llama a Bybit cuando el SL/TP ya coincide | `tests/Forensic/real_protection_test.py`: 15 casos en PASS (apertura, monitor, deduplicación, cierre del incidente, corrección manual, flujo completo); antes del parche 10 FALLOS; 6 mutaciones detectadas. `broker_event_messages_test.php`: textos nuevos y que **todo evento del motor tenga aviso** (16); antes 8 FALLOS. Regresión: 17 suites Python y la PHP en TODO OK |

### Cambios fuera de git
- Instalado con **p05** (`/root/patches/p05/`): md5 OK, 14 pruebas Python + 2 PHP (incluida `broker_events_drain_test.php` con Laravel, transacción revertida) en TODO OK, `trading2-engine` activo desde **Tue 2026-11-03 16:13:30 UTC**, `main` subido (`0d512d8..b8e2b7e`). Horizon no hace falta: `BrokerEventMessages` solo lo usa `broker:events` (cron, proceso nuevo cada minuto).

### Comportamiento a conocer
- Mientras el incidente está abierto, la DB muestra el SL/TP de la estrategia aunque en Bybit siga el provisional: el aviso lo dice y el monitor sigue intentando.
- El monitor consulta `audit_log` de cada posición abierta una vez por minuto (una consulta por trade; despreciable con pocas posiciones).

### Pendientes que deja
- REAL-02: el SL/TP provisional es genérico (2 % / 4 %), no el de la estrategia; con un SL de estrategia más ajustado, mientras dura el incidente el riesgo es mayor que el configurado.

---

## 2026-11-03 (Bogotá) — Real cierra por señal opuesta (BP-02)

### Resumen para el dueño
- Real no tenía salida por señal opuesta: con `close_on_opposite` / `exit_on_opposite` mantenía posiciones que el backtest y Paper ya habían cerrado o invertido. Verificado antes del fix: estático (cero referencias a la regla en Real) y dinámico (Long abierto + señal Short → «ya tiene posicion abierta», el monitor no cierra).
- Ahora Real sigue la misma regla que el motor y Paper: cierra por señal opuesta y, con `close_on_opposite`, invierte.
- **Reversa solo con el cierre confirmado en Bybit y la posición en cero**: si Bybit no confirma, no abre la contraria y reintenta en el tick siguiente. Nunca dos posiciones a la vez.
- Con la cuenta pausada, el kill switch, un límite de riesgo, `exit_on_opposite`, régimen no permitido o `allow_short` apagado: **cierra sin reversa**.
- Decisión del dueño (03-nov): con la suscripción pausada o la config Paper apagada **no** se aplica (igual que Paper); la posición sigue con SL/TP/BE. **[13-nov: para la suscripción pausada la reemplaza D-03 (termina el ciclo con señal opuesta); la config Paper apagada sigue igual (D-05). Ver `docs/DECISIONES_DUENO.md`.]**

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `RealTrader.check_new_signals` con salida por señal opuesta (señal con la estrategia viva, banderas del snapshot, la vela de la señal debe cerrar después de la entrada, el régimen no se mira para salir, señal consumida no reabre); `get_open_trade_for_subscription`; `_process_account` evalúa las suscripciones aunque la cuenta esté pausada o con kill switch, con `entries_allowed=False`; `opposite_exit_rule()` compartida por Paper y Real; `close_on_opposite` / `exit_on_opposite` leídos con `as_flag` | `tests/Forensic/real_opposite_test.py`: paridad Real vs motor vela por vela (16, 10, 10 y 8 operaciones, 3 ticks por vela) y 27 casos en PASS; antes del parche 16 FALLOS; 7 mutaciones detectadas. `broker_events_test.py` C6/C7 actualizados al contrato nuevo (cuenta pausada: monitor + señales sin entradas). Regresión sin base: 16 suites en TODO OK; `backtest_elements_test.py --synthetic` igual a la línea base |

### Cambios fuera de git
- Instalado con el parche **p04** (`/root/patches/p04/`, originales en `orig/`): md5 de origen y destino OK, 13 pruebas forenses en TODO OK en el servidor, `trading2-engine` reiniciado (sin búsquedas ni órdenes Real `pending_*`) y activo desde **Tue 2026-11-03 15:56:17 UTC**; `main` subido (`e96f734..0d512d8`). Incluye también el commit de `allow_short`.

### Comportamiento a conocer
- Desde el reinicio, las cuentas Real con configs que usan la regla (VWAP BTC H4, LINK H4, ENA H4, 1000PEPE H4, XRP H2) tendrán más cierres y operaciones inversas, como Paper desde el 03-nov 08:41 UTC.
- El tick Real de una cuenta pausada ahora calcula señales de las suscripciones con posición abierta y regla (no abre nada). El resultado del tick lleva el aviso en `entries` en vez de en `signals`.
- El precio de la reversa es el mercado tras el cierre (dos órdenes: `reduceOnly` y luego entrada); en el motor ambos son el open de la vela.

### Pendientes que deja
- REAL-01 (aviso si falla `set_trading_stop`).
- `RealTradingTickJob` filtra los logs con `str_starts_with($r, 'ABIERTA')`, pero los mensajes empiezan con el símbolo (`BTCUSDT: ABIERTA ...`): nunca registra aperturas ni reversas en el log de Laravel. Solo afecta al log; candidato a un fix pequeño.

---

## 2026-11-03 (Bogotá) — `allow_short` en Paper y Real (BP-01 / REAL-03)

### Resumen para el dueño
- Con `allow_short` desactivado, Paper y Real abrían Short igual; solo el backtest lo respetaba. Ahora los tres usan **una sola regla** (`BaseStrategy.allows_side`).
- Con `close_on_opposite` y sin Short, una señal corta cierra el Long y **no** reversa (igual que el motor).
- `allow_short` llegado como texto (`"false"`, `"0"`, `"off"`) ya vale falso; antes `bool("false")` era verdadero.
- Era latente: ninguna config lo desactiva hoy y la interfaz no lo ofrece. Sin cambio de comportamiento para las configs actuales (default sigue siendo permitir Short).

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| (este) | `as_flag()` y `allows_side()` en `BaseStrategy`; el motor, `PaperTrader.check_new_signals` y `RealTrader.check_new_signals` deciden la dirección con `allows_side` (Real antes de consultar la base y de pedir precio) | `tests/Forensic/allow_short_test.py`: F1, P1-P8 (paridad Paper vs motor con `close_on_opposite` y `exit_on_opposite`, 8 operaciones cada una) y R1-R5 en PASS; antes del parche 12 FALLOS con los controles (P4, R3-R5) en PASS; 3 mutaciones detectadas (sin chequeo Paper, sin chequeo Real, sin `as_flag`). Regresión sin base: 15 suites Python en TODO OK; `backtest_elements_test.py --synthetic` (3 meses) con salida idéntica antes y después |

### Cambios fuera de git
- Instalado con p04 junto con BP-02 (motor reiniciado Tue 2026-11-03 15:56:17 UTC).

### Pendientes que deja
- Cierre por señal opuesta en **Real** (BP-02) y aviso si falla `set_trading_stop` (REAL-01).
- `close_on_opposite`, `exit_on_opposite` y el resto de banderas siguen leyéndose con `params.get(...)` sin `as_flag`: mismo riesgo latente con texto `"false"`. Candidato a unificar en otro commit con su prueba.

---

## 2026-11-02 (Bogotá) — Auditoría externa y fix REAL-04 (Real seguía operando con la config Paper apagada)

### Resumen para el dueño
- Se contrastó una auditoría hecha por otra IA (hasta 31-oct) contra el código: casi todo es verdad, pero se ajustaron severidades (BP-03, REAL-01, REAL-02 y REAL-10 no son críticos o no son bug).
- **REAL-04 corregido:** «Detener», desactivar o borrar la config Paper ya no deja que Real abra posiciones. Antes Real solo miraba el estado de su propia suscripción y la pantalla prometía lo contrario.
- Se encontraron 2 suscripciones expuestas (96 HYPEUSDT H4 y 98 1000PEPEUSDT H2, cuenta 11 demo, hoy pausada) con la config apagada: habrían abierto posiciones al reanudar la cuenta.

### Commits
| Commit | Qué | Verificación |
|---|---|---|
| `5017d2e` | Una suscripción Real solo abre posiciones si ella y su config Paper están activas (`scopeRunnable`, usado por `RealTradingAccountTickJob` y `RealTradingTickJob`); `destroyBacktest` pausa sus suscripciones y no borra si hay posición Real abierta | `tests/Forensic/real_config_gate_test.php`: A1-A5, controles con el filtro viejo, B1, C1, D1-D4 y Z1 en PASS (`TODO OK`) sobre datos reales dentro de una transacción revertida |
| `3baaadd` | `.env.example` sin bloque PHP, sin contraseña de ejemplo ni correo personal; base `pgsql`, cola `redis` y sección TR2 con las 14 variables de `config/trading.php`; nuevo `python-engine/.env.example` con las 12 del motor | `p02.py` T1-T4 en PASS, Laravel lo parsea (52 variables), `.env` y `python-engine/.env` con md5 idéntico antes y después |
| `c8d1223` | Paper cierra por señal opuesta (`close_on_opposite` cierra y reversa; `exit_on_opposite` solo cierra), con las reglas congeladas del trade, sin mirar el régimen para salir, con kill switch sin reversa y sin reabrir con la señal ya consumida | `tests/Forensic/paper_opposite_test.py`: paridad Paper vs motor (16 y 10 operaciones, 3 ticks por vela) y 12 casos en PASS; antes del parche 10 FALLOS; 5 mutaciones detectadas; `paper_parity_test.py` sigue en TODO OK |

### Cambios fuera de git
- Horizon reiniciado (sin búsquedas en curso) para que los jobs carguen el código nuevo.
- Originales respaldados en `/root/patches/p01/orig/`.
- `trading2-engine` reiniciado (sin búsquedas ni órdenes Real pendientes) para cargar la salida por señal opuesta; activo desde Tue 2026-11-03 08:41:46 UTC. Original de `paper_trader.py` en `/root/patches/p03/orig/`.

### Comportamiento a conocer
- Las posiciones ya abiertas se gestionan igual: ese camino no usa el filtro nuevo.
- Reactivar una config Paper reactiva sola la entrada Real de su suscripción activa (no se pausan las suscripciones al detener).
- Borrar un backtest con una posición Real abierta se bloquea con aviso; sin posiciones, pausa sus suscripciones antes de borrar la config.
- **Paper cierra por señal opuesta desde el reinicio del motor (Tue 2026-11-03 08:41:46 UTC).** Afecta a las 5 configs activas que usan `close_on_opposite` (VWAP BTC H4, LINK H4, ENA H4, 1000PEPE H4 y XRP H2): más cierres y operaciones inversas. Los trades anteriores no cambian: **cualquier comparación Paper contra backtest debe empezar después de esa fecha.**
- La salida por señal opuesta solo corre mientras la config está activa. La señal se calcula con la estrategia viva de la config; las banderas `close_on_opposite` / `exit_on_opposite` se leen del snapshot congelado del trade.
- **Real NO la implementa todavía:** no reanudar la cuenta 11 (demo, pausada; suscripciones 92, 97 y 99 sobre configs con señal opuesta) hasta hacerlo en Real.

### Lecciones
- Una prueba que depende del estado de los datos hace SKIP y no prueba nada: usar un fixture controlado dentro de una transacción que se revierte.
- `Gate::before` sin un parámetro `$user` anulable no se aplica a invitados (falló la prueba, no el código).
- Para probar el «antes» sin tocar producción: controles que ejecutan el filtro viejo en la misma prueba. No poner código viejo en disco con Horizon corriendo (clases cargadas de forma perezosa).
- La prueba C restaura todas las configs de la cuenta a activas dentro de su transacción (incluidas las que estaban apagadas); no afecta al resultado y se revierte, pero D4 lista por eso las subs 96 y 98.
- Un `.env.example` es una plantilla que se versiona: sin código ejecutable, contraseñas ni correos reales. Una prueba estática compara sus claves con las `env()` y `os.getenv()` del código para detectar variables que falten.
- Las pruebas de mutación (quitar una pieza del parche y comprobar que la prueba falla) destaparon dos huecos de la propia prueba: una base simulada que no leía el SQL y un caso sin cubrir. Con ticks cada minuto, `exit_on_opposite` exige bloquear la reapertura con la señal ya consumida.
- La paridad contra el motor (mismas velas y señales, comparando operación por operación) detecta divergencias que los casos sueltos no ven.

### Pendientes que deja
- Resto de la lista de fix de la auditoría (ver «Próxima sesión» punto 6).

---

## 2026-10-27 (Bogotá) — Integridad de velas, filtros v2, búsqueda v3, funding y riesgo en real

### Resumen para el dueño
- **Las velas llegaban desordenadas desde la base** en algunos casos (TimescaleDB). Quedó corregido en tres capas: configuración de la base, datos reescritos y un escudo en el código que ordena y avisa. Los resultados de backtest, búsqueda, paper y real son confiables.
- **Funding de Bybit** incluido en backtest y paper (pesimista en los bordes).
- **Motor 4–5× más rápido** con resultados idénticos.
- **Búsqueda de estrategias v3**: enfoque (ganancia / win rate / consistencia), "gana" = gana en los primeros 2/3 **y** en el último 1/3, modo por moneda hasta 5 monedas, historial con monedas y eliminar.
- **Auditoría de filtros** con datos reales: casi ningún filtro distingue ganadoras de perdedoras; el régimen con los 3 regímenes no hacía nada. **Filtros de apertura v2**: regímenes permitidos elegibles + tendencia de BTC para altcoins.
- **Real**: órdenes idempotentes (`orderLinkId`), avisos de broker, límites de riesgo por cuenta.
- Universo de **12 monedas**; BNB fuera del collector.

### Commits (orden cronológico)

| Commit | Qué | Verificación |
|---|---|---|
| `f59a091` | Real: 110072 devuelve la orden original, 110017 sin reintento; un cierre sin `Filled` se decide por la posición real (nunca por precio de mercado); `pending_close` liquidable | `bybit_order_idempotency_test.py`, `bybit_order_idempotency_demo.py` (solo demo) |
| `98e795b` | Real: avisos de broker (`broker_events` → campana del dueño), vigilancia del tick real, cuentas pausadas siguen gestionando sus posiciones | `broker_events_test.py`, `broker_events_drain_test.php`, `broker_event_messages_test.php` |
| `d2d463e` | Real: `pending_open` recuperable (`orderLinkId` guardado antes de enviar; la conciliación pregunta por SU orden), chequeo de liquidación al abrir, apalancamiento real | `real_recovery_test.py`, `real_liq_demo.py` (solo demo) |
| `d4cd1c4` | Real: límites de riesgo por cuenta (pérdida máxima del mes y trades abiertos), panel en `/trading/accounts` editable por el dueño | `risk_limits_test.py`, `risk_limits_laravel_test.php` |
| `e7f881b` | Backtest: funding de Bybit por trade. Paga si la liquidación cae en [entrada, salida]; cobra solo en (entrada, salida) abierto; precio = cierre del minuto anterior. Caché `funding_rates` / `funding_coverage` | `funding_test.py` |
| `58aa311` | Paper: funding al cerrar con el mismo criterio; columna `paper_trades.funding` | `paper_parity_test.py` |
| `51db17c` | Motor 4–5× más rápido sin cambiar resultados: salta velas ociosas, índices de 1m precalculados, `_scan` en bloques numpy; la búsqueda carga el 1m una vez por moneda | `engine_speed_parity_test.py` (contra `reference/engine_v3_ref.py`), `param_search_cache_test.py` |
| `477fae8` | Búsqueda v3 (entrega B, diseño aprobado "TR2 — Búsqueda de estrategias v3") | `param_search_v3_test.py`, `param_search_v3_laravel_test.php` |
| `bf7c837` | Velas siempre en orden: `collectors/bars.py` (`bars_frame`, `sorted_records`) en backtest, paper, real y régimen; ordena, quita horas repetidas y **avisa** `[BARS]` en el log | `bars_order_test.py` |
| `8c3cd6d` | La prueba de velas cubre 1m de 2 años y `plan_cache_mode`; herramienta `tools/analysis/filter_audit.py` | `bars_order_test.py --db` |
| `e98d2e9` | Limpieza: documentos viejos a `docs/archive/` | — |
| `e81a79b` | Búsqueda: prueba 4 niveles de volumen (0,8 / 1,0 / 1,2 / 1,5); no prueba régimen en estrategias con los 3 regímenes; la caché de señales distingue el nivel de volumen (antes habría mezclado resultados) | `param_search_v3_test.py` |
| `1ebcb56` | Filtros de apertura v2 (diseño aprobado "TR2 — Filtros de apertura v2"): `allowed_regimes` elegibles con aviso "no bloquea nada"; `btc_trend_filter` (EMA 50 H4 de BTC) en backtest, paper y real | `filters_v2_test.py`, `backtest_payload_chain_test.{php,py}`, `backtest_form_payload_test.php` |
| `6f35019` | Búsqueda: prueba la tendencia de BTC en los enfoques; el backtest creado desde la búsqueda lleva el filtro | SOL H4 real: 274 ops PF 1,41 → con BTC 227 ops PF 1,50 |
| `ecf6c6e` | La prueba de velas falla si la **base** entrega desordenado (antes medía después del escudo y no lo veía) | `bars_order_test.py --db`: TODO OK |

### Cambios fuera de git (base de datos y servidor)

| Cambio | Detalle | Cómo deshacer |
|---|---|---|
| `ALTER DATABASE trading2 SET timescaledb.enable_ordered_append = off` | Como `postgres`. El ordered append sobre fragmentos parciales desordenaba | `ALTER DATABASE trading2 RESET timescaledb.enable_ordered_append` |
| `ALTER DATABASE trading2 SET plan_cache_mode = force_custom_plan` | El plan genérico de asyncpg (desde la 6.ª ejecución) desordenaba aun sin ordered append | `ALTER DATABASE trading2 RESET plan_cache_mode` |
| Recompresión de 123 fragmentos parciales | `/root/patches/recompress/recompress.sh`, terminó 03:36 con 0 parciales. **Dejó lotes solapados** (ver abajo) | — |
| 50 fragmentos reescritos (`decompress_chunk` + `compress_chunk`) | Lotes comprimidos solapados en el tiempo: la lectura ordenada asume que no se solapan → 30 saltos en SOL 1m de junio 2026. Detección: `/root/patches/batches/detect.sql`; log `/root/patches/batches/fix.log`. Después: 0 solapes, 0 saltos | — (los datos no cambian) |
| `ALTER SYSTEM SET maintenance_work_mem = '256MB'`, `autovacuum_work_mem = '128MB'` | Antes ~1 GB por tarea con `autovacuum_max_workers = 10` (picos de hasta ~10 GB en un VPS de 7,8 GB) | `ALTER SYSTEM RESET …; SELECT pg_reload_conf()` |
| Universo de 12 monedas | BTC, ETH, SOL, XRP, ZEC, HYPE, ENA, DOGE, SUI, NEAR, 1000PEPE, LINK × 1m, 5m, 15m, 1h, 2h, 4h, 1D. Historia desde 2024-06-01 para ENA, DOGE y 1000PEPE; 1D para HYPE, LINK, NEAR, SUI, ZEC; funding precargado. BNB desactivado en el collector (sus velas se conservan). Script `/root/patches/universe/universe_20261027b.py` | reactivar en `collector_configs` |
| Búsquedas anteriores borradas | 44 (43 terminadas, 1 fallida). Respaldo `/root/patches/cleanup/20261028_0355/param_search_runs.csv` | — |
| `.env`: `QUEUE_CONNECTION` repetido | Quedó `redis` (era el valor efectivo); se quitó `database`. Respaldo `env.bak` en la misma carpeta | restaurar `env.bak` |
| 178 respaldos `.bak*` borrados del proyecto | Archivados en `/root/patches/cleanup/20261028_0355/baks.tgz` (504 KB) | `tar -xzf` |
| Migraciones SQL aplicadas | `2026_10_27_01` a `2026_10_27_06` (broker events, `order_link_id`, límites de riesgo, funding, `paper_trades.funding`, búsqueda focus/mode) | `.down.sql` de cada una |

### Hallazgos de la auditoría de filtros (`tools/analysis/filter_audit.py`)
- Criterio: un filtro **sirve** si sube el PF y no baja la ganancia total (en R) en los primeros 16 meses **y** en los últimos 8. "Mejora calidad" = sube el PF pero se gana menos.
- **Régimen con ambiguo = lateral**: sin efecto en 48/48 combinaciones de VWAP Tendencia, VWAP Reversión, Cruce de Medias y FSupertrend (permiten los 3 regímenes). Motivó los filtros v2.
- En general los filtros quitan ganadoras y perdedoras en la misma proporción (recorte casi al azar). Ninguno convierte una estrategia perdedora en ganadora.
- **Tendencia de BTC**: el único filtro nuevo con alcance (sube PF en 5 de 6 estrategias en ambos tramos), pero empeora VWAP Tendencia en SUI y ZEC → opcional, apagado por defecto.
- **Paper (VWAP Tendencia H4, volumen ×0,8)**: SUI → ×1,0 "sirve" (PF 1,32→1,53 y 1,11→1,20); SOL ×1,2 mejora calidad; ZEC mejor en ×0,8. El dueño decidió rehacer las búsquedas desde cero.

### Revalidación de paper (funding + velas ordenadas, mismo rango 2024-10..2026-09)

| Config | Operaciones | Win rate | Retorno | PF | Drawdown | Funding pagado |
|---|---|---|---|---|---|---|
| #54 SUI H4 | 281 | 42,0 % | +50,8 % | 1,24 | 17,9 % | 39,8 USDT |
| #55 ZEC H4 | 317 | 41,0 % | +65,9 % | 1,24 | 14,1 % | 84,2 USDT |
| #56 SOL H4 | 259 | 44,4 % | +68,5 % | 1,36 | 10,8 % | 90,9 USDT |

Mismas operaciones que el backtest #86; parámetros de paper = backtest (sin diferencias).

### Lecciones del día
- Un escudo en el código que corrige en silencio **oculta** el problema a las pruebas: la prueba debe medir la fuente (sin avisos `[BARS]`), no el resultado ya corregido.
- La recompresión de fragmentos parciales de TimescaleDB 2.27 puede dejar lotes solapados; arreglo definitivo: `decompress_chunk` + `compress_chunk`.
- `postgres` no lee archivos en `/root/`: pasar el SQL por la entrada estándar (`psql < archivo`).
- Scripts pegados en la terminal: envolver en `( … )`. Un `set -e` o un `exit` pegados directo cierran la sesión SSH.

### Pendientes que dejó el día
1. Revisión automática 2 veces al día de lotes solapados tras la compresión de TimescaleDB (job `policy_compression` cada 12 h, `compress_after` 14 días).
2. Reconciliación paper vs backtest con trades reales (cuando paper lleve 1–2 semanas).
3. Funding en pantalla (diseño "TR2 — Funding en pantalla" listo, pospuesto).
4. Documentos `docs/01_GENERAL.md`, `02_TECHNICAL.md`, `03_AI_CONTEXT.md`: reescritura completa (hoy solo se actualizaron las secciones afectadas).
