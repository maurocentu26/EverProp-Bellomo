# EVP-272 — Integrar `main` en `develop`

Rama `ticket/EVP-272-integrar-main-en-develop`, desde `develop` (`3823f1c`), con merge de `origin/main` (`6d502a6`). Fecha: 2026-12-14. Autor: Claude (Opus 5.5), a pedido de Ramiro Ruggeri.

## 1. Qué pedía el ticket

Que `develop` vuelva a contener todo `main`, como pide la regla del repo ("después de cada merge a `main`, mergear `main` en `develop`").
- Al 2026-12-14, `main` tenía 20 commits que `develop` no tenía:
  - la pestaña Datos del cliente (EVP-180);
  - las versiones de producción de Cartera (EVP-241), Estadísticas (EVP-159) y Mi Día mobile (EVP-216);
  - los ports de seguridad (EVP-213, 231, 238 a 240 y 248).
- Es requisito de la release de EVP-191 (`develop` → `main`): si sale de un `develop` atrasado, pisa lo que ya está en producción.
- Reemplaza al PR #197, que hacía lo mismo y quedó 19 commits atrás.

Fuera de alcance: la release a `main` (EVP-191, PR 2).

## 2. Qué se implementó

Un merge de `origin/main` en la rama: 34 archivos en conflicto, más un problema que git no marcó.

**Criterio general:** cuando `main` tenía un port recortado de algo que `develop` ya tenía completo, se conservó `develop`, como anticipaba el informe de EVP-216. Lo que solo existía en `main` entró tal cual.

| Archivo | Resolución |
|---|---|
| `AdminLeadController.php`, `routes/api.php`, `LeadPortfolio.php` | `develop`. `main` atribuye proyectos por `lead_properties` porque no tiene `lead_interests` (EVP-178); `develop` sí. Entran las rutas nuevas de `main` (`leads/profile-suggestions`) y no quedan rutas duplicadas. |
| `ProductionCheck.php`, `ProductionEnvironmentTest.php`, `config/database-contract.php` | `develop`: ya cubren todos los forwards, incluido `2026-12-09.001` de cartera. `main` no tiene forwards que falten en `develop`. |
| `PortfolioTest.php` | `develop`. El test de `main` verificaba la atribución por `lead_properties`, que en `develop` se reemplaza por `lead_interests`. |
| `LeadDetailView.tsx`, `everprop-api.ts`, `admin-sample.ts` | Entra lo de `main`: el estado y los tipos de la pestaña Datos del cliente (EVP-180). |
| `AdminNavbar.tsx`, `QuickActionsSheet.tsx`, `AdvisorCockpit.tsx`, `PanelTextSize.tsx`, `navigation.ts`, `settings/page.tsx`, `LeadTable.tsx`, `mi-day-conformity.test.mjs` | `develop`: es el superconjunto. Conserva Mensajes, `QuickActionsMenu`, la luz de Cartera en Mi Día, `usePanelTextSize` y los ajustes de IA y Meta, ahora permitidos en `main` por EVP-191. |
| `admin-design.css` | `develop`. De las 13 reglas que agregó `main`, 11 ya estaban iguales. Las otras dos difieren a propósito: `develop` usa 5 columnas en el semáforo, porque suma Cartera, y `border-radius: 0` en `.quick-actions-secondary`. |
| `package.json` | Los scripts de `develop` más el test de estadísticas por proyecto que agregó `main`. |
| Informes de EVP-213, 216, 238, 239, 240 y 248 | Se suman las secciones "Port a `main`". |
| Informe de EVP-232 | `develop`, la versión con los commits. |
| Estadísticas (EVP-159): controlador, test, página, datos de ejemplo, cliente de la API, test del panel e informe | Ver §2.1. |
| `qa-ux-ui-regression.test.mjs`, `stats-redesign.test.mjs` (tests que solo están en `develop`) | Se ajustan a lo que entra de `main`. La ficha pasa a 4 pestañas: suma Datos del cliente. En Equipo, el chequeo de `data-label` mira solo la primera tabla, porque ahora hay una segunda ("Cartera actual por asesor"). |

**Lo que git no marcó:** el merge automático agregó a `AdvisorCockpit.tsx` un bloque que estaba en `main` y repetía lo que `develop` ya tenía:
- un segundo `focusCount`;
- el `useEffect` del balance del mes;
- el `useEffect` que en el teléfono abría la primera luz con contactos.

`develop` sacó ese último a propósito en EVP-257 (`ad2741d`, "Ver todos" en mobile). Se borró el bloque entero y el archivo quedó igual al de `develop`.

### 2.1 Estadísticas (EVP-159)

Fue el único conflicto de lógica real. Cada rama tenía la mitad:
- **`main`:** filtro por etapa (404 si el código no existe), período «Todo» (fechas límite sacadas de los datos, serie diaria con tope de 5 años), una consulta base `$baseLeads` y la foto actual por etapa y por asesor (`current`, `current_active`).
- **`develop`:** atribución por proyecto también a través de `lead_interests`, `in_portfolio` y las métricas de conversaciones (respuesta y resolución).

Se combinaron las dos y estas son las decisiones:
- **Proyecto:** un lead es del proyecto si tiene una unidad vinculada (`lead_properties`) o un interés activo (`lead_interests`, solo si existe la tabla). La regla está en `$baseLeads`, así que el período, las fechas de «Todo» y la foto actual cuentan igual.
- **Conversaciones con filtro de proyecto o etapa:** cuentan las de contactos con un mismo lead que cumple los dos filtros. El asesor sigue siendo el responsable de la conversación.
- **«Todo»:** las conversaciones no tienen ventana de fechas, igual que los leads.
- **Tenant:** todas las consultas, subconsultas y joins filtran por `tenant_id`. La autorización (`LeadAccessPolicy::statistics`) y `tenant_id` `prohibited` no cambian.

El detalle archivo por archivo está en el informe de EVP-159, §6.

**Riesgo heredado (no lo trae este merge):** `leads.in_portfolio` no existe en ninguna rama. La cartera de EVP-157 vive en `lead_portfolios`. En `develop`, «En cartera» sale siempre «No disponible»; `main` la había sacado por eso. Se mantiene porque los tests de `develop` la esperan. Producto tiene que decidir si se calcula desde `lead_portfolios` o se saca.

## 3. Por qué esta solución

Un merge, y no cherry-picks, para que `git rev-list origin/develop..origin/main` dé 0 y el próximo `main → develop` no vuelva a chocar en estos archivos. En cada conflicto se conservó la versión más completa y se sumó lo que el otro lado agregaba. No se reescribió nada que no estuviera en conflicto.

## 4. Cómo se verificó

Entorno: el stack Docker local `everprop-api-evp272` (MySQL 8.4, PHP 8.4), con el contrato de esquema verificado. El panel corrió en modo mock. No se usaron datos reales.

| Chequeo | Resultado |
|---|---|
| Marcadores de conflicto en los 34 archivos | 0 |
| `vendor/bin/pint --test` | PASS (391 archivos) |
| `vendor/bin/phpstan analyse` | Sin errores |
| `php artisan test` (suite completa) | 1394 pasan, 2 salteados, 0 fallan (9426 aserciones), con los arreglos de §4.1 |
| `node evals/validate.mjs` | OK, 304 casos |
| `npx tsc --noEmit` | 0 errores |
| `npm run lint` | 0 errores (133 warnings, ya existían) |
| `npm run build` | OK; `/admin/estadisticas` compila |
| `node --test tests/` (panel) | 286 de 292. Los 6 que fallan dan igual en `develop` puro (`3823f1c`), así que no los trae el merge: traza del asistente, EVP-72, EVP-77, las 2 rutas de Conversaciones y el badge de EVP-232. |

**Navegador** (panel en modo mock, perfiles demo):
- **Estadísticas:** «Todo» y el filtro de etapa cambian los números (945 en total, 54 ganados). El estado actual de la cartera, la pestaña Atención con tiempos de respuesta y Equipo con sus dos tablas aparecen juntos.
- **Ficha del lead:** 4 pestañas (Actividad, Datos del cliente, Intereses y Financiación) y la tarjeta de Cartera.
- **Cartera:** protegidos, por vencer y caídos, por asesor.
- **Mi Día a 375 px como asesor:** carrusel, semáforo con Cartera y barra inferior con Mensajes. Sin desborde horizontal.
- Sin errores en la consola.

Falta probarlo con la API en staging, después del merge, con el despliegue de `develop`.

### 4.1 Revisión de aislamiento por tenant

La hizo `tenant-isolation-reviewer` sobre `git diff HEAD -- everprop-api/`. **No hay fugas entre tenants: ni bloqueantes ni altos.** Dejó 3 hallazgos medios, todos corregidos:
- **Cartera mostraba proyectos dados de baja.** Al quedarse con la versión de `develop` de `LeadPortfolio::entry()`, se perdió el `whereNull('j.deleted_at')` que tenía `main`. Al pasar `develop` a `main`, producción habría vuelto a mostrar en la cartera los nombres de proyectos borrados. Se agregó el filtro.
- **El merge borraba el único negativo entre tenants de los proyectos de la cartera.** Era el test de `main` que miraba `lead_properties`. Se adaptó a `lead_interests` como `test_entry_projects_come_from_active_interests_and_skip_deleted_projects`:
  - excluye el proyecto borrado, el interés borrado y el proyecto de otro tenant con el mismo nombre;
  - el FK compuesto rechaza un interés que apunte a otro tenant (`23000`);
  - sin el filtro nuevo, el test falla.
- **Estadísticas: «Todo», etapa y proyecto no tenían un negativo de dos tenants que discriminara.** Se sumó `test_all_time_bounds_and_stage_or_project_conversations_never_cross_tenants`:
  - el tenant B tiene un lead y una conversación del 2020, en una etapa con el mismo código `NEW`, y un interés en un proyecto con el mismo nombre;
  - en todos los caminos, A ve solo lo suyo y `data.from` es su propio mínimo;
  - si se saca `c.tenant_id` de conversaciones o `l.tenant_id` de la consulta base, el test falla.

**Quedó para decidir (ninguno lo trae este merge):**
- Un `SALES_MANAGER` con `visibility_mode = SCOPED` ve todos los proyectos en el filtro de estadísticas. Es alcance de inventario dentro del tenant y ya pasaba en las dos ramas.
- En estadísticas, un lead sigue contando para un proyecto si el vínculo en `lead_properties` quedó `DISCARDED` al borrar un interés con unidad.
- Estadísticas atribuye un lead a un proyecto por unidades o por intereses; la cartera, solo por intereses.

## 5. Pendientes y riesgos

- Si antes del merge entra algo más a `main` (#237, #243 o #244), hay que volver a mergear `main` en la rama.
- Cerrar el #197 al mergear este PR.
- Push, PR y merge necesitan autorización expresa.
