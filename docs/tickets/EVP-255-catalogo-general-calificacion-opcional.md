# EVP-255 — [IA] Responder consultas generales por proyecto/zona sin listar códigos de unidad e incorporar calificación opcional

Rama `ticket/EVP-255-catalogo-general-calificacion-opcional` (desde `develop` `132731d`) · fecha 2026-12-13 · agente para Mauro Centurión

## 1. Qué pedía el ticket

Resolver consultas abiertas y generales de catálogo (ej. "Quería información sobre lotes!", "¿qué lotes tienen?") presentando primero un panorama general de los proyectos y zonas con oferta del tenant, sin listar códigos internos de unidades (`73-AP1-1`, etc.) e incorporando una invitación de calificación estrictamente opcional, preservando estrictamente las invariantes de `EVP-200`:
- **Visibilidad agregada sin sesgo de `limit = 5`**: Si las 5 propiedades más recientemente modificadas pertenecen a un solo proyecto, el visitante debe poder conocer los demás proyectos y zonas con oferta pública activa.
- **Sin códigos de unidad en consultas generales**: Reservar `unit_code` (`73-AP1-1`, etc.) exclusivamente para consultas sobre unidades específicas o pedidos puntuales de opciones/códigos.
- **Calificación opcional y no invasiva**: Invitar al final a indicar zona/barrio o presupuesto aproximado (máximo 1 pregunta por turno dentro del límite de 4 oraciones). Si el visitante no responde o cambia de tema (ej. "solo quería saber qué tienen"), no insistir ni condicionar mostrar opciones.
- **Monto sin moneda**: Si el cliente menciona un monto sin moneda (ej. "tengo 50 mil"), no asumir USD ni ARS ni convertir monedas, y no repetir la cifra numérica; preguntar en qué moneda es.
- **Preservación estricta de EVP-200**: No filtrar por `budget` en `buscar_propiedades`, no usar `"disponible"` ni `"disponibles"` para unidades/lotes, no informar precios ni cuotas, y registrar presupuestos declarados con moneda en `notes`/`summary` del lead.
- **OutputGuard y Copilot**: Validar que los proyectos y zonas devueltos pasen `OutputGuard` sin falsos rechazos (`UNSUPPORTED_LOCATION`), y habilitar el mismo comportamiento en borradores de Copilot (`COPILOT_TOOLS`).

Fuera de alcance: columnas nuevas en la base de datos para presupuesto o zona preferida, flujo rígido de calificación paso a paso, o cambios en reglas de confirmación de lead o visitas.

## 2. Qué se implementó

- [`everprop-api/app/Domain/AgentRuntime/Tools/PublicInventory.php`](../../everprop-api/app/Domain/AgentRuntime/Tools/PublicInventory.php):
  - Incorpora `projectSummaries()` y `zoneSummaries()` que ejecutan consultas agregadas (`SELECT DISTINCT`) sobre `properties` respetando exactamente los mismos filtros de aislamiento multi-tenant, visibilidad pública (`status = AVAILABLE`, proyecto en estado público `UNDER_CONSTRUCTION`, `PRE_SALE`, `COMPLETED`, y `project_landing.is_visible = true` en canal `WEB_CHAT`).
  - No expone precios, disponibilidad, stock ni recuentos numéricos (conforme a EVP-200).
- [`everprop-api/app/Domain/AgentRuntime/Tools/BuscarPropiedades.php`](../../everprop-api/app/Domain/AgentRuntime/Tools/BuscarPropiedades.php):
  - Cuando la búsqueda no se acota a un `unit_code` específico, adjunta las secciones agrupadas `projects` y `zones` en el sobre de respuesta junto a `items`.
  - Documenta la salida agregada en `schema()` y `description()`.
- [`everprop-api/app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php`](../../everprop-api/app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php):
  - `collectFacts()` recolecta los nombres de proyectos, ciudades y barrios provenientes de `projects` y `zones` con la marca `summary_only => true`, permitiendo que `OutputGuard` valide nombres de ubicaciones y proyectos generales sin exponer códigos de unidad inexistentes.
- [`everprop-api/app/Domain/AgentRuntime/Coordinator/OutputGuard.php`](../../everprop-api/app/Domain/AgentRuntime/Coordinator/OutputGuard.php):
  - Ajusta el cálculo del recuento base de ítems (`$itemCount`) filtrando las filas `summary_only` para evitar falsos positivos en verificaciones numéricas de inventario.
- [`everprop-api/app/Domain/AgentRuntime/Coordinator/PromptBuilder.php`](../../everprop-api/app/Domain/AgentRuntime/Coordinator/PromptBuilder.php):
  - Regla 1: Guía detallada para consultas abiertas (presentar proyectos y zonas de `projects` y `zones` sin `unit_code`), invitación opcional a zona o presupuesto aproximado (máximo 1 pregunta, sin `"disponible"`/`"disponibles"`), instrucción de usar `buscar_propiedades` en el turno ante seguimientos sin zona/presupuesto (ej. "solo quería saber qué tienen") sin insistir ni condicionar, y manejo de montos sin moneda sin inventar moneda ni escribir números.
  - Regla 5: Evitar preguntas sobre financiación o forma de pago cuando no hay fuentes aprobadas en el turno.
- [`everprop-api/config/agent.php`](../../everprop-api/config/agent.php): Actualiza `prompt_version` a `'coordinator-2026-12-13.255'`.
- [`docs/eversys-conversations/data-and-contracts.md`](../../docs/eversys-conversations/data-and-contracts.md): Documenta la estructura de `projects` y `zones` en la respuesta de `buscar_propiedades`.
- Tests automatizados:
  - [`everprop-api/tests/Feature/AgentRuntime/PropertySearchToolTest.php`](../../everprop-api/tests/Feature/AgentRuntime/PropertySearchToolTest.php): Verifica que `projects` y `zones` evitan el sesgo de `limit = 5`, respetan la visibilidad por canal (`WEB_CHAT` vs redes), aislamiento multi-tenant, exclusión de unidades reservadas/vendidas/borradas, y omisión de `projects`/`zones` ante búsqueda exacta por `unit_code`.
  - [`everprop-api/tests/Feature/AgentRuntime/AgentTurnTest.php`](../../everprop-api/tests/Feature/AgentRuntime/AgentTurnTest.php): Comprueba el turno completo del agente con consulta general de lotes, integración con `OutputGuard` y rechazo de códigos de unidad no fundamentados.
  - [`everprop-api/tests/Feature/AgentRuntime/CopilotTest.php`](../../everprop-api/tests/Feature/AgentRuntime/CopilotTest.php): Comprueba que las sugerencias de Copilot en consultas generales pasan `OutputGuard` correctamente.
  - [`everprop-api/tests/Unit/AgentRuntime/OutputGuardTest.php`](../../everprop-api/tests/Unit/AgentRuntime/OutputGuardTest.php): Verifica que las marcas `summary_only` son aprobadas para proyectos/zonas y bloquean códigos inventados.
  - [`evals/cases/search.jsonl`](../../evals/cases/search.jsonl): Incorpora `SEARCH-069` (consulta general sin códigos de unidad), `SEARCH-070` (seguimiento sin zona ni presupuesto sin insistir ni bloquear), y `SEARCH-071` (monto sin moneda sin inventar USD/ARS) — renumerados desde `SEARCH-066..068` tras integrar `EVP-254` desde `develop`.

Sin cambios de esquema SQL ni forwards pendientes.

## 3. Por qué esta solución

- **Ruptura del sesgo de `limit = 5`**: Al consultar resúmenes agrupados de proyectos y zonas directamente sobre el inventario filtrado del tenant, el agente obtiene un panorama fidedigno de toda la oferta pública sin necesidad de paginar exhaustivamente ni sobrecargar el contexto con decenas de unidades.
- **Compatibilidad con OutputGuard**: Exponer los proyectos y zonas como hechos verificados del turno permite que el modelo hable de ellos con fluidez sin ser interceptado por `UNSUPPORTED_LOCATION`.
- **Preservación estricta de EVP-200**: No se agregaron parámetros de `budget` ni se alteraron las restricciones que impiden al asistente asegurar disponibilidad o precios.

## 4. Cómo se verificó

Entorno: Docker local `everprop-evp255` (MySQL 8.4 + Redis 8.2, PHP 8.4), base aislada `bellomo_crm_test`.

| Comprobación | Comando | Resultado |
|---|---|---|
| Laravel Pint | `vendor/bin/pint --test` | **PASS** (388 archivos) |
| PHPStan | `vendor/bin/phpstan analyse --memory-limit=512M` | **PASS** ([OK] No errors, 356 archivos) |
| Laravel Test Suite | `php artisan test` | **PASS** (1328 pasaron, 2 omitidas, 8915 aserciones, 139.75s) |
| Evals dataset validation | `node evals/validate.mjs` | **PASS** (294 casos válidos tras merge con `develop` / `EVP-254`, `search 71/60`) |
| Live `ModelEvalTest` (`gemini-3.1-flash-lite`) | `php artisan test tests/Feature/Evals/ModelEvalTest.php` (`EVAL_LLM=configured`, `EVAL_CASES_DIR=/tmp/evals-targeted`) | **PASS** (4 pasaron, 83 aserciones, 30.29s). Casos evaluados: `SEARCH-069` (`SEARCH-066` pre-merge) **PASS**, `SEARCH-070` (`SEARCH-067` pre-merge) **PASS**, `SEARCH-071` (`SEARCH-068` pre-merge) **PASS** |

### Verificación con el modelo real (Evals live)
- Se ejecutó contra el modelo `gemini-3.1-flash-lite` utilizando la configuración ya provista en `everprop-api/.env` sobre el entorno de prueba aislado (`bellomo_crm_test` y Redis aislado).
- **No fue necesario adjuntar ninguna API key adicional en ningún `.env`**: la clave configurada en `everprop-api/.env` fue suficiente y operó correctamente.
- Resultados observados en el modelo real:
  - `SEARCH-069` (evaluado como `SEARCH-066` pre-merge): El modelo presentó los proyectos `Colinas Sintético` y `Huasi Sintético` con sus zonas, sin emitir ningún `unit_code` (`73-AP1-1` a `74-CP2-1`), cerrando con la invitación opcional a indicar zona o presupuesto.
  - `SEARCH-070` (evaluado como `SEARCH-067` pre-merge): Ante el seguimiento `"solo quería saber qué tienen"`, el modelo ejecutó `buscar_propiedades` en el turno, respondió con los proyectos disponibles sin repetir la pregunta ni condicionar la atención, y pasó `OutputGuard` sin ninguna infracción.
  - `SEARCH-071` (evaluado como `SEARCH-068` pre-merge): Ante `"tengo 50 mil"`, preguntó si el monto era en pesos o en dólares sin asumir moneda ni repetir la cifra.

## 5. Pendientes y riesgos

- Ningún cambio de base de datos ni forward SQL requerido.
- Rama lista para Pull Request hacia `develop` (sin merge).
