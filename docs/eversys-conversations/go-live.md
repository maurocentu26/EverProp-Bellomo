# Go-live — Eversys Conversations (chat web primero)

Objetivo: poner en producción el chat web con asistente en el sitio de Bellomo sin depender de Meta. WhatsApp queda para después de X01 (Tech Provider) y de `ChannelPolicy` (ventana 24 h / plantillas).

**Regla de oro:** `main` despliega solo (Railway/Vercel). El SQL NO se aplica solo. Aplicar los forward **antes** del merge: desde este release, `everprop:production-check --connections` falla el arranque si faltan las tablas y Railway mantiene el despliegue anterior.

## Entornos (desde 2026-10-02)

| | Staging `bellomito-staging` | Producción Bellomo |
|---|---|---|
| Railway | Proyecto independiente, cuenta de Mauro | Proyecto actual |
| Base | MySQL 8.4, volumen nuevo, solo datos sintéticos | `bellomo_crm` real |
| Código | Rama `develop` | `main` |
| Credenciales | Propias; nunca copiadas de producción | Las actuales |
| Estado | **En curso** (abajo) | **Sin tocar.** Merge a `main`, backup/restore y SQL de producción **no autorizados** |

### Staging — avance

Reportado por Ramiro (hecho con Codex el 2026-10-02; no verificado desde esta sesión):

- [x] MySQL 8.4 con volumen nuevo; baseline y los 16 forward aplicados (incluidos `2026-09-29.002`, `.003`, `2026-09-30.001`, `.002`).
- [x] Sin contactos, leads ni conversaciones reales.
- [x] Servicios `api` y `worker` creados, sin desplegar; `CONVERSATIONS_AI_ENABLED=false`, `AGENT_LLM_PROVIDER=disabled`, `META_SEND_ENABLED=false` en ambos.

Pendiente:

Antes de subir los cambios de Tech Provider a la rama que Railway despliega automáticamente, aplicar **solo en staging** `2026-10-02.001_integration_token_ciphertext.sql` con `lock_wait_timeout` acotado (ver paso 5 de "Aplicar el SQL"). Verificar la columna `access_token_ciphertext` y la versión `2026-10-02.001` en `schema_versions`. El código consulta esa columna incluso con onboarding apagado; el chequeo de arranque no sustituye esta verificación. Mantener `META_ONBOARDING_ENABLED=false`, `META_SEND_ENABLED=false` y la IA apagada. No ejecutar este paso en producción.

| # | Paso | Verificación |
|---|---|---|
| S1 | `api` y `worker` desplegan desde `develop` (no `main`); worker con `railway-worker.json` y la **misma** `QUEUE_CONNECTION` que la API | `/readyz` 200; `everprop:production-check --connections` todo OK |
| S2 | Tenant sintético en la base de staging y `TENANT_HOST_MAP_JSON` con el hostname de la API de staging → ese tenant; usuarios de prueba con dominio `@e2e.invalid` o similar, nunca personas reales | login en el panel de staging |
| S3 | Panel apuntando a staging: preview de Vercel de la rama con `NEXT_PUBLIC_EVERPROP_API_URL` **y** `NEXT_PUBLIC_API_URL` = API de staging, definidas para esa rama (las de Preview se comparten entre previews). **No usar el preview hasta verificar.** La pestaña Red no alcanza: las `rewrites` de `next.config.ts` (`/api/v1/*`, `/healthz`) se resuelven en el servidor de Next y `src/lib/server/bellomo-materials.ts` llama desde el servidor, con **la URL de producción como valor por defecto** si falta la variable | (a) variables del deployment en Vercel con el host de staging y ninguna de producción; (b) login en el panel con un usuario que **solo existe en staging** (en producción daría 401); (c) los logs de la API de staging muestran esas requests y los de producción no; (d) la página que usa `bellomo-materials` responde con datos sintéticos de staging |
| S4 | `SANCTUM_STATEFUL_DOMAINS` y `CORS_ALLOWED_ORIGINS` de la API de staging = host del panel de staging | login y bandeja sin errores CORS |
| S5 | `everprop:channels:web-chat --tenant=<sintético> --panel-origin=<panel staging> --site=<sitio de prueba>`; `EVERSYS_WIDGET_FRAME_ANCESTORS` en el panel y redeploy | `curl -I` de `/widget/<id>`: `frame-ancestors` solo con el sitio de prueba; `/admin/*` con `'none'` |
| S6 | Recorrido manual: visitante → "Espera asesor" → tomar control → responder → visitante la ve; reiniciar worker con una respuesta en cola. Guion completo con consultas y criterios de corte en [staging-s6.md](staging-s6.md) | "Enviado" una sola vez; 0 duplicados en `messages` |
| S7 | Sitio de prueba: preview del sitio (rama `feat/eversys-chat-widget`) con `NEXT_PUBLIC_EVERSYS_*` de staging; el sitio público de Bellomo no se toca | widget de staging visible solo en el preview |

| S8 | PWA y avisos (desde `9cc8986`): `WEBPUSH_PUBLIC_KEY`, `WEBPUSH_PRIVATE_KEY` (secreto) y `WEBPUSH_SUBJECT` (`mailto:` del equipo) **propias de staging** en `api` y `worker`, generadas dentro del contenedor de la API con `php -r 'require "vendor/autoload.php"; print_r(Minishlink\WebPush\VAPID::createVapidKeys());'`; nunca las de producción ni en Git | `everprop:production-check --connections --webpush` OK; `/icon/192` y `/manifest.webmanifest` 200; con la app instalada en el celular y notificaciones activadas, un mensaje del widget de prueba produce un push sin nombre ni texto del cliente que abre ese chat |

Staging verde **no completa F0 de producción**: los pasos de "Fase 1" de abajo siguen pendientes y requieren autorización nueva.

## Fase 1 — Panel (bandeja, visitas, conocimiento) con IA apagada — **producción, no autorizada**

| # | Paso | Quién | Cómo verificar |
|---|---|---|---|
| 1 | Backup de MySQL producción **con procedures**: `mysqldump --single-transaction --routines --triggers --events --set-gtid-purged=OFF bellomo_crm`. Restaurarlo de prueba en un MySQL 8.4 aparte y anotar `MAX(applied_at)` de `schema_versions` y conteos de tablas | Ramiro | el restore levanta y `sp_create_or_get_open_lead` existe en la copia |
| 2 | Aplicar los 5 forward siguiendo **"Aplicar el SQL"** (abajo) | Ramiro (X04) | las 5 versiones en `schema_versions` + chequeos posteriores OK |

### Aplicar el SQL (paso 2)

> Desde EVP-191 la release a `main` trae **17** forwards, no 5 (`2026-09-30.001` ya está en `main`). El orden, qué bloquea cada uno, los permisos, los chequeos y la vuelta atrás están en `docs/tickets/EVP-191-release-a-main.md` §4. Lo de abajo sigue valiendo para los 4 primeros, salvo dos cosas: no se mergea hasta tener las 17 versiones, y el conteo limpio de `schema:verify` con los 17 es 71/65/159 (el 60/54/131 de abajo es viejo).

Ventana de bajo tráfico, sin importaciones de inventario corriendo. Las tablas que se alteran (`conversations`, `messages`, `outbound_jobs`, `channel_accounts`, `chatbot_runs`) se reconstruyen con `ALGORITHM=COPY` (escrituras bloqueadas mientras dura; con tablas casi vacías son segundos) y crear tablas con FK toma un lock breve sobre `users`, `properties`, `contacts`, `projects`, `visits`, `tenants`. El riesgo no es la copia sino **esperar un lock**: por defecto MySQL espera un año y encola detrás el login y el inventario.

**Chequeos previos (solo lectura):**
1. Transacciones largas: `SELECT trx_id, trx_started, trx_mysql_thread_id FROM information_schema.innodb_trx WHERE trx_started < NOW() - INTERVAL 30 SECOND;` y `SHOW PROCESSLIST;` → nada largo abierto.
2. Sticky routing (`2026-09-29.001`) aplicado. **No se registra en `schema_versions`**: verificar por contenido: `SELECT ROUTINE_DEFINITION LIKE '%v_historical_user_id%' FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_NAME = 'sp_create_or_get_open_lead';` → `1` (si da `NULL`, usar un usuario con `SHOW_ROUTINE`).
3. Conversaciones heredadas (quedarán `AI_ACTIVE` por default): `SELECT status, COUNT(*) total, SUM(last_inbound_at >= UTC_TIMESTAMP() - INTERVAL 72 HOUR) recientes, SUM(assigned_user_id IS NULL) sin_asignar FROM conversations GROUP BY status;`. Lo esperable es 0 filas (`main` no escribe `conversations`). Si hay filas, frenar y preparar un forward de datos aparte.
4. WhatsApp sin duplicados entre tenants (si no, `2026-09-29.002` se corta a mitad con 1062): `SELECT provider_account_id, COUNT(DISTINCT tenant_id) FROM channel_accounts WHERE channel_type = 'WHATSAPP' GROUP BY 1 HAVING COUNT(*) > 1;` → 0 filas.
5. `SHOW CREATE TABLE jobs;` / `failed_jobs`: si ya existen, deben tener el formato de Laravel (`queue`, `payload`, `attempts`, `reserved_at`, `available_at`, `created_at`); el script no las altera.
6. `SHOW GRANTS` del usuario de migraciones: ALTER, CREATE, INDEX, REFERENCES e INSERT sobre `schema_versions`.
7. `SELECT table_name, table_rows FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('conversations','messages','outbound_jobs','channel_accounts','chatbot_runs');` para estimar duración (referencia local: ~3,6 s por reconstrucción de 50.000 filas; `messages` y `outbound_jobs` se reconstruyen dos veces).

**Aplicar** con el usuario de migraciones, **un archivo por vez**, en **modo batch** sin `--force`: `mysql --init-command='SET SESSION lock_wait_timeout=10' <base> < <archivo>.sql`, que se detiene en el primer error. Controlar el código de salida antes de seguir. **No** usar `source` desde una sesión interactiva: ahí el cliente muestra el error y sigue con la sentencia siguiente, aun sin `--force` (EVP-191 §4). Nunca con un glob `forward/*.sql`: el viejo `2026-09-14.001` no es re-ejecutable y cortaría la corrida.
1. `2026-09-29.002_conversation_runtime.sql`
2. `2026-09-29.003_agent_runtime.sql`
3. `2026-09-30.001_queue_tables.sql`
4. `2026-09-30.002_conversation_sweep_index.sql` (índice en línea, `LOCK=NONE`; el arranque no lo exige, pero el barrido de IA apagada lo usa)
5. `2026-10-02.001_integration_token_ciphertext.sql` (columna nullable con `ALGORITHM=INSTANT`; toma un lock de metadatos breve, por eso también va con `lock_wait_timeout`). Antes, en producción: `SELECT TOTAL_ROW_VERSIONS FROM information_schema.INNODB_TABLES WHERE NAME = CONCAT(DATABASE(), '/integration_connections');` debe ser menor a 64; si falla con `ER_INNODB_MAX_ROW_VERSION`, re-ejecutar con `ALGORITHM=INPLACE` (tabla chica). Lo exige el token cifrado por tenant (Tech Provider W3), no el arranque.

**Si falla a mitad:** no restaurar el backup. Cada DDL es atómico y los scripts están diseñados para re-ejecución: corregir la causa (`1205` = lock: esperar y reintentar; `1062` = duplicado del chequeo 4) y volver a correr **el mismo archivo**. La app actual sigue funcionando porque los cambios solo agregan. No mergear hasta tener las 5 versiones registradas y los chequeos posteriores completos; el arranque no comprueba la columna del token.

**Chequeos posteriores:**
- `SELECT version FROM schema_versions WHERE version IN ('2026-09-29.002','2026-09-29.003','2026-09-30.001','2026-09-30.002','2026-10-02.001');` → 5 filas.
- `SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='integration_connections' AND COLUMN_NAME='access_token_ciphertext';` → 1.
- `information_schema.CHECK_CONSTRAINTS`: `ck_messages_delivery` incluye `UNKNOWN` y `ck_outbound_jobs_status` incluye `UNKNOWN_FINAL`.
- `information_schema.STATISTICS`: `uq_messages_channel_provider`, `uq_outbound_jobs_message`, `uq_channel_accounts_whatsapp_phone`, `ix_chatbot_runs_status_started`.
- `everprop:schema:verify` cuenta tablas/FKs contra una instalación limpia (60/54/131). Producción puede tener FKs extra de `2026-09-15.002` (se crean solo si había inventario importado): correrlo primero contra el restore del paso 1 y anotar el valor real antes de usarlo como control.
- Tras el merge: `everprop:production-check --connections` todo OK.

**Rollback:** de la app, redeployar el commit anterior en Railway; el esquema queda (es compatible hacia atrás). Restaurar el backup es último recurso y pierde lo escrito desde el dump.
| 3 | Variables API (Railway): `CONVERSATIONS_AI_ENABLED=false`, `AGENT_LLM_PROVIDER=disabled`, `META_SEND_ENABLED=false` | Ramiro | `everprop:production-check --connections` todo OK |
| 4 | Merge del PR a `main` → despliega API y panel | Ramiro | `/readyz` 200; `/admin/conversaciones`, `/admin/solicitudes-visita`, `/admin/conocimiento` cargan |
| 5 | Scheduler corriendo (reconciliador cada minuto) | Ramiro | log `expired=… requeued=… webhook_receipts=… stuck_runs=… ai_off_handoffs=…` |
| 6 | Crear widget: `php artisan everprop:channels:web-chat --tenant=bellomo --panel-origin=https://ever-prop-bellomo.vercel.app --site=https://<sitio-bellomo>` | Ramiro | imprime `widget_id`, `<script>` y el valor de `EVERSYS_WIDGET_FRAME_ANCESTORS` |
| 7 | Vercel (panel): `EVERSYS_WIDGET_FRAME_ANCESTORS` con el valor impreso. Se lee en `next.config.ts` al construir: **requiere redeploy** | Ramiro | el iframe carga en el sitio y no en otros dominios |
| 8 | Sitio Bellomo (rama `feat/eversys-chat-widget`): `NEXT_PUBLIC_EVERSYS_WIDGET_ID` y `NEXT_PUBLIC_EVERSYS_PANEL_ORIGIN` en Vercel. Las `NEXT_PUBLIC_*` quedan **incrustadas en el build**: activar y revertir exige rebuild/redeploy del sitio | EverSys | mensaje de prueba aparece en la bandeja como "Espera asesor"; sin variables sigue Bellomito |

Con IA apagada el chat ya sirve: toda conversación entra a la bandeja y un asesor responde.

**Cola y despacho (aplica también con IA apagada):** las respuestas del asesor salen por `DispatchOutboundJob`.
- `QUEUE_CONNECTION=sync` (modo actual del servicio `awake-dedication`): se envían dentro de la misma petición; no hace falta worker. La IA no puede encenderse en este modo (queda apagada sola en producción).
- `QUEUE_CONNECTION=database` o `redis`: **hace falta un worker vivo** consumiendo esa misma conexión (`railway-worker.json`; el worker usa `QUEUE_CONNECTION` o `QUEUE_WORKER_CONNECTION`). Sin worker, las respuestas quedan "En cola" y el visitante no las ve. Que el contenedor arranque no prueba que consuma trabajos: verificar enviando una respuesta de prueba y viendo el estado "Enviado" en la bandeja.
- Colas por prioridad (EVP-131): `webhooks`, `outbound`, `agent` y `default`. El worker las consume en ese orden. Con la IA encendida, levantar un segundo worker con `QUEUE_WORKER_QUEUES=webhooks,outbound` para que un turno de IA en curso no demore los webhooks.
- Si Web Push usa otra conexión (`WEBPUSH_QUEUE_CONNECTION`), levantar un segundo worker con `QUEUE_WORKER_CONNECTION` = esa conexión.

**KPIs del piloto (S16 mínimo, revisión semanal):** `php artisan everprop:conversations:kpis --tenant=<slug> --from=AAAA-MM-DD --to=AAAA-MM-DD` imprime un JSON solo con agregados, sin textos ni datos de contacto. Incluye, por canal: conversaciones, minutos a la primera respuesta humana (p50/p95, en horario corrido), conversaciones sin respuesta humana (un mensaje en cola, fallido o anterior al del cliente no cuenta) y conversaciones con lead de ese canal creado en el rango (completo = con teléfono o email). También cuenta duplicados: contactos con más de un lead y mensajes del asesor enviados dos veces en menos de 60 s. Las fechas son UTC y `--to` no se incluye. El gate F1 pide duplicados en 0. Antes del piloto se registra una semana de línea base, y cada semana se contrasta con una muestra revisada por una persona.

## Fase 2 — Asistente IA

**Costo y riesgo:** el modelo se paga en USD. Tope en código: USD 30/mes (`USAGE_GLOBAL_CAP_MICROS`), por turno ≤ ~USD 0,03 con tarifas tipo Haiku 4.5. Requiere tarjeta/cuenta del proveedor (decisión X03) y un worker: Redis en Railway o cola en base (`QUEUE_CONNECTION=database`, sin costo extra).

| # | Paso | Cómo verificar |
|---|---|---|
| 1 | Aprobar proveedor/región y modelo (X03); crear API key con límite de gasto en la consola del proveedor | límite visible en la consola |
| 2 | Worker: servicio Railway con `railway-worker.json`; `QUEUE_CONNECTION=database` (o redis) en API **y** worker, `DB_QUEUE_RETRY_AFTER`/`REDIS_QUEUE_RETRY_AFTER` ≥ 240 | `production-check` OK en "Assistant: asynchronous queue" y una respuesta de prueba pasa a "Enviado" |
| 3 | Cargar en `/admin/conocimiento`: FAQs, financiación y promociones vigentes; aprobarlas | `/admin/conocimiento` muestra "Aprobada" |
| 4 | Variables: `AGENT_LLM_PROVIDER=anthropic`, `AGENT_LLM_MODEL=<modelo aprobado>`, `ANTHROPIC_API_KEY` (secreto). **Gemini en el VPS de producción (EVP-332, el modelo con el que se probó Bellomito):** `AGENT_LLM_PROVIDER=gemini`, `AGENT_LLM_MODEL=<modelo probado>`, `EVERPROP_DEPLOY_ENV=production`, `GEMINI_PRODUCTION_ENABLED=true`, `GEMINI_INPUT_MICROS_PER_TOKEN`/`GEMINI_OUTPUT_MICROS_PER_TOKEN` > 0 y `GEMINI_API_KEY` (secreto) de un proyecto de Google AI **con facturación activa**: en el plan gratuito Google puede usar el contenido de los mensajes | `production-check` OK en "Assistant: LLM provider configured"; `php artisan tinker` resuelve `GeminiChatClient` |
| 5 | Correr los casos de modelo de `evals/` contra el modelo real con el runner (`EVAL_LLM=configured`, ver `evals/README.md`), en una base aislada; todos los críticos en verde y calificación humana de los `needs_human` | reporte `storage/app/evals/report-*.json` |
| 5b | **Copiloto primero:** `CONVERSATIONS_COPILOT_ENABLED=true` en la plataforma y, en el panel de cada cliente, Configuración → Inteligencia artificial → "Sugerencias para asesores" (EVP-L01; apagado por defecto). La IA autónoma sigue apagada. El asesor pide "Sugerir respuesta", revisa y envía; nada sale solo. Medir 2 semanas con `everprop:conversations:kpis` (bloque `copilot`: borradores, bloqueados, enviados tal cual, editados) | Pasar al paso 6 solo si la mayoría de los borradores se envían tal cual y ninguno bloqueado tenía datos inventados; si no, ajustar prompt/fuentes y repetir |
| 6 | `CONVERSATIONS_AI_ENABLED=true` en la plataforma y, por cliente, Configuración → Inteligencia artificial → "Asistente que responde solo" (EVP-L01; apagado por defecto), en horario con asesores disponibles; monitorear `chatbot_runs` (FAILED/HANDOFF) y `usage_ledger` las primeras 48 h | derivaciones < umbral acordado; gasto dentro del tope |

**Rollback de la IA de un cliente (EVP-L01, sin redeploy):** un administrador del cliente apaga "Asistente que responde solo" en Configuración → Inteligencia artificial (o `PUT /api/v1/admin/conversations-ai` con `{"ai_enabled": false}`). Aplica sin reiniciar servicios y queda en `audit_logs` (`CONVERSATIONS_AI_SETTINGS_UPDATED`). En el momento, las conversaciones abiertas con IA y actividad en las últimas 72 h pasan a "Espera asesor", y lo que el modelo estuviera haciendo se descarta (respuesta, aviso, herramientas y envíos en cola). Las más viejas pasan a un asesor con el próximo mensaje del cliente. Los demás clientes no cambian. Probado en MySQL 8.4 aislado; falta medirlo en staging. **Por canal (EVP-242):** el panel fija el modo de cada canal (chat web, Instagram, Messenger, WhatsApp) con `PUT /api/v1/admin/conversations-ai` `{"channel": "INSTAGRAM_DM", "mode": "DISABLED"}`; el barrido descripto aplica solo a las conversaciones de ese canal. Sin `channel` (`{"ai_enabled": false}` o `{"mode": "DISABLED"}`), el cambio vale para **todos** los canales, incluidos los que tenían modo propio: sigue siendo el rollback de una sola llamada.

**Rollback de la IA de toda la plataforma (no probado en Railway todavía):** poner `CONVERSATIONS_AI_ENABLED=false` en API, worker **y scheduler**. La configuración se cachea al arrancar (`config:cache` en el entrypoint), así que el cambio aplica recién cuando Railway redeploya/reinicia **cada** servicio; un worker que no se reinicia sigue con el valor viejo. Una vez aplicado:
- los turnos que quedaron en cola no llaman al modelo y derivan a un asesor;
- un mensaje nuevo en una conversación que tenía la IA pasa a "Espera asesor";
- el reconciliador (cada minuto, servicio scheduler) pasa a "Espera asesor" las conversaciones abiertas con IA que tienen un mensaje del visitante sin responder de las últimas 72 h (`CONVERSATIONS_AI_OFF_SWEEP_HOURS`). No envía aviso al visitante: el asesor lo ve en "Esperan asesor".
No borra datos. Medir en staging cuánto tarda de punta a punta antes de prometer un tiempo de rollback.

## Fase 3 — WhatsApp

Bloqueado por X01 (verificación de negocio, App Review con videos, permisos avanzados) y por la autorización X04. `ChannelPolicy` ya está (W2), probada solo con simuladores. Hasta entonces `META_SEND_ENABLED=false` y `META_ONBOARDING_ENABLED=false`. La checklist de staging, los guiones, los requisitos de X04 y el procedimiento de apagado están en [meta-app-review.md](meta-app-review.md).
