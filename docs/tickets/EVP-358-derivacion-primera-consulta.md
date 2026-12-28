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

- Falta la corrida con Gemini real en staging desde «Probar asistente», con las consultas del 28/12. El cambio de prompt sobre visitas solo se puede comprobar así: los tests usan un modelo simulado.
- La respuesta del servidor lista proyectos; no contesta una pregunta puntual («¿tiene pileta?»). Por eso sale una sola vez seguida.
- El texto que sigue a la última cifra se controla con una lista de palabras (`plainEnding`), no con la gramática.
- La dirección respalda el lugar para toda la respuesta, no por proyecto: si la búsqueda devuelve dos proyectos, puede pasar el lugar de uno dicho del otro. Con barrio y ciudad ya ocurría.
- EVP-354 (Gemini que no responde) sigue abierto: es otra causa de derivación y no se tocó.
