# Datos, contratos y reutilización de EverProp

Estado: diseño propuesto; inspección estática del 29/09/2026, HEAD `1d66246`. No se consultó ni modificó la base, ni se ejecutaron pruebas. Las tablas del baseline acreditan diseño declarado, no su despliegue ni funcionalidad completa. Rutas relativas siguientes parten del monorepo.

## Evidencia actual y correcciones necesarias

| Evidencia | Lectura actual | Consecuencia |
|---|---|---|
| `everprop-api/composer.lock:1213`, `composer.json:10`; `everprop-public/package.json` | Laravel fijado v13.24.0, PHP ^8.4; Next 16.2.10, React 19.2.4. `everprop-api/compose.yaml:156,191`: MySQL 8.4, Redis 8.2 | Reutilizar plataforma; no basar decisiones en README que dice Laravel 12/13. Son versiones declaradas, no runtime comprobado. |
| `app/Domain/Tenancy/Resolvers/TrustedTenantResolver.php:12,54,74` | Resuelve host confiable/usuario y rechaza candidatos contradictorios. Header de override solo local/testing con configuración habilitada | Reutilizar resolver; agregar resolución de canal firmado mediante adaptador. No aceptar tenant del prompt. |
| `app/Domain/Identity/Enums/RoleCode.php:7`; `app/Models/User.php:78` | Usuarios ligados a tenant, siete roles y capacidades. `InventoryRoleBoundary.php:15` restringe INVENTORY_MANAGER | Reutilizar `users.role_code`, policies y scopes de inventario. No instalar RBAC paralelo. |
| `AdminPropertyController.php:60,70,109,127,244` bajo Inventory/Http/Controllers | Alta individual controla precio; batch no llama setInitialPrices, usa USD por defecto y AVAILABLE; PATCH llena status sin control publish equivalente | Bloquear integración de escrituras inventario hasta corregir. No deducir moneda. |
| Mismo controlador `:113–118,139`; `UpdatePropertyRequest.php:20,39` | Batch cambia código por sufijo aleatorio; no define idempotencia; destino verifica tenant, no alcance operativo explícito | Revisar identidad compuesta, autorización destino y conflictos en MySQL aislado. No afirmar duplicado/500 reproducido. |
| `CRM/Http/Controllers/AdminLeadController.php:100,115,394,409,625` | Serializa precio directamente; attach consulta propiedad sin excluir deleted_at | Reutilizar servicio CRM solo tras incorporar acceso/visibilidad de inventario y rechazar nuevos intereses en eliminadas. |
| `routes/api.php:60`; AdminLeadController sin método destroy | apiResource sigue declarando DELETE sin implementación localizada | Resolver contrato antes del gate; no se reprodujo HTTP 500. |
| `CRM/Http/Controllers/AdminVisitController.php:94,123,128,140`; frontend `LeadDetailView.tsx:263–275` | Visitas tienen creación/cancelación por API; frontend usa API fuera de mock. Inserción guarda SCHEDULED sin integración calendario ni idempotencia; propiedad se busca sin deleted_at ni scope inventario | La descripción histórica «solo localStorage» ya no describe el modo API. Falta E2E, endurecer permisos y separar solicitud de confirmación. |
| `Integrations/Services/WebhookReceiver.php:37–155`; `Jobs/ProcessWebhookReceipt.php:105` | Firma HMAC, receipt durable, clave+hash, dispatch después de guardar; procesamiento genera domain_outbox | Reutilizar patrón. Adaptadores nativos deben validar firma propia del canal; el HMAC genérico no prueba compatibilidad Meta. Añadir recovery sweep de receipts que queden sin job. |

Prefijo de rutas abreviadas de backend: `everprop-api/app/Domain/`. Git mostraba documentos y archivos locales sin seguimiento preexistentes; se conservaron. Los resultados de pruebas históricos no se convierten en evidencia nueva.

## Ownership: extender antes que duplicar

El baseline `everprop-api/database/schema/bellomo_crm_omnichannel_mysql8.baseline.sql` ya contiene:

| Dominio dueño | Entidades existentes y línea | Extensión propuesta |
|---|---|---|
| Tenancy/Identity | tenants:32, users:50, user_inventory_settings:1732, user_inventory_scopes:1757 | Configuración versionada, branding, soporte temporal auditado; nuevas capacidades en modelo existente |
| Integrations | integration_connections:81, channel_accounts:110, webhook_receipts:176, webhook_events:215 | Adaptadores por canal, rotación/revocación de referencias a secretos, recovery y replay controlado |
| Contacts | contacts:256, contact_identities:289, contact_consents:324 | Prueba explícita para vincular identidades; revocación y retención |
| Conversations | conversations:352, messages:393 | control_state, control_epoch, state_version, next_sequence; lectores por usuario, etiquetas/notas, archivos privados |
| AI | chatbot_agents:818, chatbot_sessions:882, chatbot_runs:920 | Config inmutable/versionada; epoch y secuencia de entrada en cada run; tool executions, presupuesto, citas |
| Delivery | outbound_jobs:998, domain_outbox:1048 | epoch y nonce de despacho, reconciliación UNKNOWN, consumidor outbox y recibos deduplicados |
| Audit | audit_logs:1074, data_subject_requests:1100 | Eventos de soporte, exportación, revocación y eliminación verificable |
| Inmobiliario | projects:1577, properties:1612, lead_properties:1812, visits:1852 | Adapter RealEstateTools; solicitud de visita separada de cita confirmada |

**`domain_outbox` hoy (EVP-148, 2026-11-16).**
- **Escritura:** se escribe en la misma transacción que cada cambio de dominio (D10). El consumidor previsto (D20: eventos firmados para n8n o webhooks salientes, con deduplicación en `outbox_consumptions`) **todavía no existe**, por eso los eventos quedan en `PENDING`.
- **Idempotencia:** la tabla ya cumple esa función de dos maneras. Guarda las claves de reapertura en `ConversationControl::reopen`, y su índice único deduplica los eventos de webhook.
- **Purga:** `everprop:outbox:prune` corre todos los días a las 04:30. Borra los eventos `PENDING`, `PUBLISHED` y `DEAD_LETTER` más viejos que `OUTBOX_RETENTION_DAYS`: por defecto 30 días, mínimo 7, para no reabrir esas ventanas de idempotencia. Los `PROCESSING` y `RETRY` no se tocan.
- **Cuando exista un consumidor:** la purga tiene que respetar lo que todavía no consumió.

El núcleo conversacional no lee tablas inmobiliarias directamente: invoca interfaces `InventoryQuery`, `InterestWriter`, `VisitRequester`. Implementaciones iniciales llaman servicios Laravel compartidos y sus policies; futura extracción puede conservar contratos sin exigir HTTP interno hoy. Bellomo aporta configuración, catálogo y documentos; no condicionales `if tenant == bellomo`.

Evolución futura exclusivamente mediante scripts forward versionados, con preflight de esquema y ensayo aislado; nunca editar ni reimportar baseline. Runtime faltante/no acreditado: inbox conversacional operativo, consumidor/dispatcher de outbound completo, toma humana concurrente, ejecución LLM y herramientas, ingestión RAG, metering/suscripción y conectores de canales reales. La existencia de domain_outbox y chatbot_runs no acredita ninguno de esos recorridos. Inventario/CRM sí tienen controllers y policies reutilizables, con los bloqueantes arriba indicados. La API pública de tools debe tener actor de visitante con capacidades propias; no pasar credenciales ni llamar endpoints admin como atajo.

Nuevas entidades justificadas (no se implementan ahora): `knowledge_documents/versions/chunks`, `tool_executions`, `conversation_read_cursors`, `conversation_tags` y relación, `support_access_grants`, `tenant_config_versions`, `usage_ledger`, `subscriptions` y `entitlements`, `visit_requests`. Antes de crear cada tabla contrastar forward SQL y schema efectivo en entorno aislado. Documentos y vectores son proyecciones revocables; MySQL mantiene autoridad de ACL y versión.

## Tenancy e identidad

Elegir DB compartida con `tenant_id`: reutiliza FKs compuestas existentes y reduce operación inicial. Cada tabla operativa nueva incluye UNIQUE(tenant_id,id), FKs compuestas, consultas explícitas y policy. Global scopes son una defensa adicional; DB::table y jobs necesitan contexto explícito. Rechazar contexto ausente y limpiar contexto en finally al terminar cada job.

Una fila users es hoy cuenta/membresía de una sola organización; uq_users_tenant_email ya es compuesto (baseline:70). Segundo tenant puede tener cuenta distinta con el mismo email. No introducir otra tabla de roles o membresías competidora. SSO multi-organización queda fuera de MVP; una futura identidad global podría enlazar cuentas tenant sin trasladar `role_code` ni scopes a otra fuente de verdad. No unir contactos entre tenants, ni por nombre, email o teléfono automáticamente.

Soporte Eversys: grant con tenant, soporte_user, motivo, capacidades acotadas, aprobador, vencimiento y revocación; activar sesión de soporte explícita y auditar lecturas/escrituras. SUPER_ADMIN no debe equivaler a navegación silenciosa por todas las conversaciones. El modelo nunca recibe credenciales ni grant ni puede generarlo.

Piloto ajustado al límite operativo de USD 150 y a web + WhatsApp: recuperación documental léxica en MySQL, sin vector store ni reranker pago inicial. Si una evaluación posterior justifica índice vectorial, exigir namespace por tenant y filtro obligatorio de tenant+visibilidad+document_version. En ambos casos revalidar ACL y vigencia en MySQL antes de entregar fragmentos. Archivos bajo tenant/public-id en bucket privado; caché incluye tenant, actor/ACL-version y versión de fuente; trazas redactadas con acceso por tenant; jobs contienen referencias y no credenciales. Revocación incrementa ACL version, invalida cachés y bloquea lectura antes del borrado asíncrono del índice.

### Recuperación mínima y presupuesto verificables

Separar tres rutas: código exacto/proyecto → InventoryQuery; precio/disponibilidad/moneda → API vigente; pregunta documental → búsqueda léxica sobre chunks aprobados del tenant. Los códigos son strings y se resuelven en índice estructurado compuesto por tenant/proyecto/código, nunca parseInt ni solo FULLTEXT. Código ambiguo entre proyectos pide aclaración. Conservar 12, 12A y 12B como entidades distintas. Buscar alias comerciales aprobados en tabla/config por tenant (por ejemplo terreno/lote), sin expansión generativa obligatoria. Fragmentos conservan título, proyecto, versión y cita para aportar contexto sin una llamada extra al modelo.

Búsqueda documental (EVP-114, 2026-11-14): sin `MATCH`. `KnowledgeService::search` lee de MySQL los chunks APPROVED, no revocados, vigentes, de la versión actual, del tenant y la audiencia (filtros en SQL; tope duro de lectura = cuota, con `Log::warning` sin contenido si se alcanza) y los ordena en PHP antes de cortar: términos de 4+ letras sin acentos ni mayúsculas (NFKD), como máximo 12 distintos, palabra completa con plural simple (cuota/cuotas, financiación/financiaciones) sobre el texto NFKC, peso `ln(1 + chunks del tenant / chunks con el término)`. Consulta: el mensaje nuevo del cliente (peso completo) y el anterior (peso 0,5), entre ambos 300 caracteres; si el nuevo nombra un proyecto del tenant (palabra de un solo nombre en `projects`), el anterior se descarta y ese nombre pesa doble. Desempate: aciertos del mensaje nuevo, del título, documento y posición. Cuota: `agent.knowledge_max_chunks` (2.500) controlada en `approve()` dentro de la transacción (422), con `throttle:30,1` en alta y aprobación. Motivo medido (MySQL 8.4 local, 2.000 chunks del tenant y 4.000 en la tabla, términos comunes): p95 39–50 ms (corpus realista) y 43–48 ms (corpus plano) contra 74 ms de `MATCH` con tope 50 y 96 ms de `MATCH` sin tope; además la relevancia de InnoDB usa IDF de todos los tenants. Mensaje hostil de 60 palabras: p95 59–76 ms (12 términos). Límite: costo lineal en el conocimiento del tenant; al acercarse a la cuota, agregar un prefiltro FULLTEXT sobre sus palabras raras (el índice `ft_knowledge_chunks_text` se conserva) o frecuencias por término guardadas. FULLTEXT MySQL, si se vuelve a usar, tiene configuración de stopwords/tamaño de tokens; no asumir que cubre identificadores cortos o todas las variantes del español. Se documenta como recuperación léxica, no como una implementación BM25 garantizada. [Manual MySQL 8.4](https://dev.mysql.com/doc/refman/8.4/en/fulltext-search.html), [ajuste de índices](https://dev.mysql.com/doc/refman/8.4/en/fulltext-fine-tuning.html), consultados 29/09/2026.

Baseline experimental sugerido: recuperar hasta 10 candidatos documentales autorizados, seleccionar hasta 4 chunks sin repetir sección y tope conjunto de 3.000 tokens; comparar recall@10 y citas contra gold antes de fijar umbral. Falta de evidencia produce aclaración/derivación; score léxico no es probabilidad de veracidad. Priorizar routing determinista de consultas exactas; para conversación natural, máximo dos llamadas LLM normales por turno (selección de herramienta y composición), hasta tres incluyendo un único reintento transitorio; dos lecturas y una mutación confirmada, dentro de 20s y presupuesto original. Reservar tokens de entrada/salida reales máximos, no suponer consumos medios para el corte.

Ledger de presupuesto: antes de cualquier llamada facturable reservar importe máximo estimado por operación dentro de transacción con bloqueo del saldo tenant y global; al terminar conciliar costo real y liberar diferencia. Misma operación no reserva dos veces. Cuota gastada+reservada impide nuevas llamadas; cobros externos inciertos conservan reserva hasta reconciliación. Separar costo fijo comprometido, variable IA, canal y colchón de facturación/impuestos; USD 150 es techo de planificación, no garantía sobre facturas aún no contratadas. Si costo fijo+reservas deja cero saldo variable, deshabilitar IA antes del consumo, mantener recepción/bandeja y permitir atención humana conforme reglas del canal. Concurrencia web/WhatsApp comparte el mismo saldo: probar ambos agotándolo a la vez.

Gates particulares: 100% identificación exacta en casos 12/12A/12B y monedas desconocidas; ninguna respuesta documental transforma precio PDF en precio vigente; cero fugas en ambos canales y ningún consumo autorizado que exceda saldo reservado en pruebas concurrentes. Para calidad documental, fijar meta previa (propuesta recall@10 ≥90% de consultas respondibles y ≥95% citas sustentadas), inspeccionar cada fallo crítico y derivar los grupos que fallen. Aumentar corpus o añadir vectores solo después de medir errores concretos y recalcular presupuesto; no reducir aislamiento ni controles para ahorrar.

## Conversación y entrega

Conservar `conversations.status` para OPEN/PENDING/RESOLVED y `bot_mode` para política. Añadir estado operacional explícito: AI_ACTIVE, WAITING_TOOL, WAITING_HUMAN, HUMAN_ACTIVE, CLOSED. Evitar dos campos autoritativos contradictorios: un servicio de transición actualiza los campos en una transacción y valida invariantes.

Ingreso: verificar firma con cuerpo original → resolver canal/tenant activo → persistir receipt con ID nativo/dedupe → ACK rápido → worker normaliza cada evento → transacción crea mensaje/secuencia y evento outbox. Una entrega HTTP puede contener varios eventos: dedupe de receipt no sustituye dedupe de evento/mensaje. UNIQUE tenant+channel+provider_message_id a nivel de ingreso evita reasignar un mensaje a otra conversación; preservar constraint por conversación existente pero extender protección. `occurred_at` nativo y `received_at` se guardan; secuencia local es orden de aceptación, no prueba de orden global del proveedor. Los callbacks de estados pueden llegar desordenados: no degradar READ a SENT.

Evento normalizado de ejemplo (valores sintéticos):

```json
{"schema_version":1,"event_id":"evt-123","type":"message.inbound.v1","tenant_ref":"server-only","channel_account_id":"chan-1","conversation_id":"conv-1","sequence":18,"provider":{"name":"web","event_id":"native-1","message_id":"msg-native-1"},"occurred_at":"2026-09-29T14:00:00Z","received_at":"2026-09-29T14:00:01Z","payload":{"message_id":"msg-1","kind":"text"},"trace_id":"trace-1"}
```

Outbox transaccional: cambio de negocio y evento se guardan juntos; worker con lease reclama, publica, confirma. Consumidor mantiene UNIQUE(tenant,event_id,consumer). Reintentos exponenciales con jitter y límite; DLQ visible, replay conserva ID original. Transporte interno puede repetir y consumidores son idempotentes. Entrega externa es best-effort con estados explícitos y reintentos seguros según proveedor; UNKNOWN se concilia y nunca se reenvía a ciegas. No garantizar exactly-once ni at-least-once externo universal.

### Toma humana y carrera con IA

1. Generación captura control_epoch y última secuencia, sin bloquear MySQL durante la llamada LLM.
2. Solicitud de toma obtiene permiso y pasa por el mismo serializador durable por conversación que el despachador. Incrementa epoch y cancela runs/outbound pendientes del epoch previo. Si hay un envío con resultado externo incierto, muestra toma pendiente y detiene nuevos envíos hasta resolverlo.
3. Al confirmar HUMAN_ACTIVE, no puede existir despacho IA autorizado pendiente anterior. Worker valida estado/epoch/secuencia dentro de la transacción que autoriza un despacho y otra vez en el serializador inmediatamente antes del transporte. Un lock Redis con TTL por sí solo no alcanza: worker pausado puede revivir; debe tener fencing durable y no enviar al perder el lease.
4. Llamada ya aceptada por proveedor antes de la toma puede entregarse después; no se puede retirar universalmente. UI informa esa posibilidad como «mensaje ya enviado/en tránsito», no promete revocarlo. Aceptación de toma queda después de resolver el límite de despacho anterior; no basta comprobar epoch antes de encolar.
5. Sin reconciliación posible, resolución manual auditada UNKNOWN_FINAL puede liberar la toma cuando no exista llamada local en curso; advertir posible entrega tardía y prohibir replay automático. Reanudar requiere acción autorizada y nuevo epoch; resumen versionado incorpora mensajes humanos, excluye notas internas. IA no se reanuda por timeout silencioso. Cierre cancela pendientes; nuevo inbound se reabre según política, sin reactivar IA si intervención sigue vigente.

## API propuesta y herramientas

Rutas propuestas bajo `/api/v1`: `GET /admin/conversations`, `GET /admin/conversations/{id}/messages`, `POST /admin/conversations/{id}/takeover`, `/resume`, `/messages`, `PATCH /admin/conversations/{id}` con If-Match/version; `POST /public/chat/sessions` emite sesión limitada a canal web configurado y `POST /public/chat/messages` verifica esa sesión. No reutilizar cookie admin para visitante. UUID no es autorización. Acceso cross-tenant devuelve NOT_FOUND sin revelar existencia.

Bandeja (2026-10-02): `GET /admin/conversations` incluye `last_message` (`{text, sender}` del último INBOUND/OUTBOUND, 140 caracteres; nunca INTERNAL) o `null`. `GET .../messages?after=<sequence>` devuelve hasta 200 mensajes posteriores; el panel lee incremental y vuelve a pedir desde el envío más viejo cuyo estado puede cambiar. Aviso al asesor (`ConversationNeedsAttention`, notificación database → web push): al pasar a `WAITING_HUMAN` por handoff, o con el primer mensaje no leído de una conversación en `WAITING_HUMAN`/`HUMAN_ACTIVE`; destinatarios según la visibilidad de la bandeja (dueño activo; si el asignado no está activo, gerentes/admins; si no hay asignado, asesores/gerentes/admins del tenant). El push no lleva nombre ni texto del cliente: abre `/admin/conversaciones?c=<uuid>` con un tag por conversación.

Gateway interno recibe contexto confiable {tenant, actor, conversation, run, epoch, allowed_tools, trace}; el modelo solo genera `arguments`. Esquemas JSON Schema con additionalProperties:false, campos acotados, enum y UUID; validar también semántica/policy/vigencia. Contexto e idempotency_key los genera servidor, no el LLM.

| Herramienta | Arguments requeridos y opcionales | Salida y autorización |
|---|---|---|
| buscar_propiedades | filtros objeto cerrado: operation enum SALE/RENT, category enum del catálogo permitido, city string≤160, neighborhood string≤160 (barrio/zona), project string≤160 (nombre de proyecto), location string≤160 (búsqueda unificada por ciudad, barrio o proyecto), query string≤160 (texto sobre proyecto, título, ciudad o barrio; nunca sobre description ni precio — EVP-200), project_id UUID, unit_code string≤80; limit 1..10. Sin filtro de presupuesto (EVP-200: qué unidades entran en un monto revela su precio) | items {id,code,title,operation,category,city,neighborhood,project,as_of,version}, more_results (solo paginación); cuando se omite `unit_code`, agrega resumen agrupado `projects` `{project_id,project,city,neighborhood,category,operation,area_m2_min,area_m2_max}` (límites de superficie por proyecto, categoría y operación, nulos cuando no hay valores positivos) y `zones` `{city,neighborhood,category,operation}` sobre la misma query base acotado a 25 filas (EVP-255, sin `COUNT` ni conteos de unidades/stock por EVP-200). **Sin precio ni disponibilidad** (EVP-200): figurar en el catálogo no confirma que esté disponible. **EVP-256:** el coordinador quita `code` (y `title` cuando contiene el código) antes de pasarle el resultado al modelo; el servidor los conserva para `OutputGuard`, que rechaza (`UNIT_CODE`) una respuesta que nombre un código devuelto que el visitante no escribió. En un resumen por proyecto, `OutputGuard` también bloquea códigos que el visitante escribió. Las afirmaciones de superficie de lotes deben respaldarse con los límites del proyecto nombrado, no con el detalle de una unidad. `consultar_propiedad` también oculta el código y los títulos que lo contienen. Solo publicación pública para visitante; scopes reales para asesor. |
| consultar_propiedad | property_id UUID **o** unit_code (código exacto, ≤80; uno solo) | mismos campos más atributos públicos (provincia, barrio, dormitorios, baños, m², descripción), as_of; sin precio ni disponibilidad. Eliminada/retirada/inaccesible devuelve NOT_FOUND. Leer vigente, no copia vectorial. |
| registrar_interes | property_id UUID **o** unit_code (código exacto, ≤80; uno solo); interest_level enum LOW/MEDIUM/HIGH (estimación interna del modelo: se guarda en el interés, pero no se muestra al visitante en el resumen de confirmación — EVP-247); notes string≤1000 opcional | {interest_id,lead_id,status:PERSISTED,replayed}. Contacto y lead se resuelven desde conversación; nunca acepta tenant ni lead arbitrario ni precio cotizado. `ContactConfirmation` muestra únicamente los datos ingresados por el cliente (más el teléfono del remitente en `WHATSAPP`) y nunca el `display_name` del perfil del canal ni datos previos no declarados (EVP-251); tras confirmar responde que un asesor se comunicará a la brevedad y pregunta si puede ayudar en algo más. CRM policy y visibilidad de propiedad; transacción con outbox. |
| registrar_contacto | contact_name string≤120, contact_phone string≤32, contact_email string≤254, notes string≤1000 (opcionales según canal; pedido telefónico explícito exige nombre obligatorio + teléfono en canales sin teléfono — EVP-251) | {lead_id,status:PERSISTED,replayed}. Misma confirmación previa (`ContactConfirmation`, solo campos ingresados + teléfono de WhatsApp). Ante contacto de tercero, repreguntar y asentar en `notes` solo que el cliente brindó otro contacto para gestionar otro lead sin repetir el teléfono del tercero. El gateway elimina teléfonos y correos de `notes`/`summary` antes de preparar la confirmación y calcular idempotencia; los datos del visitante se conservan en sus campos `contact_*`, no en el texto libre (EVP-277). |
| solicitar_visita | Una sola referencia: project_id UUID, project (nombre exacto del proyecto), property_id UUID o unit_code (código exacto, ≤80). preferred_slots array 1..3 de {start hora local ISO, end hora local ISO (si el cliente dio solo la hora de llegada, una hora después), timezone IANA coherente con el tenant}. note≤1000 y contact_* opcionales | {request_id,status:REQUESTED,confirmed:false}. Valida el destino en el catálogo del tenant. Un proyecto se puede visitar aunque no tenga unidades publicadas. Valida la franja local y guarda UTC + zona. La falta de contacto o una franja inválida devuelve VALIDATION_ERROR recuperable para que el asistente solicite el dato. Los demás errores conservan la derivación persistida. Solo un asesor autorizado confirma y crea la visita SCHEDULED con el mismo destino. |
| derivar_a_asesor | reason enum USER_REQUEST/NO_EVIDENCE/TOOL_FAILURE/COMMERCIAL_EXCEPTION/QUALIFIED_LEAD (EVP-247: sabe qué busca, cómo pagaría y quiere avanzar); summary string≤1500 (links externos sospechosos se advierten y se describen en `summary` sin pegar la URL — EVP-251) | {handoff_id,state:WAITING_HUMAN,assigned_user_id:null o UUID}. Backend elige responsable/pool, incrementa epoch y cancela pendientes; no garantiza asesor online. |

El gateway resuelve `unit_code` contra el inventario público del tenant (código exacto, sin distinguir mayúsculas ni acentos, igual que el índice único por tenant; reservada, vendida, retirada, eliminada o de otro tenant → NOT_FOUND) y lo reemplaza por `property_id` **antes** de calcular la clave de idempotencia: pedir por código o por id es el mismo pedido. La traducción no mira el estado (solo nombra el pedido): un reintento después de que la unidad se vendió devuelve lo ya guardado; la visibilidad la sigue exigiendo cada herramienta con el mismo NOT_FOUND. Límite conocido: si entre un intento y su reintento se reasigna el código a otra propiedad, el reintento actúa sobre la propiedad vigente. Motivo: una sola ronda de herramientas por turno no deja buscar y registrar en el mismo turno (2026-10-06).

**Hora local de visitas (EVP-275):** el modelo recibe la zona IANA confiable del tenant y envía `start`/`end` en `YYYY-MM-DDTHH:MM`, sin convertir la hora a UTC. El servidor reutiliza `BusinessHours` (incluido su default de plataforma), acepta zonas IANA equivalentes en esas fechas y guarda siempre la zona del tenant. Si hay un offset explícito, debe conservar la misma hora local: `10:00-03:00` en Jujuy se guarda como `13:00+00:00`; `10:00Z` se rechaza con `VALIDATION_ERROR`, no se reinterpreta como las diez locales ni se guarda a las siete. Una hora expresada por el visitante en otra zona requiere precisar el equivalente local. Los clientes internos que construían offsets UTC junto con una zona argentina deben migrar a este contrato antes de integrarlo.

**Origen del teléfono y del correo (EVP-327).** En `registrar_contacto` y `solicitar_visita`, cada `contact_phone` o `contact_email` propuesto debe coincidir con un mensaje entrante del visitante en esta conversación hasta la secuencia del turno. Para el teléfono también sirve la identidad del remitente de WhatsApp asociada a un mensaje entrante. El servidor responde con `VALIDATION_ERROR` y pide el dato sin mostrar el valor rechazado. La validación se ejecuta antes de armar el resumen de contacto y se repite al confirmar la propuesta.

Ejemplo de schema de escritura:

```json
{"name":"registrar_interes","parameters":{"type":"object","additionalProperties":false,"required":["interest_level"],"properties":{"property_id":{"type":"string","format":"uuid"},"unit_code":{"type":"string","minLength":1,"maxLength":80},"interest_level":{"type":"string","enum":["LOW","MEDIUM","HIGH"]},"notes":{"type":"string","maxLength":1000}}}}
```

Respuesta validada (ejemplos sintéticos):

```json
{"ok":true,"data":{"request_id":"req-123","status":"REQUESTED","confirmed":false},"meta":{"schema_version":1,"persisted":true,"replayed":false,"trace_id":"trace-1"}}
```

```json
{"ok":false,"error":{"code":"STALE_CONTROL","message":"La conversación cambió de responsable.","retryable":false},"meta":{"trace_id":"trace-1"}}
```

Errores comunes: VALIDATION_ERROR 422; NOT_FOUND 404; FORBIDDEN 403 dentro de tenant conocido; VERSION_CONFLICT/IDEMPOTENCY_CONFLICT/STALE_CONTROL 409; QUOTA_EXCEEDED 429; DEPENDENCY_UNAVAILABLE 503; TIMEOUT/DELIVERY_UNKNOWN (no afirmar fracaso definitivo). Respuesta a modelo no incluye stack, SQL, secretos ni IDs internos de otro tenant. Reintentar lecturas transitorias dentro de presupuesto; escrituras con misma clave y mismo hash, nunca a ciegas.

Idempotencia: UNIQUE(tenant_id,tool_name,idempotency_key), hash de argumentos canónicos y objeto resultado persistido; misma clave/argumentos devuelve resultado, distinto hash 409. Crear ejecución y mutación+outbox en misma transacción local; la reserva de ejecución en curso tiene estado/lease. Unique de intención de negocio (tenant,contact,property,active-interest) evita duplicar interés por una nueva llamada LLM. Solicitudes de visita deduplican por comando explícito y reutilizan la solicitud pendiente del mismo destino en una conversación durante 24 horas. Reintentos de proveedor con resultado desconocido usan reconciliación por ID nativo antes de reenvío.

## Segundo tenant y ciclo de vida

Prueba propuesta en MySQL aislado con Bellomo sintético y `inmobiliaria-demo-2`, sin datos reales: mismo email de usuario, mismo código 12A y misma identidad nativa ficticia en cuentas de canal distintas; documentos contradictorios. Onboarding crea tenant/config/cuenta/rol/canal web/conocimiento por las mismas APIs, sin fork. Todas las respuestas de tenant 2 deben citar y consultar solo sus fuentes, incluso manipulando IDs, caché, archivos, jobs, herramientas y prompt. Fixtures de Bellomo no incluyen inventario real.

Onboarding: tenant DRAFT → configurar branding/horarios/catalogo/capacidades → cargar/aprobar fuentes → pruebas de aislamiento → habilitar canal. Suscripción/entitlements se evalúan en backend antes de consumir; ledger agrega costo por run/herramienta/canal con IDs deduplicables. No bloquear inbox humano por agotar cuota IA.

Offboarding: suspender ingestión/envío, cancelar pendientes/leases, revocar conectores y sesiones, exportar bajo autorización, ejecutar retención/borrado por manifest de SQL/archivos/índices/cachés/proveedor, verificar ausencia de recuperabilidad operacional. Backups expiran conforme política documentada; restaurar debe reaplicar tombstones antes de habilitar acceso. Billing/auditoría conservan solo mínimos necesarios según política a aprobar, sin prometer borrado instantáneo de backups.

### EVP-330: fichas del chat web

`mostrar_proyectos` es una herramienta de lectura del chat web. Solo admite `project_ids`, con uno o dos UUID de proyectos publicados en el tenant de la conversación. La respuesta del bot guarda los UUID validados. El GET vuelve a validar publicación y proyecta las fichas con campos públicos y archivos registrados en R2. El panel de pruebas aplica la misma proyección después de autorizar su sesión.

El POST de mensajes acepta `page_path` y `current_property_id` como referencias opcionales. El servidor conserva únicamente el UUID del proyecto que coincida con el catálogo de la sesión. La consulta implícita que usa esta pista se limita a herramientas de lectura, igual que una llamada a `mostrar_proyectos`. El GET mantiene `after`/`next_after` para mensajes y acepta hasta 20 `rich_sequences[]` del mismo hilo para actualizar fichas. Si se retira una ficha, devuelve `rich: null` para su secuencia.

El editor de la landing admite `chat_details` con `covered_area_m2`, `delivery_month` en formato `YYYY-MM` y hasta ocho entradas en `nearby`. Las categorías aceptadas son `SCHOOL`, `HEALTHCARE` y `ACCESS`. Omitir `chat_details` conserva el valor anterior. Enviarlo como `null` elimina ese detalle opcional. El contrato público de la landing sigue en v1.1.

La ficha web puede incluir esos datos publicados y `location`. El enlace se valida como URL de Google Maps. Con `CONVERSATIONS_WEB_MAP_PROVIDER=openstreetmap` se habilitan además las coordenadas de los marcadores. El navegador comienza a solicitar teselas al abrir el mapa.

En el chat web el botón de visita prepara un borrador. Antes de una escritura, el backend valida que la conversación sustente el destino, cada franja y los datos de contacto. Vincula el resumen al hilo y a los argumentos. Solo registra la solicitud `REQUESTED` ante un consentimiento explícito posterior a ese resumen y con los mismos datos. El asesor confirma la visita desde su propio flujo. El destino por proyecto requiere el esquema de EVP-326.

## Criterios de aceptación del contrato

- Diez entregas concurrentes del mismo evento producen un mensaje y un efecto CRM; clave repetida con cuerpo distinto da conflicto.
- Revocar permiso entre recuperación y respuesta impide exponer fragmento; entre propuesta y ejecución impide escritura.
- Toma humana durante generación, espera de herramienta y despacho cancela lo no enviado; timeout externo queda UNKNOWN hasta reconciliar, sin reintento ciego.
- Precio nulo/moneda desconocida permanece desconocido; 12A y 12B conservan identidad; propiedad retirada no se ofrece ni admite nuevo interés.
- Solicitud de visita retorna REQUESTED, nunca CONFIRMED sin confirmación externa persistida/asesor autorizado.
- Toda FK, cache key, documento, job y herramienta falla cerrado en prueba cruzada de dos tenants; usuario READ_ONLY no escribe.
- Cero fugas/escrituras no autorizadas en el conjunto de pruebas es gate, no prueba de riesgo cero universal.

### EVP-33: reapertura reversible (2026-10-15)

`POST /api/v1/admin/conversations/{uuid}/reopen` recibe `{expected_epoch: entero positivo}`. Permisos existentes: gerente/admin del tenant o asesor asignado. Una clave durable por hilo y epoch cerrado hace idempotentes solicitudes concurrentes y reintentos atrasados. Devuelve `{data:{state,epoch,replayed}}`; el cliente refresca el estado vigente después de un replay. Un recontacto reabre el mismo hilo en `WAITING_HUMAN`; la reapertura manual devuelve control al asignado activo, o espera asesor si no existe uno disponible. Un envío IA incierto mantiene `TRANSITION_PENDING` hasta su resolución. No hay reactivación de IA por tiempo ni autocierre.

Evento y auditoría `CONVERSATION_REOPENED` se escriben junto a la transición: payload `{schema_version,conversation_id,epoch,state,sequence,user_id,reason}` con reason `RECONTACT` o `MANUAL`. `sequence` delimita el nuevo episodio para `waiting_since`, conservando historial, notas, lead, asignación y no leídos existentes. Inbound suma exactamente un no leído por mensaje único y avisa al responsable mediante la notificación existente.

### EVP-261: financiación por proyecto (2026-12-13)

**Esquema.** El forward `2026-12-13.001` agrega `projects.assistant_financing_allowed TINYINT(1) NOT NULL DEFAULT 0` y `knowledge_documents.financing_general TINYINT(1) NOT NULL DEFAULT 0`. `knowledge_documents.project_id` ya existía (forward `2026-09-29.003`).

**Endpoints.** Lectura: roles de lectura del conocimiento. Escritura: solo `TENANT_ADMIN` y `SALES_MANAGER`. El tenant siempre lo resuelve el servidor.

- `GET /api/v1/admin/knowledge`: cada documento suma `project: {id, name} | null` y `financing_general: bool`.
- `POST /api/v1/admin/knowledge`: acepta `project_id` (UUID público) y `financing_general` (se ignora si hay proyecto). Un proyecto de otro tenant, inexistente o borrado devuelve 422.
- `PUT /api/v1/admin/knowledge/{uuid}/project` recibe `{project_id: UUID | null, financing_general?: bool}`. Si el alcance cambia y el documento estaba publicado, vuelve a `DRAFT`. Devuelve 404 si el documento no es del tenant y 422 si el proyecto no es del tenant o está borrado.
- `GET /api/v1/admin/knowledge/projects` (solo roles de escritura: la lista no respeta el alcance de inventario de un asesor) devuelve `[{id, name, financing_allowed}]`, solo con proyectos vivos del tenant.
- `PUT /api/v1/admin/knowledge/projects/{uuid}/financing` recibe `{allowed: boolean}`. Devuelve 404 si el proyecto no es del tenant o está borrado.

**Búsqueda.** `KnowledgeService::search()` suma `financing: bool` a cada fragmento. Vale `true` si el documento está marcado `financing_general` o su proyecto vivo tiene el permiso. También suma `project_id` (id interno), para que el coordinador use solo fuentes de proyectos autorizados y, en el chat web, visibles.

**Respaldo en la salida.** `OutputGuard::check(..., financingAllowed, financingKnowledge)`: con el permiso encendido, solo `financingKnowledge` respalda montos y términos comerciales. El precio y la disponibilidad de una unidad siguen bloqueados (EVP-200).
