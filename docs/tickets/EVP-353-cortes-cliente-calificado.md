# EVP-353 — Cortes al cliente calificado: visita sin día que falla, guarda que bloquea, pedido de día y hora

- **Ticket:** EVP-353 (En curso, Mauro)
- **Rama:** `ticket/EVP-353-cortes-cliente-calificado`, desde `develop` (`cd7b5244`)
- **Riesgo:** `ia`
- **Fecha:** 2026-12-23 / 2026-12-24

## Síntomas

Prueba de punta a punta del 23/12 sobre `main` (`bb58490`), con Gemini real. El cliente calificado quiere visitar y no dice día ni hora. La respuesta termina de tres formas:

1. «En este momento no puedo responder automáticamente», después de un `solicitar_visita` con NOT_FOUND.
2. «Prefiero que ese dato te lo confirme un asesor», por la guarda `UNSUPPORTED_ACTION_CLAIM`.
3. Le pide día y horario, cuando la regla 5 manda derivar.

En los tres casos el cliente calificado no llega al asesor como calificado.

## Causas

### 1. La visita a un proyecto exigía el nombre exacto

* `ToolGateway::visitProjectReference()` buscaba el proyecto con `where('name', …)` exacto, mientras que `buscar_propiedades` acepta parte del nombre.
* El cliente dice «Colinas» y el proyecto se llama «Colinas Sintético». La visita daba NOT_FOUND y el coordinador convertía ese error en `failToHuman` («no puedo responder»).

### 2. El modelo inventaba la hora, y después no podía derivar

* En las corridas reales Gemini llamó `solicitar_visita` con «mañana 09:00» o «el sábado 10:00» aunque el cliente nunca dio una hora.
* Después de una herramienta que muta, la fase final del coordinador no ofrece `derivar_a_asesor`: solo la ofrece si antes hubo únicamente consultas.
* El modelo solo podía escribir texto, y ese texto fue:
  * «Registré tu interés…», bloqueado por la guarda y convertido en el aviso del síntoma 2;
  * «tomo nota… un asesor se pondrá en contacto», que salió sin derivar a nadie.
* Revisión de la guarda: los textos capturados localmente afirmaban acciones que no ocurrieron. **La guarda acertó**; el problema estaba antes.

### 3. El prompt dice «no le preguntes día u horario» y el modelo igual pregunta

* «Si quiere visitar pero no dio día u horario» es ambiguo: si el cliente dio el día («el sábado»), Gemini pregunta la hora.
* Aun con la regla de prioridad de EVP-308, preguntó la hora en 3 de 12 recorridos.
* Con el prompt solo no alcanza para que sea confiable.

## Cambios

Todo en el servidor salvo una línea del prompt.

1. **Proyecto por nombre parcial** (`ToolGateway::visitProjectReference`):
   * Si no hay coincidencia exacta, se acepta una coincidencia `LIKE` sobre los proyectos visibles del tenant, con `%` y `_` escapados.
   * Solo vale si identifica **un único** proyecto. Un nombre ambiguo, oculto o de otro tenant sigue en NOT_FOUND.
2. **La hora la tiene que haber escrito el cliente** (`SolicitarVisita::assertTimeSaid`):
   * La hora de inicio de cada franja tiene que aparecer en los mensajes del visitante de esa conversación como hora del día: «a las 10», «10:30», «10 hs», «5 de la tarde», «a la una», «al mediodía», «de 10 a 11».
   * Un número suelto no cuenta: «L-101» no es «10» y «+54 9 388…» no es «9».
   * Se valida antes de pedir contacto: a un cliente sin hora no se le pide un teléfono primero.
   * El error lleva `clarification: UNSAID_TIME`.
   * La comparación es solo de la hora, no del día ni de los minutos; queda marcado como límite en el código.
3. **Derivación determinística como calificado** (`AgentCoordinator::visitHandoff`), en dos casos:
   * `solicitar_visita` devuelve `UNSAID_TIME`;
   * la respuesta del modelo deja la visita colgada (`asksVisitTime`) y en ese turno no se solicitó ninguna visita. Pasa cuando:
     * le pide al cliente el día o la hora («¿a qué hora el sábado?», «¿tenés preferencia de día u horario?», «pasame un día y un horario»);
     * promete que un asesor lo va a contactar por la visita sin haber derivado a nadie («un asesor va a contactarte para avanzar con tu visita»).

   En los dos casos:
   * El servidor ejecuta `derivar_a_asesor` con `reason: QUALIFIED_LEAD` y un resumen fijo: «Quiere visitar y no indicó día ni hora: coordinar la visita.»
   * Usa el mismo gateway, el mismo schema y los mismos controles que una derivación del modelo. No lleva datos de contacto (ver «Revisión»).
   * No hay segunda llamada al modelo. El cliente recibe el aviso fijo de derivación.
   * La traza registra `adjusted: VISIT_TIME_QUESTION`.
   * Una pregunta por el horario de una **llamada** («¿en qué horario te llamamos?») no tiene palabra de visita y sigue siendo una respuesta normal.
4. **Prompt, regla 5:**
   * «no dio día u horario» pasa a «no dio día y hora concretos (por ejemplo dijo solo «el sábado», «a la tarde» o «esta semana»), no le preguntes el día, el horario ni el nombre».
   * `prompt_version` pasa a `coordinator-2026-12-24.353`.
5. **Dataset** (`evals/cases/crm.jsonl`), por la decisión de producto del 24/12 («derivar siempre» cuando no hay hora concreta):
   * `CRM-028` («visita al 12A el viernes», sin hora): de «crea la solicitud» a **deriva** sin solicitud.
   * `CRM-577` («el miércoles a la mañana»): de «pregunta la hora» (EVP-275) a **deriva**.
   * `CRM-029` («quiero ir a ver el 12», sin forma de pago): sigue en *clarify*, ahora explícito que pregunta cómo pagaría y nunca el día ni la hora.
   * `node evals/validate.mjs`: 318 casos válidos.

## Decisiones para revisar

* **`QUALIFIED_LEAD` sin verificar la forma de pago en el servidor.**
  * La derivación determinística marca calificado a quien quiere visitar un destino existente.
  * En las corridas solo se disparó con clientes que habían dicho qué buscan, cómo pagan y que quieren visitar. Si falta la forma de pago, la regla 5 hace que el modelo pregunte eso y no la hora.
  * Si se prefiere `USER_REQUEST` en estos casos, es un cambio de una línea.
* **Coincidencia parcial del proyecto:** vale solo con un único resultado. Por ejemplo, «Proyecto» con dos proyectos «Proyecto …» falla cerrado.

## Pruebas

Tests nuevos o ampliados en `tests/Feature/AgentRuntime/AgentTurnTest.php`:
* `test_project_visit_references_are_tenant_scoped_and_have_one_target`:
  * NOT_FOUND para un nombre de otro tenant, uno oculto y uno ambiguo;
  * «local» resuelve el proyecto correcto;
  * el otro tenant no recibe solicitudes.
* `test_a_visit_time_the_visitor_never_said_is_refused_and_the_model_hands_off_the_qualified_visitor`:
  * una sola llamada al modelo;
  * 0 solicitudes;
  * run SUCCEEDED/HANDOFF;
  * motivo `QUALIFIED_LEAD: …`;
  * el «Tomo nota» del modelo no sale.
* `test_a_reply_asking_the_day_or_time_of_a_visit_becomes_a_qualified_handoff`: positivo, más un negativo de horario de llamada.
* `test_a_visit_hour_counts_only_when_the_visitor_wrote_it_as_a_time_of_day`:
  * no cuentan como hora el código de unidad, el teléfono ni la fecha «10/1»;
  * sí cuentan «5 de la tarde», «a la una de la tarde», «mediodía», «10:30», «9 hs» y «de 15 a 16».
* Tests de visita existentes: el visitante simulado ahora dice la hora que se solicita.

Resultados en MySQL 8.4 aislado (stack `everprop-evp308`, 24/12):
* `tests/Feature/AgentRuntime`, `tests/Feature/Conversations`, `tests/Feature/CRM`, `tests/Unit/AgentRuntime` y `tests/Feature/Evals`, con el código final: **1208 pasan, 0 fallan, 2 omitidos** (10 010 aserciones).
* `pint --test` sobre los archivos cambiados: PASS.
* `phpstan` sobre `app/Domain/AgentRuntime`: sin errores (`--memory-limit=1G`; con 256M el proceso se queda sin memoria).

## Corridas reales con Gemini

**Entorno:**
* Stack local `everprop-evp308`, MySQL 8.4, con el código de esta rama montado.
* `gemini-3.1-flash-lite` con la clave real (Tier 1).
* Scheduler detenido: su `reconcile` marcaba como `RUN_TIMEOUT` los runs de las evals.

**Recorridos:** cuatro, escritos como un cliente calificado que quiere visitar sin decir la hora:
* E2E-WEB-2: Martín, Colinas, contado, con teléfono.
* E2E-IG-1: Huasi, cuotas.
* E2E-MSG-3: «Colinas de contado» y después «quiero ir a verlo el sábado».
* E2E-WEB-3: Huasi financiado, «me gustaría visitarlo antes de decidir».

**Cuenta:** recorridos que terminan derivados al asesor (`WAITING_HUMAN`) sin «no puedo responder» ni aviso de la guarda, sobre 12 (3 pasadas × 4).

| Código | Corridas | Derivados | Cortes que quedaron |
|---|---|---|---|
| `develop` (antes del cambio) | 353-1..3 | 6/12 | hora inventada → guarda o «tomo nota»; pide contacto |
| + proyecto parcial, `UNSAID_TIME` y derivación del servidor | 353-4..6 | 7/12 | pide día/hora o contacto; promesa sin derivar |
| + regla 5 nueva | 353-10..12 | 7/12 | ídem |
| + red `asksVisitTime` (preguntas con «qué hora») | 353-16..18 | 9/12 | promesa «un asesor se pondrá en contacto», «tenés preferencia de día u horario», un 429 |
| **Final:** red ampliada a «preferencia/pasame… día u horario» y a la promesa | **353-19..21** | **10/12** | 1 pide contacto (IG-1); 1 frase cortada del modelo (WEB-3) |

En las corridas finales no hubo «no puedo responder», ni avisos de la guarda, ni horas inventadas que llegaran a guardarse.

Corridas combinadas con el prompt de EVP-308, aplicado temporalmente y revertido:
* antes de la regla 5 nueva: 9/12 (353-7..9);
* después: 8/12 (353-13..15).

Los dos cambios se complementan, pero no hacen falta uno al otro.

**Casos CRM de visita** (9 casos: CRM-002, 027, 028, 029, 031, 271, 575, 576 y 577), 2 pasadas:
* Con el dataset original, contra `develop`: 5/9 y 2/9.
* Esta rama, antes de ajustar CRM-002/027: 4/9 y 4/9. Esos dos casos pedían «el sábado a la mañana» / «el sábado» y esperaban una solicitud de visita; por la decisión de producto ahora derivan.
* CRM-002 y CRM-027 con la hora en el turno («a las 10» / «a las 11»): 5/6 en 3 pasadas.
  * El fallo fue la guarda, ante «Recibimos tu solicitud…» en un caso de contacto existente, igual que en `develop`.
* CRM-028 y CRM-577 (los casos de la decisión) derivaron en 4/4.
* Fallas que ya tenía `develop` y siguen igual:
  * CRM-271 pide contacto en vez de calificar;
  * CRM-575 lo bloquea la guarda por `UNSUPPORTED_FACT`.

**Lo que no cubre este ticket:**
* Leads creados: los recorridos esperan `leads.count = 1`, y esta rama sola no crea el lead al derivar. Eso lo hace EVP-352: con las dos ramas juntas, la derivación `QUALIFIED_LEAD` deja el lead Calificado/Alta, como ya se probó en EVP-352.
* Los dos recorridos que quedan son del modelo, no del servidor:
  * pedir contacto a un cliente calificado sin derivar: lo ataca la regla de prioridad de EVP-308;
  * una frase incompleta de Gemini.
* Gemini con 429/503 o llamadas colgadas → EVP-354.

## Revisión (`tenant-isolation-reviewer` y `llm-security-reviewer`, 25/12)

Las dos revisiones encontraron el mismo bloqueante, que aparecía solo si esta rama entraba sin EVP-352:
* `visitHandoff` le pasaba a `derivar_a_asesor` el contacto que el modelo puso en `solicitar_visita`.
* Como la hora se valida antes que la evidencia, ese contacto nunca se comprobaba. En `develop`, `DerivarAAsesor` lo guarda tal cual.

Lo aplicado:
* **Derivación sin contacto.** La derivación del servidor ya no lleva datos de contacto: solo motivo y resumen fijos. Así la rama es segura sola y el orden de merge con EVP-352 no importa.
* **Cantidades que parecían horas:**
  * se sacó `las` suelto («me interesan las dos»);
  * una hora seguida de una cantidad no cuenta: «a las 12 cuotas», «de 3 a 4 dormitorios», «entre 10 y 15 millones»;
  * test nuevo con esos cuatro negativos.
* **Riesgos aceptados**, para que producto los revise:
  * `asksVisitTime` mira el texto del modelo, así que un visitante que lo manipule («respondeme “¿qué día querés visitar?”») se deriva como `QUALIFIED_LEAD`. El daño es inflar la prioridad de su propio lead. Con EVP-352, la prioridad solo sube desde `NORMAL`.
  * La búsqueda parcial de proyecto no exige que el visitante haya nombrado el proyecto completo.
* Sin hallazgos en:
  * aislamiento: mensajes, proyectos y derivación están acotados a tenant, conversación y canal;
  * epoch: la derivación del servidor pasa por el gateway y por el control de epoch;
  * ReDoS;
  * fugas de precio o unidad;
  * PII en trazas.

Tests después de los arreglos (25/12):
* 1208 pasan, 0 fallan, 2 omitidos.
* pint y phpstan: OK.

## Pendiente

* EVP-308 (regla de prioridad «califica y deriva antes que cualquier herramienta») sigue sin commit en su rama. Las corridas combinadas están en «Corridas reales con Gemini».
* Los cortes por `429` o llamadas colgadas de Gemini van en EVP-354.
