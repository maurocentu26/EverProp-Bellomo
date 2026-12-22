# EVP-330 — Respuestas enriquecidas en Bellomito

Rama `ticket/EVP-330-respuestas-enriquecidas-widget` desde `develop` (`64e3ee8`). Trabajo local del 21 de diciembre de 2026. [Ticket](https://eversys.atlassian.net/browse/EVP-330)

## 1. Qué pedía el ticket

Mostrar fichas, galerías y comparaciones con el catálogo público del ERP, mantener la conversación entre rutas y usar la página actual para consultas implícitas. Los botones comerciales deben respetar la confirmación de contacto y la confirmación humana de visitas. Los puntos de interés requieren un origen aprobado y el mapa requiere configuración autorizada.

## 2. Qué se implementó

- [`mostrar_proyectos`](../../everprop-api/app/Domain/AgentRuntime/Tools/MostrarProyectos.php) propone hasta dos identificadores de proyectos por respuesta. El servidor valida tenant, publicación y formato. Guarda los identificadores con la respuesta y vuelve a consultar los datos publicados para construir las fichas.
- El [catálogo del widget](../../everprop-api/app/Domain/AgentRuntime/Tools/WidgetProjectCards.php) arma fichas con superficie publicada del lote, ubicación, estado de obra, equipamiento y medios registrados en R2. Next genera miniaturas y la galería carga el archivo original. Las fichas excluyen precios, disponibilidad de unidades y códigos de unidad.
- El [cargador](../../everprop-public/public/eversys-widget.js) conserva el iframe en navegación interna con un adaptador del sitio. Si el sitio recarga, el widget restaura su apertura e historial cuando el navegador admite almacenamiento. El cargador comparte solo la ruta canónica de un proyecto. El backend vuelve a validar el alcance de esa pista.
- El [coordinador](../../everprop-api/app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php) limita a herramientas de lectura los turnos de contexto implícito y los que solicitan fichas. El [componente](../../everprop-public/src/components/public/ChatRichContent.tsx) muestra las fichas, planos aprobados y un pedido de contacto como borrador en el chat. La persona decide si lo envía y el flujo de contacto sigue en el servidor.
- La [lectura incremental](../../everprop-api/app/Domain/Conversations/Http/Controllers/PublicChatController.php) actualiza un lote acotado de fichas ya mostradas. Si un proyecto se oculta, el cliente retira la ficha y cierra su galería. Si se retira solo la foto abierta, el componente la quita y cierra la galería sin quitar la ficha. [Probar asistente](../../everprop-public/src/app/admin/probar-asistente/page.tsx) reutiliza la vista para que el evaluador pueda revisar fichas y medios.
- El [editor web](../../everprop-public/src/components/admin/LandingV11Fields.tsx) permite cargar superficie cubierta, mes previsto de entrega y hasta ocho lugares cercanos con coordenadas. Los datos se muestran cuando están aprobados en un proyecto publicado. También se conserva el enlace de Google Maps si cumple la validación del editor.
- El [mapa interactivo](../../everprop-public/src/components/public/WidgetProjectMap.tsx) muestra el proyecto y sus lugares cercanos con Leaflet. Está deshabilitado por defecto. Si el entorno autoriza `CONVERSATIONS_WEB_MAP_PROVIDER=openstreetmap`, el widget solicita teselas únicamente cuando el visitante abre el mapa.
- El botón de visita deja un borrador para que el visitante elija enviarlo. El servidor comprueba destino, franja y contacto antes de mostrar un resumen. Solo un «sí» posterior al resumen permite registrar la solicitud. Un asesor sigue a cargo de confirmar la visita.

## 3. Por qué esta solución

ERP, publicación y registros de R2 determinan el contenido. El modelo elige referencias y habla con el visitante. La lectura del mensaje y las fichas usa el mismo tenant de la sesión o de la consola autorizada. Las comparaciones conservan los campos publicados y la galería usa el diálogo nativo. Los estilos toman las variables de diseño de EVP-329 cuando están disponibles.

## 4. Cómo se verificó

- La suite enfocada en widget y panel pasó 12 pruebas y 802 aserciones. La suite ampliada de conversaciones y runtime ejecutó 116 pruebas, con 115 aprobadas, una omitida y 2.511 aserciones en MySQL aislado. La prueba de revalidación fija el cupo en su configuración local para no depender de las solicitudes de otras pruebas.
- Las regresiones cubren un proyecto de otro tenant, una ruta fuera del contrato, acciones comerciales bloqueadas en una consulta de solo lectura, restricciones del texto publicado y proyectos retirados del sitio.
- TypeScript, build, la suite de almacenamiento del chat, Pint y PHPStan pasaron. ESLint informó cuatro avisos existentes en la pantalla de pruebas del asistente.
- Las revisiones independientes de aislamiento y seguridad señalaron la diferencia entre el permiso que describe el prompt y el que aplica el servidor, la numeración en los nombres de proyecto, la filtración de códigos en campos editoriales y la revocación de fichas en el historial abierto. Las regresiones prueban esos casos con datos sintéticos.
- Chromium verificó el widget con EVP-329 en una copia temporal. Conservó el iframe y el borrador al cambiar de ruta dentro del sitio de prueba. El botón de contacto completó el borrador y la siguiente lectura retiró la ficha despublicada junto con su galería. El servidor sintético registró 404 para `/api/v1/auth/me`, que queda fuera de ese recorrido. Al integrar las ramas hay que aplicar juntos los cambios del cargador y de `ChatWidget.tsx`, como se hizo en esa copia.
- En Chromium a 390 y 1280 px se volvió a probar la integración con el diseño de EVP-329. El botón de visita completó el borrador sin enviar nada, y se verificaron los campos del editor en la ficha, dos marcadores, la atribución y el enlace de respaldo. Se comprobó que las teselas se solicitan al abrir el mapa y que la despublicación retira la ficha con el mapa abierto. Las teselas se interceptaron con una imagen local de prueba.
- En «Probar asistente», Chromium a 390 y 1280 px verificó los campos, el mapa bajo demanda y el retiro del proyecto al refrescar. Al retirar una foto abierta, la galería se cerró y la ficha siguió visible. La prueba usó respuestas de API sintéticas y comprobó que esas acciones solo hicieron lecturas.
- En una segunda prueba, Chromium usó el panel, la API y MySQL de QA. Los endpoints reales autenticaron a una operadora de prueba y guardaron su sesión y su mensaje. Un turno de bot sembrado con el ID del proyecto mostró la ficha publicada. Al retirar una foto, se cerró la galería. Al despublicar el proyecto, la ficha desapareció y los mensajes siguieron visibles. Las fotos se sirvieron localmente y el tenant de prueba registró cero ejecuciones del asistente. La inferencia con Gemini y el acceso a R2 quedan pendientes de su prueba en staging.
- Las pruebas enfocadas de editor, catálogo, fichas y panel ejecutaron 38 casos y 412 aserciones en MySQL aislado.
- Con EVP-326 y su esquema en el MySQL aislado, 22 pruebas y 331 aserciones verificaron el consentimiento, la visita por proyecto, dos franjas en un día, la recuperación ante datos faltantes y el control de duplicados. La revisión independiente comprobó la revalidación de publicación y contacto antes de escribir.

## 5. Pendientes y riesgos

- Las visitas por proyecto requieren integrar EVP-326 y su forward `2026-12-21.001`. Al combinar las ramas hay que reconciliar `SolicitarVisita`, `AgentCoordinator` y `PromptBuilder`. EVP-330 no agrega otro forward.
- La carga editorial de superficies cubiertas, fechas y puntos de interés reales queda a cargo de quien tenga permiso de publicación. La activación del mapa interactivo requiere aprobar el proveedor para Bellomo y verificar su operación en staging.
- La web Bellomo tiene su propio chat nativo y requiere comprobar la integración con su cliente. La prueba nueva cubre el widget embebido del panel y la consola de pruebas. Falta el veredicto con Gemini real en ambas superficies de staging antes de abrir el PR. [Staging](https://staging.everprop.app/)
