# EVP-159 — Estadísticas por proyecto, etapa, historial completo y cartera actual

Ramas `ticket/EVP-159-estadisticas-proyecto` (`develop`, 2026-12-02 y 2026-12-10) y `hotfix/evp-159-estadisticas-produccion` (`main`, 2026-12-03) · Codex / Antigravity / Álvaro Ruggeri · integradas en `develop` por EVP-272 (2026-12-14).

## 1. Qué pedía el ticket

Filtrar Estadísticas (`/admin/estadisticas`) por proyecto, junto con asesor y período. La vista inicial sigue siendo el mes calendario actual (`Este mes`).

Además se pidió:
- mostrar los leads del período que están en Cartera de Protección;
- tras la revisión del PR #194 y el pedido de producción, exponer la visión histórica completa (`Todo`) y la **foto actual de la cartera hoy**, sin límite de fecha de ingreso;
- filtrar todo eso por **Proyecto**, **Asesor**, **Etapa** y rango de fechas.

## 2. Qué se implementó

### Backend: `everprop-api/app/Domain/CRM/Http/Controllers/CommercialStatisticsController.php`

**Filtros:**
- `project_id`: UUID público que se valida dentro del tenant y excluye proyectos con `deleted_at`. Si el proyecto es de otro tenant o está borrado, la API devuelve 404.
- `stage`: código de `pipeline_stages` que se valida dentro del tenant (404 si no existe ahí).
- `all_time=1`: consulta todo el historial del filtro, desde el primer lead o cierre ganado hasta hoy o el último registro, sin el límite de 366 días. Sin `all_time`, `from` y `to` siguen siendo obligatorios y el rango máximo es de 366 días.

**Atribución por proyecto:** un lead es del proyecto si tiene una unidad del proyecto en `lead_properties` (`EXISTS`, para que varias unidades no dupliquen un lead). Donde existe la tabla de EVP-178, también cuenta si tiene un interés activo en el proyecto (`lead_interests` sin `deleted_at`). Esta regla está en `$baseLeads`, así que la usan todas las métricas: cohorte del período, cotas del modo `Todo` y foto actual.

**Conversaciones** (solo en `develop`): conversaciones, respondidas, resueltas y tiempos de primera respuesta y de resolución. Los filtros de proyecto y etapa se aplican a través de un lead del mismo contacto (ver §6).

**`in_portfolio`:** se devuelve por asesor y en el total cuando existe `leads.in_portfolio`. Si no existe, vale `null`, para no mostrar un cero falso.

**Respuesta:**
- `project_options` y `stage_options`;
- el bloque `data.current`, sin límite de fechas y respetando `project_id`, `advisor` y `stage`. Sale de un `GROUP BY l.assigned_user_id, s.code` compatible con `ONLY_FULL_GROUP_BY` y trae `total_leads`, `active`, `active_contacted` (sin contar notas), `won`, `lost`, `by_stage` y `by_advisor`;
- `current_active` por asesor en `data.advisors`.

### Frontend (`everprop-public/`)

- `src/lib/commercial-statistics-api.ts`: tipos de las métricas de venta, atención, `in_portfolio` y `current`. Envía `project_id` y `stage`; en modo `Todo` manda `all_time=1` sin `from` ni `to`. Nunca envía `tenant_id`. Los campos nuevos de la respuesta son opcionales, para tolerar payloads anteriores.
- `src/lib/statistics-series.ts` y `src/components/admin/statistics/StatisticsCharts.tsx`: cuando la serie supera 366 días se agrupa en bloques de 30 días; se conservan los agrupamientos diario y de 7 días.
- `src/app/admin/estadisticas/page.tsx`:
  - **Filtros:** selectores de `Proyecto` y `Etapa`, y el botón de período `Todo`, junto a `Hoy`, `7 días`, `Este mes`, `90 días` y `Personalizado`.
  - **Vistas:** `Resumen`, `Equipo` y `Atención`.
  - **En `Resumen`:** el panel **«Estado actual de la cartera (hoy)»**, con barras que filtran por etapa.
  - **En `Equipo`:** la tabla **«Cartera actual por asesor (hoy)»**, con encabezados y `data-label` móviles unificados (`detailColumns`, incluida «En cartera»).
- `src/data/statistics-sample.ts`: muestra local con `Colinas 2`, `Loteo San Pablo` y `Edificio Wasi`. Responde a proyecto, etapa y `allTime`, e incluye `current`, atención e `in_portfolio`.

### Tests

- `everprop-api/tests/Feature/CRM/CommercialStatisticsTest.php`;
- `everprop-public/tests/commercial-statistics-project.test.mjs`, `statistics-series.test.mjs` y `stats-redesign.test.mjs`;
- `everprop-public/package.json`.

No hay cambios de esquema SQL ni variables nuevas.

## 3. Por qué esta solución

- **Foto actual separada del período.** El corte por fecha de ingreso (`data.total`, también en `Todo`) y la foto actual (`data.current`, sin fecha) son bloques distintos. Así se responde a la vez cuántos leads ingresaron en un período y cuántas personas están hoy en etapas activas de un proyecto (por ejemplo, *La Arbolada*).
- **`in_portfolio` en `null` y no en cero.** La métrica es un subconjunto de los estados de cartera, así que no se suma a Activos, Ganados y Descartados. Cuando el campo no existe vale `null`: el panel muestra «No disponible» en vez de un cero falso.
- **Simplificación deliberada (`ponytail:`).** Con `all_time=1`, la serie diaria en memoria se limita a los últimos 5 años (1826 días). Si el historial supera ese plazo, habrá que agregarla por mes en SQL.

## 4. Cómo se verificó

**Primera versión, en `develop` (2026-12-02 y 2026-12-10):**
- Tests Node de Estadísticas: 10/10.
- `tsc --noEmit`, `eslint` y `npm run build` sin errores.
- `CommercialStatisticsTest` en MySQL 8.4 aislado: 5/5, 66 aserciones. Pint PASS.
- Prueba en el navegador de `/admin/estadisticas`, en escritorio y mobile.
- Regresión de `data-label` móviles en `stats-redesign.test.mjs`.

**Versión de `main` (2026-12-03, Docker aislado con el esquema de `main`):**
- `everprop:schema:verify`: PASS.
- Pint PASS · PHPStan sin errores.
- `CommercialStatisticsTest`: 5 passed, 81 aserciones.
- `npm run test:statistics`: 5/5.
- `tsc` y `lint` sin errores; `npm run build` OK.

**Integración en `develop` (EVP-272):** ver §6.

## 5. Pendientes y riesgos

- **`in_portfolio` siempre devuelve `null`.** EVP-157 no creó la columna `leads.in_portfolio`: implementó la cartera con la tabla `lead_portfolios` (forward `2026-12-09.001`). Por eso hoy la métrica sale siempre «No disponible». En `main` se había quitado por esa misma razón. Queda pendiente un ticket que la calcule desde `lead_portfolios`, o la retire, con una decisión de producto.
- **Leads sin unidad en `main`.** Hasta que la release de EVP-191 lleve EVP-178 (`lead_interests`) a `main`, el filtro de proyecto en producción solo cuenta leads con unidad vinculada. La API los incluye automáticamente cuando la tabla existe.
- **Antes de desplegar a producción**, verificar:
  - los forwards SQL pendientes en `schema_versions` (este ticket no agrega ninguno);
  - los dominios definitivos y CORS/R2;
  - los hosts de tenant (`tenant_domains`), Sanctum y cookies;
  - las credenciales y permisos de proveedores;
  - la base de datos y el storage.

## 6. Integración en develop (EVP-272)

`main` y `develop` tenían dos implementaciones distintas del ticket. Se combinaron para que `develop` tenga las dos.

**De `main`:**
- etapa, modo `Todo` y foto actual;
- `$baseLeads` y opciones opcionales;
- cada proyecto inexistente, borrado o de otro tenant da 404.

**De `develop`:** `lead_interests`, `in_portfolio`, métricas de conversaciones, vista `Atención` y `data-label` móviles.

Decisiones:
- **Proyecto.** La regla «unidad vinculada o interés activo» se movió a `$baseLeads`, así que cohorte, cotas de `Todo` y `data.current` atribuyen igual.
- **Etapa y conversaciones.** Las conversaciones no son leads. Con filtro de proyecto o etapa cuentan las conversaciones de contactos que tienen un lead que cumple **ambos** filtros, el mismo lead que usaría `$baseLeads`. El asesor se sigue tomando del responsable de la conversación.
- **Modo `Todo`.** En `Todo` las conversaciones no tienen ventana de fechas, igual que los leads, cuyas cotas cubren todo el historial.
- **Muestra local.** Las conversaciones siguen a los leads filtrados.
- **Orden de los hooks.** Los dos estados nuevos de la página (`appliedStage` y `appliedAllTime`) van después de `loading`, para no mover los índices de hooks que usan los tests de `develop`.

Tests:
- **`CommercialStatisticsTest`:** se conservan los tests de las dos ramas. El de filtro por proyecto suma la conversación de `develop` a los casos de proyecto borrado y de otro tenant de `main`. El de modo `Todo`, etapa y foto actual suma un lead atribuido solo por un interés activo y otro con el interés borrado: el primero cuenta en `data.current`, en etapa y en `Todo`; el segundo no.
- **`commercial-statistics-project.test.mjs`:** cubre también el pedido sin `stage` ni `allTime` y que la muestra exponga `in_portfolio` y conversaciones.
