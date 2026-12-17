# EVP-208 — Vista Tabla de Estadísticas

Rama `ticket/EVP-208-estadisticas-tabla-cartera` · implementación `737fde0` · 17/12/2026 · Codex para Álvaro Ruggeri.

## 1. Alcance

Este es el primer PR de EVP-208. La ampliación del 17/12 pide trasladar las secciones de la planilla a una pestaña **Tabla**. Incluye operaciones por proyecto y por ejecutivo, altas por asesor y por proyecto, entrevistas, WhatsApp y cartera protegida mensual. La tarjeta de cartera activa hoy conserva el criterio por etapa y se puede filtrar desde el desglose. Los criterios 8 y 9, que agregan el detalle equivalente a los gráficos, se entregan en un segundo PR del mismo ticket. [EVP-208](https://eversys.atlassian.net/browse/EVP-208)

## 2. Implementación

- El [controlador](../../everprop-api/app/Domain/CRM/Http/Controllers/CommercialStatisticsController.php) devuelve `data.table` cuando recibe `include_table=1`. Gráficos y tabla comparten los filtros de período, asesor, etapa y proyectos de EVP-303. Las métricas de conversaciones conservan el alcance de los gráficos.
- [CommercialStatisticsTable](../../everprop-api/app/Domain/CRM/Services/CommercialStatisticsTable.php) arma hasta 12 meses de calendario en la zona horaria argentina. Las operaciones usan `won_at`, el titular registrado al cierre si existe y la unidad convertida cuando identifica un solo proyecto. Las operaciones por proyecto y por ejecutivo tienen totales reconciliables.
- Las altas se cuentan por fecha de creación. La agrupación por proyecto usa intereses vigentes y separa «Varios proyectos» de «Sin proyecto». Cuando aparece «Varios proyectos», la tabla explica que cada ficha con más de un proyecto de interés se cuenta una sola vez. La pertenencia del filtro también reconoce vínculos vigentes de unidades, incluidos los de fichas anteriores al alta de intereses.
- Las entrevistas usan visitas no canceladas y su asesor asignado. WhatsApp cuenta fichas del canal. Los meses anteriores a la primera cuenta o ficha de WhatsApp observada se muestran como `s/d`.
- La cartera usa `lead_portfolios` y los cambios de titular o ciclo disponibles en auditoría. Un cliente cuenta una vez por mes, atribuido al último titular que tuvo protección efectiva en ese tramo. La tarjeta «Cartera activa hoy» usa la categoría de la etapa y mantiene el período de alta libre.
- [La pestaña](../../everprop-public/src/components/admin/statistics/StatisticsTable.tsx) conserva los controles del panel, permite filtrar por «Sin asignar» y muestra tablas con columnas mensuales, totales y primera columna fija. El desplazamiento horizontal se puede usar con teclado.

## 3. Decisiones

Se reutilizó el endpoint y la política existente de estadísticas. `include_table` mantiene la carga adicional acotada a la vista que la solicita. Las consultas se apoyan en filtros de tenant explícitos, joins por tenant e ID y el rol de administrador o gerente. La agregación opera sobre la ventana mensual y recorre consultas con cursores. La cartera se atribuye al titular del mes, mientras que los cierres usan la asignación registrada al momento del cierre. Se mantiene un único destino por lead en cada agregado. Sin cambios SQL ni dependencias.

## 4. Verificación

- PHP 8.4, MySQL 8.4 y Redis locales. Baseline inmutable verificado por SHA-256 y forwards importados. Estadísticas integradas con EVP-303: **10 pruebas, 193 aserciones**. Cubren totales, cambio de mes en Argentina, visitas canceladas, cartera con reingreso y traspaso, varios proyectos, opción «Sin proyecto», rol 403 y datos sintéticos de dos tenants.
- Frontend: **11 pruebas de Estadísticas y 8 del rediseño existente**. La prueba de navegador en mock a 375 px cubrió teclado, scroll con primera columna fija, filtro de proyecto persistido en URL, filtro por asesor y restablecimiento.
- Revisión independiente `tenant-isolation-reviewer`. Se verificaron el tenant de contexto, roles, consultas y labels de salida. La integración excluye intereses descartados en las altas y conserva la atribución histórica de una operación a su proyecto archivado cuando todavía existe el vínculo.
- En la base `e138a5d` se reprodujeron cinco fallas de la suite web amplia en áreas ajenas a Estadísticas y el hallazgo de PHPStan sobre `Queue::clear()` en `AgentTurnTest.php:1644`.

## 5. Pendientes

- Orden de integración: primero [EVP-303 / PR #265](https://github.com/maurocentu26/EverProp-Bellomo/pull/265). Este borrador apunta a la rama de EVP-303 para revisar solo el diff de la Tabla.
- [EVP-304](https://eversys.atlassian.net/browse/EVP-304) aporta el origen. Al integrar su filtro, la Tabla debe conservar la misma base de leads y exigir lead asociado en entrevistas cuando se filtre por origen. Su combinación no está validada.
- La auditoría disponible determina qué períodos pueden reconstruirse. La cobertura histórica de WhatsApp se infiere de registros del tenant. CSV opcional queda fuera de esta entrega. Staging pendiente de validación después de revisión.
