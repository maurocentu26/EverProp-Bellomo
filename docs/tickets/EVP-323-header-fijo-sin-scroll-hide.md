# EVP-323 — Eliminar ocultamiento automático del header al scrollear para evitar bucle visual

Rama `ticket/EVP-323-header-fijo-sin-scroll-hide` · base `origin/develop` · fecha 2026-12-20 · autor (agente Antigravity + Mauro Centurión)

## 1. Qué pedía el ticket
Eliminar la funcionalidad que ocultaba la barra superior del panel (`AdminNavbar`) al scrollear hacia abajo, ya que en posiciones específicas cerca del final del scroll provocaba un bucle de parpadeo en el que la barra se escondía y volvía a mostrarse continuamente.

Fuera de alcance: cambios en la navegación lateral, barra inferior mobile o contenido de la barra superior.

## 2. Qué se implementó
- `everprop-public/src/components/admin/AdminNavbar.tsx`:
  - Eliminado el `useEffect` que escuchaba el evento `scroll` de `[data-admin-scroll-container="true"]` y modificaba `topbar.style.marginTop` / `topbar.dataset.hidden`, junto con `topbarRef` y el import de `nextTopbarState`.
- `everprop-public/src/app/admin-design.css`:
  - Eliminada la regla `.admin-topbar { transition: margin-top 200ms ease; }` y su override `prefers-reduced-motion` ya sin uso.
- Eliminados archivos sin uso:
  - `everprop-public/src/lib/topbar-scroll.ts`
  - `everprop-public/tests/topbar-scroll.test.mjs`
- `everprop-public/tests/qa-ux-ui-regression.test.mjs`:
  - Actualizada la aserción sobre `AdminNavbar.tsx` para garantizar que no importe `topbar-scroll`/`nextTopbarState` ni modifique `style.marginTop`.

## 3. Por qué esta solución
- El bucle se producía porque sacar el header del flujo con `margin-top` negativo aumentaba la altura útil del contenedor de scroll, forzando al navegador a ajustar `scrollTop` hacia arriba y disparando el evento que volvía a mostrar el header.
- Eliminar completamente la feature y sus archivos muertos (en lugar de parchear heurísticas de umbral) garantiza un header estable en todas las pantallas y tamaños de texto.

## 4. Cómo se verificó
- `node --test tests/qa-ux-ui-regression.test.mjs tests/panel-design-system.test.mjs tests/mi-day-conformity.test.mjs`: **23/23 tests pasados**.
- `npx eslint src/components/admin/AdminNavbar.tsx`: **0 errores** (4 warnings preexistentes en código no modificado).
- `npm run build`: **compilación exitosa** (TypeScript limpio, 40/40 rutas).

## 5. Pendientes y riesgos
- Push de la rama `ticket/EVP-323-header-fijo-sin-scroll-hide` y apertura de PR hacia `develop` quedan sujetos a autorización expresa del usuario.
