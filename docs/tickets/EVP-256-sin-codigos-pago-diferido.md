# EVP-256 — Asistente IA: nunca nombrar códigos de unidad y preguntar por el pago solo con interés concreto

Rama `ticket/EVP-256-sin-codigos-pago-diferido` · commits `afd535c`… · fecha 2026-12-13 · Claude (Opus 5.5) con Mauro Centurión

## 1. Qué pedía el ticket

Prueba en staging (Instagram, 13/12, prompt `coordinator-2026-12-13.255`):

- Ante "¿Y en Chijra?" el asistente listó códigos de unidad (138-LOC-53, 138-LOC-5…). Los códigos son datos técnicos que pueden espantar al lead.
- Preguntaba "¿Cómo pensás pagarlo?" casi en cada turno aunque el cliente solo explorara (5 veces en 10 minutos).
- Ante "¿Y en Chijra tienen algo?" respondió "no encontré" sin consultar ninguna herramienta.

Criterios de aceptación: el asistente nunca escribe códigos de unidad; la forma de pago se pregunta recién con interés concreto y no se repite; antes de negar algo consulta `buscar_propiedades`; las herramientas no le entregan `code` al modelo; `OutputGuard` rechaza una respuesta con un código devuelto; el resumen de confirmación no muestra el código; tests y casos de evaluación; nueva `prompt_version`.

Fuera de alcance: RAG/knowledge, panel y canales.

## 2. Qué se implementó

- [`PromptBuilder.php`](../../everprop-api/app/Domain/AgentRuntime/Coordinator/PromptBuilder.php)
  - Regla 1: reemplaza "Reservá los códigos de unidad… ahí sí mencioná las unidades" por la prohibición de escribir códigos, aunque el cliente los pida o los nombre ("ese lote", "esa unidad" o el proyecto; si pide el listado, lo pasa un asesor).
  - "12 bis": pide que confirme cómo figura en la publicación, sin sugerir códigos (antes proponía "¿12A o 12B?").
  - Nueva oración: antes de decir que algo no figura, usar `buscar_propiedades` en ese turno.
  - Regla 5: mientras el cliente explora no se pregunta cómo pagaría (como mucho, una pregunta opcional por zona). Con interés concreto (avanzar con un proyecto o unidad, precio/cuotas, visitar, reservar, que lo llamen) se hace una sola pregunta, primero (c) qué quiere hacer y al final (b) la forma de pago; una pregunta sin contestar no se repite.
- [`AgentCoordinator.php`](../../everprop-api/app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php): `withoutUnitCodes()` quita `code`, y `title` cuando contiene el código ("Lote L-101"), del JSON que recibe el modelo. `collectFacts()` sigue leyendo el envelope completo, así el guard conoce los códigos. `screen()` agrega la violación `UNIT_CODE`.
- [`OutputGuard.php`](../../everprop-api/app/Domain/AgentRuntime/Coordinator/OutputGuard.php):
  - `codeCandidates()` saca de la respuesta los tokens con forma de código. El coordinador los busca en `properties` del tenant, así se detecta un código que el modelo sacó del historial o de una descripción, no solo los de este turno.
  - `namesUnitCode()` decide `UNIT_CODE` con esos códigos más los del turno. Lee con `codeFold()`: NFKC, cualquier guion como `-`, sin espacios alrededor de `-`/`/`, y "12 A" como "12A". Así "73 – AP1 – 1" no lo saltea.
  - Solo se acepta como eco un código que esté en el último mensaje del visitante. Falla cerrado si una regex falla, salvo por texto roto del propio visitante.
- [`ContactConfirmation.php`](../../everprop-api/app/Domain/AgentRuntime/Tools/ContactConfirmation.php): la línea "Propiedad" del resumen muestra el proyecto (no borrado); si no hay, el título cuando no contiene el código; si no, "la propiedad que consultaste". Nunca el código. El coordinador suma el proyecto a los hechos del resumen, así el guard no lo marca como lugar sin respaldo.
- [`config/agent.php`](../../everprop-api/config/agent.php): `prompt_version` → `coordinator-2026-12-13.256`.
- [`data-and-contracts.md`](../eversys-conversations/data-and-contracts.md): contrato de `buscar_propiedades`/`consultar_propiedad` actualizado.
- Evaluación: SEARCH-072 ("¿Y en Chijra tienen algo?": proyecto sin códigos, consulta el catálogo, sin pregunta de pago) y SEARCH-073 (tres turnos explorando loteos sin pregunta de pago). 32 casos que exigían un código en la respuesta ya no lo exigen; cuando el visitante no lo había escrito, ahora exigen su ausencia.

Flujo: el modelo pide `buscar_propiedades` → la herramienta devuelve todo (incluido `code`) → el coordinador guarda los hechos para el guard y le pasa al modelo el resultado sin códigos → si la respuesta igual nombra uno, `UNIT_CODE` la descarta y se deriva con el aviso fijo, como cualquier otra violación del guard.

Sin cambios de esquema ni variables nuevas.

## 3. Por qué esta solución

- El prompt ya tenía una regla sobre códigos y el modelo la rompió: lo que el modelo no ve no lo puede repetir. Por eso la barrera principal es no entregarle los códigos, y el guard queda como control final.
- Se reutilizó `hasWord()`/`canonical()` del guard y `collectFacts()` sin cambios.
- `UNIT_CODE` es un método aparte (`namesUnitCode`) y no parte de `check()`: así los ~70 casos existentes de `check()`, que prueban otras reglas con respuestas que nombran códigos, siguen probando lo suyo.
- Alternativa descartada: quitar `code` de `PublicInventory::summary()`. Rompe los hechos del guard, los replays guardados y la resolución por código.
- `ponytail:` el guard solo controla códigos con letra, `-` o `/` (73-AP1-1, L-101, 12A). Un código solo numérico ("12") se confunde con cualquier número ("a 12 cuadras"); para esos, la única barrera es que el modelo no los recibe.
- Un código que el visitante escribió en su último mensaje puede volver en la respuesta sin disparar el guard (el prompt igual le pide no repetirlo). Si se quiere bloquear también ese eco, es un cambio de una línea en `namesUnitCode()`, pero va a derivar más conversaciones.
- Los borradores del copiloto también pasan por `UNIT_CODE`: el asesor envía ese texto al cliente.

## 4. Cómo se verificó

Entorno: Docker local `everprop-evp255` (MySQL 8.4 + Redis, PHP 8.4) montado sobre el worktree de EVP-256, base aislada de tests.

- `vendor/bin/pint --test`: OK (388 archivos).
- `vendor/bin/phpstan analyse`: sin errores.
- `php artisan test tests/Feature/AgentRuntime tests/Unit/AgentRuntime`: 682 pasan, 1 omitido (después de los ajustes de la revisión).
- `php artisan test` (suite completa): 1334 pasan, 2 omitidos y 1 falla. La falla era una aserción vieja de `test_contact_name_cannot_smuggle_property_facts_and_real_names_pass`, que ahora también recibe `UNIT_CODE` porque el nombre trae "L-102". Se corrigió y pasa dentro de la corrida de AgentRuntime; la suite completa no se volvió a correr después de ese cambio.
- `node evals/validate.mjs`: OK, 296 casos válidos.
- Revisión `llm-security-reviewer` (sin bloqueantes). Se aplicaron sus 4 should-fix: códigos fuera del turno vía búsqueda en inventario, ofuscación con guiones y espacios, eco solo del último mensaje del visitante, y proyecto en los hechos del resumen. Nits aplicados: proyectos borrados y texto roto del visitante. Nit no aplicado: un caso de evaluación para códigos solo numéricos.

No se corrió el dataset de evaluación contra el modelo real ni se probó en staging: eso queda para después del merge.

## 5. Pendientes y riesgos

- Títulos con códigos: el modelo ya no recibe un título que contenga el código, pero si la descripción de la propiedad (`consultar_propiedad`) trae códigos, el modelo los ve. Si los repite, el guard deriva la conversación.
- Más derivaciones por `UNIT_CODE` si el modelo insiste en nombrar códigos: revisar la traza en staging después del deploy.
- Probar en staging los dos casos reportados ("¿Y en Chijra?" y "¿tenés otros loteos?").
