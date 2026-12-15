# EVP-235 — Motivo obligatorio al descartar un lead

Rama `hotfix/evp-235-motivo-descarte` (desde `main` 6d502a6, por pedido de Ramiro) · un commit en la rama (ver `git log`). Se hizo primero sobre `develop` 3823f1c y se portó a `main` · fecha 2026-12-14 · Claude (Opus 5.5) con Ramiro Ruggeri

## 1. Qué pedía el ticket

Cuando un lead pasa a "Descartado", el asesor tiene que elegir por qué. Así producto puede ver las causas de pérdida en vez de un descarte sin datos.

Criterios:

- Motivo obligatorio al descartar, elegido de una lista: no llega a la cuota, no llega al anticipo, no le gustó la ubicación o el lugar, compró en la competencia u otro. "Otro" pide escribir el motivo.
- El motivo queda en la ficha del lead y en su historial.
- Vale en cualquier lugar donde se descarte.
- Si el lead se reabre, el historial conserva el descarte anterior.

Fuera de alcance: un reporte o estadística de motivos, y cambiar la lista sin código (queda fija en el código, ver pendientes).

## 2. Qué se implementó

**API, sin cambio de esquema.**

- [`LeadDiscardReason.php`](../../everprop-api/app/Domain/CRM/Support/LeadDiscardReason.php) es la pieza nueva:
  - define los cinco códigos (`NO_INSTALLMENT`, `NO_DOWN_PAYMENT`, `LOCATION`, `COMPETITOR`, `OTHER`) con su texto;
  - `rules()` agrega la validación: `lost_reason` en la lista, `lost_reason_detail` de hasta 400 caracteres;
  - `resolve()` devuelve el texto legible (la etiqueta, o `Otro: <detalle>`) o lanza 422 si falta el motivo o si "Otro" llega sin texto;
  - `record()` escribe la nota en `lead_follow_ups`: tipo `note`, resumen "Lead descartado", resultado "Motivo: …", a nombre del usuario que descarta.
- [`AdminLeadController.php`](../../everprop-api/app/Domain/CRM/Http/Controllers/AdminLeadController.php):
  - **alta** (`store`, líneas 255–356): si la etapa pedida es de categoría `LOST`, exige el motivo antes de resolver el contacto. Dentro de la transacción la etapa se vuelve a leer: si ahora es `LOST` y no hay motivo, también da 422. El texto se guarda en `leads.lost_reason` y la nota se escribe en la misma transacción.
  - **edición** (`update`, líneas 603–744): exige el motivo solo al **entrar** a la categoría `LOST`. Pasar de una etapa perdida a otra es el mismo descarte y no lo pide. Reabrir limpia `lost_reason`, pero la nota queda en el historial. Editar un lead ya descartado sin cambiarle la etapa no pide nada. La validación corre después de la política de acceso, así que un asesor ajeno recibe 403 y otro tenant 404, nunca un 422.
  - el listado y la ficha devuelven `lost_reason`.
- El texto entra en la columna existente `leads.lost_reason` (VARCHAR 500): 400 de detalle más "Otro: ". No hay forward SQL.

**Panel.**

- [`lead-discard-reason.ts`](../../everprop-public/src/lib/lead-discard-reason.ts): la misma lista y los mismos mensajes que la API, más la validación del lado del panel.
- [`DiscardReasonFields.tsx`](../../everprop-public/src/components/admin/DiscardReasonFields.tsx): los radios de los cinco motivos y el texto para "Otro". Las filas miden 44 px de alto y el error se anuncia con `role="alert"`.
- [`DiscardReasonDialog.tsx`](../../everprop-public/src/components/admin/DiscardReasonDialog.tsx): un hook que abre el diálogo "Descartar lead" y devuelve el motivo, o `null` si se cancela.
- Dónde se pide el motivo:

  | Lugar | Cómo |
  |---|---|
  | Tabla de leads (`/admin/leads`) | El selector de etapa abre el diálogo. Al cancelar, el lead queda como estaba. |
  | Mi día (`AdvisorCockpit`) | Igual que la tabla. |
  | Ficha del lead | El modal de etapa (`LeadStageUpdateModal`) ganó la opción "Descartado", que antes no ofrecía, con los motivos debajo. La cabecera muestra "Motivo del descarte" y el historial se actualiza sin recargar. |
  | Alta y edición (`NewLeadForm`) | Con la etapa Descartado aparecen los motivos en el formulario, se validan antes de la revisión y la revisión los muestra. |
  | Kanban (`LeadKanban`) | Conectado igual, pero hoy no se ve en ninguna ruta (ver pendientes). |

- `everprop-api.ts` manda `lost_reason` y `lost_reason_detail` y lee `lost_reason`. Solo importa tipos, como exige el harness de tests.

**Tests.**

- Backend, [`LeadDiscardReasonTest.php`](../../everprop-api/tests/Feature/CRM/LeadDiscardReasonTest.php), 11 casos:
  - sin motivo → 422, también con una segunda etapa perdida del tenant (`NO_INTEREST`);
  - con motivo, queda guardado, visible en la ficha y anotado en el historial;
  - "Otro" exige texto;
  - el alta exige motivo;
  - un asesor no descarta un lead ajeno (403, sin nota ni motivo);
  - otro tenant recibe 404, con o sin motivo;
  - un usuario READ_ONLY recibe 403;
  - el mismo código de etapa en dos tenants con categorías distintas: cada uno usa la suya;
  - reabrir limpia el motivo y conserva el historial;
  - editar sin mover la etapa no pide motivo;
  - el listado devuelve el motivo.
- `CommercialStatisticsTest` y `PortfolioTest` descartaban sin motivo: ahora mandan `lost_reason`.
- Panel:
  - [`lead-discard-reason.test.mjs`](../../everprop-public/tests/lead-discard-reason.test.mjs), 6 casos: la lista coincide con la de PHP, los mensajes, el cliente de la API, el modal de etapa y la conexión en cada lugar;
  - `leads-redesign.test.mjs` suma el alta con Descartado;
  - `mi-day-conformity.test.mjs` simula el diálogo.

## 3. Por qué esta solución

- **Sin esquema nuevo.** `leads.lost_reason` ya existía y nadie la escribía. La nota usa `lead_follow_ups`, que la ficha ya muestra como "Historial de contacto". Así el criterio del historial sale gratis y sobrevive a la reapertura.
- **Por categoría y no por código de etapa.** Un tenant puede tener más de una etapa perdida (los tests usan `LOST` y `NO_INTEREST`). Atar la regla a `category = LOST` la cubre a todas.
- **El servidor manda.** El panel valida para dar un error claro, pero el 422 de la API es lo que garantiza el criterio en cualquier cliente, incluido `NewLeadDrawer` (código muerto) o una llamada directa.
- **Texto legible guardado, no el código.** La ficha y el historial lo muestran tal cual, sin una tabla de traducción en el panel. Si producto quiere estadísticas por motivo, el texto empieza siempre con la etiqueta de la lista.
- **Alternativa descartada:** una tabla nueva de motivos editable por tenant. Pide forward SQL, ABM y permisos, y el ticket pide una lista fija.

## 4. Cómo se verificó

### Sobre `main` (la rama de este PR)

Entorno: Mac local, stack Docker aislado `everprop-api-evp235main` (PHP 8.4, MySQL 8.4) montado en el worktree de `main`, puerto 18093, base local con el esquema de `main` (baseline y forwards verificados) y sin datos reales.

- **Port:** el backend entró sin conflictos. En el panel hubo 4 archivos con conflicto (`everprop-api.ts`, `NewLeadForm.tsx`, `leads-redesign.test.mjs` y `mi-day-conformity.test.mjs`): en todos, `main` tenía el perfil extendido de EVP-180 en el mismo lugar donde va el motivo. Se conservaron los dos. En el alta, primero se valida el perfil y después el motivo.
- Pint `--test` OK (215 archivos), PHPStan sin errores y `php artisan test` con 233 pasados (1742 aserciones), incluidos los 11 de `LeadDiscardReasonTest`.
- `tsc --noEmit` sin errores; `node --test tests/`: 147 de 147 pasan, incluidos los 7 de EVP-235; `npm run lint`: 0 errores (138 warnings en todo el panel); `npm run build`: OK.
- `node evals/validate.mjs` no aplica: `main` no tiene `evals/`.
- En `main` no hay otros lugares que descarten: `NewLeadDrawer` no se usa, la cola del rotador solo cambia el asesor y las simulaciones crean leads en `NEW` o `CONTACTED`.
- **Navegador** (panel local contra este stack, usuario de prueba inventado):
  - alta con Descartado: sin motivo muestra "Elegí el motivo del descarte."; con motivo, la revisión lo muestra y la base queda con `LOST`, el motivo y la nota;
  - ficha: la cabecera y el historial muestran el motivo;
  - tabla: reabrir no pide motivo; volver a descartar abre el diálogo, y con motivo se guarda y suma la segunda nota;
  - Mi día: cancelar deja el lead en Nuevo; "Otro" con texto guarda "Otro: Busca alquilar, no comprar" y la nota.

### Primera versión, sobre `develop`

Entorno: Mac local, stack Docker aislado `everprop-api-evp235` (PHP 8.4, MySQL 8.4) montado en este worktree, puerto 18092, base local sin datos reales.

- Los 9 tests de backend originales corrieron primero contra `develop`: fallaron 8. El de otro tenant ya pasaba. Los 2 que sumó la revisión fallan si se saca el filtro de tenant de la lectura de etapa, en el alta o en la edición (prueba de mutación hecha y revertida).
- Los tests del panel, corridos con los componentes de `develop`, fallaron en 4 casos: sí distinguen el cambio.
- Gate completo (`scripts/mac/check.sh` con el stack aislado):
  - Pint `--test` OK;
  - PHPStan sin errores (la primera corrida marcó 2 en el test nuevo, por el tipo de `json('data')`: se corrigió);
  - `php artisan test`: 1400 pasados y 2 omitidos (9463 aserciones). Después de los cambios de la revisión: 1402 pasados y 2 omitidos (9483 aserciones), Pint y PHPStan OK;
  - `node evals/validate.mjs`: 304 casos válidos;
  - `npm run lint`: 0 errores (132 warnings en todo el panel);
  - `npm run build`: OK.
- `tsc --noEmit` sin errores. ESLint en los archivos tocados: 0 errores y los mismos 26 warnings que `develop`.
- `node --test tests/`: 284 de 290 pasan. Los 6 que fallan **ya fallan en `develop`**: insignia EVP-232, tarjetas EVP-72, publicar/archivar EVP-77, traza del asistente y dos de rutas de Conversaciones.
- **Navegador** (panel local contra el stack aislado, usuario de prueba inventado):
  - alta con Descartado: sin motivo no deja avanzar; "Otro" vacío lo frena el campo; con texto, la revisión muestra "Otro: Se mudó a Salta" y en la base quedan la etapa `LOST`, el motivo y la nota;
  - tabla: abre el diálogo; cancelar deja el lead como estaba; "Descartar" sin motivo muestra el error; con motivo, se guarda y suma una nota. Reabrir no pide motivo;
  - ficha: el modal ofrece Descartado con los motivos, y la cabecera y el historial se actualizan sin recargar;
  - Mi día: el diálogo, cancelar y descartar funcionan;
  - celular (375 px): el diálogo entra completo y los controles miden 44 px.
  - Dos problemas que aparecieron en la prueba y se corrigieron: los motivos salían en fila por un estilo global de `label` (ahora la lista es una grilla), y el historial de la ficha no se actualizaba sin recargar.
- **`tenant-isolation-reviewer`**: sin fugas ni bloqueantes, "aprobar con cambios". Confirmó que cada lectura y escritura nueva filtra por el tenant del servidor, que el 404 y el 403 salen antes del 422, y que tenant, lead y autor de la nota no vienen del payload. Se aplicó:
  - el test de mismo código de etapa con distinta categoría en dos tenants (el único should-fix);
  - el 404 sin motivo desde otro tenant y el 403 de READ_ONLY;
  - la segunda lectura de la etapa en el alta ya no puede dejar un descarte sin motivo.
  - Quedaron anotados en pendientes dos hallazgos preexistentes que no son de este ticket.

## 5. Pendientes y riesgos

- **Choque con EVP-262 (#237, también contra `main`).** Los dos PR tocan `AdminLeadController.php`, `NewLeadForm.tsx`, `LeadDetailView.tsx` y `leads-redesign.test.mjs`. Además, `LeadExtendedProfileTest` de #237 crea leads en `LOST` sin motivo (alrededor de las líneas 381 y 384), y con EVP-235 eso da 422. El que entre segundo tiene que actualizarse contra `main` y mandar `lost_reason` en esos llamados. Lo mismo pasa con el port de EVP-262 a `develop` (#238).
- **`develop` todavía no tiene EVP-235.** Cuando esto entre a `main`, se mergea `main` en `develop`, como pide el repo. La versión original sobre `develop` quedó en la rama local `ticket/EVP-235-motivo-descarte` (commit `61bd1fa`), sin subir.
- **La lista de motivos la tiene que confirmar Pedro** (lo pide el ticket). Cambiarla es tocar dos archivos: `LeadDiscardReason.php` y `lead-discard-reason.ts`. Un test verifica que coincidan.
- **La nota de descarte suma para entrar a la cartera.** `LeadPortfolio::followUps()` cuenta todas las filas de `lead_follow_ups` dentro de la ventana, también las notas, igual que hoy con una nota manual. Si un lead se reabre dentro de esa ventana, la nota del descarte cuenta para el mínimo de seguimientos que pide `eligibility()`. Si producto quiere que no cuente, el filtro va en esa función (por ejemplo, excluir las notas "Lead descartado"); no se hizo porque cambia una regla de cartera que el ticket no toca.
- **El kanban no se ve en ninguna ruta.** En `/admin` solo el rol ENGINEER pasa al tablero clásico, y el kanban está dentro de un bloque `!isEngineer`. Es así desde antes de este ticket. Quedó conectado y probado por tests, no en el navegador.
- `LeadProfileEditor` (editar datos en la ficha) no ofrece "Descartado" en su selector. Es así desde antes; descartar se hace con el modal de etapa.
- **Etapas perdidas con otro código (preexistente, lo marcó la revisión).** `is_open` y `lost_at` dependen del código literal `LOST`, y este ticket decide por categoría. En un tenant con otra etapa de categoría `LOST` (por ejemplo `NO_INTEREST`), descartar ahí pide y guarda el motivo, pero el lead sigue `is_open = 1` y sin `lost_at`. En el esquema local (base más forwards), Bellomo tiene una sola etapa perdida, `LOST`, así que ahí no pasa; no se verificó en staging ni en producción. Conviene un ticket aparte para alinear `is_open` y `lost_at` con la categoría.
- **FK simples en `lead_follow_ups` (preexistente).** Las claves foráneas a `leads` y `users` no incluyen `tenant_id`. El insert nuevo es seguro porque todo sale del servidor, pero la base no impediría una nota cruzada. Sería un forward SQL en otro ticket.
- El borrador guardado del formulario de alta no recuerda el motivo: si se recupera un borrador con Descartado, hay que volver a elegirlo.
- **Producción:** este cambio no tiene forward SQL ni variables nuevas, pero antes de cualquier pase a producción falta verificar sus accesos: `schema_versions`, dominios, CORS/R2, `tenant_domains`, Sanctum y cookies, proveedores, base y storage. Una prueba local no valida producción.
