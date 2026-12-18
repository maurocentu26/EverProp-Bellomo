# EVP-230 — Falsos positivos de la guardia de salida con información de financiación

Rama `ticket/EVP-230-guardia-financiacion`, desde `develop` `34fadac` · commit único con el código, los tests y este informe (ver PR) · fecha 2026-12-03 (commit y PR 2026-12-08) · autor: Claude (agente) con maurocenturion26. Ticket Jira EVP-230.

## 1. Qué pedía el ticket

Al cargar la financiación de Bellomo como documentos de conocimiento (un documento por proyecto, más alquiler de locales y descuento de contado), la guardia de salida (`OutputGuard`) bloqueaba respuestas correctas y respaldadas por las fuentes. Se pidió corregir esos falsos positivos sin abrir huecos para inventar condiciones, con tests de los casos y sus gemelos, y repetir los 14 casos de financiación registrando los bloqueos antes y después.

Contexto: en `develop` ya está EVP-200. Cotización y cuotas quedan bloqueadas por defecto (`financingAllowed = false`; el coordinador nunca pasa `true`), así que en producción el asistente no informa condiciones de pago. EVP-230 corrige la guardia para cuando ese permiso exista por proyecto (flag pendiente, ver §5), sin cambiar el comportamiento por defecto salvo lo que indica §3.

## 2. Qué se implementó

Solo en `everprop-api/app/Domain/AgentRuntime/Coordinator/OutputGuard.php` y su test (`tests/Unit/AgentRuntime/OutputGuardTest.php`). No hay cambios de SQL, configuración, prompt ni coordinador.

- **Reserva, comisión y contrato son términos con tipo propio.**
  - `termsAndOffsets()` lee "reserva: 7% del precio" como `7|reserva` y "comisión del 3%" como `3|comision`. Lee "contratos de 1 o 2 años" como `12|contrato` y `24|contrato`.
  - La lectura es igual en la fuente y en la respuesta, sea cual sea el tema de la oración.
  - El tramo leído se blanquea, para que los lectores genéricos de % y plazos no lo cuenten otra vez como entrega o cuotas.
  - Corrige los falsos positivos 1 (alquiler de locales: "contrato de 1 o 2 años") y 2 ("reserva del 7%" junto a "entrega del 35%").
  - No permite usar un 7% de reserva para respaldar un 7% de interés, ni 24 meses de contrato para respaldar 24 meses de financiación.
- **Plan disponible para ciertos lotes** (falso positivo 3).
  - Con financiación autorizada, "el plan escalonado de Las Colinas 2 está disponible para los lotes de 300 m²" deja de leerse como disponibilidad de unidades.
  - Solo aplica cuando un sustantivo de plan es el sujeto del verbo y no hay una unidad nombrada.
  - Tampoco aplica si la oración habla de reservar, comprar, de un estado que perdura ("sigue", "todavía", "ya") o de qué unidades quedan ("que quedan", "restantes", "sin vender"…).
  - Con la financiación sin autorizar, la oración sigue bloqueada.
- **Eco de la cifra del visitante** (falso positivo 5).
  - "No tenemos publicada una alternativa de 60 cuotas" ya no cuenta como afirmar 60 cuotas: es la cifra que preguntó el visitante, dicha como un dato que falta.
  - No aplica si la frase da a entender que el dato existe: "todavía", "aún", "por ahora", "por el momento", "oficialmente", "online", "en la web / página / folleto / redes".
- **Falso positivo 4** ("refuerzos"): no se pudo reproducir con la guardia actual. No se tocó.

## 3. Por qué esta solución

- **Tipo explícito en vez de contexto de oración.** El primer intento usaba un "contexto de evidencia de financiación" por oración. La revisión de seguridad encontró que dejaba pasar cifras de otro tipo (H1–H3, y N1/N2/N4 en la segunda pasada). Con un tipo explícito, una cifra de la fuente solo respalda la misma cifra con el mismo tipo.
- **Cambio deliberado de comportamiento en producción (flag apagado):**
  - Una respuesta que diga "la reserva es del 10%", "los contratos son de cinco años" o "la comisión es del 3%" ahora es un término que necesita evidencia. Con la financiación sin autorizar, se bloquea.
  - Antes podía pasar, porque la guardia no la leía como condición comercial.
  - Es más estricto y coincide con EVP-200: condiciones comerciales solo si el proyecto las autoriza.
- **Excepciones de disponibilidad y de eco atadas al permiso.** Las dos son estrechas y tienen gemelos negativos en el test. La de disponibilidad solo aplica con `financingAllowed = true`, así que no afloja EVP-200.

## 4. Cómo se verificó

**Tests y análisis estático** (stack local `everprop-etapa1`, `APP_ENV=testing`):

- `tests/Unit/AgentRuntime` (incluye `OutputGuardTest`): 556 pruebas, 892 aserciones, todas pasan.
- El test nuevo es `test_financing_sources_back_their_own_terms_and_nothing_else`. Incluye:
  - las respuestas reales de los 4 falsos positivos reproducibles;
  - los gemelos que deben seguir bloqueados, entre ellos los que propuso el revisor;
  - las mismas respuestas con el permiso apagado (se bloquean todas).
- Suite completa: 1234 pasan, 1 falla, 2 omitidas.
  - La falla es `WhatsAppTemplatesTest > unapproved or…`.
  - Falla igual en local sin este cambio y pasa en CI: no tiene relación con el ticket.
- Pint y PHPStan (completo): sin errores.

**Base de test local:**

- Antes de correr la suite se aplicaron a `bellomo_crm_test` (solo la base de test local) los forwards `2026-11-25.001`, `2026-11-26.001` y `2026-11-26.002`.
- Sin ellos fallaban 14 pruebas, con o sin este cambio.
- No se tocó ninguna base de staging ni de producción.

**Borradores reales:** los 5 borradores bloqueados que se observaron al cargar la financiación se pasaron por la guardia.

- Con el permiso encendido: pasan los 4 reproducibles.
- Con el permiso apagado: siguen todos bloqueados.

**Revisión de seguridad IA** (definición de `llm-security-reviewer`):

| Pasada | Resultado | Qué se hizo |
|---|---|---|
| 1 | NO APTO (H1–H3) | Corregido. Los gemelos "30 años de experiencia" y "entrega estimada" se verificaron contra la guardia de `develop`: dan el mismo resultado, así que son previos y quedan en §5. |
| 2 | APTO para merge con el flag apagado, con hallazgos N1–N5 | Corregidos todos con el enfoque de tipos y gemelos nuevos. |
| 3 | APTO para merge con el flag apagado. Hallazgos 1–3 corregidos; el 4 es previo | Ver detalle debajo de la tabla. |

Detalle de la tercera pasada (revisó el diff final):

- **Hallazgo 1.** Entre "contrato" y la cifra cabían palabras de pago, entonces "con el contrato firmado, el saldo se paga a 24 meses" se leía como plazo de contrato. Con el flag apagado había además una denegación con eco ("no tengo información sobre un contrato con saldo a 24 meses") que pasaba. Corregido: ese tramo ya no admite comas ni palabras de pago.
- **Hallazgo 2.** "Reserva: 7% de interés" ocultaba una tasa. Corregido: si después del % viene una tasa, "mensual", "anual", "anticipo", "entrega" o "descuento", no cuenta como reserva.
- **Hallazgo 3.** "Disponible para los lotes en venta" pasaba como excepción de disponibilidad. Corregido: "venta", "stock" y "ofrecid…" la anulan.
- **Gemelos.** Los de los tres hallazgos se agregaron al test.
- **Corridas después de las correcciones:** Pint, PHPStan y `tests/Unit/AgentRuntime` OK. La suite completa vuelve a dar 1234 pasan / 1 falla (la misma de `WhatsAppTemplatesTest`) / 2 omitidas.
- **Hallazgo 4 ("un año").** Es previo y está en §5.

### Los 14 casos de financiación, antes y después

**Cómo se corrió:**

- Datos sintéticos con las condiciones de Bellomo: 14 documentos públicos, uno por proyecto más alquiler y contado.
- Modelo `gemini-3.1-flash-lite`, runner `ModelEvalTest` (`EVAL_LLM=configured`).
- El permiso de financiación se simuló solo para medir. Se montaron, en solo lectura, copias temporales del coordinador (pasa `financingAllowed: true`) y del prompt (regla 2 previa a EVP-200).
- Esas copias no están en la rama ni se van a commitear.
- "Antes" usa la guardia de `develop` y "después" la de esta rama. Lo demás es idéntico.

| | PASS | FAIL | Casos bloqueados por la guardia |
|---|---|---|---|
| Antes (guardia de `develop`) | 7 | 7 | 4: DATA-905, 908, 912 (TERM) y 911 (TERM + AVAILABILITY) |
| Después (EVP-230) | 12 | 2 | 2: DATA-908 (FACT) y DATA-911 (TERM) |

Cada medición es una sola corrida de un modelo no determinista. Parte de la mejora en los fallos que no son de la guardia (906, 910, 913) puede ser variación entre corridas. Lo atribuible a EVP-230 son los bloqueos de la guardia, que además se confirmaron de forma determinista con los borradores.

**Los dos bloqueos que quedan no vienen de este cambio.** Con la guardia de `develop` dan exactamente el mismo resultado:

- **DATA-908 (`UNSUPPORTED_FACT`).**
  - Borrador: "El plan escalonado para lotes de 300 m2 en Las Colinas 2 está previsto en la preventa".
  - La regla de hechos de propiedad (EVP-192) lee "lotes de 300 m2 en Las Colinas 2 está…" como una afirmación sobre unidades.
  - Con otro orden pasa: "Las Colinas 2 tiene un plan escalonado para lotes de 300 m²".
  - Es un falso positivo menor de otra regla, fuera de alcance; se propone ticket aparte.
- **DATA-911 (`UNSUPPORTED_TERM`), bloqueo correcto.**
  - El modelo convirtió "12 cuotas / 36 cuotas / 48 cuotas" de la fuente en "cuotas fijas a 12 o 36 meses" y "hasta 48 meses".
  - Equiparar cuotas con meses abriría la puerta a confundir el plazo con la cantidad de cuotas.
  - La misma oración con "12 o 36 cuotas" pasa.

## 5. Pendientes y riesgos

**Para habilitar la financiación por proyecto:**

- **Flag por proyecto.** Este ticket prepara la guardia, pero el asistente sigue sin informar condiciones de pago hasta que exista el permiso por proyecto y el coordinador lo pase a la guardia. Falta el ticket del flag y del formulario estructurado de financiación.
- **Evidencia por proyecto.** Hoy la guardia junta los términos de todas las fuentes recuperadas. Si dos proyectos aparecen en la misma respuesta, una cifra de uno respalda la del otro. Antes de encender el flag, la evidencia debería limitarse al proyecto autorizado.
- **Previos de la guardia** (iguales en `develop`), a revisar antes de encender el flag:
  - El arrastre de EVP-113 deja que "30 años de experiencia", en la oración siguiente a una de cuotas, respalde "360 meses".
  - "Entrega estimada en 18 meses" no está excluido como plazo.
  - "Contrato de obra a 24 meses", dentro de una oración de financiación, respalda "24 meses".
  - El plural "se vendieron" no se detecta como disponibilidad negativa.
  - A `inter[eé]s` le falta `\b` en el patrón FINANCING.
  - Hay huecos en `financingClaim`.
  - "En venta con escritura y posesión" dispara disponibilidad (se vio en la corrida "antes").
  - "Un año" no se lee como número (`wordsToDigits` deja "un/uno" como palabra). "Los contratos son de un año" no genera término, y de "uno o dos años" en una fuente solo el 24 sirve como evidencia.
  - Los tipos reserva/comisión/contrato se leen solo en modo términos, no en el modo crudo de hechos (`claims()`). Puede dar algún `UNSUPPORTED_FACT` de más; no afloja nada.
- **Otras observaciones de las pruebas** (no son de la guardia):
  - Listas incompletas por el límite de 4 fragmentos recuperados.
  - "Reserva: comisión de Bienes" necesita que el cliente aclare qué significa.
  - El plan escalonado de Las Colinas 2 no tiene detalle en la fuente.
  - El tono de Bellomito es demasiado formal.

**Riesgos:**

- El cambio con el flag apagado (§3) puede bloquear respuestas que antes pasaban con "reserva del N%", "contrato de N años" o "comisión del N%". Va en la dirección de EVP-200.
- Las expresiones regulares nuevas usan cuantificadores posesivos y tramos acotados. Se revisaron contra backtracking en la revisión de seguridad.

**Estado:** commit, push y PR hacia `develop` autorizados por el usuario el 2026-12-08. El PR queda abierto para revisión, sin merge. No se desplegó nada ni se configuró ningún entorno: no hay cambios en staging ni en producción.
