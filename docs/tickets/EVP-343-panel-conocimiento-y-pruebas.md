# EVP-343 — Selector de proyecto vacío en Conocimiento IA y pruebas del panel en verde

Rama `ticket/EVP-343-panel-conocimiento-y-pruebas` (desde `develop` `cd7b5244`) · commit `4b730a37` · fecha 2026-12-22 · autor: Claude Code con Álvaro Ruggeri

## 1. Qué pedía el ticket
Que se pueda cambiar el proyecto de un documento ya cargado en Conocimiento IA, y que ninguna prueba del panel falle sin que CI lo vea. Fuera de alcance: el rediseño del panel y la API.

## 2. Qué se implementó
- `everprop-public/src/components/admin/assistant/KnowledgeManager.tsx`:
  - El `<select>` de cada documento no tenía opciones desde EVP-261. Ahora usa las mismas que el alta (`scopeOptions`). También está así en `main`.
  - Si el documento está publicado, pide confirmación. La API lo devuelve a borrador al cambiar el alcance y el asistente deja de usarlo.
  - Si el proyecto del documento fue borrado, se muestra su nombre en lugar de «General».
- `everprop-public/src/app/admin-design.css`: el selector entra en la tarjeta. Con opciones se ensanchaba y a 390 px desplazaba la pantalla. La fila se acomoda según el ancho de la tarjeta (`@container knowledge-row`).
- `.github/workflows/web.yml`: corre `tests/*.test.mjs` completo en lugar de una lista escrita a mano.
- Pruebas que habían quedado atrás del código:
  - `collections-redesign`: faltaba simular `dashboard-context`.
  - `conversation-workspace` (2): faltaban `ThemeProvider` y `Toaster`.
  - `knowledge-redesign`: faltaba `listKnowledgeProjects`. Suma el caso del selector.
  - `assistant-trace`: la prueba prohíbe la palabra `innerHTML` y un comentario del componente la usaba. Se cambió el comentario, no la prueba.
- `ui-grid-layout.mjs` y `ui-conversation-typography.mjs` (manuales, no corren en CI): actualizadas al ingreso de la demostración, al diseño vigente y a los tokens de EVP-257.
- `admin-sample.ts`: texto roto de la demostración («posesi??n»).

Sin cambios de esquema, configuración ni variables.

## 3. Por qué esta solución
- Se reutilizaron las opciones del alta y el diálogo de confirmación que ya usan Publicar y Archivar.
- La comprobación de tipografía lee los tokens de `panel-tokens.css` en vez de repetir números: así no vuelve a quedar vieja.
- Límite: UI-04 mide la grilla de documentos con artículos inventados, porque la demostración oculta la biblioteca real. Comprueba además que el componente siga usando esa grilla.

## 4. Cómo se verificó
- Panel: 351/351, con Node 24 y sin fallas. Con Node 22 y UTC, como CI, se corrió completa antes de sumar la confirmación: 351/351. En `develop` fallan 5 de 350.
- La prueba nueva del selector falla con el código anterior.
- `tsc` sin errores. ESLint: 0 errores y 133 advertencias que ya existían. `next build` correcto.
- Navegador contra la API local, con datos sintéticos: alta, publicación, cambio de proyecto, cancelar y confirmar.
- Selector medido en 10 anchos, de 320 a 1920 px, con texto Chica y Grande.
- Las 23 pantallas sin parámetros del panel, en modo demostración a 1440 y 390 px: sin errores de página, desbordes ni selectores vacíos.
- Revisión adversarial con agentes: encontró que cambiar el proyecto despublicaba sin avisar; quedó corregido.

## 5. Pendientes y riesgos
- CI pasa a frenar un PR si falla cualquier prueba del panel. Las ramas abiertas que no tengan este arreglo van a necesitar actualizarse con `develop`.
- `main` sigue con el selector vacío hasta el próximo release.
- No se probó en staging.
