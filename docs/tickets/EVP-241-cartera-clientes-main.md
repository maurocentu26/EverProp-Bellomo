# EVP-241 — Release parcial a main: Cartera de clientes (EVP-157 + EVP-232), sin avisos

Rama `release/evp-241-cartera-clientes` (desde `main` en `2eac857`) · commits `4b3163d`… · fecha 2026-12-11 · Claude Code (Opus 5.5) para Mauro Centurión

## 1. Qué pedía el ticket
Llevar a producción la Cartera de clientes que ya está en `develop`: la sección "Cartera", las acciones en la ficha del lead (agregar, renovar, transferir y quitar), el indicador en tarjetas y tablas, y la configuración de la regla por cliente. Es un port, sin funciones nuevas.

Criterios: política de `main` sin IA ni conversaciones; `PortfolioTest` y regresiones de CRM en MySQL 8.4; test `portfolio.test.mjs`, lint y build del frontend; proyectos de la ficha según las propiedades vinculadas; `production-check` falla sin el forward `2026-12-09.001`; recorrido en staging con cada rol.

Fuera de alcance: EVP-233 (avisos de cartera, depende de EVP-50), llevar `lead_interests` (EVP-178) a `main`, y mergear `main` en `develop`.

## 2. Qué se implementó
- Backend de EVP-157 (`c87a798`) aplicado sobre `main`:
  - [`LeadPortfolio.php`](../../everprop-api/app/Domain/CRM/Services/LeadPortfolio.php): reglas de alta, renovación, vencimiento por días hábiles, transferencia y baja, con historial en `audit_logs`.
  - [`AdminPortfolioController.php`](../../everprop-api/app/Domain/CRM/Http/Controllers/AdminPortfolioController.php) y rutas en [`routes/api.php`](../../everprop-api/routes/api.php): listado, ficha, alta, baja y configuración.
  - Hooks en [`AdminLeadController.php`](../../everprop-api/app/Domain/CRM/Http/Controllers/AdminLeadController.php) (badge en listado y ficha, filtro `in_portfolio`, baja al descartar, snapshot al ganar), [`AdminLeadFollowUpController.php`](../../everprop-api/app/Domain/CRM/Http/Controllers/AdminLeadFollowUpController.php) (renovación por seguimiento) y [`LeadAssignments.php`](../../everprop-api/app/Domain/CRM/Services/LeadAssignments.php) (transferencia al reasignar).
  - Forward [`2026-12-09.001_lead_portfolios.sql`](../../everprop-api/database/schema/forward/2026-12-09.001_lead_portfolios.sql), idéntico al de `develop`. Lo exige [`ProductionCheck.php`](../../everprop-api/app/Console/Commands/ProductionCheck.php) (`Schema: lead portfolios`), y [`ProductionEnvironmentTest.php`](../../everprop-api/tests/Feature/ProductionEnvironmentTest.php) cubre el OK y el FAIL.
  - [`database-contract.php`](../../everprop-api/config/database-contract.php): 56 tablas, 51 con tenant y 121 FKs (`main` tenía 55, 50 y 118; `lead_portfolios` suma 1, 1 y 3).
- Adaptación propia de esta release: en `LeadPortfolio::entry` los proyectos salen de `lead_properties` → `properties.project_id` → `projects` (sin proyectos borrados), en lugar de `lead_interests`. El contrato `projects: {id, name}[]` no cambia. Lo cubre el test nuevo `test_entry_projects_come_from_linked_properties_and_skip_deleted_projects` en [`PortfolioTest.php`](../../everprop-api/tests/Feature/CRM/PortfolioTest.php).
- Frontend de EVP-232 (`17af0cc`): página [`/admin/cartera`](../../everprop-public/src/app/admin/cartera/page.tsx), [`LeadPortfolioPanel`](../../everprop-public/src/components/admin/LeadPortfolioPanel.tsx), [`LeadPortfolioBadge`](../../everprop-public/src/components/admin/LeadPortfolioBadge.tsx), [`PortfolioSettings`](../../everprop-public/src/components/admin/PortfolioSettings.tsx), [`portfolio-api.ts`](../../everprop-public/src/lib/portfolio-api.ts) y el badge en tabla, kanban, tarjetas y Mi Día.
- [`SettingsConfirmation.tsx`](../../everprop-public/src/components/admin/SettingsConfirmation.tsx) portado tal cual de `develop` (EVP-78): `PortfolioSettings` lo usa y `main` no lo tenía. Es un diálogo genérico; sus estilos `.settings-dialog` ya existían en `main`.
- Se conservan los informes originales `EVP-157-cartera-clientes.md` y `EVP-232-cartera-frontend.md`.

Resolución de conflictos: se tomó lo de `main` y se agregó solo lo de cartera. De `develop` se descartó todo lo ajeno a la cartera: checks y tests de forwards que `main` no tiene (EVP-178, EVP-214, asistente), `LeadInterests`, `LeadMessagesLink`, conexiones de WhatsApp/Instagram, `AiSettings`, `BusinessHoursSettings`, íconos de conversaciones y estilos de EVP-220.

## 3. Por qué esta solución
- Se reutiliza el código ya revisado en `develop` (cherry-pick sin commit) en lugar de reescribirlo.
- Proyectos por `lead_properties`: es la relación que `main` ya usa para filtrar Estadísticas por proyecto (EVP-159). Traer `lead_interests` implicaba otro forward con backfill y la API de EVP-178.
- EVP-233 queda afuera porque sus avisos usan `FollowUpNotification` y el camino de push de EVP-50, que no están en `main`.
- Límite conocido: un lead sin propiedades vinculadas muestra la lista de proyectos vacía, aunque en `develop` tenga una ficha de interés por proyecto sin unidad.

## 4. Cómo se verificó
Entorno: worktree local, Windows, Node 24.21.0.

- Política de `main`: `check-pr-policy.mjs` de `develop` sobre el árbol en el índice (`git write-tree`), con `BASE=main` y `HEAD=release/evp-241-cartera-clientes`. Resultado: `OK: release/evp-241-cartera-clientes → main`.
- Frontend (`everprop-public`): `npm ci`; `npm run lint` dio 0 errores y 138 warnings, ya existentes. Los suites de CI pasan: `test:statistics` 5/5, `test:mi-dia` 33/33, `test:projects` 25/25, `test:leads` 14/14, `test:materials` 6/6, `test:password-recovery` 3/3, `login-password` 1/1, y además `test:portfolio` 11/11. `npm run build` OK; el primer intento falló por falta de `SettingsConfirmation`, que se portó.
- Revisión `tenant-isolation-reviewer` (2026-12-11), sobre el diff en el índice contra `2eac857`: sin hallazgos bloqueantes, altos ni medios.
  - Confirmó que los hooks, el controlador, las rutas y el forward son idénticos a `c87a798`.
  - Confirmó que la query nueva filtra tenant en cada join y que la respaldan FKs compuestas.
  - Confirmó que los roles de `main` quedan intactos y que no hay dependencias de `develop`.
  - Dejó tres observaciones bajas:
    1. La lista de proyectos no aplica `user_inventory_scopes`. La ficha del lead en `main` ya muestra esos nombres; queda en pendientes.
    2. No filtra `properties.deleted_at` ni `lp.status`. Coincide con lo que hacen la ficha y las estadísticas en `main`.
    3. Faltaba un test negativo entre tenants. Se agregó al test nuevo: un proyecto homónimo de otro tenant no aparece, y un vínculo `lead_properties` hacia una propiedad ajena falla con 23000.
- Backend, 2026-12-11, local con Docker (MySQL 8.4 y PHP 8.4 de la imagen `everprop-api-php:local`):
  - Base `bellomo_crm_test` reconstruida desde cero: baseline (hash SHA-256 verificado) más los 20 forwards de esta rama, incluido `2026-12-09.001`. No se tocó la base de desarrollo.
  - `php artisan everprop:schema:verify --env=testing` pasa, con 56 tablas, 51 con tenant y 121 FKs.
  - `vendor/bin/pint --test`: PASS, 214 archivos.
  - `vendor/bin/phpstan analyse`: sin errores.
  - `php artisan test`: 222 tests aprobados, 1632 assertions, 0 fallos. Incluye `PortfolioTest` con los dos tests nuevos, `ProductionEnvironmentTest` (OK y FAIL de `lead portfolios`), `CommercialStatisticsTest`, `LeadAssignmentHistoryTest` y los de aislamiento de Inventory.
  - Los tests corrieron en un contenedor descartable con el código de esta rama, con dependencias instaladas desde su `composer.lock`.
- No se probó en staging ni en navegador (criterio 6 del ticket).

## Forwards de base de datos para producción

Producción necesita **un solo forward nuevo**: `everprop-api/database/schema/forward/2026-12-09.001_lead_portfolios.sql`.

- Todo lo anterior de `main` (hasta `2026-11-14.001`) ya debería estar aplicado: el `ProductionCheck` de `main` lo exige al arrancar. El paso 2 lo confirma.
- El forward solo agrega: crea la tabla `lead_portfolios` y registra `schema_versions` `2026-12-09.001`. La versión que está hoy en producción sigue funcionando con la tabla creada.
- Es idempotente (`CREATE TABLE IF NOT EXISTS` e `INSERT IGNORE`), así que repetirlo no rompe nada.
- **Orden obligatorio: forward → API → frontend.** La API nueva no arranca sin el forward: `production-check --connections` falla con `FAIL Schema: lead portfolios`. El frontend nuevo llama a endpoints que solo existen en la API nueva.

Procedimiento (de `everprop-api/docs/production-release.md` y `railway-backend.md`), con autorización expresa para cada paso sobre producción:

1. **Respaldo.** Railway Hobby no permite crear respaldos manuales, así que hay que hacer un `mysqldump` de la base de producción desde la consola de MySQL y guardarlo fuera del contenedor.
2. **Inspección**, con la conexión de migraciones, sin modificar nada:
   ```sql
   SELECT version, description FROM schema_versions ORDER BY version;
   -- Se espera la última en 2026-11-14.001 y sin 2026-12-09.001.
   SELECT COUNT(*) FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name = 'lead_portfolios';
   -- Se espera 0. Si da 1, el forward ya se aplicó: comparar la tabla con el script antes de seguir.
   SHOW GRANTS FOR CURRENT_USER();
   -- La conexión de migraciones necesita CREATE, INDEX, REFERENCES e INSERT sobre schema_versions.
   ```
   Si falta alguna versión anterior a `2026-11-14.001`, frenar: producción no está en el estado que esta release supone.
3. **Aplicar el forward** con la conexión de migraciones, nunca con el usuario de ejecución:
   `mysql … <base de producción> < everprop-api/database/schema/forward/2026-12-09.001_lead_portfolios.sql`
4. **Permisos del usuario de ejecución.** Si sus permisos son por base (`<base>.*`), la tabla nueva ya queda cubierta. Si son por tabla, otorgar `SELECT, INSERT, UPDATE, DELETE` sobre `lead_portfolios`. Se revisa con `SHOW GRANTS FOR '<usuario de ejecución>'`.
5. **Verificar el esquema** antes del deploy: `SELECT * FROM schema_versions WHERE version = '2026-12-09.001';` debe devolver una fila.
6. **Desplegar la API** (incluye el worker, que corre el mismo `production-check`). En la consola de la API correr `php artisan everprop:schema:verify` y `php artisan everprop:production-check --connections`. Se espera `OK Schema: lead portfolios` y el contrato con 56 tablas, 51 con tenant y 121 FKs.
7. **Desplegar el frontend** y probar el flujo desde el navegador con cada rol.

Si hubiera que volver atrás: alcanza con volver a la imagen anterior de la API y del frontend. La tabla nueva puede quedar en la base, porque la versión anterior no la usa. No hace falta un `DROP`, y hacerlo borraría los datos de cartera cargados.

Ensayo local del forward: se aplicó en orden sobre `bellomo_crm_test` junto con los 19 forwards anteriores de `main`, y pasaron `schema:verify --env=testing` y los 222 tests (ver sección 4). No se ensayó sobre una copia de los datos de producción.

## 5. Pendientes y riesgos
- Recorrido en staging desde el navegador, con cada rol (criterio 6). Staging despliega desde `develop`, así que esta rama necesita un entorno de prueba de `main` o una verificación acordada.
- Deploy: seguir la sección "Forwards de base de datos para producción" (forward `2026-12-09.001` antes de la API, con autorización expresa) y verificar con `everprop:schema:verify` y `everprop:production-check --connections`. Antes, revisar los accesos de producción: `schema_versions`, dominios, CORS/R2, hosts, Sanctum, cookies, base de datos y storage.
- `main` tiene commits que no están en `develop` (EVP-159, EVP-231, EVP-238). Conviene mergear `main` en `develop` para no pisar las estadísticas nuevas en la próxima release.
- Segunda release: EVP-233 (avisos), junto con EVP-50 o adaptado a las notificaciones de `main`.
- El script `test:portfolio` no está en el workflow `web.yml` de CI.
- Para otro ticket: decidir si la lista de proyectos de la cartera y la ficha del lead deben respetar `user_inventory_scopes` del asesor.
