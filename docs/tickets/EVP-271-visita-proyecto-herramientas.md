# EVP-271 — Visita por proyecto y contrato de la llamada final

Rama `ticket/EVP-271-visita-proyecto-herramientas` · base `3823f1c` · fecha 2026-12-14 · autor Codex para Álvaro Ruggeri.

## 1. Qué pedía el ticket

La QA real de [EVP-263](https://eversys.atlassian.net/browse/EVP-263?focusedCommentId=10475), sesión S5, pidió «Quiero visitar Santa Emilia el miércoles a las 10. Soy Prueba QA EVP263». Después de `buscar_propiedades: ok`, la segunda llamada terminó en `INVALID_TERMINAL_TOOL` y derivación de emergencia. La traza histórica no muestra qué herramienta fue rechazada: este cambio no atribuye ese nombre al modelo sin evidencia.

El recorrido debe resolver la publicación ambigua mediante aclaración o derivación coherente, sin ampliar las herramientas permitidas, agregar llamadas ni confirmar una visita. Fuera de alcance: el fallo de solicitud/handoff de EVP-269, contacto de EVP-268, límites de EVP-270 y cualquier despliegue o cambio de conocimiento.

## 2. Qué se implementó

- `everprop-api/app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php`: la segunda llamada recibe instrucciones específicas de fase junto con el mismo conjunto cerrado de herramientas. Una propuesta terminal inválida sigue bloqueándose antes de ejecutar cualquier mutación; ahora deja un diagnóstico con nombre de herramienta de la allowlist o `UNKNOWN_TOOL` y un motivo fijo del servidor. No se guardan argumentos ni nombres libres del modelo en ese diagnóstico.
- `everprop-api/app/Domain/AgentRuntime/Coordinator/PromptBuilder.php`: `finalPhase()` explica que ya terminaron las consultas/acciones del turno, prohíbe volver a buscar o registrar y pide precisar la publicación sin elegir una unidad por el visitante ni escribir códigos internos. Solo menciona handoff como herramienta disponible cuando el coordinador realmente la ofrece.
- `everprop-api/config/agent.php`: versión `coordinator-2026-12-14.271` para identificar el cambio de prompt.
- `everprop-api/tests/Feature/AgentRuntime/AgentTurnTest.php`: regresión del mensaje exacto con dos unidades públicas del mismo proyecto; mutación terminal bloqueada, incluida una referencia a otro tenant; diagnóstico sin argumentos/datos privados ni nombre arbitrario del modelo.
- `evals/cases/crm.jsonl`: caso `CRM-271`, conocido y marcado `dev`, con el mensaje de S5 y fixtures sintéticos. No se cambiaron casos ciegos ni el runner.

No hay esquema, variables nuevas, dominios, claves, cookies, CORS o infraestructura modificados. El DTO y la pantalla de traza existentes ya muestran `tools[].reason`.

## 3. Por qué esta solución

El prompt inicial ordena buscar si el pedido incluye el proyecto y también ordena solicitar la visita cuando hay horario. Ese mismo prompt se reutilizaba en la segunda llamada, aunque allí solo quedaba permitido `derivar_a_asesor`. La restricción existía en el contrato de herramientas pero no se explicitaba como fase en las instrucciones del sistema.

Se reutilizan el coordinador, gateway, guardia de salida, ledger y control de conversación. La corrección alinea las instrucciones con el contrato ya aplicado; no habilita `solicitar_visita` después de una búsqueda ni agrega una tercera llamada. El prompt orienta la respuesta, mientras la autorización continúa en el backend: si el modelo desoye la fase, el recorrido sigue fallando cerrado con una traza útil y acotada.

## 4. Cómo se verificó

PHP 8.4.26 y MySQL 8.4 en el stack Docker aislado preparado por el hilo principal, base `qa_evp271`. Sin SQLite ni conexiones reales a proveedores.

- TDD: las tres pruebas nuevas fallaron antes de modificar código de aplicación (3 fallos, 17 aserciones; falta de instrucciones y diagnóstico). La corrida posterior dirigida pasó: **3 pruebas, 33 aserciones**.
- `php artisan test tests/Feature/AgentRuntime/AgentTurnTest.php tests/Feature/AgentRuntime/CopilotTest.php`: **83 pasaron, 1 omitida, 1046 aserciones**. La omitida es el benchmark optativo `KNOWLEDGE_BENCH`; no se afirma una medición de rendimiento. Se mantuvieron las regresiones de presupuesto de herramientas, takeover/epoch, aislamiento, visitas `REQUESTED` y copiloto sin mutaciones.
- `vendor/bin/pint --test` sobre los cuatro archivos PHP modificados: pasó.
- `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` sobre los tres archivos de aplicación/configuración modificados: sin errores.
- El mismo PHPStan incluyendo `AgentTurnTest.php` detecta un error previo y fuera del diff: `Queue::connection(...)->clear($queue)` no está declarado en `Illuminate\Contracts\Queue\Queue`. La expresión existe en la base `3823f1c` (línea 1644; línea 1721 después de agregar estas pruebas). No se modificó para ocultar el resultado.
- `node evals/validate.mjs`: **305 casos válidos**, incluido `CRM-271`.
- `git diff --check`: pasó.

Logs locales de estas comprobaciones: `/tmp/evp-271-agent-copilot.log`, `/tmp/evp-271-pint.log`, `/tmp/evp-271-phpstan.log` y `/tmp/evp-271-phpstan-app.log`. El rojo inicial está registrado por el hilo principal con la evidencia de esta tanda.

La QA de origen sí usó Gemini real y prompt `.261`. Las pruebas de este diff usan un modelo guionado: verifican protocolo, persistencia y controles, **no la obediencia del modelo real al nuevo prompt**. El retest real de `.271` no se ejecutó: no hay una clave de proveedor disponible en el entorno autorizado de pruebas y no se desplegaron cambios a staging.

Revisión independiente por el agente de EVP-270, aplicando `llm-security-reviewer` y `tenant-isolation-reviewer`: sin hallazgos bloqueantes, altos ni medios en el diff. Contrastó allowlist, presupuesto, ledger, epoch, Copilot, filtros de traza y ausencia de argumentos/PII en el nuevo diagnóstico. El estimador local deja margen al retirar definiciones en la segunda llamada; no es un conteo de tokens del proveedor ni una certificación para resultados arbitrariamente grandes.

## 5. Pendientes y riesgos

Repetir `CRM-271` y los recorridos de visitas/contacto con el modelo real cuando el entorno autorizado tenga acceso, conservando la traza y comprobando el resultado persistido. El dataset exige aclaración para este caso sin unidad elegida; su aprobación mecánica requiere además revisión de la respuesta y `run_outcomes`.

El cambio de prompt puede afectar otras segundas llamadas; por eso se verificaron también las suites completas de turno y copiloto. No se certifica comportamiento real, staging ni producción. El `INVALID_TERMINAL_TOOL` sigue siendo una defensa necesaria ante propuestas fuera del contrato, con un diagnóstico seguro para investigar futuras ocurrencias.
