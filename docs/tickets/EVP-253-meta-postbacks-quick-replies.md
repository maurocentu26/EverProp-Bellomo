# EVP-253 — Meta (Instagram/Messenger): soportar postbacks (ice breakers, Empezar, menú) y quick replies

Rama `ticket/EVP-253-meta-postbacks-quick-replies` (desde `origin/develop` `06ff1f0`) · sin commits todavía (pendiente de autorización) · fecha 2026-12-12 · agente para Mauro Centurión

## 1. Qué pedía el ticket

Evitar que las interacciones con botones fijos de Instagram y Facebook Messenger (`messaging[].postback`: ice breakers, botón «Empezar» / Get Started, menú persistente; y `message.quick_reply`) se descarten sin registro en la bandeja ni respuesta cuando corresponde:
- Normalizar `postback` tomando únicamente `postback.title` acotado como mensaje entrante (`TEXT`, categoría `INTERACTIVE`), descartando por completo `postback.payload` para no inyectar instrucciones al historial ni al LLM.
- Asegurar idempotencia aun cuando Meta no envíe `postback.mid`, verificación de sender/canal/firma e aislamiento multi-tenant.
- Procesar `message.quick_reply` conservando `message.text` como `TEXT` (y `SYSTEM` si llega sin texto), etiquetado `INTERACTIVE` en `metadata_json`, sin persistir ni exponer `quick_reply.payload`.

Fuera de alcance: gestión de ice breakers o menú persistente vía Graph API, e `is_echo` de asesores (`EVP-252`).

## 2. Qué se implementó

- [`everprop-api/app/Domain/Conversations/Services/MetaWebhookProcessor.php`](../../everprop-api/app/Domain/Conversations/Services/MetaWebhookProcessor.php):
  - Extrae `validSocialSender()` y `acceptSocialInbound()` para compartir la validación estricta de remitente (`!== $accountId`, formato `/\A[0-9A-Za-z_.-]{1,128}\z/`, registro en `DroppedMetaEvents::record('INCOMPLETE_EVENT', ...)` si falta o es inválido) y el armado seguro de `InboundMessage`.
  - Agrega `handleSocialPostback()` para eventos `messaging[].postback`: exige `postback.title` no vacío (acotado a 512 caracteres), lo persiste como `type: 'TEXT'` con `event_kind: 'INTERACTIVE'` y descarta `postback.payload` de `text_body` y `metadata_json`. Si falta `postback.mid`, genera un identificador determinista `'pb:'.hash('sha256', $channel->tenant_id.'|'.$channel->id.'|'.$channelType.'|'.$accountId.'|'.$senderId.'|...|'.$title.'|'.$payload)`.
  - Actualiza `social()` y `socialEventKind()` para `message.quick_reply`: conserva `message.text` (descartando `quick_reply.payload`) como `TEXT` con `event_kind: 'INTERACTIVE'`, o `SYSTEM` + `INTERACTIVE` cuando llega sin texto.
- [`everprop-api/tests/Feature/Conversations/MetaSocialPostbackTest.php`](../../everprop-api/tests/Feature/Conversations/MetaSocialPostbackTest.php):
  - Cubre Instagram y Messenger (`postback` y `quick_reply` con/sin texto), despacho de `RunAgentJob` en `AI_ACTIVE` y supresión en `DISABLED`/`COPILOT`/`HUMAN_ACTIVE`, mitigación de prompt injection en `title` (truncado a 512) y descarte de `payload`, idempotencia con y sin `mid`, rechazo de eventos incompletos y aislamiento cross-tenant (con el mismo `mid` y sin `mid`).

Sin cambios de esquema SQL ni variables de entorno nuevas.

## 3. Por qué esta solución

- Reutiliza el allowlist `INTERACTIVE` ya existente en `MetaWebhookProcessor::presentEventKind()` y todo el pipeline durable (`InboundMessageService`, `ConversationControl`, `OutboundDispatcher`), evitando exponer `payload` al inbox o al contexto del coordinador.
- Incluir `$channel->tenant_id` y `$channel->id` al inicio del hash determinista `pb:` garantiza aislamiento criptográfico por tenant y cuenta de canal cuando Meta omite `mid`.

## 4. Cómo se verificó

Entorno: Docker local `everprop-api` (MySQL 8.4 + Redis 8.2, PHP 8.4, imagen `everprop-api-php:local`, volumen `evp249-vendor`), base `bellomo_crm_test`.

| Comprobación | Resultado |
|---|---|
| `vendor/bin/pint --test` | PASS (388 archivos) |
| `vendor/bin/phpstan analyse --memory-limit=512M` | `[OK] No errors` (356 archivos) |
| `php artisan test tests/Feature/Conversations/MetaSocialPostbackTest.php tests/Feature/Conversations/MetaSocialWebhookTest.php tests/Feature/Conversations/MetaDroppedEventsTest.php tests/Feature/Conversations/MetaEchoManualModeTest.php` | 34 pasan, 0 fallan (348 aserciones) |

Revisiones independientes obligatorias:
- `llm-security-reviewer`: **APTO — Sin hallazgos** (0 BLOQUEANTE / 0 ALTO / 0 MEDIO).
- `tenant-isolation-reviewer`: Pasada 1 detectó hallazgo **BLOQUEANTE** por ausencia de `tenant_id`/`channel_id` en el hash `pb:`; tras incorporarlos y probar el caso sin `mid` entre dos tenants, Pasada 2 devolvió **APROBADO — Sin hallazgos** (0 BLOQUEANTE / 0 ALTO / 0 MEDIO).

## 5. Pendientes y riesgos

- Verificado solo en local; staging y producción no fueron tocados. Al probar en staging (`EVP-244`), validar un evento real de ice breaker / botón «Empezar» y quick reply en Instagram/Messenger.
