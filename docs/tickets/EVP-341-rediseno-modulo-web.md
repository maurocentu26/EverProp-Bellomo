# EVP-341 — Etapa extra: análisis y rediseño de la UI del Módulo web

Rama `ticket/EVP-341-rediseno-modulo-web` (desde `origin/develop` `1a8c2d45`) · sin commits: cambios sin commitear, por pedido · fecha 2026-12-22 · Claude (agente C del trabajo en paralelo de EVP-337) para Mauro Centurión

Diseño de referencia: EVP-337, secciones 0, 1 (contrato de borrador, publicación y versiones), 4 (gramática de rutas de campos) y 5 (este ticket).

## 1. Qué pedía el ticket

El cliente dijo que el Módulo web muestra tarjetas y que el botón "Editar" abre un formulario largo, sin jerarquía y poco claro para quien administra la web. El ticket pedía:

- **Lista densa** con miniatura, nombre, categoría, estado comercial y estado web (Publicado / Cambios sin publicar / Oculto / Sin configurar), búsqueda, filtros por categoría y estado, y acciones Editar y Vista previa.
- **Editor por proyecto** en página propia, con:
  - navegación lateral por secciones (Identidad · Estado comercial · Ubicación · Medios · Características y servicios · Documentos y videos · Publicación) y errores contados en cada una;
  - barra fija con estado del borrador, Guardar borrador, Vista previa, Publicar (solo con `can_publish`), Descartar e Historial;
  - dos columnas en escritorio, con el formulario a la izquierda y la ranura `previewSlot` a la derecha para `LandingPreviewPane` (EVP-340);
  - `data-field="<ruta>"` en cada control y una función `focusField(path)`.
- **Cliente API** `saveDraft`, `discardDraft`, `publish`, `listVersions` y `restoreVersion`, que usa el `PUT` actual si la API responde 404/405.
- Mismos campos y validaciones del servidor, sin agregar ninguno.

**Fuera de alcance:** el backend de borradores (EVP-338), la vista previa real con iframe y token (EVP-340) y el modo borrador de la landing (EVP-339).

### Análisis de la UI anterior (`/admin/web` → `ProjectWebEditor.tsx`, 1.097 líneas)

1. **Catálogo de tarjetas grandes** en tres columnas (portada 16:10, bajada, descripción, ubicación). Entran pocos proyectos por pantalla. El texto repite lo que ya está en la web, y el único estado que se muestra es Visible/Oculto: no hay forma de ver si un proyecto tiene cambios pendientes o si nunca se configuró.
2. **Interruptor de visibilidad en cada tarjeta.** Publica u oculta en un clic, sin confirmar y sin revisar los requisitos antes. Hace un GET y un PUT con el contenido completo, así que puede pisar cambios hechos en otra sesión. Los errores salen por `alert()`, y el control (un `input` `sr-only` sin texto) no tiene nombre accesible.
3. **Etiquetas encima de las fotos** ("EDIFICIO HUASI", "Destacado Hero"). Van contra la línea de marca de no poner chips sobre las fotos. Además, el color del estado comercial se elegía buscando el texto heredado "Pre-venta".
4. **"Editar" abre un formulario único y largo.** Tiene nueve bloques apilados (Publicación, Identidad, Estado, Datos del loteo, Dato clave, Ubicación y tres plegables), sin un índice. Mezcla secciones abiertas y plegadas y pone Publicación antes que los datos. Además:
   - las pestañas "Proyectos / Hero" cambian qué campos se ven, y un mismo campo "Orden" vale para el catálogo o para el destacado según la pestaña;
   - el selector "Cambiar de proyecto" repite la función de la lista.
5. **No hay borrador.** "Guardar cambios" escribe directo en la web publicada. Si el proyecto está visible y le falta un requisito, no se puede guardar nada ("hasta completarlo no se pueden guardar cambios").
6. **Errores del 422 poco claros.** Se listan con la clave técnica (`gallery.0.url: …`) y enlazan a ids que no siempre existen. No dicen en qué bloque está el error.
7. **"Vista previa" es un simulador hecho a mano.** Repite el layout de la landing y ya se separó de ella: tiene un CTA de WhatsApp simulado con `alert`, la leyenda "Sincronizado con API" sin respaldo y el dominio de producción escrito en el código. Mantener dos layouts es justo lo que EVP-337 §0 busca evitar.
8. **Un componente hace demasiado.** Mezcla el catálogo, el editor, los pasos del alta guiada (`section="material" | "presentation" | "review"`) y el modal, lo que lo hace difícil de mantener.
9. **Los videos del contrato no se ven en el editor.** Se conservaban sin que el administrador los viera.

## 2. Qué se implementó

### Rutas
- `everprop-public/src/app/admin/web/page.tsx`: muestra la lista nueva.
- `everprop-public/src/app/admin/web/[projectId]/page.tsx`: página del editor. Toma `params` y `searchParams` como promesas, según Next 16. `?vista=previa` abre el editor con la vista previa enfocada.

### Lista: `everprop-public/src/components/admin/web/WebProjectList.tsx`
- Tabla densa, una fila por proyecto, con:
  - una miniatura de 56×40 sin etiquetas encima;
  - el nombre (enlaza al editor) y la URL `/proyectos/<slug>`;
  - la categoría (Loteo / Huasi / Comercial);
  - el estado comercial, compuesto con `composeStatusLabel`;
  - el estado web, en una pastilla de color sobrio;
  - las acciones "Vista previa" y "Editar" ("Ver" si la cuenta no puede editar).
- Búsqueda por nombre, URL, eslogan o ciudad. Filtros por categoría y por estado web, con el conteo de cada estado. Muestra "N de M".
- Estados de carga, error con Reintentar, lista vacía y "sin coincidencias". Si la API falla, nunca dice "no hay proyectos".
- `filterProjects()` se exporta para los tests.
- Se quitó el interruptor de visibilidad: publicar u ocultar pasa por el editor, con borrador y permiso.

### Editor: `everprop-public/src/components/admin/web/WebProjectEditor.tsx`
- **Encabezado:** volver al "Módulo web" (pide confirmación si hay cambios sin guardar) y el nombre del proyecto.
- **Barra fija** (`sticky top-0`). A la izquierda, el estado: "Cambios sin guardar", "Borrador guardado el … · sin publicar" o "Publicado / Oculto / Sin configurar · versión N". A la derecha, los botones:
  - **Historial:** abre un panel lateral (`Sheet`) con las versiones y Restaurar. Restaurar copia la versión al borrador y no publica.
  - **Descartar:** con confirmación. Si hay borrador en el servidor lo descarta; si no, deshace los cambios locales.
  - **Vista previa:** muestra u oculta la columna derecha.
  - **Guardar borrador.**
  - **Publicar:** solo aparece con `can_publish`. Se desactiva si el proyecto quedaría visible y le falta un requisito; si hay cambios sin guardar, primero guarda el borrador.
- **Navegación lateral** con las siete secciones. Se ve una sección por vez (las demás quedan `hidden`, pero en el DOM). Cada sección muestra el conteo de errores del 422 (insignia roja) o un punto ámbar si le falta algo para publicar. En móvil la navegación pasa a pastillas horizontales.
- **Dos columnas** en escritorio (`lg`): a la izquierda la navegación y el formulario, a la derecha `previewSlot`, fija al hacer scroll. Sin `previewSlot` se muestra la tarjeta que ya existía (`LandingCardPreview`).
- **Si la API rechaza un guardado** (422), el editor abre la primera sección con error y lleva el foco al aviso.
- **Requisitos para publicar:** los mismos que ya calculaba el panel. Cada uno enlaza a su campo con `focusField`.
- **Carga de imágenes y PDF a R2:** mismo flujo que antes (`uploadLandingAsset` y confirmación con reintento), ahora dentro de Medios.
- **`beforeunload`** avisa si hay cambios sin guardar o una carga en curso.
- **API anterior:** si `GET /landing` no devuelve `meta`, el editor muestra "Guardar cambios" con el aviso "guardar aplica los cambios directo en la web", y oculta Publicar.

### Secciones: `everprop-public/src/components/admin/web/WebEditorSections.tsx`
- `IdentitySection` (nombre, categoría, eslogan, bajada, descripción), `StatusSection`, `LocationSection` (incluye el link de Maps y las coordenadas), `MediaSection` (portada, logo, galería con subir y quitar), `FeaturesSection` (medidas y servicios de loteo, dato clave, características), `DocumentsSection` (PDF y videos existentes, con título, subir y quitar) y `PublicationSection` (mostrar en la web, destacar, URL, orden en el catálogo y en el destacado, requisitos).
- Reutiliza `StatusFields`, `LotFields`, `MapFields`, `SloganField`, `KeyFactField` y `errorsFor` de `LandingV11Fields.tsx`. Mismos límites que `ProjectLanding::validate` (160/400/20000/300/120, 100 imágenes, 30 PDF, 10 videos).
- Cada control o ítem lleva `data-field` con la gramática de EVP-337 §4. Los controles dentro de un ítem (`gallery[0]`, `documents[1]`, `videos[0]`) no repiten la ruta.

### Lógica sin React: `everprop-public/src/lib/landing-editor.ts`
- `editorSections`, `fieldPathPattern` (la regex de §4) y `fieldPath(errorKey)`, que traduce claves de Laravel a rutas: `gallery.3.url` → `gallery[3]`, `lot_size.to_m2` → `lot_size`.
- `fieldSection(path)`, `errorCountBySection(errors)`, `webStatus(project)` y `webStatusLabels`.
- `focusField(path, root = document)` (`landing-editor.ts:79`):
  1. valida la ruta con la regex;
  2. busca `[data-field]`, primero la ruta exacta, después sin índice (`features[2]` → `features`) y después la raíz (`location.city` → `location`);
  3. si la sección está cerrada, emite `everprop:open-section`, que el editor escucha;
  4. enfoca el primer control, hace scroll y lo resalta 1,6 s con `data-highlight`.

  Devuelve `false` si la ruta es inválida o no hay control.

### Cliente API: `everprop-public/src/lib/project-landing.ts` (líneas 116-178)
- `loadLandingEditor` y `editableProject` (el borrador si existe, si no lo publicado).
- `saveDraft` (`PUT /landing/draft`), `discardDraft` (`DELETE /landing/draft`), `publish` (`POST /landing/publish`, sin cuerpo), `listVersions` (`GET /landing/versions`) y `restoreVersion` (`POST /landing/versions/{n}/restore`).
- **Respaldo:** solo ante 404/405. `saveDraft` y `publish` usan el `PUT /landing` actual y devuelven `legacy: true`; `discardDraft` y `listVersions` devuelven `legacy: true` sin llamar a otra ruta. Un 403/422/500 nunca se reintenta con el PUT.
- Tipos nuevos: `LandingMeta`, `LandingVersion`, `LandingEditorData`, `LandingVideo`, `videos?` en `LandingProject` y `has_draft?` en `ProjectOption` (lectura de estado; no es un campo de contenido).

### Cambios en código existente
- `LandingV11Fields.tsx`: solo agrega `data-field` a `TextInput`, estado, detalle, medidas, servicios y coordenadas.
- `ProjectWebEditor.tsx`: queda solo para el alta guiada (`ProjectIntakeForm`, pasos 3 a 5). Se quitaron el catálogo de tarjetas, el interruptor, el modal simulador, el encabezado, las pestañas y el selector de proyecto (−590 líneas, +6). `fixedProjectId` pasa a ser obligatorio.

Sin cambios de esquema, configuración ni variables.

### API para integrar EVP-340 (agente D)
```tsx
// WebProjectEditor.tsx
export type PreviewSlotContext = {
  projectId: string;
  refreshKey: number;        // sube después de guardar borrador, publicar, descartar o restaurar
  selectedPath?: string;     // ruta del campo enfocado en el formulario (para "highlight")
  focusField: (path: string) => boolean;
};
previewSlot?: ReactNode | ((context: PreviewSlotContext) => ReactNode);

// uso
<WebProjectEditor projectId={id} previewSlot={(ctx) => (
  <LandingPreviewPane projectId={ctx.projectId} refreshKey={ctx.refreshKey}
    selectedPath={ctx.selectedPath} onSelect={ctx.focusField} />
)} />
```
`focusField` también se exporta desde `@/lib/landing-editor`. Como la página `[projectId]/page.tsx` es un Server Component, la forma de función de `previewSlot` hay que pasarla desde un componente cliente. Lo más simple es montar el pane como valor por defecto dentro de `WebProjectEditor`, en lugar de `LandingCardPreview`.

## 3. Por qué esta solución

- **Qué se reutilizó:**
  - los campos v1.1 de `LandingV11Fields`;
  - `landingPayload`, `composeStatusLabel` y `uploadLandingAsset`;
  - `Button`, `Sheet`, el estilo de inputs (`inputClass`) y Tailwind ya instalado;
  - el patrón `params: Promise` de `properties/[id]/page.tsx`.

  No hay dependencias nuevas.
- **Página propia por proyecto** (`/admin/web/<id>`) en lugar de un modo dentro de la lista: tiene URL que se puede compartir, se recarga sin perder el lugar, y la lista no carga el editor.
- **Una sección visible por vez** en lugar de un formulario largo con anclas: es lo que el cliente pidió (jerarquía). Las demás quedan en el DOM con `hidden`, así `focusField` encuentra cualquier campo sin montar nada.
- **El evento DOM `everprop:open-section`** conecta `focusField` con el editor sin estado global ni contexto de React. El puente de EVP-340 lo puede llamar con solo la ruta.
- **Respaldo solo ante 404/405:** un 403 o 422 del endpoint nuevo es una respuesta válida, y reintentarlo con el PUT publicaría lo que el servidor rechazó.
- **Sin el interruptor de la lista:** publicar en un clic, sin borrador ni revisión, era el riesgo principal. Ahora todo cambio pasa por el borrador y Publicar.
- **Simplificaciones deliberadas:**
  - las pestañas "hero" que quedaron en `ProjectWebEditor` no se pueden alcanzar (`const [tab] = useState("projects")`), y sus ramas no se limpiaron para no tocar el alta guiada más de lo necesario;
  - `TextField`, `AssetSelect` e `ImageField` de las secciones duplican los ayudantes internos de `ProjectWebEditor`. Unificarlos implica que el alta guiada use las secciones nuevas (ver pendientes).

## 4. Cómo se verificó

Entorno: Windows, Node del sistema, `node_modules` por junction a `EverProp\repo\everprop-public\node_modules` (el `package-lock.json` es idéntico, verificado por hash).

| Comprobación | Resultado |
|---|---|
| `node --test tests/web-module-redesign.test.mjs` (nuevo) | **9/9 pasan**: `saveDraft` sin publicar; respaldo 404/405 en `saveDraft`/`publish`/`listVersions`/`discardDraft`; 403/422/500 sin reintento; contrato de `publish`/versiones/restaurar; `editableProject`; `webStatus` (5 casos); claves de error → ruta → sección; `focusField` (abre la sección, enfoca, cae de ítem a lista, rechaza rutas fuera de la gramática); todo `data-field` cumple la regex y están las 25 rutas esperadas. |
| Tests del panel afectados (`web-projects-redesign`, `qa-ux-ui-regression`, `landing-v11-fields`, `project-landing-upload`, `project-intake`) | Pasan. Dos se actualizaron porque probaban el catálogo de tarjetas que se quitó: EVP-90 ahora renderiza `WebProjectList`, y EVP-104 verifica el nombre accesible de la búsqueda y que un error no muestre "no hay proyectos". |
| Suite completa (`node --test tests/*.test.mjs`) | 331 tests: **326 pasan, 5 fallan**. Los 5 (`assistant-trace`, `collections-redesign`, `conversation-workspace` ×2, `knowledge-redesign`) también fallan en una copia limpia de `HEAD` (`git archive`), sin estos cambios: vienen de antes y no tocan el Módulo web. |
| `npx tsc --noEmit` | Sin errores (código 0). |
| `npx eslint` (todo el paquete) | 0 errores, 133 advertencias en archivos que no se tocaron. En los archivos tocados: 0 advertencias. |
| `next build` | Con Turbopack falla por el entorno: "Symlink node_modules … points out of the filesystem root", por la junction. **`next build --webpack`: compila bien en 29,9 s** y genera `○ /admin/web` (estática) y `ƒ /admin/web/[projectId]` (dinámica). |

**No se verificó:** la UI en el navegador, porque el panel necesita sesión y la API de EverProp, y no se levantó el stack. Tampoco los endpoints de EVP-338 de verdad, que todavía no existían: el cliente se probó contra un `apiFetch` simulado con la forma de §1. No corresponde `tenant-isolation-reviewer`, porque no cambian consultas, políticas ni datos del servidor. La autorización sigue en la API.

## 5. Pendientes y riesgos

- **EVP-338 (backend):** `GET /admin/web/projects` (`ProjectLandingController::index`) tiene que devolver `has_draft` para que la lista muestre "Cambios sin publicar". Hasta entonces la lista solo muestra Publicado, Oculto o Sin configurar. El editor sí lo muestra, porque usa `meta` del GET de cada proyecto.
- **Respuesta de `POST /publish`:** el contrato no la fija. El editor no depende de ella y recarga con `GET /landing` después de publicar.
- **Con la API anterior** (sin `meta`), "Guardar cambios" publica directo, como antes, y se avisa en pantalla. Historial y Restaurar no están disponibles.
- **Integración con EVP-340:** montar `LandingPreviewPane` en `previewSlot` (ver §2) y quitar la tarjeta por defecto si se decide.
- **Videos:** se pueden ver, renombrar, ordenar y quitar, pero no agregar. Agregar requiere cargar MP4 de hasta 100 MB y un póster, y `uploadLandingAsset` acepta solo imágenes y PDF. Queda para un ticket nuevo.
- **Alta guiada:** sigue con su formulario propio (`ProjectWebEditor` con `section`). Se propone un ticket para que use `WebEditorSections`, borrar las ramas "hero" que no se alcanzan y unificar los ayudantes duplicados.
- **Aviso al salir:** las navegaciones internas por el menú del panel no preguntan si hay cambios sin guardar; solo "Volver al Módulo web" y `beforeunload` (recargar o cerrar). Revisar si el menú lateral marca activo "Web" en `/admin/web/<id>`.
- **Revisar con atención:** que quitar el interruptor de visibilidad de la lista sea aceptable para Producto. Ahora ocultar un proyecto requiere entrar, destildar "Mostrar en la web" y publicar.
