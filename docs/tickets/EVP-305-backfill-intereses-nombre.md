# EVP-305 — Recuperar intereses inmobiliarios escritos en el nombre

Rama `ticket/EVP-305-backfill-intereses-nombre` · 2026-12-17 · Codex para Álvaro Ruggeri

## 1. Alcance

Los proyectos escritos en el nombre de una ficha pasan a intereses por proyecto, sin unidad, y el nombre conserva el resto del texto. El comando opera sobre un tenant por vez. Los códigos de unidad, los alias configurables y la reversión automatizada quedan fuera de alcance. [EVP-305](https://eversys.atlassian.net/browse/EVP-305)

## 2. Implementación

- [Comando Artisan](../../everprop-api/app/Console/Commands/BackfillLeadInterestsFromName.php). Valida el identificador de tenant y recorre los leads no eliminados en lotes. La simulación emite el mismo CSV que la aplicación y evita toda escritura. El reporte contiene UUID del lead, nombre actual, proyecto, nombre propuesto y resultado. El CSV enmascara teléfonos y correos presentes en ese texto y protege las celdas que una planilla podría interpretar como fórmulas.
- [Detección](../../everprop-api/app/Domain/CRM/Services/LeadNameProjectMatcher.php). Compara palabras completas sin diferencias de tildes, mayúsculas y términos genéricos de proyecto. Conserva las posiciones del texto original para quitar únicamente el fragmento detectado. Una coincidencia específica, como `Arbolada 2`, prevalece sobre otra contenida. Empates, menciones independientes, nombres mezclados con datos de contacto y contactos asociados a más de una ficha no eliminada pasan a revisión manual. Los intereses descartados o eliminados, cuando son el único antecedente del proyecto, también se revisan a mano para respetar el descarte comercial.
- [LeadInterests](../../everprop-api/app/Domain/CRM/Services/LeadInterests.php). El comando comparte con el alta del panel la creación del interés. Usa `SALE` y deja vacía la unidad. Una transacción por lead protege la creación, el nombre visible, la versión y la auditoría de sistema `BACKFILL_NAME` con referencia a EVP-305. El título se ajusta si deriva del nombre. Cuando tiene un valor propio, se conserva.
- El CSV distingue `CREAR`, `YA_TENÍA`, `AMBIGUO`, `SIN_COINCIDENCIA` y `NOMBRE_NO_LIMPIABLE`. Cuando el nombre resultante queda vacío o demasiado corto, se registra el interés y se conserva el nombre. La auditoría evita recortar por segunda vez un nombre procesado y evita recrear un interés de esta migración que luego se dio de baja.
- La [revisión de Mauro](https://github.com/maurocentu26/EverProp-Bellomo/pull/266#issuecomment-7821524641) se incorporó conservando el nombre completo limpio en `display_name` y su primera palabra en `first_name`, con el límite de 120 caracteres de la columna. Un proyecto que empieza por «El», como «El Rocío», admite una mención abreviada. La coincidencia completa tiene prioridad cuando se escribe el artículo. Las partículas que quedan fuera del fragmento del proyecto se conservan.

## 3. Decisiones

Se usa el nombre visible de la ficha y las referencias existentes del tenant. El catálogo de proyectos se lee al inicio y el proyecto detectado se vuelve a validar en la transacción. La consulta del interés existente y el cambio del nombre ocurren con el lead bloqueado, de modo que dos ejecuciones del comando no dupliquen el interés. Se conservan los tipos de operación e intereses ya cargados. El panel admite múltiples intereses para el mismo proyecto, por ejemplo por unidades distintas. Para mantener estable la simulación durante la aplicación, la ventana operativa debe evitar ediciones comerciales concurrentes sobre las fichas. No hay cambios de esquema.

## 4. Verificación

Se usó Docker con PHP 8.4 y MySQL 8.4. La simulación sintética de tres fichas reportó **2 `CREAR`**, **1 `SIN_COINCIDENCIA`** y cero escrituras. No se llevó a cabo una simulación con datos de Bellomo.

- `php artisan test tests/Feature/CRM/BackfillLeadInterestsFromNameTest.php tests/Feature/CRM/LeadInterestsTest.php`. 19 aprobadas, 206 aserciones, incluidas idempotencia, rollback, CSV, aislamiento entre tenants y denegación de aplicación sin confirmación. Los dos casos de la revisión fallaban antes del cambio y pasan con nombres Unicode, el límite de la columna y las variantes completa y abreviada de «El Rocío», incluida una abreviatura ambigua.
- Pint global aprobó 397 archivos y Pint aprobó los cambios posteriores de la revisión.
- PHPStan aprobó los cinco archivos PHP modificados. El análisis completo detectó un hallazgo preexistente en `tests/Feature/AgentRuntime/AgentTurnTest.php:1644` (`Queue::clear()` fuera de la interfaz de cola). Esa línea coincide con `develop`.
- Revisión de aislamiento independiente. El operador selecciona un tenant existente en la consola. Las lecturas, los bloqueos, las escrituras y la auditoría aplican ese mismo tenant. Las pruebas negativas verifican un proyecto y una ficha ajenos, y protegen contactos compartidos. La revisión del ajuste confirmó que se conservan el alcance por tenant y contacto, el bloqueo y la auditoría. El artículo opcional mantiene «Del» en el nombre del contacto y el empate entre proyectos sigue siendo ambiguo.

## 5. Ejecución y riesgos

En el entorno autorizado, redirigir la salida a un archivo de acceso restringido. El CSV contiene nombres y se usa únicamente para la revisión operativa. Los informes compartidos llevan conteos agregados.

```sh
umask 077
php artisan leads:backfill-interests-from-name --tenant='<id>' > simulacion-evp305.csv
```

Revisar el CSV, sobre todo las coincidencias ambiguas y los nombres que requieren decisión manual. Antes de ejecutar en producción, verificar que `2026-11-21.001_lead_interests.sql` esté aplicado y que EVP-301 forme parte de la versión desplegada. Obtener autorización expresa y verificar un backup de `leads`, `contacts` y `lead_interests`. Ejecutar en una ventana con el catálogo estable. El comando pide confirmar estos pasos en producción y rechaza por defecto la confirmación.

```sh
php artisan leads:backfill-interests-from-name --tenant='<id>' --apply > aplicada-evp305.csv
```

El comando conserva el nombre anterior en auditoría. Una excepción durante el procesamiento revierte la ficha en curso. Las transacciones anteriores ya confirmadas quedan registradas y una nueva ejecución recupera el trabajo faltante. Producción queda pendiente de la revisión y la autorización indicadas.
