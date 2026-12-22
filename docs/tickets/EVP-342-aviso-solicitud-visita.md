# EVP-342 — Avisar al asesor cuando entra una solicitud de visita

Rama `ticket/EVP-342-aviso-solicitud-visita`, **encima de `ticket/EVP-331-cors-chat-landing`** · commits `a404806b`, `33aded5c`, `7b7d7188` · fecha 2026-12-22 · autor: Claude Code con Álvaro Ruggeri

> **PR en borrador.** Depende del PR de EVP-331 y comparte su verificación pendiente con Gemini real. Hasta que ese se fusione, este PR muestra también sus commits.

## 1. Qué pedía el ticket
Que el asesor se entere cuando un cliente pide una visita, con un recordatorio si nadie responde, y que el aviso se apague al resolverla. Comprobado antes del cambio: 2 solicitudes, 0 avisos. Fuera de alcance: avisarle al visitante que su visita fue confirmada.

## 2. Qué se implementó
- `app/Domain/AgentRuntime/VisitRequests/VisitRequestAlerts.php` (nuevo):
  - **Aviso:** campana y push después del commit de la solicitud. Va al asesor de la conversación o, si no la tiene nadie, a todo el equipo de ventas. No avisa a asesores que recibirían un 409.
  - **Recordatorio:** uno por solicitud, a los 60 minutos, o a los 15 si la visita empieza dentro de la hora. Solo en horario de atención. Suma a gerentes y administradores.
  - **Cierre:** al confirmar o rechazar, queda leído para todos.
  - El texto lleva lugar y horario, nunca datos del cliente.
- `app/Console/Commands/RemindVisitRequests.php` (nuevo) y `routes/console.php`: `everprop:visit-requests:remind`, cada 10 minutos.
- `Tools/SolicitarVisita.php` y `AdminVisitRequestController.php`: llaman al aviso y al cierre.
- `app/Jobs/SendWebPush.php`: admite los eventos `VISIT_*`.
- `app/Providers/AppServiceProvider.php`: **afecta a todas las notificaciones.** El push se encola tras el commit y una cola caída se registra sin cortar a los demás destinatarios.
- Panel: el tablero se recarga solo al llegar el aviso. Una respuesta vieja o fallida no pisa ni oculta la lista, y una solicitud ya respondida sale aunque falle la recarga.

Sin cambios de esquema ni variables nuevas.

## 3. Por qué esta solución
- Se reutilizó `FollowUpNotification`, la campana, el push y `domain_outbox` como marca para no recordar dos veces.
- El recordatorio cubre lo que el tope de avisos del chat web pueda silenciar.
- Límite: un pedido del viernes a la noche para el sábado, con el sábado cerrado, no se recuerda. Queda la campana.

## 4. Cómo se verificó
- Suite completa de la API en `33aded5c`: 1538 pasan y 2 omitidas voluntarias. PHPStan y Pint sin errores. Lo posterior toca solo el panel.
- Panel, con EVP-343 integrado: 355/355. En esta rama sola fallan las 5 pruebas que ya fallan en `develop` y que resuelve EVP-343.
- Navegador a 390 px en local: aviso visible a los 3,8 s y solicitud en el tablero sin recargar. Confirmación con la recarga cortada: la solicitud no reaparece como pendiente.
- Revisión con agentes de aislamiento entre tenants, concurrencia y texto que llega al aviso.

## 5. Pendientes y riesgos
- **El recordatorio necesita el scheduler.** Según `deploy/vps/README.md` está apagado, y encenderlo activa también los recordatorios de cobranza: es una decisión explícita. Sin él, el aviso inmediato funciona igual.
- El push necesita las claves `WEBPUSH_*` del entorno y un worker activo. No se probó en un celular real.
- Con la candidata `55027e2` choca el constructor de `SolicitarVisita.php`: conservar ambas partes.
