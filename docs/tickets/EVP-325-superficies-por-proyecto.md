# EVP-325 — Superficies por proyecto en Bellomito

Rama `ticket/EVP-325-superficies-por-proyecto` desde `develop` (`64e3ee8`). Verificado el 21 de diciembre de 2026. Álvaro Ruggeri y Codex.

## 1. Qué pedía el ticket

Responder preguntas como «¿de cuántos metros son los lotes de Valle Verde?» con la superficie por proyecto. El asistente puede dar el mínimo o el rango que devuelve el catálogo, sin mencionar unidades puntuales, códigos, precios, disponibilidad ni cantidades.

## 2. Qué se implementó

- [PublicInventory](../../everprop-api/app/Domain/AgentRuntime/Tools/PublicInventory.php) calcula `area_m2_min` y `area_m2_max` por proyecto, categoría y operación sobre la consulta visible, antes del límite de resultados individuales. Omite superficies nulas o no positivas. No agrega conteos.
- [ToolGateway](../../everprop-api/app/Domain/AgentRuntime/Tools/ToolGateway.php) conserva la búsqueda de superficies por proyecto cuando la pregunta también menciona un código. El prompt pide buscar por proyecto y categoría `LOT`.
- El coordinador entrega los límites al [OutputGuard](../../everprop-api/app/Domain/AgentRuntime/Coordinator/OutputGuard.php). El guard contrasta las cifras con los límites del proyecto nombrado. En respuestas de catálogo agrupado también bloquea repetir códigos conocidos aunque el visitante los haya escrito.
- Se actualizó el [contrato de herramientas](../eversys-conversations/data-and-contracts.md). El cambio no requiere un forward SQL ni variables nuevas.

## 3. Por qué esta solución

El resumen reutiliza los filtros del catálogo para mantener tenant y visibilidad. La evidencia de superficies se conserva en el proyecto, categoría y operación correspondientes. La validación permite cotas y rangos de lotes con un proyecto identificable. El prompt pide una frase por proyecto. Si hay más de un proyecto en la misma frase o más de un rango aplicable, el guard evita atribuir una cifra ambigua.

## 4. Cómo se verificó

- PHP 8.4 en Docker, con MySQL 8.4 y Redis aislados. Antes de importar el esquema se cotejó el hash del baseline y se aplicaron los forwards ya versionados.
- Las regresiones cubren rangos fuera de la primera página, lotes de otro tenant, extremos de lotes vendidos y borrados, cocheras del mismo proyecto, superficie inventada, proyecto sin superficie, atribución entre proyectos y código aportado por el visitante.
- El recorrido con el modelo simulado verifica que el catálogo agrupado llega al asistente, la respuesta válida se entrega y el intento de repetir un código se bloquea.
- Las revisiones independientes de aislamiento y seguridad del asistente confirmaron las correcciones de atribución y conservación del alcance de las consultas.
- La suite de `OutputGuardTest`, `PropertySearchToolTest` y `AgentTurnTest` terminó con 714 casos, 2.939 aserciones y una omisión. Después de actualizar la rama a `develop` 64e3ee8, los cuatro casos focalizados pasaron con 156 aserciones. Pint aprobó los diez archivos PHP y PHPStan terminó sin errores.

## 5. Pendientes y riesgos

Falta la corrida en staging desde «Probar asistente» con el cambio desplegado. La validación distingue cotas mediante frases explícitas como «lotes desde» y rangos como «lotes de X a Y». Una nueva formulación fuera de esas formas necesita cobertura de regresión antes de ampliar el patrón.
