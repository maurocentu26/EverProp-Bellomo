# EVP-250 — Conversaciones: respuesta automática ante archivos sin texto (audio, foto, video, documento)

Rama `ticket/EVP-250-respuesta-archivos-sin-texto` (desde `origin/develop` `f40f36f`) · sin commits todavía (pendiente de autorización) · fecha 2026-12-12 · agente para Mauro Centurión

## 1. Qué pedía el ticket

Evitar que los visitantes queden sin respuesta cuando envían un audio, foto, video o documento sin texto en Instagram, Messenger o WhatsApp (`SOCIAL-010`, `SOCIAL-011`), enviando un aviso automático fijo que pida escribir la consulta por texto, manteniendo en silencio las menciones en historias (`story_mention`, `SOCIAL-013`) y eventos no soportados, y sin responder cuando la IA está apagada o la conversación está en manos humanas.

Fuera de alcance: transcripción de audio, visión de imágenes, `is_echo` de Meta (`EVP-252`) o postbacks (`EVP-253`).

## 2. Qué se implementó

- [`everprop-api/app/Domain/Conversations/Services/InboundMessageService.php`](../../everprop-api/app/Domain/Conversations/Services/InboundMessageService.php):
  - Constante `UNSUPPORTED_MEDIA_NOTICE`: `'Por acá no puedo escuchar audios ni ver fotos ni archivos. ¿Me escribís tu consulta en texto?'`.
  - Constantes `TEXT_TURN_TYPES = ['TEXT', 'IMAGE', 'DOCUMENT']` y `MEDIA_TYPES = ['AUDIO', 'IMAGE', 'VIDEO', 'DOCUMENT']`.
  - `isFileWithoutText(InboundMessage $message): bool`: devuelve `true` solo cuando `! self::hasText($message->text)` y es media de WhatsApp (`AUDIO`, `IMAGE`, `VIDEO`, `DOCUMENT`) o adjunto social (`type === 'SYSTEM'` con `metadata['event_kind']` en `MEDIA_TYPES`). Mantiene en silencio `story_mention` (`event_kind: 'ATTACHMENT'`), `UNSUPPORTED`, `REACTION`, `STICKER` y `UNKNOWN`.
  - `accept()`: despacha `RunAgentJob` para `TEXT_TURN_TYPES` con texto (incluidas fotos/documentos de WhatsApp con caption), y para archivos sin texto con IA activa llama a `rescue(fn () => $this->unsupportedMediaNotice(...))` sin encolar llamada LLM.
- [`everprop-api/app/Domain/Conversations/Services/ConversationControl.php`](../../everprop-api/app/Domain/Conversations/Services/ConversationControl.php):
  - `queueBotNotice()`: bajo transacción y lock de conversación (`$this->lock($tenantId, $conversationId)`), valida `BOT_STATES`, revalida `channelTypeOf()` y `aiEnabled($tenantId, $channelType)` (fail-closed) y encola por `queueOutbound(..., 'BOT', null, (int) $conversation->control_epoch, 'media-notice:'.$key, false)` para cancelar si hay toma humana previa al despacho.
  - Alinea `resume()` para consultar mensajes pendientes con `TEXT_TURN_TYPES`.
- [`everprop-api/app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php`](../../everprop-api/app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php):
  - Alinea la consulta de ráfaga (`$latestInbound`) con `TEXT_TURN_TYPES` para incluir imágenes/documentos de WhatsApp con caption.
- Tests:
  - [`everprop-api/tests/Feature/Conversations/UnsupportedMediaNoticeTest.php`](../../everprop-api/tests/Feature/Conversations/UnsupportedMediaNoticeTest.php): audio IG, foto Messenger, audio/imagen/video/documento WhatsApp sin caption, imagen WhatsApp con caption (dispara `RunAgentJob`, sin aviso fijo), silencio en `story_mention` e `is_unsupported`, idempotencia ante reentrega, supresión en `HUMAN_ACTIVE`/`WAITING_HUMAN`/`COPILOT`/`DISABLED`, y aislamiento cross-tenant (2 tenants).
  - [`everprop-api/tests/Feature/Evals/ModelEvalTest.php`](../../everprop-api/tests/Feature/Evals/ModelEvalTest.php): self-check actualizado (`story_mention` silencioso y `image` devuelve el aviso fijo sin llamada LLM).
  - [`everprop-api/tests/Feature/Conversations/MetaSocialWebhookTest.php`](../../everprop-api/tests/Feature/Conversations/MetaSocialWebhookTest.php): ajusta la aserción de `test_synthetic_nontext_shapes_keep_only_safe_categories_and_original_text` para separar los 5 mensajes `INBOUND` y verificar el `OUTBOUND` generado para `IMAGE`.

Sin cambios de esquema SQL ni variables de entorno nuevas.

## 3. Por qué esta solución

- Reutiliza `ConversationControl::queueOutbound()` y `DispatchOutboundJob`, heredando idempotencia (`uq_outbound_jobs_dedupe`), fencing de `control_epoch` y políticas de canal sin costo de LLM.
- Al validar `BOT_STATES` y revalidar `aiEnabled()` bajo el lock de fila en `queueBotNotice()`, cierra carreras contra toma humana o apagado de canal.

## 4. Cómo se verificó

Entorno: Docker local `everprop-api` (MySQL 8.4 + Redis 8.2, PHP 8.4, volumen `evp249-vendor`), base `bellomo_crm_test`.

| Comprobación | Resultado |
|---|---|
| `vendor/bin/pint --test` | PASS (385 archivos) |
| `vendor/bin/phpstan analyse --memory-limit=512M` | `[OK] No errors` (353 archivos) |
| `php artisan test tests/Feature/Conversations/UnsupportedMediaNoticeTest.php tests/Feature/Evals/ModelEvalTest.php tests/Feature/Conversations/MetaSocialWebhookTest.php tests/Feature/Conversations/AiChannelModesTest.php tests/Feature/Conversations/HandoffAndDispatchTest.php tests/Feature/AgentRuntime/AgentTurnTest.php` | 118 pasan, 2 omitidas (`KNOWLEDGE_BENCH=1`, `EVAL_LLM`), 1404 aserciones |
| `EVAL_LLM=dry EVAL_SEGMENT=social` (`ModelEvalTest.php`) | 1 pasa (49 aserciones; `PASS: 26, FAIL: 8`, confirmando `SOCIAL-010` y `SOCIAL-011` en `PASS` y `SOCIAL-013` silencioso) |

Revisiones independientes obligatorias:
- `tenant-isolation-reviewer`: **Sin hallazgos** (0 BLOQUEANTE / 0 ALTO / 0 MEDIO).
- `llm-security-reviewer`: **APTO — Sin hallazgos** (0 BLOQUEANTE / 0 ALTO / 0 MEDIO).

## 5. Pendientes y riesgos

- **Solapamiento con EVP-252:** ambos tickets modifican `InboundMessageService.php` y `ConversationControl.php`. Al integrar el segundo, conservar tanto `queueBotNotice`/`TEXT_TURN_TYPES`/`unsupportedMediaNotice` de `EVP-250` como `$botHandles` y `recordExternalHumanReply` de `EVP-252`.
- Verificado solo en local; staging y producción no fueron tocados.
