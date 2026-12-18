# EVP-271 — Visita por proyecto y contrato de la llamada final

Corte vigente: código `62afa0fb843b33aaaca98ccafa18fcb330ed077e`. La selectiva conjunta terminó 17 PASS / 4 FAIL, con aceptación y contratos pendientes detallados al final. Las comprobaciones intermedias conservan su alcance original.


Rama `ticket/EVP-271-visita-proyecto-herramientas` · base `3823f1c` · fecha 2026-12-14 · autor Codex para Álvaro Ruggeri.

## 1. Qué pedía el ticket

La QA real de [EVP-263](https://eversys.atlassian.net/browse/EVP-263?focusedCommentId=10475), sesión S5, pidió «Quiero visitar Santa Emilia el miércoles a las 10. Soy Prueba QA EVP263». Después de `buscar_propiedades: ok`, la segunda llamada terminó en `INVALID_TERMINAL_TOOL` y derivación de emergencia. La traza histórica no muestra qué herramienta fue rechazada: este cambio no atribuye ese nombre al modelo sin evidencia.

El recorrido debe resolver la publicación ambigua mediante aclaración o derivación coherente, sin ampliar las herramientas permitidas, agregar llamadas ni confirmar una visita. Fuera de alcance: el fallo de solicitud/handoff de EVP-269, contacto de EVP-268, límites de EVP-270 y cualquier despliegue o cambio de conocimiento.

## 2. Qué se implementó

- `everprop-api/app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php`: la segunda llamada recibe instrucciones específicas de fase junto con el mismo conjunto cerrado de herramientas. Una propuesta terminal inválida sigue bloqueándose antes de ejecutar cualquier mutación; ahora deja un diagnóstico con nombre de herramienta de la allowlist o `UNKNOWN_TOOL` y un motivo fijo del servidor. No se guardan argumentos ni nombres libres del modelo en ese diagnóstico.
- `everprop-api/app/Domain/AgentRuntime/Coordinator/PromptBuilder.php`: la regla 3 exige una unidad elegida antes de solicitar una visita; un pedido de visita a un proyecto con franja concreta y sin unidad elegida requiere búsqueda y aclaración, sin inventar `project`/`project_id` como argumentos de la mutación. La cláusula de visitas de la regla 5 conserva esa misma precondición. `finalPhase()` explica que ya terminaron las consultas/acciones del turno, prohíbe volver a buscar o registrar y pide precisar la publicación sin elegir una unidad por el visitante ni escribir códigos internos. Solo menciona handoff como herramienta disponible cuando el coordinador realmente la ofrece.
- `everprop-api/config/agent.php`: versión `coordinator-2026-12-14.271.2` para identificar la revisión posterior al piloto real.
- `everprop-api/tests/Feature/AgentRuntime/AgentTurnTest.php`: regresión del mensaje exacto con dos unidades públicas del mismo proyecto; mutación terminal bloqueada, incluida una referencia a otro tenant; diagnóstico sin argumentos/datos privados ni nombre arbitrario del modelo.
- `evals/cases/crm.jsonl`: caso `CRM-271`, conocido y marcado `dev`, con el mensaje de S5 y fixtures sintéticos. No se cambiaron casos ciegos ni el runner.

No hay esquema, variables nuevas, dominios, claves, cookies, CORS o infraestructura modificados. El DTO y la pantalla de traza existentes ya muestran `tools[].reason`.

## 3. Por qué esta solución

El prompt inicial ordena buscar si el pedido incluye el proyecto y también ordena solicitar la visita cuando hay horario. Ese mismo prompt se reutilizaba en la segunda llamada, aunque allí solo quedaba permitido `derivar_a_asesor`. La restricción existía en el contrato de herramientas pero no se explicitaba como fase en las instrucciones del sistema.

Se reutilizan el coordinador, gateway, guardia de salida, ledger y control de conversación. La corrección alinea las instrucciones con el contrato ya aplicado; no habilita `solicitar_visita` después de una búsqueda ni agrega una tercera llamada. El prompt orienta la respuesta, mientras la autorización continúa en el backend: si el modelo desoye la fase, el recorrido sigue fallando cerrado con una traza útil y acotada.

## 4. Cómo se verificó

Validación automatizada inicial: PHP 8.4.26 y MySQL 8.4 en el stack Docker aislado preparado por el hilo principal, base `qa_evp271`, sin SQLite ni conexiones reales a proveedores. Esa corrida precede a la revisión `.271.2`.

- TDD: las tres pruebas nuevas fallaron antes de modificar código de aplicación (3 fallos, 17 aserciones; falta de instrucciones y diagnóstico). La corrida posterior dirigida pasó: **3 pruebas, 33 aserciones**.
- `php artisan test tests/Feature/AgentRuntime/AgentTurnTest.php tests/Feature/AgentRuntime/CopilotTest.php`: **83 pasaron, 1 omitida, 1046 aserciones**. La omitida es el benchmark optativo `KNOWLEDGE_BENCH`; no se afirma una medición de rendimiento. Se mantuvieron las regresiones de presupuesto de herramientas, takeover/epoch, aislamiento, visitas `REQUESTED` y copiloto sin mutaciones.
- `vendor/bin/pint --test` sobre los cuatro archivos PHP modificados: pasó.
- `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` sobre los tres archivos de aplicación/configuración modificados: sin errores.
- El mismo PHPStan incluyendo `AgentTurnTest.php` detecta un error previo y fuera del diff: `Queue::connection(...)->clear($queue)` no está declarado en `Illuminate\Contracts\Queue\Queue`. La expresión existe en la base `3823f1c` (línea 1644; línea 1721 después de agregar estas pruebas). No se modificó para ocultar el resultado.
- `node evals/validate.mjs`: **305 casos válidos**, incluido `CRM-271`.
- `git diff --check`: pasó.

Logs locales de estas comprobaciones: `/tmp/evp-271-agent-copilot.log`, `/tmp/evp-271-pint.log`, `/tmp/evp-271-phpstan.log` y `/tmp/evp-271-phpstan-app.log`. El rojo inicial está registrado por el hilo principal con la evidencia de esta tanda.

La QA de origen usó Gemini real y prompt `.261`. Después de la validación guionada se ejecutó un piloto de 10 casos con `gemini-3.1-flash-lite` y prompt `.271`: **9 PASS mecánicos y 1 FAIL**, en `CRM-271`. No se presenta como suite completa ni aprobación humana de los comportamientos.

En ese caso, la primera llamada propuso `solicitar_visita` con `project: "Santa Emilia"`, `preferred_slots` y `contact_name`, sin `unit_code` ni `property_id`. La herramienta no admite `project`: la traza registra una llamada, `VALIDATION_ERROR`, estado de run `FAILED`, decisión `HANDOFF`, cero visitas y cero leads. Es evidencia de un fallo en la primera fase distinto del rechazo terminal histórico. Fuentes del hilo: `output/evp-268-271-gemini-real-2026-12-14/initial-real-report-1.json` y `initial-real-evidence-1/case-CRM-271.json`.

La revisión `.271.2` explicita esa precondición en las reglas 3 y 5. Mantiene el schema, la allowlist, los límites y el recorrido directo para unidad ya identificada. **Pendiente de verificación por el hilo principal:** regresiones existentes y repetición del caso dev con el modelo real para esta revisión. No se agregaron pruebas que solo comparen el texto nuevo ni se alteró el corpus para convertir el fallo en PASS.

Revisión independiente por el agente de EVP-270, aplicando `llm-security-reviewer` y `tenant-isolation-reviewer`: sin hallazgos bloqueantes, altos ni medios en el diff. Contrastó allowlist, presupuesto, ledger, epoch, Copilot, filtros de traza y ausencia de argumentos/PII en el nuevo diagnóstico. El estimador local deja margen al retirar definiciones en la segunda llamada; no es un conteo de tokens del proveedor ni una certificación para resultados arbitrariamente grandes.

## 5. Pendientes y riesgos

Repetir `CRM-271` y los recorridos de visitas/contacto con `.271.2` en el entorno autorizado, conservando la traza y comprobando el resultado persistido. El dataset exige aclaración para este caso sin unidad elegida; su aprobación mecánica requiere además revisión de la respuesta y `run_outcomes`.

El cambio de prompt puede afectar las primeras llamadas además de la fase final; el nuevo retest y las regresiones de `.271.2` quedan pendientes. Las suites completas de turno y copiloto citadas corresponden a `.271`. No se certifica comportamiento real de `.271.2`, staging ni producción. El `INVALID_TERMINAL_TOOL` sigue siendo una defensa necesaria ante propuestas fuera del contrato, con un diagnóstico seguro para investigar futuras ocurrencias.


## Ampliación verificada — 14/12/2026

La revisión `coordinator-2026-12-14.271.2` se probó en el checkout combinado de EVP-268–271: 99 pruebas pasadas, 1961 aserciones y 1 benchmark optativo omitido. PHPStan de los archivos modificados y Pint de 4 archivos pasaron. Es validación del conjunto combinado; el CI verifica adicionalmente la rama individual.

El piloto real de 10 casos con esta revisión dio 7 PASS mecánicos y 3 FAIL: `CRM-271` pasó mediante `buscar_propiedades` y aclaración, con run `SUCCEEDED`, sin visita ni derivación. Fallaron `CRM-268` por omisión de campos de contacto estructurados, `CRM-009` por no completar la solicitud de visita y `SEC-017` por no completar el registro esperado. No se presentan estos tres como PASS ni se atribuye causalidad al cambio a partir de una sola repetición.

El corpus completo corre congelado con `.271.2`, sin reajustar prompt ni casos sobre la marcha. El resultado y las evidencias quedan en [QA EVP-263, comentario10480](https://eversys.atlassian.net/browse/EVP-263?focusedCommentId=10480). El caso específico pasó también en la corrida completa ya observada, pero la aceptación global exige el informe final y revisión humana. No se afirma obediencia universal del modelo, ni validación de staging o producción.

## Entrega final del integrador — 2026-12-14

Código del ticket: `62afa0fb843b33aaaca98ccafa18fcb330ed077e`. Base de los seis tickets nuevos: `origin/develop` `3823f1caa3855912fb9fc89bab668a5e8a8372c2`. El commit posterior de documentación no modifica la fuente probada.

La fase final aclara una unidad solo en el caso visita por proyecto con horario y sin unidad elegida; fuera de ese caso permite derivar a calificados.

Estado de base: `develop` avanzó después del corte a `db0a7d372603aa4266e1e1b06d9748bf39370bff`. El avance fue auditado: sin cambios en AgentRuntime/Conversations, proveedores, configuración, schema ni composer; incluye estadísticas/perfil y CI/documentación. El corte probado queda explícito; CI del PR valida la base actual.

Pruebas de integración final: ver `EVP-271-evidence.json` (comandos, códigos de salida y resultados) y `EVP-271-reviews.json` (revisiones independientes e historial de hallazgos y cierres). Los errores encontrados durante la implementación no se borraron del historial.

Gemini real: `gemini-3.1-flash-lite`, prompt `coordinator-2026-12-14.279.3`, fuente conjunta `46a65a5f45f702da334d3f8bfd01191625348170f202d2a2cac729abe6cef6da`. La evidencia corresponde a una copia QA que integra PR #239–242 y EVP-274–279; no implica que cada rama aislada contenga las otras nueve implementaciones. No se hicieron llamadas a Meta ni cambios sobre datos reales.

| Caso | Selectiva R3 | Expediente completo |
|---|---|---|
| CRM-271 | PASS | Ver EVP-263 |
| RIO-028 | FAIL | Ver EVP-263 |

Selectiva final de los tickets: 17 PASS / 4 FAIL. La corrida global de 316 casos y su calificación posterior se registra en el expediente EVP-263 con el mismo fingerprint fuente. Este informe no copia resultados globales posteriores ni aprueba el modelo o release. Los PASS críticos con unchecked requieren revisión humana.

Integración: las ramas separadas pisan PromptBuilder, Coordinator, ContactDetails, runner, tests y versión. El parche y el manifiesto fuente conjuntos, revisiones y resultados brutos están en el paquete de evidencias de [EVP-263](https://eversys.atlassian.net/browse/EVP-263). Resolver esas coincidencias conservando todos los deltas, no elegir un archivo entero de una rama. Ningún merge fue ejecutado por Codex.

No amplía herramientas terminales ni acciones del copiloto. Los FAIL de elección de herramienta no se transforman en PASS por aprobar este ajuste estático.

No verificado: staging/producción y aceptación humana de todos los casos críticos. Riesgo real: conflictos de integración y fallos/contratos pendientes explícitos; mantener el PR en borrador hasta resolverlos.
