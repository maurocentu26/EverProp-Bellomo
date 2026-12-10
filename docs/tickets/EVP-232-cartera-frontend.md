# EVP-232 — Cartera de clientes: sección "Cartera", acciones en la ficha, indicador y ajustes de la regla (frontend)

Rama `ticket/EVP-232-cartera-frontend` (desde `develop` en `b1d997a`) · commits `17af0cc` (código, tests e informe) y el de esta cabecera · sin push ni PR · fecha 2026-12-10 · autor: Claude (Opus 5.5), a pedido de Mauro Centurión

## 1. Qué pedía el ticket

En la reunión del 03/12/2026, Pedro Bellomo pidió una **sección de cartera aparte**. Ahí cada asesor gestiona los clientes que protege para asegurar su comisión, y Administración ve las carteras de todos. Los asesores pidieron una leyenda visible para saber si un cliente está en cartera.

Criterios de aceptación (Jira):

1. **Menú:** entrada "Cartera". El asesor ve solo la suya; `TENANT_ADMIN` y `SALES_MANAGER` ven todas, con filtro y total por asesor. Cada cliente muestra nombre, proyectos, último seguimiento, seguimientos en el período, vencimiento y estado.
2. **"Agregar a cartera" en la ficha:** si no cumple la condición, el botón queda deshabilitado y explica por qué.
3. **"Renovar" y "Dar de baja":** en la ficha y en la sección. "Renovar" abre el registro de un seguimiento. "Dar de baja" lo pueden usar el titular, un admin o un gerente.
4. **Indicador "En cartera de X · vence dd/mm":** en el encabezado de la ficha, la tabla y las tarjetas de leads, Mi Día y el aviso de duplicado.
5. **Ajustes > Cartera de clientes:** solo admin y gerente. Configura N (seguimientos), D (días hábiles de la ventana) y P (días hábiles de protección), con la regla explicada. Por defecto: 2, 10 y 10.
6. **Valores configurados:** los textos usan esos valores, nunca números fijos.
7. **Mobile:** áreas táctiles de 44 px y sin texto cortado.

Decisiones del usuario (2026-12-09):

- Por defecto, 2 seguimientos en 10 días hábiles, ajustable por un administrador.
- Si se reasigna el lead, la cartera pasa al nuevo asesor.

El contrato de API v1 está publicado en EVP-157 y EVP-232. Ese back todavía no existe: todo el front se probó en modo mock.

**Fuera de alcance:**

- Los avisos de vencimiento.
- La vista de cartera en Estadísticas (EVP-159 / EVP-208).
- El back (EVP-157 y relacionados).

## 2. Qué se implementó

Todo está en `everprop-public/`.

**API y datos de ejemplo**

- [`src/lib/portfolio-api.ts`](../../everprop-public/src/lib/portfolio-api.ts) (nuevo): tipos del contrato y todas las llamadas.
  - `loadPortfolio` ([:35](../../everprop-public/src/lib/portfolio-api.ts:35)): `GET /api/v1/admin/portfolio?status=&page=&advisor=`.
  - `loadLeadPortfolio`, `addLeadToPortfolio` y `removeLeadFromPortfolio` ([:97-117](../../everprop-public/src/lib/portfolio-api.ts:97)): `GET`, `POST` y `DELETE` de `/api/v1/admin/leads/{id}/portfolio`, con el id codificado. El `POST` va sin body y con el header `Idempotency-Key`.
  - `loadPortfolioSettings` y `savePortfolioSettings` ([:59-67](../../everprop-public/src/lib/portfolio-api.ts:59)): `GET` y `PUT /api/v1/admin/portfolio-settings`. Los rangos están en `PORTFOLIO_SETTING_LIMITS`.
  - `portfolioAccess` y `canEditPortfolioSettings` ([:70-80](../../everprop-public/src/lib/portfolio-api.ts:70)) deciden qué se muestra según el rol. Son solo de UI: los permisos reales los aplica la API.
  - `keepsIdempotencyKey` ([:106](../../everprop-public/src/lib/portfolio-api.ts:106)) decide cuándo un reintento reusa la clave. Ver la sección 3.
  - Textos:
    - `portfolioEligibilityText` arma el motivo con los N y D que devuelve la API.
    - `portfolioBadgeText` arma "En cartera de X · vence dd/mm", "· por vencer el dd/mm" o "Cartera caída el dd/mm".
    - `portfolioExpiryText` arma el vencimiento de la tabla.
    - Las fechas van en hora de Argentina y en formato dd/mm.
  - En modo mock, cada función responde desde los datos de ejemplo. En modo API no envía tenant, actor, holder ni seguimientos.
- [`src/data/portfolio-sample.ts`](../../everprop-public/src/data/portfolio-sample.ts) (nuevo): cartera de ejemplo con los asesores mock Lucas y Valentina.
  - Cubre los tres estados y la regla en días hábiles.
  - Imita las reglas del contrato:
    - La renovación cuenta desde el último seguimiento.
    - Una entrada caída no se renueva: hay que volver a agregarla.
    - Si se reasigna el lead, la cartera pasa al nuevo asesor.
    - Solo agrega el asesor asignado. Da de baja el titular o quien ve el equipo.
  - La regla de ajustes se puede editar y se aplica en el momento.
  - Vive en memoria (`ponytail:`): se reinicia al recargar.
- [`src/lib/everprop-api.ts`](../../everprop-public/src/lib/everprop-api.ts) y [`src/data/admin-sample.ts`](../../everprop-public/src/data/admin-sample.ts): el lead suma el campo `portfolio` que el back embebe según el contrato. `mapLead` lo copia.

**Pantallas**

- Sección [`src/app/admin/cartera/page.tsx`](../../everprop-public/src/app/admin/cartera/page.tsx) (nueva):
  - Filtros "Protegidos", "Por vencer" y "Caídos". Selector de asesor solo para quien ve el equipo.
  - KPIs, tabla "Por asesor" y la tabla de clientes con todas las columnas del criterio 1. En mobile la tabla se ve como tarjetas.
  - "Ver más" pagina. Si el filtro cambia mientras carga, descarta la página vieja.
  - Plegable "Cómo funciona la cartera".
  - En cada cliente protegido, si el usuario es el titular, un admin o un gerente (no `READ_ONLY`):
    - **Renovar:** lleva a la ficha con `?renovar=1`.
    - **Dar de baja:** pide confirmación y recarga la lista.
  - Las acciones van debajo de la etiqueta de estado. Una octava columna no entraba junto al menú lateral.
- Menú, en [`src/components/sidebar/navigation.ts`](../../everprop-public/src/components/sidebar/navigation.ts): "Mi Cartera" en Mi Gestión (asesor) y "Cartera" en Comercializadora.
- Panel de la ficha, en [`src/components/admin/LeadPortfolioPanel.tsx`](../../everprop-public/src/components/admin/LeadPortfolioPanel.tsx) (nuevo). Está montado en [`LeadDetailView.tsx`](../../everprop-public/src/components/admin/LeadDetailView.tsx), después de "Próximo paso".
  - Muestra el estado y el motivo, por ejemplo "Falta 1 seguimiento en los últimos 10 días hábiles para agregarlo.".
  - "Agregar a cartera" queda deshabilitado mientras el lead no cumple, con el motivo enlazado por `aria-describedby`.
  - "Renovar" abre el registro de seguimiento que ya tiene la ficha. "Dar de baja" pide confirmación.
  - Avisa al encabezado para actualizar el indicador.
- La página de la ficha, [`src/app/admin/leads/[id]/page.tsx`](../../everprop-public/src/app/admin/leads/[id]/page.tsx), lee `searchParams.renovar` y le pasa `openFollowUp` a `LeadDetailView`. Ese valor arranca el estado del editor de seguimiento.
- Indicador [`src/components/admin/LeadPortfolioBadge.tsx`](../../everprop-public/src/components/admin/LeadPortfolioBadge.tsx) (nuevo): pastilla verde, amarilla o gris. El estado se lee también en el texto, no solo en el color.
  - Encabezado de la ficha.
  - [`LeadTable.tsx`](../../everprop-public/src/components/admin/LeadTable.tsx), en las filas de mobile y de escritorio.
  - [`CardLead.tsx`](../../everprop-public/src/components/admin/CardLead.tsx), a través de [`KanbanCard.tsx`](../../everprop-public/src/components/admin/kanban/KanbanCard.tsx) y [`LeadKanban.tsx`](../../everprop-public/src/components/admin/LeadKanban.tsx).
  - Mi Día, en [`AdvisorCockpit.tsx`](../../everprop-public/src/components/admin/advisor/AdvisorCockpit.tsx).
  - Aviso de duplicado de [`NewLeadForm.tsx`](../../everprop-public/src/components/admin/NewLeadForm.tsx), que antepone el texto del indicador.
- Ajustes, en [`src/components/admin/PortfolioSettings.tsx`](../../everprop-public/src/components/admin/PortfolioSettings.tsx) (nuevo). Está montado en [`settings/page.tsx`](../../everprop-public/src/app/admin/settings/page.tsx).
  - Tres campos numéricos con rango y validación en el momento.
  - La regla explicada con los valores que se están cargando.
  - Usa la confirmación con valor anterior y nuevo que ya usa el horario de atención (`SettingsConfirmation`).
  - Muestra mensajes para 422 y 403.
  - Para cualquier otro rol la sección no se muestra.
- Estilos en [`admin-design.css`](../../everprop-public/src/app/admin-design.css): KPIs en 3 columnas, tabla con ancho fijo, títulos con corte por guion y acciones en fila.

**Tests**

- [`tests/portfolio.test.mjs`](../../everprop-public/tests/portfolio.test.mjs) (nuevo, 11 tests, `npm run test:portfolio`).
- [`tests/mi-day-conformity.test.mjs`](../../everprop-public/tests/mi-day-conformity.test.mjs): se agregaron los dos módulos nuevos al mapa de módulos simulados.

Sin cambios de esquema, variables de entorno ni dependencias.

## 3. Por qué esta solución

- **Reutilización:**
  - `apiFetch` (XSRF y timeout).
  - Los estilos `stats-*` de Estadísticas para la sección.
  - El editor de seguimiento de la ficha para "Renovar": renovar es registrar un seguimiento, y ese registro ya existe.
  - `SettingsConfirmation` y el patrón de `BusinessHoursSettings` para Ajustes.
  - El `Dialog` del proyecto.
- **"Renovar" desde la sección lleva a la ficha:** no se duplica el editor de seguimiento, que depende del lead completo, el historial y su guardado.
- **El indicador viene embebido en el lead:** no se hace una llamada por fila. Lo agrega el contrato de EVP-157.
- **Clave de idempotencia:** es una por lead y por clic. Se reusa solo si el primer intento pudo llegar al servidor (red, timeout, 408, 429, 5xx). Si el error es definitivo (403, 409, 422), el siguiente intento usa una clave nueva. Así, una respuesta de error repetida por el back no traba un agregado válido después de un seguimiento nuevo. Lo marcó la revisión.
- **Simplificaciones deliberadas (`ponytail:`):**
  - La cartera de ejemplo vive en memoria y se reinicia al recargar.
  - Los datos de ejemplo se importan de forma estática, para que los indicadores de las listas se dibujen sin esperar. Entran al bundle de producción como ya pasa con `admin-sample`, con nombres ficticios. Mejora posible: importarlos de forma dinámica solo en modo mock.
- **Alternativa descartada:** una columna "Acciones" aparte en la tabla. Junto al menú lateral cortaba los títulos y la etiqueta de estado.

## 4. Cómo se verificó

Entorno: Windows, worktree `EverProp-Bellomo-EVP-232`, `next dev` en modo mock (`NEXT_PUBLIC_DATA_MODE=mock`) en el puerto 3232, 2026-12-09 y 2026-12-10.

- `npm run test:portfolio`: **11/11**. Cubre:
  - Las llamadas exactas a cada endpoint: query, método, id codificado, `Idempotency-Key` y body del `PUT`.
  - El acceso por rol.
  - Los textos con N y D configurados.
  - El flujo de ejemplo completo: agregar, faltante, no es tuyo, admin no agrega pero da de baja, cerrado, sin asignar, reasignación, renovación, caída y baja.
  - Cuándo se conserva la clave de idempotencia.
  - Que cada pantalla monte el indicador.
  - Los ajustes: API, roles, rangos y que la regla nueva se aplique.
- Suite completa (`node --test tests/*.test.mjs`): **247/251**. Los 4 que fallan son de otros módulos y ya fallaban antes de este ticket:
  - La traza del asistente.
  - La revisión de cobranzas de EVP-72.
  - Dos tests del espacio de Conversaciones.

  No se compararon contra `develop` en este entorno.
- `npm run lint`: 0 errores. Las 134 advertencias ya existían.
- `npx tsc --noEmit`: sin errores.
- `npm run build`: compila.
- **Navegador**, con datos de ejemplo:
  - **Sección:**
    - Admin: equipo, filtro por asesor y tabla por asesor.
    - Lucas: solo su cartera, en escritorio y a 375 px, sin desborde horizontal.
    - "Dar de baja" de Romina: confirmación, aviso "Romina Gutiérrez se dio de baja de la cartera." y lista actualizada.
    - "Renovar" de Facundo: abre la ficha `l6` con "Registrar seguimiento" abierto.
    - Botones de 52 px en mobile.
  - **Ficha:**
    - Agregar con un lead elegible.
    - Botón deshabilitado con el motivo de "Falta 1 seguimiento".
    - "Solo el asesor asignado…" para otro asesor.
    - "Renovar": el vencimiento pasó del 11/12 al 24/12.
    - "Dar de baja".
    - El indicador del encabezado se actualiza al momento.
  - **Indicador:** en Mi Día, la lista de leads y el encabezado de la ficha, con los tres estados.
  - **Ajustes:**
    - Sofía (rol sin permiso) no ve la sección; Marcos sí.
    - Un 0 marca el campo como inválido.
    - Cambio de 2 a 3 seguimientos con confirmación. Después, la ficha de Esteban (2 seguimientos) dice "Falta 1 seguimiento en los últimos 10 días hábiles para agregarlo.".
    - A 375 px los campos van uno debajo del otro.
- **Revisión `tenant-isolation-reviewer` (2026-12-10):** sin bloqueantes en el front. Verificó que en modo API no viajan tenant, actor, holder ni seguimientos, que los ids van codificados y que no hay caché compartida con datos reales. Hallazgos y qué se hizo:
  - **Importante:** la clave de idempotencia sobrevivía a errores definitivos. Corregido, con test.
  - **Importante, depende del back:** el aviso de duplicado puede mostrar la cartera de otro. Pasa a requisito del back (sección 5).
  - **Menor:** en mock, un admin podía agregar a la cartera de otro, lo que contradice el contrato. Corregido, con test.
  - **Menor:** "Ver más" podía mezclar páginas de dos filtros. Corregido.
  - **Menor:** el enlace al lead iba sin `encodeURIComponent`. Corregido.
  - **Menor:** los datos de ejemplo entran al bundle de producción. Se deja con un comentario `ponytail:` (ver la sección 3).
- **Sin verificar:**
  - Modo API: el back no existe.
  - El tablero kanban: hoy ningún rol lo muestra, así que el indicador en las tarjetas está cubierto solo por test.
  - El aviso de duplicado en pantalla: solo aparece con la API real; está cubierto por test.
  - Lector de pantalla real.

## 5. Pendientes y riesgos

- **Depende de EVP-157.** El front es seguro solo si el back aplica estas reglas. Los ocultamientos por rol del cliente son solo de UI.
  1. **Origen de los datos:** tenant y actor salen siempre del servidor. `tenant_id`, `holder_id`, `actor_id`, `agent_id` y seguimientos en el body: 422.
  2. **`GET /portfolio`:**
     - Para `SALES_ADVISOR`, forzar sus propios datos, ignorar `advisor` y devolver `meta.by_advisor: null`.
     - Un `advisor` de otro tenant no devuelve datos.
     - `ROTATOR`: 403.
     - Todas las queries y joins filtran `tenant_id`.
  3. **`/leads/{id}/portfolio`:**
     - Un lead de otro tenant: 404.
     - El `POST` solo lo hace el asesor asignado, con la elegibilidad recalculada en el servidor.
     - `can_remove` sale del mismo predicado que autoriza el `DELETE`.
  4. **Idempotencia:**
     - `UNIQUE(tenant_id, operación, idempotency_key)`, con el hash de `lead_id` y actor.
     - La misma clave con otro lead: 409.
     - Una sola entrada activa por `(tenant_id, lead_id)`.
  5. **`portfolio-settings`:** solo `TENANT_ADMIN` y `SALES_MANAGER`, con enteros estrictos y por tenant.
  6. **`portfolio` embebido:** solo en leads visibles para el actor, sin datos de contacto del titular.
  7. **Dedupe de `POST /leads`:** filtrar `tenant_id`. Si el lead existente no es visible para el actor, responder lo mínimo (aviso y `portfolio` reducido).
  8. **Tests negativos en MySQL:**
     - Mismo teléfono o email en dos tenants.
     - Id de lead de otro tenant.
     - Asesor pasando el `advisor` de un compañero.
     - Asesor no asignado haciendo `POST`.
     - `PUT` de ajustes como `READ_ONLY` o `SALES_ADVISOR`.
     - Misma clave con otro lead.
- **Decisión abierta para el back:** ¿cambiar la regla en Ajustes recalcula los vencimientos de las carteras ya vigentes, o aplica solo a los próximos seguimientos? El contrato no lo dice, y el texto de Ajustes no promete ninguna de las dos cosas.
- **Decisión abierta de producto:** EVP-208 usa "cartera activa" con otro significado en Estadísticas. Conviene unificar el término.
- **Detalle menor:** al cerrar el registro de seguimiento abierto desde "Renovar", la URL conserva `?renovar=1`. Si se recarga la página, el registro se vuelve a abrir.
- **Integración:** `origin/develop` avanzó desde la base de la rama (`b1d997a`). Antes del PR conviene traer `develop` y repetir tests y build.
- **Falta autorización:** los commits se hicieron con autorización del usuario (2026-12-10). El push y el PR a `develop` necesitan otra autorización expresa. No incluye despliegue. Para pasar a producción hace falta un PR aparte a `main` y verificar antes los accesos de producción: forwards SQL pendientes (`schema_versions`), dominios, CORS/R2, hosts/Sanctum/cookies y proveedores. Este cambio no agrega forwards ni variables; los del back de EVP-157 sí.
