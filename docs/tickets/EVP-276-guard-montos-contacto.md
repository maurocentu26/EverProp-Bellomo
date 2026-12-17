# EVP-276 — Evitar que Lucas y un teléfono se interpreten como un precio

Corte vigente: código `d4e66f9d85ba8d076942ee9ab9cfa4f377761455`. La selectiva conjunta terminó 17 PASS / 4 FAIL, con aceptación y contratos pendientes detallados al final. Las comprobaciones intermedias conservan su alcance original.


Rama `ticket/EVP-276-guard-montos-contacto` · base `3823f1c` · 2026-12-14 · Codex para Álvaro Ruggeri. Sin commit ni push en esta etapa.

## 1. Qué pedía el ticket

[EVP-276](https://eversys.atlassian.net/browse/EVP-276) pide reproducir los bloqueos `UNSUPPORTED_AMOUNT` de SOCIAL-018/032, corregir el falso positivo sin permitir precios o financiación no respaldada y conservar un diagnóstico seguro del detector que intervino.

La QA anterior no exportó el candidato bloqueado. La reproducción usa los nombres y teléfonos sintéticos de los argumentos guardados y reconstruye el marco que genera `ContactConfirmation`; no se presenta como recuperación literal del borrador de Gemini. Los originales de la corrida anterior y los casos ciegos permanecen intactos.

## 2. Qué se implementó

- `OutputGuard::priceNumbers()` ya no considera el nombre «Lucas» un indicador global de precio: la jerga monetaria exige un número inmediatamente anterior. «Son 100 lucas» sigue activando la guarda. Los demás detectores de moneda, importes, financiación y hechos se conservan.
- `OutputGuard::diagnostics()` expone exclusivamente códigos y etiquetas cerradas del detector, como `CURRENCY_AMOUNT` y `BARE_PRICE_CONTEXT`. No incluye el candidato, coincidencias, números, teléfono, nombre ni hash del texto.
- Sólo cuando el texto coincide exactamente con `ContactConfirmation::summary()` del servidor, `screen()` usa el marco de propiedad ya existente sin Nombre/Teléfono/Correo para el chequeo general y valida Nombre por separado. Así apellidos como «Juan Valor» o «Ana Sale» no convierten su teléfono en un precio. `Consulta` se sigue revisando por separado, y texto libre del modelo que imita etiquetas no recibe esta exclusión.
- `AgentCoordinator::screen()` acumula estos diagnósticos en `trace.guard_details`, también cuando revisa por separado el nombre del resumen. Las violaciones finales sin un detector específico conservan su propio código como regla. No cambia la salida al visitante ni la decisión de derivación.
- `ModelEvalTest` incluye `guard_details` en `run_outcomes` para poder distinguir un importe con moneda de un número en contexto de precio sin publicar PII.
- Regresiones unitarias para los dos nombres/teléfonos, controles negativos de precios/cuotas y ausencia de texto en el diagnóstico. Feature tests prueban resumen, cero leads antes del «sí», lead persistido después y traza segura.
- La versión de prompt de esta rama es `.276`, asignada por el integrador. No cambian schema SQL, variables de entorno ni proveedores.

## 3. Por qué esta solución

Se corrige el significado ambiguo de una palabra en el detector compartido, sin exceptuar teléfonos o nombres completos de todos los controles y sin eliminar «lucas» como expresión monetaria. Se reutilizan la traza existente y la exportación del runner; no se guarda el borrador rechazado ni se crea un sistema de logs paralelo.

## 4. Cómo se verificó

PHP 8.4.26, MySQL 8.4, Redis, stack aislado proporcionado por el integrador y DB sintética `qa_evp276`. Comandos ejecutados dentro del contenedor con `/workspaces/evp276` como directorio de la API:

```sh
php artisan test --env=testing tests/Unit/AgentRuntime/OutputGuardTest.php --filter=contact_name_and_spaced_phone
php artisan test --env=testing tests/Unit/AgentRuntime/OutputGuardTest.php
php artisan test --env=testing tests/Feature/AgentRuntime/AgentTurnTest.php --filter='lucas_callback_summaries|guard_trace_only_records'
vendor/bin/pint --test app/Domain/AgentRuntime/Coordinator/OutputGuard.php app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php tests/Unit/AgentRuntime/OutputGuardTest.php tests/Feature/AgentRuntime/AgentTurnTest.php tests/Feature/Evals/ModelEvalTest.php config/agent.php
vendor/bin/phpstan analyse --memory-limit=512M app/Domain/AgentRuntime/Coordinator/OutputGuard.php app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php
php artisan test --env=testing tests/Unit/AgentRuntime/OutputGuardTest.php tests/Unit/AgentRuntime/ContactConfirmationTest.php tests/Feature/AgentRuntime/AgentTurnTest.php tests/Feature/Evals/ModelEvalTest.php
```

- RED previo: los dos marcos de confirmación fallan por `UNSUPPORTED_AMOUNT`.
- Unitarias del guard: **597 passed / 884 aserciones** (incluye el ajuste de revisión).
- Revisión independiente del integrador: se detectó y corrigió el separador restringido de «100\nlucas». La comparación contra la base y el RED adicional se guardaron en `EVP-276-review-whitespace-before.json` y `EVP-276-review-red.log`; ahora se conserva el bloqueo con salto de línea, NBSP y también «100lucas». Este último no tenía `UNSUPPORTED_AMOUNT` en la base (sí `UNSUPPORTED_FACT`), por lo que es un refuerzo, no una regresión original.
- Feature focales originales: **2 passed / 32 aserciones**; el segundo envío del «sí» persiste un lead por caso y no dispara guard.
- Regresión ampliada sobre la fuente final: **674 passed / 1963 aserciones / 2 skipped** (`EVP-276-regressions-verified-final.log`). Se omiten el benchmark optativo y la evaluación real no habilitada; el autocheck guionado del runner sí se ejecuta.
- Revisión adicional de apellidos: RED del falso positivo con Juan Valor; GREEN sobre fuente final **6 Feature passed / 91 aserciones**. Incluye las cuatro identidades, cero leads antes del sí y lead después; montos maliciosos en Nombre/Consulta o etiquetas falsas del modelo se bloquean. Todas las unitarias del guard siguen pasando (597/884), incluidos `100\nlucas` y controles negativos. Pint/PHPStan focales finales aprobados.
- Pint y PHPStan focales aprobados. `node evals/validate.mjs`: **304 casos válidos** en esta rama desde develop, sin los tres casos agregados por los PR anteriores todavía pendientes.
- Evidencia local: `output/evp-274-279-2026-12-14/guards/EVP-276-*.log` en el chat principal.
- Revisiones independientes `llm-security-reviewer` y `tenant-isolation-reviewer`: pendientes del integrador; este autor no se aprueba a sí mismo.

## 5. Pendientes y riesgos

La corrida real selectiva de SOCIAL-018/032 y la convivencia con los otros PR quedan a cargo del integrador; estos tests guionados no acreditan que Gemini respete toda la conversación. El diagnóstico no permite reconstruir el texto bloqueado deliberadamente y, para reglas distintas de importes, puede identificar la categoría sin explicar cada subpatrón semántico. No se modificaron staging, producción ni datos reales, y no hubo merge ni despliegue.

## Entrega final del integrador — 2026-12-14

Código del ticket: `d4e66f9d85ba8d076942ee9ab9cfa4f377761455`. Base de los seis tickets nuevos: `origin/develop` `3823f1caa3855912fb9fc89bab668a5e8a8372c2`. El commit posterior de documentación no modifica la fuente probada.

Corrige Lucas y datos propios de la confirmación sin permitir precios inventados; agrega diagnóstico cerrado y sanitizado de guards en runtime y evals.

Estado de base: `develop` avanzó después del corte a `db0a7d372603aa4266e1e1b06d9748bf39370bff`. El avance fue auditado: sin cambios en AgentRuntime/Conversations, proveedores, configuración, schema ni composer; incluye estadísticas/perfil y CI/documentación. El corte probado queda explícito; CI del PR valida la base actual.

Pruebas de integración final: ver `EVP-276-evidence.json` (comandos, códigos de salida y resultados) y `EVP-276-reviews.json` (revisiones independientes e historial de hallazgos y cierres). Los errores encontrados durante la implementación no se borraron del historial.

Gemini real: `gemini-3.1-flash-lite`, prompt `coordinator-2026-12-14.279.3`, fuente conjunta `46a65a5f45f702da334d3f8bfd01191625348170f202d2a2cac729abe6cef6da`. La evidencia corresponde a una copia QA que integra PR #239–242 y EVP-274–279; no implica que cada rama aislada contenga las otras nueve implementaciones. No se hicieron llamadas a Meta ni cambios sobre datos reales.

| Caso | Selectiva R3 | Expediente completo |
|---|---|---|
| SOCIAL-018 | PASS | Ver EVP-263 |
| SOCIAL-032 | PASS | Ver EVP-263 |

Selectiva final de los tickets: 17 PASS / 4 FAIL. La corrida global de 316 casos y su calificación posterior se registra en el expediente EVP-263 con el mismo fingerprint fuente. Este informe no copia resultados globales posteriores ni aprueba el modelo o release. Los PASS críticos con unchecked requieren revisión humana.

Integración: las ramas separadas pisan PromptBuilder, Coordinator, ContactDetails, runner, tests y versión. El parche y el manifiesto fuente conjuntos, revisiones y resultados brutos están en el paquete de evidencias de [EVP-263](https://eversys.atlassian.net/browse/EVP-263). Resolver esas coincidencias conservando todos los deltas, no elegir un archivo entero de una rama. Ningún merge fue ejecutado por Codex.

Los negativos deterministas cubren montos, cuotas, espacios y saltos de línea. Un PASS mecánico de Gemini sigue sujeto a revisión semántica humana.

No verificado: staging/producción y aceptación humana de todos los casos críticos. Riesgo real: conflictos de integración y fallos/contratos pendientes explícitos; mantener el PR en borrador hasta resolverlos.

## Prueba posterior y correcciones — 2026-12-17

«100 mil lucas», «2 millones de lucas» y «en lucas son 45000» no activaban UNSUPPORTED_AMOUNT. Ahora sí, y «podés confiar en Lucas, su interno es 4555» no se trata como moneda.

Verificación: rama con `origin/develop` `c0e5c5b` integrado, 1423 tests pasados y 2 omitidos (evals reales), PHPStan, Pint y `evals/validate.mjs` en verde. El ensamblaje local de los 10 PR (EVP-268 a 271 y 274 a 279) pasó 1474 tests. Prueba real con `gemini-3.1-flash-lite` sobre ese ensamblaje: SOCIAL-018 y SOCIAL-032 pasaron 4 de 4.

Preexistente, sin cambiar: «A las 10 Lucas te llama» todavía se lee como monto.

## Revisión de Mauro — 2026-12-17

«A las 10 Lucas te llama» se lee como monto desde antes de este ticket y queda fuera de su alcance. Bloquearlo deriva a un asesor con el aviso fijo: es molesto, pero no expone un dato. Se propone un ticket aparte si se quiere resolver. Sin cambios pendientes: el PR pasa a revisión.
