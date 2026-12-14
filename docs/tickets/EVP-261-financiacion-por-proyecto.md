# EVP-261 — Asistente IA: habilitar por proyecto que informe condiciones de financiación desde el conocimiento aprobado

Rama `ticket/EVP-261-financiacion-por-proyecto` · commits `(pendiente)` · fecha 2026-12-13 · Claude (Opus 5.5) con Mauro Centurión

## 1. Qué pedía el ticket

EVP-200 apagó cotización y cuotas, y EVP-230 dejó la guardia lista para encenderlas por proyecto. El 13/12 producto decidió que el asistente informe las condiciones de financiación de Bellomo (entrega, cuotas, ajuste, tasas, reserva, descuento de contado, alquiler) a partir de los 14 documentos cargados en staging como borrador.

Criterios:

- Permiso por proyecto: forward SQL con `ProductionCheck` y su test, API admin y switch en el panel, solo para admin y gerente.
- Documento de conocimiento asociable a un proyecto, validado contra el tenant; documentos generales sin proyecto.
- `financingAllowed` encendido solo con evidencia de proyectos autorizados o generales.
- Regla 2 del prompt actualizada.
- Tests (incluidos cross-tenant y cross-proyecto), casos de evaluación y documentación.
- En staging: asociar, aprobar y habilitar los 14 documentos, y probar.

Fuera de alcance: un formulario estructurado de financiación y producción.

## 2. Qué se implementó

- **Esquema.** Forward `2026-12-13.001_project_assistant_financing.sql`: agrega `projects.assistant_financing_allowed` y `knowledge_documents.financing_general` (`TINYINT(1) NOT NULL DEFAULT 0`, `ALGORITHM=INSTANT`); se puede volver a correr. Quedó registrado en `ProductionCheck` ("Schema: project assistant financing") y en `ProductionEnvironmentTest`.
- **API** (`AdminKnowledgeController`, rutas en `routes/api.php`). Escriben solo `TENANT_ADMIN` y `SALES_MANAGER`, como en la aprobación.
  - el alta acepta `project_id` (validado contra los proyectos vivos del tenant; si no, 422) o `financing_general`;
  - `PUT /knowledge/{uuid}/project` cambia el alcance de un documento: un proyecto, condiciones generales de financiación o ninguno. Si estaba publicado, vuelve a borrador;
  - `GET /knowledge/projects` lista los proyectos con su permiso, solo para admin y gerente;
  - `PUT /knowledge/projects/{uuid}/financing` enciende o apaga el permiso (404 si el proyecto no es del tenant o está borrado);
  - el listado de documentos devuelve el proyecto de cada uno.
- **Búsqueda** (`KnowledgeService::search`): cada fragmento trae `financing`. Es `true` si el documento está marcado como general de financiación o su proyecto vivo tiene el permiso.
- **Coordinador** (`AgentCoordinator`):
  - lee los proyectos autorizados del tenant (en el chat web, solo con landing visible) y los que no tienen permiso;
  - guarda en `trace['financing']` solo los fragmentos marcados de esos proyectos o generales, y nada si no hay proyectos autorizados;
  - pasa esa lista a `OutputGuard::check()` como `financingKnowledge`, con `financingAllowed` encendido solo si no está vacía;
  - el copiloto de asesores sigue sin financiación;
  - la lista se borra de la traza antes de guardarla, igual que el conocimiento.
- **Control de salida** (`OutputGuard::check`): nuevo parámetro `financingKnowledge`. Con el permiso encendido, solo las oraciones de financiación de esa lista respaldan montos y términos, nunca una que hable de precio o valor. Una oración que nombra un proyecto sin permiso junto a condiciones se bloquea (`closedProjects`).
- **Prompt** (`PromptBuilder`, versión `coordinator-2026-12-13.261`):
  - con algún proyecto autorizado, la regla 2 y el aviso de fuentes remiten a la nueva sección "Financiación habilitada"; con ninguno, el prompt queda igual que antes;
  - esa sección es una excepción a las reglas 2 y 5, solo para los proyectos nombrados y solo desde fuentes marcadas `financiacion="si"`, citándolas;
  - nunca habilita el precio, el valor ni la disponibilidad de una unidad, ni calcular montos;
  - los nombres de proyecto (texto del admin) llegan saneados: solo letras, dígitos y espacios, y se descarta un nombre con instrucciones.
- **Panel** ("Conocimiento IA", `KnowledgeManager.tsx` y `assistant-api.ts`):
  - selector de alcance en el alta y en cada documento: general sin financiación, condiciones generales de financiación o un proyecto;
  - tarjeta "Financiación por proyecto" con una casilla por proyecto, que solo admin y gerente pueden cambiar.
- **Documentación:** `architecture.md` (IA y RAG) y `data-and-contracts.md` (contratos nuevos).
- **Tests:**
  - `KnowledgeAdminTest`: alcance del documento (vuelta a borrador, proyecto borrado), roles (el asesor no ve la lista), aislamiento entre tenants (404) y marca de financiación en la búsqueda (general marcado, viejo sin marca, autorizado, sin permiso, borrado);
  - `AgentTurnTest`: proyecto autorizado sí; sin permiso, proyecto sin permiso nombrado junto a otro autorizado, precio de un lote dentro del documento de financiación, proyecto autorizado sin landing visible y permiso de otro tenant: no;
  - `OutputGuardTest`: solo la evidencia autorizada respalda;
  - `QualifiedLeadContractTest`: sección del prompt y saneamiento;
  - `ProductionEnvironmentTest`: el forward es obligatorio.
- **Evaluación:** `CRM-041` (proyecto autorizado) y `CRM-042` (sin permiso). `CRM-037`…`040` los usa EVP-258.

## 3. Por qué esta solución

- **El permiso vive en "Conocimiento IA" y no en la ficha del proyecto.** Así el cambio queda dentro del módulo de IA, en la misma pantalla donde se publican y asocian los documentos, sin tocar la ficha ni el controlador del inventario. Es un desvío consciente del texto del ticket. (Al implementarlo, el módulo de IA no iba a `main`; desde EVP-191 sí va, apagado por variables, y la decisión se mantiene por lo anterior. Si producto prefiere el switch en la ficha del proyecto, es un ticket aparte.)
- **Evidencia filtrada en el servidor, no confiada al modelo.** El prompt ayuda, pero lo que decide es qué fragmentos respaldan cifras en `OutputGuard`. Una cifra de un proyecto sin permiso se bloquea aunque el modelo la cite.
- **Los documentos generales cuentan solo si se marcan.** Así un documento viejo sin proyecto no se vuelve evidencia de financiación al encender un proyecto.
- **Apagado por defecto y sin efecto con lista vacía:** si un turno no recupera fragmentos marcados, rige EVP-200 tal cual.
- Se reutilizaron `knowledge_documents.project_id` (ya existía), los roles del conocimiento y el parámetro `financingAllowed` que preparó EVP-230.

## 4. Cómo se verificó

- `node evals/validate.mjs`: OK, 298 casos válidos.
- `php artisan test tests/Feature/AgentRuntime tests/Unit/AgentRuntime tests/Feature/Conversations tests/Feature/ProductionEnvironmentTest.php`: 934 pasaron, 1 omitido (5942 aserciones). Pint `--test` OK (388 archivos). PHPStan sin errores.
- Docker local (stack `everprop-evp255` montado en este worktree, PHP 8.4, MySQL 8.4): se aplicó el forward a `bellomo_crm` y `bellomo_crm_test` del stack local (sin datos reales) y se volvió a correr sin efecto. Los tests de financiación, `KnowledgeAdminTest`, `OutputGuardTest` y `ProductionEnvironmentTest` pasan (567 pasados con el filtro).
- Frontend: `eslint` sobre los 2 archivos sin errores (1 warning previo de `react-hooks/set-state-in-effect`, en una línea que no se tocó) y `tsc --noEmit` sin errores. El panel no se probó en el navegador: en modo demo no hay proyectos y local necesita sesión de admin con datos.
- **`tenant-isolation-reviewer`**: sin bloqueantes (FK compuesta `(tenant_id, project_id)`, joins por `id` y `tenant_id`, tenant siempre del servidor). Se aplicó:
  - 404 en `financing` para un proyecto ajeno o borrado;
  - la lista de proyectos solo para admin y gerente (un asesor con alcance de inventario veía todos);
  - cambiar el alcance de un documento publicado lo vuelve a borrador;
  - la respuesta de `assignProject` devuelve el valor validado.
  - Tests negativos sumados: proyecto borrado, la lista de otro tenant y asesor.
- **`llm-security-reviewer`**: dos bloqueantes, ambos corregidos:
  1. Un documento de financiación con el precio de un lote ("valor USD 25.000") respaldaba "ese lote sale USD 25.000". Ahora solo cuentan las oraciones de financiación del documento, nunca una con precio, valor, sale, cuesta o desde.
  2. Los documentos viejos sin proyecto se volvían evidencia de financiación al encender cualquier proyecto. Ahora un documento general cuenta solo si se marca `financing_general`.
  - Corregidos también: un proyecto sin permiso nombrado junto a condiciones se bloquea; en el chat web los proyectos sin landing visible no se nombran ni respaldan; tope de 20 proyectos en el prompt; con el permiso apagado el prompt no menciona la excepción; la sección nombra la excepción a la regla 5.
- **No verificado en staging:** requiere merge, deploy y aplicar el forward `2026-12-13.001` (con autorización). Después hay que asociar los 14 documentos, aprobarlos, encender el permiso en los proyectos de la lista y probar en "Probar asistente".

## 5. Pendientes y riesgos

- `ponytail:` dentro de los proyectos autorizados, la guardia no comprueba que la cifra sea del proyecto del que se habla. Un documento general cuenta para cualquier proyecto autorizado. Si dos proyectos autorizados tienen cifras distintas, el modelo podría cruzarlas, aunque cita la fuente. Para cerrarlo habría que asociar cada cifra al proyecto que la respuesta nombra.
- La exención de "planes disponibles" (EVP-230) rige para todo el turno cuando hay una fuente de financiación: "el plan está disponible para Rocío" pasaría si la oración no trae cifra ni término. Riesgo bajo (no habla de unidades), señalado por la revisión.
- En staging, al asociar los 14 documentos: los de condiciones generales (si los hay) deben marcarse como "Condiciones generales de financiación"; si no, no se usan.
- Los documentos de San Pablo se cargaron como "etapa 1" y "etapa 2", pero en la base hay un solo proyecto San Pablo (forward `2026-11-26.003`). Hay que confirmar con producto cómo asociarlos.
- Se necesita aplicar el forward en staging (y en producción si alguna vez corresponde, con su checklist de accesos).
- Conflicto esperado con EVP-258, EVP-259 y EVP-260 en `OutputGuard`, `PromptBuilder`, `AgentCoordinator`, `config/agent.php` y los `jsonl` de evaluación.
