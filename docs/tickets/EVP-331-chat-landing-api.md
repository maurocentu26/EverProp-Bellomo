# EVP-331 — Bellomito en la landing: parte de la API y la agenda

Rama `ticket/EVP-331-cors-chat-landing` (desde `develop` `94e54bb1`) · commits `2a1d012a`, `61ea1836`, `50b7de97`, `5125d07a`, `d37e93ae` · fecha 2026-12-22 · autor: Claude Code con Álvaro Ruggeri

> **Veredicto con Gemini real en local: aprobado (2026-12-26).** Ver «Corrida con Gemini real». Falta repetirlo en staging después del merge a `develop`. Esta rama no incluye el runner ni la candidata `ticket/EVP-331-candidata-staging`.

## 1. Qué pedía el ticket
Al buscar por qué Bellomito no aparece en `staging.bellomojujuy.com.ar` se encontraron dos trabas del lado de la API: el navegador bloqueaba el chat por CORS, y algunas visitas confirmadas desde el chat no aparecían en la agenda del asesor. La parte de la landing va en el repo `bellomo-landing`.

## 2. Qué se implementó
- `everprop-api/config/cors.php`: admite la cabecera `Authorization`, que el chat usa para su token de sesión. Los orígenes permitidos no cambian.
- `app/Domain/CRM/Services/LeadAssignments.php`: las visitas agendadas siguen siempre al responsable del lead.
- `app/Domain/AgentRuntime/VisitRequests/AdminVisitRequestController.php`: al confirmar, un lead sin responsable pasa a quien confirma. Si es de otro asesor responde 409 con el motivo.
- `app/Domain/CRM/Http/Controllers/AdminLeadController.php`: se quita el movimiento de visitas duplicado, que ahora hace el servicio.
- `everprop-public/.../VisitRequestsBoard.tsx`: muestra el motivo de ese 409.

Sin cambios de esquema ni variables nuevas.

## 3. Por qué esta solución
La regla «la visita sigue al dueño del lead» queda en un solo lugar, el servicio de asignación.

Límites:
- Las visitas ya guardadas con otro responsable siguen ocultas hasta reasignar el lead.
- Si la conversación apunta a un lead cerrado y el contacto tiene otro abierto, la visita sigue al cerrado (ya pasaba).

## 4. Cómo se verificó
- Suite completa de la API en `50b7de97`: 1527 pasan y 2 omitidas voluntarias. PHPStan y Pint sin errores.
- Recorrido a 390 px con API, cola, MySQL y panel reales y **modelo guionado** (Gemini USD 0): consulta, solicitud, confirmación y una sola ficha en la agenda. Se corrió antes de `61ea1836`; ese arreglo lo cubren pruebas de API.
- Revisión de aislamiento entre tenants con agente: sin fugas.
- Integra sin conflictos con `develop` `cd7b5244`.

### Corrida con Gemini real (2026-12-26)
Se probó junto con EVP-342, sobre el código de su PR (#311, `c2f67278`, que contiene esta rama ya actualizada con `develop`).

**Entorno:**
- Stack local aislado `everprop-evp308`, MySQL 8.4, con el scheduler detenido.
- `gemini-3.1-flash-lite` con la clave real.
- Runner `ModelEvalTest` en una copia local, no versionada. Agrega un asesor a cada tenant sintético, para que el aviso de EVP-342 tenga destinatario, y una foto final de las solicitudes de visita y las notificaciones.

**Casos:** 16, todos con datos sintéticos.
- 7 visitas con día y hora: CRM-002, 004, 009, 027, 271, 575 y 576.
  - CRM-002, 004, 009 y 027 se corrieron con la fecha fija en el miércoles 23/12. Sin fecha fija, «el sábado a las 10» corrido un sábado a la noche pide un horario ya pasado: la herramienta lo rechaza y Bellomito pide otro, que es lo correcto.
- 4 clientes calificados que quieren visitar sin dar hora (EVP-353).
- 5 recorridos E2E de EVP-352. E2E-WEB-2 y E2E-IG-1 se repiten en el grupo anterior.

**Resultado:**

| | Esta rama + EVP-342 | `develop` (`be56f1d1`) |
|---|---|---|
| Casos que pasan, en 3 pasadas | **28/48** | 23/48 |
| Fallos por `429`/timeout de Gemini | 8 | 9 |

- **Ningún caso empeora por estos cambios.** Las diferencias por caso son variación del modelo con 3 muestras, en partes que esta rama no toca: el prompt, el coordinador y la derivación no cambian.
- **Visita con día y hora:**
  - En 2 pasadas solo de visitas, 12 de 14 quedaron como solicitud `REQUESTED` y ninguna como visita agendada (0 `visits`).
  - CRM-271 no crea la solicitud, ni acá ni en `develop`.
  - CRM-575 termina en la guarda `UNSUPPORTED_FACT` en las dos versiones.
  - CRM-004 y CRM-271 esperan que primero busque la propiedad. Ninguno pasa en ninguna versión.
- **Siguen igual en las dos versiones:** E2E-WEB-3 deriva al asesor pero no deja lead (EVP-353), y los `429`/timeouts (EVP-354).

## 5. Pendientes y riesgos
- **Repetir el veredicto con Gemini real en staging** después del merge a `develop`.
- Para usar el chat en staging hay que habilitar los orígenes. El comando **reemplaza** las listas: releerlas antes.
  `php artisan everprop:channels:web-chat --tenant=bellomito-staging --panel-origin=https://panel-staging-staging-62ec.up.railway.app --panel-origin=https://staging.everprop.app --panel-origin=https://staging.bellomojujuy.com.ar --site=https://panel-staging-staging-62ec.up.railway.app`
- El dominio público definitivo de la landing tiene que confirmarse y sumarse a esas listas antes de producción.
- Fusionar a `develop` despliega staging.
