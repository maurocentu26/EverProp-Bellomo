# EVP-303 — Filtro multiproyecto de Estadísticas

Rama `ticket/EVP-303-estadisticas-multiproyecto` · base `e138a5d` · código `60f35ec`, `1709c77` y `6016126` · 17/12/2026 · Codex para Álvaro Ruggeri.

## 1. Qué pedía el ticket

Elegir varios proyectos en **Estadísticas**, combinarlos con período, asesor y etapa, y conservar la selección al compartir la URL. El mismo conjunto de leads tiene que aplicarse a gráficos, métricas, cartera actual y conversaciones. [EVP-303](https://eversys.atlassian.net/browse/EVP-303)

## 2. Qué se implementó

- El [selector de proyectos](../../everprop-public/src/components/admin/statistics/StatisticsProjectFilter.tsx) usa casillas, búsqueda insensible a mayúsculas y tildes, «Todos los proyectos», «Sin proyecto» y etiquetas que se pueden quitar. Para un período personalizado, la selección se aplica junto con las fechas. «Restablecer filtros» limpia la selección y el encabezado indica los proyectos activos.
- El [panel](../../everprop-public/src/app/admin/estadisticas/page.tsx) restaura la selección desde la URL. La selección guarda en la URL solo IDs de proyectos y el indicador «Sin proyecto». El [modo demo](../../everprop-public/src/data/statistics-sample.ts) genera datos sintéticos con proyectos superpuestos y leads sin proyecto.
- El [endpoint](../../everprop-api/app/Domain/CRM/Http/Controllers/CommercialStatisticsController.php) acepta hasta 50 UUID vía `project_ids[]`, conserva el parámetro `project_id` y admite `without_project=1`. Si se envían ambos parámetros de proyecto, sus IDs se combinan. Los UUID desconocidos, ajenos o de proyectos dados de baja devuelven 404 y las entradas con formato inválido devuelven 422.
- Seleccionar varios proyectos aplica OR y el resultado se combina con AND con los demás filtros. Cada lead cuenta una vez aunque coincidan varias unidades o intereses. «Sin proyecto» se puede combinar con otros proyectos y abarca leads sin vínculos vigentes. Los vínculos e intereses descartados quedan fuera para ambas formas de filtrar y los convertidos siguen contando.
- La misma condición de pertenencia se usa para el lead y para la atribución de conversaciones. La cartera actual conserva su definición sin límite de fecha de alta. `TENANT_ADMIN` y `SALES_MANAGER` conservan el acceso. No hay cambios de esquema ni dependencias.

## 3. Por qué esta solución

Se reutilizan el endpoint, la política y los controles del panel. Los predicados SQL `EXISTS` conservan una fila por lead con ambas fuentes de pertenencia. El filtro decide sobre el lead completo. Las conversaciones requieren que el proyecto y la etapa correspondan al mismo lead del contacto. Los joins de pertenencia incluyen el tenant y la rama de intereses se omite si el esquema todavía no la incluye.

## 4. Cómo se verificó

- MySQL 8.4 y PHP 8.4 en Docker. `php artisan test tests/Feature/CRM/CommercialStatisticsTest.php` pasó **8 tests y 139 aserciones**. Cubre un UUID y varios, deduplicación, período y asesor/etapa, elegibilidad de conversaciones, «Sin proyecto», compatibilidad, UUID ajenos y el 403. Reproduce con `LeadInterests::syncUnitLink` el enlace descartado después del retiro de un interés, y prueba un interés sin unidad descartado y un vínculo convertido.
- Pint completo pasó **394 archivos** antes del ajuste de descartados. Pint y PHPStan del controlador y su prueba pasaron nuevamente al cerrar el ajuste. PHPStan del proyecto con `--memory-limit=1G` informó una referencia a `Queue::clear()` en `AgentTurnTest.php:1644`. El análisis focal del mismo archivo reprodujo el error en la base `e138a5d`.
- La suite API local amplia tuvo **1.405 aprobados, 12 fallidos y 2 omitidos** antes del último ajuste de descartados. Los 12 fallos aparecieron fuera de Estadísticas, en backups, datos de demostración y pruebas de integraciones. El resultado final del alcance es el de los 8 tests anteriores. GitHub aprobó [API quality](https://github.com/maurocentu26/EverProp-Bellomo/actions/runs/50117709274) y [Web quality](https://github.com/maurocentu26/EverProp-Bellomo/actions/runs/50117709347) para el código del PR en `9096bc6`.
- Estadísticas y regresiones del panel pasaron **17/17**. `npm run lint` salió sin errores, con 133 advertencias fuera de los archivos modificados. Los archivos modificados pasaron también con `--max-warnings 0`. La suite web amplia tuvo **306/311** y los cinco fallos fueron en asistente, cobranzas, conversaciones y conocimiento.
- Build normal y mock aprobados. Se verificó con el navegador en demo la búsqueda, combinar un proyecto con «Sin proyecto», recargar la URL, quitar una etiqueta y restablecer. Se aplicó Modern Web Guidance al tamaño, foco y semántica de las casillas.
- Revisión independiente con la pauta `tenant-isolation-reviewer`. Sin hallazgos de aislamiento. La revisión detectó la necesidad de excluir el espejo descartado de un interés retirado, cubierta con el ajuste y la regresión anterior.

## 5. Pendientes y riesgos

Los conteos de un proyecto pueden bajar respecto de la versión anterior si incluían unidades o intereses descartados, o vínculos a proyectos dados de baja. «Sin proyecto» considera los vínculos vigentes. Las unidades convertidas siguen contando.

La vista Tabla usa este filtro al integrarse con [EVP-208](https://eversys.atlassian.net/browse/EVP-208). El filtro de origen depende de [EVP-304](https://eversys.atlassian.net/browse/EVP-304). QA local con datos sintéticos. Pendiente de validar con el entorno de staging después de la revisión.
