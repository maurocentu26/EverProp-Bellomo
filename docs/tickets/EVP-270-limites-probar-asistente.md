# EVP-270 — Límites independientes para Probar asistente

Rama `ticket/EVP-270-limites-probar-asistente` · base `3823f1c` · fecha 2026-12-14 · autor Codex para Álvaro Ruggeri.

## 1. Qué pedía el ticket

El polling de una sesión no debe consumir los intentos disponibles para calificar o finalizarla. La QA con Gemini de [EVP-263](https://eversys.atlassian.net/browse/EVP-263?focusedCommentId=10475), sesión S4b, observó «Too Many Attempts.» al cerrar; hubo que esperar y reintentar. El código de referencia aplicaba límites numéricos de Laravel sin prefijo, que compartían contador por usuario aunque sus techos fueran diferentes.

Se requiere aislar por operación, tenant y usuario, conservar los límites de escritura, mostrar la espera en español y mantener las notas ante un rechazo. Fuera de alcance: cambios del modelo, prompt, conocimiento, límites de otros módulos y despliegues.

## 2. Qué se implementó

- [AppServiceProvider.php](../../everprop-api/app/Providers/AppServiceProvider.php#L127): limitador nombrado `assistant-test-sessions`. Su clave usa el tenant resuelto por `TrustedTenantResolver`, el usuario autenticado y el método del controlador, determinado por el servidor. No incluye la sesión: abrir otra no reinicia el cupo.
- [api.php](../../everprop-api/routes/api.php#L151): las seis rutas del módulo usan ese limitador. Se conservan por usuario y minuto los techos de listado 60, creación 30, detalle/polling 120, envío 60, calificación 60 y cierre 30.
- La respuesta 429 conserva los encabezados de Laravel (`Retry-After`, límite y reinicio) y devuelve en `message` una espera en español, con singular/plural según corresponda.
- [AssistantTestSessionRateLimitTest.php](../../everprop-api/tests/Feature/Conversations/AssistantTestSessionRateLimitTest.php): regresión HTTP, persistencia de anotaciones y controles de cuota, usuario y tenant.

La UI existente presenta `reason.message`. En [el cierre](../../everprop-public/src/app/admin/probar-asistente/page.tsx#L650), cierra el formulario y muestra éxito sólo después de que la petición resuelva. El `catch` conserva `closingNote` y el formulario. En [la calificación](../../everprop-public/src/app/admin/probar-asistente/page.tsx#L255), conserva rating/nota y no ejecuta `setOpen(false)` si falla el `await`. No fue necesario modificar frontend.

Sin cambios de esquema, variables de entorno, proveedores, CORS/R2, dominios, hosts de tenant, Sanctum o cookies. El cambio está preparado para revisión; no configura ni despliega staging.

## 3. Por qué esta solución

Se reutilizan `RateLimiter`, `Limit`, el resolver confiable y el manejo de errores del cliente. Los contadores nombrados quedan separados de los throttles numéricos que aún usa el resto del panel. No hay middleware de throttle global adicional en `bootstrap/app.php` que vuelva a reunir estos contadores.

Subir los techos o quitar límites escondería el problema y debilitaría las escrituras. Aislar por sesión permitiría evadirlos creando más sesiones. El aislamiento por operación mantiene los límites originales sin esas dos consecuencias.

## 4. Cómo se verificó

Entorno aislado: PHP 8.4.26 y MySQL 8.4 en Docker, base sintética `qa_evp270`, sin SQLite ni acceso a datos de Bellomo. Las colas están simuladas en los nuevos tests; no se llama al modelo para probar un límite HTTP.

1. **Rojo antes de cambiar producción:** los cuatro tests nuevos fallaron por recibir 429 prematuro, con 280 assertions. Evidencia de la corrida inicial guardada en `output/evp-268-271-2026-12-14/EVP-270-red.log` del chat.
2. **Verde final:** `php artisan test --filter='AssistantTestSession|AssistantTesterRole|ClientIpRateLimit'`: **14 passed, 822 assertions**. Incluye las cuatro regresiones nuevas, el flujo existente de sesiones, permisos/propiedad del rol tester y límites de login/IP firmada. Log local `/tmp/evp-270-regression.log`.
3. `vendor/bin/pint --test app/Providers/AppServiceProvider.php routes/api.php tests/Feature/Conversations/AssistantTestSessionRateLimitTest.php`: **PASS, 3 archivos**.
4. `vendor/bin/phpstan analyse --no-progress --memory-limit=1G app/Providers/AppServiceProvider.php routes/api.php`: **sin errores**.

Las regresiones comprueban 61 polls del detalle y 31 lecturas de Conversaciones con su throttle numérico, seguidos de calificación/cierre exitosos; los límites propios 30/60/120 siguen devolviendo 429 cuando corresponde. Un cierre rechazado no cambia el estado OPEN de otra sesión ni reemplaza la nota guardada. Otro administrador conserva su cupo y otro tenant no accede a la sesión ajena.

Revisión independiente de aislamiento por el hilo raíz, aplicando `tenant-isolation-reviewer`: sin hallazgos en el diff. Se contrastaron resolución confiable, prefijo del limitador nombrado, ausencia de sesión en la clave, permisos y pruebas negativas. Se revisaron las salidas HTTP y el catch de la UI sin modificar el contrato del LLM. No se cambian herramientas ni salidas del LLM; el fallo y su arreglo son de control HTTP. No se afirma una nueva corrida del modelo real sobre esta rama ni una comprobación visual de la espera en el navegador desplegado.

## 5. Pendientes y riesgos

- El PR no equivale a despliegue: falta revisar y aprobar el cambio, desplegarlo de forma autorizada y comprobar el recorrido del panel en ese entorno.
- Varias pestañas y sesiones del mismo usuario siguen compartiendo el cupo de una misma operación, deliberadamente. Sólo las operaciones diferentes están aisladas.
- Los demás endpoints con throttles numéricos conservan su comportamiento; no se modificaron fuera del alcance de EVP-270.
- No se verificó producción. Sus accesos, dominios/CORS/R2, hosts/Sanctum/cookies y proveedores requieren la validación habitual antes de cualquier despliegue.
