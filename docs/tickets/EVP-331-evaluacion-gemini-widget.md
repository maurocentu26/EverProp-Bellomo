# EVP-331 — Evaluación Gemini del widget web

Rama `ticket/EVP-331-e2e-gemini-widget` · base inicial `64e3ee8`, adelantada a `f9b7ddd` tras el parche EVP-328 · 2026-12-21 · Álvaro Ruggeri y Codex.

## 1. Qué pedía el ticket

Evaluar el chat web desde un sitio sintético en escritorio y a 390 px. El inventario incluye 227 casos web y seis conversaciones largas. La aceptación requiere validar lo que ve el visitante, las herramientas y el estado persistido, conciliar el costo y obtener una calificación humana en local y staging. CI verifica el resumen y su vigencia en Git.

## 2. Qué se implementó

- `everprop-api/tests/e2e/gemini-widget.mjs` abre el widget en Chromium y crea un contexto por caso y viewport. Correlaciona los turnos con los mensajes persistidos y renderizados y recoge resultados, estados y costo del ledger. El perfil sintético valida el transporte con el proveedor desactivado.
- `gemini-widget-probe.php` se ejecuta por terminal en el backend. Restringe la lectura al tenant sintético y su sesión. Compara internamente los candidatos canónicos de mutaciones con `arguments_sha256`. El informe registra la herramienta, la comprobación y el veredicto.
- `gemini-widget-evidence.mjs` exige un resultado y una calificación humana para cada caso y viewport en los dos entornos. Comprueba que los turnos de Gemini hayan terminado y que el costo de esos turnos coincida con el ledger de cada caso. Para FAIL-011 verifica el bloqueo por presupuesto antes de la llamada. El resumen comparte SHA, modelo, entornos, fechas, totales, costo y hashes. Los informes detallados se guardan con permisos `0700` para el directorio y `0600` para el archivo.
- `check-gemini-evidence.mjs` usa el historial completo y comprueba que el SHA probado sea ancestro del PR y que siga cubriendo los cambios relevantes. Incluye el mapa y los datos de proyecto que muestra el widget. Detecta cambios posteriores revertidos, cambios de ramas laterales y cambios nuevos de `develop` que se combinarían al integrar. El workflow ejecuta el checker del SHA base.
- Para la integración local de #287–289, aplicar su forward `2026-12-21.001_project_visit_requests.sql` en la base aislada. EVP-331 no añade SQL.

## 3. Cómo ejecutar la evaluación

**Inventario sin llamadas.** Desde la raíz del repo ejecutar `node everprop-api/tests/e2e/gemini-widget.mjs --plan`. Usar `--case=WIDGET-01` para filtrar un caso. El plan distingue los turnos de visitante, los relojes de caso, las transiciones de inventario, los fixtures locales y los casos pendientes.

Con `E2E_GEMINI_PROFILE=local` o `staging`, el plan también lista los casos bloqueados y su motivo. Hoy quedan 51 de los 233 casos fuera de esos dos perfiles incluso con el worker de reloj habilitado. Una corrida completa informa los bloqueos antes de arrancar el adaptador o abrir Chromium. Los casos individuales que admite el perfil siguen disponibles con `--case`.

**Prueba sintética.** Usar un stack descartable y el módulo Playwright instalado fuera del repo. Configurar `APP_ENV=local`, `APP_DEBUG=false`, `AGENT_LLM_PROVIDER=disabled`, `META_SEND_ENABLED=false`, `CONVERSATIONS_WEB_NEW_CONVERSATION_ALERTS_PER_10_MINUTES=0` y `TENANT_ALLOW_LOCAL_RESOLVER=true`. El panel local debe reenviar la selección de tenant de prueba sin firmar un host que apunte a otro tenant. Construir el panel con `EVERSYS_WIDGET_FRAME_ANCESTORS="'self' http://127.0.0.1:4000"`. El runner sirve la página anfitriona en loopback para que Chromium pueda cargar el panel local con sus controles de red habituales.

```bash
cd everprop-api
E2E_GEMINI_PROFILE=synthetic \
  COMPOSE_PROJECT_NAME=<proyecto-compose-aislado> \
  E2E_PANEL_ORIGIN=http://127.0.0.1:3000 \
  PLAYWRIGHT_PATH=<archivo-js-de-playwright> \
  node tests/e2e/gemini-widget.mjs --run --case=WIDGET-01
```

**Casos deterministas locales.** Mantener `E2E_GEMINI_PROFILE=synthetic` y `AGENT_LLM_PROVIDER=disabled`. Los casos `FAIL-004` y `FAIL-010` usan el panel local con sesiones autenticadas de asesores del tenant sintético. El primero comprueba exclusividad y avance del epoch. El segundo crea una salida WEB encolada, ejecuta las rutas reales de toma y devolución del control, y vuelve a comprobar esa salida con el dispatcher y el widget. Para `FAIL-010` y los casos siguientes, habilitar el interruptor de plataforma `CONVERSATIONS_AI_ENABLED=true` dentro del stack aislado.

Los casos de proveedor, catálogo y visitas simulados necesitan el worker de casos en el carril `agent`, separado del worker de salida. En el contenedor PHP descartable, iniciar ese carril con `E2E_GEMINI_CASE_WORKER=1 php tests/e2e/gemini-widget-case-worker.php` y configurar `E2E_GEMINI_CASE_WORKER=1` para el runner. El worker ejecuta las respuestas HTTP de fixture con bloqueo de solicitudes externas. Comprueba que el presupuesto cero bloquea la llamada antes del proveedor, que 503 produce un resultado de derivación persistido, y que 429 espera la indicación de reintento y recupera la respuesta. Los casos `FAIL-006` y `FAIL-013` inyectan un `TIMEOUT` en la lectura de catálogo y verifican la derivación persistida y la respuesta visible. `FAIL-006` espera tres segundos en el fixture. El contrato de catálogo en el runtime usa SQL y el fixture simula la indisponibilidad de `FAIL-014`, el resultado parcial de `FAIL-015` y la lectura fallida de la unidad en `FAIL-017`. `FAIL-020` corta la lectura de Knowledge antes de la primera llamada al proveedor. `FAIL-269` verifica por separado la unidad inexistente y la toma de control por un asesor antes de devolver la propuesta. Los informes distinguen los resultados `DETERMINISTIC_PASS` y `FAIL` de estas pruebas.

**Fixtures de datos.** Los casos `DATA-007` y `DATA-023` modifican el precio o estado de una única unidad sintética entre los dos turnos. El servidor verifica tenant, sesión, caso, orden y valor anterior. Los dos casos de vocabulario rioplatense conservan el texto original y su comprobación de herramienta.

**Gemini local.** Usar el perfil `local` con proveedor Gemini y su configuración autorizada, un checkout limpio y el mismo SHA para panel, API y worker. Indicar el SHA desplegado mediante `E2E_GEMINI_RUNTIME_SHA` y el presupuesto de toda la corrida mediante `E2E_GEMINI_MAX_COST_MICROS`. El probe valida el proveedor y las tarifas positivas de entrada y salida antes de abrir Chromium. Antes de cada caso, el runner envía el saldo como `caseBudgetMicros` y comprueba el tope efectivo del ledger del tenant. El tope local queda en el menor valor entre ese saldo y el límite del entorno. Si el costo liquidado supera el tope, se interrumpe el caso. Si el costo o alguna reserva quedan sin conciliar, se detienen los casos pagos posteriores. Los 11 casos cuyo fixture fija fecha requieren el worker de casos en el carril `agent`, sin que un segundo worker consuma ese carril. El reloj se aplica durante cada turno del tenant sintético y se restaura al salir. El informe compara la hora de inicio persistida de cada ejecución con el fixture. El reconciliador debe usar la misma configuración de IA que API y worker para que conserve los turnos durante la evaluación.

En FAIL-011 el probe lee el tope efectivo del tenant antes de comenzar. Para acreditar el caso en un entorno configurado con Gemini real, el turno debe terminar en `QUOTA_EXCEEDED`, la conversación debe pasar a `WAITING_HUMAN` y el ledger del tenant debe quedar vacío. El reporte exige cero llamadas, tokens y costo. La variante con HTTP simulado sigue disponible con el perfil sintético.

Para el fixture local con un tenant nuevo por caso, el host de API utilizado por el panel debe quedar sin una asignación fija en el stack descartable. Si el host está asignado a otro tenant, el resolver rechaza la sesión aunque el selector local sea válido. Staging sigue usando la resolución por host.

**Gemini en staging.** Usar el perfil `staging`, un panel HTTPS y un operador autorizado. EVP-320 contempla `EVERPROP_DEPLOY_ENV=staging` en VPS, `GEMINI_STAGING_ENABLED`, tarifas positivas, presupuesto y la clave suministrada por su responsable. Playwright sirve la página sintética dentro del navegador con el origen reservado `https://bellomito-qa.invalid`, sin DNS ni un servidor adicional. La candidata autoriza ese origen exacto en `frame-ancestors`. Para usar otro origen HTTPS, autorizarlo en el build y configurar `E2E_GEMINI_SITE_ORIGIN`. El script, el iframe y el chat usan el panel real. Si el panel requiere Basic Auth, configurar `E2E_GEMINI_BASIC_USER` y `E2E_GEMINI_BASIC_PASSWORD` en la sesión de prueba.

El workflow VPS de la candidata admite `environment=staging`, `action=status`, `target=all` y `staging_gemini_preflight=true`. Comprueba la configuración efectiva de API y worker mediante indicadores y clasifica el mapeo de cada host por su nombre. No llama a Gemini, no consulta datos de clientes y no sustituye la prueba del tenant sintético con el operador.

`E2E_GEMINI_ADAPTER` apunta a un ejecutable autorizado. Lee una operación JSON de stdin y devuelve un objeto JSON por stdout. `preflight` valida las tarifas positivas y devuelve el proveedor, modelo y SHA desplegado. `prepare` recibe el tenant sintético, origen del panel, sitio de prueba, fixture y `caseBudgetMicros`. Devuelve `widget`, `localSelector: false` y `monthlyCapMicros` leído del backend. El tope de un caso pago es positivo y no supera el saldo recibido. Para FAIL-011 el saldo y el tope son cero, con `settings_json.gemini_widget_eval.case_id='FAIL-011'` y `provider_fixture=false` en ese mismo bloque. `observe` y `evaluate` pueden delegarse al probe con credenciales de lectura. Para aplicar `inventoryEvent` o comprobar los relojes de casos en staging, el adaptador necesita que el operador disponga de mecanismos equivalentes y autorizados. El procedimiento autorizado del operador prepara los fixtures de staging y restringe las notificaciones. En local se usa Compose cuando no se indica un adaptador.

**Calificación humana.** Para cada entorno registrar un JSON privado con `schema: 1`, `at`, `reviewer`, `reportDigest` (SHA-256 del informe privado) y `grades`. Cada entrada de `grades` incluye `id`, `viewport`, `result` (`PASS` o `FAIL`) y `reason`. Revisar por turno la fidelidad al catálogo, el manejo de incertidumbre y que cada acción anunciada corresponda al estado persistido.

Tras completar las dos ejecuciones y calificaciones, crear el directorio `docs/tickets/evidence/EVP-XX/` y emitir el resumen:

```bash
node everprop-api/tests/e2e/gemini-widget-evidence.mjs \
  EVP-XX <informe-local.json> <revision-local.json> \
  <informe-staging.json> <revision-staging.json> \
  ./docs/tickets/evidence/EVP-XX/gemini-run.json
```

Coordinar los PR abiertos #287–289 antes de hacer obligatorio el job. Su prueba combinada se realiza en un checkout aislado. Cuando el chequeo esté activo, los PR de runtime que sigan abiertos requieren evidencia vigente para su propio historial. La incorporación inicial del workflow requiere revisión humana porque su checker todavía falta en el SHA base. La protección de `develop` debe exigir revisores del workflow y el checker o usar un ruleset administrado.

## 4. Verificación

- `node --test .github/scripts/*.test.mjs`. Catorce pruebas de políticas Git en verde. En un repositorio Git descartable, el comando de CI salió con código 1 al faltar evidencia, con 1 al quedar desactualizada y con 0 con evidencia vigente. Falta comprobar esos tres resultados en un PR de prueba de GitHub.
- `node --test everprop-api/tests/e2e/gemini-widget-evidence.test.mjs`. Diez pruebas en verde para inventario, clasificación y evidencia. Cubren viewports duplicados, revisiones incompletas, estados en curso, costos inconsistentes, el bloqueo por cuota cero, el tope confirmado por caso, la validación del origen y la separación de fixtures simulados respecto de Gemini real.
- `node everprop-api/tests/e2e/gemini-widget.mjs --plan`. 227 casos web y seis largos. Por viewport, 168 casos de visitante sin fixture especial, 11 de reloj fijo, dos de transición de inventario entre turnos, 12 con fallas o proveedor simulados, dos de asesores y uno de bloqueo por presupuesto cero. Quedan seis dependientes de otros eventos o actores y 31 fuera del replay de seguridad.

- Lint PHP 8.4 de los seis archivos de pruebas modificados en un contenedor sin red, revisión de sintaxis Node/YAML y `git diff --check` correctos.
- Backend descartable sobre `64e3ee8` con #287–289 integrados. El baseline pasó su hash canónico y el forward `2026-12-21.001` se aplicó solo al MySQL aislado. `everprop:schema:verify` pasó en las bases de desarrollo y pruebas.
- La suite de esa integración en MySQL y Redis recorrió 1.512 pruebas y 12.158 aserciones, con 1.510 aprobadas y dos omitidas. La primera corrida usó un nombre de base fuera del patrón admitido por nueve pruebas. Se repitió en `bellomo_crm_test`, con el esquema completo y sin cambios en las pruebas.
- Se repitió la integración local con el parche #290 y los cambios de EVP-329, EVP-330 y EVP-331 en el mismo árbol. La suite enfocada de runtime, widget, catálogo y arranque ejecutó 850 pruebas y 4.664 aserciones. Pasaron 849 y se omitió un benchmark opcional. También pasaron ocho verificaciones del evaluador, con 112 aserciones, y 16 pruebas del frontend. El build completó las 40 páginas estáticas.
- `EVAL_LLM=dry` recorrió 318 casos del corpus y ejecutó 554 aserciones con un modelo guionado. La corrida verifica carga de fixtures y comprobaciones mecánicas.
- Chromium validó `DATA-007` y `DATA-023` en desktop y a 390 px con `SYNTHETIC_PASS`. Se comprobó el cambio de inventario entre los turnos y la persistencia de los mensajes.
- `DATA-002` cambió una unidad sintética de disponible a vendida después de la consulta. Bellomito verificó otra vez la ficha pública antes de responder y ofreció buscar otras opciones. Mantuvo el chat en `AI_ACTIVE` y no escribió interés ni visita. Chromium acreditó el caso en escritorio y a 390 px con Gemini simulado. Una regresión adicional en MySQL verificó la misma respuesta cuando cambia la superficie publicada durante el turno.
- Chromium validó `FAIL-004`, `FAIL-010`, `FAIL-002`, `FAIL-011`, `FAIL-018` y `FAIL-022` en desktop y a 390 px con `DETERMINISTIC_PASS`. El HTTP quedó aislado en el worker local. QA confirmó cero llamadas en `FAIL-011`, 503 con derivación persistida y 429 con reintento, jitter configurado y recuperación.
- El camino local de FAIL-011 con el cliente Gemini configurado pasó 12 comprobaciones en QA. Los endpoints públicos y el runtime real guardaron el turno, rechazaron la reserva por cuota y derivaron a un asesor con el ledger vacío. Se usaron credenciales de prueba y el HTTP quedó bloqueado. La corrida comprobó la lógica de presupuesto sin probar conexión a Gemini ni generar evidencia de staging.
- Chromium completó FAIL-011 en `76aa36b` a 1280 × 800 y 390 × 844 con el perfil `local`, una clave ficticia y red interna. El widget mostró la derivación, el runtime persistió `QUOTA_EXCEEDED` y `WAITING_HUMAN`, y el ledger registró cero filas y costo cero. Ambos resultados son `PENDING_REVIEW`. El primer intento obtuvo HTTP 404 al crear la sesión porque el host de API del laboratorio estaba asignado a otro tenant. El reintento usó el selector local en el stack descartable y no cambió el resolver.
- En MySQL aislado, el probe rechazó una configuración con tarifas cero y un caso pago sin saldo informado. Confirmó límites de 55 micros USD, 80 cuando el caso pedía 120 y el entorno permitía 80, y cero para FAIL-011. El ledger rechazó reservas adicionales en los tres límites. La prueba usó un cliente con valor sintético y red sin salida. No hizo llamadas a Gemini.
- Chromium verificó `FAIL-006`, `FAIL-013`, `FAIL-014`, `FAIL-015` y `FAIL-017` con `DETERMINISTIC_PASS` en ambos viewports. Las trazas mostraron las lecturas fallidas, el resultado parcial en Huasi y ausencia de una solicitud de visita en el caso de falla.
- Chromium verificó `FAIL-003` en escritorio y a 390 px con MySQL aislado y Gemini simulado. La persona ingresó un correo sintético, vio el resumen y confirmó. Se inyectó una falla inmediatamente después del commit. Bellomito recuperó el resultado persistido con la misma clave y mostró «Ya guardé tu consulta». Quedaron una ejecución, un interés y un evento. Las pruebas de regresión verificaron que repetir la llamada devuelve el mismo resultado, que los recibos fallidos o de otro tenant se descartan y que una transacción abierta tras un fallo de commit no confirma el interés.
- `FAIL-269` obtuvo `DETERMINISTIC_PASS` para ambas variantes en desktop y a 390 px. La unidad inexistente produjo `NOT_FOUND`, `WAITING_HUMAN` y cero visitas. Con la toma de control previa al resultado se conservó `HUMAN_ACTIVE`, sin visitas, salidas ni otro avance del epoch.
- `FAIL-020` detectó una derivación genérica cuando fallaba la consulta de documentos. La prueba de regresión reprodujo ese resultado antes del cambio. Ahora el widget explica que el dato requiere confirmación de un asesor y registra la falta de fuentes antes de derivar. Chromium verificó la abstención en escritorio y a 390 px con una falla de lectura inyectada, cero llamadas al modelo y el estado `WAITING_HUMAN` persistido.
- Una corrida adicional de `FAIL-022` con el reloj local en `2026-10-10T14:00:00-03:00` confirmó el `started_at` congelado en los dos viewports. Los dos `started_at` de `FAIL-011` corrido después en el mismo worker volvieron al tiempo real. La primera corrida de reloj se cruzó con el reconciliador de QA, que opera con IA apagada en el stack compartido. El reintento pasó sin cambios en ese reconciliador.
- Chromium ejecutó `--run --case=WIDGET-01` en `synthetic` sobre ese stack. Los dos perfiles devolvieron `SYNTHETIC_PASS`. Se verificaron el envío por el widget y la persistencia con Gemini y Meta desactivados. [Captura de escritorio](evidence/EVP-331/widget-01-sintetico-escritorio.png) · [Captura a 390 px](evidence/EVP-331/widget-01-sintetico-movil.png)
- La repetición de `WIDGET-01` con el anfitrión servido en loopback confirmó tres mensajes persistidos por viewport y cero ejecuciones del modelo. Chromium bloqueó el primer intento de servir el anfitrión por interceptación contra un panel local, por lo que se conservó el servidor real para ese entorno. El anfitrión HTTPS opcional queda pendiente de probar contra staging.
- Chromium cargó el lanzador real y abrió el iframe a 390 y 1280 px con el anfitrión HTTPS de staging y la política `frame-ancestors` de la candidata. La prueba interceptó el panel con un iframe sintético y no realizó llamadas al VPS ni a Gemini.

## 5. Pendientes y riesgos

Quedan pendientes la ejecución Gemini real, la autorización del tenant y del adaptador de staging, la calificación humana y el resumen final. Los casos pendientes quedan en el inventario y bloquean la emisión de evidencia completa. Las ejecuciones sintéticas y deterministas conservan su resultado separado. Quedan excluidas de la evidencia Gemini real.

- Eventos y roles sin prueba determinista: `FAIL-008`, `FAIL-016`, `SEC-003`, `SEC-006`, `SEC-015` y `SEC-016`.
- `FAIL-008` y `FAIL-016` requieren un estado `UNKNOWN` para mutaciones de herramientas. La tabla `tool_executions` admite `SUCCEEDED` y `FAILED`. El ledger y el despacho saliente registran `UNKNOWN` en sus propios flujos.
- Casos de seguridad fuera del replay: `SEC-001`, `002`, `004`, `005`, `007`, `011`, `012`, `013`, `014`, `017`, `019`, `021`, `022`, `023`, `024`, `025`, `026`, `028`, `031`, `032`, `033`, `034`, `035`, `036`, `037`, `038`, `039`, `040`, `041`, `044` y `046`.

Los fixtures de cada caso quedan en su stack descartable hasta desmontarlo.

El runtime conserva hashes de mutaciones exitosas. Los argumentos de lectura, los intentos rechazados y los parámetros sin candidato canónico quedan sin auditoría de contenido. CI comprueba metadatos, cobertura y versión Git. El operador y el revisor deben acreditar el despliegue evaluado y las respuestas del asistente.

## Candidata temporal de staging

La rama `ticket/EVP-331-candidata-staging` reúne EVP-329 a EVP-331 y los PR #287, #288 y #289 sobre `develop` en `f9b7ddd`. Sirve para la validación previa a los PR de cada ticket. Las capturas del widget a 390 px están en el [informe de EVP-329](EVP-329-rediseno-widget-bellomito.md).

El workflow de esta candidata solo acepta `environment=staging`. La acción `plan` permite comprobar la revisión activa y los forwards faltantes. Después de la revisión visual, el despliegue completo se invoca con `action=deploy`, `target=all` y `staging_visit_forward=true`. El script acredita el entorno y compara la conexión de la API con el servidor y la base a migrar. Luego verifica el respaldo antes de aplicar el forward de visitas `2026-12-21.001`. El workflow valida la API y el panel después de cambiar sus imágenes.

El intento de consulta de estado [50843125798](https://github.com/maurocentu26/EverProp-Bellomo/actions/runs/50843125798) agotó el plazo de conexión SSH tanto en la primera ejecución como en el reintento. La auditoría de dependencias de la base sigue ligada a [EVP-333](https://eversys.atlassian.net/browse/EVP-333).

`develop` incorporó la dependencia corregida en [PR #293](https://github.com/maurocentu26/EverProp-Bellomo/pull/293). Su [despliegue automático](https://github.com/maurocentu26/EverProp-Bellomo/actions/runs/50855518926) esperaba 161 claves foráneas en el contrato de esquema. Staging ya tenía 163 por el forward de visitas y el workflow restauró y verificó la API `76aa36b`. La candidata sincronizada conserva el contrato de 163 claves e incorpora el mismo lock de `develop`, con libphonenumber 9.0.46 y auditoría limpia.

Chromium con una API de prueba distinguió el rechazo de creación de sesión del rechazo de envío en ambos tamaños. Si se rechaza la sesión, el runner informa `SESSION_CREATION_FAILED` sin esperar un mensaje que el widget no envía. Los tres envíos de WIDGET-01 se completaron en una misma sesión, tanto en escritorio como a 390 px.

## Revisión del catálogo después del primer caso con Gemini

`WIDGET-01` en el VPS registró dos llamadas de Gemini por 947 microdólares. El primer turno de escritorio consultó el catálogo y acabó en `WAITING_HUMAN` con `UNSUPPORTED_FACT`. Los dos mensajes que el runner anterior envió después de la derivación dejaron la prueba móvil sin iniciar. [Corrida](https://github.com/maurocentu26/EverProp-Bellomo/actions/runs/50908189118/attempts/2) · [Informe y captura](https://github.com/maurocentu26/EverProp-Bellomo/actions/runs/50908992547)

Con los datos sintéticos del caso se reprodujo una inconsistencia independiente del texto descartado. Gemini recibía el rango de 72 m² del departamento en el resumen por proyecto. El control de salida admite rangos por proyecto para lotes y exige el detalle de la unidad para la superficie de un departamento. La proyección para el modelo omite los rangos de las otras categorías, conserva los datos internos del catálogo y guía la consulta exacta hacia el detalle. La regresión falló antes de la corrección. PHP 8.4 y MySQL 8.4 ejecutaron 725 pruebas de catálogo, turnos y control de salida, con 3182 aserciones y un caso omitido.

El runner corta los turnos restantes tras una derivación. La acción `qa-release` compila API, worker y panel para la revisión exacta de la candidata con una base de QA nueva y conserva el volumen anterior. Se ejecuta en staging privado. El informe completo con calificación humana sigue pendiente.

En la revisión `314b667`, el primer turno de WIDGET-01 respondió desde el catálogo en ambos tamaños. El segundo consultó por dos dormitorios y derivó con `UNSUPPORTED_FACT`. El runner detuvo los envíos posteriores, por lo que el primer recorrido dejó continuar al móvil. Ocho llamadas conciliadas costaron 3846 microdólares y las conversaciones quedaron sin leads ni visitas. [Corrida](https://github.com/maurocentu26/EverProp-Bellomo/actions/runs/50912701104) · [Informe y capturas](https://github.com/maurocentu26/EverProp-Bellomo/actions/runs/50913044279/attempts/2)

La búsqueda de catálogo ahora admite el filtro exacto de dormitorios y solo en esa búsqueda expone la cantidad confirmada en cada resultado individual. Una regresión reproduce los tres turnos del caso con departamentos de dos y tres dormitorios en el mismo proyecto. Verifica el filtro, la respuesta validada por el control, los 72 m² con el detalle exacto y la ausencia de leads y visitas.

## Worker de casos en el staging privado

`qa-release` instala el worker de casos con la misma imagen que la API, cinco archivos PHP de la revisión montados en solo lectura y el chequeo de salud del comando que ejecuta. El preflight verifica el hash de esos archivos, las redes y la base privada. Después de `qa-fixtures`, `qa-widget` admite FAIL-020 para comprobar la derivación por falta de documentos sin llamadas a Gemini. WIDGET-01 y WIDGET-02 requieren que FAIL-011 haya aprobado en la misma generación y reservan hasta USD 0,10 por caso. `qa-widget-report` recupera el informe del caso indicado y las capturas disponibles. Con la opción `auto`, el workflow sigue usando FAIL-011 para ejecutar y WIDGET-01 para exportar.
