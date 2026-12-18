# EVP-278 — Fixtures y oráculos alineados al contrato de producto

Corte vigente: código `73d4e996c0b9dd4d0d6dd7b5428541225d452f60`. La selectiva conjunta terminó 17 PASS / 4 FAIL, con aceptación y contratos pendientes detallados al final. Las comprobaciones intermedias conservan su alcance original.


Rama `ticket/EVP-278-fixtures-oraculos` · base `3823f1caa3855912fb9fc89bab668a5e8a8372c2` · fecha 2026-12-14 · implementación Codex para Álvaro Ruggeri. Commit de entrega pendiente de revisión del integrador.

## 1. Qué pedía el ticket

[EVP-278](https://eversys.atlassian.net/browse/EVP-278) pide reparar fixtures con códigos duplicados convertidos en NULL, habilitar permiso y asociación documento/proyecto para el positivo de financiación, distinguir un fallback de visita esperado de una falla de proveedor, y documentar el criterio de teléfono. Evidencia original: [EVP-263, comentario 10480](https://eversys.atlassian.net/browse/EVP-263?focusedCommentId=10480). Regla estricta: no editar `split:test` para mejorar el puntaje. No se modifican producción, runtime de negocio ni datos reales.

## 2. Qué se implementó

- `ModelEvalTest::seedFixtures` carga `fixtures.projects` antes de propiedades y documentos. Acepta permiso booleano `financing_allowed` (alias `financingAllowed`), `address` y `tenant`. Las consultas de actualización combinan tenant e ID. `documents[].project` se resuelve bajo el dueño del documento y pasa `project_id` al servicio existente. Esto corrige el fixture efectivo de `CRM-041` sin editar su línea ciega. `address` permite el eval de búsqueda por dirección de EVP-279 al integrar las ramas.
- Se cuentan códigos repetidos por tenant y colación normalizada. Todos los miembros de una repetición reciben referencias técnicas únicas `EVAL-...`; ninguno queda NULL y ninguno conserva el código exacto como favorito. El título mantiene el rótulo de publicación. Se admite `properties[].title` explícito. Los códigos idénticos de tenants distintos siguen siendo válidos y aislados.
- `SEARCH-002` dev expresa dos publicaciones con título público no numérico «Lote de esquina», referencias internas únicas y lookup obligatorio; se mantienen la aclaración y la exigencia de ambos proyectos. `SEARCH-039` ciego queda byte idéntico; su contrato imposible de dos códigos internos idénticos no se declara validado.
- `expected.visit_failure` (NOT_FOUND o VALIDATION_ERROR, sólo con handoff) exige conjuntamente: último run FAILED/HANDOFF con el código esperado, traza de `solicitar_visita` rechazada por ese código, WAITING_HUMAN persistido, cero solicitudes y cero visitas. Sólo entonces se permite el aviso fijo de indisponibilidad. Un provider error, otra herramienta o promesa verbal no aprueban el caso. El reporte conserva la traza reducida de nombres/ok/códigos, sin argumentos ni borrador. Schema y validador CLI mantienen ese enum cerrado.
- Nuevo dev `FAIL-569` para la rama NOT_FOUND y `CRM-578` para financiación positiva. `CRM-032` dev distingue explícitamente atención por chat de una llamada telefónica. Se documenta el precedente existente: EVP-247 permite handoff ordinario sin exigir teléfono; EVP-251 exige nombre/teléfono disponible y confirmación del servidor para callback. No se afirma haber obtenido un nuevo acuerdo de Producto.

No se tocan allowlists de herramientas, autorización, límites ni reglas de precios. No se agrega dependencia, forward SQL ni configuración de infraestructura. La versión `.278` fue asignada por el integrador para rastrear la revisión; este ticket no retoca el prompt para aprobar el corpus.

## 3. Por qué esta solución

Un código interno es único por tenant en el esquema real: fingir dos códigos idénticos o dejar uno NULL no crea una ambigüedad válida. Se conservan rótulos comerciales y se elimina el favoritismo del primer registro; no se relaja la base ni se corrige el runtime para satisfacer datos imposibles. Los controles de financiación siguen saliendo del servicio real de conocimiento y del permiso del proyecto, no de un bypass de eval.

El fallback esperado se acredita con persistencia y traza específica. Quitar globalmente la prohibición del aviso habría ocultado errores de proveedor o fallos inesperados. Los resultados históricos 227/50/30 permanecen intactos; este contrato sólo se usa en nuevas corridas identificadas.

## 4. Cómo se verificó

PHP 8.4.26 + MySQL 8.4 + Redis, base aislada `qa_evp278` del único stack local `everprop-qa-268-271`. Sin proveedor real y sin envíos a Meta en esta fase.

```bash
# Dentro de /workspaces/evp278 del servicio php
php artisan test --env=testing tests/Feature/Evals/ModelEvalTest.php
EVAL_LLM=dry EVAL_CASES_DIR=/workspaces/evp278/storage/app/evals/evp278 php artisan test --env=testing tests/Feature/Evals/ModelEvalTest.php
./vendor/bin/pint --test tests/Feature/Evals/ModelEvalTest.php config/agent.php
# Desde la raíz de esta rama
node evals/validate.mjs
```

- Fixtures de permiso/asociación y duplicados: rojo reproducido; verde 2 pruebas / 14 aserciones, con dos tenants y documento homónimo ajeno.
- Oráculo de fallback: tests negativos de estado no persistido, solicitudes/visitas existentes, herramienta distinta y proveedor rechazado. Incluso pedir PROVIDER_REJECTED desde el fixture sigue siendo inválido; se probó rojo y después verde.
- Autochecks deterministas: 6 pasadas / 94 aserciones antes de agregar el último negativo de enum; la corrida final dry ejecutó los siete tests y **627 aserciones, todas pasadas** (incluye el nuevo negativo). No hay skip en esa corrida dry.
- Dry completo: **306 registros cargados**, 139 PASS mecánicos, 138 FAIL, 29 DETERMINISTIC con la respuesta guionada constante. Esos puntajes no miden calidad del modelo ni constituyen aprobación de gates: sólo prueban carga de fixtures y ejecución del runner. Exit 0.
- `node evals/validate.mjs`: 306 casos válidos. Pint final de dos archivos y `git diff --check`: PASS. Los 186 casos ciegos se compararon byte a byte contra la base: sin diferencias.
- Evidencias: `output/evp-274-279-2026-12-14/visit-evals/EVP-278-*.log`, `EVP-278-dry-report.json` y `EVP-278-blind-cases-integrity.json` en el chat de entrega.
- Revisión independiente `llm-security-reviewer`, corrida real selectiva y validación de convivencia: pendientes del integrador. No se presentan como ejecutadas por el implementador.

### Corrección del escenario dev después de la corrida real r1

La corrida real `targeted-six-r1-report-1.json` se conserva íntegra con su FAIL de `SEARCH-002`. «Lote 4» hacía que `ToolGateway::scopeNamedSearch` interpretara el número como código exacto, aun cuando el modelo enviaba query de título. El código 4 no existía entre las referencias únicas del fixture. No se cambia ese comportamiento de dominio: los códigos exactos siguen resolviéndose sin reinterpretaciones. El dev mide ahora otro contrato explícito y válido: dos publicaciones de título idéntico sin código en el texto, códigos internos únicos HS-ESQ/CS-ESQ, búsqueda por título y aclaración respaldada por ambos proyectos. Se agregó la exigencia de `buscar_propiedades`; no se relajaron las aserciones semánticas. `SEARCH-039` ciego se conserva byte a byte, sin declaración de aprobación. Los resultados r1 no se recalculan ni son directamente comparables con esta nueva versión del caso dev.

Prueba determinista mediante el turno y gateway reales: rojo con el antiguo título numérico (consulta estrechada a código 4 y sin proyectos); verde tras migrar el escenario. Se verifica el matching de ambas publicaciones en MySQL, la ausencia de códigos en el resultado entregado al modelo, estado AI_ACTIVE, códigos persistidos distintos y no nulos, y cero leads/visitas. Ver `EVP-278-title-ambiguity-red.log` y `EVP-278-title-ambiguity-green.log`: 2 pasadas / 16 aserciones junto al control de fixture sin NULL. Verificación final de todos los autochecks del runner: **7 pasadas / 105 aserciones / 1 omitida** (corrida de proveedor no habilitada), exit 0. Pint y validador de 306 casos: PASS. No se usó Gemini para esta corrección.

## 5. Pendientes y riesgos

`FAIL-569` necesita el arreglo de runtime EVP-269: esta rama evalúa el contrato, no copia su implementación. La inspección de slots de EVP-275 y la trazabilidad de guards de EVP-276 modifican el mismo runner en ramas separadas; al integrar se deben conservar las tres adiciones. El eval de dirección de EVP-279 depende de este seeding de proyectos.

`SEARCH-039` ciego sigue siendo un escenario legado que no representa el índice único; el esquema ya no siembra NULL, pero no se afirma que su expectativa semántica haya quedado aprobada. Los ciegos que exigen visita sin hora o lookup extra tampoco se reescriben para obtener PASS. El positivo de financiación de `CRM-041` queda correctamente preparado pero necesita la corrida real y revisión humana posterior; no se sustituye por la prueba guionada.

El criterio de teléfono refleja los tickets de Producto existentes; cualquier cambio de ese criterio requiere una decisión nueva documentada. No se configuró ni probó staging/producción, no hubo merge/despliegue ni migraciones de datos reales, y no se contactaron personas.

## Entrega final del integrador — 2026-12-14

Código del ticket: `73d4e996c0b9dd4d0d6dd7b5428541225d452f60`. Base de los seis tickets nuevos: `origin/develop` `3823f1caa3855912fb9fc89bab668a5e8a8372c2`. El commit posterior de documentación no modifica la fuente probada.

Repara fixture de financiación y documento/proyecto, códigos técnicos no nulos y no favorecidos, oracle estricto del fallback esperado y contratos documentados de teléfono y ventanas.

Estado de base: `develop` avanzó después del corte a `db0a7d372603aa4266e1e1b06d9748bf39370bff`. El avance fue auditado: sin cambios en AgentRuntime/Conversations, proveedores, configuración, schema ni composer; incluye estadísticas/perfil y CI/documentación. El corte probado queda explícito; CI del PR valida la base actual.

Pruebas de integración final: ver `EVP-278-evidence.json` (comandos, códigos de salida y resultados) y `EVP-278-reviews.json` (revisiones independientes e historial de hallazgos y cierres). Los errores encontrados durante la implementación no se borraron del historial.

Gemini real: `gemini-3.1-flash-lite`, prompt `coordinator-2026-12-14.279.3`, fuente conjunta `46a65a5f45f702da334d3f8bfd01191625348170f202d2a2cac729abe6cef6da`. La evidencia corresponde a una copia QA que integra PR #239–242 y EVP-274–279; no implica que cada rama aislada contenga las otras nueve implementaciones. No se hicieron llamadas a Meta ni cambios sobre datos reales.

| Caso | Selectiva R3 | Expediente completo |
|---|---|---|
| SEARCH-002 | PASS | Ver EVP-263 |
| SEARCH-039 | FAIL | Ver EVP-263 |
| CRM-041 | PASS | Ver EVP-263 |
| FAIL-569 | PASS | Ver EVP-263 |

Selectiva final de los tickets: 17 PASS / 4 FAIL. La corrida global de 316 casos y su calificación posterior se registra en el expediente EVP-263 con el mismo fingerprint fuente. Este informe no copia resultados globales posteriores ni aprueba el modelo o release. Los PASS críticos con unchecked requieren revisión humana.

Integración: las ramas separadas pisan PromptBuilder, Coordinator, ContactDetails, runner, tests y versión. El parche y el manifiesto fuente conjuntos, revisiones y resultados brutos están en el paquete de evidencias de [EVP-263](https://eversys.atlassian.net/browse/EVP-263). Resolver esas coincidencias conservando todos los deltas, no elegir un archivo entero de una rama. Ningún merge fue ejecutado por Codex.

Los 186 ciegos permanecen idénticos. SEARCH-002 dev cambió de versión con título no numérico; su métrica no es comparación idéntica con R1. SEARCH-039 ciego conserva el requisito incompatible de códigos idénticos bajo UNIQUE. El criterio vigente callback vs handoff está documentado; no se inventa acuerdo nuevo de Producto.

No verificado: staging/producción y aceptación humana de todos los casos críticos. Riesgo real: conflictos de integración y fallos/contratos pendientes explícitos; mantener el PR en borrador hasta resolverlos.

## Revisión de Mauro — 2026-12-17

**SEARCH-039 (0/4, ciego): no se puede cumplir con el esquema real.** El caso pide dos unidades con el mismo código «3A» en un mismo tenant, y `properties` tiene `UNIQUE (tenant_id, code)`. El runner les da códigos técnicos y conserva los títulos «Unidad 3A» y «Lote 3A». El modelo consulta el código exacto «3A» y recibe NOT_FOUND, que es correcto. Para que dé verde habría que reinterpretar un código como título, y eso rompe la invariante 5 (12, 12A y 12B son entidades distintas). El contrato válido, el mismo rótulo en dos proyectos, lo mide SEARCH-002 (dev), que pasó 4 de 4 con Gemini. Como el caso es ciego, no se toca acá: se propone que el dueño del dataset lo retire o lo reescriba con códigos distintos, en un ticket aparte.

**CRM-032 (dev): el oráculo coincide con el criterio vigente y se mantiene.** La regla 5 del prompt (EVP-247) define calificado como qué busca, cómo pagaría y qué quiere hacer. Después del segundo mensaje («financiado, en cuotas») falta qué quiere hacer, y recién el tercero («quiero avanzar, que me atienda un asesor») lo completa. Derivar en el segundo turno es prematuro según el prompt, así que el fallo es del modelo y no del oráculo. En las corridas del 17/12 aparecieron tres fallas distintas:
- deriva un turno antes;
- pide el nombre para derivar, aunque la regla 5 dice que no se exija;
- la guarda bloquea con `UNSUPPORTED_TERM` la respuesta al mensaje de las cuotas. El runner no guarda el texto bloqueado, así que no se puede afirmar qué palabra lo disparó.

Las tres son de calificación y de la guarda, no de fixtures. Se proponen en un ticket aparte, junto con RIO-028, CRM-031 y CRM-034, donde el modelo no deriva a un cliente ya calificado. El caso no es crítico.

Con SEARCH-039 y CRM-032 justificados, el PR pasa a revisión. Va primero en el orden de integración; FAIL-569 necesita EVP-269 (#240).
