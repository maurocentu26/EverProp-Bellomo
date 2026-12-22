# EVP-334 — Estadísticas: «Sin proyecto» infla las fichas por proyecto, all_time cuenta conversaciones sin mensaje entrante y «En cartera» nunca se calcula

Rama `ticket/EVP-334-estadisticas-datos` · base `origin/develop` (1a8c2d45) · commits `4420c787`… · fecha 2026-12-22 · Claude Code con Mauro Centurión

## 1. Qué pedía el ticket
El objetivo es que `/admin/estadisticas` muestre cifras coherentes con cualquier combinación de filtros. Hay tres cálculos de la API con errores. La prueba cruzada de EVP-322 los detectó: 164 de 766 combinaciones de filtros diferían, todas por los errores 1 y 2.

1. Sin filtro de proyecto, «Fichas cargadas por proyecto» ignoraba las unidades vinculadas en `lead_properties` y leía solo `lead_interests`. Por eso los leads del formulario web, del asistente y los vinculados a mano caían en «Sin proyecto».
2. Con «Todo», entraban las conversaciones con `first_inbound_at` nulo, por ejemplo los WhatsApp que inicia un asesor. Daban tiempos de resolución negativos e inflaban consultas y pendientes.
3. «En cartera» siempre mostraba «No disponible» porque buscaba la columna `leads.in_portfolio`, que no existe. La decisión de producto fue calcularlo desde `lead_portfolios`.

Fuera de alcance: el formato del Excel (EVP-322), el tratamiento de vínculos al quitar un interés (EVP-315), cambios de esquema SQL y el frontend.

## 2. Qué se implementó
- [`CommercialStatisticsTable.php:76`](../../everprop-api/app/Domain/CRM/Services/CommercialStatisticsTable.php): las altas por proyecto siempre leen las unidades vinculadas vigentes (`$visibleLinks`), además de los intereses. Antes solo lo hacían con filtro o sin tabla de intereses. `projectBucket` ya combinaba las dos fuentes: si apuntan al mismo proyecto cuenta ahí, y si apuntan a proyectos distintos va a «Varios proyectos». Así, la fila de cada proyecto coincide con la vista filtrada por ese proyecto.
- [`CommercialStatisticsController.php:225`](../../everprop-api/app/Domain/CRM/Http/Controllers/CommercialStatisticsController.php): las conversaciones exigen `first_inbound_at` no nulo, con período o sin él. Una conversación que inicia un asesor entra cuando el cliente responde, porque `InboundMessageService` completa esa fecha en el primer mensaje entrante.
- [`CommercialStatisticsController.php:68`](../../everprop-api/app/Domain/CRM/Http/Controllers/CommercialStatisticsController.php) y [`:179`](../../everprop-api/app/Domain/CRM/Http/Controllers/CommercialStatisticsController.php): «En cartera» cuenta las fichas de la cohorte que tienen protección vigente al momento de la consulta: un `EXISTS` sobre `lead_portfolios` con `removed_at` nulo y `expires_at` posterior a ahora (UTC). Es el mismo criterio que `LeadPortfolio::eligibility`. Se atribuye por asesor según el asesor asignado a la ficha, como el resto de la fila. La disponibilidad pasa a depender de que exista la tabla.
- El frontend no cambia: ya mostraba el número cuando la API lo enviaba, y el Excel de EVP-322 también lo toma de `in_portfolio`.
- Sin cambios de esquema, configuración ni variables.

## 3. Por qué esta solución
- Se reutilizaron las subconsultas `$visibleLinks` y `projectBucket`, que ya se usaban con filtro y en operaciones. La corrección 1 borra una condición; no agrega lógica.
- EVP-303 (81cb927b) había conservado a propósito la agrupación solo por intereses sin filtro. Este ticket revierte esa decisión porque dejaba la vista sin filtro contradiciendo a la filtrada.
- Para cartera había dos opciones: calcularla o quitarla de la pantalla. Se eligió calcularla (decisión registrada en Jira). Se tomó la protección vigente ahora porque es lo que muestra la pantalla de Cartera. La tabla mensual (`portfolio_by_advisor`) mantiene su reconstrucción histórica por titular.
- La condición sobre `first_inbound_at` se aplica a toda la consulta y no solo a «Todo». Con período ya era redundante, y así no hace falta otra protección en el cálculo de tiempos.

## 4. Cómo se verificó
Entorno: instancia Compose aislada `everprop-evp334`, con MySQL 8.4 y PHP 8.4 en Docker, recién importada y con baseline SHA-256 verificado. Las pruebas corren sobre la base de pruebas propia de esa instancia; no se usó SQLite.

- **Pruebas nuevas, una por error, que fallan antes y pasan después.** Cada una incluye datos de otra empresa que no deben contar:
  - [`test_unfiltered_project_rows_read_linked_units_like_the_filtered_view`](../../everprop-api/tests/Feature/CRM/CommercialStatisticsTableTest.php): antes, las filas daban otros números («two arrays are identical»). Ahora dan Alfa 2 y «Sin proyecto» 1, iguales a la vista filtrada por Alfa y a la de «Sin proyecto».
  - [`test_all_time_ignores_conversations_without_an_inbound_message_in_any_tenant`](../../everprop-api/tests/Feature/CRM/CommercialStatisticsTest.php): antes, «Todo» contaba 2 conversaciones. Ahora cuenta 1, con respuesta de 30 min y resolución de 60 min, igual que con período.
  - [`test_in_portfolio_counts_cohort_leads_with_live_protection_without_crossing_tenants`](../../everprop-api/tests/Feature/CRM/CommercialStatisticsTest.php): antes devolvía `null`. Ahora devuelve 2 en el período (una protección vencida, una quitada y una ficha fuera de la cohorte no cuentan), 1 con el filtro de asesor y 3 con «Todo».
- **Pruebas ajustadas al nuevo criterio:**
  - `in_portfolio` pasa de `null` a `0` en `test_project_filter_combines…`.
  - En `test_project_rows_only_include_selected_projects…`, la vista sin filtro pasa de «Fuera del filtro» 3 (solo por intereses) a «Sin proyecto» 1, «Varios proyectos» 4 y «Fuera del filtro» 1.
- **Pruebas de estadísticas:** `php artisan test` de los dos archivos pasa 15 pruebas con 269 aserciones. Antes del cambio, 3 fallaban y 12 pasaban.
- **Suite completa:** `php artisan test` pasa 1516 pruebas con 12216 aserciones y 2 omitidas; duró 887 s.
- **Pint:** `vendor/bin/pint --test` completo pasa.
- **PHPStan:** `vendor/bin/phpstan analyse` completo, con `--memory-limit=2G`: `[OK] No errors`.
- **Revisión `tenant-isolation-reviewer`:**
  - Sin hallazgos bloqueantes ni altos. Confirmó que las subconsultas nuevas filtran por el tenant de la sesión, el orden de los bindings de los `EXISTS` y que no hay doble conteo (`uq_lead_portfolios_lead`).
  - Hallazgo medio sobre las pruebas: las filas ajenas cuelgan de leads o conversaciones ajenas, así que el filtro externo ya las excluye. Las pruebas no demuestran por sí solas el filtro interno. Lo cubren las claves foráneas compuestas `(tenant_id, …)`, que impiden insertar un vínculo cruzado. Se acepta como defensa en profundidad.
  - Las dos notas de corrección (cartera vigente hoy contra la tabla histórica, y proyectos dados de baja) están en la sección 5.
- **Navegador (2026-12-22):**
  - **Entorno y datos:** panel de `develop` (sin cambios) con `next dev` en `127.0.0.1:3000`, contra la API de esta rama en la instancia `everprop-evp334`. Los datos son los de `everprop:local-demo` más `everprop:statistics-demo`: 1510 fichas, con unidades vinculadas y sin intereses. A eso se sumaron 6 protecciones de cartera (4 vigentes y 2 vencidas) y 3 conversaciones de WhatsApp resueltas sin mensaje entrante. Se ingresó con la cuenta de administrador de demostración y el período «Todo».
  - **«En cartera»:** la tarjeta de estado muestra «En Cartera de Protección: 4», y la tabla del equipo, 2 por asesor. La tabla mensual «Cartera por vendedor» suma 6 porque reconstruye el historial e incluye las vencidas: es la diferencia descrita en la sección 5.
  - **Conversaciones:** el panel muestra 300 consultas sin respuesta de 1.500 y una resolución de 7 h 49 min. Las 3 conversaciones sin mensaje entrante no cuentan; con el código anterior habrían sumado 1.503 y restado unos 30 días de resolución cada una.
  - **«Fichas cargadas por proyecto»:** sin filtro da «Sin proyecto» 10, Loteo San Pablo 1 819, Remanente El Rocío 280 y Valle Verde Loteo 401, sobre 1.510. Con el código anterior, como la demo no tiene intereses, las 1.510 caían en «Sin proyecto». Al filtrar por Loteo San Pablo 1, la vista da 819, igual que su fila sin filtro.
  - **Excel:** se exportó con «Todo» y se leyó el archivo generado. La hoja Resumen dice «En cartera de protección: 4», la hoja Equipo tiene 2 por asesor y la hoja Fichas da los mismos totales por proyecto que la pantalla.
  - Al terminar se limpió la caché de Laravel (`optimize:clear`) y se detuvieron el panel y el stack, sin borrar volúmenes.

## 5. Pendientes y riesgos
- Las cifras visibles cambian porque se corrigen. Sin filtro de proyecto, «Sin proyecto» baja y los proyectos o «Varios proyectos» suben. Con «Todo» bajan consultas y pendientes. «En cartera» pasa de «No disponible» a un número. Conviene avisarle al cliente.
- «En cartera» es una foto del momento de la consulta, no del período: una ficha protegida en octubre y vencida hoy no cuenta.
- Sigue igual que antes una diferencia previa con los proyectos dados de baja: las altas los excluyen y las operaciones sin filtro los cuentan.
- Commit, push y PR autorizados por el usuario el 2026-12-22. El merge a `develop` queda a cargo de una persona, después de revisar.
