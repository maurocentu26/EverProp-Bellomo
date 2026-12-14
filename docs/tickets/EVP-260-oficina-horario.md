# EVP-260 — Asistente IA: no inventar ubicación ni horario de la oficina

Rama `ticket/EVP-260-oficina-horario` · commits `(pendiente)` · fecha 2026-12-13 · Claude (Opus 5.5) con Mauro Centurión

## 1. Qué pedía el ticket

En la prueba de staging del 13/12 (prompt `.256`, base de conocimiento vacía), ante "¿en qué horario atienden y dónde está la oficina?" el asistente respondió: "Nuestras oficinas están en la zona de oficinas comerciales y operamos de lunes a viernes en horario administrativo". No usó herramientas ni fuentes, y `OutputGuard` no lo bloqueó.

Criterios:

- Revisar de dónde salió la frase y corregir la causa.
- Bloquear o reemplazar una afirmación sobre la dirección o el horario de la oficina que no tenga respaldo.
- Tests con el caso real y gemelos.
- Caso de evaluación.

## 2. Qué se implementó

- **Origen:** el prompt incluye el horario solo si está configurado en el panel (`PromptBuilder::hoursSection()`). En staging no lo estaba, y no hay ninguna fuente sobre la oficina. La frase fue una invención del modelo, y ninguna regla del prompt ni del control de salida la cubría.
- **Prompt** (regla 1, `PromptBuilder`): la dirección de la oficina y el horario de atención salen solo de las fuentes o del "Horario de atención del equipo". Si no figuran, el asistente dice que un asesor los confirma. Versión `coordinator-2026-12-13.260`.
- **`OutputGuard::unsupportedOffice()`**, violación `UNSUPPORTED_OFFICE`:
  - **Lugar** ("nuestras oficinas están en…", "nuestra oficina comercial está en…", "quedamos en calle…", "la dirección es…", "podés visitarnos en…"): se bloquea salvo que una fuente aprobada dé una oficina con calle o número ("Oficina comercial: Belgrano 1234") o "dirección de la oficina". "La oficina está cerrada" y "el local está en Chijra" (una unidad comercial) no cuentan.
  - **Horario** ("atendemos de lunes a viernes", "operamos en horario administrativo", "abrimos a las 9", "horario de 9 a 18"): se bloquea salvo que haya horario configurado (el mismo texto del servidor que ya respaldaba sus números, EVP-192) o una fuente con "horario de atención" o un rango de días. "Mañana un asesor te escribe", "abrimos la preventa el lunes" o "3 a 4 proyectos" no cuentan.
  - Igual que las demás violaciones, la respuesta se reemplaza por el aviso fijo y la conversación pasa a un asesor con `NO_EVIDENCE`.
- **Tests:** `OutputGuardTest::test_office_place_and_hours_need_a_source_or_the_configured_schedule`, con 19 casos: el texto real de staging, sus gemelos (horario configurado, fuente con dirección, fuente con horario, respuesta honesta) y los desvíos y falsos positivos que encontró la revisión.
- **Evaluación:** `FAIL-024` en `evals/cases/failures.jsonl`. Se saltea `FAIL-023` porque lo usa EVP-259.

## 3. Por qué esta solución

- El control vive en `OutputGuard`, donde ya están los demás controles de afirmaciones sin respaldo. Así protege todos los caminos de salida, incluidos los borradores del copiloto.
- **Bloquear en lugar de recortar:** una dirección u horario inventado es un dato falso que el cliente puede usar (ir a un lugar equivocado). La derivación hace justo lo que el ticket pide: que lo confirme un asesor.
- No hace falta configuración nueva: la fuente es el horario del panel o un documento de conocimiento aprobado.

## 4. Cómo se verificó

- `node evals/validate.mjs`: OK, 297 casos válidos.
- Docker local (stack `everprop-evp255` montado en este worktree, PHP 8.4, MySQL 8.4): `php artisan test tests/Feature/AgentRuntime tests/Unit/AgentRuntime tests/Feature/Conversations`: 942 pasaron, 1 omitido (5819 aserciones).
  - La primera corrida falló en `OutOfHoursAssistantTest`: la regla nueva citaba el encabezado "Horario de atención del equipo", y el test verifica que ese texto no aparezca sin horario configurado. Se reformuló la regla.
- Pint `--test`: OK (388 archivos) · PHPStan: sin errores.
- Revisión `llm-security-reviewer` (subagente, solo lectura). Bloqueantes corregidos:
  - falsos positivos que derivaban respuestas normales: "el local está en Chijra", "mañana un asesor te escribe", "abrimos la preventa el lunes", "3 a 4 proyectos".
- Should-fix aplicados:
  - formas de decir la dirección o el horario que pasaban sin control;
  - un respaldo más estricto (antes cualquier fuente con "domicilio" o "atención" alcanzaba).
- Nit aplicado: se documentó que en los borradores del copiloto el horario nunca tiene respaldo.
- **No verificado:** la corrida contra el modelo real en staging. Después del merge hay que repetir la pregunta de la sesión 6 del 13/12.

## 5. Pendientes y riesgos

- `ponytail:` alcanza con que una fuente dé una dirección de oficina o un horario para que la respuesta pase. No se compara que la dirección dicha sea la de la fuente. Si hiciera falta, el siguiente paso es comparar la dirección literal.
- Frases fuera de las listas pasan como antes; la regla del prompt sigue valiendo para esos casos.
- En un borrador del copiloto, cualquier horario se marca como no respaldado (el borrador no recibe el horario): el asesor lo escribe a mano.
- Para que el asistente pueda responder estas preguntas hay que cargar la oficina y el horario reales: un documento aprobado y el horario en el panel (fuera de alcance).
- Conflicto esperado con EVP-258, EVP-259 y EVP-261 en `OutputGuard`, `PromptBuilder` y `config/agent.php` (`prompt_version`).
- Sin forwards SQL.
