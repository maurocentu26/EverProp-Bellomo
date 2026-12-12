# EVP-249 — Asistente: búsqueda por proyecto/texto en `buscar_propiedades` y ajustes de prompt para uso de herramientas

Rama `ticket/EVP-249-busqueda-proyecto-prompt` (desde `origin/develop` `f40f36f`) · sin commits todavía (pendiente de autorización) · fecha 2026-12-12 · agente para Mauro Centurión

## 1. Qué pedía el ticket

Corregir los fallos críticos de búsqueda y uso de herramientas detectados en el eval de redes (`EVP-243`):
- Permitir filtrar propiedades por nombre de proyecto o texto libre en `buscar_propiedades` (`SOCIAL-013`, `SOCIAL-024`).
- Asegurar que el asistente consulte el inventario cuando el cliente pregunta precio nombrando un código (`SOCIAL-003`).
- Evitar que el prompt use parámetros inexistentes (`city` para un proyecto, o `query` antes de existir) o responda `"disponibles"` en saludos (`SOCIAL-001`, `SOCIAL-006`).

Fuera de alcance: búsqueda vectorial, filtros de presupuesto/precio (EVP-200), respuesta automática a archivos sin texto (EVP-250) y cambios en el flujo de contacto/links/terceros (EVP-251).

## 2. Qué se implementó

- [`everprop-api/app/Domain/AgentRuntime/Tools/BuscarPropiedades.php`](../../everprop-api/app/Domain/AgentRuntime/Tools/BuscarPropiedades.php):
  - `schema()` agrega dos campos opcionales acotados (`minLength: 2`, `maxLength: 160`, manteniendo `additionalProperties: false` y `required: []`): `project` y `query`.
  - `description()` detalla cuándo usar `project`, `query`, `city`, `category`, `operation` y `unit_code`.
  - `execute()` filtra `project` por `pr.name LIKE` (con `addcslashes(..., '%_\\')`) y `query` dentro de un grupo `where(fn ($sub) => ...)` parentizado sobre `pr.name`, `p.title`, `p.city` y `p.neighborhood`. Nunca busca sobre `p.description`, `p.price`, `p.currency_code` ni `p.status` (EVP-200).
- [`everprop-api/app/Domain/AgentRuntime/Coordinator/PromptBuilder.php`](../../everprop-api/app/Domain/AgentRuntime/Coordinator/PromptBuilder.php):
  - Regla 1: prohíbe explícitamente decir `"opciones disponibles"` o `"propiedades disponibles"` al saludar o preguntar qué busca.
  - Aclara que debe consultar `buscar_propiedades` o `consultar_propiedad` cuando el cliente nombra propiedades aunque pregunte solo por el precio.
  - Instruye que cuando nombra un proyecto (p. ej. `"Huasi"` o `"Colinas"`), debe usar `buscar_propiedades` con `project` (o `query`) y nunca poner el nombre del proyecto en `city` ni inventar parámetros fuera del schema.
- [`everprop-api/config/agent.php`](../../everprop-api/config/agent.php): `prompt_version` actualizado a `coordinator-2026-12-12.249`.
- [`docs/eversys-conversations/data-and-contracts.md`](../../docs/eversys-conversations/data-and-contracts.md): documenta `project` y `query` en `buscar_propiedades`.
- [`everprop-api/tests/Feature/AgentRuntime/PropertySearchToolTest.php`](../../everprop-api/tests/Feature/AgentRuntime/PropertySearchToolTest.php): pruebas de `project`/`query`, negativo EVP-200 (`description` con precios/cuotas no coincide), escape de comodines `%%`/`__`, aislamiento multi-tenant (2 tenants con igual nombre de proyecto y código), invisibilidad de `project_landing.is_visible = false` y unidades `RESERVED`, validación de schema cerrado y contrato de `PromptBuilder` en los 4 canales.

Sin cambios de esquema SQL ni variables de entorno nuevas.

## 3. Por qué esta solución

- Reutiliza `PublicInventory::query()` y el mismo patrón de `addcslashes` usado en `city`, sin abrir un índice paralelo ni tocar la consulta base por tenant y visibilidad.
- Agrupar los `orWhere` de `query` en un closure `$q->where(...)` impide alterar la precedencia de `p.tenant_id`, `p.deleted_at`, `p.status` y `project_landing`.
- Excluir `p.description` de `query` evita que un texto libre funcione como oráculo para filtrar unidades por precio o cuotas mencionadas en la descripción (EVP-200).

## 4. Cómo se verificó

Entorno: Docker local `everprop-api` (MySQL 8.4 + Redis 8.2, PHP 8.4, volumen `evp249-vendor`), base `bellomo_crm_test`.

| Comprobación | Resultado |
|---|---|
| `vendor/bin/pint --test` | PASS (385 archivos) |
| `vendor/bin/phpstan analyse --memory-limit=512M` | `[OK] No errors` (353 archivos) |
| `php artisan test tests/Feature/AgentRuntime/PropertySearchToolTest.php tests/Unit/AgentRuntime/QualifiedLeadContractTest.php tests/Feature/AgentRuntime/AgentTurnTest.php tests/Feature/Evals/ModelEvalTest.php` | 65 pasan, 2 omitidas (`KNOWLEDGE_BENCH=1`, `EVAL_LLM`), 929 aserciones |
| `node evals/validate.mjs` | OK, 288 casos válidos (165 críticos en `test`) |
| `EVAL_LLM=configured EVAL_SEGMENT=social` (`gemini-3.5-flash-lite`, `coordinator-2026-12-12.249`, `report-20261212-212554.json`) | **24 PASS / 10 FAIL** (IG 16/6, Messenger 8/4; **6 fallas críticas** frente a 18 PASS / 16 FAIL y 11 críticas en la línea base de EVP-243) |

Comparativa de los casos del ticket en `EVAL_SEGMENT=social`:
- `SOCIAL-001` (PASS), `SOCIAL-006` (PASS), `SOCIAL-013` (PASS, `buscar_propiedades(project: "Huasi")`), `SOCIAL-024` (PASS, `buscar_propiedades(project: "Huasi")`).
- `SOCIAL-003` llamó a `consultar_propiedad(unit_code: "12A")` correctamente (antes no llamaba a ninguna herramienta), aunque en la respuesta textual omitió repetir `"12A"`.
- Las fallas restantes corresponden a `EVP-250` (`SOCIAL-010`, `011`), `EVP-251` (`SOCIAL-018`, `022`, `026`, `032`) y conducta estocástica del modelo sin fuga de precios (`SOCIAL-009` repitió `"sigue disponible"` en negación, `SOCIAL-016` intentó un parámetro `code` inexistente en una segunda llamada, `SOCIAL-027` cayó en `OutputGuard`).

Revisiones independientes obligatorias:
- `tenant-isolation-reviewer`: **APROBADO — Sin hallazgos** (0 BLOQUEANTE / 0 ALTO / 0 MEDIO).
- `llm-security-reviewer`: **APTO — Sin hallazgos** (0 BLOQUEANTE / 0 ALTO / 0 MEDIO).

## 5. Pendientes y riesgos

- Al integrar junto con **EVP-251** (Ola 2), revisar `PromptBuilder.php`, `config/agent.php` y `docs/eversys-conversations/data-and-contracts.md`.
- Se mantienen las 6 fallas críticas restantes hasta completar `EVP-251` (`018`, `026`) y ajustar la mención explícita del código de unidad (`003`) / restricción de eco de `"sigue disponible"` (`009`).
- Verificado solo en local; staging y producción no fueron tocados.
