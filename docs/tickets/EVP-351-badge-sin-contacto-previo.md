# EVP-351 — Panel: no mostrar badge "Sin contacto previo" cuando el lead ya figura como contactado

Rama `ticket/EVP-351-badge-sin-contacto-previo` · base `origin/develop` (`cd7b5244`) · fecha 2026-12-23 · autor: Antigravity con Mauro Centurión

## 1. Qué pedía el ticket
Evitar la contradicción visual en el panel de EverProp donde un lead muestra simultáneamente la etapa **Contactado** (u otra etapa posterior a Nuevo) y el badge **Sin contacto previo**.

Criterios de aceptación:
- En **Mi Día** (`AdvisorCockpit` + `commercial-queue`), un lead cuya etapa efectiva (`lead.stage` o cualquier interés en `lead.interests`) no sea `"new"` no se clasifica como `isNew` ni muestra `"Sin contacto previo"`.
- En **Balance mensual** (`AdminMonthBalanceWidget`), un lead cuya etapa efectiva no sea `"new"` no muestra `"Sin contacto previo"` aunque no tenga registros en `followUps`.
- Tests de regresión cubriendo ambos casos.

Fuera de alcance: cambios de backend/API, esquemas SQL o backfill de `leads.stage`.

## 2. Qué se implementó
- `everprop-public/src/lib/commercial-queue.ts`:
  - Se agregó el helper compartido `isUncontactedStage(lead)` (`lead.stage === "new" && !lead.interests?.some(interest => interest.status && interest.status !== "new")`).
  - `commercialQueueItem` usa `isUncontactedStage(lead) && !contacts.length` para calcular `isNew`. Así la clasificación del semáforo ("Nuevos"), el contador, la tarjeta de foco, la guía del día (`AdvisorDayGuide`) y el badge de la tarjeta (`"Sin contacto previo"` vs `"Al día"`) permanecen sincronizados.
- `everprop-public/src/components/admin/advisor/AdminMonthBalanceWidget.tsx`:
  - Reutiliza `isUncontactedStage(lead)` en la columna Seguimientos: cuando no hay `lastFollowUp`, muestra `"Sin contacto previo"` solo si el lead sigue sin contactar; en caso contrario muestra `"Sin seguimientos"`.
- `everprop-public/tests/commercial-queue.test.mjs` y `everprop-public/tests/mi-day-conformity.test.mjs`:
  - Tests de regresión `EVP-351` que verifican que un lead con `stage: "new"` e interés `status: "contacted"` (y sin seguimientos) no entra a `isNew`, no muestra `"Sin contacto previo"` en la tarjeta (muestra `"Al día"` y `"Etapa: Contactado"`), y que `AdminMonthBalanceWidget` condiciona el texto a `isUncontactedStage(lead)`.
- Sin cambios de esquema SQL, configuración ni variables de entorno.

## 3. Por qué esta solución
- Se centralizó el criterio en `isUncontactedStage` dentro de `commercial-queue.ts` en lugar de parchear solo la vista de `AdvisorCockpit`, manteniendo la invariante de Mi Día de que la cantidad de tarjetas con `"Sin contacto previo"` coincide exactamente con el contador del semáforo `"Nuevos"`.
- Se reutilizó el mismo helper en `AdminMonthBalanceWidget.tsx` para evitar lógica duplicada entre ambos widgets.

## 4. Cómo se verificó
Entorno: worktree limpio `wt-EVP-351` desde `origin/develop` (`cd7b5244`) con `npm ci` propio en `everprop-public/`.
- `node --test tests/commercial-queue.test.mjs tests/mi-day-conformity.test.mjs`: **27/27 passed** (0 failed).
- `npx tsc --noEmit`: **0 errores** en todo el proyecto.
- `npx eslint src/lib/commercial-queue.ts src/components/admin/advisor/AdminMonthBalanceWidget.tsx`: **0 errores** (5 warnings preexistentes en `AdminMonthBalanceWidget.tsx` fuera de las líneas tocadas; 0 en `commercial-queue.ts`).
- **Prueba en navegador (`http://127.0.0.1:3051`, `NEXT_PUBLIC_DATA_MODE=mock`, sin errores de consola ni de página):**
  - En **Mi Día (`/admin`)**: `Esteban Benítez` y `Dra. Mariana Tolaba` arrancaron en `Etapa: Nuevo` con badge `Sin contacto previo` (`Nuevos · 2`). Al cambiar `Esteban Benítez` a `Contactado` desde `/admin/leads/l1` sin registrar seguimiento (`Actividad: 0`), su tarjeta en `/admin` pasó a mostrar badge **`Al día`** + `Etapa: Contactado` (sin `Sin contacto previo`) y el contador bajó a `Nuevos · 1` (quedando solo `Dra. Mariana Tolaba`).
  - En **Balance del mes (`AdminMonthBalanceWidget`)**: con sesión de asesor, `Esteban Benítez` (etapa `Contactado`, `0 contactos`) y todos los demás leads en `Contactado` / `En Visita` / `Negociación` / `Cierre / Ganado` mostraron **`Sin seguimientos`** en lugar de `Sin contacto previo`; `Dra. Mariana Tolaba` (etapa `Nuevo`, `0 contactos`) mantuvo **`Sin contacto previo`**.
- Revisiones obligatorias: no aplican `tenant-isolation-reviewer` ni `llm-security-reviewer` (cambio puramente de presentación en frontend, sin consultas de servidor ni IA).

## 5. Pendientes y riesgos
- Push de la rama `ticket/EVP-351-badge-sin-contacto-previo` y apertura del PR hacia `develop` sujetos a autorización del usuario.
- Al abrir el PR, mover `EVP-351` a **En revisión** en Jira.
