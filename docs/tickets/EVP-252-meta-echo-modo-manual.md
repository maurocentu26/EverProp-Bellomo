# EVP-252 — Meta (Instagram/Messenger): respuesta directa de asesor (`is_echo`) pasa la conversación a modo manual

Rama `ticket/EVP-252-meta-echo-modo-manual` (desde `origin/develop` `f40f36f`) · sin commits todavía (pendiente de autorización) · fecha 2026-12-12 · agente para Mauro Centurión

## 1. Qué pedía el ticket

Cuando un asesor responde directamente al cliente desde la app de Meta o Business Suite (`message.is_echo === true` en el webhook social de Instagram o Messenger), en lugar de descartar el evento, persistir la respuesta humana, pasar la conversación a **modo manual** (`HUMAN_ACTIVE` / `bot_mode = HUMAN_ONLY`), cancelar envíos pendientes del bot bajo `control_epoch` (ADR D11) y exigir que un asesor reactive explícitamente la IA desde la bandeja si desea delegar nuevamente la conversación.

Fuera de alcance: postbacks e ice breakers (`EVP-253`), respuesta automática a archivos sin texto (`EVP-250`).

## 2. Qué se implementó

- [`everprop-api/app/Domain/Conversations/Services/MetaWebhookProcessor.php`](../../everprop-api/app/Domain/Conversations/Services/MetaWebhookProcessor.php):
  - Inyecta `ContactIdentityResolver` y `ConversationControl`.
  - `social()` enruta eventos `is_echo === true` hacia `handleSocialEcho()`.
  - `handleSocialEcho()` valida `$mid`, `$senderId === $accountId` y `$recipientId` (formato estricto, distinto de `$accountId`; inválidos registran `DroppedMetaEvents::record('INCOMPLETE_EVENT', ...)`), descarta ecos originados por EverProp (`app_id` coincidente con `services.meta.app_id` / `services.meta.instagram_app_id`, o `provider_message_id` ya existente en `messages` para `(tenant_id, channel_account_id)`), resuelve el contacto y llama a `ConversationControl::recordExternalHumanReply()`.
- [`everprop-api/app/Domain/Conversations/Services/ConversationControl.php`](../../everprop-api/app/Domain/Conversations/Services/ConversationControl.php):
  - `recordExternalHumanReply()` + `lockOrCreateExternalConversation()`: bajo `DB::transaction(..., 3)` y lock de conversación (o `channel_accounts` al crear hilo nuevo), revalida idempotencia por `(tenant_id, channel_account_id, provider_message_id)`, inserta el mensaje `OUTBOUND` (`sender_type = 'USER'`, `delivery_status = 'SENT'`, `metadata_json.source = 'meta_echo'`), incrementa `control_epoch`, ejecuta `cancelPendingBotSends()`, cambia a `TRANSITION_PENDING` o `HUMAN_ACTIVE`, fija `bot_mode = 'HUMAN_ONLY'`, reabre hilos cerrados limpiando `controlled_by_user_id = null`, cierra sesiones `ACTIVE` de chatbot como `HANDED_OFF` y registra `CONVERSATION_TAKEN_OVER` en `domain_outbox`.
  - `takeover()`: permite tomar control cuando `controlled_by_user_id === null` en `HUMAN_ACTIVE`/`TRANSITION_PENDING`.
- [`everprop-api/app/Domain/Conversations/Http/Controllers/AdminConversationController.php`](../../everprop-api/app/Domain/Conversations/Http/Controllers/AdminConversationController.php):
  - `assertControls()`: permite al `SALES_ADVISOR` asignado ejecutar `resume`/`close`/`resolveUnknown` cuando `control_state` está en `['HUMAN_ACTIVE', 'TRANSITION_PENDING']` con `controlled_by_user_id === null` (mientras `reply`/`suggest`/`attach` siguen exigiendo `takeover()`).
- [`everprop-api/app/Domain/Conversations/Services/InboundMessageService.php`](../../everprop-api/app/Domain/Conversations/Services/InboundMessageService.php):
  - `persist()` devuelve `bot_handles` y `accept()` despacha `RunAgentJob` solo cuando la conversación sigue en `BOT_STATES`, evitando encolar turnos de IA cuando la conversación ya pasó a modo manual.
- [`everprop-api/app/Domain/Conversations/Services/OutboundDispatcher.php`](../../everprop-api/app/Domain/Conversations/Services/OutboundDispatcher.php):
  - `settle()`: si mientras un envío propio estaba `PROCESSING` llegó un eco sin `app_id` con el mismo `provider_message_id`, elimina la fila duplicada `meta_echo` bajo el lock de la conversación antes de asentar `provider_message_id` en el mensaje original (evita colisión en `uq_messages_channel_provider`).
- Tests:
  - [`everprop-api/tests/Feature/Conversations/MetaEchoManualModeTest.php`](../../everprop-api/tests/Feature/Conversations/MetaEchoManualModeTest.php): IG y Messenger en `AI_ACTIVE`, hilo nuevo, eco propio (`app_id` y `provider_message_id`), idempotencia y eventos incompletos, reactivación explícita (`resume` por gerente y asesor asignado) + `takeover`, reapertura de `CLOSED`, aislamiento cross-tenant (mismo `mid` y endpoints `404`), negativos por rol/asignación (`404`/`403`/`409`) y carrera `PROCESSING` en `settle()`.
  - [`everprop-api/tests/Feature/Conversations/MetaSocialWebhookTest.php`](../../everprop-api/tests/Feature/Conversations/MetaSocialWebhookTest.php) y [`everprop-api/tests/Feature/Conversations/MetaDroppedEventsTest.php`](../../everprop-api/tests/Feature/Conversations/MetaDroppedEventsTest.php): fixtures de eco propio actualizadas con `app_id` de EverProp.

Sin cambios de esquema SQL ni variables nuevas.

## 3. Por qué esta solución

- Reutiliza `cancelPendingBotSends()`, `control_epoch`, `TRANSITION_PENDING`, `domain_outbox` (`CONVERSATION_TAKEN_OVER`) y `MetaWebhookProcessor::socialEventKind()` sin crear estados paralelos.
- La doble verificación (`app_id` + `provider_message_id` + limpieza segura en `OutboundDispatcher::settle()`) evita tanto falsos positivos sobre envíos de EverProp como colisiones de clave única si Meta entrega un eco antes de concluir el `settle()`.

## 4. Cómo se verificó

Entorno: Docker local `everprop-api` (MySQL 8.4 + Redis 8.2, PHP 8.4, volumen `evp249-vendor`), base `bellomo_crm_test`.

| Comprobación | Resultado |
|---|---|
| `vendor/bin/pint --test` | PASS (385 archivos) |
| `vendor/bin/phpstan analyse --memory-limit=512M` | `[OK] No errors` (353 archivos) |
| `php artisan test tests/Feature/Conversations/MetaEchoManualModeTest.php tests/Feature/Conversations/MetaSocialWebhookTest.php tests/Feature/Conversations/MetaDroppedEventsTest.php tests/Feature/Conversations/HandoffAndDispatchTest.php tests/Feature/Conversations/AiChannelModesTest.php tests/Feature/Conversations/QueueDispatchFlowTest.php tests/Feature/Conversations/QueueLanesTest.php` | 65 pasan, 0 fallan (691 aserciones) |

Revisiones independientes obligatorias:
- Pasada 1 detectó métodos duplicados en `MetaWebhookProcessor.php`, carrera en `settle()`, despacho innecesario de `RunAgentJob`, falta de chequeo `sender.id === $accountId`, `TRANSITION_PENDING` en `assertControls()` y cobertura de negativos cross-tenant/RBAC en tests. Todos fueron corregidos.
- Pasada 2:
  - `tenant-isolation-reviewer`: **APROBADO — Sin hallazgos** (0 BLOQUEANTE / 0 ALTO / 0 MEDIO).
  - `llm-security-reviewer`: **APTO** (todos los hallazgos de Pasada 1 verificados como resueltos; nota informativa: si un gerente hace `resume()`, los ecos externos figuran como `[Asesor]` delimitados por `OutputGuard`).

## 5. Pendientes y riesgos

- **Solapamiento con EVP-250:** ambos tickets modifican `InboundMessageService.php` y `ConversationControl.php`. Al integrar el segundo, conservar `$botHandles` + `recordExternalHumanReply` + `takeover` de `EVP-252` junto con `queueBotNotice` + `TEXT_TURN_TYPES` + `unsupportedMediaNotice` de `EVP-250`.
- **Requisito para staging/producción (`EVP-244`):** asegurarse de configurar `META_APP_ID` (y `META_INSTAGRAM_APP_ID` si aplica Instagram Login) en el gestor de secretos del entorno para que los ecos propios de EverProp se descarten por `app_id` de inmediato.
- Verificado solo en local; staging y producción no fueron tocados.
