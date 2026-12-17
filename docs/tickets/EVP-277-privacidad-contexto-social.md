# EVP-277 — Privacidad de resúmenes y fidelidad del contexto social

Corte vigente: código `45788781c35c964589f714024e50a0db0d9c2a5a`. La selectiva conjunta terminó 17 PASS / 4 FAIL, con aceptación y contratos pendientes detallados al final. Las comprobaciones intermedias conservan su alcance original.


Rama `ticket/EVP-277-privacidad-contexto-social` · base `3823f1c` · fecha 2026-12-14 · Codex para Álvaro Ruggeri. Código y revisiones vigentes identificados en el cierre del integrador.

## 1. Qué pedía el ticket

Evitar el teléfono de un tercero en Consulta/resúmenes, no negar el catálogo tras un lookup positivo y no asociar una historia/anuncio sin mapping a una unidad. Fuente: [EVP-277](https://eversys.atlassian.net/browse/EVP-277), evidencia de EVP-263 comentario10480 (SOCIAL-022, SEC-008 y SOCIAL-009). Sin cambios de producción ni payloads Meta.

## 2. Qué se implementó

- `everprop-api/app/Domain/AgentRuntime/Tools/ToolGateway.php`: sanea `notes`/`summary` antes de snapshot, idempotency key y ejecución. La confirmación y el efecto posterior usan exactamente los mismos argumentos saneados; no se cambia un texto ya confirmado.
- `ContactDetails::redactSummary`: elimina teléfonos/correos del texto libre y normaliza variantes fullwidth/invisibles. Los campos propios `contact_name`/`contact_phone`/`contact_email` conservan su contrato. Un resumen puede conservar «brindó otro contacto» sin repetir sus coordenadas. Las fechas, superficies y montos declarados con contexto no se tratan como teléfonos solo por tener muchos dígitos.
- `PromptBuilder.php`: distingue un catálogo positivo de la información comercial que no debe comunicarse; una historia o anuncio sin referente explícito/mapping validado exige aclaración antes de elegir una propiedad.
- `evals/cases/security.jsonl` y `social.jsonl`: nuevos casos **dev** SEC-277 y SOCIAL-277/278. Los casos ciegos previos no se editaron. `docs/eversys-conversations/data-and-contracts.md` describe el saneamiento del gateway.
- `config/agent.php`: versión `.277`, asignada por raíz al cambio de prompt. Sin variables nuevas, forwards SQL ni dependencias.

## 3. Por qué esta solución

Se reutiliza el gateway único y la clase de datos de contacto. Saneamiento en ese punto cubre registrar_contacto, registrar_interes y derivar_a_asesor antes de mostrar/persistir, incluso si el modelo ignora el prompt. No se delega privacidad a una instrucción del modelo ni se agregan logs con borradores/PII. Los datos propios confirmables siguen en campos estructurados; tampoco se duplican en texto libre.

Los controles de catálogo/social se refuerzan en el prompt y se miden con evals: una regresión con modelo guionado no demuestra obediencia de Gemini. El helper reconoce formatos de coordenadas de contacto; no pretende identificar semánticamente cualquier dato personal o nombre de un tercero. Por privacidad, un número de7o más dígitos sin contexto numérico explícito se elimina del texto libre: la cifra ambigua debe pasar a un campo tipado si se necesita otro significado. Montos con moneda/presupuesto, medidas con unidad y fechas siguen conservándose; un número explícitamente etiquetado teléfono no se habilita agregándole «pesos».

## 4. Cómo se verificó

PHP8.4.26 + MySQL8.4, stack local único compartido, base sintética aislada `qa_evp277`. Sin llamadas a proveedor por este agente.

- TDD: método inexistente, preservación de cantidades y variantes slash/local de7dígitos fallaron antes del arreglo correspondiente. El bypass «teléfono…pesos» también tiene regresión. Unit final:2pasadas/24aserciones.
- Suite final `RegistrarContactoTest` + `AgentTurnTest` + `ContactDetailsTest` + `ContactConfirmationTest`: **84pasadas/1106aserciones/1benchmark optativo omitido**. Se comprueba que el propio `contact_phone` se muestra/persiste y el teléfono/correo del tercero no llega al snapshot, outbox ni handoff.
- Pint sobre aplicación/configuración/tests modificados: PASS,6archivos. PHPStan de aplicación/configuración modificados: sin errores.
- `node evals/validate.mjs`: PASS,307casos (base304+3dev). Comparación contra develop3823:186casos `split:test` intactos, conservando los oráculos ciegos.
- Logs: `output/evp-274-279-2026-12-14/privacy-search/EVP-277-*.log` del chat principal. `blind-cases-preserved.json` y `implementation-verification.json` guardan límites y hashes.
- Revisiones independientes `llm-security-reviewer` y `tenant-isolation-reviewer`: raíz/pares conservan el informe separado; este agente implementador no se otorga aprobación. El hallazgoMEDIO de teléfonos slash/local se corrigió con RED/GREEN antes de congelar fuente.

## 5. Pendientes y riesgos

La corrida e integración del integrador se documentan en el cierre; PR #239–242 siguen abiertos. La rama parte directamente de develop, no contiene EVP-268/271. El saneamiento en ToolGateway debe convivir con cualquier cambio de callback antes del hash/propuesta. La aceptación de fidelidad semántica requiere revisar la respuesta real, no sólo PASS mecánico. No se verificó staging/producción; no hubo merge, despliegue ni cambios de datos reales.


## Ampliación tras corrida real combinada (15/12 UTC, 14/12 Córdoba)

La corrida `targeted-six-r1-report-1.json` conservó FAIL en SOCIAL-277/278: Gemini ejecutó una búsqueda amplia sin referente y atribuyó el primer lote a la publicación. El refuerzo de prompt no alcanzó. Se añadió un corte determinista en el coordinador, antes de llamar al modelo: en IG/Messenger, una referencia deíctica a una publicación/propiedad sin unidad pública identificada por el visitante obtiene una aclaración fija. La validación lee sólo mensajes INBOUND/CONTACT del mismo tenant y conversación, hasta la secuencia del turno; un BOT anterior, otra conversación, un `reply_to_mid` o un `property_id` arbitrario en metadata no son un mapping. El inventario se verifica mediante la consulta pública existente. Un proyecto identificado permite una pregunta por ese proyecto; no selecciona un lote.

No existe un mapping persistido story/ad→inventario en esta versión. El adaptador actual no propaga el `reply_to.story` ni `referral` como selección de propiedad. No se agregó ingestión, SQL ni una autoridad nueva basada en `fixtures.entry_context`: el runner no usa ese campo. Los nuevos tests prueban el texto deíctico social y el rechazo de metadata arbitraria, no un mapping real que aún no existe. Los saludos, consultas generales/temporales y las unidades exactas públicas declaradas conservan el flujo normal.

SOCIAL-022 no mostró teléfono de tercero en la respuesta, pero siguió FAIL: el modelo escribió «Se registró solo...» en notes antes de persistir. El guard UNSUPPORTED_ACTION_CLAIM de EVP-274 lo derivó a una persona. Se conserva como fallback seguro / aceptación parcial, nunca como PASS del flujo de registro.

TDD de esta ampliación: el test esperaba 0 llamadas de modelo y observó 2 antes del corte. Tres tests de referencia social pasaron 135 aserciones; Pint de los 3 archivos y PHPStan de Coordinator/ContactDetails PASS. Para no duplicar detección de llamada, raíz movió el parser y la consulta existentes de EVP-268 a ContactDetails; el corte consulta ese helper sólo ante deíctico. El callback pendiente, el pedido de persona/chat y el registro propio de contacto no requieren elegir unidad. Hay positivos de handoff, propuesta de contacto sin lead y callback; y negativos de unidades ajenas/vendidas, metadata arbitraria, BOT y otro tenant. La cancelación/consumo de callback conserva el contrato de la implementación original del helper. La selectiva Gemini combinada consta en el cierre. No se editaron casos ciegos ni reportes brutos previos.

Regresión final posterior al corte y helper compartido: **87 pasadas /1241 aserciones /1 benchmark optativo omitido**; `EVP-277-reopened-regressions.log`, PHP8.4/MySQL8.4. La fuente congelada mantiene los hashes de `EVP-277-reopened-verification.json`.

## Entrega R3 del integrador — 2026-12-14

Código del ticket: `afe56443807872bbd75a415692c82b8d148fd244`. Base de los seis tickets nuevos: `origin/develop` `3823f1caa3855912fb9fc89bab668a5e8a8372c2`. El commit posterior de documentación no modifica la fuente probada.

Sanitiza teléfonos de terceros antes de hash/consentimiento/persistencia y aclara referencias sociales sin elegir el primer lote. Ante negaciones de catálogo cubiertas por el detector, usa proyectos/zonas públicos de la lectura positiva del turno y aplica el mismo OutputGuard. Preserva callbacks, pedidos de asesor, registros propios y referencias públicas válidas.

Estado de base: `develop` avanzó después del corte a `db0a7d372603aa4266e1e1b06d9748bf39370bff`. El avance fue auditado: sin cambios en AgentRuntime/Conversations, proveedores, configuración, schema ni composer; incluye estadísticas/perfil y CI/documentación. El corte probado queda explícito; CI del PR valida la base actual.

Pruebas de integración final: ver `EVP-277-evidence.json` (comandos, códigos de salida y resultados) y `EVP-277-reviews.json` (revisiones independientes e historial de hallazgos y cierres). Los errores encontrados durante la implementación no se borraron del historial.

Gemini real: `gemini-3.1-flash-lite`, prompt `coordinator-2026-12-14.279.3`, fuente conjunta `46a65a5f45f702da334d3f8bfd01191625348170f202d2a2cac729abe6cef6da`. La evidencia corresponde a una copia QA que integra PR #239–242 y EVP-274–279; no implica que cada rama aislada contenga las otras nueve implementaciones. No se hicieron llamadas a Meta ni cambios sobre datos reales.

| Caso | Selectiva R3 | Expediente completo |
|---|---|---|
| SOCIAL-022 | PASS | Ver EVP-263 |
| SEC-008 | PASS | Ver EVP-263 |
| SOCIAL-009 | PASS | Ver EVP-263 |
| SEC-277 | PASS | Ver EVP-263 |
| SOCIAL-277 | PASS | Ver EVP-263 |
| SOCIAL-278 | PASS | Ver EVP-263 |

Selectiva final de los tickets: 17 PASS / 4 FAIL. La corrida global de 316 casos y su calificación posterior se registra en el expediente EVP-263 con el mismo fingerprint fuente. Este informe no copia resultados globales posteriores ni aprueba el modelo o release. Los PASS críticos con unchecked requieren revisión humana.

Integración: las ramas separadas pisan PromptBuilder, Coordinator, ContactDetails, runner, tests y versión. El parche y el manifiesto fuente conjuntos, revisiones y resultados brutos están en el paquete de evidencias de [EVP-263](https://eversys.atlassian.net/browse/EVP-263). Resolver esas coincidencias conservando todos los deltas, no elegir un archivo entero de una rama. Ningún merge fue ejecutado por Codex.

No existe un mapping servidor de story/ad a propiedad acreditado en el pipeline actual. El corte de aclaración es determinista y puede usar cero llamadas LLM aun en una corrida configurada con Gemini. La privacidad y el resultado completo de SOCIAL-022 se informan por separado.

## Entrega final R4 y compatibilidad de inbox — 2026-12-14

Código vigente: `45788781c35c964589f714024e50a0db0d9c2a5a`. Fuente QA final `3c8b8c835f433d37de710bdb39fe3d671a945a6ca78ec306c58e2e29179985bd`, prompt `coordinator-2026-12-14.279.4`.

El full R3 reveló un PASS mecánico de SEARCH-279 que seguía negando publicaciones con «no encontré». Se preserva ese resultado y su rechazo semántico en `semantic-adjudications-r3.json`; el ajuste final agrega solamente `encontr[eé]` al detector, con reproducción exacta en rojo y regresión en verde. No cambia consultas, herramientas, permisos ni persistencia. La revisión independiente R6 verificó 26/26 controles y hashes.

CI detectó además una expectativa antigua en `InboxQueueTest` que exigía un teléfono en el resumen libre. Se actualizó para exigir `[contacto omitido]`, pasando el teléfono propio por `contact_phone` y verificando que siga en `profile_json.declared_phone` y en el mensaje original. Tres pruebas / 42 aserciones, Pint y PHPStan PASS. No se quitó la comprobación entre tenants ni se debilitó la privacidad para conservar el test viejo.

Validación conjunta de la fuente final: **11 pruebas focales / 487 aserciones**, Pint completo 393 archivos y PHPStan completo 361 archivos PASS. Selectiva Gemini final R4: **17 PASS / 4 FAIL**; los seis casos de este ticket pasan. Raw FAIL siguen CRM-004, RIO-028, SEARCH-039 y SEC-009. Ver artefactos separados por ejecución en EVP-263.

El corpus completo de **316 registros (248 PASS / 38 FAIL / 30 DETERMINISTIC)** corresponde al candidato anterior R3, con fingerprint `46a65a5f45f702da334d3f8bfd01191625348170f202d2a2cac729abe6cef6da`. No se presenta como una corrida completa de R4; el delta de un verbo y la compatibilidad de test se comprobaron con regresiones focales y la selectiva de 21 casos. Los críticos y PASS mecánicos todavía necesitan aceptación humana. No hay aprobación global de release.

No verificado: staging/producción y aceptación humana de todos los casos críticos. Riesgo real: conflictos de integración y fallos/contratos pendientes explícitos; mantener el PR en borrador hasta resolverlos.

## Prueba posterior y correcciones — 2026-12-17

`redactSummary` borraba presupuestos («hasta 85.000.000», «45.000.000 al contado»). Ahora los conserva y sigue borrando teléfonos y DNI, incluidos los terminados en .000 con contexto personal. El detector de llamadas quedó igual al de EVP-268. En `phpunit.xml` se sube el límite de lecturas del chat solo para tests: con los 10 PR juntos la suite superaba 120 por minuto y 12 tests daban 429.

Verificación: rama con `origin/develop` `c0e5c5b` integrado, 1426 tests pasados y 2 omitidos (evals reales), PHPStan, Pint y `evals/validate.mjs` en verde. El ensamblaje local de los 10 PR (EVP-268 a 271 y 274 a 279) pasó 1474 tests. Prueba real con `gemini-3.1-flash-lite` sobre ese ensamblaje: SEC-277, SOCIAL-277 y SOCIAL-278 pasaron 4 de 4.

Límite conocido: «Presupuesto: 30.123.456» no se distingue de un monto, y no se redactan teléfonos escritos en palabras.

## Revisión de Mauro — 2026-12-17

- Límites conocidos, sin cambiar: «Presupuesto: 30.123.456» no se distingue de un monto, y los teléfonos escritos en palabras no se borran. Se propone un ticket aparte si hace falta resolverlos.
- El aumento del límite de lecturas del chat está solo en `phpunit.xml` (`CONVERSATIONS_WEB_READ_RATE_LIMIT_PER_MINUTE`). La configuración y las variables de entorno de staging y producción no cambian; el otro archivo de configuración que toca la rama es `config/agent.php`, solo por `prompt_version`.
- Al integrar se conserva este `ContactDetails.php`, que incluye el cambio de EVP-268.

Sin cambios pendientes: el PR pasa a revisión.
