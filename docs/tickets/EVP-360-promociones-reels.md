# EVP-360 — Módulo web: sección Promociones (reels del emergente de la landing)

Rama `ticket/EVP-360-promociones-reels` · commit `93127db6`, con `develop` integrado (PR #327, `nette/utils` 4.1.7) · fecha 2026-12-29 · autor: Claude con Mauro Centurión

## 1. Qué pedía el ticket
Que Bellomo pueda cargar desde el panel los videos del emergente de la web:
- sección "Promociones" dentro del Módulo web;
- videos guardados en Cloudflare R2, máximo 3;
- cada uno asociado a un proyecto, con un botón que lleva directo a su ficha;
- formato reel de Instagram (1080 × 1920), tolerante a otras medidas.

La parte de la landing (el emergente) va en el repositorio `bellomo-landing`.

## 2. Qué se implementó
- **Esquema**, `everprop-api/database/schema/forward/2026-12-29.001_landing_promotions.sql`: tabla `landing_promotions` (`tenant_id`, `asset_id`, `position` 1 a 3, `is_active`, `updated_at`). Cada promoción apunta a un video aprobado de `project_landing_assets`, que ya tiene el proyecto y la URL pública. El máximo de 3 también lo impone la base (`CHECK` y clave única por tenant y posición). Se puede volver a correr.
- **Contrato y chequeos**: `config/database-contract.php` pasa a 73 tablas, 67 con tenant y 165 FK. `ProductionCheck.php` suma `Schema: landing promotions`.
- **API**, `LandingPromotionController.php`:

| Método y ruta (`/api/v1`) | Permiso | Respuesta 200 |
|---|---|---|
| `GET /admin/web/promotions` | ver proyectos | `{ data: [{ project_public_id, project_name, project_visible, video_url, is_active }] }` |
| `PUT /admin/web/promotions` | `publish` en todos los proyectos involucrados | la lista guardada |
| `GET /public/landing/promotions` | público | `{ schema_version: "1.0", data: [{ project_slug, video_url }] }` |

- El `PUT` reemplaza la lista entera; el orden del arreglo es el orden en la web.
- La lectura pública devuelve solo promociones activas de proyectos visibles.
- `ProjectLanding::deleteAsset` rechaza borrar un video que está en Promociones.
- **Panel**: `/admin/web/promociones` (`WebPromotions.tsx`, `landing-promotions.ts`), con acceso desde el menú Web y desde el Módulo web. `uploadLandingAsset` acepta una regla de archivo: imágenes y PDF siguen en 15 MB; los videos son MP4 de hasta 100 MB.

## 3. Por qué esta solución
- **Qué se reutilizó:** la subida firmada a R2 y su confirmación, que ya aceptaban MP4; `ProjectPolicy::publish`; `InventoryAccess::scopeProjects`; la resolución de tenant del snapshot público.
- **Lista completa en vez de alta, baja y orden por separado:** son 3 filas como máximo y así orden, pausa y baja son una sola operación.
- **Permiso sobre todos los proyectos involucrados:** guardar la lista también quita o reordena las promociones de otros. Un usuario limitado a un proyecto no puede borrar las que no ve.
- **Limitación:** si dos personas guardan a la vez, queda la última lista.

## 4. Cómo se verificó
Stack Docker aislado `everprop-evp360`, con baseline y todos los forwards importados con `scripts/import-schema.ps1`.
- `php artisan everprop:schema:verify`: todo PASS (73, 67 y 165), en desarrollo y testing. El forward se volvió a aplicar y terminó con código 0.
- Suite completa de la API (`php artisan test`): **1576 passed, 2 skipped (13146 assertions)**, con `develop` integrado.
- Tests nuevos, `tests/Feature/Inventory/LandingPromotionTest.php` (5): orden, pausa y proyectos ocultos o eliminados; máximo de 3 y videos inválidos; aislamiento entre tenants; permisos sobre todos los proyectos involucrados; bloqueo al borrar un video en uso.
- Pint sin problemas y PHPStan (nivel 6) `[OK] No errors`, ambos sobre todo el proyecto. `composer audit --locked` sin avisos.
- Panel: 352 de 353 tests. `statistics-excel-export` no corre porque falta `exceljs` en el `node_modules` local; por lo mismo `tsc` solo marca `statistics-excel-export.ts`. ESLint sin errores.
- Navegador, con una API simulada: alta, límite de 3, orden, pausa, baja y rechazo de otro formato, en escritorio y celular.
- El aislamiento entre tenants se revisó a mano y con tests; no se usó el agente `tenant-isolation-reviewer`.
- **No probado:** la subida real a Cloudflare R2.

## 5. Pendientes y riesgos
- **Orden de despliegue:** forward `2026-12-29.001`, después la API y el panel, y al final la landing. Con una API anterior la landing no muestra el emergente.
- **CORS de R2:** la subida es un `PUT` directo del navegador al bucket. Es la misma configuración que usan hoy las imágenes; falta probarla con un video real en staging.
- **Memoria al confirmar:** `confirmAsset` lee el archivo completo en memoria (hasta 100 MB, con `memory_limit=256M`). Es el comportamiento que ya existía.
- **Solo MP4:** un `.mov` directo del iPhone se rechaza con un mensaje; el reel descargado de Instagram ya es MP4.
- Quitar una promoción no borra el archivo de R2: queda en los archivos del proyecto.
- `scripts/copy-staging-catalog.ps1` no copia promociones. Si la base local tiene alguna, la copia se cancela sin cambiar nada, igual que con las demás FK.

## 6. Placas (imágenes) en la misma sección
Rama `ticket/EVP-360-placas`, desde `develop` (`3e636b9d`).

- **Pedido:** que Promociones acepte también placas verticales (1080 × 1920 recomendado, se ajustan a otra medida), en el mismo emergente y con el mismo botón al proyecto.
- **Sin cambio de esquema:** la promoción ya apunta a un archivo aprobado de `project_landing_assets`, que guarda su `mime_type`. El máximo sigue siendo 3, sumando videos y placas.
- **API:** `PUT /admin/web/promotions` acepta un MP4 o una imagen del proyecto; un PDF se rechaza. En las rutas de administración `video_url` pasa a `media_url`, y la respuesta suma `media_type` (`video` o `image`). El panel es el único consumidor.
- **Lectura pública:** los videos siguen como `{ project_slug, video_url }`; las placas salen como `{ project_slug, image_url }`.
- **Panel:** el mismo formulario acepta MP4 de hasta 100 MB o JPEG, PNG o WebP de hasta 15 MB.
- **Orden de despliegue:** la API y el panel se publican juntos. La landing publicada antes de este cambio rechaza la lista entera si trae una placa, así que hay que actualizarla **antes** de cargar la primera.
- **Verificación:** suite de la API: 692 unitarias y 885 Feature aprobadas, 2 omitidas y ninguna falla; PHPStan y Pint sin errores. Panel: 353 de 354 tests (el mismo `exceljs` faltante). Navegador, con API simulada: alta de placa vertical y cuadrada, rechazo de otro formato, orden y límite de 3 mezclando video, en escritorio y celular.
- **No probado:** la subida real de una imagen desde esta pantalla a R2.
