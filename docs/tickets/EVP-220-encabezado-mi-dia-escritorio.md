# EVP-220 — Ordenar el encabezado de Mi Día en escritorio (saludo y acciones)

Rama `ticket/EVP-220-encabezado-mi-dia-escritorio` (desde `develop` en `34fadac`, con EVP-216 ya integrado) · un commit, PR abierto a `develop` para revisión · fecha 2026-12-01 (actualizado 2026-12-03) · autor: Claude (Opus 5.5), a pedido de Mauro Centurión

## 1. Qué pedía el ticket

El encabezado de Mi Día en escritorio estaba desordenado:

- "Bienvenido, Marcos Bellomo" se partía en dos líneas.
- "Balance del mes" quedaba sola en un segundo renglón.
- Había tres estilos de botón distintos.
- "Nuevo lead" estaba repetido en el encabezado y en la barra superior.
- "Mi agenda" duplicaba el acceso del menú lateral.

El objetivo era una sola fila, con una acción principal clara.

Decisiones del usuario (2026-12-01, registradas en Jira):

- Saludo "Hola, {nombre}", igual que en mobile.
- Un único botón "+ Crear".
- Sacar "Balance del mes" del encabezado.
- Prototipos antes de implementar. Se eligió la variante **H · Fila única** del canvas de Mi Día (https://claude.ai/artifact/UkHjZim3fbsb582n5gQoBB).

**Fuera de alcance:** las tarjetas del semáforo, la lista "A quién llamar", el contenido del panel de Balance y la barra superior fuera de Mi Día. Mobile (EVP-216) no cambia.

## 2. Qué se implementó

- [`AdvisorCockpit.tsx`](../../everprop-public/src/components/admin/advisor/AdvisorCockpit.tsx), encabezado:
  - El saludo pasa a "Hola, {nombre de pila}" dentro de `.day-heading-title`, con la fecha arriba.
  - A la derecha quedan solo el selector de asesor (Admin) y `QuickActionsMenu`.
  - Se quitaron los enlaces "Nuevo lead" y "Mi agenda", y el botón "Balance del mes".
  - El `+` de mobile para roles que no son asesor sigue igual.
- [`QuickActionsSheet.tsx`](../../everprop-public/src/components/admin/QuickActionsSheet.tsx): nuevo `QuickActionsMenu`, el botón "+ Crear" con menú desplegable.
  - Usa el mismo `ACTIONS` que la hoja de mobile: Nuevo lead, Registrar resultado y Agendar visita. Las dos versiones no pueden divergir.
  - Usa el `DropdownMenu` de Base UI que ya existía, y los ítems son `Link` reales (`render`).
  - Al final, separado y **solo para Admin** (`user.role === "ADMIN"`), está "Ver estadísticas", un enlace a `/admin/estadisticas`. Por decisión del usuario (2026-12-03), reemplaza a "Balance del mes". Los asesores no lo ven.
  - El balance del mes sigue accesible desde el `+` de mobile (EVP-216). Ese menú no cambió.
- [`AdminNavbar.tsx`](../../everprop-public/src/components/admin/AdminNavbar.tsx): "+ Lead" de la barra superior se oculta en `/admin`. En las demás pantallas sigue, igual que "+ Activo".
- [`admin-design.css`](../../everprop-public/src/app/admin-design.css):
  - Bloque final "EVP-220" (desde 768 px): la fila se arma con flex y el título lleva "…" si no entra.
  - Si el panel es muy angosto, las acciones bajan juntas.
  - Estilos del menú.
  - Se borraron las dos reglas que pintaban de azul el primer enlace secundario y subrayaban el botón de Balance, porque ya no tienen a qué aplicarse.
- [`mi-day-conformity.test.mjs`](../../everprop-public/tests/mi-day-conformity.test.mjs):
  - El saludo esperado pasa a ser "Hola, Nombre".
  - Test nuevo: el encabezado tiene exactamente un `QuickActionsMenu` y ningún enlace a `/admin/agenda` ni a `/admin/leads/new`.

Sin cambios de API, esquema, variables ni dependencias.

## 3. Por qué esta solución

- **Reutilización:** las acciones (`ACTIONS`), el `DropdownMenu` del proyecto y la clase `mi-day-primary` para el botón principal. En tema claro, ese botón se vuelve negro como los demás primarios.
- **Menú desplegable y no la hoja inferior:** en escritorio, la hoja ocuparía todo el ancho de la pantalla. El menú se abre bajo el botón, se cierra con Esc y devuelve el foco (Base UI).
- **"Ver estadísticas" en lugar de "Balance del mes":** lo pidió el usuario. Enlaza a la pantalla que ya existe, sin crear otra.
  - Se muestra solo con rol Admin, igual que el selector de asesor del mismo encabezado.
  - La pantalla mantiene su propio control de acceso: en API, solo `TENANT_ADMIN` y `SALES_MANAGER`. El menú solo decide si se muestra el atajo; no otorga permisos.
  - En escritorio, el panel de balance queda sin acceso. Se sigue abriendo desde el `+` de mobile.

## 4. Cómo se verificó

Entorno: Windows, worktree `wt-EVP-220`, con `node_modules` enlazado por junction al checkout principal.

- `npx tsc --noEmit`: código 0.
- `npx eslint` en los 3 componentes tocados: 0 errores. Las 6 advertencias ya existían.
- `node --test --experimental-test-isolation=none tests/mi-day-conformity.test.mjs tests/commercial-queue.test.mjs tests/advisor-day-guide.test.mjs`: **30/30**.
- `git diff --check`: sin errores.
- **Navegador:** `next dev --webpack` en modo mock, puerto 3230.
  - **Admin a 1440 px, oscuro:** una fila de 69 px de alto. "Hola, Marcos" a la izquierda; Asesor y "+ Crear" a la derecha. En la barra superior no aparece "+ Lead"; "+ Activo" sigue.
  - **Admin a 1024 px:** una fila.
    - El menú muestra los 4 ítems, y los tres primeros son enlaces a `/admin/leads/new`, `/admin/leads` y `/admin/agenda`.
    - Esc cierra el menú y el foco vuelve a "Crear".
    - "Ver estadísticas" (último ítem) lleva a `/admin/estadisticas`.
  - **Asesor (Lucas) a 1024 px:** el menú muestra solo las 3 acciones, sin "Ver estadísticas". El test de conformidad también lo comprueba (`showStats === false` para asesor).
  - **Admin a 800 px, claro:** una fila, con el botón principal en negro.
  - **Asesor a 1024 px con texto Grande:** una fila, "Hola, Lucas" y solo "+ Crear". Sin scroll horizontal.
  - **Mobile a 375 px:** igual que EVP-216. El saludo está en la barra, el selector va en pastilla con el + al lado, y el menú de escritorio no se muestra.
- `npx next build --webpack` (2026-12-03): código 0.
- **Sin verificar:**
  - Lector de pantalla real.
  - Modo API en staging.

## 5. Pendientes y riesgos

- En escritorio, el balance del mes ya no tiene acceso; queda solo en mobile. Si hace falta, se agrega en un ticket aparte.
- `SALES_MANAGER` puede entrar a Estadísticas, pero no ve el atajo, porque el menú muestra el enlace solo con `role === "ADMIN"`, como se pidió.
- La barra inferior para Admin en mobile es EVP-219.
- El commit, el push y el PR a `develop` se hicieron con autorización expresa del usuario (2026-12-03). El merge queda a cargo del usuario.
- No incluye despliegue. Para pasar a producción hace falta un PR aparte a `main`, y antes verificar los accesos de producción: forwards SQL pendientes (`schema_versions`), dominios, CORS/R2, hosts/Sanctum/cookies y proveedores. Este cambio no agrega forwards ni variables.
