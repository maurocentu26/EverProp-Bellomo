# EVP-359 — Nombre del contacto desde Meta en conversaciones de Instagram y Messenger

Rama `ticket/EVP-359-nombre-contacto-meta`, desde `develop` `0253b006` · commits: pendiente (sin commitear hasta autorización) · fecha 2026-12-29 · autor: Claude Code con Mauro Centurión

## 1. Qué pedía el ticket

En las pruebas en producción del 2026-12-28 (EVP-190), los mensajes de Instagram y Messenger entraban a la bandeja como «Contacto sin nombre». El webhook de Meta trae solo el ID de la persona (PSID / IGSID), nunca el nombre, y ningún código pedía el perfil. La App Review no lo cambia.

Criterios de aceptación:
- Un contacto nuevo de Instagram o Messenger, o uno que siga sin nombre, toma el nombre del perfil de Meta.
- La consulta va fuera del camino crítico: el receipt y el ACK no esperan a Meta, y un error deja el contacto como estaba.
- Nunca se pisa un nombre real (CRM, asesor, Bellomito).
- Una sola consulta por contacto.
- El origen del nombre queda marcado.
- Sin datos personales en los logs, tenant resuelto en servidor, negativos cross-tenant y revisión `tenant-isolation-reviewer`.

Fuera de alcance: foto de perfil, otros campos (seguidores, verificación) y el camino de Instagram con Facebook Login, que hoy no usa ningún canal.

## 2. Qué se implementó

### `FetchMetaContactProfile` (nuevo job)

[FetchMetaContactProfile.php](../../everprop-api/app/Domain/Conversations/Jobs/FetchMetaContactProfile.php)

- **`dispatchIfNeeded()`**: chequeo barato desde el worker del webhook. Encola solo si el contacto sigue sin nombre (vacío o placeholder, según `ContactDetails::isPlaceholderName`) y nunca fue consultado.
- **`handle()`**:
  1. Valida que el canal siga siendo del tenant, esté activo y sea de META, con un join por `(id, tenant_id)`. Un canal que se movió o se desconectó no se consulta ni se marca.
  2. **Reclama** el contacto: bajo `lockForUpdate`, escribe `profile_json.meta_profile.checked_at` y hace commit antes de llamar a Meta. Así dos entregas concurrentes no consultan dos veces. Se reclama aunque no haya token válido, para no encolar un job vacío por mensaje.
  3. Pide el perfil con el token del canal (`IntegrationTokens::forSending`):
     - **Messenger:** `GET graph.facebook.com/{versión}/{PSID}?fields=name,first_name,last_name`, con el token de la página.
     - **Instagram (Instagram Login):** `GET graph.instagram.com/{versión}/{IGSID}?fields=name,username`.
  4. Si Meta responde con error, solo deja un log `meta.contact_profile.unavailable` con tenant, tipo de canal, status HTTP y código de error de Meta. Nada de token, ID ni perfil. Sin reintentos (`tries = 1`).
  5. **`store()`** vuelve a leer el contacto bajo lock y escribe solo si el nombre sigue siendo placeholder. Si alguien puso un nombre mientras Meta respondía, gana ese. Escribe:
     - en `contacts`: `display_name`, `profile_json.meta_profile.name` (el origen) y `updated_at`;
     - en `contact_identities`: `display_name` y `username`, solo si estaban vacíos.
     - No toca `first_name`/`last_name`: quedan para lo que diga el visitante o un asesor, así un nombre declarado nunca se mezcla con el de Meta.
- **`clean()`** limpia el texto del perfil, que es del usuario:
  - quita caracteres de control y de formato invisibles (`\p{Cc}`, `\p{Cf}`: overrides bidi, espacios de ancho cero);
  - deja una sola línea y corta a 120 caracteres;
  - descarta un nombre con una tira de dígitos tipo teléfono, igual que EVP-352 con los nombres declarados.
  - El `username` de Instagram tiene que cumplir `^[A-Za-z0-9._]{1,30}$`. Si no hay nombre, se muestra `@usuario`.

### Despacho desde el webhook

[MetaWebhookProcessor.php](../../everprop-api/app/Domain/Conversations/Services/MetaWebhookProcessor.php), en `acceptSocialInbound()`:
- Después de guardar el mensaje (no en reentregas), llama a `dispatchIfNeeded` dentro de `rescue()`. Un fallo no hace fallar ni repetir el receipt.
- Cubre mensajes y postbacks (ice breakers, menú), que son los eventos con los que Meta da el consentimiento para leer el perfil.
- No cubre los ecos de la página.

### Nombre declarado contra nombre de Meta

[ContactDetails.php](../../everprop-api/app/Domain/AgentRuntime/Tools/ContactDetails.php), en `fill()`:
- El nombre que declara el visitante, y que valida `nameBacked`, ahora reemplaza también un `display_name` igual a `meta_profile.name`. Un alias o un `@usuario` cede ante el nombre real.
- Un nombre de asesor, del CRM o una declaración anterior no cambia, porque ya no coincide con el de Meta.

Sin cambios de esquema (`display_name` 200, `username` 191, `profile_json` ya existen) ni variables nuevas.

## 3. Por qué esta solución

- **Reutiliza:**
  - el token y la validación de canal del envío (`IntegrationTokens::forSending`, el join canal–integración de `socialChannelFor`);
  - los placeholders de `ContactDetails`;
  - la cola `webhooks` y el patrón de job de `ProcessMetaWebhookReceipt`.
- **Job aparte y no dentro del procesamiento del receipt:** una llamada lenta o fallida a Meta no tiene que demorar ni reintentar el mensaje (D10, invariante 7).
- **Marca en `profile_json` y no en una columna nueva:** evita un forward SQL. `profile_json` ya guarda datos de origen (`declared_phone`, `unverified_fields`, `extended`).
- **El origen se guarda como el valor (`meta_profile.name`) y no como un flag:** si un asesor cambia el nombre, deja de coincidir y queda protegido sin tocar `AdminLeadController`.
- **Límites conocidos:**
  - Instagram con Facebook Login no tiene consulta de perfil (comentario `ponytail:`). Ningún canal lo usa hoy.
  - Un error de red después del reclamo deja el contacto marcado y sin nombre, sin reintento. Decisión deliberada, para no cargar a Meta.
  - Los contactos creados antes del despliegue se consultan una vez, la próxima vez que escriban.

## 4. Cómo se verificó

Stack Docker aislado `everprop-evp359` (PHP `everprop-evp355-php:local`, MySQL 8.4), con baseline y forwards importados y verificados (`everprop:schema:verify --env=testing` en PASS).

- **Tests nuevos:** `php artisan test --filter=MetaContactProfileTest`, 6 tests y 43 aserciones, todos pasan. Cubren:
  - nombre de Messenger y `@usuario` de Instagram, con limpieza de caracteres invisibles y bidi;
  - una sola consulta por contacto, el endpoint, los campos y el token en el header;
  - error 2018218 de Meta, perfil vacío y nombre con teléfono: queda el placeholder, el mensaje se procesa, el receipt queda PROCESSED y no se vuelve a consultar;
  - un nombre del CRM no se consulta ni se pisa, y tampoco uno puesto mientras Meta responde;
  - cross-tenant: el mismo PSID en dos tenants, cada uno con su token y su propio contacto;
  - canal de otro tenant o desconectado, y contacto MERGED: ni consulta ni escritura;
  - un nombre declarado reemplaza al de Meta y no al de un asesor.
- **Suite completa** (antes de los ajustes de revisión): 1569 tests pasan, 2 skipped, 862 s.
- **Después de los ajustes:** `php artisan test tests/Feature/Conversations tests/Feature/AgentRuntime tests/Feature/Integrations`, 542 tests pasan y 1 skipped (546 s).
- **Pint** sin observaciones en los 4 archivos y **PHPStan** sin errores.
- **Revisiones**, hechas por agentes que siguen las definiciones del repo:
  - `tenant-isolation-reviewer`: sin bloqueos. Se aplicaron sus should-fix: tests cross-tenant más fuertes (dos tokens, canal movido o desconectado, contacto MERGED) y no dejar `first_name`/`last_name` de Meta mezclados con un nombre declarado. También dos nits: reclamar sin token y `updated_at`.
  - `llm-security-reviewer`: sin bloqueos. El nombre del perfil no llega al prompt, al copiloto, a los argumentos de tools ni a las notas del lead; `fill()` sigue exigiendo que el visitante haya escrito el nombre. Se aplicaron su should-fix (quitar todo `\p{Cf}`) y su nit de nombres con teléfono.
- **No verificado:** la respuesta real de Meta en producción. Ver pendientes.

## 5. Pendientes y riesgos

- **Messenger necesita la función *Business Asset User Profile Access* con acceso avanzado.** Según la documentación de Meta, `name`, `first_name` y `last_name` dependen de esa función. Sin ella, Meta devuelve un objeto vacío y el contacto sigue «sin nombre», sin errores. Hay que **sumarla al pedido de la App Review (EVP-246) antes de enviarlo**, con su caso de uso: mostrar al asesor el nombre de quien escribe.
- **Instagram** usa `instagram_business_basic` + `instagram_business_manage_messages`, que ya están en el pedido. Con acceso estándar debería funcionar para cuentas que el equipo administra; para cuentas de clientes, con acceso avanzado.
- **Prueba real en producción**, con autorización: después del despliegue, un DM y un mensaje de Messenger de cuentas reales para confirmar qué devuelve Meta con el acceso actual.
- **Nits documentados, sin cambio:**
  - si un asesor escribe exactamente el mismo nombre que vino de Meta, un nombre declarado después igual lo reemplaza;
  - si `claim()`/`store()` fallaran con una `QueryException`, el reporte de la excepción incluiría los bindings (PSID, nombre).
- **Revisar al desplegar:**
  - el worker de producción tiene que procesar la cola `webhooks` (ya lo hace para los receipts);
  - sin forwards SQL ni variables nuevas.
