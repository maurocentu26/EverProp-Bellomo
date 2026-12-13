# EVP-254 — [IA] Soportar búsqueda de propiedades por barrio, zona y nombre de proyecto en `buscar_propiedades`

Rama `ticket/EVP-254-busqueda-barrio-proyecto` (desde `develop` `132731d`) · fecha 2026-12-13 · agente para Mauro Centurión

## 1. Qué pedía el ticket

Mejorar la búsqueda del catálogo en `buscar_propiedades` para resolver consultas reales por barrio, zona o nombre parcial de proyecto/loteo sin romper las garantías de aislamiento multi-tenant ni las restricciones de EVP-200:
- Soportar filtrado explícito por barrio/zona (`neighborhood`) cuando la ciudad compartida es la misma (por ejemplo `city: "San Salvador de Jujuy"` y `neighborhood: "Los Arenales"` o `"Chijra"`).
- Soportar búsqueda unificada por ubicación (`location`) sobre nombre de proyecto (`pr.name`), ciudad (`p.city`) y barrio (`p.neighborhood`).
- Tolerar variantes de escritura en acentos, mayúsculas/minúsculas, espacios repetidos y prefijos genéricos (`barrio `, `b° `, `bº `, `b. `, `zona `, `loteo `) manteniendo escape seguro de comodines `LIKE`.
- Exponer `neighborhood` en los ítems resumidos (`PublicInventory::summary()`) para que `AgentCoordinator::collectFacts()` respalde respuestas que nombran el barrio en `OutputGuard`.
- Instruir al modelo en `PromptBuilder` para usar `neighborhood`, `location`, `project` o `query` (nunca solo `city` para un barrio o proyecto) y abstenerse sin afirmar `"no existe"` ni usar `"disponible"`/`"disponibles"` cuando `buscar_propiedades` devuelve vacío sin fuente RAG aprobada.
- Añadir tests de integración/turno y casos de eval (`SEARCH-066`, `SEARCH-067`, `SEARCH-068`).

Fuera de alcance: búsqueda vectorial/semántica, filtros de precio/presupuesto/moneda (EVP-200), exposición de unidades no `AVAILABLE`, edición de tablas o forwards SQL.

## 2. Qué se implementó

- [`everprop-api/app/Domain/AgentRuntime/Tools/BuscarPropiedades.php`](../../everprop-api/app/Domain/AgentRuntime/Tools/BuscarPropiedades.php):
  - `schema()` incorpora `neighborhood` (`string`, `minLength: 2`, `maxLength: 160`) y `location` (`string`, `minLength: 2`, `maxLength: 160`) dentro del objeto cerrado (`additionalProperties: false`, `required: []`).
  - `description()` explica `neighborhood` (barrio o zona específica, ej. `"Los Arenales"`, `"Chijra"`) y `location` (búsqueda unificada por ciudad, barrio o nombre de proyecto/loteo), junto a `project`, `query`, `city`, `category`, `operation`, `project_id`, `unit_code` y `limit`.
  - `needles()` colapsa espacios consecutivos (`\s+` → `' '`), extrae el sufijo sin prefijo genérico (`barrio `, `zona `, `loteo `, `b°`, `bº`, `b.`) **antes** de normalizar con `\Normalizer::normalize(..., \Normalizer::FORM_KC)` (evitando que `U+00BA` `º` se pliegue a `'o'` antes de la regex), exige `mb_strlen >= 2` para el sufijo despojado y escapa comodines `LIKE` con `addcslashes(..., '%_\\')`.
  - `whereLikeAny()` envuelve todos los predicados `OR` dentro de un closure `$q->where(...)` parentizado para `city`, `neighborhood` (`p.neighborhood`), `project` (`pr.name`), `location` (`pr.name`, `p.city`, `p.neighborhood`) y `query` (`pr.name`, `p.title`, `p.city`, `p.neighborhood`), preservando intactos los filtros `p.tenant_id`, `p.deleted_at`, `p.status`, `project_landing` y las exclusiones EVP-200 (`p.description`, `p.price`, `p.currency_code`, `p.status`, `budget`).
- [`everprop-api/app/Domain/AgentRuntime/Tools/PublicInventory.php`](../../everprop-api/app/Domain/AgentRuntime/Tools/PublicInventory.php):
  - `summary()` expone `'neighborhood' => $p->neighborhood` y `detail()` elimina la clave duplicada al heredar `$this->summary($p)`.
- [`everprop-api/app/Domain/AgentRuntime/Coordinator/PromptBuilder.php`](../../everprop-api/app/Domain/AgentRuntime/Coordinator/PromptBuilder.php):
  - Regla 1 instruye usar `neighborhood`, `location`, `project` o `query` cuando el visitante nombra un barrio, zona o proyecto (nunca solo `city`) y prohíbe afirmar que un proyecto o barrio `"no existe"` ante `items: []` sin fuente RAG aprobada, indicando responder que no figuran publicaciones ni registros bajo ese nombre en el catálogo actual y ofrecer otras zonas o derivar a un asesor (sin `"disponible"`/`"disponibles"`).
- [`everprop-api/config/agent.php`](../../everprop-api/config/agent.php): `prompt_version` actualizado a `'coordinator-2026-12-13.254'`.
- [`docs/eversys-conversations/data-and-contracts.md`](../../docs/eversys-conversations/data-and-contracts.md): documenta `neighborhood`, `location` y el campo `neighborhood` en la salida `items` de `buscar_propiedades`.
- [`everprop-api/tests/Feature/AgentRuntime/PropertySearchToolTest.php`](../../everprop-api/tests/Feature/AgentRuntime/PropertySearchToolTest.php): cubre `neighborhood`, `location` (ciudad, barrio y proyecto parcial), tolerancia a espacios/acentos/prefijos (`los  arenales`, `jardin de reyes`, `barrio Los Arenales`, `b° Los Arenales`, `bº Los Arenales` `U+00BA`, `Bº. Los Arenales`, `bºLos Arenales`, `b.  Los Arenales`, `zona Los Arenales`, `zona Chijra`, `loteo Huasi`, y no-stripping de `zona A`), visibilidad `WEB_CHAT` vs `INSTAGRAM_DM`, aislamiento multi-tenant, exclusión de `RESERVED`/`deleted_at`, coincidencia exacta de `unit_code`, `PublicInventory::summary()`/`detail()`, schema cerrado y reglas de `PromptBuilder`.
- [`everprop-api/tests/Feature/AgentRuntime/AgentTurnTest.php`](../../everprop-api/tests/Feature/AgentRuntime/AgentTurnTest.php): verifica que `summary()['neighborhood']` alimenta `$trace['facts']` en `AgentCoordinator::collectFacts()` para que `OutputGuard` apruebe el barrio devuelto (y bloquee con `UNSUPPORTED_LOCATION` otro barrio no devuelto), además del flujo de abstención ante búsqueda vacía sin afirmar inexistencia.
- [`evals/cases/search.jsonl`](../../evals/cases/search.jsonl): agrega `SEARCH-066` (barrio `"Los Arenales"` con `city: "San Salvador de Jujuy"`), `SEARCH-067` (proyecto parcial `"Huasi"` sin precios ni `RESERVED`) y `SEARCH-068` (búsqueda vacía para `"Loteo Mirador"` sin fuente RAG ni `"no existe"`).

Sin cambios de esquema SQL ni variables de entorno nuevas.

## 3. Por qué esta solución

- Reutiliza `PublicInventory::query()` y la colación `utf8mb4_0900_ai_ci` de MySQL 8.4 (ya insensible a acentos y mayúsculas) combinada con normalización NFKC en PHP y cierre parentizado `where(...)`, evitando crear índices paralelos o tablas adicionales.
- Despojar los prefijos genéricos (`barrio`, `b°`, `bº`, `b.`, `zona`, `loteo`) antes de NFKC resuelve la descomposición de `U+00BA` (`º` → `o`) detectada en la revisión de Gate 2, y exigir al menos 2 caracteres remanentes evita reducir entradas como `"zona A"` a un patrón de un solo carácter.
- Mantener los `orWhere` siempre dentro de `where(...)` impide que `location` o las variantes de prefijo salten las condiciones de `tenant_id`, `deleted_at`, `status` o `project_landing`.
- Exponer `neighborhood` en `PublicInventory::summary()` conecta directamente con la lista de campos ya esperada por `AgentCoordinator::collectFacts()` (`['code', ..., 'neighborhood', 'project', ...]`) sin modificar el contrato de `OutputGuard`.

## 4. Cómo se verificó

Entorno: Docker local `everprop-api` (MySQL 8.4 + Redis 8.2, PHP 8.4), base aislada `bellomo_crm_test`.

| Comprobación | Resultado |
|---|---|
| `vendor/bin/pint --test` | PASS (388 archivos) |
| `vendor/bin/phpstan analyse --memory-limit=512M` | PASS (0 errores, 356 archivos) |
| `php artisan test` | PASS (1327 pasan, 2 omitidas, 8889 aserciones) |
| `node evals/validate.mjs` | PASS (291 casos válidos: `search 68/60`) |
| `EVAL_LLM=configured EVAL_SEGMENT=search` (`gemini-3.1-flash-lite`, `coordinator-2026-12-13.254`, `APP_ENV=local` sobre `bellomo_crm_test`) | `SEARCH-066`: **PASS**; `SEARCH-067`: **PASS**; `SEARCH-068`: **PASS**. Segmento `search`: 36 PASS / 32 FAIL (20 errores transitorios `429 RESOURCE_EXHAUSTED` / `TIMEOUT` de Gemini en ráfaga + 12 casos preexistentes; 0 regresiones de `EVP-254`) |

Nota de entorno de eval vivo: se ejecutó contra la base/Redis aislados `bellomo_crm_test` (`APP_ENV=local` para habilitar `GeminiChatClient::environmentAllowed()`) usando la credencial configurada localmente en `everprop-api/.env` (sin exponer claves; la clave de `.env.testing` devolvía `401 UNAUTHENTICATED`).

Revisiones independientes y Gate 2:
- `tenant-isolation-reviewer`: **APROBADO** (0 hallazgos tras la corrección final).
- `llm-security-reviewer`: **APTO** (0 hallazgos tras la corrección final).
- Challenger (`everprop-evp254`): **PASS** (validó `bº` `U+00BA`, escape de comodines, `WEB_CHAT` vs `INSTAGRAM_DM`, `OutputGuard` y coincidencia exacta de `unit_code`).

## 5. Pendientes y riesgos

- Los 12 fallos preexistentes y 20 límites transitorios (`429`/`TIMEOUT`) observados en el segmento `search` completo con `gemini-3.1-flash-lite` quedan fuera del alcance de `EVP-254`.
- Verificado únicamente en entorno Docker local; `staging` y `production` no fueron desplegados ni modificados (sin forwards SQL pendientes en este ticket).
- Rama lista para PR hacia `develop` (sin merge).
