# EVP-361 — Avisos de conexión y tarjetas por canal (Instagram, Messenger, WhatsApp, chat web)

Rama `ticket/EVP-361-ui-integraciones-redes` (desde `develop` `3e636b9d`) · sin commits todavía (falta autorización) · fecha 2026-12-29 · autor: Claude (sesión derivada de «Integración EverSys Conversations Facebook/Instagram») para Mauro

## 1. Qué pedía el ticket

Mejorar la presentación de la conexión de canales del panel, sin tocar el flujo OAuth ni los contratos de la API:

- **Avisos de conexión** en `/integrations/instagram/callback`, `/integrations/messenger/callback` y en Configuración. Tienen que cubrir cuatro estados: en curso, éxito, error (con la causa y qué hacer) y cuenta ya conectada. Tienen que mostrar la cuenta o Página conectada y qué pasa después.
- **Tarjeta por canal** (Instagram, Messenger, WhatsApp y chat web) con estado (conectado, pendiente, error, sin conectar), cuenta vinculada, modo de IA del canal y acciones: reconectar, desconectar con confirmación y ver ayuda.
- Antes de diseñar, relevar productos similares y resumir los patrones elegidos.
- Accesibilidad (foco, roles, contraste) y textos en español rioplatense.

Fuera de alcance: cambios en Meta o en producción, en la API y en el flujo OAuth.

## 2. Qué se implementó

Todo en `everprop-public/`.

**Piezas compartidas, nuevas en [`ChannelUi.tsx`](../../everprop-public/src/components/admin/ChannelUi.tsx):**

- Los logos de Instagram, WhatsApp y Messenger salieron de la página de Configuración para que los usen también las tarjetas y las páginas de vuelta. `ChannelLogo` agrega el ícono del chat web.
- `StatusBadge` es la etiqueta de estado, con cinco tonos: `ok`, `warn`, `error`, `off` e `info`. Siempre lleva texto, nunca solo color.
- `AccountAvatar` muestra las iniciales de la cuenta con la marca del canal. Es decorativo (`aria-hidden`).
- `ConnectionNotice` es el aviso con tono, ícono, título y cuerpo. Usa `role="alert"` para errores y `role="status"` para el resto, y `aria-busy` mientras está en curso. Con `focus` lleva el foco al título del aviso, para que un lector de pantalla lo anuncie al volver de Meta.
- `connectionErrorCopy` y `ConnectionErrorNotice` traducen el `code` que devuelve la API (`PERMISSIONS_REQUIRED`, `ACCOUNT_TAKEN`, `PAGE_TAKEN`, `INVALID_STATE`, `NO_PAGES`, `META_UNREACHABLE`, `CONNECTION_BUSY`, etc.) a un título, una causa y un «Qué podés hacer». **Nunca muestran `error.message` de la API ni detalles del proveedor** (regla EVP-78).
- `ChannelAiMode` muestra «IA en este canal: … · Cambiar» con un enlace a `#ai`. `ChannelHelp` es un `<details>` con ayuda por canal. `BackToSettings` vuelve a `/admin/settings#<canal>`.

**Datos:**

- [`everprop-api.ts:97`](../../everprop-public/src/lib/everprop-api.ts:97): `EverpropApiError` suma el campo opcional `code`, que ya venía en `{error:{code}}` y antes se descartaba. El contrato de la API no cambia.
- [`channel-ai-modes.ts`](../../everprop-public/src/lib/channel-ai-modes.ts) es un store mínimo (`useSyncExternalStore`) con el modo de IA de cada canal. Lee `GET /api/v1/admin/conversations-ai` una sola vez, y [`AiSettings.tsx`](../../everprop-public/src/components/admin/AiSettings.tsx) le publica lo que carga y guarda. Así la tarjeta del canal se actualiza al cambiar el modo, sin un segundo pedido.

**Tarjetas de canal:**

- [`InstagramConnect.tsx`](../../everprop-public/src/components/admin/InstagramConnect.tsx) muestra un resumen («Conectado», «Requiere atención», «Requiere acción», «Sin conectar», «No habilitado»). Por cada cuenta muestra `@usuario`, nombre, vigencia del acceso, ayuda si hay que actuar, modo de IA y «Renovar acceso» o «Reconectar». La renovación avisa en línea si salió bien o mal.
- [`MessengerConnect.tsx`](../../everprop-public/src/components/admin/MessengerConnect.tsx) muestra nombre e ID de la Página, «Acceso retirado» si corresponde, modo de IA y «Desconectar», con una confirmación destructiva que explica qué se pierde y qué se conserva.
- [`WhatsAppConnect.tsx`](../../everprop-public/src/components/admin/WhatsAppConnect.tsx) cambia solo la presentación: la máquina de estados del Embedded Signup sigue igual. Muestra «Número de WhatsApp Business · Configurado» y **nunca el número** (EVP-78), «Pendiente en Meta» si corresponde, y avisos con título.
- [`WebChatStatus.tsx`](../../everprop-public/src/components/admin/WebChatStatus.tsx) es nuevo y de solo lectura. Usa `loadAssistantWidget` y muestra activo o sin activar, nombre del widget, modo de IA y un enlace a «Ver módulo web».
- [`SettingsConfirmation.tsx`](../../everprop-public/src/components/admin/SettingsConfirmation.tsx) suma la prop opcional `channel`: ícono, descripción, «Ahora / Después de confirmar», notas y botón principal con texto propio («Ir a Instagram», «Desconectar Página»…). Sin `channel` se ve igual que antes en el resto de Configuración.

**Páginas de vuelta de Meta:**

- [`InstagramCallback.tsx`](../../everprop-public/src/components/admin/InstagramCallback.tsx) y [`MessengerCallback.tsx`](../../everprop-public/src/components/admin/MessengerCallback.tsx) son ahora una tarjeta centrada con el logo del canal, un `h1` y tres pasos (`<ol>` con `aria-current="step"`). Muestran el aviso del estado: en curso, éxito con la cuenta y «Qué pasa ahora», error con causa y acción, cancelado o enlace incompleto. Al terminar ofrecen «Ir a Conversaciones» y «Volver a Configuración».
- **Cuenta ya conectada:** antes de usar el código se hace un `GET …/config` de solo lectura, que no lleva el código. Instagram muestra «Cuenta reconectada» y Messenger marca «Ya conectada» en la lista de Páginas. Si ese GET falla o tarda más de 8 s, se sigue como antes.
- El código y el `state` se siguen leyendo una vez, se borran de la barra de direcciones antes de pintar y se envían en un único POST, igual que antes.

**Configuración** ([`page.tsx`](../../everprop-public/src/app/admin/settings/page.tsx)):

- Nueva entrada «Chat web» en Canales.
- Cada tarjeta tiene `id` (`#whatsapp`, `#instagram`, `#messenger`, `#webchat`, `#ai`…) y `aria-labelledby`.
- Al llegar con un ancla, o al tocar «Cambiar» en el modo de IA, se limpia la búsqueda y el filtro y se desplaza la vista a esa tarjeta.

**Estilos:** clases `.channel-*` nuevas al final de [`admin-catalog.css`](../../everprop-public/src/app/admin-catalog.css). Usan solo los tokens del panel (`--panel-success-*`, `--panel-danger-*`, `--panel-info-*`…) y valen para claro, oscuro, texto Chica/Grande y anchos de hasta 375 px. No se agregaron dependencias, scripts forward ni variables de entorno.

## 3. Por qué esta solución

**Patrones tomados del relevamiento:**

| Patrón | Dónde se vio | Cómo quedó acá |
|---|---|---|
| Lista de canales, cada uno con estado y una sola acción contextual | HubSpot, respond.io, Chatwoot | Tarjeta por canal con etiqueta de estado y la acción que corresponde (Renovar, Reconectar, Desconectar, Conectar) |
| «Reconnect» o «Reauthorize» cuando se pierde el acceso | Intercom («Reconnect to Facebook»), Kommo, Chatwoot, ChatDaddy | «Reconectar» o «Desconectá y volvé a conectar», con estado «Requiere acción» o «Acceso retirado» en rojo |
| Error de cuenta ya usada en otro espacio | Zendesk, HubSpot (comunidad), respond.io | «Esta cuenta o Página ya está conectada en otro espacio», más qué hacer |
| Confirmación antes de quitar un canal, aclarando qué pasa con lo existente | Zendesk («Delete channel»), ManyChat («Remove») | Diálogo destructivo: «Las conversaciones anteriores quedan en la bandeja» |
| Requisitos antes de ir al proveedor (rol admin, aceptar todos los permisos) | Zendesk, Intercom, ChatDaddy | Notas en el diálogo de conexión y en «Ver ayuda» |
| Pantalla de vuelta con resultado y siguiente paso | Meta Business Suite, Intercom | Página de vuelta con pasos, aviso y «Qué pasa ahora» |

Fuentes:

- intercom.com/help/en/articles/16920675, …/6139045 y …/326
- support.zendesk.com/hc/en-us/articles/4408826833050 y …/4634815441946
- knowledge.hubspot.com/inbox/connect-channels-to-the-conversations-inbox
- community.hubspot.com, hilo «this-facebook-page-is-already-connected-to-an-inbox»
- respond.io/help/workspace-settings/channels.md
- support.kommo.com/docs/connect-instagram-to-kommo
- help.manychat.com/hc/en-us/articles/15582498909724
- chatwoot.com/hc/user-guide/articles/1744361165
- help.chatdaddy.tech/article/reconnecting-your-messenger-and-instagram-channels

**Qué se reutilizó:** `SettingsConfirmation` (Base UI Dialog), los tokens de `panel-tokens.css`, las clases `.settings-saas-*` e `.settings-icon-*` de EVP-321, `lucide-react`, `loadAssistantWidget` y el `{error:{code}}` que la API ya devolvía.

**Alternativas descartadas:**

- Mostrar el `message` de la API: lo prohíbe EVP-78 y mezcla textos del proveedor.
- Pedir en cada tarjeta su propio `GET conversations-ai`: serían cuatro pedidos iguales.
- Reemplazar `SettingsConfirmation` por un diálogo nuevo: duplicaba accesibilidad que ya está resuelta.
- Mostrar el número de WhatsApp enmascarado: EVP-78 pide no mostrarlo.

**Límites conocidos:**

- No hay **fecha de conexión** ni **foto de perfil**, porque la API no las devuelve. Las tarjetas muestran iniciales y, en Instagram, la vigencia del acceso.
- Instagram no tiene endpoint de desconexión. La ayuda explica cómo quitar EverProp desde la app de Instagram.
- «Ya conectada» depende de un GET previo. Si falla, el éxito se muestra como «Instagram conectado» (no «reconectada»). Es solo texto: no cambia lo que se guarda.

## 4. Cómo se verificó

En `everprop-public/`, sobre la rama con los cambios sin commitear, Windows 11 y Node local:

| Comando | Resultado |
|---|---|
| `node --test tests/` | 361 tests, 361 OK, 0 fallos |
| `npm run lint` | 0 errores, 133 advertencias en todo el panel; los archivos nuevos o reescritos (`ChannelUi`, `WebChatStatus`, callbacks, tarjetas IG/Messenger, `SettingsConfirmation`, `channel-ai-modes`, `page.tsx`) no tienen ninguna |
| `npm run build` | OK; incluye `/integrations/instagram/callback` y `/integrations/messenger/callback` |
| `npx tsc --noEmit -p .` | OK |

**Tests actualizados:**

- Los harnesses de `instagram-connect`, `messenger-connect` y `settings-redesign` ahora cargan el `ChannelUi` real.
- Se ajustaron los textos de botones: «Reconectar», «Conectar otra Página», «Conectar otro número».
- Los tests de las páginas de vuelta ahora comprueban que el código se envía **una sola vez y solo** al POST de `/connect` o `/pages`, y que el GET de solo lectura no lo lleva.
- El test de EVP-321 busca los logos en `ChannelUi` y verifica la entrada `webchat` y los `id` de las tarjetas.
- E2E de navegador (`everprop-api/tests/e2e/ui-vertical.mjs`, paso U13): el enlace de vuelta de Instagram pasó de «Volver a Ajustes» a «Volver a Configuración», igual que Messenger y que el título de la página. En el primer CI del PR #334 («API quality», run 52569082531) el E2E falló con 12/13 porque buscaba el texto viejo. Se actualizó el selector. Ese E2E solo corre en CI, con el stack aislado.

**Capturas:** `docs/tickets/evidence/EVP-361/`. El antes está en `antes-01…07` y el después en `despues-01…19`.

- Settings conectado, requiere atención y sin conectar.
- Diálogos de conexión y de desconexión.
- Instagram: en curso, éxito, ya conectada, permisos, cuenta en otro espacio y cancelado.
- Messenger: elegir Página (con «Ya conectada»), éxito y Página en otro espacio.
- Modo oscuro, y 375 px de ancho para Configuración y para elegir Página.

**Entorno de las capturas:**

- Next dev en `127.0.0.1:3361`, contra una **API sintética local** (script Node fuera del repo, puerto 18361), con cuentas inventadas («inmobiliaria.demo», Página «Inmobiliaria Demo», ID `100000000000001`). Ningún dato real de Bellomo.
- No se levantó Docker, no se tocó Meta ni producción, y no se tocó `wt-EVP-330` ni el stack `everprop-evp359`.
- El logo de Bellomo aparece porque está fijo en el layout del panel. No sale de datos del tenant.

**Contraste medido en el navegador** (texto sobre su fondo real):

- Claro: 5,5:1 o más en etiquetas, metadatos, «Cambiar», «Ver ayuda» y «Desconectar».
- Oscuro: 6,5:1 o más.

**Foco:** al terminar en las páginas de vuelta, el foco queda en el título del aviso («Página conectada: …»). Se comprobó con `document.activeElement`.

**Sin verificar:**

- El flujo real con Meta: no se tocó, a propósito.
- Lector de pantalla real (NVDA/VoiceOver): solo se revisaron roles y foco.
- Texto tamaño Grande: se revisó a ojo en la vista general, sin capturas.

**Revisiones obligatorias:** no aplican `tenant-isolation-reviewer` (no hay queries, policies ni jobs) ni `llm-security-reviewer` (no toca IA, prompts ni tools). La única lectura nueva es un GET existente, con la sesión del usuario.

## 5. Pendientes y riesgos

**Para mirar con atención en la revisión:**

- Las páginas de vuelta hacen ahora un **GET de solo lectura antes del POST** (Instagram) o en paralelo (Messenger). No cambia qué se envía ni cuántas veces se usa el código, pero sí suma un pedido. En Instagram el POST espera ese GET, como máximo 8 s.
- En `next dev`, una recarga en caliente puede volver a poner `?code=…` en la barra. Pasa solo en desarrollo y es preexistente (la recarga normal la deja limpia).

**Propuestas para otro ticket.** Necesitan datos nuevos de la API, por eso no se hicieron acá:

- `connected_at` en la configuración de cada canal, para mostrar «Conectado el …».
- `profile_picture_url` de Instagram, y foto de la Página de Messenger, para reemplazar las iniciales.
- Un endpoint de desconexión de Instagram equivalente al de Messenger.

**Estado del ticket:**

- EVP-361 sigue **En curso**.
- No hay commit, push ni PR. Se hacen solo con autorización expresa.
