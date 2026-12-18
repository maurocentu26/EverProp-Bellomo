# EVP-305 — Recuperar intereses inmobiliarios escritos en el nombre

Rama `ticket/EVP-305-backfill-intereses-nombre` · 2026-12-18 · Codex para Álvaro Ruggeri

## 1. Alcance

Los proyectos escritos en el nombre de una ficha pasan a intereses por proyecto, sin unidad, y el nombre conserva el resto del texto. El comando opera sobre un tenant por vez. Los códigos de unidad, los alias configurables y la reversión automatizada quedan fuera de alcance. [EVP-305](https://eversys.atlassian.net/browse/EVP-305)

## 2. Implementación

- [Comando Artisan](../../everprop-api/app/Console/Commands/BackfillLeadInterestsFromName.php). Valida el identificador de tenant y recorre los leads no eliminados en lotes. La simulación emite el mismo CSV que la aplicación y evita toda escritura. El reporte contiene UUID del lead, nombre actual, proyecto, nombre propuesto y resultado. El CSV enmascara teléfonos y correos presentes en ese texto y protege las celdas que una planilla podría interpretar como fórmulas.
- [Detección](../../everprop-api/app/Domain/CRM/Services/LeadNameProjectMatcher.php). Compara palabras completas sin diferencias de tildes, mayúsculas y términos genéricos de proyecto. Conserva las posiciones del texto original para quitar únicamente el fragmento detectado. Una coincidencia específica, como `Arbolada 2`, prevalece sobre otra contenida. Empates, menciones independientes, nombres mezclados con datos de contacto y contactos asociados a más de una ficha no eliminada pasan a revisión manual. Los intereses descartados o eliminados, cuando son el único antecedente del proyecto, también se revisan a mano para respetar el descarte comercial.
- [LeadInterests](../../everprop-api/app/Domain/CRM/Services/LeadInterests.php). El comando comparte con el alta del panel la creación del interés. Usa `SALE` y deja vacía la unidad. Una transacción por lead protege la creación, el nombre visible, la versión y la auditoría de sistema `BACKFILL_NAME` con referencia a EVP-305. El título se ajusta si deriva del nombre. Cuando tiene un valor propio, se conserva.
- El CSV distingue `CREAR`, `YA_TENÍA`, `AMBIGUO`, `SIN_COINCIDENCIA`, `NOMBRE_NO_LIMPIABLE` y `ELIMINAR`. Cuando el nombre resultante queda vacío o demasiado corto, por defecto se registra el interés y se conserva el nombre. La auditoría evita recortar por segunda vez un nombre procesado y evita recrear un interés de esta migración que luego se dio de baja.
- Con `--delete-uncleanable-without-followup`, los leads cuyo nombre es únicamente el proyecto y no registran seguimientos (`lead_follow_ups`) ni actividad comercial (`lead_touchpoints`, `visits`, `lead_properties`, `lead_interests` activos, `payment_agreements`, `notes` ni `next_action_at`) se informan como `ELIMINAR` y, con `--apply`, se dan de baja lógica (`deleted_at`, `is_open = false`, `version + 1` y auditoría `BACKFILL_NAME_DELETE`) sin crear interés; los que sí tienen seguimiento conservan el nombre y reciben el interés por proyecto. Con `--allow-project-only="<proyecto>"` se habilita explícitamente un proyecto de una sola palabra (por ejemplo `LOTEO ARENALES`) únicamente cuando el nombre entero del lead coincide con ese proyecto, manteniendo protegidos nombres propios ambiguos como `Emilia` o `Rocío`.
- El nombre completo limpio queda en `display_name` y su primera palabra en `first_name`, con el límite de 120 caracteres de la columna. Las partículas que quedan fuera del fragmento del proyecto se conservan. [Primera revisión de Mauro](https://github.com/maurocentu26/EverProp-Bellomo/pull/266#issuecomment-7821524641)
- Si falta el artículo inicial «El» o una fase identificada con numeración arábiga o romana, el CSV muestra los candidatos como `AMBIGUO`. También requiere revisión una palabra de proyecto aislada al comienzo del nombre que pueda ser un nombre de pila. «Mauro Arbolada», «Lucía Huasi» y «Rocío Pérez» conservan el nombre y el historial. La abreviatura «Rocío» requiere revisión incluso después del nombre de pila. Una mención completa como «Juan El Rocío» permite crear el interés y limpiar el nombre. [Segunda revisión de Mauro](https://github.com/maurocentu26/EverProp-Bellomo/pull/266#issuecomment-7822404461)

## 3. Decisiones

Se usa el nombre visible de la ficha y las referencias existentes del tenant. El catálogo de proyectos se lee al inicio y el proyecto detectado se vuelve a validar en la transacción. La consulta del interés existente y el cambio del nombre ocurren con el lead bloqueado, de modo que dos ejecuciones del comando no dupliquen el interés. Se conservan los tipos de operación e intereses ya cargados. El panel admite múltiples intereses para el mismo proyecto, por ejemplo por unidades distintas. Para mantener estable la simulación durante la aplicación, la ventana operativa debe evitar ediciones comerciales concurrentes sobre las fichas. No hay cambios de esquema.

## 4. Verificación

La simulación sintética de tres fichas reportó **2 CREAR**, **1 SIN_COINCIDENCIA** y cero escrituras.

**Repetición con datos de Bellomo del 18/12/2026 a las 13:05 ART.** Se exportaron en solo lectura los campos requeridos de los **1.269 leads no eliminados** y sus contactos, más el catálogo de **28 proyectos no eliminados**. El VPS no tenía la tabla de intereses y no se encontraron vínculos previos de unidad para estas fichas. La copia se probó en Docker aislado con PHP 8.4 y MySQL 8.4.10, tras aplicar localmente el forward de intereses.

| Resultado | Fichas | Verificación en la copia |
| --- | ---: | --- |
| CREAR | 605 | Interés de venta sin unidad y nombre limpio guardado. |
| NOMBRE_NO_LIMPIABLE | 290 | Interés de venta sin unidad y nombre original conservado. |
| AMBIGUO | 200 | Ficha intacta, para revisión manual. |
| SIN_COINCIDENCIA | 174 | Ficha intacta. |
| YA_TENÍA | 0 | Sin intereses previos en la copia de origen. |

El ensayo inicial encontró **11 guiones iniciales guardados como nombre de pila**. Se corrigió la limpieza de separadores exteriores y se repitió el ensayo desde la misma copia. Los **11 casos** quedaron corregidos y el total se mantuvo en **895 intereses**, cada uno con auditoría. En las 605 fichas limpiadas se verificaron el nombre visible, la primera palabra y el título derivado. La simulación y una segunda ejecución no cambiaron el estado de la base. Producción solo se consultó y se retiró la copia temporal al terminar.

- `php artisan test tests/Feature/CRM/BackfillLeadInterestsFromNameTest.php tests/Feature/CRM/LeadInterestsTest.php`. **22 aprobadas, 278 aserciones**. La regresión de separadores falló antes de la corrección y pasó después. Las demás pruebas verifican que `--apply` preserve nombre, interés y auditoría en coincidencias ambiguas. También comprueban creación con la mención completa, fases precisas, exclusión de proyectos dados de baja, idempotencia, rollback, CSV, aislamiento entre tenants y denegación de aplicación sin confirmación.
- Pint global aprobó 397 archivos en la entrega anterior. Pint y PHPStan dirigidos aprobaron el detector y sus pruebas modificadas. El PHPStan global anterior detectó un hallazgo preexistente en `tests/Feature/AgentRuntime/AgentTurnTest.php:1644` (`Queue::clear()` fuera de la interfaz de cola). Esa línea coincide con `develop`.
- La revisión independiente confirmó que el comando termina el procesamiento de la ficha ambigua antes de escribir. Las lecturas, los bloqueos y la auditoría mantienen el mismo alcance por tenant. Las pruebas negativas verifican un proyecto y una ficha ajenos y protegen contactos compartidos.

## 5. Ejecución y riesgos

En el entorno autorizado, redirigir la salida a un archivo de acceso restringido. El CSV contiene nombres y se usa únicamente para la revisión operativa. Los informes compartidos llevan conteos agregados.

```sh
umask 077
php artisan leads:backfill-interests-from-name --tenant='<id>' > simulacion-evp305.csv
```

Revisar el CSV, sobre todo las coincidencias ambiguas y los nombres que requieren decisión manual. Al 18/12/2026, la tabla de intereses todavía no existe en producción. Antes de ejecutar allí, verificar que `2026-11-21.001_lead_interests.sql` esté aplicado y que EVP-301 forme parte de la versión desplegada. Obtener autorización expresa y verificar un backup de `leads`, `contacts` y `lead_interests`. Ejecutar en una ventana con el catálogo estable. El comando pide confirmar estos pasos en producción y rechaza por defecto la confirmación.

```sh
php artisan leads:backfill-interests-from-name --tenant='<id>' --apply > aplicada-evp305.csv
```

El comando conserva el nombre anterior en auditoría. Una excepción durante el procesamiento revierte la ficha en curso. Las transacciones anteriores ya confirmadas quedan registradas y una nueva ejecución recupera el trabajo faltante. Producción queda pendiente de la revisión y la autorización indicadas.
