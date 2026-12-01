# EVP-216 — Mi Día mobile: semáforo en carrusel, botón + de acciones y menú de cuenta

Rama `ticket/EVP-216-mi-dia-mobile-carrusel` (desde `develop` en `ced12db`) · un commit `feat(EVP-216)` (SHA en el PR) · fecha 2026-11-26, segunda ronda 2026-12-01 · autor: Claude (Opus 5.5), a pedido de Mauro Centurión

## 1. Qué pedía el ticket

En teléfonos, el primer pantallazo de Mi Día estaba sobrecargado. Tenía un saludo de dos líneas, el selector de asesor, 3 botones en el encabezado y 4 tarjetas grandes del semáforo con fondos de color llenos. La primera persona para llamar no aparecía sin hacer scroll, y la barra superior tenía 6 controles.

Se pidió, solo por debajo de 768 px y sin cambiar el escritorio:

- **Semáforo en carrusel** (artboard B del prototipo): 4 pestañas con su cantidad y una tarjeta por luz con la próxima persona, Llamar y WhatsApp. Pestañas y carrusel van sincronizados. Arranca en la primera luz con contactos. La lista de abajo continúa la luz activa.
- **Botón +** (artboard C): Nuevo lead, Registrar resultado, Agendar visita y Balance del mes. Sale del encabezado. La barra inferior pasa a ser Mi Día · Leads · + · Mensajes · Agenda, y vuelve el ☰ para asesores.
- **Menú de cuenta** (artboard D): el avatar abre tema, tamaño de texto, sonido, configuración y cerrar sesión. Tema y texto salen de la barra en mobile.

Prototipo: https://claude.ai/artifact/UkHjZim3fbsb582n5gQoBB (privado; se comparte desde su menú Share).

Decisiones del usuario sobre las preguntas abiertas del ticket:
- "Registrar resultado" lleva a `/admin/leads`.
- El menú de cuenta aplica a todos los roles.
- "Agendar visita" enlaza a `/admin/agenda`.

**Fuera de alcance:** API, reglas de la cola comercial y escritorio.

## 2. Qué se implementó

- [`AdvisorCockpit.tsx`](../../everprop-public/src/components/admin/advisor/AdvisorCockpit.tsx)
  - **Estado del carrusel**: es el filtro que ya existía (`activeQueueFilter`), sin estado nuevo. Pestaña, tarjeta y lista comparten el mismo snapshot de `commercialQueueGroups`.
  - **Pestañas**: los 4 botones de `.day-traffic` se reutilizan como pestañas y suman un rótulo corto (`<small>`) que solo se ve en teléfonos.
  - **Carrusel** `#day-focus-track`: una tarjeta por luz, en el orden `FOCUS_ORDER` (Vencidos, Para hoy, Nuevos, Citas).
    - Cada tarjeta muestra "1 de N", el nombre (enlace a la ficha), el inmueble, el motivo y las acciones.
    - Una luz vacía muestra su mensaje y no tiene botones.
    - La tarjeta de Citas toma la primera visita de hoy; si el lead no está cargado, ofrece "Ver en la agenda".
  - **Sincronización**: un efecto ubica la tarjeta de la luz activa. Deslizar actualiza la luz cuando el scroll se asienta (120 ms). Mientras dura un desplazamiento programático (700 ms), las tarjetas intermedias no se toman como elección. La primera ubicación es instantánea.
  - **Arranque en mobile**: sin chip "Todos", la vista abre en la primera luz con contactos.
  - **Datos compartidos**: el inmueble, el texto de WhatsApp y el teléfono salen de un único `contactFor()`, y las acciones de un único `contactActions()`. Filas y tarjetas no pueden divergir.
  - **Lista de abajo**: el título pasa a "Después en {luz}" y la primera fila se oculta, porque ya es la de la tarjeta. Con un solo contacto, sugiere pasar a otra luz. Con cero, la sección se oculta.
  - **Encabezado en mobile**: Nuevo lead, Mi agenda y Balance se ocultan (`day-desktop-only`). Para roles que no son asesor aparece el mismo menú + junto al selector de asesor.
  - **Balance del mes**: se abre con el evento `everprop:month-balance` o con `#balance` al entrar a Mi Día desde otra pantalla.
- [`QuickActionsSheet.tsx`](../../everprop-public/src/components/admin/QuickActionsSheet.tsx) (nuevo): hoja inferior sobre el `Sheet` de Base UI que ya existía.
- [`AdminAccountMenu.tsx`](../../everprop-public/src/components/admin/AdminAccountMenu.tsx) (nuevo): popover del avatar con nombre y rol, tema Claro/Oscuro (`useTheme`), tamaño de texto, sonido de avisos, Configuración y Cerrar sesión (`useAuth().logout`).
- [`PanelTextSize.tsx`](../../everprop-public/src/components/theme/PanelTextSize.tsx): el contenido del popover pasa a `PanelTextSizeOptions`, que reutilizan el botón de la barra y el menú de cuenta. Sin cambio de comportamiento.
- [`AdminNavbar.tsx`](../../everprop-public/src/components/admin/AdminNavbar.tsx)
  - El avatar ahora es `AdminAccountMenu` (antes era un `div role="img"`).
  - Tema y tamaño de texto se ocultan por debajo de `md`.
  - El ☰ vuelve a mostrarse para asesores (se quitó `advisor-top-menu`).
  - La barra inferior del asesor queda así: Mi Día · Leads · + · Mensajes · Agenda.
- [`admin-design.css`](../../everprop-public/src/app/admin-design.css)
  - Barra inferior de 5 columnas.
  - Bloque final "EVP-216" con pestañas, carrusel con scroll-snap, hoja, menú y botón +. Todo va dentro de `@media (width < 768px)`, salvo estilos de componentes que solo existen en mobile o en popovers.
- [`mi-day-conformity.test.mjs`](../../everprop-public/tests/mi-day-conformity.test.mjs)
  - La expectativa 2×2 en teléfono pasa a ser una fila de 4 con carrusel con snap.
  - Test nuevo: una tarjeta por luz en orden, la primera persona de cada grupo, "1 de N", y estado vacío sin acciones.

**Segunda ronda (variante G del prototipo, elegida por el usuario el 2026-12-01).** Las tarjetas resultaban grandes y el saludo no convencía:

- **Saludo en la barra**: en Mi Día (`/admin`) y por debajo de `md`, la barra muestra "Hola, {nombre}" y la fecha en lugar del campo de búsqueda, que queda como ícono. En mobile se oculta el bloque "Bienvenido" del contenido; escritorio lo conserva.
- **Pestañas**: mini fichas de 58 px separadas, con el número sobre la etiqueta.
- **Tarjeta compacta (~87 px medida)**: iniciales, "Luz · 1 de N", nombre, inmueble · motivo, y un solo botón redondo de Llamar. El enlace del nombre cubre toda la tarjeta: tocarla abre la ficha del cliente, donde están WhatsApp y registrar resultado. Sin teléfono, el botón abre la ficha; en una cita sin lead cargado, la agenda.
- **Costo aceptado**: WhatsApp pasa de un toque a dos desde la tarjeta. Las filas de "Después en…" mantienen WhatsApp y Llamar.
- Test: cada tarjeta tiene exactamente un botón de llamar y ningún enlace a `wa.me`.
- **Ajuste de la barra**: la regla base de teléfonos (`admin-design.css`, `max-width: 639px`) fijaba el grupo izquierdo a `flex: 0 0 auto` y, con el saludo, empujaba el avatar ~10 px fuera de pantalla. Con saludo, ese grupo ahora se encoge. Buscar y Notificaciones quedan como íconos sin caja: lleva `!important` porque el tema oscuro fuerza `bg-white` y `border-slate` con `!important`. Los botones mantienen 44 px de área táctil, con 4 px entre ellos. Medido a 375 px como asesor y admin: la fecha entra completa y no hay scroll horizontal. Las fechas más largas ("Miércoles, 30 de septiembre") se cortan con "…".

Sin cambios de API, esquema, variables ni dependencias.

**Versión para `main` (rama `hotfix/evp-216-mi-dia-mobile`, 2026-12-01).** El usuario pidió llevar la vista mobile a producción. Es el mismo commit de develop traído con cherry-pick sobre `origin/main` (`c348f53`), con tres ajustes:

- **Barra del asesor: Mi Día · Leads · + · Agenda · Activos.** En develop, "Mensajes" lleva a `/admin/conversaciones`, que es del módulo de IA y no va a `main`. El usuario eligió Activos (`/admin/properties`) para reemplazarlo. Agenda pasa al cuarto lugar.
- **`contactFor()` usa los helpers que ya tiene main:** `interestParts` / `InterestText` para el inmueble y `cleanPhoneNumber` para el número de WhatsApp. Las filas conservan el comportamiento de producción.
- **`PanelTextSize.tsx`:** no trae `usePanelTextSize` ni la variante `showLabel`, que solo existen en develop.

Con el merge de este hotfix a `main`, el `main → develop` habitual va a chocar en los mismos archivos que el PR a develop. Se resuelve quedándose con la versión de develop, que tiene Mensajes y conserva sus helpers.

## 3. Por qué esta solución

- **Se reutilizó**: `activeQueueFilter`/`selectQueueFilter`, `commercialQueueGroups`, el `Sheet` y el `Popover` de Base UI, `useTheme`, el contexto de tamaño de texto, `useAuth().logout`, `AdminMonthBalanceWidget` y el sonido de avisos del navbar.
- **Carrusel con scroll-snap nativo**: sin dependencias. Se ubica con `scrollTo` y se lee la tarjeta más cercana al asentarse el scroll. Los timers viven en `data-*` del propio track para no agregar hooks: el test de conformidad simula `useState` por orden de llamada.
- **Alternativa descartada**: un estado propio del carrusel. Duplicaba el filtro y abría la puerta a que pestaña, tarjeta y lista mostraran cosas distintas.

**Diferencias con el ticket, deliberadas:**
- **Pestañas**: siguen siendo botones con `aria-pressed`, el patrón que ya tenía y testea el semáforo, en lugar de `role="tablist"`. Se operan con teclado y lector de pantalla igual que antes. Un `tablist` completo exige `tabpanel` y flechas; queda propuesto si se quiere.
- **Tema**: solo Claro/Oscuro. `ThemeProvider` no tiene modo "Auto" y agregarlo excede el ticket.
- **Balance del mes**: sigue disponible para todos los roles que lo veían, aunque el prototipo lo marcaba "Admin". Restringirlo quitaría una función a los asesores sin que se haya pedido.
- **"Empezar a llamar"**: sigue en la tarjeta "Esperan tu llamado", debajo de la lista. Moverlo al encabezado de la lista exige cambiar `AdvisorDayGuide`, que no estaba previsto.
- **Barra inferior**: sigue siendo solo de asesores, como antes. Para admin y otros roles, el + vive en el encabezado de Mi Día en mobile.
- **Búsqueda y chips de filtro de la lista**: se ocultan en mobile. Las pestañas reemplazan a los chips y la búsqueda global de la barra cubre la búsqueda. La vista "Todos" deja de existir en teléfonos.
- **Avatar en escritorio**: también es botón. Se ve igual que antes; ahora abre el menú.

## 4. Cómo se verificó

Entorno: Windows, worktree `wt-EVP-216`. `node_modules` está enlazado por junction al checkout principal: el `package.json` es idéntico a `develop`.

- `npx tsc --noEmit`: código 0.
- `npm run lint`: 0 errores, 134 advertencias en todo el proyecto. En los archivos tocados hay una advertencia nueva, `react-hooks/set-state-in-effect` por el arranque en la primera luz con contactos (depende de `matchMedia`). Las del navbar ya existían.
- `node --test --experimental-test-isolation=none tests/mi-day-conformity.test.mjs tests/commercial-queue.test.mjs tests/advisor-day-guide.test.mjs`: **30/30 correctos**.
- Suite completa `tests/*.test.mjs`: **236 correctos, 4 fallas previas y ajenas**:
  - Dos en `conversation-workspace.test.mjs`: `MainLayout` usa `useTheme` y el test no lo simula.
  - Una en `assistant-trace.test.mjs` (`innerHTML`).
  - Una en `collections-redesign.test.mjs`.
  - Ninguno de esos tests ni `MainLayout` cambió respecto de `develop`.
- `git diff --check`: sin errores.
- `npx next build --webpack` (2026-12-01, después de la segunda ronda): compila y genera todas las rutas. Se usó `--webpack` por el mismo motivo que en dev: Turbopack rechaza el `node_modules` enlazado de este worktree. El build por defecto con Turbopack queda para CI.
- **Segunda ronda (2026-12-01)**: tsc 0, lint sin errores, la misma suite de 30/30. En navegador a 375×812, como asesor y como admin, en oscuro y claro: tarjeta de 87 px, tocar la tarjeta abre la ficha (`/admin/leads/l1`), el botón llama (`tel:`), y la barra no tiene scroll horizontal. El escritorio sigue igual.
- **Navegador**: `next dev --webpack` en modo mock, puerto 3226. Turbopack rechaza el `node_modules` enlazado.
  - **Asesor a 375×812, oscuro**: arranca en la primera luz con contactos. Tocar pestañas mueve el carrusel y deslizar cambia la luz. Con un solo contacto aparece la sugerencia; una luz vacía muestra su mensaje sin repetirlo abajo. La barra inferior queda Mi Día · Leads · + · Mensajes · Agenda.
  - **Hoja del +**: Esc la cierra y el foco vuelve al +. "Balance del mes" abre el balance.
  - **Menú de cuenta**: cambia a Claro y a Grande; ambos se restauraron después. Cerrar sesión funciona.
  - **Claro + Grande**: la tarjeta completa con sus botones y el inicio de "Después en…" entran sobre la barra inferior.
  - **Admin a 375×812**: pastilla de asesor con + al lado, carrusel en "Nuevos · 1 de 2" y la lista sigue con la segunda persona. La hoja tiene las 4 acciones.
  - **Escritorio (~800 px de panel)**: sin carrusel, con las 4 tarjetas grandes, los botones del encabezado, los filtros y los botones de tema y texto.
- **Sin verificar**:
  - Un iPhone real con gesto táctil (se probó con rueda horizontal y clics) y el safe-area.
  - Un lector de pantalla real.
  - `npm run build` con Turbopack (sí se corrió con `--webpack`).
  - Datos del modo API en staging.

## 5. Pendientes y riesgos

- **Revisión manual**: deslizar con el dedo en iOS/Android. Mirar en especial el asentamiento del scroll-snap y el bloqueo de 700 ms después de tocar una pestaña.
- **Posibles tickets aparte**:
  - Pestañas con `role="tablist"` completo.
  - Modo de tema "Auto".
  - "Empezar a llamar" en el encabezado de la lista.
  - Barra inferior para admin.
- Las 4 fallas previas de la suite (simulación de `useTheme` en `conversation-workspace` y los tests de traza y cobranzas) siguen pendientes en otro ticket.
- **WhatsApp desde la tarjeta** pasa de uno a dos toques (variante G, elegida por el usuario). Si los asesores lo extrañan, se puede sumar como segundo botón redondo.
- El commit y el PR se hicieron con autorización expresa del usuario (2026-12-01). Merge y despliegue no están autorizados.
