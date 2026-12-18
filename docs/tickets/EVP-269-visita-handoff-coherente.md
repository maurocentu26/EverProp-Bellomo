# EVP-269 — Derivación efectiva tras una solicitud de visita fallida

Rama `ticket/EVP-269-visita-handoff-coherente` · base `3823f1c` · fecha 2026-12-14 · Codex para Álvaro Ruggeri.

## 1. Qué pedía el ticket

La [QA de EVP-263, sesión S5c](https://eversys.atlassian.net/browse/EVP-263?focusedCommentId=10475) observó `solicitar_visita: NOT_FOUND`, seguido de un mensaje que prometía derivación, aunque la conversación seguía con la IA activa. El arreglo debe hacer coherentes el aviso y el estado persistido, conservar el aislamiento y el control por epoch, y mantener la confirmación humana de visitas.

No se modifica la causa de `NOT_FOUND`, el inventario, los permisos de publicación, las condiciones de financiación, el prompt ni los límites de herramientas. La existencia administrativa de una unidad no demuestra que sea elegible para el chat público.

## 2. Qué se implementó

- `everprop-api/app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php`: una respuesta fallida de `solicitar_visita`, fuera del copiloto, termina el recorrido por el fallback humano existente. Conserva el código del error en la traza y evita pagar una segunda llamada que podría prometer una acción no ejecutada.
- `everprop-api/tests/Feature/AgentRuntime/AgentTurnTest.php`: regresiones para propiedad inexistente, ajena y vendida; comprueban `WAITING_HUMAN`, epoch, sesión derivada, ausencia de visitas/leads y ausencia de efectos en el tenant ajeno. Otra prueba toma el control con un asesor durante la llamada y comprueba que el fallback viejo no envía mensajes ni incrementa de nuevo el epoch.

El flujo reutiliza `handle()` → `failToHuman()` → `deliver()` → `ConversationControl::requestHuman()`: el cambio de control y su aviso se guardan juntos bajo tenant y epoch. Un conflicto por toma humana descarta el aviso viejo. Las solicitudes exitosas siguen devolviendo `REQUESTED`; no se crean citas confirmadas.

- `evals/cases/failures.jsonl`: `FAIL-269` cataloga el fallo controlado y la toma humana concurrente como infraestructura `DETERMINISTIC`, cubiertos por los tests; no cuenta como PASS de modelo.

Sin cambios SQL, variables, dominios, credenciales ni configuración de entorno.

## 3. Por qué esta solución

La segunda llamada del modelo solo admite derivación terminal después de herramientas de lectura. Tras una mutación de visita fallida no tenía esa herramienta y su texto se enviaba como respuesta ordinaria, con `context.handoff` vacío. Se corta ese recorrido en su causa y se reutiliza el fallback determinista existente.

No se agrega una tercera llamada, no se habilitan mutaciones terminales adicionales y no se intenta deducir la acción mediante expresiones regulares sobre una promesa de derivación. El fallo de visita se deriva para revisión humana; no se reintenta la escritura automáticamente.

## 4. Cómo se verificó

Entorno local aislado: PHP 8.4.26 y MySQL 8.4 en el stack compartido de validación, base sintética `qa_evp269`. Proveedor de pruebas `ScriptedLlm`, sin conexiones a modelos externos en estas regresiones.

- Antes del cambio: `php artisan test --filter=test_failed_visit` falló con 2 pruebas / 9 aserciones. La primera esperaba `WAITING_HUMAN` y obtuvo `AI_ACTIVE`; la segunda detectó dos llamadas cuando debía bastar una.
- Después del cambio: el mismo comando pasó con **2 pruebas / 48 aserciones**. Evidencia local: `/tmp/evp-269-regression-green.log`.
- `vendor/bin/pint --test app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php tests/Feature/AgentRuntime/AgentTurnTest.php`: **PASS**, 2 archivos.
- `php artisan test tests/Feature/AgentRuntime/AgentTurnTest.php --no-ansi`: **72 pasadas, 1 omitida, 940 aserciones**, 53,02 s; exit 0. Incluye el positivo `REQUESTED`, aislamiento, toma humana, idempotencia y límites de herramientas. La omitida es el benchmark optativo de conocimiento (`KNOWLEDGE_BENCH=1`), ajeno al arreglo. Evidencia local: `/tmp/evp-269-agent-turn.log`.

La regresión determinista prueba el efecto persistido frente al fallo observado en la corrida con modelo real; por sí sola no acredita una nueva corrida del arreglo contra Gemini.

- `vendor/bin/phpstan analyse --no-progress --memory-limit=1G app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php`: sin errores.
- `node evals/validate.mjs`: 305 casos válidos, incluido el caso de infraestructura `FAIL-269`.
- Revisión independiente por el hilo raíz, aplicando `tenant-isolation-reviewer` y `llm-security-reviewer`: sin hallazgos en el diff. Se contrastaron `failToHuman`, `deliver`, `requestHuman`, el descarte ante takeover y los tests negativos. Los métodos de regresión se ubicaron al final de la clase para evitar una colisión de integración con EVP-271, sin cambiar sus aserciones.

## 5. Pendientes y riesgos

- Comprobar el arreglo con el modelo real cuando el entorno autorizado lo permita. Las revisiones independientes del diff ya quedaron registradas arriba.
- No se desplegó ni se probó producción. El SHA efectivo de staging seguía sin verificación independiente al cerrar EVP-263.
- El arreglo deriva cualquier fallo de `solicitar_visita` mediante el fallback existente, incluso si el error podría resolverse corrigiendo datos en otro turno. No se amplía el flujo de recuperación dentro de este ticket.
- `failToHuman()` conserva su tratamiento existente del run ante conflictos de control; la prueba acredita que no se reemplaza al asesor ni se envía un aviso de una época anterior.

## Revisión de Mauro — 2026-12-17

Decisión vigente, sin cambios en este ticket: cualquier fallo de `solicitar_visita` deriva de inmediato, incluso los que se podrían corregir en otro turno (falta de contacto o fecha inválida). Se elige así porque derivar es el camino seguro: el asesor recibe la conversación y no queda una promesa sin respaldo. El costo es una derivación evitable, visible en CRM-011 (visita a una unidad no publicada).

Para distinguir errores recuperables se propone un ticket aparte. Sin ese ticket, el comportamiento queda como está. Con esto, el PR pasa a revisión.
