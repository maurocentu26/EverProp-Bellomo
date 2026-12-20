# EVP-319 — Estandarizar y rediseñar layout responsive de la ficha de Lead (desktop, mobile e íconos)

Rama `ticket/EVP-319-ficha-lead-responsive` · base `origin/develop` · fecha 2026-12-20 · autor (agente Antigravity + Mauro Centurión)

## 1. Qué pedía el ticket
Aplicar a la ficha de Lead (`LeadDetailView`) el mismo sistema de tamaños, tokens semánticos (`panel-tokens.css`) y Container Queries estandarizados en Mi Día y Mis Leads (`EVP-257` / `EVP-317`):
- Estandarizar tamaños y controles en modos Chica y Grande, temas Light y Dark, cumpliendo WCAG 2.2 AA (`≥ 44×44px`).
- Aprovechar el ancho de pantalla en desktop con información esencial del lead (nombre, contacto, asesor y activos/proyectos de interés) siempre visible.
- Proponer y construir un layout mobile funcional que aproveche el celular (cambio entre apartados con scroll horizontal y acceso siempre al alcance a los datos esenciales).
- Reemplazar botones de acción con texto repetitivo por íconos accesibles (por ejemplo, `Cambiar` asesor → ícono de actualización).

Fuera de alcance: cambios de API/backend, nuevos campos de negocio o rediseño de otras vistas del panel.

## 2. Qué se implementó
- `everprop-public/src/components/admin/LeadDetailView.tsx`:
  - Eliminación del tope `max-w-[1500px]` para aprovechar el ancho completo del workspace.
  - Bloque reutilizable `essentialInfoContent` compartido entre la columna lateral fija de escritorio (`<aside className="lead-record-rail">`) y un Bottom Sheet deslizable en mobile/tablet (`<Sheet side="bottom" id="lead-essential-sheet">`), incorporando **Contacto** (links `tel:` y `mailto:`), **Activos de interés** (proyectos/unidades con etapa y acceso directo al activo), **Gestión** (asesor, presupuesto, prioridad, origen), **Notas generales** y **Datos faltantes**.
  - Botón siempre al alcance (`.lead-essential-trigger`, ícono `UserRound` con contador de faltantes) integrado en `.lead-record-actions` (fijo en la barra inferior en mobile y en la cabecera sticky en tablet), oculto automáticamente en desktop cuando la columna lateral está visible.
  - Reemplazo de botones de texto por icon-buttons accesibles (`aria-label` + `title` + `44×44px`): `RefreshCw`/`UserPlus` para cambiar/asignar asesor, `Phone` y `MessageCircle` en cabecera, `ShieldCheck` para agregar a cartera en desktop, `Edit3` para completar ficha y barra compacta `ExternalLink` / `Edit3` / `Trash2` en la cabecera de cada tarjeta de interés.
  - Sincronización entre la tira horizontal de pestañas (`role="tablist"`) y el carrusel horizontal de apartados en mobile (`panelsTrackRef`) usando el evento nativo `scrollsnapchange` con fallback a `IntersectionObserver`.
- `everprop-public/src/app/admin-design.css`:
  - Container Queries `@container lead-detail` (`min-width: 60rem` → columna izquierda sticky `clamp(290px, 24cqi, 360px)` + columna principal) y `@container lead-detail-main` (banners superiores en 2 columnas desde `54rem`, **Actividad** con Historial + Visitas lado a lado desde `52rem`, **Intereses** en 1/2/3 columnas según ancho y **Financiación** con Acuerdos + Calculadora lado a lado desde `58rem`).
  - Tokens `--panel-*` para títulos de riel, metadatos, padding de tarjetas, radios e icon-buttons (`.lead-icon-action`), manteniendo la columna esencial sticky tanto en Chica como en Grande con scroll interno contenido (`overscroll-behavior: contain`).
  - Tira de tabs en una sola fila deslizable (`.lead-detail-tabs`) con indicador de pestaña activa por pseudo-elemento `::after` (sin layout shift) y carrusel horizontal `.lead-panels-track` (`scroll-snap-type: x mandatory`) solo en `< 768px`, limitando la altura de slides inactivos (`max-height: 75dvh; overflow: hidden`) para evitar espacios vacíos debajo de apartados cortos.
- `everprop-public/tests/qa-ux-ui-regression.test.mjs`:
  - Actualización de la aserción de columna sticky de `EVP-104` al nuevo contrato por Container Query y nueva prueba `EVP-319` validando Container Queries, columna esencial con intereses + Bottom Sheet, tabs horizontales + `scroll-snap` mobile con fallback, e icon-buttons accesibles.

## 3. Por qué esta solución
- Se reutilizaron íntegramente `panel-tokens.css` y el componente `Sheet` existente en `@/components/ui/sheet` sin sumar dependencias.
- Compartir `essentialInfoContent` entre el `<aside>` sticky de desktop y el `<Sheet>` de mobile garantiza paridad total de información y acciones (incluido cambiar asesor o agregar interés) sin duplicar lógica.
- Usar `scrollsnapchange` con fallback a `IntersectionObserver` y `scroll-snap-type: x mandatory` únicamente en `< 768px` ofrece navegación por swipe nativa en celular sin penalizar la accesibilidad ni el rendimiento en desktop.

## 4. Cómo se verificó
- `node --test tests/qa-ux-ui-regression.test.mjs tests/panel-design-system.test.mjs tests/mi-day-conformity.test.mjs tests/leads-redesign.test.mjs tests/portfolio.test.mjs tests/lead-discard-reason.test.mjs` en `everprop-public`: **55 tests pasados, 0 fallas**.
- `npx eslint src/components/admin/LeadDetailView.tsx` en `everprop-public`: **0 errores** (5 warnings preexistentes de `catch (e: any)` en handlers no modificados).
- `npm run build` en `everprop-public`: **compilación exitosa sin errores** (TypeScript OK, 40/40 rutas generadas).
- No se realizó inspección visual interactiva en navegador (pendiente de QA visual en staging/local).

## 5. Pendientes y riesgos
- **Pendiente de QA visual interactivo en navegador:** verificar en `320px`, `375px`, `768px`, `1280px` y `1920px` (Chica/Grande × Light/Dark) el comportamiento del swipe horizontal al interactuar con inputs/selects dentro de `Datos del cliente` y `Calculadora de financiación`, así como la altura de la barra inferior fija sobre `.advisor-mobile-shell`.
- Push de la rama y apertura de PR a `develop` quedan a la espera de autorización expresa del usuario.
