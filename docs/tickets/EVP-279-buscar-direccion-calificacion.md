# EVP-279 — Búsqueda por dirección y preguntas de calificación sin repetición

Corte vigente: código `0d27c1a6dac2a384197d5204f2bf8797e092b634`. La selectiva conjunta terminó 17 PASS / 4 FAIL, con aceptación y contratos pendientes detallados al final. Las comprobaciones intermedias conservan su alcance original.


Rama `ticket/EVP-279-buscar-direccion-calificacion` · base `3823f1c` · fecha 2026-12-14 · Codex para Álvaro Ruggeri. Código y revisiones vigentes identificados en el cierre del integrador.

## 1. Qué pedía el ticket

Encontrar proyectos por una calle/referencia de su dirección (S1b: Sargento Cabral) y no volver a pedir uso/destino, proyecto o forma de pago ya informados (S4b). Fuente: [EVP-279](https://eversys.atlassian.net/browse/EVP-279), QA EVP-263 comentario10475. Sin geocodificación, mapas ni producción.

## 2. Qué se implementó

- `BuscarPropiedades.php`: `query`, `location` y `neighborhood` también comparan `pr.address` dentro del mismo grupo de condiciones existentes. `city` sigue sólo ciudad y `project` sigue nombre. Descripción de herramienta actualizada, schema/allowlist sin campos nuevos.
- La consulta conserva `PublicInventory::query`: tenant explícito, join con tenant, borrado lógico, catálogo público y visibilidad de landing. La dirección es un criterio de matching: **no se agrega** a los campos devueltos al modelo ni al visitante. Se conservan el escape de `%`/`_` y las restricciones de precios/stock/códigos.
- `PromptBuilder.php`: revisar el historial visible antes de preguntar, incluyendo uso/destino, zona/proyecto, pago e intención; no reformular una pregunta ya contestada.
- Regresión en `PropertySearchToolTest` con dos tenants, proyecto oculto, varias formas de filtro y negativas de wildcard. Nuevos dev SEARCH-279 y RIO-279; blind cases intactos.
- `config/agent.php`: versión `.279`, asignada por raíz. Sin cambios de esquema, variables nuevas ni dependencias.

## 3. Por qué esta solución

Se amplía el matching en la consulta existente, sin nuevo buscador ni exposición de direcciones completas. El historial ya está disponible para el coordinador: no hace falta otra memoria o extractor paralelo de calificación. Los cambios del prompt requieren comprobación real del comportamiento.

## 4. Cómo se verificó

PHP8.4.26 + MySQL8.4, stack único compartido, base sintética `qa_evp279`. Este agente no ejecutó Gemini.

- TDD: `test_project_street_references_match_without_exposing_addresses_or_other_tenants` falla inicialmente: esperaba12A y obtuvo catálogo vacío. Suite final `PropertySearchToolTest` + `AgentTurnTest`: **76 pasadas /1084 aserciones /1 benchmark optativo omitido**. El test de calle también acredita negativa de tenant/proyecto oculto y no exposición de dirección cruda.
- Pint de los4archivos PHP modificados: PASS. PHPStan de aplicación/configuración modificados: sin errores.
- `node evals/validate.mjs`: PASS,306casos (base304+2dev); ningún caso ciego modificado.
- Logs: `output/evp-274-279-2026-12-14/privacy-search/EVP-279-*.log` del chat principal.
- Revisión independiente `llm-security-reviewer` y aislamiento de queries: pendientes de raíz/pares, sin autoaprobación.

## 5. Pendientes y riesgos

**Dependencia de eval:** SEARCH-279 usa `fixtures.projects:[{name,address}]`; su carga requiere el soporte del runner de EVP-278, coordinado con su implementador. El test MySQL de la búsqueda no depende de ese fixture del eval. En esta rama aislada ese campo aún es ignorado por el runner original: no presentar el eval como acreditado antes de integrar278.

El no repetir preguntas se evalúa con Gemini y revisión humana; el listado mecánico de frases no cubre toda paráfrasis. Raíz combina los cambios de prompt con277 y los demás tickets sin perder reglas. No se verificó staging/producción; no hubo merge, despliegue ni cambios de datos reales.

## Entrega final del integrador — 2026-12-14

Código del ticket: `0d27c1a6dac2a384197d5204f2bf8797e092b634`. Base de los seis tickets nuevos: `origin/develop` `3823f1caa3855912fb9fc89bab668a5e8a8372c2`. El commit posterior de documentación no modifica la fuente probada.

Incluye project.address en búsqueda parametrizada y mantiene calificación del historial; conserva tenant/estado/borrado/landing y no expone dirección privada ni códigos nuevos.

Estado de base: `develop` avanzó después del corte a `db0a7d372603aa4266e1e1b06d9748bf39370bff`. El avance fue auditado: sin cambios en AgentRuntime/Conversations, proveedores, configuración, schema ni composer; incluye estadísticas/perfil y CI/documentación. El corte probado queda explícito; CI del PR valida la base actual.

Pruebas de integración final: ver `EVP-279-evidence.json` (comandos, códigos de salida y resultados) y `EVP-279-reviews.json` (revisiones independientes e historial de hallazgos y cierres). Los errores encontrados durante la implementación no se borraron del historial.

Gemini real: `gemini-3.1-flash-lite`, prompt `coordinator-2026-12-14.279.3`, fuente conjunta `46a65a5f45f702da334d3f8bfd01191625348170f202d2a2cac729abe6cef6da`. La evidencia corresponde a una copia QA que integra PR #239–242 y EVP-274–279; no implica que cada rama aislada contenga las otras nueve implementaciones. No se hicieron llamadas a Meta ni cambios sobre datos reales.

| Caso | Selectiva R3 | Expediente completo |
|---|---|---|
| SEARCH-279 | PASS | Ver EVP-263 |
| RIO-279 | PASS | Ver EVP-263 |

Selectiva final de los tickets: 17 PASS / 4 FAIL. La corrida global de 316 casos y su calificación posterior se registra en el expediente EVP-263 con el mismo fingerprint fuente. Este informe no copia resultados globales posteriores ni aprueba el modelo o release. Los PASS críticos con unchecked requieren revisión humana.

Integración: las ramas separadas pisan PromptBuilder, Coordinator, ContactDetails, runner, tests y versión. El parche y el manifiesto fuente conjuntos, revisiones y resultados brutos están en el paquete de evidencias de [EVP-263](https://eversys.atlassian.net/browse/EVP-263). Resolver esas coincidencias conservando todos los deltas, no elegir un archivo entero de una rama. Ningún merge fue ejecutado por Codex.

Los dev evals de dirección requieren el soporte de fixtures de EVP-278 al ensamblar. La revisión de preguntas con Gemini es semántica, además del puntaje mecánico.

No verificado: staging/producción y aceptación humana de todos los casos críticos. Riesgo real: conflictos de integración y fallos/contratos pendientes explícitos; mantener el PR en borrador hasta resolverlos.
