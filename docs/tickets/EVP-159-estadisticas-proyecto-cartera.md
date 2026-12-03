# EVP-159 — Estadísticas por proyecto, etapa, historial completo y cartera actual

Rama `hotfix/evp-159-estadisticas-produccion` · 2026-12-03 · Codex / Antigravity / Álvaro Ruggeri

## 1. Qué pedía el ticket

Filtrar Estadísticas (`/admin/estadisticas`) por proyecto junto con asesor y período, manteniendo el mes calendario actual (`Este mes`) como vista inicial. Tras la revisión del PR #194 y el pedido adicional de producción:
- Separar la métrica de **Cartera de Protección** (`in_portfolio`) hacia **EVP-157** (actualmente en «Por hacer»), para no mostrar columnas «No disponible» en producción ni depender de inspecciones de esquema por request.
- Exponer tanto la visión histórica completa (`Todo`) como la **foto actual de la cartera hoy** (sin límite de fecha de ingreso), con capacidad de filtrar por **Proyecto**, **Asesor**, **Etapa** y rango de fechas.

## 2. Qué se implementó

- **Backend (`everprop-api/app/Domain/CRM/Http/Controllers/CommercialStatisticsController.php`):**
  - Se eliminaron `in_portfolio`, `lead_interests` y cualquier uso de `Schema::hasColumn` / `Schema::hasTable` en producción.
  - Acepta `project_id` (UUID público validado dentro del tenant y excluyendo proyectos con `deleted_at`, devolviendo 404 si pertenece a otro tenant o está borrado) y filtra mediante `EXISTS` sobre `lead_properties → properties` para no duplicar leads asociados a varias unidades.
  - Acepta `stage` (código de `pipeline_stages` validado dentro del tenant, 404 si no existe en el tenant) y devuelve `project_options` y `stage_options`.
  - Acepta `all_time=1` para consultar todo el historial real del tenant/filtro (desde el primer lead o cierre ganado hasta hoy/último registro, sin el límite de 366 días), manteniendo obligatorios `from`/`to` (`<= 366` días) cuando `all_time` no está activo.
  - Agrega el bloque `data.current` (sin límite de fechas, respetando `project_id`, `advisor` y `stage`) mediante consulta `GROUP BY l.assigned_user_id, s.code` compatible con `ONLY_FULL_GROUP_BY`, devolviendo `total_leads`, `active`, `active_contacted` (excluyendo notas), `won`, `lost`, `by_stage` y `by_advisor`, más `current_active` por asesor en `data.advisors`.
- **Frontend (`everprop-public/`):**
  - `src/lib/commercial-statistics-api.ts`: tipado y envío de `project_id`, `stage` y `all_time=1` (sin `from`/`to` en modo histórico y sin `tenant_id`).
  - `src/lib/statistics-series.ts` y `src/components/admin/statistics/StatisticsCharts.tsx`: agrupación en bloques de 30 días cuando la serie supera 366 días, conservando agrupación diaria y de 7 días.
  - `src/app/admin/estadisticas/page.tsx`: selectores de `Proyecto` y `Etapa`, botón de período `Todo` junto a `Hoy`, `7 días`, `Este mes` (por defecto), `90 días` y `Personalizado`, panel interactivo **«Estado actual de la cartera (hoy)»** con barras filtrables por etapa en `Resumen`, y tabla **«Cartera actual por asesor (hoy)»** en `Equipo`. Sin columnas ni menciones de «En cartera» / «No disponible».
  - `src/data/statistics-sample.ts`: muestra local coherente con `Colinas 2`, `Loteo San Pablo`, `Edificio Wasi`, `stage`, `allTime` y `current`.
- **Tests:** `everprop-api/tests/Feature/CRM/CommercialStatisticsTest.php`, `everprop-public/tests/commercial-statistics-project.test.mjs`, `everprop-public/tests/statistics-series.test.mjs` y `everprop-public/package.json`.
- No hay cambios de esquema SQL ni variables nuevas en esta rama.

## 3. Por qué esta solución

- Mantener la métrica `in_portfolio` con `Schema::hasColumn` en cada request generaba columnas «No disponible» en producción hasta completar EVP-157; se retiró para dejar el conteo real dentro de EVP-157.
- La tabla `lead_interests` (EVP-178) no existe en `main`; filtrar por `lead_properties → properties` usa el esquema vigente de producción sin código muerto.
- Separar el corte por fecha de ingreso (`data.total`, incluyendo el modo `Todo`) de la foto actual (`data.current`, sin restricción de fecha) permite responder al mismo tiempo cuántos leads ingresaron en un período y cuántas personas están en conversaciones/etapas activas hoy en un proyecto específico (ej. *La Arbolada*).
- **Simplificación deliberada (`ponytail:`):** en `all_time=1`, la serie diaria en memoria se acota a los últimos 5 años (`1826` días); si el historial supera 5 años deberá agregarse por mes en SQL.

## 4. Cómo se verificó

- **Backend (Docker aislado `everprop-evp159-test` con PHP 8.4 + MySQL 8.4 + Redis, esquema de `main` importado y verificado):**
  - `php artisan everprop:schema:verify` (dev y `--env=testing`): PASS (55 tablas, 50 tenant_tables, 118 FKs).
  - `php vendor/bin/pint --test`: PASS (210 archivos).
  - `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G`: `[OK] No errors`.
  - `php artisan test tests/Feature/CRM/CommercialStatisticsTest.php`: **5 passed (81 assertions)**.
- **Frontend (`everprop-public`):**
  - `npm run test:statistics`: **5/5 passed** (`tests/statistics-series.test.mjs` y `tests/commercial-statistics-project.test.mjs`).
  - `npx tsc --noEmit`: PASS (0 errores).
  - `npm run lint`: 0 errores (138 warnings preexistentes en otros archivos; 0 errores y 0 warnings en los 7 archivos modificados/añadidos).
  - `npm run build` (`NEXT_PUBLIC_DATA_MODE=api`): compilación exitosa de las 29 rutas estáticas/dinámicas incluida `/admin/estadisticas`.
- **Política de `main`:** `check-pr-policy.mjs` con `BASE=main` y `HEAD=hotfix/evp-159-estadisticas-produccion`: pendiente de ejecutar tras el commit final (se registra en sección 5 o en la entrega).

## 5. Pendientes y riesgos

- **CI de `main` (`composer audit --locked`):** requiere integrar primero `hotfix/evp-213-symfony-cves` (5 CVEs de Symfony) y resolver mediante un ticket nuevo el advisory `CVE-2026-142611` (`PKSA-nbbk-znnv-3y2b` sobre `laravel/framework` `v13.40.0 < 13.43.0`, publicado el 2026-12-03).
- **Leads sin unidad física en `main`:** el filtro de proyecto en `main` solo incluye leads vinculados a una propiedad/unidad (`lead_properties`). Los leads con interés directo de proyecto sin unidad dependen de portar EVP-178 (`lead_interests` + forward `2026-11-21.001_lead_interests.sql`).
- **Cartera de Protección:** se implementará y probará dentro de EVP-157.
- **Port a `develop`:** cuando se integre en `main`, recordar sincronizar con `develop` (resolviendo conflictos con EVP-52 en Estadísticas de Atención).
- **Antes de desplegar a producción:** verificar forwards SQL pendientes en `schema_versions` (este PR no agrega forwards nuevos), dominios definitivos, CORS/R2, hosts de tenant (`tenant_domains`), Sanctum/cookies, credenciales y permisos de proveedores, base de datos y storage.
