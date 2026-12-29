# EVP-362 — Ficha del lead: mostrar cuándo y por dónde ingresó

Rama `ticket/EVP-362-ingreso-del-lead` · commit `3547e8f0` · fecha 2026-12-29 · autor: Claude Code con Mauro Centurión

## 1. Qué pedía el ticket

Que al abrir la ficha de un lead se vea enseguida cuándo y por dónde ingresó. Antes, el origen era la última fila de «Gestión» y la fecha de alta estaba en la pestaña «Datos del cliente», sin hora.

El mismo día Mauro amplió el alcance: el modal de datos esenciales del lead ocupaba todo el ancho en escritorio y había que reordenar cómo muestra la información.

Criterios de aceptación:

1. La cabecera muestra fecha, hora (Argentina) y origen, en escritorio y celular.
2. La columna lateral tiene un bloque «Ingreso» con esos datos, sin duplicarlos en otra sección de la ficha.
3. Si falta la fecha, se muestra solo el origen.
4. En escritorio, el modal es un panel lateral de ancho acotado; en celular sigue siendo una hoja inferior y en tablet no ocupa todo el ancho.
5. El modal y la columna lateral muestran cada etiqueta junto a su valor, con los datos cortos antes de las listas.

Fuera de alcance: corregir cómo se guarda el origen (EVP-314) y cambios de API o de base de datos.

## 2. Qué se implementó

En [LeadDetailView.tsx](../../everprop-public/src/components/admin/LeadDetailView.tsx):

- **Cabecera (línea 961):** debajo del nombre y la etapa, «Ingresó el 28/12/2026 a las 23:35 · Instagram». Sin fecha, «Origen: Carga manual».
- **Modal (línea 1079):** desde 1024 px se abre como panel a la derecha, de 28rem (448 px con texto normal). Por debajo es una hoja inferior con un máximo de 36rem, centrada en tablet y a todo el ancho en celular.
- **Contenido (línea 726), compartido por el modal y la columna lateral:** orden Contacto, Ingreso, Gestión, Activos de interés, Notas y datos faltantes. Cada etiqueta va sobre su valor, en hasta dos columnas. En los activos de interés, unidad y etapa van en la misma línea.
- **Contacto:** toda la fila de teléfono o correo es el enlace, con el ícono alineado.
- **Sin duplicados:** se quitó «Origen» de «Gestión» y «Fecha de alta» de la pestaña «Datos del cliente». El formulario de edición completo (`NewLeadForm`) sigue mostrando «Fecha de alta».

En [admin-design.css](../../everprop-public/src/app/admin-design.css), línea 802: estilos `lead-contact-row` y `lead-facts`, y separadores rectos en la columna lateral.

En [qa-ux-ui-regression.test.mjs](../../everprop-public/tests/qa-ux-ui-regression.test.mjs): el test de EVP-319 ahora también exige el panel lateral en escritorio y el ancho máximo de la hoja.

La fecha es `created_at` y el origen `source_channel`, que la API ya devolvía. Sin cambios de esquema, configuración ni variables.

## 3. Por qué esta solución

- El modal aparece en escritorio cuando la columna lateral no entra (ficha de menos de 60rem de ancho). Era una hoja pensada para celular, y a 1180 px medía 1180 px.
- Un panel lateral deja visible parte de la ficha y usa el alto de la pantalla. Reutiliza `Sheet` y `useIsMobile`, que ya existían.
- Modal y columna siguen compartiendo el mismo contenido, así que no pueden quedar distintos.
- Se descartó una pestaña propia para el ingreso: agrega un clic para ver dos datos.

## 4. Cómo se verificó

En `everprop-public`, con las dependencias instaladas por `npm ci`:

- `node --test tests/*.test.mjs`: 361 de 361.
- `npx next build`: correcto, incluye la verificación de TypeScript.
- `npx eslint` sobre los archivos TypeScript y de test tocados: sin errores.

En el navegador, en modo mock y con leads ficticios:

| Caso | Resultado |
|---|---|
| 1440 px | Columna lateral visible, sin modal |
| 1180 px | Panel lateral de 448 px (antes, 1180) |
| 1180 px, oscuro y texto grande | Panel de 515 px, sin desborde horizontal |
| 820 px | Hoja centrada de 576 px |
| 375 px | Hoja a todo el ancho |

- Escape cierra el panel y el foco vuelve al botón que lo abrió. «Cambiar asesor» cierra el panel y abre su diálogo.
- Un ingreso `2026-12-29T02:35Z` se muestra como 28/12/2026 23:35.
- Un lead sin fecha, teléfono, correo ni intereses se muestra completo, con solo el origen en «Ingreso».

No verificado: la ficha contra la API real y el entorno de staging. No se levantó Docker. La revisión `tenant-isolation-reviewer` no se ejecutó, porque no cambian consultas ni permisos.

## 5. Pendientes y riesgos

- **EVP-314 (por hacer):** según ese ticket, editar un lead que entró por chat le cambia el origen a «Web». Ahora el dato es más visible, así que el error también.
- **Editor rápido de la ficha:** permite elegir otro origen y avisa que guardó, pero `handleSaveProfile` no lo envía a la API; al recargar vuelve el anterior. Es previo a este ticket y conviene sumarlo a EVP-314.
- **EVP-336 (PR #326):** modifica el mismo archivo. Una integración simulada con esa rama no dio conflictos.
