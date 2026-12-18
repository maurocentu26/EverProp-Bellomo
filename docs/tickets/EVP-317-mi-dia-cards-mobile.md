# EVP-317 — Mi Día: cards desacomodadas entre 510 y 767 px, y WhatsApp sin inmueble

Rama `ticket/EVP-317-mi-dia-cards-mobile`, desde `develop` con `main` mergeado (`0fcc5cc`, para que `develop` contenga `main`). Hotfix a `main`: `hotfix/evp-317-mi-dia-cards-mobile`. Fecha: 2026-12-18. Autor: Claude (Opus 5.5), a pedido de Mauro Centurión.

## 1. Problema (visto en producción, `0fcc5cc`)

1. **Layout.** En "A quién llamar", la fila compacta de EVP-257 se activaba con `@container lead-list (min-width: 30em)`: por el ancho de la lista, sin mirar la pantalla. Entre ~510 y 767 px la lista ya mide 30em, pero también rige la card mobile (`@media (width < 768px)`). Se mezclaban: acciones al lado del nombre, recuadro del inmueble con estilo mobile y "Etapa" sobre el borde. A 375 y 430 px se veía bien.
2. **WhatsApp.** Sin inmueble, Mi Día mandaba "vi tu consulta sobre Sin inmueble vinculado". El widget de balance del mes hacía lo mismo con "Sin activo".

## 2. Cambios

| Archivo | Cambio |
|---|---|
| `src/app/admin-design.css` | Los dos `@container lead-list` de la fila compacta, dentro de `@media (width >= 768px)`. Debajo de 768 px queda siempre la card mobile. Escritorio sin cambios. |
| `AdvisorCockpit.tsx` | El mensaje usa `workedPropertyLabel` (inmueble o proyecto real, o nada), que ya existía para los modales. |
| `AdminMonthBalanceWidget.tsx` | "Sin activo" no se pasa como inmueble al mensaje. |

## 3. Verificación

| Chequeo | Resultado |
|---|---|
| Navegador, panel local en modo mock (6 leads nuevos de prueba en localStorage, borrados al terminar) | 375, 560 y 767 px: card mobile ordenada. 768 y 1280 px: fila compacta de escritorio como antes. |
| WhatsApp sin inmueble | Texto genérico ("vi tu consulta.", "una de nuestras propiedades"); sin "Sin inmueble vinculado". |
| `npx tsc --noEmit` | 0 errores |
| `eslint` de los dos componentes | 0 errores (6 warnings ya existentes) |
| `node --test tests/` | 314 pasan, 5 fallan: los mismos 5 de `develop` (traza del asistente, EVP-72, EVP-77, 2 rutas de Conversaciones). |

## 4. Pendientes

- Deploy del panel en el VPS con `deploy/vps/deploy.ps1 deploy -Target panel` tras el merge del hotfix a `main` (autorización expresa).
- Merge: lo hace una persona.
