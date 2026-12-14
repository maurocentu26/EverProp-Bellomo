# EVP-245 — Messenger: conectar una Página de Facebook desde Configuración (Facebook Login for Business)

Rama `ticket/EVP-245-conectar-pagina-messenger` (desde `develop` en `e7a6cb4`) · commit del ticket en esta rama (ver el PR a `develop`) · fecha 2026-12-14 · Claude (agente) para Mauro Centurión

## 1. Qué pedía el ticket

La bandeja ya recibe y responde por Messenger (`MetaWebhookProcessor` con `object = page`, `MetaMessengerTransport`, ventana de 24 h en `ChannelPolicy`), pero no había forma de dar de alta una Página: la fanpage de prueba de EVP-37 se cargó a mano. Sin este flujo no se puede conectar la Página "Bellomo Inmobiliaria" ni grabar el video de `pages_messaging` para el App Review.

Criterios de aceptación:

- Tarjeta "Facebook Messenger" en Configuración, visible solo con `manageIntegrations`, con el patrón de Instagram y WhatsApp.
- Facebook Login for Business con `pages_show_list`, `pages_messaging`, `pages_manage_metadata` y `business_management`; el code se canjea en el servidor.
- Elegir la Página (nombre e ID visibles antes de confirmar), guardar su token cifrado, suscribir la app (`subscribed_apps`, campo `messages`) y crear el `channel_account` `FACEBOOK_MESSENGER`.
- 409 si la Página ya está conectada a otro tenant; la desconexión desuscribe y borra el token (como W9a).
- Apagado por flag mientras no haya X04.
- Tests con Meta simulado: alta, Página ajena, Página de otro tenant, code inválido, desconexión, no admin → 403. Un DM simulado entra al tenant correcto una sola vez.
- Ningún token en logs, respuestas ni informe.

Fuera de alcance: conectar la Página real de Bellomo (va con X04, en EVP-190 o un ticket de prueba como EVP-244), IA (EVP-242) y comentarios (EVP-156).

## 2. Qué se implementó

### API (`everprop-api/`)

- [`MessengerOnboarding.php`](../../everprop-api/app/Domain/Integrations/Services/MessengerOnboarding.php) (nuevo):
  - `enabled()` (`:34`): flag `META_MESSENGER_ONBOARDING_ENABLED`, `META_APP_ID` y `META_APP_SECRET` presentes, `META_MESSENGER_LOGIN_CONFIG_ID` numérico, caché Redis fuera de local/testing, y redirect URI del panel con ruta exacta `/integrations/messenger/callback`, cuyo host esté mapeado al mismo tenant en `tenancy.hosts` y sea HTTPS (o `http://localhost` en local/testing). Mismo criterio que `InstagramOnboarding::enabled()`.
  - `authorize()` (`:53`): genera un `state` aleatorio de 64 hex, guardado 10 minutos en caché bajo `fb:oauth:state:{tenant}:{usuario}:{sha256(state)}` junto con el hash de la sesión y el redirect. Devuelve la URL de `https://www.facebook.com/{versión}/dialog/oauth` con `client_id`, `config_id`, `redirect_uri`, `response_type=code` y `state`. Con Facebook Login for Business los permisos se definen en la configuración (`config_id`), no en `scope`.
  - `pages()` (`:73`): consume el state una sola vez bajo lock (mismo usuario, tenant, sesión y redirect). Después canjea el code en el servidor (`oauth/access_token` con `client_secret`), lo cambia por un token de usuario de larga duración (`fb_exchange_token`), comprueba en `me/permissions` que los cuatro permisos estén `granted` y lista `me/accounts`. Solo quedan las Páginas con tarea `MESSAGING`. Sus tokens se guardan en caché cifrados con `Crypt` 10 minutos, bajo el mismo state (`fb:oauth:pages:…`). Al navegador solo vuelven `id` y `name`.
  - `connect()` (`:123`): consume la entrada de Páginas y acepta solo un `page_id` que Meta listó en ese paso; si no, responde 422 `PAGE_NOT_ALLOWED`. Bajo un `GET_LOCK` por Página hace lo siguiente:
    - Comprueba la exclusividad global (`:136`): si la Página ya pertenece a otro tenant, responde 409 `PAGE_TAKEN`.
    - Suscribe la app con `POST /{page}/subscribed_apps` (`subscribed_fields=messages`) usando el token de Página.
    - En una transacción, revalida que el actor y el tenant sigan activos y con `manageIntegrations`, y crea o actualiza `integration_connections` (`provider=META`, `settings_json = {messenger_login: true, page_id}`) y `channel_accounts` (`FACEBOOK_MESSENGER`, `provider_account_id` = ID de la Página, `metadata_json = {page_name}`).
    - Guarda el token de Página con `IntegrationTokens::store()` en `access_token_ciphertext` y audita `MESSENGER_CONNECTED`.
    - Si la Página ya existe en el mismo tenant sin la marca `messenger_login` (carga manual de EVP-37), responde 409 `CONNECTION_CONFLICT` y no la toma.
  - `disconnect()` (`:180`): resuelve la integración por `public_id` y `tenant_id`; si es de otro tenant, responde 404. Bajo el lock de la Página y en una transacción:
    - pasa la integración a `REVOKED` y borra el token (`IntegrationTokens::erased()`);
    - pasa el canal a `DISCONNECTED` y renombra `provider_account_id` a `disconnected:{id}` (el ID original queda en `metadata_json.disconnected_page_id`), así la Página queda libre para otra conexión;
    - audita `MESSENGER_DISCONNECTED`.

    Después pide a Meta, best-effort, `DELETE /{page}/subscribed_apps` con el token anterior.
  - `connections()` (`:217`): lista para la tarjeta `id` (UUID), `page_id`, `page_name` y `status`. Nunca incluye credenciales.
- [`MessengerConnectionController.php`](../../everprop-api/app/Domain/Integrations/Http/Controllers/MessengerConnectionController.php) (nuevo): exige `Capability::MANAGE_INTEGRATIONS` y sesión. Valida `state` (64 hex) y `page_id` (dígitos), y rechaza (`prohibited`) `tenant_id`, `user_id`, `redirect_uri` y `access_token`. Responde con `Cache-Control: no-store` y traduce los fallos de Meta a códigos propios sin repetir el detalle del proveedor.
- [`routes/api.php`](../../everprop-api/routes/api.php): bloque aparte debajo de las rutas de WhatsApp, con `throttle:6,1`:
  - `GET  /api/v1/admin/integrations/messenger/config`
  - `POST /api/v1/admin/integrations/messenger/authorize`
  - `POST /api/v1/admin/integrations/messenger/pages`
  - `POST /api/v1/admin/integrations/messenger/connect`
  - `POST /api/v1/admin/integrations/messenger/{integration}/disconnect`
- [`WhatsAppOnboarding.php`](../../everprop-api/app/Domain/Integrations/Services/WhatsAppOnboarding.php): `disconnect()` solo acepta integraciones con canal `WHATSAPP` (si no, 404), y `connections()` ahora lista solo integraciones con canal `WHATSAPP` (o sin canal). Antes listaba cualquier integración META, así que la Página conectada iba a aparecer también en la tarjeta de WhatsApp, con un botón "Desconectar" que la habría revocado por la vía equivocada. Las integraciones de Instagram ya tenían el mismo problema y quedan corregidas por el mismo filtro.
- Configuración nueva (`config/services.php`, `.env.example`, `docker/production/environment.example`), todas sin valor y con el alta apagada:
  - `META_MESSENGER_ONBOARDING_ENABLED=false`
  - `META_MESSENGER_LOGIN_CONFIG_ID`: ID de la configuración de Facebook Login for Business de la app EverSys Conversations.
  - `META_MESSENGER_REDIRECT_URI` y `META_MESSENGER_REDIRECT_URIS_JSON`: override por slug de tenant, como en Instagram.
  - Reutiliza `META_APP_ID`, `META_APP_SECRET` y `META_GRAPH_VERSION`, porque el webhook `object=page` ya se valida con `META_APP_SECRET`.
- Sin cambios de esquema: usa las tablas y columnas existentes. No hay forward SQL.

### Panel (`everprop-public/`)

- [`MessengerConnect.tsx`](../../everprop-public/src/components/admin/MessengerConnect.tsx) (nuevo), dentro de [`settings/page.tsx`](../../everprop-public/src/app/admin/settings/page.tsx) debajo de Instagram:
  - Sin `manageIntegrations` (401/403 en `/config`) la tarjeta no se muestra.
  - Lista cada Página con nombre, ID y estado ("Conectado").
  - "Conectar Página de Facebook" y "Desconectar" piden confirmación con `SettingsConfirmation`.
- [`MessengerCallback.tsx`](../../everprop-public/src/components/admin/MessengerCallback.tsx) y [`/integrations/messenger/callback`](../../everprop-public/src/app/integrations/messenger/callback/page.tsx) (nuevos):
  - Quita `code` y `state` de la barra de direcciones antes de nada y llama a `/pages`.
  - Muestra las Páginas como opciones con nombre e ID. Si hay más de una, no preselecciona ninguna.
  - Recién con "Conectar esta Página" envía `{state, page_id}` a `/connect`.
- [`next.config.ts`](../../everprop-public/next.config.ts): el callback de Messenger lleva los mismos encabezados que el de Instagram (`Referrer-Policy: origin`, `X-Robots-Tag: noindex`).

### Flujo de punta a punta

1. El admin toca "Conectar Página de Facebook" y confirma.
2. `POST /authorize` devuelve la URL y el panel redirige al diálogo de Facebook Login for Business, donde el usuario elige Páginas y autoriza.
3. Facebook vuelve a `https://<panel>/integrations/messenger/callback?code&state`.
4. El panel limpia la URL y llama a `POST /pages`. El servidor canjea el code, valida permisos y devuelve las Páginas con nombre e ID.
5. El admin elige una y confirma. `POST /connect` deja la Página suscrita, con el token cifrado y el canal activo.
6. Desde ese momento, un DM a la Página llega como webhook `object=page` a `/api/v1/webhooks/meta`. `socialChannelFor('FACEBOOK_MESSENGER', page_id)` lo resuelve al único canal activo de ese tenant.

## 3. Por qué esta solución

- **Reutiliza** el patrón ya revisado de `InstagramOnboarding`: state atado a tenant, usuario y sesión con consumo único bajo lock; lock global por cuenta; revalidación del actor dentro de la transacción; auditoría. De `WhatsAppOnboarding` toma la desconexión W9a (REVOKED, `IntegrationTokens::erased()`, renombrado `disconnected:` y desuscripción best-effort). También reutiliza `IntegrationTokens` para el cifrado y `OnboardingFailed` y los mensajes de error. No hay dependencias nuevas.
- **Dos pasos (`/pages` y `/connect`)** para cumplir el riesgo del ticket: mostrar nombre e ID antes de confirmar. Los tokens de Página quedan en caché cifrados y atados al mismo state, usuario y sesión. El navegador nunca los ve y solo puede elegir una Página que Meta listó para ese usuario.
- **Token de usuario de larga duración** antes de pedir `me/accounts`: así el token de Página no vence. Por eso no hace falta un flujo de renovación como el de Instagram, y `token_expires_at` queda en `null`.
- **Permisos pedidos**, cada uno justificado:
  - `pages_show_list`: listar las Páginas que administra el usuario (`me/accounts`).
  - `pages_messaging`: recibir y responder mensajes de la Página (Send API y webhook `messages`).
  - `pages_manage_metadata`: suscribir y desuscribir la app a los webhooks de la Página (`subscribed_apps`).
  - `business_management`: la Página de Bellomo está compartida con el portfolio EverSys Solutions, y para Páginas de un portfolio comercial Meta exige este permiso para que aparezcan y se puedan administrar con el token del usuario.

  El servidor exige los cuatro en `me/permissions`; si falta uno, responde 422 `PERMISSIONS_REQUIRED` sin listar Páginas.
- **Flag propio** (`META_MESSENGER_ONBOARDING_ENABLED`, apagado por defecto) con el mismo criterio que `META_ONBOARDING_ENABLED` e Instagram: el alta real de Páginas queda bloqueada hasta X04 sin afectar WhatsApp ni Instagram.
- **Alternativas descartadas:**
  - Recibir el token de Página desde el navegador (SDK JS): expone el token y rompe "el secreto nunca llega al navegador".
  - Volver a pedir `me/accounts` en `/connect` con el token de usuario guardado: obliga a guardar un token más en caché y a hacer otra llamada, sin ganar seguridad.
  - Columna generada con índice único para la Página: requería forward SQL. La unicidad se sostiene con el lock global más la consulta global, como en Instagram (ver `ponytail:` en `MetaWebhookProcessor::socialChannelFor`).
- **Límites conocidos:**
  - Al reconectar una Página que el mismo tenant había desconectado se crea un canal nuevo (como en WhatsApp). Las conversaciones viejas siguen en el canal desconectado.
  - Una Página cargada a mano (EVP-37) no aparece en la tarjeta y su alta devuelve `CONNECTION_CONFLICT`. Primero hay que retirarla a mano.
  - `me/accounts` se pide con `limit=100`, sin paginar.

## 4. Cómo se verificó

Entorno: stack Docker aislado `everprop-evp245` (PHP 8.4, MySQL 8.4 con baseline más forwards importados con `scripts/import-schema.ps1`; contrato de testing verificado con `everprop:schema:verify --env=testing`), 2026-12-14. Meta simulado con `Http::fake` y `Http::preventStrayRequests()`: no se hizo ninguna llamada real a Meta.

- `php artisan test --filter=MessengerOnboardingTest`: **9 tests, 202 aserciones, en verde**:
  - Alta: un admin conecta la Página, el token queda cifrado (`forSending` lo devuelve y la columna no lo contiene en claro), la suscripción `messages` se hace con el token de Página, el canal queda `FACEBOOK_MESSENGER` ACTIVE y `/config` muestra `ACTIVE`.
  - La tarjeta de WhatsApp no lista esta integración.
  - Ninguna respuesta contiene el token de Página, el de usuario ni el secreto.
  - **DM simulado firmado** a la Página, entregado dos veces: hay exactamente un mensaje entrante y en el tenant correcto.
  - Página ajena (listada sin tarea MESSAGING o nunca listada): 422 `PAGE_NOT_ALLOWED`, sin suscripción ni canal. Un state sin el paso de Páginas responde `INVALID_STATE`.
  - Página de otro tenant: 409 `PAGE_TAKEN`, sin suscripción y sin crear canal. El otro tenant no ve la conexión y su intento de desconectarla da 404.
  - Code inválido: 502 `EXCHANGE_FAILED` sin repetir el error de Meta, y el state no se puede reutilizar. Cancelación: 422 `CANCELLED`. Permiso rechazado: 422 `PERMISSIONS_REQUIRED` sin pedir `me/accounts`. En los tres casos no se guarda nada.
  - El state queda atado al usuario y a la sesión del navegador.
  - Desconexión: `DELETE subscribed_apps` con el token de Página, integración REVOKED sin token, canal DISCONNECTED renombrado con el ID original en metadata, auditoría, y un DM posterior no entra a ningún tenant. Otro tenant puede conectar la Página después.
  - Agregados tras la revisión: una Página ACTIVE en otro tenant da 409 aunque el tenant tenga su propia fila. El state de un tenant no sirve en otro, aun con la misma cookie (422 sin llamar a Meta). El disconnect de WhatsApp con el UUID de una integración Messenger da 404 y no la toca.
  - `SALES_MANAGER`, `READ_ONLY` y `SALES_ADVISOR` reciben **403** en los cinco endpoints. Con el flag apagado, `/authorize` responde 503 y `/config` `enabled=false`. Con callback ajeno o sin `config_id`, 503.
- `vendor/bin/pint`: PASS (391 archivos). `vendor/bin/phpstan analyse`: **sin errores**.
- Suite completa del backend (`php artisan test`), antes de aplicar las correcciones de la revisión: **1342 passed, 2 skipped**. Después de las correcciones se volvieron a correr `MessengerOnboardingTest`, `WhatsAppOnboardingTest` e `InstagramOnboardingTest` (**50 passed**), más Pint y PHPStan (en verde). Después se repitió la suite completa con todas las correcciones aplicadas: **1344 passed, 2 skipped** (9227 aserciones), con Pint (PASS, 391 archivos) y PHPStan (sin errores).
- Panel:
  - `node --test tests/messenger-connect.test.mjs` (4 tests nuevos) junto con `instagram-connect` y `settings-redesign`: **16/16 en verde**. Cubren: la tarjeta no se muestra sin permiso; pide confirmación antes de autorizar y de desconectar; el callback limpia el code, muestra nombre e ID, no preselecciona con dos Páginas y envía solo la elegida; cancelación y fallo no informan conexión.
  - `npm run lint`: 0 errores (132 warnings previos de otros archivos).
  - `npm run build`: OK; la ruta `/integrations/messenger/callback` queda generada.
- Revisión `tenant-isolation-reviewer` (subagente independiente, solo lectura): **sin hallazgos BLOQUEANTE ni ALTO**. Encontró tres MEDIO, los tres corregidos:
  1. El disconnect de WhatsApp aceptaba el UUID de una integración Messenger o Instagram del mismo tenant. Ahora exige un canal `WHATSAPP` y si no lo hay responde 404.
  2. La unicidad global de la Página miraba una sola fila con `first()`. Ahora rechaza si existe cualquier fila en otro tenant (`:136`).
  3. Faltaba un test de state entre tenants. Ahora está.

**No verificado:**

- Flujo real contra Meta: diálogo de Facebook Login for Business, `config_id`, permisos de una Página compartida por un socio, y que `me/accounts` liste una Página de un portfolio con `business_management`. Requiere X04 y no se tocó el panel de developers.
- Prueba visual en navegador del panel desplegado. La tarjeta y el callback se verificaron con tests de render y build, no en un navegador con sesión.
- Envío real de respuestas por la Página: `META_SEND_ENABLED` apagado en tests.

## 5. Pendientes y riesgos

- **Antes de staging (accesos):**
  - En la app EverSys Conversations, crear una configuración de Facebook Login for Business (tipo token de usuario, con los cuatro permisos) y cargar su ID en `META_MESSENGER_LOGIN_CONFIG_ID`.
  - En **Facebook Login for Business → Configuración → URI de redireccionamiento de OAuth válidos**, registrar literalmente `https://<dominio del panel de staging>/integrations/messenger/callback`. Con el panel actual de staging sería `https://panel-staging-staging-62ec.up.railway.app/integrations/messenger/callback`; confirmar el dominio vigente antes de cargarlo.
  - Agregar el dominio del panel a **Dominios de la app** y a "Dominios permitidos para el SDK de JavaScript" si Meta lo pide.
  - Cargar `META_MESSENGER_REDIRECT_URI` con esa misma URI.
  - Verificar que el host esté en `TENANT_HOST_MAP_JSON` para el tenant correcto, que haya `CACHE_STORE=redis` y que `TRUSTED_HOSTS`, CORS, Sanctum y las cookies del panel coincidan.
  - Encender `META_MESSENGER_ONBOARDING_ENABLED` solo con X04.
  - Nada de esto se configuró.
- **Producción:** además, dominios definitivos, credenciales y permisos aprobados por Meta (App Review de `pages_messaging`, `pages_manage_metadata` y `business_management` si se conectan Páginas de clientes sin rol en la app), base de datos y storage. Una prueba local no valida producción.
- **Riesgo abierto del ticket:** falta validar con la documentación vigente de Meta y con la Página real que `me/accounts` devuelve una Página compartida con el portfolio cuando el usuario tiene rol en la app y la tarea MESSAGING asignada. Si no la devuelve, habría que listar las Páginas del portfolio vía `/{business_id}/owned_pages|client_pages`. Queda para la prueba con X04 (EVP-190 / EVP-244).
- Una Página cargada a mano (EVP-37) devuelve `CONNECTION_CONFLICT`: si existe en algún tenant real, hay que retirarla antes de usar la tarjeta.
