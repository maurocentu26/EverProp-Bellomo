# EVP-322 — Exportar estadísticas a Excel en formato de tablas con confirmación de filtros

Rama `ticket/EVP-322-estadisticas-export-excel` · base `origin/develop` · fecha 2026-12-20 · autor (agente Antigravity + Mauro Centurión)

## 1. Qué pedía el ticket
Agregar en el módulo de Estadísticas (`/admin/estadisticas`) un botón para exportar la información a una hoja de cálculos (`.xlsx`) en formato de tablas:
- Antes de confirmar la exportación, notificar al usuario que se va a generar una tabla con los filtros aplicados.
- En caso de no tener ningún filtro aplicado, advertir explícitamente que se va a exportar un Excel con **TODA la información**.

Fuera de alcance: cambios de API/backend o exportación en servidor.

## 2. Qué se implementó
- `everprop-public/src/lib/statistics-excel-export.ts`:
  - `describeExportScope`: analiza los filtros aplicados (período distinto de Todo, asesor, proyectos, etapa) y devuelve el listado estructurado de filtros activos o la advertencia explícita de que se exportará **TODA la información** cuando no hay filtros.
  - `buildStatisticsWorkbook` y `exportStatisticsToExcel`: construyen un libro `.xlsx` usando la librería `xlsx` ya instalada, con anchos de columna automáticos, sanitización contra formula injection (`safeExcelCell`) y hojas en formato de tablas:
    1. `Resumen` (metadatos de filtros, indicadores del período, estado actual de cartera hoy y desglose por etapa).
    2. `Equipo` (tabla por asesor con métricas comerciales y de atención).
    3. `Evolución` (serie cronológica de leads y cierres).
    4. `Operaciones`, `Fichas` y `Cartera mensual` (tablas de la planilla mensual cuando `data.table` está presente).
- `everprop-public/src/app/admin/estadisticas/page.tsx`:
  - Botón **Exportar Excel** (`FileSpreadsheet`) en `.stats-subbar`.
  - Diálogo previo de confirmación (`Dialog`) que lista los filtros aplicados o muestra un bloque de advertencia (`role="alert"`) cuando se exportará toda la información.
  - Si el usuario confirma desde una vista de gráficos sin haber cargado todavía la planilla mensual, consulta automáticamente `loadCommercialStatistics({ ...filters, includeTable: true })` (o `loadSampleCommercialStatistics` en mock) antes de generar y descargar el `.xlsx`.
- `everprop-public/tests/statistics-excel-export.test.mjs` y `everprop-public/tests/stats-redesign.test.mjs`:
  - Nueva suite `EVP-322` probando `describeExportScope` (con y sin filtros), `buildStatisticsWorkbook` (hojas tabulares y sanitización de fórmulas) e integración en la página, más compatibilidad del runner `stats-redesign.test.mjs`.

## 3. Por qué esta solución
- Se reutilizó la dependencia `xlsx` (`^0.18.5`) ya presente en `everprop-public/package.json` y el contrato existente `include_table=1` de `/api/v1/admin/commercial-statistics`, sin cambios de backend ni nuevas librerías.
- Separar la generación del libro y la evaluación de filtros en `src/lib/statistics-excel-export.ts` permite probar el `.xlsx` real en `node --test` sin navegador.

## 4. Cómo se verificó
- `node --test tests/statistics-excel-export.test.mjs tests/statistics-series.test.mjs tests/commercial-statistics-project.test.mjs tests/stats-redesign.test.mjs`: **28/28 tests pasados**.
- `npx eslint src/app/admin/estadisticas/page.tsx src/lib/statistics-excel-export.ts`: **0 errores, 0 warnings**.
- `npm run build`: **compilación exitosa** (TypeScript limpio, 40/40 rutas).
- Pendiente: prueba manual de descarga y apertura del `.xlsx` en Excel / Google Sheets desde el navegador.

## 5. Pendientes y riesgos
- Push de la rama y apertura de PR hacia `develop` sujetos a autorización expresa del usuario.
