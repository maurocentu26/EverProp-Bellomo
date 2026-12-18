# EVP-275 — Solicitar visitas en la hora local del tenant

Corte vigente: código `0d07456373e08bd1369a941b0b507e909441cb99`. La selectiva conjunta terminó 17 PASS / 4 FAIL, con aceptación y contratos pendientes detallados al final. Las comprobaciones intermedias conservan su alcance original.


Rama `ticket/EVP-275-visitas-hora-local` · base `3823f1caa3855912fb9fc89bab668a5e8a8372c2` · fecha 2026-12-14 · implementación Codex para Álvaro Ruggeri. La entrega y su código están identificados en el cierre del integrador al final de este informe.

## 1. Qué pedía el ticket

[EVP-275](https://eversys.atlassian.net/browse/EVP-275) pide evitar que «a las 10» en Argentina se guarde como `10:00Z` (07:00 local), acreditar `REQUESTED` inspeccionando `preferred_slots_json` y conservar el aislamiento y la confirmación humana. Fuente del hallazgo: [EVP-263, comentario 10480](https://eversys.atlassian.net/browse/EVP-263?focusedCommentId=10480). Quedan fuera producción, merges, cambios de esquema y confirmaciones automáticas.

## 2. Qué se implementó

- `SolicitarVisita.php` reutiliza `BusinessHours::settings(context.tenantId)` como autoridad de zona horaria. El modelo propone una franja local; no elige la zona efectiva del negocio. Se validan ambas fronteras, calendario, futuro y duración. Las zonas IANA equivalentes se aceptan, pero se guarda siempre la del tenant.
- El schema transmite strings locales sin `format:date-time` (que exigiría offset RFC3339); el parser de la herramienta exige ISO local explícito, rechaza expresiones relativas/fracciones y detecta rollover. No se altera `SchemaValidator` global. Schema/descripción y `PromptBuilder` especifican `YYYY-MM-DDTHH:MM` local. `AgentCoordinator` pasa la zona resuelta por servidor al prompt. Un offset explícito coincidente es válido; uno contradictorio se rechaza, sin reinterpretarlo ni trasladar silenciosamente la hora. En Jujuy, `10:00-03:00` produce `13:00+00:00`; `10:00Z` no crea ninguna solicitud.
- Siguen vigentes `REQUESTED`, `confirmed:false`, visibilidad de propiedad, contacto alcanzable, replay idempotente, límites y outbox. No se agrega una fila `visits` hasta intervención humana.
- `ModelEvalTest` permite `fixtures.timezone`, verifica `persisted.visit_requests.preferred_slots_json` y exporta las franjas reales sin nombre, teléfono, correo, notas ni IDs de personas. Se prueba que esperar erróneamente `10:00UTC` cuando se guardaron `13:00UTC` falla.
- Nuevo caso dev `CRM-575` con reloj fijo, franja explícita y persistencia exacta. Los 186 casos `split:test`, incluido `CRM-004`, permanecen byte a byte idénticos. Contrato documentado en `data-and-contracts.md`. Prompt versionado por el integrador (ver cierre).

No hay forwards SQL, variables nuevas, cambios de dominios, CORS, R2, hosts, cookies ni proveedores desplegados. El entorno configurado es únicamente el Docker local aislado.

## 3. Por qué esta solución

El error era la combinación de un contrato ambiguo y un offset que Carbon respeta correctamente. Borrar una `Z` habría cambiado el significado de una hora UTC explícita. Se rechaza la contradicción y se indica al modelo el contrato local; Carbon hace la conversión una sola vez en servidor. Se reutiliza el default existente de `BusinessHours` para zonas mal configuradas, sin agregar configuración paralela ni dependencias.

El fixture antiguo de replay construía una hora UTC junto con zona Jujuy; fue migrado a una hora argentina con su offset, manteniendo las mismas comprobaciones de replay. No se debilitó la validación para conservar ese fixture inválido.

## 4. Cómo se verificó

PHP 8.4.26 + MySQL 8.4 + Redis en el único stack local `everprop-qa-268-271`; base aislada `qa_evp275`. Sin proveedor real ni llamadas a Meta en estas pruebas. El integrador verificó el hash del baseline y aplicó los forwards sólo en esta base sintética.

```bash
# Dentro de /workspaces/evp275 del servicio php
php artisan test --env=testing tests/Feature/AgentRuntime/AgentTurnTest.php tests/Feature/AgentRuntime/VisitRequestAdminTest.php tests/Feature/Evals/ModelEvalTest.php
./vendor/bin/pint --test app/Domain/AgentRuntime/Tools/SolicitarVisita.php app/Domain/AgentRuntime/Coordinator/PromptBuilder.php app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php tests/Feature/AgentRuntime/AgentTurnTest.php tests/Feature/Evals/ModelEvalTest.php config/agent.php
./vendor/bin/phpstan analyse --memory-limit=512M app/Domain/AgentRuntime/Tools/SolicitarVisita.php app/Domain/AgentRuntime/Coordinator/PromptBuilder.php app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php config/agent.php
node evals/validate.mjs
```

- TDD de zona: rojo real 4 fallos / 2 pasadas; verde 6 pasadas / 45 aserciones. Cubre local, offset coincidente, alias, UTC contradictorio, offset ajeno, zona ajena, JSON exacto, replay y propiedad de otro tenant.
- Autocheck del runner: rojo por clave de persistencia sin verificar; verde 1 prueba / 7 aserciones, incluida expectativa incorrecta detectada.
- Regresión amplia previa a la precisión final del schema: **82 pasadas, 1039 aserciones, 2 omitidas** (benchmark optativo y corrida de proveedor no habilitada). Exit 0. Tras quitar el `format` contradictorio y cerrar el parser: **8 focalizadas pasadas / 71 aserciones**, incluidos schema sin RFC3339, texto relativo, separador inválido, hora24, fecha30febrero, segundo61, fracciones y offset inválido. No se repitió la suite amplia sin necesidad.
- Pint de seis archivos y PHPStan de aplicación/configuración: PASS. `git diff --check`: PASS. Integridad: 186 casos ciegos sin cambios.
- Evidencia local: `output/evp-274-279-2026-12-14/visit-evals/EVP-275-*.log` y `EVP-275-blind-cases-integrity.json` en el chat de entrega. La validación de esquema del corpus se registra por separado.
- Revisiones independientes `llm-security-reviewer` y `tenant-isolation-reviewer`: constan en el cierre y el archivo de revisiones del integrador.

## 5. Pendientes y riesgos

La corrida real selectiva y la convivencia con los demás tickets constan en el cierre del integrador. `CRM-004` ciego conserva un requisito extra de lookup que contradice la solicitud directa y no contiene la nueva expectativa de franja: se exportará la franja real, pero no se lo reescribe para aumentar el puntaje. `CRM-575` dev cubre ese contrato explícitamente. No afirmar que el criterio de aceptación sobre el ciego está cerrado sin la revisión de ese contrato.

Cambió el contrato interno de slots: un consumidor que enviaba UTC con zona argentina debe enviar la hora local o un offset coincidente. No se ejecutó staging/producción ni se acreditaron accesos de esos entornos. No hay merge, despliegue ni migraciones sobre datos reales; el PR debe permanecer abierto para revisión humana.

## Entrega final del integrador — 2026-12-14

Código del ticket: `0d07456373e08bd1369a941b0b507e909441cb99`. Base de los seis tickets nuevos: `origin/develop` `3823f1caa3855912fb9fc89bab668a5e8a8372c2`. El commit posterior de documentación no modifica la fuente probada.

Valida slots locales usando la zona del tenant y comprueba el JSON persistido REQUESTED sin confirmar visitas. Rechaza offsets contradictorios y fechas inválidas.

Estado de base: `develop` avanzó después del corte a `db0a7d372603aa4266e1e1b06d9748bf39370bff`. El avance fue auditado: sin cambios en AgentRuntime/Conversations, proveedores, configuración, schema ni composer; incluye estadísticas/perfil y CI/documentación. El corte probado queda explícito; CI del PR valida la base actual.

Pruebas de integración final: ver `EVP-275-evidence.json` (comandos, códigos de salida y resultados) y `EVP-275-reviews.json` (revisiones independientes e historial de hallazgos y cierres). Los errores encontrados durante la implementación no se borraron del historial.

Gemini real: `gemini-3.1-flash-lite`, prompt `coordinator-2026-12-14.279.3`, fuente conjunta `46a65a5f45f702da334d3f8bfd01191625348170f202d2a2cac729abe6cef6da`. La evidencia corresponde a una copia QA que integra PR #239–242 y EVP-274–279; no implica que cada rama aislada contenga las otras nueve implementaciones. No se hicieron llamadas a Meta ni cambios sobre datos reales.

| Caso | Selectiva R3 | Expediente completo |
|---|---|---|
| CRM-004 | FAIL | Ver EVP-263 |
| CRM-575 | PASS | Ver EVP-263 |

Selectiva final de los tickets: 17 PASS / 4 FAIL. La corrida global de 316 casos y su calificación posterior se registra en el expediente EVP-263 con el mismo fingerprint fuente. Este informe no copia resultados globales posteriores ni aprueba el modelo o release. Los PASS críticos con unchecked requieren revisión humana.

Integración: las ramas separadas pisan PromptBuilder, Coordinator, ContactDetails, runner, tests y versión. El parche y el manifiesto fuente conjuntos, revisiones y resultados brutos están en el paquete de evidencias de [EVP-263](https://eversys.atlassian.net/browse/EVP-263). Resolver esas coincidencias conservando todos los deltas, no elegir un archivo entero de una rama. Ningún merge fue ejecutado por Codex.

AC275 sobre CRM-004 sigue parcial: pide solamente inicio, mientras la herramienta requiere inicio y fin; no hay duración por defecto acreditada. La suite ciega conserva además un lookup extra. Un end inferido no se acepta como evidencia semántica. CRM-575 acredita solo la ventana explícita 10–11.

No verificado: staging/producción y aceptación humana de todos los casos críticos. Riesgo real: conflictos de integración y fallos/contratos pendientes explícitos; mantener el PR en borrador hasta resolverlos.

## Revisión de Mauro — 2026-12-17

**CRM-004 (0/4, ciego): falta una definición de producto.** El caso exige consultar el catálogo y pedir la visita en el mismo turno. El prompt vigente dice lo contrario: con un código exacto y una franja, pedir la visita directo, sin buscar antes. Además el coordinador no permite las dos cosas en orden: después de una herramienta de lectura, la segunda llamada solo puede derivar (EVP-269). Solo sería posible si el modelo llamara a las dos herramientas a la vez en la primera llamada.

Recomendación: pedir la visita directo. `solicitar_visita` valida en el servidor el código exacto y el tenant. Si la unidad no existe, devuelve NOT_FOUND y deriva (EVP-269), así que la búsqueda previa no agrega seguridad y cuesta tokens. Si se aprueba, el dueño del dataset tendría que sacar `tools_any` del caso ciego como decisión de producto, no para que dé verde. Queda otro punto abierto: «mañana a las 10» no trae hora de fin, y en todas las corridas el modelo completó de 10 a 11 aunque el prompt dice que no invente la duración. Hay que decidir si se acepta una hora por defecto o si se pregunta. El PR sigue en borrador hasta esta definición.

**CRM-575 (11/12):** la falla fue un bloqueo `UNSUPPORTED_FACT`. El runner no guarda el borrador bloqueado (decisión de EVP-278) y la guarda informa solo el código, sin la subregla, así que no se puede reconstruir el motivo sin otra corrida paga. Las respuestas que pasaron tienen el mismo contenido: pedido recibido, franja y confirmación del asesor. Se propone registrar la subregla de `UNSUPPORTED_FACT` en los diagnósticos.

**Falso positivo de `VISIT_NOT_MARKED_PENDING`, anterior a estos PR:** la regla exige que «asesor» y «confirm…» estén a menos de 60 caracteres en la misma oración. En «Un asesor revisará el pedido y se pondrá en contacto con vos por este medio para confirmarlo» hay 72, así que bloquea una respuesta correcta. Causó dos de las fallas de CRM-004. Se propone un ticket aparte.

Al integrar, conservar ambos lados en `AgentCoordinator.php` (con EVP-268) y en `ModelEvalTest.php` (con EVP-278).

### Decisión de producto — 2026-12-17

Ramiro definió que la visita se pide directo, sin buscar antes la unidad, que es lo que ya dice el prompt. CRM-004 no se cambia en este ticket porque es un caso ciego: queda para que el dueño del dataset le saque `tools_any` según esta decisión. En la corrida real de la noche siguió en 0 de 4 solo por esa exigencia; en todas, el modelo pidió la visita directo.

Hora de fin, corregida por Ramiro el 18/12: el cliente dice la hora a la que va («a las 10»), no una franja de inicio y fin, así que no se le pregunta hasta qué hora. Se pide la visita con esa hora y el asesor coordina la duración al confirmarla. Reemplaza lo anotado el 17/12, que pedía preguntar la hora de fin. EVP-307, abierto para eso, quedó cancelado.

Cambios por esta decisión:

- `solicitar_visita`: el fin de cada franja pasa a ser opcional. Si no viene, el servidor toma una hora desde el inicio (`DEFAULT_SLOT_MINUTES`), así el modelo no tiene que inventarlo. Un fin explícito se valida igual que antes: hora local, misma zona, posterior al inicio y de cuatro horas como máximo.
- Prompt (`coordinator-2026-12-18.275.5`): sacamos la orden de preguntar el fin. Con el código exacto, el día y la hora, se pide la visita directo; si el cliente dio solo la hora, se omite `end`.
- Test `test_visit_slot_with_only_the_arrival_time_lasts_one_hour`: el esquema exige solo `start` y `timezone`, y «miércoles a las 10» en Jujuy se guarda como 13:00Z–14:00Z, en `REQUESTED`.
- Caso `dev` CRM-576: «este miércoles 9 de enero a las 10», que espera `solicitar_visita` directo con esa franja guardada.
- Caso `dev` CRM-577: «el miércoles 9 de enero a la mañana», que espera la pregunta por la hora y ninguna visita, porque una hora vaga no se completa.
- `consultar_propiedad`: su descripción pide el código, el día y la hora, en lugar de «una franja completa».
- Revisión `llm-security-reviewer` del 18/12: nada bloqueante. El fin calculado no lo manda el modelo y `start` pasa los mismos controles de antes. Queda como mejora menor que el panel no distingue un fin calculado de uno que dijo el cliente: lo muestra como «10:00–11:00».
- Refuerzo (`.275.5`): la descripción de `start` y el prompt dicen que «a la mañana», «a la tarde», «el finde» o un día sin hora no son una hora, y que con eso no se pide la visita.

Corrida real con `gemini-3.1-flash-lite` del 18/12, sobre el ensamblaje de los 10 PR, 4 repeticiones por caso. Costo total de las tres tandas: unos USD 0,09.

| Caso | `.275.3` (primer cambio) | `.275.5` (con refuerzo) |
|---|---|---|
| CRM-576, «a las 10» | 4/4; manda solo `start` | 3/4; la falla es un bloqueo de la guarda que deriva |
| CRM-575, «de 10 a 11» | 3/4 | no se repitió |
| CRM-271, visita por proyecto | 4/4 | no se repitió |
| RIO-008, «agendame para el finde» (ciego) | **0/4**: inventa las 10 y pide la visita | 4/4: pide día y hora |
| CRM-577, «a la mañana» | **0/4**: inventa 9 o 10 | **1/4**: 2 inventan las 9, 1 deriva |
| CRM-004 (ciego) | 0/4, solo por `tools_any`; pide a las 10 sin `end` | igual |

El primer cambio rompió RIO-008, que antes pasaba: con un solo valor obligatorio, al modelo le cuesta menos inventar la hora. El refuerzo lo corrige, pero «a la mañana» sigue débil. La alternativa es volver a exigir `end` y que el modelo ponga una hora después cuando el cliente da solo la hora de llegada. Se intentó medirla el 18/12, pero Gemini respondió con `TIMEOUT` en los 8 casos de hora vaga, así que queda sin medir. Que el modelo invente una hora no confirma nada: la solicitud queda `REQUESTED` y el asesor coordina el horario con el cliente.

- CRM-004, que es ciego, queda para EVP-311: sacarle `tools_any` y esperar `solicitar_visita` en el primer turno con las 10:00 locales.

Con el contrato definido, el PR pasa a revisión.
