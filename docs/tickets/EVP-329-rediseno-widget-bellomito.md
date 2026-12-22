# EVP-329 · Rediseño del widget web Bellomito

Rama `ticket/EVP-329-rediseno-widget-bellomito` desde `develop` (`64e3ee8`). Verificación local del 21 de diciembre de 2026. [Ticket](https://eversys.atlassian.net/browse/EVP-329)

## 1. Qué pedía el ticket

Aplicar la identidad de Bellomo al lanzador y al chat, con una presentación pensada para cada pantalla. El ticket exige contraste WCAG 2.1 AA, foco visible, objetivos táctiles de al menos 44 px y respeto a la preferencia de movimiento reducido. La validación con Gemini real y el veredicto en staging son requisitos previos al PR.

## 2. Qué se implementó

- El [lanzador](../../everprop-public/public/eversys-widget.js) usa el isotipo oficial y el degradado de marca. Mantiene el título y el color personalizados por el sitio anfitrión. El color personalizado elige texto blanco o negro por contraste. El botón informa el estado abierto, el chat tiene un cierre visible y Escape restaura el foco.
- La [vista del chat](../../everprop-public/src/components/public/ChatWidget.tsx) usa la tipografía Avenir Next LT Pro que ya carga el panel. El historial tiene su propio desplazamiento, las respuestas largas se ajustan al ancho y el compositor conserva su posición al pie. Los adjuntos, los estados de sesión y los reintentos siguen usando el flujo existente.
- El campo de mensaje crece con borradores de varias líneas y mantiene el desplazamiento interno al alcanzar el límite. Usa `field-sizing` y dos líneas visibles en navegadores anteriores. Enter respeta la composición de texto del teclado.
- Los [estilos del chat](../../everprop-public/src/components/public/chat-widget.css) exponen colores, contornos, radio y tamaño de controles como variables `--chat-*`. El equipo de EVP-330 recibió los nombres para aplicarlos a tarjetas, chips y galería.
- El marco usa el área visible de la ventana y sus márgenes de seguridad. La apertura y el cierre reutilizan el mismo iframe para mantener el borrador y el historial. El comando de cierre del iframe solo se acepta de la ventana y el origen configurados.

| Pantalla | Comportamiento |
| --- | --- |
| Móvil y ventanas bajas | Chat a pantalla completa con compositor al pie |
| Tablet | Diálogo centrado con fondo atenuado y mayor ancho de lectura |
| Escritorio | Panel acoplado a la derecha que permite seguir interactuando con el sitio |
| Pantalla ancha | Panel de hasta 656 × 736 px y más espacio para texto y contenido enriquecido |

## 3. Por qué esta solución

El manual define el degradado de `#00375C` a `#446AA7`, el negro `#201F1F`, el isotipo y Avenir Next LT Pro. Esos elementos se reutilizan directamente. Los fondos claro `#F1F6FF` y oscuro `#0C1829`, los acentos `#155294` y `#83B4FF` y los colores de estados son adaptaciones del widget. El blanco sobre los extremos del degradado da 12,35:1 y 5,43:1. [Manual de identidad Bellomo](https://drive.google.com/file/d/1BHeB5U3dVJaZfNmUVOsJX3N_4z430h7B/view)

Se usó el diálogo nativo y el área visible de la ventana siguiendo Modern Web Guidance. En móvil y tablet el navegador mantiene el foco dentro del diálogo. En escritorio se conserva el acceso a la página para poder consultar un proyecto mientras se conversa.

## 4. Cómo se verificó

- `node --test tests/widget-palette.test.mjs tests/chat-session.test.mjs` pasó con 6 pruebas. La paleta verifica 4,5:1 para texto y 3:1 para bordes y foco sobre las superficies previstas. Pasaron TypeScript, ESLint de los archivos cambiados y el build de Next.
- Se ejecutó el panel local de Next con una API de prueba en loopback. El navegador abrió el lanzador, envió consultas, recibió texto corto y largo, presentó ejemplos simulados de confirmación de contacto, solicitud de visita y derivación, conservó el historial al reabrir y mostró el control de reintento tras una falla simulada.
- Chromium verificó 14 combinaciones claras y oscuras de `390×844`, `834×1194`, `1280×800`, `1680×1050`, `390×420`, `320×568` y `640×400`. Comprobó objetivos táctiles, movimiento reducido, foco con Escape, cierre por botón y mensajes sin desplazamiento horizontal. Con escalado visual al 200 %, el compositor se mantuvo dentro del área de `683×384`.
- WebKit en Linux reprodujo el recorte del borrador de dos líneas. Tras el ajuste, el widget combinado con EVP-330 pasó a `390×844` y `844×390`. El borrador quedó visible, los mensajes largos permitieron desplazamiento y el evento de composición no disparó un envío. El diálogo devolvió el foco al lanzador. [Retrato claro](evidence/EVP-329/webkit-retrato-claro.png) · [Paisaje oscuro](evidence/EVP-329/webkit-paisaje-oscuro.png)
- Axe verificó el iframe en modo claro y oscuro con 23 reglas aplicables aprobadas y cero infracciones. Marcó el contraste del texto sobre el degradado para inspección manual. Los extremos de la marca se verificaron por luminancia.
- El hilo principal repitió la apertura, el envío de una consulta sintética y el cierre a `390×844` en el navegador interno. Confirmó que el compositor estaba visible y que el lanzador volvió al estado colapsado.
- La variante móvil local pasó 14 de 14 comprobaciones del recorrido vertical con el panel construido, la API Laravel, MySQL 8.4, Redis y el worker. Se verificaron el foco al abrir y cerrar, el reintento sin duplicados, la respuesta del asesor, la reapertura de la conversación y la conservación del borrador con 200 px de altura visible simulada. La prueba usó dos tenants sintéticos y el proveedor Gemini desactivado.

| Pantalla | Claro | Oscuro |
| --- | --- | --- |
| Móvil | [390×844](evidence/EVP-329/movil-light.png) | [390×844](evidence/EVP-329/movil-dark.png) |
| Tablet | [834×1194](evidence/EVP-329/tablet-light.png) | [834×1194](evidence/EVP-329/tablet-dark.png) |
| Escritorio | [1280×800](evidence/EVP-329/escritorio-light.png) | [1280×800](evidence/EVP-329/escritorio-dark.png) |
| Pantalla ancha | [1680×1050](evidence/EVP-329/pantalla-ancha-light.png) | [1680×1050](evidence/EVP-329/pantalla-ancha-dark.png) |
| Altura reducida | [390×420](evidence/EVP-329/bajo-light.png) | [390×420](evidence/EVP-329/bajo-dark.png) |

[Vista del lanzador móvil](evidence/EVP-329/lanzador-movil-claro.png)

## 5. Pendientes y riesgos

La corrida real con Gemini sigue pendiente. Debe hacerse en **Probar Asistente** y en el widget embebido de staging, con conversaciones completas, confirmación de contacto, visita y derivación. El acceso del navegador de esta sesión quedó bloqueado por la autenticación de staging. Antes de abrir el PR, registrar el veredicto y adjuntar capturas por tamaño y tema. Hace falta una prueba de teclado físico/virtual y lector de pantalla en dispositivos reales. [Staging](https://staging.everprop.app/)
