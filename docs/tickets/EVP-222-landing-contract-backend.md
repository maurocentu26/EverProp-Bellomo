# EVP-222 — Contrato landing v1.1, prioridad 1

Rama `ticket/EVP-222-landing-contract` · actualizado 2026-12-09 · Álvaro Ruggeri / Codex / Antigravity

## 1. Qué pedía el ticket

Publicar los ocho datos nuevos por proyecto en el snapshot y editarlos por el endpoint administrativo, sin quitar campos v1.0. Validar el estado al publicar, las medidas y servicios de loteos, Maps y coordenadas. No incluye el editor del panel ni los campos de prioridad 2.

## 2. Qué se implementó

- `everprop-api/app/Domain/Inventory/Services/ProjectLanding.php`: valores por defecto, validación, normalización de tipos y helper único `resolveStatusLabel()` para composición del estado público y normalización de `Pre-venta` → `En obra` (incluyendo `configuration()`). Validación UTF-8 con `mb_strlen(..., 'UTF-8')` para el límite de 100 caracteres del estado compuesto y soporte en `maps_url` para `maps.app.goo.gl`, `maps.google.com`, `goo.gl/maps`, `(www.)google.com/maps` y `(www.)google.com.ar/maps`. El JSON existente de `project_landing` conserva los campos de v1.0. No hay cambio de esquema SQL.
- `everprop-api/app/Domain/Inventory/Http/Controllers/ProjectLandingController.php`: snapshot `1.1` con todos los campos nuevos y uso de `ProjectLanding::resolveStatusLabel()` en `index()` y `snapshot()`. Mensaje de límite actualizado a contrato `1.1`.
- `everprop-api/openapi.yaml`: contrato del snapshot y del endpoint administrativo, aclarando la opcionalidad de los campos v1.1 en borradores (`is_visible: false`) y los hosts permitidos en `maps_url`.
- `everprop-api/tests/Feature/Inventory/ProjectLandingTest.php` y `ProjectIntakeTest.php`: persistencia, vaciado, validaciones 422, retrocompatibilidad (incluyendo `GET /admin/projects/{id}/landing`), URLs reales de Google Maps de escritorio/AR, borradores de loteo, límite UTF-8 de 100 caracteres, rangos de coordenadas y publicación desde intake.

## 3. Por qué esta solución

Se amplía `content` de `project_landing` y el validador existente. Esto evita una migración para datos que ya pertenecen a la presentación web. El snapshot sigue limitado a 1000 proyectos, aislado por tenant y con `Cache-Control: no-store`.

## 4. Cómo se verificó

- Rama creada desde `origin/develop` `34fadac`.
- Base `bellomo_crm_test` aislada en MySQL 8.4: hash del baseline verificado; baseline y 33 forwards aplicados; `everprop:schema:verify --env=testing` PASS.
- Revisión y corrección (2026-12-09) en contenedor `everprop-api-php` (Docker local existente):
  - `ProjectLandingTest` y `ProjectIntakeTest`: **30 PASS, 298 aserciones**.
  - Suite `tests/Feature/Inventory`: **73 PASS, 658 aserciones**.
  - Pint (`--test`) en los cuatro archivos PHP: **PASS**; PHPStan en `ProjectLanding` y `ProjectLandingController`: **PASS (No errors)**; `openapi.yaml` parsea como JSON válido y `git diff --check` pasa.
  - En GitHub Actions (PR #198 tras merge de `origin/develop` con EVP-231 y EVP-238), `API quality / verify`, `Ticket branch / name` y `Vercel` pasaron en verde.
  - Nota: en esta sesión no se verificó ni modificó Jira por conector MCP; se trabajó sobre la rama y el PR #198 existentes de `EVP-222`.

## 5. Pendientes y riesgos

- **Dependencia de despliegue — Landing (`EVP-225`):** la landing en `diseno-aprobado` (commit `df2288e`) tiene `src/lib/landing-contract.ts` con `schema_version: z.literal("1.0")` y rechaza el snapshot `1.1`. `EVP-225` debe desplegarse antes aceptando `"1.0"` y `"1.1"`.
- **Dependencia de despliegue — Panel admin (`EVP-223`):** el editor actual (`ProjectWebEditor.tsx`) aún no expone inputs para `commercial_status`, `lot_size` ni `services`; publicar o editar proyectos publicados existentes fallaría con 422 si se despliega `EVP-222` sin `EVP-223`.
- Falta la prueba conjunta de §8 con panel, API y landing sobre la misma base con catálogo Bellomo (capturas por campo y reversión).
- Antes de pasar a staging o producción, verificar dominios definitivos, CORS/R2, `tenant_domains`, Sanctum/cookies y variables del entorno destino. No se tocaron producción, staging ni datos reales.
