# EVP-358 — El asistente derivaba en la primera consulta de loteos

Rama `ticket/EVP-358-derivacion-primera-consulta` desde `develop` (`57f7ea30`). 28 de diciembre de 2026. Mauro Centurión y Claude.

## 1. Qué pasaba

En staging, «Probar asistente» derivaba en la primera consulta de catálogo con «Prefiero que ese dato te lo confirme un asesor…». Trazas del 28/12 (prompt `2026-12-24.353`):

| Consulta | Herramienta | Bloqueo |
|---|---|---|
| «loteos en alto comedero» (2 sesiones) | `buscar_propiedades` OK | `UNSUPPORTED_FACT` |
| «alquileres» | `buscar_propiedades` OK | `UNSUPPORTED_FACT` |
| «info sobre loteos» | `buscar_propiedades` OK | `UNSUPPORTED_LOCATION` |
| «puedo agendar una visita» | `derivar_a_asesor` | ninguno: seguía la regla 5 del prompt |

Gemini respondió en todos los casos. Las sesiones del 20/12 (prompt `2026-12-18.318`) contestaban casi todas las consultas de lotes; la del 22/12 (`2026-12-20.325`) ya se bloqueaba.

## 2. Causa

EVP-325 le entrega al modelo la superficie mínima y máxima de cada proyecto y le pide decirlas. `OutputGuard` solo las aceptaba con la forma «lotes desde X m²» o «lotes de X a Y m²», con un proyecto por oración y para la categoría `LOT`. Con otra redacción buscaba la cifra en las unidades devueltas, que no traen superficie, y descartaba la respuesta entera. De 11 respuestas verdaderas armadas para reproducirlo, bloqueaba 8.

Además, `buscar_propiedades` encuentra proyectos por su dirección, que ninguna fila devuelve. En staging, Los Cardinales figura en «Barrio Sargento Cabral / Alto Comedero»: la búsqueda lo encontraba y nombrar «Alto Comedero» en la respuesta daba `UNSUPPORTED_LOCATION`.

El texto que escribió Gemini en esas sesiones no se guarda. La causa se dedujo de la traza, del código y de respuestas equivalentes; la redacción exacta de cada respuesta bloqueada no se conoce.

## 3. Qué se cambió

1. **Superficies (`OutputGuard::projectSurfaces`)**: la mínima y la máxima que devolvió la búsqueda respaldan la cifra del proyecto nombrado, para cualquier categoría. Es una gramática cerrada: si entre el proyecto y la cifra hay una negación, una comparación, un superlativo, otro sustantivo o un nombre que no salió en la búsqueda, no la respalda.
2. **Número del nombre**: el «1» de «Galería Norte 1» deja de leerse como dato de la propiedad.
3. **Lugares (`AgentCoordinator::addressPlaces`)**: un lugar que es una parte completa de la dirección guardada del proyecto devuelto respalda la ubicación, y nada más. Se lee de la tabla, no de los argumentos del modelo, y solo de proyectos que ese canal puede mostrar; si dos comparten nombre, no respalda ninguno.
4. **Listado del servidor (`catalogOverview`)**: si la búsqueda salió bien y lo único sin respaldo es una cifra o un lugar, el texto del modelo se descarta igual y el servidor responde con los proyectos o zonas de esa búsqueda. Una sola vez seguida: si vuelve a pasar, deriva. La traza conserva el bloqueo y suma `adjusted: CATALOG_OVERVIEW`.
5. **Prompt** (`coordinator-2026-12-28.358`): copiar las superficies tal cual. Si piden una visita sin haber nombrado proyecto, zona ni propiedad, pregunta cuál en vez de derivar.

Precio, disponibilidad, códigos de unidad, cuotas, registros no realizados y confirmaciones siguen derivando como antes. Sin forward SQL ni variables nuevas.

## 4. Cómo se verificó

Stack Docker aislado (`everprop-evp358`, MySQL 8.4 y Redis propios), 28/12/2026, sobre los cambios sin commitear:

- Suite completa del backend: 1562 pasan, 2 omitidas, ninguna falla (12931 aserciones). Una corrida anterior tuvo una falla en `WhatsAppTemplatesTest`: contaba filas que dejó en la base de pruebas otra corrida interrumpida. Se limpió esa base y se repitió entera.
- Pint: 408 archivos, sin observaciones. PHPStan: sin errores. `node evals/validate.mjs`: 318 casos válidos.
- Aislamiento: el test nuevo falla si se quita el filtro de tenant y visibilidad de `addressPlaces`, y pasa con el código real.
- Revisión `llm-security-reviewer`: tres pasadas. Las dos primeras bloquearon (superficies invertidas o de otro proyecto, montos y teléfonos pegados al nombre, argumento de búsqueda usado como evidencia); sus casos quedaron como tests. La tercera aprobó con observaciones; su hallazgo medio se corrigió después y no tuvo una cuarta pasada.
- Revisión `tenant-isolation-reviewer`: sin fuga entre inmobiliarias. Sus dos hallazgos medios (proyectos homónimos u ocultos, y tests faltantes) se corrigieron después de la revisión.
- El primer CI del PR #324 falló en `composer audit`, antes de los tests, por un aviso publicado ese mismo día (`league/commonmark` < 2.12.0, GHSA-5gh6-chcf-gvwv). Se actualizó solo ese paquete a 2.12.0; pasan los tests de correos y avisos, los del guard y PHPStan.

## 5. Pendientes y riesgos

- La respuesta del servidor lista proyectos; no contesta una pregunta puntual («¿tiene pileta?»). No sale idéntica dos veces ni más de dos veces seguidas: ahí deriva.
- El texto que sigue a la última cifra se controla con una lista de palabras (`plainEnding`), no con la gramática.
- La dirección respalda el lugar para toda la respuesta, no por proyecto: si la búsqueda devuelve dos proyectos, puede pasar el lugar de uno dicho del otro. Con barrio y ciudad ya ocurría.
- EVP-354 (Gemini que no responde) sigue abierto: es otra causa de derivación y no se tocó.

## 6. Segunda parte: repreguntas y listas

Rama `ticket/EVP-358-repreguntas-y-listas` desde `develop` (`e853a449`).

**Prueba en staging de la primera parte** (28/12, Gemini real, 5 sesiones y 9 mensajes): la primera consulta dejó de derivar, pero

- «y de que tamaño son los lotes?», después de hablar de Valle Verde, derivó. Gemini contestó sin buscar (`tools: []`) y `OutputGuard` solo acepta datos de ese turno.
- las cuatro consultas generales salieron con el listado del servidor: el texto de Gemini se descartaba.
- las superficies salían como «300.00 a 412.00 m²».

**Qué se cambió**

1. `AgentCoordinator::lookUpAgain`: si el modelo no usó herramientas y solo queda una cifra o un lugar sin respaldo, el servidor lee en el catálogo los proyectos visibles que nombra la respuesta o el visitante (si no, los de la respuesta anterior) y revisa el mismo texto. Sin otra llamada al modelo. No se aplica si el texto promete pasar con un asesor: eso sigue derivando. Traza: `CATALOG_LOOKUP`.
2. `OutputGuard`: más palabras neutras alrededor de una superficie («siguientes», «opciones», «dispone», «mientras que»…), lugares abreviados del catálogo solo para su proyecto («SGTO CABRAL» → «Sargento Cabral»), «tres proyectos: A, B y C» si son exactamente los que devolvió la búsqueda, y «1.129,36» leído como 1129,36.
3. El listado del servidor incluye las superficies de cada proyecto.
4. El modelo lee las superficies como «300» y «455,15». La evidencia conserva el valor de la base.
5. Prompt `coordinator-2026-12-28.358b`: buscar de nuevo aunque el dato ya se haya dicho.

**Cómo se verificó**

- 21 respuestas armadas con los proyectos y superficies de staging: antes pasaban 13, y 20 con la primera versión de estos cambios. La restante da un rango global sin nombrar proyecto y la contesta el listado del servidor.
- Local (stack aislado `everprop-evp358`, MySQL 8.4, 28/12): suite completa, 2 skipped, 1564 passed (13033 assertions). Pint, PHPStan y `evals/validate.mjs` (318 casos) sin errores.
- Una corrida anterior de la suite falló en `WhatsAppTemplatesTest` por filas que dejó una corrida interrumpida en la base de tests. Se borraron esas filas y se repitió.
- Revisión `llm-security-reviewer`: tres hallazgos medios (ubicación de otro proyecto, medidas dichas de otra zona, promesa de asesor sin aviso) y seis bajos. Se corrigieron, y sus frases quedaron como tests. Las correcciones no tuvieron otra revisión.
- Revisión `tenant-isolation-reviewer`: sin fugas. Pidió casos con proyectos homónimos (de otro tenant y oculto) y sin landing. Se agregaron, y se comprobó que el test falla al quitar el filtro de tenant, el de landing visible o la regla de canal.

**Pendiente**

- Repetir la prueba en staging con Gemini real.
- El panel muestra la búsqueda del servidor como una herramienta más: la traza guardada la distingue (`server: true`), pero `AdminConversationController::trace` no lo expone.
- El copiloto no usa `lookUpAgain`: ahí el borrador descartado lo ve un asesor.
- «Valle Verde y Los Cardinales están agotados» y «Vendimos Valle Verde» pasan el control. Es anterior a este ticket y conviene tratarlo aparte.
