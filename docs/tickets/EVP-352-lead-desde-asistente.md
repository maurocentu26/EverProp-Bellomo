# EVP-352 — Todo cliente que deja contacto o deriva desde redes entra al CRM

- **Ticket:** EVP-352 (En curso, Mauro)
- **Rama:** `ticket/EVP-352-lead-desde-asistente`, desde `develop` (`cd7b5244`)
- **Riesgo:** `ia`, toca CRM
- **Fecha:** 2026-12-23

## Problema

En la prueba de punta a punta del 23/12 sobre `main` (`bb58490`), con Gemini real y 7 recorridos × 3 corridas, el flujo «contactame + datos + sí» creaba el lead en los tres canales. Sin embargo, justo los clientes más calificados no llegaban al CRM:

1. **El teléfono no entraba al campo.** En `derivar_a_asesor`, el modelo escribía el teléfono dentro de `summary` («Contacto: Martín, +54 9 388 555 0102»). El gateway borra los teléfonos y mails del texto libre antes de ejecutar la herramienta (EVP-113), así que el número se perdía. Además, un número nacional («3885550103», «0388 15 …») quedaba como `profile_json.declared_phone` y no en `phone_e164`, que es lo que muestra el panel.
2. **Derivar en Instagram o Messenger sin teléfono ni mail no creaba lead.**
3. **Nombres inventados.** «Usuario», «cliente», «Yo» o «(Nombre del visitante)» llegaban a `contacts.display_name`.
4. **El lead llegaba sin calificación.** Quedaba `qualification=UNQUALIFIED`, `priority=NORMAL` y `notes` vacío aun con `QUALIFIED_LEAD`. Lo que contó el cliente solo viajaba en eventos del outbox (`LEAD_CONTACT_CAPTURED`) que no tienen consumidor, así que el asesor no lo veía en el lead.

## Cambios

Todo se resuelve en el servidor y no depende de que el modelo obedezca el prompt.

| Archivo | Cambio |
|---|---|
| `app/Domain/AgentRuntime/Tools/ContactDetails.php` | `fromVisitor()`: antes de borrar el texto libre, pasa al campo el teléfono o mail que el modelo dejó solo en `summary`/`notes`, **solo si el visitante lo escribió** en esta conversación (mismo canal, tenant y conversación). Descarta un `contact_name` que el visitante no escribió o que es genérico («usuario», «cliente», «yo»…). `phoneBacked()`/`emailBacked()` comparan también en E.164 («+54 9 388 555 0102» = «388 555 0102»). `e164()` usa `PhoneNumber::e164`, la misma regla que el panel (EVP-135/176). `nameless()` pone «Sin nombre - IG/WPP/Messenger/WEB». `annotateLead()` deja en `leads.notes` lo dicho, rotulado `[Asistente, dicho por el visitante]`, y con `QUALIFIED_LEAD` sube a `QUALIFIED` y prioridad `HIGH` sin bajar lo que puso un asesor. |
| `app/Domain/AgentRuntime/Tools/ToolGateway.php` | Llama a `fromVisitor()` una sola vez, antes de la redacción, para toda herramienta con campos de contacto (`derivar_a_asesor`, `registrar_contacto`, `registrar_interes`, `solicitar_visita`). |
| `app/Domain/AgentRuntime/Tools/DerivarAAsesor.php` | Descarta teléfonos o mails que el visitante no escribió. En Instagram, Messenger y WhatsApp crea el lead aunque no haya teléfono ni mail, porque la cuenta del canal ya es la vía de contacto. Después del lead aplica `nameless()` y `annotateLead()`. |
| `RegistrarContacto.php`, `RegistrarInteres.php` | Mismo nombre por canal y nota en el lead. |
| `ContactConfirmation.php` | En un pedido de llamada solo se exige el teléfono. Pedir un nombre que el cliente no da trababa el lead, y ahora entra como «Sin nombre - <canal>». |
| `everprop-public/src/lib/everprop-api.ts` | El origen del lead muestra «Instagram», «Messenger» o «Chat web» en lugar de `INSTAGRAM_DM`, `FACEBOOK_MESSENGER` o `WEB_CHAT`. |

Decisiones:

* **Etiquetas de canal:** IG (Instagram), WPP (WhatsApp), Messenger (Facebook Messenger) y WEB (chat web). El pedido decía «FACEBOOK/Messenger»: hoy no hay otro canal de Facebook que Messenger.
* **Web sin datos:** en el chat web, derivar sin teléfono ni mail sigue sin crear lead, porque no hay forma de volver a contactar al visitante. La conversación queda en la bandeja.
* **Calificación:** `QUALIFIED` y prioridad Alta solo con `QUALIFIED_LEAD`, es decir, cuando el cliente dijo qué busca, cómo pagaría y qué quiere hacer. En los demás casos el lead llega con la nota de lo que dijo y queda «sin calificar», porque no hay datos para afirmar otra cosa. El panel hoy no muestra `qualification`, pero sí la prioridad y las notas.

## Pruebas

* `tests/Feature/AgentRuntime/RegistrarContactoTest.php` suma tres tests:
  * `test_qualified_handoff_moves_the_visitors_phone_to_its_field_and_qualifies_the_lead`
  * `test_handoff_ignores_contact_data_the_visitor_never_wrote`: negativo, incluye datos de otro tenant.
  * `test_placeholder_names_are_dropped_and_the_lead_is_named_by_channel`
* Tests actualizados al comportamiento nuevo:
  * número nacional → E.164;
  * derivación en IG y Messenger → lead «Sin nombre - IG» o «Sin nombre - Messenger» con nota;
  * un nombre que el visitante no escribió no llega al resumen. Por eso ya no puede «contrabandear» datos de propiedades.
* Resultados en MySQL 8.4 aislado (stack `everprop-evp308`):
  * `tests/Feature/AgentRuntime`, `tests/Feature/Conversations`, `tests/Feature/CRM` y `tests/Unit/AgentRuntime`, después de los arreglos de la revisión: **1202 pasan, 1 omitido, 0 fallan** (25/12).
  * `pint --test` sobre los archivos PHP cambiados: PASS.
  * `phpstan` sobre `app/Domain/AgentRuntime/Tools`: sin errores.
* La base de tests del stack local tenía `ck_users_role` desactualizado, por una importación parcial anterior de esta sesión. Se reaplicó solo ahí `2026-11-26.002_assistant_tester_role.sql`, que es idempotente. No es un cambio del repo.

## Corridas reales con Gemini

### Entorno

* Stack Docker local `everprop-evp308`, montado sobre el código de esta rama.
* Gemini real `gemini-3.1-flash-lite`, proyecto en Nivel 1.
* Datos sintéticos: los 7 recorridos E2E de la prueba del 23/12, en web, Instagram y Messenger.
* Fechas: 23/12 y 24/12.
* Corridas:
  * 1 a 3: los 7 recorridos, con el scheduler local encendido.
  * 6 a 8: los 7 recorridos, con el scheduler local detenido.
  * 4 y 5: solo los recorridos de Messenger y el web calificado.

### Resultado por recorrido

Las tres columnas de datos cuentan corridas en las que el turno se completó, sin cortes de Gemini ni del entorno.

| Recorrido | Qué hace el cliente | Lead creado | Datos en el CRM |
|---|---|---|---|
| E2E-WEB-1 | Da nombre y teléfono, y confirma | 5 de 5 | `phone_e164` = +5493885550101, nombre, notas, Sin calificar / Normal |
| E2E-IG-3 | Pide que lo llamen, da nombre y teléfono, y confirma | 6 de 6 | `phone_e164` = +5493885550104, nombre, notas |
| E2E-MSG-2 | Da nombre y mail, y confirma | 4 de 4 | mail en su campo, nombre, notas |
| E2E-IG-1 | Calificado, sin nombre ni teléfono | 4 de 6 | «Sin nombre - IG», **Calificado / Alta**, notas con lo que busca, cómo paga y que quiere visitar |
| E2E-MSG-1 | Pide hablar con alguien | 3 de 3 | «Sin nombre - Messenger», Sin calificar / Normal, notas |
| E2E-IG-2 | Calificado y deja su teléfono | 2 de 6 | `phone_e164` = +5493885550103, «Sin nombre - IG», **Calificado / Alta**, notas con `[contacto omitido]` |
| E2E-WEB-2 | Calificado, quiere visitar y no dice día ni hora | 0 de 4 | Ver EVP-353 |

### Lectura

* **El teléfono ya entra en su campo, en E.164,** en todos los leads donde el cliente lo dio. Lo mismo vale para los números nacionales del 0388.
* **El cliente sin nombre llega igual,** como «Sin nombre - IG» o «Sin nombre - Messenger».
* **Los derivados como calificados llegan Calificado / Alta.** Los demás llegan Sin calificar / Normal, con lo que dijo el cliente en las notas.
* **En las corridas sin lead de IG-1 e IG-2,** el modelo eligió registrar el interés o el contacto, y el servidor mostró el resumen «¿Anoto tu consulta así?». El recorrido termina antes de que el cliente diga «sí», así que el lead no se crea hasta que confirma. Es el comportamiento de confirmación existente, no una pérdida.
* **E2E-WEB-2** no crea lead por los cortes de la visita sin día ni hora: un proyecto no encontrado y una hora inventada. Los corrige EVP-353.

### Cortes que no son de este ticket

* **`RUN_TIMEOUT` (corridas 1 a 3):**
  * Lo marcó el scheduler local, con `everprop:conversations:reconcile` cada minuto, sobre los turnos de la evaluación.
  * Con el scheduler detenido, en las corridas 6 a 8, no volvió a aparecer.
  * Es un artefacto del entorno de evaluación.
* **`TIMEOUT` de Gemini (Messenger en las corridas 1, 6, 7 y 8):**
  * Google no devolvió ni un byte en 20 s. En una prueba hubo llamadas que no respondieron en 60 s, y una ráfaga recibió `429 RESOURCE_EXHAUSTED`.
  * No es la cuota: el proyecto está en Nivel 1, con un límite de 4.000 solicitudes por minuto y un pico de uso de 46.
  * Pasa también en producción. El reintento y el modelo de respaldo van en **EVP-354**.

## Revisión (`tenant-isolation-reviewer` y `llm-security-reviewer`, 25/12)

Ningún bloqueante en esta rama. Lo aplicado:

* **Escritura fuera del epoch.**
  * Si un asesor toma la conversación durante la derivación, `DerivarAAsesor` ya no renombra el contacto ni marca ni anota el lead.
  * El cambio vuelve a comprobar `control_epoch` con `lockForUpdate` antes de esas escrituras.
* **Teléfono de un tercero.**
  * `fromVisitor` solo pasa un número del resumen al campo si es **el único** número respaldado.
  * Con dos («el de mi vecino… el mío…») no adivina.
* **Teléfono escondido en el nombre.**
  * Un `contact_name` con 6 o más dígitos seguidos («Ana 3885550177») no se toma.
  * Los montos en un nombre siguen llegando a `OutputGuard`, que bloquea el turno, como prueban los tests existentes.
* **Prioridad.**
  * La derivación calificada solo sube a `HIGH` un lead en `NORMAL`.
  * Un `LOW` que puso un asesor se mantiene.
* **Tests nuevos:**
  * otra conversación del **mismo** tenant no aporta datos de contacto;
  * dos números no se adivinan;
  * un nombre con teléfono no se toma.

Queda sin aplicar, como nits:
* `nameless` lee y escribe sin bloquear la fila del contacto. Ahora corre dentro de la transacción que bloquea la conversación.
* `fromVisitor` consulta los mensajes una vez por número.
* Las notas del lead crecen sin tope total.

## Pendiente
* Vincular el proyecto al lead (`lead_interests.project_id`) cuando la conversación identificó uno solo. Queda propuesto, porque hoy el servidor no tiene un proyecto confirmado por el cliente.
* Si el visitante dice su nombre pero el modelo no lo pasa en `contact_name`, el lead queda «Sin nombre - <canal>». El servidor no extrae nombres del texto libre a propósito.
* El origen «Instagram», «Messenger» o «Chat web» del panel (`everprop-public/src/lib/everprop-api.ts`) no se verificó en el navegador. Hay que verlo en staging después del merge.
