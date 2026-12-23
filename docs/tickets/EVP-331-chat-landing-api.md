# EVP-331 — Bellomito en la landing: parte de la API y la agenda

Rama `ticket/EVP-331-cors-chat-landing` (desde `develop` `94e54bb1`) · commits `2a1d012a`, `61ea1836`, `50b7de97`, `5125d07a`, `d37e93ae` · fecha 2026-12-22 · autor: Claude Code con Álvaro Ruggeri

> **PR en borrador.** EVP-331 pide el veredicto con Gemini real antes de abrir el PR para fusionar. Esa corrida falta. Esta rama no incluye el runner ni la candidata `ticket/EVP-331-candidata-staging`.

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

## 5. Pendientes y riesgos
- **Gemini real en local y en staging**, con reporte calificado.
- Para usar el chat en staging hay que habilitar los orígenes. El comando **reemplaza** las listas: releerlas antes.
  `php artisan everprop:channels:web-chat --tenant=bellomito-staging --panel-origin=https://panel-staging-staging-62ec.up.railway.app --panel-origin=https://staging.everprop.app --panel-origin=https://staging.bellomojujuy.com.ar --site=https://panel-staging-staging-62ec.up.railway.app`
- El dominio público definitivo de la landing tiene que confirmarse y sumarse a esas listas antes de producción.
- Fusionar a `develop` despliega staging.
