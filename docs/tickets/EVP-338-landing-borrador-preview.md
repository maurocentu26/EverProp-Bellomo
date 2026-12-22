# EVP-338 — Módulo web: borrador, publicación con versiones y token de vista previa (API)

Rama `ticket/EVP-338-landing-borrador-preview` · sin commits (cambios locales, pendientes de revisión) · fecha 2026-12-22 · autor: Claude (agente A) con Mauro Centurión

## 1. Qué pedía el ticket
Etapas 1 y 2 del diseño técnico EVP-337: que el administrador del Módulo web pueda editar un proyecto sin publicarlo y ver ese borrador con el layout real de la landing.

Criterios:
- Guardar y descartar un borrador sin tocar lo publicado. El snapshot público (`GET /public/landing/projects`) nunca devuelve borradores.
- Publicar el borrador con el permiso `publish` existente, dejando una versión. Listar versiones y copiar una al borrador.
- El `PUT /projects/{p}/landing` actual sigue funcionando: publica directo, registra versión y limpia el borrador.
- Token temporal de vista previa: de solo lectura, 10 minutos, atado al tenant del contexto. Más un endpoint público que devuelve el catálogo con el borrador.
- Forward SQL registrado en `ProductionCheck.php` y `ProductionEnvironmentTest.php`, `openapi.yaml` y `.env.example` actualizados.

Fuera de alcance: la landing (EVP-339), el panel (EVP-340 y EVP-341) y la edición sobre la vista previa (etapa 4).

## 2. Qué se implementó
- **Esquema**, en `everprop-api/database/schema/forward/2026-12-22.001_project_landing_drafts.sql`:
  - `project_landing` suma `draft_content` (JSON con el payload validado del PUT, incluidos `slug`, `is_visible` y `sort_order`), `draft_updated_at`, `draft_updated_by` y `published_version`.
  - Tabla nueva `project_landing_versions`, con FK al tenant y FK compuesta a `projects`.
  - El script se puede volver a correr: tiene guarda en `information_schema` y `CREATE TABLE IF NOT EXISTS`. No crea borradores ni publica nada.
- `everprop-api/config/database-contract.php`: el contrato pasa a 72 tablas, 66 con tenant y 163 FK.
- `everprop-api/app/Console/Commands/ProductionCheck.php:149` agrega el check `Schema: project landing drafts`. Su test está en `everprop-api/tests/Feature/ProductionEnvironmentTest.php`.
- `everprop-api/app/Domain/Inventory/Http/Controllers/ProjectLandingController.php`:
  - `index` (l. 50): cada ítem de `GET /admin/web/projects` suma `has_draft` y `published_version`, que el panel EVP-341 usa para mostrar "Cambios sin publicar".
  - `show` (l. 81): `data` sigue siendo lo publicado. Agrega `draft` y `meta: { has_draft, draft_updated_at, published_version, first_published_at }`.
  - `update` (l. 93): es el PUT de siempre, ahora a través de `persistPublished`, que inserta la versión `published_version+1` y limpia el borrador.
  - `saveDraft` (l. 116): valida con `ProjectLanding::validate()`, las mismas reglas que una publicación, y guarda en `draft_content`.
  - `discardDraft` (l. 145) descarta el borrador.
  - `publish` (l. 154): pide `update` y `publish`. Bloquea la fila, vuelve a validar el borrador y publica. Si no hay borrador responde 422 con `errors.draft`.
  - `versions` (l. 177): las 50 más nuevas primero, con `published_by.name` sacado de `users.display_name`.
  - `restoreVersion` (l. 193): copia la versión al borrador sin publicar. Si la versión no existe, 404.
  - `previewToken` (l. 219) y `preview` (l. 249): ver el flujo más abajo.
  - `catalog` (l. 271): consulta compartida entre el snapshot y la vista previa.
- `everprop-api/app/Domain/Inventory/Services/ProjectLanding.php:479`: `deleteAsset` también rechaza archivos que usa el borrador.
- `everprop-api/routes/api.php:84-89` y `:208` registran las rutas. Las de escritura llevan `throttle:30,1` y la de vista previa `throttle:60,1`.
- `everprop-api/config/services.php` (`services.landing.preview_url`) y `everprop-api/.env.example` (`LANDING_PREVIEW_URL=`, vacío).
- `everprop-api/openapi.yaml`: rutas nuevas y el esquema `ProjectLandingDraftState`.

Endpoints:

| Método y ruta (`/api/v1`) | Permiso | Respuesta 200 |
|---|---|---|
| `GET /admin/projects/{p}/landing` | view | `{ data, assets, draft, meta }` |
| `PUT /admin/projects/{p}/landing/draft` | update (+publish si el proyecto no tiene fila) | `{ draft, meta }` |
| `DELETE /admin/projects/{p}/landing/draft` | update | `{ draft: null, meta }` |
| `POST /admin/projects/{p}/landing/publish` | update + publish | `{ data, draft: null, meta }` |
| `GET /admin/projects/{p}/landing/versions` | view | `{ data: [{ version_no, published_at, published_by: { name } }] }` |
| `POST /admin/projects/{p}/landing/versions/{n}/restore` | update | `{ draft, meta }` |
| `POST /admin/projects/{p}/landing/preview-token` | view | `{ data: { token, expires_at, expires_in_seconds: 600, preview_url } }` |
| `GET /public/landing/preview` (encabezado `X-Landing-Preview-Token`) | público | `{ schema_version: "1.1", data: [...] }` |
| `PUT /admin/projects/{p}/landing` | como hoy | `{ data }` |

Flujo de la vista previa:
1. El panel pide `preview-token`. El token es `Crypt::encryptString` de `{ purpose: "landing-preview", tenant_id, project_id, exp }`, el mismo patrón que el `upload_token`.
2. `preview_url` se arma como `LANDING_PREVIEW_URL/api/preview?token=…&slug=…`. Usa el slug del borrador o, si no hay, el publicado.
3. La landing llama a `GET /public/landing/preview` con el token en el encabezado. El tenant sale del middleware `tenant`, igual que en el snapshot.
4. La API valida largo (4096 como máximo), cifrado, `purpose`, `exp` y que `tenant_id === TenantContext::id()`. Si algo falla, responde 401 con `{"message":"Vista previa no autorizada."}`.
5. Si el token es válido, devuelve el catálogo publicado con el proyecto del token reemplazado por su borrador, o por lo guardado si no hay borrador. El proyecto aparece aunque esté oculto y se reordena por `sort_order` y `public_id`.
6. Todas las respuestas, también los 401, llevan `Cache-Control: private, no-store` y `X-Robots-Tag: noindex, nofollow`.
7. El token no sirve para escribir: las rutas de escritura siguen exigiendo `auth:sanctum`.

## 3. Por qué esta solución
- **Qué se reutilizó:** `ProjectLanding::validate()` y `configuration()`, sin reglas nuevas; `ProjectPolicy::update/view/publish`; el bloqueo `lockForUpdate` del PUT; el patrón `Crypt` del `upload_token`; la resolución de tenant del snapshot. El snapshot y la vista previa comparten una sola consulta (`catalog`).
- **Primer borrador de un proyecto sin fila:** crear la fila oculta lo retira de la API pública y de Bellomito (`Project::scopePubliclyVisible`). Por eso ese primer borrador pide `publish`, igual que el primer PUT de hoy (test `editor_without_publish_cannot_withdraw…`). Con la fila ya creada, alcanza con `update`.
- **Restaurar no valida:** se copia la versión tal cual. Publicar la vuelve a validar, así que si se borró un archivo desde entonces, el error aparece al publicar.
- **`updated_at` del snapshot** sigue siendo la fecha de lo publicado; el borrador usa `draft_updated_at`.
- **`ponytail:` en `config/services.php`:** `LANDING_PREVIEW_URL` es un valor por entorno. Si otros tenants tienen landing, pasa a `tenant_domains`.
- **Alternativa descartada:** token firmado con HMAC propio o guardado en tabla. `Crypt` ya existe, es opaco y no necesita almacenamiento.

## 4. Cómo se verificó
Stack Docker aislado `everprop-evp338` (puerto 18338, volúmenes propios), con baseline y todos los forwards importados con `scripts/import-schema.ps1`. No se tocaron los stacks de otros worktrees.
- `php artisan everprop:schema:verify`: todo PASS (72, 66 y 163).
- Se volvió a aplicar el forward sobre `bellomo_crm_test`: terminó con código 0 y las columnas quedaron correctas.
- `php artisan test tests/Feature/Inventory tests/Feature/ProductionEnvironmentTest.php tests/Feature/SchemaContractVerifierTest.php tests/Feature/Collections/CollectionSchemaTest.php tests/Unit/ForwardScriptsTest.php`: **96 passed (980 assertions)**.
- Después de sumar `has_draft`/`published_version` al índice, segunda corrida de `ProjectLandingTest`, `ProductionEnvironmentTest` y `Unit/ExampleTest` (contrato OpenAPI presente): **42 passed (468 assertions)**.
- Tests nuevos en `tests/Feature/Inventory/ProjectLandingTest.php`:
  - guardar y descartar el borrador, que nunca llega al snapshot;
  - validación de publicado sobre el borrador;
  - publicar con y sin `publish`, y la respuesta 422 sin borrador;
  - versiones y restore;
  - compatibilidad del PUT;
  - primer borrador sin fila;
  - archivo usado solo por el borrador;
  - token válido, vencido a los 11 minutos, de otro tenant, de otro propósito, mal formado, vacío, demasiado largo y ausente;
  - token enviado a otro tenant;
  - el token no autoriza escrituras;
  - la vista previa incluye el proyecto oculto con su borrador;
  - 503 si falta `LANDING_PREVIEW_URL`.
- Pint (`--test`) sobre los archivos tocados: sin problemas, después de corregir el espaciado en `ProductionEnvironmentTest.php`.
- PHPStan (nivel 6) sobre los archivos PHP tocados: `[OK] No errors`.
- No se corrió la suite completa, solo las de Inventory, esquema y producción. No hubo revisión de `tenant-isolation-reviewer` (ver la sección 5).

## 5. Pendientes y riesgos
- **Revisión obligatoria pendiente:** `tenant-isolation-reviewer` sobre el controlador, porque el cambio agrega consultas y un endpoint público.
- **Antes de desplegar:**
  - aplicar el forward `2026-12-22.001` en staging y producción, con autorización;
  - configurar `LANDING_PREVIEW_URL` por entorno;
  - mientras falte el forward, `everprop:production-check --connections` falla a propósito.
- Restaurar una versión con archivos borrados deja un borrador que no se puede publicar hasta corregirlo, y el error se ve al publicar.
- Dos borradores pueden reclamar el mismo slug. Al publicar, la regla `unique` y la restricción de la base lo rechazan con 422.
- El autosave del panel tiene que respetar `throttle:30,1`.
- El token viaja en la query de `preview_url` hacia la landing, como pide el contrato §3. Desde ahí la landing lo pasa por encabezado y cookie.
