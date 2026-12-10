# EVP-159 — Estadísticas por proyecto y Cartera de Protección

Rama `ticket/EVP-159-estadisticas-proyecto` · 2026-12-02 · Codex / Álvaro Ruggeri

## 1. Qué pedía el ticket

Filtrar Estadísticas por proyecto junto con asesor y período, y mostrar los leads del período incluidos en Cartera de Protección. Se mantiene el mes calendario actual como vista inicial.

## 2. Qué se implementó

- La API acepta `project_id` (UUID público), comprueba que el proyecto pertenece al tenant y filtra leads vinculados a sus unidades con `EXISTS`, de modo que varias unidades no dupliquen un lead. Si está instalada la tabla de EVP-178, incluye además intereses de proyecto sin unidad. Devuelve `project_options` del tenant.
- La API devuelve `in_portfolio` por asesor y total cuando existe el campo de EVP-157. Si todavía no existe, devuelve `null`, sin presentar un cero falso.
- En `develop`, el filtro también restringe las métricas de conversaciones a contactos con leads vinculados al proyecto seleccionado.
- Estadísticas ofrece un selector de Proyecto combinable con Asesor y Período. Muestra el proyecto aplicado, permite restablecer filtros y presenta la Cartera de Protección en resumen y tablas. El valor `null` aparece como «No disponible».
- La muestra local del panel responde al selector. Se añadieron pruebas de contrato del cliente y de aislamiento/combinación de filtros en la API.
- No hay cambio de esquema ni variables nuevas en esta rama.

## 3. Por qué esta solución

`main` aún no contiene la tabla `lead_interests` ni el campo `leads.in_portfolio` de EVP-157. El filtro usa la relación existente `lead_properties → properties → projects` y suma intereses directos cuando la tabla está disponible. El contador consulta el campo exacto cuando está disponible; no confunde leads asignados con protegidos. `in_portfolio` es un subconjunto de los estados de cartera, por lo que no se suma al total de Activos, Ganados y Descartados.

## 4. Cómo se verificó

- Pruebas del cliente, la vista de Estadísticas y agrupación de series: 10/10 en verde.
- TypeScript (`npx tsc --noEmit`) y ESLint de los archivos modificados: sin errores.
- PHP 8.4 en Docker: análisis sintáctico de controlador y prueba de feature sin errores.
- Compilación de producción del frontend (`npm run build`): exitosa, incluida `/admin/estadisticas`.
- Feature test `CommercialStatisticsTest.php` en MySQL 8.4 aislado: 5 tests y 66 aserciones, sin fallos (PHPUnit emitió advertencias preexistentes de lectura de archivos).
- CI Web quality de GitHub: aprobado. API quality: pendiente al momento de registrar esta evidencia.
- Revisión y corrección (2026-12-10):
  - Se unificaron los encabezados y `data-label` móviles de la tabla `Equipo` (`detailColumns`) en `everprop-public/src/app/admin/estadisticas/page.tsx` para corregir el desplazamiento causado por la falta de `"En cartera"` en mobile, y se agregó test de regresión en `everprop-public/tests/stats-redesign.test.mjs`.
  - Se sincronizó la rama con `origin/develop` (incluye `EVP-231` y `EVP-238` para `composer audit`).
  - Verificación en worktree aislado: tests Node de Estadísticas (`10/10 PASS`), `tsc --noEmit`, `eslint` y `npm run build` sin errores; en Docker local (`CommercialStatisticsTest` `5/5 PASS`, 66 aserciones; Pint PASS) y prueba en navegador (`/admin/estadisticas` en escritorio y mobile).

## 5. Pendientes y riesgos

- **EVP-157 es dependencia funcional.** Hasta que se implemente, migre y despliegue su campo `leads.in_portfolio`, la Cartera de Protección se mostrará como «No disponible». Este PR no debe aprobarse como cierre completo del criterio de cartera antes de esa integración.
- El filtro de proyecto cubre leads asociados a unidades en `lead_properties`. Las fichas de interés sin unidad dependen de que esté desplegado el forward de `lead_interests` (EVP-178), todavía fuera de `main`; la API las incluirá automáticamente después de esa migración.
- Antes de desplegar: verificar los forwards SQL pendientes en `schema_versions`, dominios definitivos, CORS/R2, hosts de tenant, Sanctum y cookies, credenciales y permisos de proveedores, base de datos y storage. Esta prueba local no valida producción.
