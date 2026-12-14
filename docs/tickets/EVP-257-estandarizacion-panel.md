# EVP-257 — Estandarizar sistema de tamaños, design tokens semánticos, Container Queries y WCAG 2.2 en el panel administrativo (Chica y Grande)

Rama `ticket/EVP-257-estandarizacion-panel` · base `develop` (`012f7b3`) · fecha 2026-12-13 · autor (agente Antigravity + Mauro Centurión)

## 1. Qué pedía el ticket
Unificar las escalas tipográficas, tags, indicadores/KPIs, controles y contenedores (padding, margin/gap y border-radius) en todo el panel administrativo (`everprop-public`) para los modos **Chica** (`actual`) y **Grande** (`grande`), en temas Light y Dark, resolviendo inconsistencias y solapamientos en contenedores estrechos bajo tres pilares acordados:
- Design tokens semánticos (USWDS: superficies, tinta, bordes, estados interactivos y semánticos, tipografía y espaciado).
- Comportamiento responsive gobernado por **Container Queries** (`@container` / `cqi`) en KPIs y tarjetas, reservando `clamp()` con `vw` para escalas globales, más criterios **WCAG 2.2 AA** por tipo de control (icon buttons, acciones en tabla, cierre de modales, checkboxes, radios, navegación, paginación y `<select>` / menús).
- Matriz de QA y pruebas automáticas verificables.

Fuera de alcance: rediseño de la landing pública, cambios de API/backend o nuevas funcionalidades de negocio.

## 2. Qué se implementó
- `everprop-public/src/app/panel-tokens.css:1` — Fuente única de verdad de tokens `--panel-*` en `.admin-workspace` (Light y Dark, Chica y Grande, Desktop y Mobile): superficies, tinta (contraste ≥ 4.5:1), bordes (≥ 3:1 en bordes fuertes), estados interactivos (`hover`, `active`, `selected`, `disabled`, `readonly`, `focus-ring`), 6 estados semánticos (`neutral`, `info`, `success`, `warning`, `danger`, `accent`), jerarquía tipográfica (`--panel-h1` a `--panel-tag-text`), tags, KPIs en `cqi`, 4 radios (`8px`, `12px`, `18px`, `999px`), paddings, gaps y tamaños mínimos de control.
- `everprop-public/src/app/layout.tsx:3` — Importación de `./panel-tokens.css` inmediatamente después de `./globals.css` y antes de `./admin-design.css`.
- `everprop-public/src/components/ui/dialog.tsx:68-95` y `everprop-public/src/components/ui/sheet.tsx:63-87` — Botón de cierre `DialogClose` / `SheetClose` estandarizado a `size-11` (`44×44px`) y reserva de espacio `pr-12` / `pr-14` en `DialogHeader` / `SheetHeader` para evitar superposición con títulos largos en modo Grande.
- `everprop-public/src/components/ui/popover.tsx:25-39` y `everprop-public/src/components/ui/dropdown-menu.tsx:35-48` — `collisionPadding={12}` en el `Positioner` de `@base-ui/react` y tope de `max-height` / `max-width` respecto a `--available-height` y `100vw` con `overflow-y: auto` y `overscroll-behavior: contain` para menús que exceden el viewport.
- `everprop-public/src/app/admin-design.css:1728-1997` — Capa unificada de sistema de diseño sobre `.admin-workspace`:
  - Tipografía normalizada por rol (`h1`–`h3`, cuerpo, tablas, `th`, metadatos, navegación) eliminando valores fijos incompatibles.
  - Tags/badges/chips unificados con `--panel-tag-*`.
  - Container Queries `kpi-grid` / `kpi-card` / `lead-row` (`admin-design.css:1791-1935`):
    - En **desktop (`>= 768px`)**, cada `.day-traffic-card` usa grilla compacta de 2 columnas (`strong` arriba a la izquierda, `svg` arriba a la derecha, `> span` a todo el ancho abajo) eliminando alturas muertas sin sacrificar igualdad entre tarjetas, y `.day-heading-actions label` mantiene `flex-wrap: nowrap; white-space: nowrap;` para que `"Asesor"` quede en línea con su `<select>`.
    - En **mobile (`< 768px`)**, `.day-traffic-card > :is(svg, span)` conserva `display: none` para mostrar únicamente cifra + etiqueta corta (`<small>`) escalada por `cqi` sin truncar `"Vencidos"`, y `.day-mobile-all-filter` expone el botón `Ver todos los leads` debajo del semáforo.
    - En `.collections-summary` y `.stats-kpi`, las cifras usan `tabular-nums`, `white-space: nowrap` y escala por contenedor; en `.day-next-row` se apilan las acciones antes de que el botón *Ver cliente* pise el nombre del lead.
  - Reglas WCAG 2.2 AA por tipo de control (`admin-design.css:1938-2085`) y diseño unificado de **Card Mobile de Lead** (`admin-design.css:2090-2350`): `.lead-mobile-card` y `.day-next-row` en mobile comparten jerarquía y alineación a todo el ancho (`100%`, sin indentación debajo del avatar):
    1. Cabecera limpia: Avatar + Nombre legible (`flex: 1 1 auto; word-break: normal`) + botón `⋯`.
    2. Badges + origen a ancho completo debajo del nombre (`.day-person-badges` / `.lead-mobile-meta-row`), sin saltos internos de texto en los pills.
    3. Caja sutil de interés y precio (`.day-property-box` / `.lead-mobile-interest`).
    4. Etapa en una sola línea (`Etapa` + `<select>` `flex: 1`).
    5. Fila única de 1–2 acciones primarias (con recorte/padding seguro en mobile).
- `everprop-public/src/components/admin/advisor/AdvisorCockpit.tsx:299-306,506-513,556-565` — Botón `.day-mobile-all-filter` (*Ver todos los leads*) debajo del semáforo, ejecución única del filtro inicial en mobile para poder volver a `"all"`, reemplazo de las pills de propiedades por un desplegable `<select>` (`.day-property-select`), separación de `.day-person-badges` debajo de `.day-person-head`, y menú `⋯` mobile-only (`.day-mobile-more`) con *Registrar resultado* y *Ver ficha*.
- `everprop-public/src/components/admin/LeadTable.tsx:130-285` — Refactorización de la vista mobile/tablet (`@min-[70rem]:hidden`) al mismo patrón ordenado de 5 bloques con menú `⋯` (`Ver ficha`, `Registrar seguimiento`, `Mensajes`, `Llamar`, `WhatsApp`), manteniendo la tabla desktop sin cambios.
- `everprop-public/src/components/sidebar/Sidebar.tsx:4,26` — Eliminación de `<SidebarRail />` en el sidebar de escritorio para quitar el riel con cursor de redimensionado (`cursor-w-resize`/`cursor-e-resize`) que interfería al hacer clic sobre botones cercanos al borde.
- `everprop-public/src/app/admin-catalog.css:2-215` — Consumo de `--panel-*` en agenda, cobranzas, inventario y configuración, con `container-type: inline-size` y altura uniforme en `.collections-summary`.
- `everprop-public/src/app/panel-text-size.css:1-180` — Ajuste del modo Grande a escala `115%` (`--panel-scale: 1.15`), removiendo multiplicadores heredados de `52.8px` que desbordaban cajas KPI.
- `everprop-public/src/app/conversation-typography.css:1-46` — Mapeo de los roles `--conversation-*` a los tokens `--panel-*`.
- `everprop-public/tests/panel-design-system.test.mjs:1` y `everprop-public/tests/qa-ux-ui-regression.test.mjs:7` — Nuevo test de contrato de tokens, cálculo matemático de contraste WCAG 2.2 AA Light/Dark, Container Queries y primitivos UI, más actualización de aserciones de EVP-104/EVP-105 en `qa-ux-ui-regression.test.mjs`.

## 3. Por qué esta solución
- Un único archivo `panel-tokens.css` cargado antes que las hojas específicas del panel evita reescribir cientos de selectores históricos y mantiene intactas las reglas específicas ya cubiertas por suites previas (`mi-day-conformity.test.mjs`, `settings-redesign.test.mjs`, `stats-redesign.test.mjs`, `lots-matrix-redesign.test.mjs`).
- Reducir la escala Grande de `120%` (`20.4px` uniforme y `52.8px` en KPIs) a `115%` diferenciado por rol (`17.5px` cuerpo, `32px` h1, KPIs por `cqi`) conserva la jerarquía entre títulos, cuerpo, tags e indicadores sin desbordar grillas de 5 columnas ni mobile `320px`.
- Usar Container Queries en lugar de media queries de viewport resuelve el caso real de pantallas de `1920px` divididas a la mitad con sidebar expandido (`~656px` útiles).

## 4. Cómo se verificó
Comandos ejecutados después de la última edición en `everprop-public`:
- `node --test tests/mi-day-conformity.test.mjs tests/panel-design-system.test.mjs tests/qa-ux-ui-regression.test.mjs tests/leads-redesign.test.mjs`: **27 tests pasados, 0 fallas** (tras reordenar jerarquía y alineación de cards mobile en Dashboard y Leads).
- `npm run build` (`next build` + TypeScript): **compilación exitosa sin errores**, 39/39 rutas generadas (tras el ajuste final).
- Corrida previa de todas las suites CSS (`8` archivos, **55 tests pasados**) y corrida completa de `tests/*.test.mjs`: **49 de 52 archivos en `EXIT=0`**. Los 3 archivos con `EXIT=1` (`assistant-trace.test.mjs`, `collections-redesign.test.mjs`, `conversation-workspace.test.mjs`) ya fallaban exactamente igual en el baseline limpio de `origin/develop` por mocks previos (`useDashboardMode`, `useTheme`).

## 5. Pendientes y riesgos
- **Pendiente de QA visual interactivo en navegador:** esta entrega fue verificada por análisis estático, cálculo automático de contraste AA, tests unitarios/contrato y build de producción; queda pendiente recorrer manualmente en navegador (local o staging) la matriz de QA de [panel-design-system-spec.md](file:///C:/Users/usuario/.gemini/antigravity/brain/6f0f713c-c0cb-4767-84f5-c018868401ef/panel-design-system-spec.md) en `320px`, `375px`, `768px`, `960px` split+sidebar, `1920px` y zoom `200%` (Chica/Grande × Light/Dark).
- Revisar especialmente pantallas con clases Tailwind inline antiguas (`CardLead`, `LeadTable`, `cobranzas/page.tsx`) al hacer el recorrido visual por si algún caso puntual requiere reemplazo de clases utilitarias en el JSX.
