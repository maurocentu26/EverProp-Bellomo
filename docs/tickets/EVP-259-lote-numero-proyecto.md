# EVP-259 — Asistente IA: "me interesa el lote 7 de <proyecto>" termina en error y derivación genérica

Rama `ticket/EVP-259-lote-numero-proyecto` · commits `(pendiente)` · fecha 2026-12-13 · Claude (Opus 5.5) con Mauro Centurión

## 1. Qué pedía el ticket

En la prueba de staging del 13/12 ("Probar asistente", prompt `coordinator-2026-12-13.256`), "me interesa el lote 7 de La Arbolada" y "me interesa el 7 de Colinas" terminaban así:

1. `buscar_propiedades` devolvía `VALIDATION_ERROR`.
2. En la segunda y última llamada (solo se ofrece `derivar_a_asesor`) el modelo volvía a pedir la búsqueda.
3. Resultado: `INVALID_TERMINAL_TOOL`, corrida `FAILED` y el aviso genérico "En este momento no puedo responder automáticamente". La traza no decía por qué se rechazó la búsqueda.

Criterios:

- Corregir la causa y que una consulta así no termine en error ni en derivación genérica.
- Guardar en la traza el motivo de un `VALIDATION_ERROR`, sin datos personales.
- Tests y caso de evaluación.

Fuera de alcance: la política de códigos de EVP-256 y el schema público de las herramientas.

## 2. Qué se implementó

- **Números en campos de texto** (`everprop-api/app/Domain/AgentRuntime/Tools/ToolGateway.php`, en `execute()`, antes de validar).
  - Si el modelo manda un entero en un campo de primer nivel que el schema define como texto (`"unit_code": 7`), se lee como `"7"`.
  - Un float o cualquier otro tipo equivocado se sigue rechazando.
  - Las guardias de código de EVP-256 (`scopeNamedSearch`, `rejectChangedUnitCode`) reciben el texto igual que antes.
- **Motivo en la traza** (`AgentCoordinator::validationReason()`).
  - Cada herramienta con `VALIDATION_ERROR` guarda `reason` con el mensaje del servidor, que nombra el campo y nunca su valor.
  - Si el campo no existe en el schema, su nombre lo eligió el modelo: se guarda solo "campo no permitido".
  - `AdminConversationController` expone `reason` y la traza del panel lo muestra entre paréntesis (`AssistantTrace.tsx`, `conversations-api.ts`).
- **Última llamada** (`AgentCoordinator::converse()`). Condiciones: solo se hicieron consultas en este turno, se ofreció `derivar_a_asesor` y el modelo vuelve a pedir `buscar_propiedades` o `consultar_propiedad`. En ese caso:
  - la herramienta no se ejecuta y queda en la traza como `NOT_EXECUTED`;
  - el visitante recibe `PromptBuilder::retryNotice()`: "No pude consultarlo bien en el catálogo. ¿Me lo repetís con el nombre del proyecto o la zona?";
  - el texto pasa por `screen()` como cualquier respuesta;
  - si el turno anterior también terminó en `NOT_EXECUTED`, no se repite la pregunta: falla cerrado (`INVALID_TERMINAL_TOOL`) y lo toma una persona;
  - en cualquier otro caso (herramientas que modifican datos, derivación ya hecha, presupuesto de herramientas agotado) sigue fallando cerrado como antes.
- **Tests** (`everprop-api/tests/Feature/AgentRuntime/AgentTurnTest.php`):
  - entero en un campo de texto;
  - búsqueda pedida de nuevo en la última llamada, que responde sin derivar y guarda el motivo;
  - dos veces seguidas, que deriva;
  - sin herramienta terminal ofrecida, que sigue fallando cerrado;
  - campo inventado, que no se guarda en la traza.
- **Evaluación:** caso `FAIL-023` en `evals/cases/failures.jsonl`.

## 3. Por qué esta solución

- **La causa no se pudo confirmar con datos de staging,** porque la traza no guardaba argumentos ni motivo. La hipótesis principal es un entero en `unit_code`:
  - el validador rechaza tipos distintos con "se esperaba texto";
  - con un texto, las guardias de código dejan pasar "lote 7 de …".
  - Por eso el ticket corrige dos cosas: la causa probable y la consecuencia visible (derivación genérica). Desde ahora la traza registra el motivo, así que si vuelve a pasar se ve en staging.
- **Sin tercera llamada al modelo:** el turno tiene un tope de 2 llamadas (`agent.max_llm_calls`, costo y presupuesto).
- **Pregunta fija en lugar del texto del modelo:** si junto al pedido de búsqueda hay texto, suele ser un anuncio ("Dejame buscarlo"), que no sirve como respuesta. La pregunta fija es honesta y hace que el siguiente turno busque de nuevo.
- **Se reutilizó lo existente:** `COPILOT_TOOLS` como lista de consultas, `screen()`, el patrón de avisos fijos de `PromptBuilder` y `trace_json`.

## 4. Cómo se verificó

Docker local (stack `everprop-evp255` montado en este worktree, PHP 8.4, MySQL 8.4):

- `php artisan test tests/Feature/AgentRuntime tests/Unit/AgentRuntime tests/Feature/Conversations` (incluye `AgentTurnTest` con los 5 tests nuevos): 928 pasaron, 1 omitido (5827 aserciones).
- Pint `--test`: OK (388 archivos) · PHPStan: sin errores.
- Frontend: `eslint` de los 2 archivos tocados sin errores (1 warning previo en `AssistantTrace.tsx:18`, línea no tocada) y `tsc --noEmit` sin errores.
- `node evals/validate.mjs`: OK, 297 casos válidos.
- Revisión `llm-security-reviewer` (subagente, solo lectura): sin bloqueantes. Se aplicaron los 3 should-fix:
  - el atajo solo cuando se ofreció la herramienta terminal;
  - derivar la segunda vez seguida;
  - no guardar el nombre de un campo inventado.
  - También se aplicó un nit: convertir solo enteros.
- **No verificado:** que la causa en staging sea efectivamente el entero, ni la corrida contra el modelo real. Hay que repetir "me interesa el lote 7 de La Arbolada" en staging después del merge y mirar el motivo en la traza.

## 5. Pendientes y riesgos

- Si en staging el motivo resulta ser otro (por ejemplo un campo inventado o un `category` fuera del enum), el atajo de la última llamada evita la derivación genérica, pero la búsqueda seguiría fallando: habría que ajustar la descripción de la herramienta.
- `retryNotice` es una pregunta genérica. Si el visitante ya nombró proyecto y zona, puede sonar repetitiva; la alternativa (una tercera llamada) cuesta más.
- Cuando la última llamada no ofrece herramientas, Gemini rechaza un pedido de herramienta en el cliente (`INVALID_RESPONSE`). Ese camino no cambia.
- Sin forwards SQL ni configuración nueva.
