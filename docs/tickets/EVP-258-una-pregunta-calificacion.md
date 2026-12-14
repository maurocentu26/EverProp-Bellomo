# EVP-258 — Asistente IA: una sola pregunta de calificación por mensaje y sin repetir la forma de pago

Rama `ticket/EVP-258-una-pregunta-calificacion` · commits `(pendiente)` · fecha 2026-12-13 · Claude (Opus 5.5) con Mauro Centurión

## 1. Qué pedía el ticket

En la prueba de staging del 13/12 (prompt `coordinator-2026-12-13.256`), 6 respuestas fallaron en la pregunta de calificación:

- juntaban dos preguntas en un mensaje, una de ellas la forma de pago ("¿tenés algún día y horario preferido? Además, ¿cómo pensás pagarlo?");
- repetían la forma de pago sin que el cliente la hubiera contestado;
- la preguntaban ante consultas informativas ("¿qué documentación necesito?");
- al explorar, sumaban "¿buscás con algún presupuesto aproximado?".

Criterios:

- Un control en el servidor, no solo en el prompt, que quite la pregunta de pago o de presupuesto en tres casos, **sin derivar**:
  - si ya se hizo antes;
  - si el mismo mensaje trae otra pregunta;
  - si el cliente no mostró interés concreto.
- Tests con los casos reales y sus gemelos negativos.
- Casos de evaluación.
- Ajuste del prompt si hace falta.

## 2. Qué se implementó

- **`OutputGuard::withoutExtraPaymentQuestion()`** (`everprop-api/app/Domain/AgentRuntime/Coordinator/OutputGuard.php`).
  - Lee la respuesta por oraciones. Una oración cuenta como pregunta si tiene "?" o empieza con "contame…" o "decime…".
  - Una pregunta de pago o de presupuesto se quita de la respuesta en tres casos:
    - la forma de pago ya aparece en un mensaje anterior del asistente o de un asesor;
    - la respuesta trae otra pregunta;
    - ningún mensaje del cliente muestra interés concreto (visitar, precio, cuotas, financiación, que lo llamen, o "quiero reservar/comprar/avanzar"). "¿Cómo es el proceso para reservar?" no cuenta: pide información.
  - Si una misma oración une dos preguntas ("¿qué querés hacer con el lote y cómo pensás pagarlo?"), se conserva la primera.
  - Si antes de la pregunta hay una afirmación ("No ingreses ni pagues en links externos, ¿cómo pensás pagarlo?"), se conserva la afirmación.
  - Un ofrecimiento ("¿Querés que un asesor te arme un presupuesto?") no cuenta como pregunta de pago.
  - En el historial solo cuentan las preguntas, no una afirmación como "la forma de pago te la detalla un asesor".
  - Se conservan los saltos de línea de la respuesta.
  - Si no queda texto, se responde "¿Te puedo ayudar con algo más?".
  - Nunca deriva ni marca la respuesta como inválida.
- **Coordinador** (`AgentCoordinator::qualified()`):
  - se aplica en `run()`, **después** de que `screen()` aprobó la respuesta completa: el recorte solo quita texto, y si la parte quitada tenía algo prohibido el control ya derivó;
  - no se aplica al resumen de confirmación de contacto ni a los borradores del copiloto, que no pasan por `run()`;
  - la traza guarda `adjusted: ["PAYMENT_QUESTION"]` cuando se recortó algo.
- **Prompt** (`PromptBuilder`, regla 5): "como mucho, una pregunta opcional por zona o barrio, nunca por presupuesto". Versión `coordinator-2026-12-13.258`.
- **Tests:**
  - `OutputGuardTest::test_the_payment_question_is_asked_once_alone_and_after_interest`: 16 casos, incluidos los textos reales de staging, los gemelos que deben pasar sin cambios y los que salieron de la revisión;
  - `AgentTurnTest::test_the_payment_question_is_cut_while_the_visitor_explores_and_never_repeated`: recorre el flujo completo de una conversación.
- **Evaluación:** `CRM-037` a `CRM-040` en `evals/cases/crm.jsonl`.

## 3. Por qué esta solución

- El prompt ya pedía todo esto y el modelo no lo cumplía; endurecer el texto otra vez no da garantías. Un recorte determinista en el servidor sí.
- **Recortar en lugar de rechazar:** la falla es de tono, no de seguridad. Derivar o mostrar un aviso genérico sería peor que la respuesta sin la pregunta sobrante, y una tercera llamada al modelo cuesta (tope de 2 por turno).
- **Después de `screen()`:** el control de salida ve la respuesta entera, así una violación dentro de la oración quitada no se pierde; y como el recorte solo borra, no puede introducir nada nuevo.
- **Se reutilizó** `history()` y `visitorMessages()` del coordinador. No hay tablas ni configuración nuevas.

## 4. Cómo se verificó

- `node evals/validate.mjs`: OK, 300 casos válidos.
- Docker local (stack `everprop-evp255` montado en este worktree, PHP 8.4, MySQL 8.4): `php artisan test tests/Feature/AgentRuntime tests/Unit/AgentRuntime tests/Feature/Conversations`: 940 pasaron, 1 omitido (5828 aserciones).
- Pint `--test`: OK (388 archivos) · PHPStan: sin errores.
- Revisión `llm-security-reviewer` (subagente, solo lectura): sin bloqueantes. Se aplicaron los 4 should-fix:
  - no perder una advertencia que esté en la misma oración;
  - no tomar ofrecimientos como preguntas de pago;
  - en el historial, contar solo preguntas;
  - recortar después de `screen()`.
  - También dos nits: conservar los saltos de línea y no partir una elección ("¿Colinas o Huasi?").
- **No verificado:** el comportamiento con el modelo real en staging. Después del merge hay que repetir las sesiones 1, 4 y 5 de la prueba del 13/12.

## 5. Pendientes y riesgos

- `ponytail:` la detección usa listas de palabras para "interés" y para "pregunta de pago". Una forma de preguntar que no esté en la lista pasa como antes, y un falso positivo solo quita una pregunta, nunca información.
- Si el asistente pregunta el pago correctamente y el cliente no contesta, no se vuelve a preguntar en toda la conversación. Lo retoma el asesor.
- Conflicto esperado con EVP-259, EVP-260 y EVP-261 en `AgentCoordinator`, `PromptBuilder` y `config/agent.php` (`prompt_version`): resolver al mergear en orden.
- Sin forwards SQL.
