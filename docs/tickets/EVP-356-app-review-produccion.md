# EVP-356 — App Review de Meta en producción: tenant de revisión y callbacks de Instagram

Rama `ticket/EVP-356-app-review-produccion`, desde `develop` `3ad5e1ef` · fecha 2026-12-27 · autor: Claude Code con Mauro Centurión

## 1. Qué pedía el ticket
La App Review de Meta (EVP-246) se hace contra **producción**. Había dos bloqueos de código:

1. `everprop:reviewer:prepare` solo corría con `RAILWAY_ENVIRONMENT_NAME=staging`, que dejó de existir con el VPS.
2. Instagram Login pide dos URLs antes de la revisión: la de autorización cancelada y la de solicitud de eliminación de datos. No había endpoints para eso.

## 2. Qué se implementó

**A1. Tenant de revisión en producción**
- `app/Console/Commands/PrepareMetaReview.php`:
  - Corre donde el despliegue declara `staging` o `production`, con `RAILWAY_ENVIRONMENT_NAME` o `EVERPROP_DEPLOY_ENV` (la misma identidad que usa Gemini desde EVP-320).
  - El operador tiene que escribir el mismo nombre en `--deploy-env`. Sin eso, o con otro nombre, no consulta nada.
  - El slug pasa a `meta-review`. No se usó nunca en un entorno real.
  - Lo demás no cambia: plan por defecto, `--apply` para crear, contraseña solo por prompt oculto, IA apagada al crear, nunca reutiliza un tenant sin la marca `meta_review` ni toca un revisor modificado.

**A2. Callbacks de Instagram** (`app/Domain/Integrations/Http/Controllers/InstagramDataCallbackController.php`, rutas en `routes/api.php`)
- `POST /api/v1/webhooks/meta/instagram/deauthorize`:
  - Valida el `signed_request` (HMAC-SHA256 con `META_INSTAGRAM_APP_SECRET`).
  - Busca la cuenta en nuestras tablas.
  - Revoca la integración, borra el token y desconecta el canal. Lo hace igual que la desconexión de Messenger, así que la cuenta queda libre para reconectarse.
  - Avisa a los administradores del tenant.
- `POST /api/v1/webhooks/meta/instagram/data-deletion`:
  - Hace lo mismo que la desautorización.
  - Además borra el usuario de Instagram y los IDs de la cuenta del canal, y renombra la integración y el canal a «Instagram (datos eliminados)».
  - Responde lo que pide Meta: `{"url": ..., "confirmation_code": ...}`.
- `GET /api/v1/webhooks/meta/instagram/data-deletion/{código}`:
  - Página de estado en texto plano.
  - El código va firmado con `APP_KEY`; un código que no firmamos da 404.
  - La eliminación ocurre en el mismo pedido que emite el código, así que un código válido ya fue procesado.
  - El texto dice exactamente qué se hizo y qué se conserva, sin afirmar que no quedó nada.
- `InstagramOnboarding::forget()` hace el trabajo:
  - El tenant sale siempre del canal guardado, nunca del pedido.
  - Usa el mismo bloqueo global por cuenta que conectar y renovar, con hasta 5 s de espera, y una transacción por canal. Si el bloqueo sigue tomado, responde 503 para que Meta reintente.
  - Solo toca integraciones `META` de Instagram Login: nunca corta una integración compartida.
  - No deshace una conexión posterior: si el canal está activo y se conectó después del `issued_at` del pedido, lo saltea.
- Se rechazan los pedidos firmados hace más de 7 días o con fecha futura.
- Al conectar (OAuth y `everprop:instagram:connect-own`) se guarda también el ID de la cuenta para esta app (`app_scoped_id`). Meta puede mandar ese ID o el de la cuenta profesional, y se buscan los dos. `connect-own` además guarda cuándo se conectó.
- `IntegrationRevoked` acepta el canal: el aviso dice «Instagram se desconectó» y lleva a `#instagram`. Los demás usos siguen diciendo WhatsApp.

Sin cambios de esquema ni variables nuevas.

## 3. Por qué esta solución
- **Identidad del despliegue en vez de una variable nueva.** El VPS ya declara su identidad para Gemini. Pedir además el nombre escrito evita correrlo en el servidor equivocado sin agregar una variable que alguien tenga que acordarse de apagar.
- **Desconexión igual que Messenger.** Reusa `IntegrationTokens::erased()` y el aviso `IntegrationRevoked` que ya existen.
- **Mismo trato a todas las cuentas.** Una firma inválida responde 400 genérico. Una cuenta desconocida recibe la misma respuesta que una conocida, así no se puede averiguar qué cuentas tenemos.

**Qué no se borra (decisión a confirmar por el responsable):**
- Las conversaciones y los contactos que entraron por ese Instagram quedan en el tenant. Son el registro comercial del cliente (la inmobiliaria), no datos de la persona dueña de la cuenta que se desconecta.
- Tampoco se borran los registros de auditoría ni las copias de seguridad.
- Si el responsable decide otra política, hay que ajustar `forget()` y la respuesta al cuestionario de Meta.

**Límites:**
- Las conexiones de Instagram hechas antes de este cambio no tienen `app_scoped_id`. Si Meta manda ese ID, no las encuentra hasta que se reconecten. Si manda el ID de la cuenta profesional, sí las encuentra. **Reconectar las cuentas existentes antes de cargar las URLs en Meta.**
- Quedan identificadores que la eliminación no borra:
  - el ID de la cuenta en `webhook_receipts.raw_payload`, que igual se reemplaza a los 30 días;
  - `audit_logs` de `connect-own`;
  - las conversaciones.
- Si un pedido llega sin `issued_at`, cuenta como ahora y pierde la protección contra repeticiones, para no perder una desautorización real. Meta documenta el campo.
- El código de estado va firmado con `APP_KEY`: si se rota, los códigos ya entregados dan 404.

## 4. Cómo se verificó
Corrida del 2026-12-27 en el stack local aislado `everprop-evp308` (MySQL 8.4, base `bellomo_crm_test`):
- **Suite completa de la API**, después de las correcciones de la revisión: 1560 pasan y 2 omitidas voluntarias. Pint y PHPStan sin errores.
- **`InstagramDataCallbackTest`** (nuevo) cubre:
  - La desautorización por ID de la app desconecta solo esa cuenta. La de otro tenant sigue activa, con su token y sin auditoría.
  - Repetirla no cambia nada.
  - La eliminación después de una desautorización borra el usuario y los IDs, deja auditado el código de confirmación y devuelve una URL de estado que funciona. Un código adulterado da 404.
  - Una cuenta desconocida recibe la misma respuesta y no cambia ninguna fila.
  - Firmas y contenidos inválidos dan 400 genérico y no tocan nada: sin `signed_request`, sin punto, con partes de más, contenido cambiado, otro secreto, `algorithm` distinto, `user_id` no numérico o ausente, `issued_at` no numérico, demasiado largo o secreto vacío.
  - Cuenta que pasó de un tenant a otro: la desautorización solo toca el canal vivo, y la eliminación borra los dos, cada uno auditado en su tenant.
  - Un pedido atrasado o repetido no deshace una conexión posterior, y los de hace más de 7 días o con fecha futura dan 400.
  - Un canal sobre una integración que no es de Instagram Login no se corta.
  - Un `user_id` numérico en JSON se acepta.
  - Con el bloqueo tomado desde otra conexión de la base, responde 503 `TRY_AGAIN` y no cambia nada.
  - El aviso a administradores dice Instagram y no llega a otros tenants.
- **`PrepareMetaReviewTest`:** con la aplicación en modo producción, falla sin identidad declarada, con `local`, sin `--deploy-env` o con un nombre distinto. Con `production` o `staging` confirmados muestra el plan sin crear nada. Las otras 9 pruebas siguen igual, con el slug `meta-review`.
- **`InstagramOnboardingTest`:** al conectar queda guardado el `app_scoped_id`.
- **`InstagramProvisioningTest`:** `connect-own` guarda el `app_scoped_id`.
- **Revisión de aislamiento entre tenants** (agente `tenant-isolation-reviewer`, sobre el diff antes de commitear): sin hallazgos bloqueantes. Marcó 4 importantes y 4 menores:
  - bloqueo sin espera;
  - pedidos atrasados o repetidos;
  - texto de estado inexacto;
  - aviso con texto de WhatsApp;
  - `UPDATE` que dependía del orden de las columnas;
  - integración compartida;
  - clave de firma;
  - tests faltantes.

  Se corrigieron todos menos la clave de firma, que queda como límite documentado.
- **Sin probar:** no se probó contra Meta real ni en el VPS.

## 5. Pendientes y riesgos
- **Despliegue a producción** (`develop` → `main`) con autorización. Antes de correr el comando, confirmar que `/opt/everprop/api.env` tenga `EVERPROP_DEPLOY_ENV=production`.
- **En Meta, con autorización:** cargar en «Inicio de sesión con Instagram» las dos URLs:
  - `https://api.everprop.app/api/v1/webhooks/meta/instagram/deauthorize`
  - `https://api.everprop.app/api/v1/webhooks/meta/instagram/data-deletion`

  Probarlas desde el navegador del entorno desplegado. Un `curl` sin firma tiene que dar 400.
- **Siguen en EVP-246:**
  - el subdominio de revisión (DNS, nginx, `TENANT_HOST_MAP_JSON` → `meta-review`, `TRUSTED_HOSTS`, CORS/Sanctum y redirect URIs);
  - `CONVERSATIONS_AI_ENABLED`, solo después de confirmar que Bellomo tiene la IA desactivada en cada canal;
  - los webhooks y redirect URIs de Meta;
  - los videos y el envío.
- Confirmar la política de qué se borra (sección 3).
