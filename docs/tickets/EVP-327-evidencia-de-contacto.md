# EVP-327 — Validar el origen del teléfono y del correo

Rama `ticket/EVP-327-evidencia-de-contacto` desde `develop` (`64e3ee8`) · 2026-12-21 · Codex para Álvaro Ruggeri

## 1. Qué pedía el ticket

Impedir que el asistente prepare una confirmación de contacto o solicite una visita usando un teléfono o correo que el visitante nunca escribió y que el canal no aportó. El servidor debe rechazar el dato con `VALIDATION_ERROR` y pedirlo en el chat. [EVP-327](https://eversys.atlassian.net/browse/EVP-327)

## 2. Qué se implementó

- `registrar_contacto` y `solicitar_visita` validan cada teléfono y correo explícito antes de preparar un resumen o crear registros. La consulta de evidencia usa el tenant, la cuenta de canal, la conversación y la secuencia del turno que resolvió el servidor. Lee mensajes entrantes del visitante, incluidos pies de foto y documento que ya forman parte de los turnos de texto. [ContactDetails](../../everprop-api/app/Domain/AgentRuntime/Tools/ContactDetails.php#L80) · [RegistrarContacto](../../everprop-api/app/Domain/AgentRuntime/Tools/RegistrarContacto.php#L53) · [SolicitarVisita](../../everprop-api/app/Domain/AgentRuntime/Tools/SolicitarVisita.php#L65)
- WhatsApp usa la identidad del remitente vinculada al mensaje entrante. El resumen de contacto muestra esa identidad cuando se omite el teléfono y pregunta si puede anotar la consulta. Si un cliente responde «sí» a una propuesta anterior que ahora carece de evidencia, el servidor vuelve a validar y pide el dato en el mismo chat. [ContactConfirmation](../../everprop-api/app/Domain/AgentRuntime/Tools/ContactConfirmation.php#L105) · [AgentCoordinator](../../everprop-api/app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php#L98)
- El prompt pide usar los datos escritos por el visitante y omitir `contact_phone` cuando alcanza la identidad de WhatsApp. El contrato documenta el origen exigido para ambos tools. El esquema y las variables de entorno se conservan. [PromptBuilder](../../everprop-api/app/Domain/AgentRuntime/Coordinator/PromptBuilder.php#L62) · [Contrato de las herramientas](../eversys-conversations/data-and-contracts.md#api-propuesta-y-herramientas)

## 3. Por qué esta solución

`ContactDetails` comprueba el origen con datos propios del servidor. Compara números completos tras quitar separadores de formato y compara correos completos sin distinguir mayúsculas. Descarta coincidencias con fechas, DNI etiquetados y números pegados a códigos alfanuméricos. Los números locales conservan la representación que ya usaba CRM. El mensaje de error se arma en el servidor con la pregunta correspondiente y no incluye el valor rechazado. La confirmación conserva su resumen inmutable y su control de secuencia.

## 4. Cómo se verificó

Pruebas en PHP 8.4.26 con MySQL aislado `bellomo_crm_test`, datos sintéticos y un modelo simulado. WhatsApp se probó con un webhook firmado dentro de la suite local.

- Se reprodujo que el código anterior armaba el resumen con un número sin respaldo. También se reprodujo el traspaso a un asesor cuando un «sí» intentaba confirmar una propuesta anterior inválida.
- Los tests nuevos cubren teléfono inventado en ambas herramientas, teléfono y correo válidos del visitante, identidad WhatsApp con un número distinto en el CRM, datos de un asesor u otro chat o tenant, mensajes futuros, coincidencias parciales y confirmación de una propuesta anterior. [AgentTurnTest](../../everprop-api/tests/Feature/AgentRuntime/AgentTurnTest.php#L56) · [RegistrarContactoTest](../../everprop-api/tests/Feature/AgentRuntime/RegistrarContactoTest.php#L285)
- `vendor/bin/phpunit --colors=never --display-warnings tests/Feature/AgentRuntime tests/Unit/AgentRuntime` — 784 pruebas aprobadas, 3.794 aserciones y un benchmark omitido por defecto (`KNOWLEDGE_BENCH`).
- `vendor/bin/pint --test` sobre los 8 archivos PHP modificados — aprobado. `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` — 0 errores.
- Las revisiones independientes de aislamiento de tenant y seguridad LLM señalaron la respuesta al confirmar propuestas anteriores, los números que podían coincidir con fechas o documentos y la promesa de usar un teléfono que difería del CRM. La suite anterior incluye regresiones para esos casos.

## 5. Pendientes y riesgos

La prueba compartida en «Probar Asistente» de staging queda pendiente del despliegue. Los datos ya guardados en CRM se conservan. La validación de argumentos explícitos aplica a las dos herramientas del ticket. La aparición de un teléfono o correo en un mensaje demuestra que el visitante lo escribió. Verificar que le pertenezca requiere otro mecanismo.
