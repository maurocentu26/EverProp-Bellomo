# EVP-326 · Solicitudes de visita por proyecto

Rama `ticket/EVP-326-visitas-por-proyecto` desde `develop` (`64e3ee8`). Verificación local del 21 de diciembre de 2026.

## 1. Qué pedía el ticket

Dejar que Bellomito solicite una visita a un proyecto aunque el cliente quiera recorrerlo en general. Si falta un teléfono o correo, o la franja es inválida, el asistente pide el dato. El cliente recibe confirmación cuando un asesor agenda la visita. [EVP-326](https://eversys.atlassian.net/browse/EVP-326)

## 2. Qué se implementó

- La [herramienta de visitas](../../everprop-api/app/Domain/AgentRuntime/Tools/SolicitarVisita.php) acepta nombre exacto del proyecto o ID público del catálogo. Los proyectos se validan con las reglas de visibilidad y el tenant de la conversación. Sigue aceptando referencias por unidad para solicitudes existentes y clientes que ya indicaron una unidad. El servidor guarda el pedido como `REQUESTED`.
- El [coordinador](../../everprop-api/app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php) trata como recuperables los teléfonos y correos sin evidencia, ausentes o con formato inválido, y las franjas inválidas. El visitante recibe la pregunta del servidor para ese dato. En el chat web, un lote con una solicitud de visita solo puede consultar el catálogo o solicitar la visita. Así, una derivación propuesta antes de la visita no se ejecuta antes de pedir la corrección. Los demás errores conservan la derivación persistida.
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
- La verificación de la observación de EVP-327 pasó sobre `e89b278` y `eef5a20`: un teléfono de formato válido sin evidencia provoca una pregunta y deja cero solicitudes, registros de contacto y derivaciones. La prueba también cubrió un proyecto como destino.
- Dos regresiones nuevas reprodujeron una derivación cuando el formato de teléfono o correo era inválido y otra cuando el modelo proponía una derivación antes de la visita web dentro del mismo lote. Tras la corrección, pasaron `AgentTurnTest`, `VisitRequestAdminTest` y `RegistrarContactoTest`: 126 pruebas aprobadas, 2046 aserciones y un benchmark optativo omitido. Pint pasó en los tres archivos PHP. La revisión independiente comprobó que los controles de contacto y aislamiento siguen aplicándose.

### Recorrido del visitante a la agenda, 22/12

En un entorno Docker local aislado, Chromium ejecutó el circuito completo en 1280 × 800 y 390 × 844 con la aplicación de `77e7828`, el frontend compilado desde un árbol idéntico y un modelo guionado. Bellomito propuso la visita a un proyecto sintético sin unidades y mantuvo cero solicitudes hasta el «sí». Después se registró una sola solicitud `REQUESTED` con el proyecto y la franja correctos. Un nuevo pedido confirmado con otro horario conservó la solicitud y franja originales. Con una sesión real de asesor local, «Todavía no» conservó cero citas. Confirmar desde la bandeja creó una sola visita de proyecto que seguía visible después de recargar. Las cuatro capturas quedaron en `output/EVP-331/visita-proyecto-local-77e7828/` del espacio de trabajo.

La regresión de Laravel une esos pasos en una misma conversación. Verifica la guarda de consentimiento, el ID y la franja conservados tras el duplicado, la visibilidad para el asesor, un solo `visit_id` al confirmar dos veces y un solo evento de confirmación. Pasaron 21 pruebas con 328 aserciones en MySQL 8.4 y Pint pasó en el archivo modificado. [Prueba de consentimiento y confirmación](../../everprop-api/tests/Feature/AgentRuntime/VisitConsentTest.php)

Se verificó el acceso al panel compartido con las credenciales suministradas para staging. Nginx permitió cargar el login con HTTP 200 y Laravel emitió la cookie CSRF con HTTP 204. La aplicación rechazó el inicio de sesión con HTTP 422. La prueba compartida de «Probar asistente» y la acción del asesor requieren una cuenta activa con el rol del entorno. El recorrido local usa cuentas y datos sintéticos. [Panel compartido](https://staging.everprop.app/login)

## 5. Pendientes y riesgos

- El [estado de staging](https://github.com/maurocentu26/EverProp-Bellomo/actions/runs/50867553108) confirma `2026-12-21.001` aplicado y API y panel en `eef5a20`. Una fusión aislada de #289 a `develop` puede reemplazar esa candidata automáticamente. La integración debe preservar el diseño móvil aprobado y el consentimiento web de visitas antes del despliegue.
- Queda pendiente la corrida del equipo en **Probar asistente** y la comprobación en navegador de la bandeja, con un proyecto público, contacto faltante, franja inválida y confirmación posterior por un asesor. Un nombre ambiguo se deriva. El backend comprueba que un UUID de proyecto pertenece a un destino visible del tenant. La correspondencia con la elección expresada por el visitante depende de cómo el modelo interpreta el pedido. [Staging](https://staging.everprop.app/)
- Antes de producción, verificar forwards, dominios, CORS/R2, hosts, Sanctum, cookies, credenciales y permisos de proveedores, base y almacenamiento del entorno.
