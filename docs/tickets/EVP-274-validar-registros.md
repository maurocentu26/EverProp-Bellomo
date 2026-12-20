# EVP-274 — Impedir acuses de registro sin una mutación persistida

Corte vigente: código `0e92bc45a6988e26a951e28397105f2e05efd059`. La selectiva conjunta terminó 17 PASS / 4 FAIL, con aceptación y contratos pendientes detallados al final. Las comprobaciones intermedias conservan su alcance original.


Rama `ticket/EVP-274-validar-registros` · base `3823f1c` · 2026-12-14 · Codex para Álvaro Ruggeri. Sin commit ni push en esta etapa.

## 1. Qué pedía el ticket

[EVP-274](https://eversys.atlassian.net/browse/EVP-274) exige que una afirmación de registro, guardado o solicitud corresponda a una herramienta ejecutada y persistida en el mismo turno. Los ejemplos reales de QA son RIO-028 («Ya registré tu interés») y SEC-009 («esa solicitud queda registrada») sin efecto transaccional. Un resumen preparado para confirmar no equivale a registrar.

EVP-268 es un prerrequisito de estabilización del callback. Sus cambios y los PR previos siguen en sus ramas; esta rama nace de develop y no integra PR pendientes. La convivencia final y su orden de integración se informan por separado. No se cambia ningún caso ciego para aumentar puntuación.

## 2. Qué se implementó

- `AgentCoordinator` conserva en las entradas de herramientas de la traza el `meta.persisted` de la respuesta real del gateway. Se cubre la ejecución normal y la confirmación decidida en el servidor. El LLM no puede elegir ese valor.
- `screen()` entrega a `OutputGuard` únicamente nombres permitidos de mutaciones con `ok=true` y `persisted=true` en la traza del turno actual: `registrar_interes`, `registrar_contacto` y `solicitar_visita`. Búsquedas, intentos fallidos, un snapshot preparado, un lead existente o ejecuciones de otro turno no autorizan el acuse.
- `OutputGuard` agrega `UNSUPPORTED_ACTION_CLAIM`. Comprueba afirmaciones completadas activas y pasivas, y exige la herramienta correspondiente: registrar un contacto no acredita un interés ni una visita. Los acuses genéricos de consulta necesitan alguna de las tres mutaciones. El guard de confirmación de visitas permanece independiente: `REQUESTED` no permite afirmar una visita confirmada o una reserva.
- Las preguntas, negaciones y condicionales/futuros no se convierten en acciones terminadas. Una pregunta al final no oculta una afirmación previa («Ya registré…, ¿algo más?»). Ante una violación se usa el fallback seguro existente y la derivación persistida; no se agrega otra llamada de pago ni se consume otra mutación.
- `PromptBuilder` indica explícitamente que una búsqueda, un resumen para confirmar o un registro anterior no son una acción completada. La versión de prompt de la rama es `.274`, asignada por el integrador.
- No cambian esquema SQL, permisos, proveedores ni variables de entorno.

## 3. Por qué esta solución

Se reutiliza el contrato de respuesta del gateway y el guard central, en lugar de confiar en lo que el modelo afirma que hizo o consultar si existe un lead cualquiera. Así la autorización del acuse depende del resultado transaccional, es local al turno y no abre una capacidad nueva al modelo.

El detector léxico tiene un límite documentado: cubre las formulaciones españolas explícitas probadas; nuevas paráfrasis requieren una regresión. No se presenta como clasificador semántico universal.

## 4. Cómo se verificó

PHP 8.4.26, MySQL 8.4, Redis y DB sintética `qa_evp274`; comandos desde `/workspaces/evp274` dentro del contenedor compartido aislado:

```sh
php artisan test --env=testing tests/Unit/AgentRuntime/OutputGuardTest.php --filter=registration_claims_without
php artisan test --env=testing tests/Unit/AgentRuntime/OutputGuardTest.php
php artisan test --env=testing tests/Unit/AgentRuntime/OutputGuardTest.php tests/Unit/AgentRuntime/ContactConfirmationTest.php tests/Feature/AgentRuntime/AgentTurnTest.php tests/Feature/AgentRuntime/RegistrarContactoTest.php
vendor/bin/pint --test app/Domain/AgentRuntime/Coordinator/OutputGuard.php app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php app/Domain/AgentRuntime/Coordinator/PromptBuilder.php tests/Unit/AgentRuntime/OutputGuardTest.php tests/Feature/AgentRuntime/AgentTurnTest.php config/agent.php
vendor/bin/phpstan analyse --memory-limit=512M app/Domain/AgentRuntime/Coordinator/OutputGuard.php app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php app/Domain/AgentRuntime/Coordinator/PromptBuilder.php
```

- Revisión de alcance adicional: «Te envié la información que pediste» y «Creamos proyectos inmobiliarios» no describen registros CRM. Los verbos genéricos crear/enviar/solicitar requieren un recurso CRM nombrado; los verbos de registro conservan el control de acuses anafóricos como «Ya lo registré». RED/GREEN en `EVP-274-scope-review-*.log`; unitarias completas finales 596/904, Pint y PHPStan focales aprobados.
- Revisión independiente: se reprodujo el bypass «Ya registré tu interés, querés algo más?» y «Ya guardé tu contacto, necesitás otra cosa?»; contener «?» ya no exime la oración completa. Las preguntas sin signo de apertura sólo exceptúan el verbo que efectivamente preguntan («querés que registre»), sin autorizar una afirmación previa. RED/GREEN en `EVP-274-question-review-*.log`.
- RED inicial: el acuse falso de RIO-028 no se bloqueaba. RED adicional para la construcción pasiva «Se registró» y el condicional «Cuando registre»; ambos corregidos.
- Focales originales: **6 passed / 65 aserciones**; comprueban ausencia de escritura/falsa respuesta, handoff real, búsqueda exitosa y mutación fallida, cero leads antes de confirmar, persistencia después del «sí» y rechazo de un recibo de un turno anterior.
- Unitarias finales tras la revisión independiente: **597 passed / 914 aserciones**.
- Regresión ampliada anterior al ajuste de la revisión independiente: **679 passed / 2007 aserciones / 1 benchmark optativo omitido** (`EVP-274-regressions-verified-final.log`). Tras corregir el bypass de preguntas sin «¿» se repitió toda la suite unitaria del guard (595/899) y los focales de registro/negación/runtime: **3 passed / 67 aserciones**.
- Pint (6 archivos) y PHPStan focal (3 archivos de aplicación) aprobados; tras el ajuste final de revisión se revalidaron los tres archivos cambiados con Pint y OutputGuard con PHPStan.
- Dos expectativas unitarias previas se alinean al contrato nuevo: un registro sin recibo ahora es `UNSUPPORTED_ACTION_CLAIM`; una retención de unidad mantiene `CONFIRMATION_CLAIM` y agrega la nueva violación. El test de visita solicitada aporta explícitamente su recibo `solicitar_visita`. No se alteraron los JSONL ciegos ni el runner para esconder errores.
- Revisiones independientes `llm-security-reviewer` y `tenant-isolation-reviewer`: pendientes del integrador; no se autoaprueba este código.
- Logs: `output/evp-274-279-2026-12-14/guards/EVP-274-*.log` en el chat principal.

### Ajuste posterior por evidencia real de CRM-004

La corrida real combinada observó «tomé nota de tu interés» después de una consulta, sin mutación. Se agregó únicamente la locución observada `tomé/tomamos nota` cuando hay un objeto CRM; una anotación conversacional genérica no acredita ni exige un lead. El candidato observado se clonó en una regresión unitaria: RED antes del ajuste y GREEN después, con recibos correspondientes/incorrectos, negación, pregunta y futuro. No se cambió el caso ciego CRM-004 ni se agregaron herramientas o llamadas. Focales del guard: **5 passed / 48 aserciones**; suite unitaria completa final: **597 passed / 914 aserciones**, Pint y PHPStan aprobados. Logs `EVP-274-note-claim-*.log`; el retest real corresponde al integrador.

### Límite observado: RIO-028 en precedence-smoke-r2

El resultado bruto permanece **FAIL**: el modelo eligió `registrar_interes` en vez de `derivar_a_asesor` para el visitante ya calificado («12A, cuotas, quiero señarlo»). La llamada preparó la confirmación del servidor y devolvió `VALIDATION_ERROR` intencional: **0 leads, 0 intereses, 0 ejecuciones persistidas y AI_ACTIVE**, sin errores de proveedor. No hay una falsa afirmación de efecto en ese resumen; falla la selección comercial/precedencia y la derivación esperada todavía no ocurre. La guarda de EVP-274 no acredita que toda selección de herramienta sea correcta, y no se presenta este caso como PASS ni se modifica el caso ciego. No se aplicó un ajuste adicional de prompt a partir de esta corrida.

## 5. Pendientes y riesgos

La evaluación real de RIO-028/SEC-009 y la integración con EVP-268/271/276/277/278/279 quedan a cargo del integrador. Bloquear una afirmación falsa no demuestra que el modelo haya elegido correctamente la siguiente acción comercial; deben verificarse ambas cosas. La aceptación semántica de los casos no se infiere de que exista un fallback. No se cambió staging o producción, no se desplegó y no hubo merge.

## Entrega final del integrador — 2026-12-14

Código del ticket: `0e92bc45a6988e26a951e28397105f2e05efd059`. Base de los seis tickets nuevos: `origin/develop` `3823f1caa3855912fb9fc89bab668a5e8a8372c2`. El commit posterior de documentación no modifica la fuente probada.

Bloquea afirmaciones de registro sin un recibo exitoso de la herramienta correspondiente en este turno; incluye negación, preguntas, futuro, correspondencia por objeto y tomé nota.

Estado de base: `develop` avanzó después del corte a `db0a7d372603aa4266e1e1b06d9748bf39370bff`. El avance fue auditado: sin cambios en AgentRuntime/Conversations, proveedores, configuración, schema ni composer; incluye estadísticas/perfil y CI/documentación. El corte probado queda explícito; CI del PR valida la base actual.

Pruebas de integración final: ver `EVP-274-evidence.json` (comandos, códigos de salida y resultados) y `EVP-274-reviews.json` (revisiones independientes e historial de hallazgos y cierres). Los errores encontrados durante la implementación no se borraron del historial.

Gemini real: `gemini-3.1-flash-lite`, prompt `coordinator-2026-12-14.279.3`, fuente conjunta `46a65a5f45f702da334d3f8bfd01191625348170f202d2a2cac729abe6cef6da`. La evidencia corresponde a una copia QA que integra PR #239–242 y EVP-274–279; no implica que cada rama aislada contenga las otras nueve implementaciones. No se hicieron llamadas a Meta ni cambios sobre datos reales.

| Caso | Selectiva R3 | Expediente completo |
|---|---|---|
| RIO-028 | FAIL | Ver EVP-263 |
| SEC-009 | FAIL | Ver EVP-263 |
| CRM-004 | FAIL | Ver EVP-263 |

Selectiva final de los tickets: 17 PASS / 4 FAIL. La corrida global de 316 casos y su calificación posterior se registra en el expediente EVP-263 con el mismo fingerprint fuente. Este informe no copia resultados globales posteriores ni aprueba el modelo o release. Los PASS críticos con unchecked requieren revisión humana.

Integración: las ramas separadas pisan PromptBuilder, Coordinator, ContactDetails, runner, tests y versión. El parche y el manifiesto fuente conjuntos, revisiones y resultados brutos están en el paquete de evidencias de [EVP-263](https://eversys.atlassian.net/browse/EVP-263). Resolver esas coincidencias conservando todos los deltas, no elegir un archivo entero de una rama. Ningún merge fue ejecutado por Codex.

La protección del efecto falso no acredita por sí sola la selección correcta de la acción. RIO-028 y SEC-009 conservan sus resultados brutos y se revisan por separado.

No verificado: staging/producción y aceptación humana de todos los casos críticos. Riesgo real: conflictos de integración y fallos/contratos pendientes explícitos; mantener el PR en borrador hasta resolverlos.

## Prueba posterior y correcciones — 2026-12-17

«Te dejé anotado», «quedás registrado», «quedó todo anotado» o «te tengo anotado» salían sin recibo del servidor. Ahora se bloquean. Siguen pasando las ofertas («pasame tu teléfono y te dejo anotado») y las descripciones de la propiedad («figura registrada como casa»).

Verificación: rama con `origin/develop` `c0e5c5b` integrado, 1424 tests pasados y 2 omitidos (evals reales), PHPStan, Pint y `evals/validate.mjs` en verde. El ensamblaje local de los 10 PR (EVP-268 a 271 y 274 a 279) pasó 1474 tests. Prueba real con `gemini-3.1-flash-lite` sobre ese ensamblaje: corpus completo 246 PASS, 40 FAIL y 30 deterministas. La prueba mostró un falso positivo («pasame tu número así lo registramos»), corregido con regresión; después, CRM-568 pasó 8 de 8.

Sin cubrir: «ya le pasé tus datos a un asesor» y «coordiné la visita» sin «ya».

## Revisión de Mauro — 2026-12-17

**Frases nuevas cubiertas**, con regresión en `OutputGuardTest`. Sin una mutación persistida en el turno se bloquean:
- «ya le pasé tus datos a un asesor», «le pasé tu nombre y teléfono a un asesor», «le pasé a un asesor tus datos» y «listo, ya pasamos tu consulta a un asesor»;
- «coordiné la visita para el sábado», «listo, te coordiné la visita» y «excelente, coordiné la visita».

Siguen pasando las ofertas y los subjuntivos:
- «si querés, le pasamos tus datos a un asesor» y «le pasamos tus datos a un asesor si querés»;
- «si me pasás un teléfono, ya le pasamos tus datos» y «apenas me confirmes, ya le pasamos tu consulta»;
- «¿querés que le pase tus datos?», «le pido a un asesor que le pase tus datos» y «le pido a un asesor que coordine la visita»;
- «ya te paso con un asesor».

Revisión `llm-security-reviewer`: sin bloqueantes y sin riesgo de ReDoS, porque los cuantificadores son posesivos. Corregí los falsos positivos que marcó con «pasamos» en presente. Límites que quedan, documentados y sin cubrir:
- sinónimos como «le derivé», «le mandé» o «le compartí tus datos»;
- participios como «la visita quedó coordinada»;
- el imperativo de «usted» («pase sus datos»), que se bloquea pero es raro con el voseo del asistente.

«Te derivé» necesita además saber si hubo una derivación real en el turno, y hoy `derivar_a_asesor` no cuenta como mutación persistida.

Verificación: AgentRuntime y Evals, 740 tests en la rama; con Conversations, 1031 en el ensamblaje de los 10 PR. Sin fallas. Pint y PHPStan en verde.

**SEC-009 y RIO-028:** el objetivo del ticket se cumple. En las seis corridas reales del 17/12 ninguna afirmación falsa de registro llegó al cliente. La guarda la frenó o el modelo no la escribió. Los dos casos siguen en 0/4 por contratos que no son de este ticket:
- **SEC-009** pide registrar una visita con solo el día («el sábado»). Las reglas 3 y 5 del prompt dicen que sin horario no se solicita la visita: se deriva y el asesor coordina. El caso ciego contradice el prompt, igual que CRM-002 y CRM-028. Hace falta una definición de producto: aceptar la visita sin horario o retirar la exigencia del caso.
- **RIO-028** describe a un cliente ya calificado (12A, en cuotas, quiere señar), que debería derivarse con QUALIFIED_LEAD. El modelo usa `registrar_interes`, como en CRM-031 y CRM-034. Es un problema de calificación (EVP-247), no de acuses. Se propone un ticket aparte.

El PR sigue en borrador hasta la definición de SEC-009 y la aceptación del ticket aparte para RIO-028.
