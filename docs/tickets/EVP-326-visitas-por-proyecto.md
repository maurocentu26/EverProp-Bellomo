# EVP-326 · Solicitudes de visita por proyecto

Rama `ticket/EVP-326-visitas-por-proyecto` desde `develop` (`64e3ee8`). Verificación local del 21 de diciembre de 2026.

## 1. Qué pedía el ticket

Dejar que Bellomito solicite una visita a un proyecto aunque el cliente quiera recorrerlo en general. Si falta un teléfono o correo, o la franja es inválida, el asistente pide el dato. El cliente recibe confirmación cuando un asesor agenda la visita. [EVP-326](https://eversys.atlassian.net/browse/EVP-326)

## 2. Qué se implementó

- La [herramienta de visitas](../../everprop-api/app/Domain/AgentRuntime/Tools/SolicitarVisita.php) acepta nombre exacto del proyecto o ID público del catálogo. Los proyectos se validan con las reglas de visibilidad y el tenant de la conversación. Sigue aceptando referencias por unidad para solicitudes existentes y clientes que ya indicaron una unidad. El servidor guarda el pedido como `REQUESTED`.
- El [coordinador](../../everprop-api/app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php) devuelve al modelo el error de contacto faltante o franja inválida para pedir la corrección en el chat. El visitante recibe la pregunta del servidor para ese dato, incluso si la respuesta del modelo difiere o falla la segunda llamada. Al detectar el error recuperable, las herramientas restantes de ese lote quedan sin ejecutar. Las acciones previas conservan su resultado. Los demás errores conservan la derivación persistida.
- El [forward `2026-12-21.001`](../../everprop-api/database/schema/forward/2026-12-21.001_project_visit_requests.sql) agrega `project_id` a `visit_requests` y a `visits`, vuelve opcional `visit_requests.property_id` y exige exactamente un destino por solicitud. Las claves foráneas incluyen el tenant. El arranque comprueba que el esquema esté aplicado.
- La [bandeja y el modal](../../everprop-public/src/components/admin/assistant/VisitRequestsBoard.tsx) muestran el destino solicitado. Al [confirmar](../../everprop-api/app/Domain/AgentRuntime/VisitRequests/AdminVisitRequestController.php), el asesor crea una sola visita con ese destino y la agenda muestra el nombre del proyecto. La autorización de la bandeja sigue siendo por conversación.

## 3. Por qué esta solución

Reutiliza el catálogo público, la deduplicación de solicitudes, la bandeja y la confirmación humana. El nombre exacto permite pedir una visita a un proyecto publicado aunque todavía no tenga unidades. El proyecto también se guarda en la cita de agenda para que el destino sea visible una vez confirmada.

## 4. Cómo se verificó

- MySQL 8.4, Redis y PHP 8.4 locales con datos sintéticos, base `bellomo_evp326_test` y usuario de prueba. Se verificó el SHA-256 canónico del baseline antes de importar, se aplicaron los forwards en orden y se ejecutó dos veces el de EVP-326.
- Se comprobó que las regresiones de Laravel fallaran antes del cambio. Con el cambio, `php artisan test --filter 'project_visit|project_requests_are_visible|visit_recovery_cannot_claim'` pasó con 6 pruebas y 111 aserciones. Cubre solicitud sin unidades, confirmación del asesor, aislamiento, corrección de contacto y franja, bloqueo de falsas derivaciones o solicitudes registradas y control del forward. La prueba de recuperación también verifica que una herramienta posterior no se ejecute y que un timeout mantenga la reserva de consumo en `UNKNOWN`.
- `php artisan test --filter 'AgentTurnTest|VisitRequestAdminTest|ProductionEnvironmentTest|TodayVisitsTest|OfficeVisitTest'` pasó con 129 pruebas y 2030 aserciones. Se omitió el benchmark optativo de búsqueda. Pint y PHPStan pasaron en los archivos PHP modificados.
- `php artisan everprop:schema:verify` pasó con 161 claves foráneas. `php artisan everprop:production-check --connections` pasó con configuración de producción sintética.
- `node --test tests/visit-confirmation.test.mjs` pasó con 10 pruebas. `tsc --noEmit` y `npm run build` pasaron. ESLint sobre los archivos cambiados informó cero errores y un aviso preexistente por el efecto de actualización de la bandeja.
- Revisión de SQL y aislamiento en el hilo principal. Se verificaron el destino único y las claves foráneas compuestas, las reglas de visibilidad del proyecto y la asignación de la bandeja por conversación.
- Revisión independiente de seguridad del flujo del modelo. Se comprobó que la salida de recuperación sea la pregunta canónica, que un turno de aclaración no derive por una salida inventada y que las herramientas posteriores del lote queden omitidas.

## 5. Pendientes y riesgos

- Antes de integrar a `develop`, coordinar el backup de staging y la aplicación autorizada de los forwards pendientes en orden. Confirmar `2026-12-21.001` en `schema_versions` y ejecutar `php artisan everprop:schema:verify` y `php artisan everprop:production-check --connections`. El arranque de la API depende del forward.
- Queda pendiente la corrida del equipo en **Probar asistente** y la comprobación en navegador de la bandeja, con un proyecto público, contacto faltante, franja inválida y confirmación posterior por un asesor. Un nombre ambiguo se deriva. El backend comprueba que un UUID de proyecto pertenece a un destino visible del tenant. La correspondencia con la elección expresada por el visitante depende de cómo el modelo interpreta el pedido. [Staging](https://staging.everprop.app/)
- Antes de producción, verificar forwards, dominios, CORS/R2, hosts, Sanctum, cookies, credenciales y permisos de proveedores, base y almacenamiento del entorno.
