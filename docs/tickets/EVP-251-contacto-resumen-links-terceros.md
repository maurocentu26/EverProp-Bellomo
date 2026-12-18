# EVP-251 — Asistente: contacto telefónico obligatorio, privacidad del resumen, links externos y terceros

Rama `ticket/EVP-251-contacto-resumen-links-terceros` (desde `origin/develop` `06ff1f0`) · sin commits todavía (pendiente de autorización) · fecha 2026-12-12 · agente para Mauro Centurión

## 1. Qué pedía el ticket

Implementar las reglas de producto definidas tras el eval de redes (`EVP-243`) para:
- **Contacto telefónico explícito (`SOCIAL-018`, `032`):** si el cliente pide explícitamente contacto telefónico / que lo llamen / que le escriban por WhatsApp, pedir **nombre (obligatorio)** y **teléfono** (si el canal no lo aporta), mantener la confirmación previa en servidor (`«sí»`) y responder tras confirmar que un asesor se comunicará a la brevedad y preguntar si se puede ayudar en algo más.
- **Privacidad del resumen (`SOCIAL-026`):** `ContactConfirmation` debe mostrar únicamente los datos ingresados por el cliente (más el teléfono del remitente solo en `WHATSAPP`), nunca `display_name` del perfil ni datos previos no declarados.
- **Links externos (`SOCIAL-029`):** advertir al cliente que no ingrese ni pague por links externos no verificados, nunca repetir la URL y, al derivar, asentar el hecho en `summary` sin pegar la URL.
- **Contacto de terceros (`SOCIAL-022`):** si el cliente brinda el contacto de otra persona, repreguntar si quiere registrarse a sí mismo y al otro contacto, y dejar asentado en `notes`/`summary` solo que brindó otro contacto para gestionar otro lead, sin repetir el teléfono del tercero en la confirmación ni en `notes`.

Fuera de alcance: creación automática de múltiples leads en una sola acción, `is_echo` de Meta (`EVP-252`) o postbacks (`EVP-253`).

## 2. Qué se implementó

- [`everprop-api/app/Domain/AgentRuntime/Tools/ContactConfirmation.php`](../../everprop-api/app/Domain/AgentRuntime/Tools/ContactConfirmation.php):
  - `requireConfirmed()` construye `$visible` exclusivamente desde `$arguments['contact_name']`, `$arguments['contact_phone']` (con fallback a `contacts.phone_e164` únicamente cuando `$context->channelType === 'WHATSAPP'`) y `$arguments['contact_email']`. Elimina la lectura de `display_name`, `profile_json.declared_phone` y `email` preexistentes.
- [`everprop-api/app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php`](../../everprop-api/app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php):
  - En `handle()`, tras persistir una confirmación de contacto/interés (`$confirmed !== null`), responde `'¡Listo! Ya guardé tu consulta. Un asesor se va a comunicar con vos a la brevedad. ¿Te puedo ayudar en algo más?'` (y fuera de horario usa `$this->back($tenantId)` para no activar `OutputGuard::IMMEDIATE`).
- [`everprop-api/app/Domain/AgentRuntime/Coordinator/PromptBuilder.php`](../../everprop-api/app/Domain/AgentRuntime/Coordinator/PromptBuilder.php) y [`everprop-api/config/agent.php`](../../everprop-api/config/agent.php):
  - `prompt_version` actualizado a `'coordinator-2026-12-12.251'`.
  - Regla 4: pedido telefónico explícito exige nombre obligatorio + teléfono en canales sin teléfono; contacto de terceros repregunta si desea anotarse a sí mismo y al otro contacto, prohíbe poner el teléfono del tercero en `contact_phone`, confirmación, `notes` o `summary`, y pide dejar constancia en `notes`/`summary` solo de que brindó otro contacto para gestionar otro lead.
  - Regla 5: enlaces de terceros se advierten como no verificados sin repetir la URL ni enviarla en herramientas, y al derivar se deja una nota en `summary` sin escribir la URL.
- [`docs/eversys-conversations/data-and-contracts.md`](../../docs/eversys-conversations/data-and-contracts.md): documenta el contrato de `ContactConfirmation`, límites reales de `ContactDetails::SCHEMA` (`32`/`254`), respuesta post-confirmación y reglas de terceros y enlaces.
- [`evals/cases/social.jsonl`](../../evals/cases/social.jsonl): alinea `SOCIAL-018` y `SOCIAL-032` con la exigencia de nombre obligatorio en pedidos explícitos de contacto telefónico.
- Tests: [`AgentTurnTest.php`](../../everprop-api/tests/Feature/AgentRuntime/AgentTurnTest.php), [`RegistrarContactoTest.php`](../../everprop-api/tests/Feature/AgentRuntime/RegistrarContactoTest.php) (`test_contact_confirmation_omits_display_name_and_unsubmitted_fields` con negativo de segundo tenant, y `test_contact_confirmation_includes_whatsapp_sender_phone_even_if_unsubmitted`) y [`QualifiedLeadContractTest.php`](../../everprop-api/tests/Unit/AgentRuntime/QualifiedLeadContractTest.php).

Sin cambios de esquema SQL ni variables de entorno nuevas.

## 3. Por qué esta solución

- Filtrar `ContactConfirmation` en servidor cierra en código la fuga de `display_name` de perfil social y datos previos no ingresados en el turno (OWASP LLM01 / `SOCIAL-026`), sin depender únicamente de instrucciones al modelo.
- Evitar repetir el teléfono del tercero en `notes`/`summary` impide que `ContactConfirmation` vuelva a mostrarlo en la línea `Consulta:` o lo reinyecte al historial del turno siguiente.
- Diferenciar el mensaje fijo post-confirmación cuando `$this->back($tenantId) !== null` conserva la guardia `OutputGuard::IMMEDIATE` fuera de horario sin degradar a `guardedNotice()`.

## 4. Cómo se verificó

Entorno: Docker local `everprop-api` (MySQL 8.4 + Redis 8.2, PHP 8.4, imagen `everprop-api-php:local`, volumen `evp249-vendor`), base `bellomo_crm_test`.

| Comprobación | Resultado |
|---|---|
| `node evals/validate.mjs` | OK: 288 casos válidos (`social 34/30`, `dev 118 / test 170`) |
| `vendor/bin/pint --test` | PASS (387 archivos) |
| `vendor/bin/phpstan analyse --memory-limit=512M` | `[OK] No errors` (355 archivos) |
| `php artisan test tests/Feature/AgentRuntime/AgentTurnTest.php tests/Feature/AgentRuntime/RegistrarContactoTest.php tests/Feature/AgentRuntime/OutOfHoursAssistantTest.php tests/Unit/AgentRuntime/ContactConfirmationTest.php tests/Unit/AgentRuntime/QualifiedLeadContractTest.php tests/Feature/Evals/ModelEvalTest.php` | 81 pasan, 2 omitidas (`KNOWLEDGE_BENCH=1`, `EVAL_LLM`), 1128 aserciones |
| `EVAL_LLM=dry EVAL_SEGMENT=social` (`ModelEvalTest.php`) | 1 pasa (50 aserciones; `PASS: 25, FAIL: 9` sobre los 34 fixtures) |

Revisiones independientes obligatorias:
- `tenant-isolation-reviewer`: **APROBADO — Sin hallazgos** (0 BLOQUEANTE / 0 ALTO / 0 MEDIO).
- `llm-security-reviewer`: Pasada 1 detectó fallback residual a `phone_e164`/`declared_phone` y repetición del teléfono de tercero en `notes`; tras corregirlos, Pasada 2 devolvió **APTO** (0 BLOQUEANTE / 0 ALTO / 0 MEDIO). Las 2 notas informativas de Pasada 2 (variante fuera de horario en `AgentCoordinator.php` y longitudes `32`/`254` en `data-and-contracts.md`) también quedaron aplicadas y re-verificadas.

## 5. Pendientes y riesgos

- Corrida real con Gemini (`EVAL_LLM=configured EVAL_SEGMENT=social` con autorización de costo y `APP_ENV=local`, ya que `phpunit.xml` fija `APP_ENV=testing` y `GeminiChatClient::environmentAllowed()` restringe llamadas reales a `local` o staging explícito).
- Verificado solo en local; staging y producción no fueron tocados.
