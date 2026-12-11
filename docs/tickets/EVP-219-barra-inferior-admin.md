# EVP-219 — Barra inferior de navegación para Admin en mobile

Rama `ticket/EVP-219-barra-inferior-admin` (desde `origin/develop`) · fecha 2026-12-11

## 1. Qué pedía el ticket

Extender la barra inferior de navegación mobile (`.advisor-dock`, implementada para asesores en `EVP-216`) al rol `ADMIN`, manteniendo el mismo patrón visual y de accesibilidad por debajo de `768 px`, sin aparecer en escritorio y sin modificar los roles `ADVISOR` ni `ENGINEER`.

Decisiones del usuario (2026-12-11):
1. Los 5 accesos de la barra inferior para `ADMIN` son: **Mi Día · Leads · `+` · Activos · Agenda** (sin *Conversaciones*, porque el módulo de IA no llega a `main`).
2. En la hoja de acciones del `+` para `ADMIN`, reemplazar **Balance del mes** por **Ver estadísticas** (`/admin/estadisticas`).
3. Descartar por completo el rol **Ingeniería**.

## 2. Qué se implementó

- [`AdminNavbar.tsx`](../../everprop-public/src/components/admin/AdminNavbar.tsx):
  - La barra inferior `.advisor-dock` ahora se renderiza para `isAdvisor || isAdmin`.
  - Para `isAdmin`, el cuarto acceso enlaza a **Activos** (`/admin/properties`) con `aria-current="page"` en `/admin/properties*` y el `+` pasa `showStats={true}` a `QuickActionsSheet`.
  - `isAdvisor` conserva **Mensajes** (`/admin/conversaciones`) y `showStats={false}`. `isEngineer` y otros roles no reciben barra inferior.
- [`QuickActionsSheet.tsx`](../../everprop-public/src/components/admin/QuickActionsSheet.tsx):
  - Suma la prop opcional `showStats = false`. Cuando es `true`, muestra el enlace **Ver estadísticas** (`/admin/estadisticas`) en lugar del botón **Balance del mes**.
- [`MainLayout.tsx`](../../everprop-public/src/components/admin/MainLayout.tsx):
  - Extiende la clase `advisor-mobile-shell` también a `currentUser.role === "ADMIN"` para que en mobile aplique el `padding-bottom` con `safe-area-inset-bottom`, el `--toast-offset-bottom` y el posicionamiento de `.lead-record-actions` por encima de la barra.
- [`AdvisorCockpit.tsx`](../../everprop-public/src/components/admin/advisor/AdvisorCockpit.tsx):
  - Oculta el botón `.day-quick-trigger` del encabezado de Mi Día para `ADMIN` (igual que para `ADVISOR`), porque su `+` ahora vive en la barra inferior.
- [`admin-design.css`](../../everprop-public/src/app/admin-design.css):
  - Ajusta el selector `.quick-actions-list .quick-actions-secondary` con `border-radius: 0` para que el enlace **Ver estadísticas** mantenga exactamente el mismo estilo que el botón **Balance del mes**.
- [`mi-day-conformity.test.mjs`](../../everprop-public/tests/mi-day-conformity.test.mjs):
  - Agrega tests unitarios para `QuickActionsSheet` (`showStats`), `AdminNavbar` (barra de 5 ítems para `ADMIN` con `Activos` y sin `Conversaciones`, conservación de `ADVISOR`, exclusión de `ENGINEER`) y `AdvisorCockpit` (sin `.day-quick-trigger` en el encabezado para `ADMIN`).

Sin cambios de API, esquema SQL, variables ni dependencias.

## 3. Cómo se verificó

- `node --test --experimental-test-isolation=none tests/mi-day-conformity.test.mjs tests/commercial-queue.test.mjs tests/advisor-day-guide.test.mjs`: **35/35** correctos.
- `npx tsc --noEmit`: código 0.
- `npx eslint src/components/admin/AdminNavbar.tsx src/components/admin/QuickActionsSheet.tsx src/components/admin/MainLayout.tsx src/components/admin/advisor/AdvisorCockpit.tsx`: 0 errores (6 advertencias previas).
- **Navegador (`next dev --webpack` en modo mock, `http://localhost:3219`)**:
  - **Admin a `375×812` (Oscuro, Claro y texto Grande)**: barra inferior visible (`351×76 px`) con `Mi Día · Leads · + · Activos · Agenda` (sin `Mensajes`), sin `+` en el encabezado de Mi Día, `aria-current="page"` correcto en `/admin`, `/admin/properties` y `/admin/agenda`, y sin scroll horizontal. Al abrir `+`, la hoja muestra **Ver estadísticas** (sin **Balance del mes**) y navega a `/admin/estadisticas`.
  - **Asesor a `375×812`**: conserva `Mi Día · Leads · + · Mensajes · Agenda` y el `+` sigue mostrando **Balance del mes**.
  - **Admin en escritorio `1280×800`**: la barra inferior queda oculta.
  - **Nota visual ajena al ticket**: en escritorio `1280×800` con el menú lateral abierto, en la primera fila de "A quién llamar" los botones de acción se superponen con el texto/etiqueta del lead (preexistente).

## 4. Pendientes y próximos pasos

- Push de la rama y apertura del PR pendientes de autorización expresa del usuario.
