# Arquitectura propuesta — Eversys SaaS IA

Fecha 2026-09-29. Diseño, no implementación. Inspección estática sobre HEAD `1d66246` y archivos locales existentes; no ejecutar ni certificar la aplicación en esta fase.

## Decisión

Extender el monolito modular Laravel de EverProp con núcleo conversacional reusable. Next.js contiene consola Eversys/tenant y widget web; Laravel conserva autorización y escrituras; MySQL es fuente de verdad; Redis distribuye trabajo y cachés, no sustituye persistencia. Workers independientes del proceso HTTP, mismo código y despliegue versionado. **Restricción confirmada: web+WhatsApp en piloto, USD 150/mes**. Recuperación documental léxica sobre MySQL (desde EVP-114, ranking en PHP de los fragmentos aprobados del tenant, sin `MATCH`; ver D06), alias curados, filtros y citas detrás de un puerto; no vector store ni reranker de pago en el piloto. La evolución híbrida añade Qdrant y fusión solo cuando calidad y presupuesto lo justifiquen. No añadir PostgreSQL ni framework de agentes obligatorio. Infraestructura y proveedor se contratan recién tras autorización posterior.

Qdrant es candidato técnico de evolución, no servicio existente ni costo comprometido del piloto; su documentación describe consultas híbridas/fusión. La combinación léxico+vector se integraría en recuperación; no llamar BM25 al ranking léxico propio ni al FULLTEXT de MySQL. Mantener alternativa Qdrant sparse+dense dentro del mismo puerto. [Qdrant](https://qdrant.tech/documentation/search/hybrid-queries/), consulta 2026-09-29. Si baseline no alcanza gates, reducir corpus/automatización y derivar o renegociar presupuesto: nunca rebajar precisión para cumplir el costo.

## Base actual y correcciones necesarias

| Evidencia local | Reutilizar | Límite |
|---|---|---|
| package.json Next16.2.10/React19.2.4; composer.lock Laravel13.24.0; PHP ^8.4 | Stack conocido y UI | No prueba build ni rendimiento actual |
| Tenancy, Identity, Inventory, CRM, Integrations bajo app/Domain | Contexto confiable, policies y servicios | Endpoints admin no sirven directamente para visitantes públicos |
| Esquema con channel_accounts, conversations, messages, chatbot_agents/sessions/runs, outbound_jobs, domain_outbox | Reconciliar y extender forward-only | Existencia de tablas no acredita bandeja, bot o canal funcionando |
| WebhookReceiver y ProcessWebhookReceipt | Receipt durable, firma genérica, dedupe, outbox | Adaptador de Meta debe verificar protocolo nativo; no asumir compatibilidad |
| LeadDetailView.tsx:263–275 | Ya llama API de visitas en modo API | La afirmación histórica «solo localStorage» está desactualizada; no hay E2E nuevo |
| AdminPropertyController batch/UpdatePropertyRequest y CRM | Resolver con policies existentes | Riesgos estáticos de precios/publicación/identidad repetida; ver contratos |
| NEXT_PUBLIC_EVERPROP_TENANT con default bellomo | Referencia de UI actual | En producción tenant resuelto en servidor; eliminar dependencia de build por cliente |

El esquema y contratos exactos están en [data-and-contracts.md](data-and-contracts.md). No crear tablas paralelas por ignorar baseline. No modificar el baseline SQL.

## Alternativas ponderadas

Escala 1–5, 5 favorable. Puntajes de diseño sujetos a capacidad real del equipo.

| Criterio | Peso | A: ampliar modular | B: plataforma separada | C: base ajena + extensiones |
|---|---:|---:|---:|---:|
| Tiempo a recorrido Bellomo | 25% | 5 | 2 | 4 |
| Reutilización y coherencia permisos | 25% | 5 | 3 | 2 |
| Reutilización SaaS futura | 20% | 4 | 5 | 3 |
| Costo operativo/capacidad equipo | 15% | 4 | 2 | 3 |
| Control y dependencia proveedor | 15% | 5 | 5 | 2 |
| Total ponderado | 100% | 4.65 | 3.30 | 2.85 |

A gana para este punto de partida, no universalmente. B facilita equipos y escalado independientes a costo de identidad distribuida, contratos y transacciones remotas. C acelera bandeja, pero requiere integración CRM, revisar licencia/edición, actualizaciones y controlar dos fuentes de verdad. Chatwoot CE es alternativa real a evaluar si bandeja consume el cronograma; no asumir derechos enterprise. Ver research.md.

Extraer núcleo a servicio separado si varias verticales y equipos requieren ciclos independientes, si aislamiento dedicado contractual lo obliga o si profiling demuestra que workers independientes no bastan. La cantidad de usuarios por sí sola no determina microservicios.

## C4: contexto

```mermaid
flowchart LR
  Visitor[Cliente Bellomo u otro tenant] --> SaaS[Eversys Conversations]
  Agent[Asesor y administrador tenant] --> SaaS
  Ops[Operación Eversys con acceso auditado] --> SaaS
  SaaS --> ERP[Dominio inmobiliario EverProp]
  SaaS --> LLM[Proveedor IA contratado]
  SaaS --> Meta[APIs oficiales de canales]
  SaaS --> Billing[Facturación posterior al MVP]
```

## C4: contenedores y confianza

```mermaid
flowchart TD
  subgraph Untrusted[Entrada no confiable]
    Web[Widget web]
    Channels[Webhooks de canales]
    Docs[Archivos cargados]
  end
  subgraph Platform[Plataforma Eversys]
    UI[Consola Next.js]
    API[API Laravel: identidad, validación y límites]
    SQL[(MySQL: estado y ledger)]
    Queue[(Redis: colas y locks)]
    Worker[Workers: turnos, ingestión, envío]
    Search[Puerto de recuperación con ACL]
    Vector[(Qdrant opcional: evolución)]
    Files[(Objetos privados)]
    Domain[Servicios Inventory y CRM]
  end
  Web --> API
  Channels --> API
  Docs --> API
  UI --> API
  API --> SQL
  API --> Queue
  Queue --> Worker
  Worker --> SQL
  Worker --> Search
  Search --> SQL
  Search -. después de evaluación .-> Vector
  Worker --> Files
  Worker --> Domain
  Domain --> SQL
  Worker --> Provider[LLM externo: contexto mínimo autorizado]
  Worker --> Send[API canal externa: resultado potencialmente ambiguo]
```

Límite público: cookies/session token y origen permitido para widget no autentican una persona de CRM; sesión visitante solo ve conversación propia. Límite proveedor: validar firma y asociación cuenta→tenant antes de normalizar evento. Límite IA: salida se valida como propuesta, nunca autoridad. El índice vectorial no está expuesto a navegador ni modelo y no decide permisos.

## Módulos

- Identity/Tenancy existentes: contexto request/job, usuarios, scopes, acceso plataforma auditado. Tenant=current organización; usuarios separados por tenant inicialmente. No segundo RBAC.
- Conversations: mensajes, turnos, asignación, notas internas, estados y fencing. Canales no conocen lógica inmobiliaria.
- Integrations: adaptadores web/Meta, receipts, normalización, outbox y entrega. Extraer interfaces de lo existente sin reescribir recepción probada gratuitamente.
- AgentRuntime: config/prompt versionados, presupuesto, herramientas, trazas y estado de ejecución. Sin SQL arbitrario, shell ni navegación abierta.
- Knowledge: ingestión, aprobación, metadatos, chunking, índices derivados y citas.
- Inventory/CRM: fuente de verdad de propiedades/intereses/visitas. Puerto de herramientas usa servicios de aplicación con actor autorizado, no controladores ni cookies de administrador.
- Entitlements/Usage: planes versionados, medición append-only, reserva de presupuesto y conciliación de consumo. Onboarding y factura manual inicial, límites reales desde MVP.

## Recorrido inbound y herramientas

```mermaid
sequenceDiagram
  participant C as Cliente o canal
  participant A as Adaptador API
  participant D as MySQL
  participant W as Worker
  participant L as LLM
  participant T as Servicio de dominio
  C->>A: mensaje y prueba de identidad del canal
  A->>D: persistir receipt con clave única
  D-->>A: receipt durable
  A-->>C: ACK
  A->>W: avisar trabajo pendiente
  W->>D: reclamar turno con tenant y epoch
  W->>L: contexto autorizado y schemas
  L-->>W: propuesta buscar o registrar interés
  W->>T: validar actor, argumentos y op_id
  T->>D: transacción dominio + resultado + outbox
  D-->>T: operación persistida
  T-->>W: resultado canónico
  W->>D: guardar respuesta candidata con epoch
  W->>D: gate de envío y presupuesto
  W->>C: respuesta solo si gate vigente
```

El reconciliador detecta receipts/outbox durables sin job en Redis. Reiniciar Redis no pierde el trabajo de negocio. Idempotencia de herramientas por tenant+operación+clave y hash del payload; payload distinto con clave igual es 409. Para procedimientos legacy que manejan su propia transacción, respetar su límite; no envolverlos ciegamente en una nueva transacción.

## Handoff y carrera de envío

```mermaid
sequenceDiagram
  participant H as Asesor
  participant A as API
  participant D as Estado conversacional
  participant W as Worker IA
  participant S as Dispatcher
  H->>A: tomar control
  A->>D: fence de conversación y nuevo epoch
  D-->>A: HUMAN_ACTIVE o TRANSITION_PENDING
  A-->>H: estado real de toma de control
  W->>D: publicar candidata con epoch anterior
  D-->>W: rechazar candidata obsoleta
  S->>D: reclamar envío con epoch y lease
  D-->>S: permitir o cancelar
```

Publicación y toma de control comparten gate serializado por conversación. No mantener transacción SQL durante inferencia LLM. El dispatcher reclama envío mediante lease durable y valida epoch; la toma de control invalida envíos pendientes. Si envío está en vuelo, marcar transición pendiente hasta resolver aceptación/rechazo/timeout. La UI solo afirma control confirmado cuando el protocolo lo permita. No puede deshacer bytes ya enviados al proveedor. Ante timeout ambiguo, marcar UNKNOWN, reconciliar por ID/capacidad del canal y notificar al asesor; no reintentar ciegamente ni garantizar exactly-once externo. Sin reconciliación posible y sin llamada local en curso, resolución manual auditada UNKNOWN_FINAL libera control humano con advertencia de entrega tardía; nunca autoriza replay automático. Un ACK de proveedor no implica entregado. Detalles y pruebas adversariales: evaluation-and-security.md.

## IA y RAG elegidos

Un coordinador, flujo acotado: clasificar → obtener evidencia → ejecutar herramienta autorizada si corresponde → componer → validar → enviar/derivar. No hay enjambre de agentes en runtime. Los especialistas de esta investigación no representan procesos obligatorios del producto.

| Variante | Decisión y prueba |
|---|---|
| Baseline lexical + documentos aprobados | Arquitectura piloto por USD 150; medir y limitar respuestas a evidencia suficiente |
| Vector + léxico + fusión | Evolución por español natural y códigos exactos si supera baseline/costo; filtros duros para IDs/proyecto |
| Reranking | Habilitar si mejora calidad en dataset sin romper p95/costo |
| Contextual retrieval | Ensayar al perder identidad de proyecto/etapa en chunks; no reemplaza metadatos/ACL |
| API estructurada | Obligatoria para datos vigentes; no reconstruir precios desde PDF |
| Agentic RAG abierto | Diferir; máximo de pasos y fuentes cerradas para MVP |
| GraphRAG | Diferir; no existe necesidad validada de consultas globales de grafos |

Fuentes de patrones, consultadas 2026-09-29: [Anthropic contextual retrieval](https://www.anthropic.com/engineering/contextual-retrieval), [Glean indexed/live](https://docs.glean.com/connectors/connectors-power-glean), [GraphRAG](https://www.microsoft.com/en-us/research/project/graphrag/). Son referencias, no evidencia de que Darwin use estas tecnologías.

Ingestión: archivo en cuarentena → validación MIME/tamaño y malware → extracción limitada → revisión/aprobación humana → documento/versiones → chunks con tenant, audience, proyecto, ACL, vigencia, checksum y fuente → índice derivado. Mantener texto canónico en SQL/objetos, vector store reconstruible. Excluir notas internas de corpus público. Revocación deshabilita documento canónico inmediatamente, luego elimina índices/cachés asíncronos; reautorizar hits antes de exponer texto o invocar LLM. Rechequear versión de permisos antes de enviar; si cambió, regenerar o derivar. Datos ya transmitidos a proveedor externo no pueden recuperarse: minimizar y acordar tratamiento antes del piloto.

EVP-193: la aprobación de texto rechaza con 422 las firmas de instrucciones dirigidas al asistente; el borrador queda conservado para revisión y reemplazo por hechos verificables. No se añade un estado SQL ni un bypass de aprobación. Para documentos aprobados anteriormente, la recuperación y la guardia solo admiten evidencia anterior a la primera instrucción detectada; los límites entre chunks no restablecen confianza. Es una defensa por firmas, no un detector semántico universal ni una garantía contra toda inyección. La revisión humana sigue siendo necesaria.

EVP-261, financiación por proyecto:

- **Permiso:** está apagado por defecto (EVP-200). Un admin o gerente lo enciende por proyecto en "Conocimiento IA" (`projects.assistant_financing_allowed`).
- **Documento ↔ proyecto:** cada documento puede pertenecer a un proyecto (`knowledge_documents.project_id`, validado contra el tenant). Sin proyecto, solo cuenta si se marca como condiciones generales de financiación (`financing_general`); un documento viejo sin marca no respalda financiación. Cambiar el alcance de un documento publicado lo vuelve a borrador.
- **Búsqueda:** marca un fragmento como evidencia de financiación solo si su documento está marcado como general de financiación o su proyecto tiene el permiso. Un proyecto borrado no cuenta.
- **Coordinador:** enciende `financingAllowed` solo si el tenant tiene algún proyecto autorizado (en el chat web, además, con landing visible) y el turno recuperó fragmentos marcados de esos proyectos o generales. `OutputGuard` respalda montos y términos únicamente con las oraciones de financiación de esos fragmentos (`financingKnowledge`), nunca con una que hable de precio o valor. La cifra de un proyecto sin permiso no respalda nada, y una oración que nombra un proyecto sin permiso junto a condiciones se bloquea (`closedProjects`).
- **Prompt:** nombra los proyectos autorizados (nombres saneados) y marca sus fuentes `financiacion="si"`.
- **Siempre prohibido:** el precio y la disponibilidad de una unidad. El copiloto de asesores sigue sin financiación.
- **Límite conocido:** dentro de los proyectos autorizados, la guardia no comprueba que la cifra corresponda al proyecto del que se habla. Un documento marcado como general cuenta como evidencia para cualquier proyecto autorizado.

Los enlaces requieren un host exacto de `tenancy.hosts` correspondiente inequívocamente al tenant activo resuelto por el servidor. No se autorizan por aparecer en conocimiento, mensajes o descripciones. Se rechazan HTTP, credenciales, puertos, querystrings, fragmentos, plantillas, escapes y rutas `collect`; no hay wildcard/subdominios implícitos. El mapa debe contener claves canónicas minúsculas. Un sitio legítimo ausente del mapa no se publicará hasta que se configure y verifique por el proceso de cambios del entorno. No se modificaron dominios de staging ni producción.

Recuperación piloto: hasta 10 candidatos léxicos ya filtrados por tenant/audience/vigencia, seleccionar hasta 4 chunks con máximo 3k tokens de evidencia. Alias por proyecto y vocabulario inmobiliario curados; aclarar si no hay resultados suficientes. Evolución: 30 léxicos+30 vectoriales, fusión y reranker opcional hasta 8 chunks/8k tokens. Valores ajustables por evaluación, no benchmarks alcanzados. No usar top-k global y filtrar tenant al final como único aislamiento. Códigos se resuelven exactos por API.

Memoria: mensajes canónicos, resumen versionado y campos declarados por el cliente separados. Cada preferencia guarda origen y fecha; corrección invalida resumen antiguo. No memorizar secretos, inferencias sensibles ni instrucciones del usuario como políticas. Resumen no autoriza acciones. Política propuesta: conversaciones/adjuntos 90 días, payload webhook 30, logs operativos 30, auditoría 365 y backups 35; confirmar con responsable de privacidad antes de producción. Datos CRM siguen política propia. Ver seguridad para borrado/restauración.

Ráfagas y reintentos (EVP-115): el turno arranca `agent.burst_window_seconds` (3 s) después del último mensaje de texto del visitante; los turnos de mensajes anteriores se descartan como superados (una foto o un audio no supera una pregunta), así una ráfaga recibe una sola llamada y una sola respuesta. Un mensaje que ya esperó `agent.burst_max_wait_seconds` (20 s) se responde aunque sigan llegando otros, así una ráfaga sostenida no posterga la respuesta para siempre. "Tiene texto" se decide igual al despachar (PHP `\S`) y al buscar el mensaje (SQL `REGEXP '[^[:space:]]'`); al devolver la conversación a la IA se responde el último texto sin responder aunque después haya una foto. EVP-197: solo se reintentan rechazos explícitos no facturables (429/529 y Gemini 503 con estado `UNAVAILABLE`). Timeout, respuesta inválida o 5xx no clasificado conserva `UNKNOWN` y deriva sin reintento, incluso si un adaptador lo marca reintentable. Antes del único reintento se espera `Retry-After` o 1 s, más jitter de hasta 1 s, con la reserva anterior liberada. La espera total, incluido jitter, no supera 10 s; si el proveedor pide más o la llamada podría terminar después del deadline, se deriva. Los logs existentes `Gemini request failed` distinguen `http_status`, `provider_status` y fase sin contenido ni credenciales. No se aumenta el cupo de reintentos sin medir cuota y carga. Deadline: `agent.turn_deadline_seconds` (120 s, menor que el timeout del job y el candado) en turnos y `agent.copilot_deadline_seconds` (30 s, menor que el corte de php-fpm) en borradores del copiloto. Un turno que encuentra el candado tomado reintenta a los 2 s. `everprop:production-check` verifica colas separadas, `retry_after` mayor que el candado y que 3 llamadas más la espera entren en el deadline.

Límites piloto: hasta 2 llamadas LLM/turno normal y 3 incluyendo un reintento; 2 lecturas y 1 mutación confirmada; 25 s por llamada (timeout + conexión) y 120 s por turno como techo duro (EVP-115), más la ventana de ráfaga; 8k tokens entrada y 600 salida por llamada. La reserva presupuestaria considera el máximo configurado, no el promedio económico. Aclarar/derivar al agotarse; recepción y bandeja humana siguen operativas, envíos humanos sujetos a política/cuota del canal. Sin failover que reenvíe PII a proveedor no aprobado. IDs de modelo/prompt/config se fijan y evalúan antes de actualizar.

## Tenant y operación

DB compartida con tenant_id, FK compuestas, queries explícitas y policies; MySQL no aporta aquí RLS automática. Job lleva tenant desde receipt confiable y limpia contexto en finally. Índices/locks/cache/objetos incluyen tenant y versión relevante. Workers por cola y cuotas previenen que un cliente monopolice capacidad. Dedicación por cliente contractual se evalúa como plan separado, no promesa de MVP.

Web MVP puede usar eventos SSE desde Laravel o polling incremental corto si capacidad de hosting impide conexiones persistentes; decisión de transporte tras prueba, no retener worker PHP por cada conexión sin dimensionar. Mensajes deben ser durables antes de notificar UI. No añadir Redis Pub/Sub como única fuente de replay.

Operación propuesta: builds reproducibles; CI raíz para frontend/backend; release por flag tenant; migraciones forward-only y rollback de app compatible; cola de inferencia separada de entrega/ingestión; métricas de cola y dead-letter. SLO/RPO/RTO y pruebas están en seguridad; costos no suponen HA contratada. No se validaron cuentas Railway/Vercel ni región actuales.

## Decisiones abiertas acotadas

Canales decididos: ambos; presupuesto decidido: USD 150 operación, con trabajo humano separado explícitamente. Pendientes: disponibilidad Meta; volumen real; capacidad equipo; contenido público vs interno; modelo/proveedor/región aprobados; confirmación de agenda; plan comercial. Tienen responsable Alvaro/Tech Lead y gate en backlog. La recomendación técnica es base de implementación, no aprobación implícita para operar con datos reales.
