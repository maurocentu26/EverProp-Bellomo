# EVP-223 — Editor del contrato landing v1.1

Rama `ticket/EVP-223-landing-editor` · implementación inicial `02b2bf8` (2026-12-01, Álvaro con Codex), actualización 2026-12-09, rediseño del editor 2026-12-10 (Mauro con Claude Code).
Fuente: https://eversys.atlassian.net/browse/EVP-223 (En curso, asignado a Álvaro). Contrato: adjunto `EVERPROP_CONTRATO_LANDING_v1.1.md` (§3.1, §3.3, §7, §8).

## 1. Qué pedía el ticket

Editar desde Proyectos web los campos de prioridad 1 del contrato landing v1.1 (eslogan, estado comercial, detalle, medidas de lote, servicios, dato clave, link de Maps y coordenadas), con los errores 422 junto a cada campo, vista previa del estado sin "Pre-venta", y la posibilidad de guardar, recargar y vaciar cada campo. Incluía coordinar con un rediseño de `ProjectWebEditor.tsx` que Mauro tenía sin commitear.

## 2. Qué se implementó

- **Base de Álvaro (02b2bf8, d22ffd1):** tipos y vocabularios §3.1/§3.3 en `project-landing.ts`, campos nuevos en el editor, errores accesibles y requisitos de publicación para loteos.
- **Rediseño del editor (10/12).** El rediseño local de Mauro se perdió en un cambio de computadora; se rehízo a partir del contrato v1.1:
  - Formulario ordenado según dónde aparece cada dato en la landing: Publicación, Identidad, Estado comercial, Datos del loteo, Dato clave, Ubicación y, plegados, Descripción y características, Portada/logo/galería y Documentos. Una sección plegada se abre sola si tiene un error 422.
  - Requisitos de publicación en vivo arriba, con las mismas reglas que exige la API (§7). Si el proyecto ya está publicado, avisa que no se podrá guardar hasta completarlos.
  - Estado comercial con los 6 botones, botón "Quitar estado", detalle opcional y el texto y grupo que mostrará la web. Se quitó el campo libre "Etiqueta de estado": `status_label` se compone a partir del estado.
  - Medidas y servicios solo en loteos; dato clave en el resto. Si un campo oculto ya tiene valor, se muestra igual. "Marcar los básicos" agrega los 4 servicios básicos de §3.3 sin repetir.
  - Coordenadas en un solo campo, pegadas tal como las copia Google Maps (`-24.25, -65.28`). Aviso local si el texto es inválido o si el link no es de los hosts de Maps que acepta la API (la API sigue siendo la autoridad).
  - Tarjeta de vista previa al costado, actualizada mientras se edita. El modal "Previsualizar en Landing" muestra eslogan, estado compuesto, medidas o dato clave, servicios y el link de `maps_url`.
  - Ayudas del contrato: descripción sin link de Maps; características solo con amenidades (§3.4).
- Archivos: `src/components/admin/LandingV11Fields.tsx` (secciones y tarjeta), `src/components/admin/ProjectWebEditor.tsx`, `src/lib/project-landing.ts` (`composeStatusLabel`, `lotSizeLabel`, `parseCoordinates`, `isGoogleMapsUrl`, `statusGroups`, `basicServices`) y tests.

## 3. Por qué esta solución

Se reorganizó el formulario existente sin cambiar endpoints, permisos, payload ni el flujo de guardado y subida: solo frontend, sin dependencias nuevas ni cambios de esquema. Agrupar por lugar en la landing hace que quien carga datos vea qué cambia en la web; la tarjeta en vivo y el checklist evitan descubrir los requisitos recién con un 422. La validación del link de Maps replica la de la API solo como aviso, para no tener dos fuentes de verdad.

## 4. Cómo se verificó

10/12/2026, rama `ticket/EVP-223-landing-editor`, Windows con Node 24, API local Docker (`everprop-api`, `127.0.0.1:18080`) con la base local `bellomo_crm`:

- `node --test tests/landing-v11-fields.test.mjs tests/web-projects-redesign.test.mjs tests/project-landing-upload.test.mjs`: 11 aprobadas. Cubren el parseo de coordenadas, los hosts de Maps, los 6 estados sin "Pre-venta", poner y quitar estado, medidas y servicios (incluido "Marcar los básicos" sin duplicados y vaciado a `null`), errores 422 anidados (`services.1`, `lot_size.to_m2`, `coordinates.lat`) vinculados a su control, y la tarjeta de vista previa.
- `npx tsc --noEmit`, ESLint de los archivos tocados, `npm run lint` (0 errores; los warnings son previos) y `npm run build`: aprobados.
- Prueba en el navegador (panel en `localhost:3000`, cuenta local de prueba):
  - Las Colinas 2 (publicado, sin estado): guardar devuelve 422 con el error junto a Estado comercial, Medidas y Servicios.
  - FRACCION ARENALES (oculto, sin imágenes): se cargaron los 8 campos escribiendo en el formulario, se guardó, se recargó y el formulario mostró los mismos valores. La API devolvió exactamente lo cargado.
  - Publicado temporalmente: `GET /api/v1/public/landing/projects` respondió `schema_version: "1.1"` con los 8 campos y `status_label` "En obra · Obras casi finalizadas".
  - Con el proyecto publicado: link que no es de Maps, coordenadas incompletas y sin servicios mostraron el aviso local y luego el 422 de la API junto a cada campo.
  - Vaciado: con el proyecto oculto, se borraron todos los campos y la API devolvió `null` o `[]`; el proyecto salió del snapshot.
  - Modal de vista previa, pestaña Hero (solo Publicación, Identidad y Portada/logo) y formato tablet: revisados.

## 5. Pendientes y riesgos

- **Landing (EVP-225):** la landing de `diseno-aprobado` todavía no lee v1.1, así que la verificación de §8 se hizo sobre el JSON del snapshot. Falta repetirla en la landing cuando EVP-225 esté listo; recién entonces aplica el puerto 3001 para el panel (la configuración local de Sanctum de esta máquina solo admite `localhost:3000`).
- **Mensajes de la API en inglés:** algunas reglas de `ProjectLanding::validate` devuelven el texto por defecto de Laravel ("The commercial status field is required.", "The coordinates.lat field is required when…"). Es backend, fuera del alcance de este ticket.
- **Datos locales:** en la base local, los proyectos con imágenes no se pueden guardar porque sus URLs de R2 no están registradas como assets (error previo, no de este cambio). La prueba de guardado se hizo con un proyecto sin imágenes. A FRACCION ARENALES se le restauró el contenido original salvo la URL `fraccion-arenales-prueba-evp-223`, que la API fija al publicar; quedó oculto.
- No se probó el editor dentro del flujo de alta de proyectos (`ProjectIntakeForm`, paso Presentación), que usa las mismas secciones sin el bloque Publicación.
- Datos reales: hay que cargar `commercial_status` en los proyectos publicados (EVP-224); hasta entonces, guardar cambios en ellos devuelve 422, y el panel lo avisa en el checklist.
- No se tocaron staging ni producción. Sin merge a `develop`/`main` ni despliegue.
