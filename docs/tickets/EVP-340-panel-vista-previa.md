# EVP-340 — Panel: vista previa en iframe y edición haciendo clic sobre ella

Rama `ticket/EVP-340-panel-vista-previa` (desde `origin/develop` `1a8c2d45`) · sin commits: los cambios quedan sin commitear para la integración · fecha 2026-12-22 · autor: agente D (Claude) con Mauro Centurión

## 1. Qué pedía el ticket
Etapa 4 del diseño EVP-337 (§0, §2, §4 y §6), del lado del panel `everprop-public`: que quien administra la web vea la ficha del proyecto **tal como queda en la landing real** (borrador en Draft Mode) y que, al hacer clic sobre un texto o una imagen de esa vista, el editor salte al campo correspondiente.

Criterios de aceptación:
- `src/lib/landing-preview.ts`: `createLandingPreviewToken(projectId)` con el cliente de la API del panel, tipos y validadores del protocolo `everprop-preview/1` (`ready`, `select`, `refresh`, `highlight`) y `isValidFieldPath` con el regex de §4.
- `src/components/admin/LandingPreviewPane.tsx` con props `{ projectId; refreshKey; selectedPath?; onSelect(path) }`: pide el token, monta el iframe con `sandbox="allow-scripts allow-same-origin allow-forms"` y `referrerPolicy="no-referrer"`, verifica `event.origin === new URL(preview_url).origin` y la versión, descarta mensajes inválidos, renueva el token un minuto antes de vencer, envía `refresh` al cambiar `refreshKey` y `highlight` al cambiar `selectedPath` (con `targetOrigin` exacto, nunca `"*"`), estados cargando/error con Reintentar y selector de ancho.
- `frame-src` en la CSP del panel, solo si el panel tiene una CSP que lo restrinja.

Fuera de alcance: el endpoint del token (EVP-338), el `PreviewBridge` de la landing (EVP-339), el editor rediseñado con `previewSlot` y `focusField(path)` (EVP-341). No se tocaron `ProjectWebEditor.tsx`, `LandingV11Fields.tsx`, `src/app/admin/web` ni `src/lib/project-landing.ts`.

## 2. Qué se implementó
- `everprop-public/src/lib/landing-preview.ts` (sin React):
  - `PREVIEW_PROTOCOL`, `FIELD_PATH_PATTERN` (`^[a-z_]+(\.[a-z_]+)?(\[\d+\])?$`) e `isValidFieldPath` (`:15`, además limita a 64 caracteres).
  - `previewOriginOf(url, panelOrigin)` (`:44`): acepta solo `https:` (o `http:` en `localhost`/`127.0.0.1`/`[::1]`), sin usuario ni contraseña, y **rechaza el mismo origen del panel** (un iframe con `allow-scripts allow-same-origin` del mismo origen podría quitarse el sandbox).
  - `createLandingPreviewToken(projectId)` (`:61`): `POST /api/v1/admin/projects/{p}/landing/preview-token` con `apiFetch` (el mismo cliente del panel: cookie de sesión de Sanctum, `X-XSRF-TOKEN`, timeout de 10 s y mensajes de error de la API). Valida `token`, `preview_url` y `expires_in_seconds` antes de devolverlos.
  - `parsePreviewMessage(event, origin, source)` (`:99`): origen exacto, `event.source` igual al `contentWindow` del iframe, `v === "everprop-preview/1"`, tipo conocido (`ready`, `select`, `token-error`) y ruta válida; `rect` se normaliza a `{x,y,width,height}` o `null`. Todo lo demás devuelve `null` y se descarta.
  - `createLandingPreviewSession(...)` (`:159`): la lógica del panel, testeable sin DOM. Pide el token, programa la renovación a `expires_in_seconds − 60 s` (piso de 5 s) contado con el reloj local, ignora respuestas viejas (contador de generación), envía `refresh`/`highlight` con `postMessage(message, origin)` (`:187`), y al recibir `ready` reenvía un `refresh` pendiente y el `highlight` del campo seleccionado. **Renovación sin recarga:** si el iframe ya mandó `ready` y el `preview_url` nuevo tiene el mismo origen, envía `{ v, type: "token", token }` con el origen exacto y no cambia el `src`. Si no hubo `ready`, o el origen cambió, recarga el iframe con la nueva `preview_url`. Si la landing responde `token-error` a un token enviado, pide otro y recarga el iframe con el token en la URL. Un `token-error` sin token enviado se ignora, para que una landing con fallas no genere un bucle de pedidos. `resume()` renueva al volver a una pestaña oculta si el token ya debía renovarse.
- `everprop-public/src/components/admin/LandingPreviewPane.tsx`: componente cliente autocontenido. Escucha `message` en `window` y `visibilitychange`, monta el iframe con `src={preview_url}`, y muestra:
  - **cargando** (pidiendo el token) y **abriendo la landing** (iframe cargando, hasta el `ready`);
  - **error** (token rechazado, API o landing caída, URL inválida) con el mensaje de la API y botón **Reintentar**;
  - **avisos sin ocultar la vista**: si la renovación falla ("Lo que ves puede estar desactualizado") o si la landing no manda `ready` en 20 s ("la edición con clic no está disponible"), con **Reintentar**;
  - selector de ancho **Escritorio / Tablet (768 px) / Móvil (390 px)** con `aria-pressed`.
- `everprop-public/tests/landing-preview.test.mjs`: 12 tests (sección 4).

Flujo de punta a punta: el editor monta el panel → `POST preview-token` → iframe a `preview_url` (`/api/preview?token&slug` de la landing, que activa Draft Mode y redirige a la ficha) → el `PreviewBridge` manda `ready` → clic en un `[data-edit]` → `select` → `onSelect(path)` → el editor llama a `focusField(path)`. Al guardar el borrador, el editor incrementa `refreshKey` → `refresh` → `router.refresh()` en la landing. Al enfocar un campo, el editor pasa `selectedPath` → `highlight`. A los 9 minutos se pide otro token y se envía por `postMessage` (`token`), sin recargar la ficha. El token inicial va en `preview_url` porque `/api/preview` lo necesita para activar Draft Mode. Si la landing contesta `token-error`, el iframe se recarga con un token nuevo en la URL.

Configuración: **sin variables nuevas**. El panel no tiene una CSP que restrinja `frame-src` (solo `frame-ancestors 'none'` en `next.config.ts`, que controla quién embebe al panel, no qué embebe el panel), así que no hizo falta `frame-src` ni tocar `.env.example`. El origen de la landing sale de `preview_url` (config de la API, `LANDING_PREVIEW_URL`, EVP-338).

## 3. Por qué esta solución
- Se reutilizó `apiFetch` (sesión, CSRF, errores) y los componentes del panel (`Button`, `cn`, íconos de `lucide-react`). Los tests siguen el patrón del repo (`node --test` + `typescript.transpileModule` + `vm`, con `apiFetch` inyectado).
- La lógica vive en una sesión sin React para poder probar protocolo, timers y errores con timers falsos de `node:test`; el repo no tiene jsdom ni Testing Library y agregarlos quedaba fuera de alcance.
- Se compara también `event.source` con el `contentWindow` del iframe: el origen solo no distingue entre dos ventanas de la landing (por ejemplo, otra pestaña abierta por la misma página).
- Renovar manda el token por `postMessage`, a pedido del usuario, para que la ficha no se recargue ni pierda el scroll. Así se resolvió la decisión abierta de la primera entrega, que recargaba el iframe. Cambiar el `src` queda como respaldo: sin `ready`, con otro origen o tras un `token-error`. El protocolo suma dos mensajes: `token` (del panel a la landing) y `token-error` (de la landing al panel).
- Si la renovación falla no se oculta la vista: la cookie de la landing sigue vigente hasta el vencimiento y el aviso explica la situación.
- `ponytail:` el ancho de tablet y móvil es fijo (768/390 px) y no escala el contenido si el panel es más angosto (`max-width: 100%`).

## 4. Cómo se verificó
Entorno: worktree `wt-EVP-340`, Node v26.13.1, `node_modules` como junction a `repo/everprop-public/node_modules` (los `package-lock.json` son idénticos, hash `95F1DE48…`).

- `node --test tests/landing-preview.test.mjs`: **12/12 pasan**. Cubren:
  - gramática de rutas (11 válidas, 13 inválidas);
  - mensajes descartados: otro origen, otro puerto, otra ventana, otra versión, sin versión, tipo desconocido, ruta inválida, string JSON, `null` y origen esperado vacío; `select` válido con `rect`; `token-error` válido y de otro origen; un `token` enviado por la landing se descarta;
  - `createLandingPreviewToken`: ruta y método, `projectId` codificado, rechazo de `javascript:`, `data:`, `http` no local, mismo origen del panel, credenciales en la URL, token vacío y vencimiento inválido;
  - `select` válido llama a `onSelect` una vez; los inválidos, nunca;
  - `refresh`/`highlight` con `targetOrigin` igual al origen de la landing; `refresh` pendiente mientras conecta; rutas inválidas no se envían;
  - renovación con la landing lista (`mock.timers`): no a los 539.999 ms, sí a los 540.000 ms; envía `token` con `targetOrigin` exacto, no cambia el `src`, no vuelve a "cargando"; nada después de `dispose`;
  - `token-error`: sin token enviado se ignora; de otro origen, otra ventana u otra versión se descarta; el válido pide un token nuevo, cambia el `src` y reenvía el `highlight` tras el nuevo `ready`;
  - renovación antes del `ready`: cambia el `src` sin `postMessage`; renovación hacia otro origen: cambia el `src` y no manda el token;
  - piso de 5 s y renovación por `resume()`;
  - error del token con el mensaje de la API, mensajes ignorados sin vista, y Reintentar;
  - aviso por falta de `ready` (se limpia con un `ready` tardío) y por renovación fallida (conserva la vista); Reintentar con la landing lista manda el token sin recargar.
  - Estático: `sandbox` y `referrerPolicy` exactos, ningún `postMessage(..., "*")`, textos del selector y que el componente no importa el editor.
- `npx eslint` sobre los 3 archivos: 0 errores y 0 advertencias.
- `npx tsc --noEmit -p tsconfig.json` (proyecto completo): 0 errores.
- Suite completa del panel (`node --test tests/*.test.mjs`): 332 tests, 327 pasan y 5 fallan. Las fallas están en `assistant-trace`, `collections-redesign`, `conversation-workspace` y `knowledge-redesign`. Ninguno de esos tests importa ni lista los archivos de este ticket, y el ticket solo agrega archivos nuevos, así que las fallas vienen de `develop` o del entorno. No se investigaron.

No verificado: integración real con el endpoint de EVP-338 ni con el `PreviewBridge` de EVP-339 (se desarrollaron en paralelo; el contrato se tomó del diseño y se probó con mocks). Tampoco hay prueba en navegador: el componente todavía no está montado en ninguna página (lo monta EVP-341), y no se agregó una página de demo para no publicar una ruta extra.

Revisiones obligatorias: no aplica `llm-security-reviewer` (no hay LLM). `tenant-isolation-reviewer`: el panel no decide tenant; el token lo emite la API con el tenant de la sesión (EVP-338).

## 5. Pendientes y riesgos
- **Integración con EVP-341:** montar en `previewSlot` y conectar `onSelect` con `focusField(path)`, `refreshKey` con el guardado del borrador y `selectedPath` con el foco del formulario.
- **Prueba de punta a punta** con EVP-338 y EVP-339: confirmar que la cookie `Partitioned`/`SameSite=None` y `__prerender_bypass` funcionan dentro del iframe en Chrome, Safari y Firefox, y que `frame-ancestors` de la landing incluye el origen del panel.
- Contrato a confirmar con EVP-339: el `PreviewBridge` tiene que aceptar `{ v, type: "token", token }` (del origen del panel), actualizar la cookie `everprop_preview` (por ejemplo, con un `POST` a una ruta propia de la landing) y responder `{ v, type: "token-error" }` si no puede. Si el bridge todavía no lo implementa, el token viejo vence y la vista falla al siguiente `refresh` sin aviso: conviene que mande `token-error` ante cualquier mensaje `token` que no sepa manejar. También: forma de `rect` (se aceptan `x/y` o `left/top`; es opcional) y que la landing mande `ready` otra vez tras cada navegación completa del iframe.
- Si algún día el panel agrega una CSP con `default-src` o `frame-src`, habrá que sumar el origen de la landing.
- El iframe solo se recarga en los casos de respaldo (sección 3).
