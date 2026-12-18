# EVP-301 — Refactorizar intereses inmobiliarios por proyecto (unidad opcional) y mostrar múltiples intereses en tarjetas y ficha

Rama `ticket/EVP-301-intereses-por-proyecto` · desde `origin/develop` (`2e1fa0f`) · fecha 2026-12-17 · Antigravity con Mauro Centurión

## 1. Qué pedía el ticket

Permitir que el asesor registre **1..N intereses inmobiliarios** seleccionando un **proyecto** y, de forma opcional, una **unidad específica** (en lugar de exigir siempre una unidad), conectando el panel a los endpoints reales de `lead_interests` (EVP-178) y corrigiendo la visualización en la ficha, las tarjetas/listado de leads y **Mi Día** para que figuren los proyectos y todos los intereses agregados.

Criterios de aceptación:
1. Desde la pestaña **Intereses** (`/admin/leads/[id]`) se puede crear, editar y eliminar un interés eligiendo solo un proyecto (unidad opcional).
2. Se pueden agregar múltiples intereses (2 o más, con o sin unidad) y todos persisten en `lead_interests` al recargar.
3. En alta/edición de lead (`/admin/leads/new`, `/admin/leads/[id]/edit`), elegir solo un proyecto también registra el interés en `lead_interests`.
4. En las tarjetas de la pestaña **Intereses**, el listado (`LeadTable` mobile y desktop) y **Mi Día (`AdvisorCockpit`)**, se muestra el proyecto (y unidad si existe) e indicador/desplegable cuando hay múltiples intereses (`+N`).
5. Si hay unidad seleccionada, se sincroniza `lead_properties` (`LeadInterests::syncUnitLink`); sin unidad no se crean filas huérfanas.
6. Aislamiento por `tenant_id`, permisos por rol (`READ_ONLY`, asesor ajeno) e `InventoryAccess` preservados.
7. Sin forward SQL nuevo.

Fuera de alcance: selector visible de `operation` (se conserva `SALE` por defecto), participantes/cotitulares avanzados en el modal rápido y port a `main` antes de `2026-11-21.001_lead_interests.sql`.

## 2. Qué se implementó

### Backend (`everprop-api`)
- [`LeadInterests.php`](../../everprop-api/app/Domain/CRM/Services/LeadInterests.php#L21):
  - Se agregó `forLeads(int $tenantId, array $leadIds, bool $canViewPrices, bool $sensitive): array` para cargar en lote los intereses de una página de leads en una única consulta SQL (`whereIn('li.lead_id', $leadIds)`), filtrando por `li.tenant_id` y `li.deleted_at IS NULL`.
  - Se incorporó `properties.sector_name` en `query()` y `present()`.
- [`AdminLeadController.php`](../../everprop-api/app/Domain/CRM/Http/Controllers/AdminLeadController.php#L175):
  - `index()` ahora incluye `'interests' => $interestsByLead[$lead->id] ?? []` en cada lead devuelto, respetando `$canViewPrices` y `LeadAccessPolicy::viewSensitiveProfile()`.
  - Se conservan `property_ids` y `properties` sin breaking changes.
- [`LeadInterestsTest.php`](../../everprop-api/tests/Feature/CRM/LeadInterestsTest.php#L183):
  - Nuevo test `test_index_returns_multiple_interests_including_project_only_and_respects_tenant_and_role` verificando múltiples intereses (solo proyecto y proyecto + unidad), enmascarado de datos sensibles para `READ_ONLY` y aislamiento entre tenants; helper `as()` actualizado para limpiar guards/controllers al cambiar de tenant en un mismo test.

### Frontend (`everprop-public`)
- [`everprop-api.ts`](../../everprop-public/src/lib/everprop-api.ts#L521):
  - Tipado `ApiLeadInterest` y `interests?: ApiLeadInterest[]` en `ApiLead`.
  - `mapLead()` prioriza `apiLead.interests` (manteniendo fallback a `apiLead.properties` para payloads legacy).
  - Nuevas funciones CRUD `createEverpropLeadInterest`, `updateEverpropLeadInterest` y `deleteEverpropLeadInterest` contra `/api/v1/admin/leads/{lead}/interests` (sin imports runtime, compatible con el harness `vm` de tests).
- [`lead-interests.ts`](../../everprop-public/src/lib/lead-interests.ts#L126):
  - Nuevo helper puro `formatInterestLabel()` para formatear `<Proyecto>` o `<Proyecto> · Lote / Unidad <N>`.
  - `getInterestPendingFields()` deja de marcar `"Unidad"` / `"Activo"` como faltantes cuando ya hay proyecto.
- [`LeadInterestEditor.tsx`](../../everprop-public/src/components/admin/LeadInterestEditor.tsx):
  - Flujo reordenado: **Proyecto / Desarrollo \*** (obligatorio, mostrando todos los proyectos accesibles aunque no tengan unidades `available`) → **Unidad / Lote específico (opcional)** → **Categoría (opcional)** + **Preferencias y Notas**.
  - Validación por proyecto obligatorio (`!resolvedProjectId && !targetId`).
- [`LeadDetailView.tsx`](../../everprop-public/src/components/admin/LeadDetailView.tsx):
  - `handleSaveInterest()` y `handleDeleteInterest()` conectados a `createEverpropLeadInterest`, `updateEverpropLeadInterest` y `deleteEverpropLeadInterest` con recarga desde API.
  - Tarjetas de la pestaña **Intereses** muestran el proyecto como encabezado principal y `"Sin unidad específica"` cuando no hay unidad.
- [`NewLeadForm.tsx`](../../everprop-public/src/components/admin/NewLeadForm.tsx):
  - En alta y edición, si se eligió `selectedProjectId` sin `selectedAsset`, crea el interés por proyecto vía `createEverpropLeadInterest`.
- [`LeadTable.tsx`](../../everprop-public/src/components/admin/LeadTable.tsx):
  - Vista mobile y tabla desktop leen `lead.interests` (vía `resolveInterestSummary` y `formatInterestLabel`) mostrando proyecto/unidad y badge `(+N)` / `+N` cuando hay más de un interés.
- [`AdvisorCockpit.tsx`](../../everprop-public/src/components/admin/advisor/AdvisorCockpit.tsx#L453):
  - `contactFor()` construye las opciones desde `lead.interests` (por `interest.id`) con fallback a `lead.propertyIds`, mostrando intereses solo por proyecto y el desplegable `Intereses (N)` cuando hay múltiples.
- Tests nuevos en [`leads-api.test.mjs`](../../everprop-public/tests/leads-api.test.mjs) y [`leads-redesign.test.mjs`](../../everprop-public/tests/leads-redesign.test.mjs).

## 3. Por qué esta solución

- Reutiliza íntegramente el modelo y endpoint `lead_interests` de `EVP-178` sin duplicar tablas ni agregar forwards SQL.
- En el listado (`index`), cargar los intereses con una sola query batch (`forLeads`) evita problemas N+1 y mantiene los mismos filtros de precios (`InventoryAccess`) y datos sensibles (`LeadAccessPolicy`) que `show()`.
- Conservar el fallback a `apiLead.properties` en `mapLead()` y a `lead.propertyIds` en las vistas evita regresiones con respuestas legacy o modo mock.

## 4. Cómo se verificó

- **Backend (contenedor PHP 8.4 + MySQL 8.4 `everprop-evp255-mysql`, detenidos al finalizar):**
  - `php artisan test tests/Feature/CRM/LeadInterestsTest.php`: **7 passed (101 assertions)**.
  - `./vendor/bin/pint --test` sobre los 3 archivos PHP modificados: **PASS (3 files)**.
  - Revisión de aislamiento (`tenant-isolation-reviewer`): `forLeads()` filtra por `li.tenant_id`, une `projects` y `properties` por `tenant_id`, aplica `canViewPrices` y enmascara participantes sensibles para `READ_ONLY`; cubierto por el test multi-tenant y `READ_ONLY` en `LeadInterestsTest.php`.
- **Frontend (`everprop-public` en worktree limpio con `npm ci`):**
  - `node --test tests/leads-redesign.test.mjs tests/lead-search.test.mjs tests/leads-api.test.mjs tests/lead-discard-reason.test.mjs tests/lead-extended-profile.test.mjs tests/advisor-day-guide.test.mjs tests/commercial-queue.test.mjs tests/mi-day-conformity.test.mjs tests/lead-whatsapp-message.test.mjs tests/panel-design-system.test.mjs tests/portfolio.test.mjs tests/qa-ux-ui-regression.test.mjs`: **94 passed, 0 failed**.
  - `npx tsc --noEmit`: **0 errores**.
  - `npm run lint`: **0 errores** (133 warnings preexistentes en el proyecto).
  - `npm run build`: **OK** (Next.js 16.3.6 Turbopack, 40/40 páginas estáticas compiladas).
- **No verificado en esta sesión:** prueba interactiva en navegador contra staging desplegado (requiere deploy de `develop`) ni corrida completa de la suite PHPUnit fuera de `LeadInterestsTest.php` (corre en CI `API quality`).

## 5. Pendientes y riesgos

- **Probar en navegador de staging** una vez mergeado a `develop`: alta por proyecto solo, carga de múltiples intereses en la ficha, visualización en `/admin/leads` (desktop y mobile) y en **Mi Día**.
- **Dependencia para `main` (producción):** `lead_interests` (`2026-11-21.001_lead_interests.sql`) todavía no está en `main` (forma parte de la release `EVP-191` / `#246`). Este cambio apunta exclusivamente a `develop` / staging.
- **Limpieza pendiente en el entorno local del agente:** `node_modules` quedó instalado en el worktree (`ignorado` por Git) para correr `next build`.
