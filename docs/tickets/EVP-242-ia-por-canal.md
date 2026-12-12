# EVP-242 — Asistente: modo de IA por canal (web, Instagram, Messenger, WhatsApp)

Rama `ticket/EVP-242-ia-por-canal` (desde `origin/develop` `ec87221`) · PR hacia develop · fecha 2026-12-12 · Claude (Opus 5.5) para Mauro Centurión

## 1. Qué pedía el ticket

Hasta ahora la IA tenía una sola llave por cliente (`tenants.settings_json.conversations`: `ai_enabled` / `copilot_enabled`, que el panel muestra como `AUTONOMOUS` / `COPILOT` / `DISABLED`). Si se prendía para probarla en Instagram, quedaba prendida también en el chat web, y al revés. Es el primer paso para llevar a Bellomito a las redes de Bellomo sin esperar el App Review de Meta.

Criterios de aceptación:
- Con IA autónoma en Instagram y apagada en la web, un DM simulado de Instagram (`meta:simulate`) abre la conversación en `AI_ACTIVE` y un mensaje del widget en `WAITING_HUMAN`; y al revés.
- Un cliente con el modo anterior conserva el mismo comportamiento en todos los canales después del despliegue.
- Test negativo cross-tenant: cambiar el canal de un cliente no afecta a otro.
- Pint, PHPStan, tests y build del panel en verde; revisión de `tenant-isolation-reviewer` y `llm-security-reviewer`.

Fuera de alcance: conectar cuentas reales (EVP-190/EVP-244), cambios de prompt por canal, comentarios de publicaciones (EVP-147/156).

## 2. Qué se implementó

**Dónde se guarda.** `tenants.settings_json.conversations.channel_modes`, por ejemplo `{"INSTAGRAM_DM": "AUTONOMOUS", "WEB_CHAT": "DISABLED"}`. No hay esquema nuevo ni script forward.
- Un canal sin modo propio sigue a `ai_enabled`/`copilot_enabled`, que pasan a ser el valor por defecto. Así, al desplegar, todos los clientes conservan su comportamiento.
- Un modo inválido, o un `channel_modes` que no sea objeto, se lee como apagado.
- Los tipos de canal fuera de los cuatro (comentarios, lead ads, formularios, tracking) tienen la IA siempre apagada. Hoy ningún adaptador abre conversaciones en ellos.

**Backend (`everprop-api/`)**
- [InboundMessageService.php:32](../../everprop-api/app/Domain/Conversations/Services/InboundMessageService.php) define `AI_CHANNELS` y `MODE_SWITCHES` (modo → [asistente, copiloto], el mismo mapeo que el panel usaba antes).
- `aiEnabled(int $tenantId, string $channelType)` y `copilotEnabled(...)` ([:283](../../everprop-api/app/Domain/Conversations/Services/InboundMessageService.php)) ahora **exigen** el tipo de canal (`channel_accounts.channel_type`). Las dos siguen exigiendo `aiAvailable()` / `copilotAvailable()`, que es la llave de plataforma. Un canal desconocido o vacío da apagado.
- `channelSwitches()` ([:323](../../everprop-api/app/Domain/Conversations/Services/InboundMessageService.php)) resuelve el modo efectivo de cada canal. `tenantSwitches()` hace una sola lectura de settings por llamada.
- `channelTypeOf()` ([:307](../../everprop-api/app/Domain/Conversations/Services/InboundMessageService.php)) resuelve el tipo de canal de una cuenta de canal, filtrado por tenant.
- `accept()` ([:70](../../everprop-api/app/Domain/Conversations/Services/InboundMessageService.php)) decide con el modo del canal del mensaje en **una sola lectura**. Ese valor se pasa a `persist`/`lockOrCreateConversation`, así que la garantía comentada ahí se mantiene. Si la lectura falla o el canal no existe, la IA queda apagada.
- Todos los guardas que cortan la IA a mitad de turno consultan ahora el canal de la conversación:
  - `AgentCoordinator::handle` (turno en cola) y `::suggest` (copiloto);
  - `ToolExecutions::once` (herramientas mutantes);
  - `DerivarAAsesor::execute` (una línea, ver §5);
  - `ConversationControl::resume` y `::proposeBotReply`, donde el lock ahora va antes del chequeo;
  - `AdminConversationController::messages` (flags de la bandeja);
  - `PublicChatController`, el widget y las sesiones de prueba, que fijan `WEB_CHAT`.
- [AdminAiSettingsController.php:56](../../everprop-api/app/Domain/Conversations/Http/Controllers/AdminAiSettingsController.php), endpoint `PUT /api/v1/admin/conversations-ai`:
  - `{channel, mode}` fija el modo de un canal. `channel` sale de una lista cerrada (`AI_CHANNELS`) y `mode` de `MODE_SWITCHES`. Mezclarlo con los booleanos viejos da 422.
  - Sin `channel` (`{mode}` o `{ai_enabled, copilot_enabled}`), el cambio vale **para todos los canales**: fija el valor por defecto y borra `channel_modes`. Así sigue siendo el rollback de una sola llamada de `go-live.md`.
  - Permisos: solo `MANAGE_INTEGRATIONS` (admin), como antes. El tenant sale de `TenantContext`.
  - Auditoría (`CONVERSATIONS_AI_SETTINGS_UPDATED`): `before_json` y `after_json` guardan `channel`, `ai_enabled`/`copilot_enabled` del canal tocado, el modo efectivo de cada canal y el `channel_modes` crudo.
  - Barrido ([:122](../../everprop-api/app/Domain/Conversations/Http/Controllers/AdminAiSettingsController.php)): mismas reglas que antes (`ai_off_sweep_hours`, epoch fence, cancelación de envíos en cola), pero solo sobre las conversaciones de los canales que se apagaron.
  - `GET` devuelve además `channels: {WEB_CHAT: "AUTONOMOUS", ...}` con el modo efectivo de cada canal.
- [ReconcileConversations.php:119](../../everprop-api/app/Console/Commands/ReconcileConversations.php): la red de seguridad del barrido decide por (tenant, canal).
  - El filtro previo en SQL excluye solo los pares cuyo canal está prendido, así un cliente con muchas conversaciones de bot en un canal prendido no llena la página de 500 filas.
  - Es conservador: lo que el SQL no puede leer como prendido lo decide PHP fila por fila.

**Panel (`everprop-public/`)**
- [AiSettings.tsx](../../everprop-public/src/components/admin/AiSettings.tsx): en Configuración → Inteligencia artificial, un selector por canal (Chat web, Instagram, Messenger, WhatsApp) con los tres modos y su explicación.
  - Cada cambio pide confirmación con el valor anterior y el nuevo del canal, y manda `{channel, mode}`.
  - Los no administradores siguen viendo "Solo lectura".
  - Los avisos de "no habilitado en la plataforma" consideran todos los canales.

**Docs:** [ADR 0005](../../everprop-api/docs/adr/0005-tenant-configuration-and-bellomo-decoupling.md) (la excepción de `settings_json` ahora incluye `channel_modes`) y [go-live.md](../eversys-conversations/go-live.md) (rollback por canal y de todos los canales).

**Flujo de punta a punta:**
1. El admin pone Instagram en "Respuestas automáticas" y el chat web en "IA apagada".
2. Llega un DM de Instagram. `accept()` lee el modo de `INSTAGRAM_DM`, crea la conversación en `AI_ACTIVE` y encola el turno. Llega un mensaje del widget: se lee `WEB_CHAT`, queda en `WAITING_HUMAN` y avisa a asesores.
3. Si después se apaga Instagram, sus conversaciones de bot recientes pasan a asesor en el momento. Lo que el modelo estuviera haciendo se descarta por el epoch y por los guardas de canal. La web no se toca.

## 3. Por qué esta solución

- **Por tipo de canal y no por `channel_account`:**
  - El ticket nombra cuatro canales fijos.
  - El panel puede configurarlos antes de que exista la cuenta: EVP-244 conecta el Instagram real después, y el modo ya queda elegido.
  - No hace falta listar cuentas ni crear esquema.
  - Hoy cada cliente tiene a lo sumo una cuenta por tipo.
  - D19 prevé IA por número de WhatsApp para los números por asesor. Eso no existe todavía y se puede sumar después, con un `channel_modes` por `channel_account_id` que tenga prioridad sobre el tipo.
- **En `settings_json`, sin esquema:** la misma excepción de ADR 0005 que ya usan `ai_enabled`/`copilot_enabled`, el tope de gasto y el horario. No requiere forward, ni `ProductionCheck`, ni migración sobre datos reales.
- **Lo que se reutilizó:**
  - el switch de tenant (`tenantSwitch`, convertido en `channelSwitches`);
  - el barrido y el fence de epoch de `handOffOrphanedBotConversation`;
  - la auditoría existente;
  - `SettingsConfirmation` en el panel;
  - los joins `conversations↔channel_accounts` con `tenant_id` en ambos lados, que ya usaba el coordinador.
- **Alternativas descartadas:**
  - Parámetro de canal opcional, con null como "prendida en algún canal": falla abierto si un llamador olvida el canal (hallazgo de las revisiones). Se hizo obligatorio.
  - Que el `PUT` sin canal cambie solo el valor por defecto: rompía el rollback de una llamada (hallazgo de tenant-isolation). Ahora vale para todos los canales.
  - Una tabla nueva de configuración por canal: no hacía falta para cuatro valores.
- **Límites conocidos:**
  - `handOffBotConversations` sigue siendo síncrono (`ponytail:` existente; alcanza para el volumen del piloto).
  - El barrido de reconcile sigue con `limit(500)` y orden por antigüedad (`ponytail:` existente). Ahora solo compiten filas de canales apagados o ilegibles.
  - El probador del asistente usa el canal web, así que sigue el modo de `WEB_CHAT`: para probar con la web apagada hay que prenderla o probar por Instagram.

## 4. Cómo se verificó

**Entorno:** stack Docker aislado `everprop-evp242-test` (imagen `everprop-api-php:local`, PHP 8.4, MySQL 8.4, Redis 8.2). Secretos aleatorios de `bootstrap-local.ps1`, baseline y forwards importados con `import-schema.ps1` y `everprop:schema:verify` OK. Sin datos de Bellomo ni conexión a Meta. Fecha 2026-12-12.

- `vendor/bin/pint --test`: PASS (383 archivos).
- `vendor/bin/phpstan analyse`: `[OK] No errors`.
- `php artisan test tests/Feature/Conversations/AiChannelModesTest.php tests/Feature/Conversations/AiSettingsTest.php`: **25 pasan (270 aserciones)**.
- Suite completa `php artisan test`: **1284 pasan, 2 omitidos, 0 fallan** (8391 aserciones, 437 s).
- Frontend:
  - `node --test tests/settings-redesign.test.mjs`: 7/7.
  - `npm run lint`: 0 errores (132 warnings previos; el único del archivo tocado es `set-state-in-effect` del modo demo, que ya existía).
  - `npm run build`: OK.

**Tests nuevos** ([AiChannelModesTest.php](../../everprop-api/tests/Feature/Conversations/AiChannelModesTest.php)):
- Instagram autónomo y web apagada, con DM simulado por `meta:simulate`: `AI_ACTIVE` con turno encolado, y el widget en `WAITING_HUMAN`. Después al revés: apagar Instagram barre solo su conversación. Incluye la auditoría de canal antes/después.
- Clientes con el modo anterior (autónomo, copiloto y el par viejo asistente-sin-copiloto): mismo comportamiento en los 4 canales, `GET` con los 4 canales iguales, y tipos desconocidos o vacíos apagados. El `PUT` sin canal apaga todos los canales, incluido uno fijado, y barre web e Instagram.
- `channel_modes` mal formado (minúsculas, arreglo, no-objeto): apagado aunque el valor por defecto esté prendido.
- Reconcile con tres clientes: barre solo el par (A, Instagram) apagado, no la web de A ni el Instagram de B. Un cliente sin claves también se barre (regresión NULL de SQL encontrada en la primera corrida).
- Guardas por canal con Instagram apagado y web prendida:
  - `proposeBotReply` rechaza la respuesta de Instagram y acepta la de la web;
  - `DerivarAAsesor` corta;
  - `resume` y `suggest` se rechazan;
  - la bandeja informa los flags por conversación.
- Turno en cola y herramienta mutante con el canal apagado: `SKIPPED_AI_DISABLED`, sin run ni llamada al modelo.
- Cross-tenant: el admin de A apuntando al host de B recibe 404, y B queda sin cambios, sin auditoría y con su conversación intacta.
- Roles sin capacidad: 403. Canal o modo inválidos, canal en forma de arreglo, `mode: null` o mezcla con booleanos: 422.

**Revisiones obligatorias.** Ambas corridas sobre el diff previo a las correcciones; las dos dieron "aprobado con cambios", sin bloqueantes ni fugas cross-tenant.
- `tenant-isolation-reviewer`:
  - Importantes corregidos: el vecino ruidoso del reconcile (filtro previo SQL por par tenant/canal), el rollback de una llamada (el `PUT` sin canal ahora vale para todos) y los negativos que faltaban (reconcile multi-tenant, copiloto, `resume`, `proposeBotReply`).
  - Menores corregidos: los valores de reserva permisivos y el `channel_modes` crudo en auditoría.
  - Registrado sin cambio: el barrido no revalida el modo después del commit, un patrón previo que falla hacia lo seguro.
- `llm-security-reviewer`:
  - Importantes corregidos: el null permisivo y el `DerivarAAsesor` sin canal (parámetro obligatorio), y el canal desconocido o vacío que seguía al valor por defecto (ahora apagado).
  - Menores corregidos: un modo mal formado se lee como apagado, el prefiltro del reconcile, y los tests faltantes.
- Las correcciones no pasaron por una segunda ronda de revisión.

**No verificado:**
- Staging y Meta real (fuera de alcance; EVP-244).
- El panel en el navegador: solo el test de componente y el build.
- El camino de `accept()` con una cuenta de canal de otro tenant: la FK compuesta `conversations(tenant_id, channel_account_id)` lo impide antes y no hay forma limpia de forzarlo en un test.

## 5. Pendientes y riesgos

- **`DerivarAAsesor.php` es archivo de EVP-247.** Acá se cambió una sola línea (`aiEnabled($context->tenantId, $context->channelType)`), necesaria para compilar con el parámetro obligatorio y para cerrar el hallazgo de seguridad. Si EVP-247 toca esa línea, conservar la versión con canal. Ya se avisó a la sesión coordinadora.
- `meta:simulate --setup` sigue prendiendo el valor por defecto (`ai_enabled`/`copilot_enabled`), no un canal. Como un cambio sin canal borra `channel_modes`, después de `--setup` conviene volver a fijar los canales desde el panel.
- Después del merge y antes de EVP-244: en staging, poner Instagram en "Solo sugerencias" y el resto como esté, y comprobar en la auditoría que quedó el canal. El panel muestra el modo efectivo; el valor por defecto ya no se ve, porque cualquier cambio sin canal vale para todos.
- IA por número de WhatsApp (D19) queda para cuando existan números por asesor.
