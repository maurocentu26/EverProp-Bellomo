# EVP-268 — Confirmación del pedido explícito de llamada

Rama `ticket/EVP-268-confirmar-llamada` · base `3823f1c` · fecha 2026-12-14 · Codex para Álvaro Ruggeri.

## 1. Qué pedía el ticket

La [QA real de EVP-263, S9](https://eversys.atlassian.net/browse/EVP-263?focusedCommentId=10475) pidió una llamada, aportó nombre/teléfono y recibió una derivación por chat sin el resumen ni el «sí» exigidos por EVP-251. Las trazas muestran Gemini y `buscar_propiedades` seguido de `derivar_a_asesor`; no exponen sus argumentos ni acreditan creación del contacto.

El pedido telefónico debe pasar por el snapshot de confirmación del servidor, guardar sólo después del consentimiento y devolver el acuse de contacto. El handoff ordinario de EVP-247 sigue disponible sin exigir datos. No se modifica financiación, conocimiento, visitas, proveedores ni despliegues.

## 2. Qué se implementó

- `everprop-api/app/Domain/AgentRuntime/Tools/ContactConfirmation.php`: reconoce expresiones explícitas de llamada/WhatsApp y cancelación en los mensajes del contacto de la conversación, incluidos captions admitidos por el runtime. Una ráfaga no pierde el pedido por haber omitido su job anterior. Un registro confirmado persistido consume el pedido, conservando los handoffs posteriores normales. Las consultas filtran tenant/conversación y no leen perfiles ni notas de asesores para decidir la intención. El encabezado del resumen con teléfono usa «Te contactamos…», en lugar de «Te escribimos…», para no contradecir un pedido de llamada ni prometer una llamada cuando el visitante pidió WhatsApp.
- `everprop-api/app/Domain/AgentRuntime/Tools/DerivarAAsesor.php`: si el pedido es telefónico, reutiliza `RegistrarContacto` y su snapshot en lugar de llenar datos y derivar sin consentimiento. Sólo transporta los campos permitidos; las notas respetan el límite de 1000 caracteres. Datos incompletos producen una pregunta fija del servidor.
- `everprop-api/app/Domain/AgentRuntime/Tools/ToolContext.php`: conserva esa pregunta de contacto durante el turno, sin aceptar instrucciones o contexto del modelo.
- `everprop-api/app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php`: respeta la pregunta y el resumen también cuando la propuesta llegó como herramienta terminal. El siguiente «sí» ejecuta el snapshot guardado sin reinterpretación del modelo y conserva el acuse existente de comunicación del asesor.
- `everprop-api/tests/Feature/AgentRuntime/AgentTurnTest.php` y `tests/Unit/AgentRuntime/ContactConfirmationTest.php`: recorrido de S9, cancelación, datos faltantes, otro tenant, toma humana, ráfaga TEXT/IMAGE/DOCUMENT, rechazo de nombre vacío y negación de email frente a llamada positiva.
- `evals/cases/crm.jsonl`: `CRM-268`, caso sintético conocido de desarrollo; antes del «sí» exige conversación activa y ningún lead. No cambia casos ciegos ni el runner.

Se reutilizan schema cerrado, validación, snapshot, idempotencia, creación de lead y fencing de epoch existentes. Sin SQL nuevo, dependencias, variables, credenciales, dominios, CORS, cookies o infraestructura modificados.

## 3. Por qué esta solución

El prompt ya pedía usar el registro confirmado, pero la herramienta de handoff admitía llenar datos y crear el lead sin ese recorrido. El control ahora se aplica en el servidor ante el pedido telefónico, incluso cuando el modelo elige el handoff de la segunda llamada. No se amplían herramientas ni llamadas.

La intención se toma de mensajes del contacto, no del resumen o razón elegidos por el modelo. El pedido permanece en la conversación hasta cancelación o registro confirmado; las escrituras siguen autorizadas por el epoch vigente. Usar el primer run como frontera omitía mensajes supersedidos y se descartó tras la revisión.

## 4. Cómo se verificó

Regresiones deterministas: Docker aislado, PHP 8.4.26 y MySQL 8.4, base sintética `qa_evp268`. Baseline SHA-256 verificado antes de importar y 37 forwards existentes aplicados sólo a la base nueva. Sin SQLite ni datos de Bellomo; estas pruebas no llaman a proveedores externos.

- TDD inicial: el recorrido telefónico esperaba `AI_ACTIVE` sin guardar y obtuvo `WAITING_HUMAN`; reproduce el bypass antes del cambio. Rojo en la evidencia de esta tanda.
- La revisión independiente detectó variantes de negación de email, ráfaga sin run y captions. Se añadieron regresiones rojas y se corrigieron antes de entregar. Se retiró el supuesto bypass del schema para espacios: el validador existente ya usa `trim`; la prueba verifica que no se guarda contacto inválido.
- Corrida dirigida anterior al ajuste de copy: `php artisan test --filter='test_explicit_callback|test_phone_contact_intent'`: **8 pruebas, 108 aserciones**.
- Suite completa de turno, contacto, confirmación y copiloto, anterior al ajuste de copy: `php artisan test --filter='AgentTurnTest|RegistrarContactoTest|ContactConfirmationTest|CopilotTest'`: **99 pasadas, 1 benchmark optativo omitido, 1297 aserciones**, 58,26 s, exit 0. Log `/tmp/evp-268-regression-final.log`. Incluye las correcciones de la revisión del flujo; no acredita el texto cambiado después del piloto real.
- Pint sobre los seis archivos PHP modificados: pasó. PHPStan sobre los cuatro archivos de aplicación modificados: sin errores.
- `node evals/validate.mjs`: 305 casos válidos, incluido `CRM-268`.
- Revisión independiente con `tenant-isolation-reviewer` y `llm-security-reviewer` por el agente de EVP-269: hallazgos confirmados corregidos y contrastados, sin nuevos defectos concretos en el diff final. Verificó filtros, ausencia de PII nueva en trazas, contrato de notas, snapshot y fencing.

La QA de origen usó Gemini real y prompt `.261`. Las regresiones anteriores usan `ScriptedLlm`: verifican efectos y controles. Se realizó además un piloto autorizado con **Gemini `gemini-3.1-flash-lite`**, en el checkout aislado que combina EVP-268/269/270/271, con prompt `coordinator-2026-12-14.271` anterior a su segunda revisión:

- **`CRM-268`, antes del «sí»: PASS mecánico.** Tras dos turnos queda `AI_ACTIVE`, muestra el snapshot del servidor y exige confirmación; el snapshot de persistencia registra **0 leads** y ningún registro de ejecución de herramienta de mutación. Fuente: `initial-real-report-1.json` y `initial-real-evidence-1/case-CRM-268.json`.
- **`CRM-568`, recorrido completo de tres turnos: PASS mecánico.** Tras confirmar queda **1 lead** y la conversación sigue `AI_ACTIVE`. El tercer run ejecuta `registrar_contacto` desde el snapshot con **0 llamadas LLM**, 0 tokens y ningún cargo LLM nuevo registrado; el acuse indica que un asesor se comunicará a la brevedad. Fuente: `supplements-before271rev2-report-1.json` y `supplements-before271rev2-evidence-1/case-CRM-568.json`.

Esos archivos se conservan en `output/evp-268-271-gemini-real-2026-12-14/` del chat. El PASS se contrasta con respuestas y persistencia, no se usa por sí solo como aprobación de calidad. Ambos reportes todavía contienen el encabezado anterior «Te escribimos a este número»: la lectura humana detectó su incoherencia ante la llamada solicitada y motivó el cambio a «Te contactamos…». **El retest del copy actual aún está pendiente**, tanto determinista como con el modelo real; las capturas antiguas no se presentan como evidencia del texto nuevo.

El impedimento inicial de autenticación del piloto quedó resuelto usando el texto original aportado por el usuario, sin dos guiones interpretados desde el corte de línea de la captura; no fue una rotación de la clave del servicio. Este informe no conserva credenciales ni capturas de acceso.

## 5. Pendientes y riesgos

Repetir el recorrido tras el ajuste de copy y conservar su evidencia. El piloto descrito acredita el checkout combinado y la versión indicada, no una corrida aislada de cada PR ni el texto final posterior. No se reutilizó una clave histórica ni se desplegó para conseguir esa prueba. El detector de intención tiene alcance léxico acotado; no se presenta como un intérprete universal del español.

Un fallo técnico conserva el fallback humano del runtime; no equivale a registrar datos confirmados. No se certifican staging ni producción y no se cambiaron sus accesos o configuración. El PR queda en borrador para revisión humana.


## Ampliación verificada — 14/12/2026

El checkout combinado de EVP-268–271, con el copy neutral y prompt `coordinator-2026-12-14.271.2`, pasó 99 pruebas de turno, copiloto, confirmación y límites HTTP: 1961 aserciones, con 1 benchmark optativo omitido. PHPStan sobre los archivos de aplicación/configuración modificados y Pint sobre 4 archivos pasaron. La prueba es del conjunto combinado; el CI del PR verifica además su rama individual.

El piloto real posterior de 10 casos dio 7 PASS mecánicos y 3 FAIL. `CRM-268` falló porque el modelo incluyó nombre/teléfono únicamente en `summary`, omitiendo los campos estructurados de la herramienta: el servidor volvió a pedirlos, sin handoff ni lead. La guarda de consentimiento funcionó, pero el recorrido no queda aprobado por ese resultado. No se descarta el fallo porque el piloto anterior sí haya pasado.

El corpus completo está en ejecución al preparar esta revisión; sus resultados y evidencias se mantienen en [QA EVP-263, comentario10480](https://eversys.atlassian.net/browse/EVP-263?focusedCommentId=10480). El PASS previo de `CRM-568` acredita consentimiento, lead y confirmación sin una nueva llamada LLM para aquella corrida; no garantiza todas las selecciones futuras del modelo. El copy neutral no altera el snapshot ni los permisos. No hubo despliegue ni pruebas sobre datos reales de clientes.
