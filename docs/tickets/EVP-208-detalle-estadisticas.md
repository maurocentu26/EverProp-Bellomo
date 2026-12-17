# EVP-208 — Detalle de la vista de gráficos en Tabla

Rama `ticket/EVP-208-detalle-estadisticas` · 17/12/2026 · Codex para Álvaro Ruggeri.

## 1. Alcance

La segunda ampliación de EVP-208 pide llevar a la pestaña Tabla cada sección de los gráficos con su mismo conjunto de datos y filtros. El [PR #267](https://github.com/maurocentu26/EverProp-Bellomo/pull/267) entrega la planilla mensual. Este segundo PR cubre los criterios 8 y 9. [Ticket](https://eversys.atlassian.net/browse/EVP-208) · [Revisión de Mauro](https://github.com/maurocentu26/EverProp-Bellomo/pull/267#issuecomment-7821525368)

## 2. Implementación

- La [pestaña Tabla](../../everprop-public/src/components/admin/statistics/StatisticsTable.tsx) incluye dos bloques con anclas, **Planilla mensual** y **Detalle de la vista de gráficos**. Si el backend omite la planilla mensual, el detalle de los gráficos sigue disponible.
- El [detalle](../../everprop-public/src/components/admin/statistics/StatisticsChartTables.tsx) incorpora indicadores principales, los dos estados de cartera, evolución, ranking, atención, detalle de cartera, cartera actual por asesor y métricas adicionales. Mantiene «Sin asignar» y los valores faltantes donde corresponde.
- Primera respuesta muestra una sola vez «Sin datos» cuando falta una medición. La etiqueta de estado acompaña únicamente tiempos disponibles.
- Ambas vistas usan el mismo payload y las mismas definiciones para indicadores, columnas y agrupación temporal. En atención, los totales usan las medias ponderadas de la API, calculadas sobre las conversaciones aplicables. La evolución usa el agrupamiento del gráfico por día, semana o períodos de 30 días, según el rango.
- Las 14 tablas usan `<caption>`, encabezados con `scope` y regiones desplazables con primera columna fija. El contenedor mantiene el texto para lectores de pantalla dentro de la región de desplazamiento. El modo mock también reproduce el estado sin filas de asesores cuando el período carece de actividad.

## 3. Decisiones

- El detalle se arma en el frontend usando datos y cálculos ya disponibles, sin un endpoint ni solicitud nuevos. La pantalla conserva los mismos controles y la carga de la planilla mensual sigue bajo demanda. Las comparaciones incluyen los mismos filtros y no promedian porcentajes ni tiempos de los asesores.
- Se reutilizó la presentación existente para conservar los estados, el diseño y el comportamiento de los gráficos. La exportación a CSV sigue como opción fuera de esta entrega.

## 4. Verificación

- `npm run test:statistics`: **23/23**. Incluye los captions, las dos anclas, los tres intervalos de evolución, la igualdad de totales entre tabla y gráfico, la combinación de asesor, etapa y dos proyectos, y los estados vacíos.
- Build normal y build mock aprobados. Lint del alcance sin advertencias. El lint general tuvo 133 advertencias existentes y cero errores antes de los ajustes finales de contención y mock. La suite web amplia cerró en **312/317**, con las cinco fallas ya reproducidas en la base en asistente, cobranzas, conversaciones y conocimiento.
- Chromium con el build mock, a 375 px y a 1440 px. Se verificaron la navegación por teclado, las nueve tablas del detalle, la paridad de cuatro indicadores y de ambas series del gráfico, y el recálculo al cambiar de período. A 375 px la página y el panel conservaron el ancho del viewport. La tabla se desplazó 74 px y el encabezado fijo mantuvo su posición. Sin errores de navegador en el recorrido.
- Revisión independiente de las definiciones y los filtros del detalle. Las consultas y políticas de la API se mantienen fuera del diff. Se aplicó Modern Web Guidance en los captions, los encabezados y el desplazamiento.
- Después de la revisión, las 23 pruebas focales volvieron a pasar. En navegador, con dos proyectos filtrados, se verificó la explicación de «Varios proyectos» y que Primera respuesta muestra una sola vez «Sin datos» para un asesor sin mediciones.

## 5. Pendientes

- Revisar en orden [#265](https://github.com/maurocentu26/EverProp-Bellomo/pull/265), [#267](https://github.com/maurocentu26/EverProp-Bellomo/pull/267) y este segundo PR.
- Verificar la combinación real con el filtro de origen cuando se integre [EVP-304](https://eversys.atlassian.net/browse/EVP-304). Al comienzo de este cambio, Jira indicaba que estaba en curso y la rama de esta entrega aún no tenía ese filtro.
