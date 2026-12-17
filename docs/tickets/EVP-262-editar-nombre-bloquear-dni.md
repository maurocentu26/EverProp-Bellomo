# EVP-262 — Leads: permitir editar el nombre del lead y bloquear la edición del DNI una vez cargado

Rama `hotfix/evp-262-editar-nombre-bloquear-dni` (desde `main` en `6d502a6`) · commits `5e23d78` y el de la revisión · fecha 2026-12-14 · Claude Code (Opus 5.5) para Ramiro Ruggeri

## 1. Qué pedía el ticket

Que un usuario con permiso pueda editar el **nombre completo** de un lead existente, y que el **DNI del contacto** (`contacts.profile_json.extended.personal.documentNumber`) no se pueda modificar ni borrar una vez cargado, ni desde el panel ni desde la API. Entra a producción (`main`) como hotfix y después se sincroniza con `develop`.

Criterios de aceptación:
1. El nombre se edita desde `/admin/leads/[id]/edit` y desde `NewLeadDrawer` al completar la ficha.
2. Un lead sin DNI puede cargarlo por primera vez, desde la edición y desde la pestaña "Datos del cliente".
3. Con DNI cargado, el campo aparece bloqueado (`disabled`/`readOnly`, indicador y leyenda) en las dos pantallas.
4. Editar otros campos de un lead con DNI funciona y conserva el DNI.
5. `PATCH /api/v1/admin/leads/{id}` que cambia, vacía (`""`/`null`) o elimina (`profile.personal = null`) un DNI existente devuelve `422` y no toca `contacts.profile_json`.
6. `READ_ONLY` y asesores sobre leads ajenos siguen en `403`; el aislamiento por tenant se mantiene.
7. Sin forward SQL.

Fuera de alcance: DNI del garante, CUIT/CUIL, teléfono, email, un flujo de override o auditoría para corregir un DNI erróneo, y el módulo de IA.

## 2. Qué se implementó

**Backend (`everprop-api`)**
- [`ContactExtendedProfile::keepDocument()`](../../everprop-api/app/Domain/CRM/Support/ContactExtendedProfile.php#L132): recibe el `profile_json` actual y el patch validado. Si el contacto ya tiene DNI (un valor con al menos un dígito; "S/D" no cuenta como DNI y no bloquea): devuelve `null` cuando el patch lo cambia, lo vacía o manda `personal = null`; si lo reenvía con los mismos dígitos en otro formato (`30.123.456` y `30123456`), lo saca del patch para que quede el valor guardado tal como se tipeó; si no lo menciona, devuelve el patch sin cambios. Sin DNI previo, no interviene.
- [`AdminLeadController::saveProfile()`](../../everprop-api/app/Domain/CRM/Http/Controllers/AdminLeadController.php#L1063): llama a `keepDocument()` con el valor leído bajo `lockForUpdate()` y, si devuelve `null`, lanza `ValidationException` sobre `profile.personal.documentNumber` ("El DNI del contacto no se puede modificar una vez cargado."). Como corre dentro de la transacción de `store()` y `update()`, el `422` revierte todo el request: no queda escrito ni el nombre ni otro campo.
- [`AdminLeadController::update()`](../../everprop-api/app/Domain/CRM/Http/Controllers/AdminLeadController.php#L582): la regla de `name` pasa de `nullable|max:160` a `sometimes|required|string|max:200` (el mismo máximo que el alta y que `contacts.display_name`), y se aplica con `isset()` en lugar de `! empty()`. Un nombre vacío, solo con espacios o `null` enviado explícitamente devuelve `422`; antes se ignoraba sin avisar. `first_name` sigue recibiendo el nombre completo, como antes, pero cortado a los 120 caracteres de la columna: el formulario de edición ahora siempre manda el nombre, y un nombre de 121 a 200 caracteres habría dado 422 o 500 en cualquier guardado. El recorte de espacios lo hace el middleware global `TrimStrings` (verificado por test).
- [`AdminLeadController::store()`](../../everprop-api/app/Domain/CRM/Http/Controllers/AdminLeadController.php#L290) (hallazgo de la revisión): el alta con etapa `WON` o `LOST` se salteaba el control de "lead de otro asesor". Ahora, si el actor es `SALES_ADVISOR` y el contacto tiene un lead abierto que sigue otro asesor, responde `409 LEAD_OF_ANOTHER_ADVISOR` con cualquier etapa. El asesor que sigue el contacto y los administradores pueden seguir registrando un lead cerrado, como antes.

**Panel (`everprop-public`)**
- [`NewLeadForm.tsx`](../../everprop-public/src/components/admin/NewLeadForm.tsx): se quitan del nombre (`#lead-name`) el `disabled`/`readOnly`, el badge "Bloqueado en edición", los estilos de solo lectura y la leyenda; se pasa `lockDocumentNumber` según el DNI guardado del lead (línea 1133). El envío ya mandaba el nombre recortado (`trimmedName || activeLead.name`).
- [`NewLeadDrawer.tsx`](../../everprop-public/src/components/admin/NewLeadDrawer.tsx): se quita `disabled={isCompleting && Boolean(initialLead?.name)}` del nombre.
- [`LeadExtendedProfileSection.tsx`](../../everprop-public/src/components/admin/LeadExtendedProfileSection.tsx#L51): prop `lockDocumentNumber`; con `true`, el DNI queda `disabled` y `readOnly`, con badge con ícono `Lock` "Bloqueado en edición" y la ayuda "El DNI del contacto no se puede modificar una vez cargado." El resto de los campos no cambia.
- [`LeadDetailView.tsx`](../../everprop-public/src/components/admin/LeadDetailView.tsx#L985): la pestaña "Datos del cliente" pasa la misma condición, calculada desde el lead persistido; al guardar y refrescar el lead, el campo queda bloqueado. En los dos lugares la condición es que el DNI guardado tenga algún dígito, la misma regla que la API.

Sin forward SQL, configuración ni variables nuevas.

## 3. Por qué esta solución

- **La regla vive en un solo lugar del servidor.** Antes de implementar se buscaron todos los escritores de `contacts.profile_json` en `main`: el único es `saveProfile()`, y lo llaman **dos** endpoints. Uno es la edición (`update()`), que el ticket nombra. El otro es el **alta** (`store()`): cuando se crea un lead con el teléfono o email de un contacto que ya existe y no tiene lead abierto, hoy ese alta pisaba el DNI del contacto. El ticket no lo nombra, pero su objetivo es que el DNI no cambie "desde la API"; poner la regla en `saveProfile()` cubre los dos caminos sin código extra (test `test_new_lead_for_existing_contact_cannot_overwrite_its_document_number`). `ContactIdentityResolver` solo crea contactos sin perfil; en `main` no hay intake, importaciones ni unificación que escriban el perfil; en `develop`, el módulo de IA solo escribe `declared_phone` y `unverified_fields`, nunca `extended`.
- **El panel solo refleja el bloqueo.** Todo rol que puede editar un lead ve el DNI (`LeadAccessPolicy::update()` y `viewSensitiveProfile()` excluyen solo a `READ_ONLY`), y el panel reenvía el bloque `personal` completo con el DNI guardado, así que ningún usuario legítimo recibe un `422` al guardar otros campos.
- **Se reutilizó** `normalizeDocument()`, el `lockForUpdate()` y la transacción existentes, y el patrón visual del candado que ya usaba el nombre.
- **Alternativa descartada:** validar el DNI solo en `update()`. Dejaba abierto el alta con contacto existente.
- **Simplificación deliberada** (comentario `ponytail:` en `keepDocument()`): la comparación usa solo dígitos, como `normalizeDocument()`. Un documento alfanumérico reenviado con los mismos dígitos y otras letras se descarta en lugar de rechazarse; el valor guardado no cambia en ningún caso.

## 4. Cómo se verificó

Entorno: Mac local, Docker Desktop, instancia aislada de `main` (proyecto Compose `everprop-api-main`, puerto 18090, bases `bellomo_crm` y `bellomo_crm_test` importadas desde el baseline con hash verificado; `everprop:schema:verify` PASS en las dos, 56 tablas). Panel del worktree con `next dev` contra esa API.

**Tests escritos primero.** Backend: los 3 tests nuevos de comportamiento fallaron contra el código original (nombre en blanco aceptado con 200, DNI cambiado con 200, alta que pisa el DNI con 201) y pasaron después del cambio. Panel: los 4 tests nuevos fallaron contra los componentes originales y pasaron después. Los arreglos de la revisión siguieron el mismo orden: 3 de los 4 tests nuevos fallaron antes del arreglo (asesor ajeno con `LOST` recibía 422 en vez de 409, nombre de 200 caracteres con 422, "S/D" bloqueando el DNI) y el cuarto, aislamiento por tenant en el alta, pasó desde el principio porque cubre un caso que ya estaba bien; el caso "S/D" del panel también falló primero.

| Comando | Resultado |
|---|---|
| `php artisan test --filter='LeadExtendedProfileTest\|ManualLeadContactTest'` | 23 passed (294 assertions); 8 tests nuevos de EVP-262 |
| `vendor/bin/pint --test` | PASS, 213 archivos |
| `vendor/bin/phpstan analyse --memory-limit=1G` | `[OK] No errors` |
| `php artisan test` (suite completa, MySQL) | 230 passed (1757 assertions) |
| `npm run test:leads` | 18/18 (con el caso "S/D") |
| `npx tsc --noEmit` | sin errores |
| `npm run lint` | 0 errores, 138 warnings; ninguno en líneas tocadas por este ticket |
| `npm run build` | OK |
| `check-pr-policy.mjs` de `develop` (la que corre CI), `BASE=main` | `OK: hotfix/evp-262-editar-nombre-bloquear-dni → main` |
| `check-pr-policy.mjs` de `main` con `PR_TREE` del commit (árbol sin IA) | OK |

Las cinco primeras filas corrieron juntas con `scripts/mac/check.sh` sobre la instancia aislada (exit 0) después de los arreglos de la revisión.

`git diff --name-only origin/main...HEAD`: 9 archivos (los 8 del código más este informe), ninguno del módulo de IA ni de conversaciones.

**Navegador** (local, con un usuario `TENANT_ADMIN` y un lead creados para la prueba, datos inventados; no se cargaron los seeds de demo):
1. Edición del lead: nombre cambiado y guardado → `contacts.display_name`, `first_name` y `leads.title` actualizados, versión 2.
2. En el mismo guardado, primera carga de DNI → persistido.
3. Al volver a `/admin/leads/[id]/edit` y a la pestaña "Datos del cliente" de `/admin/leads/[id]`, el DNI aparece `disabled`/`readOnly` con candado y leyenda; nombre, CUIT y nacionalidad siguen editables.
4. Desde "Datos del cliente" se cambió la nacionalidad → guardado (versión 3), DNI intacto.

No se probó en el navegador el drawer de "completar ficha"; lo cubre el test que verifica que el input del nombre no tiene `disabled` ni `readOnly`.

**Revisión `tenant-isolation-reviewer`** (subagente aparte, de solo lectura, sobre `5e23d78`): sin problemas en el tenant, los locks, la versión ni el RBAC del `PATCH`. Hallazgos y qué se hizo con cada uno:

| # | Severidad | Hallazgo | Qué se hizo |
|---|---|---|---|
| 1 | Bloqueante | Un asesor daba de alta un lead `WON`/`LOST` sobre el contacto que sigue otro asesor. Así veía su perfil sensible (eso ya pasaba en `main`), podía averiguar su DNI por la diferencia entre 422 y 201 (lo agregaba este diff) y cargarle el primer DNI, que ahora es permanente | Corregido en `store()`; test `test_advisor_cannot_reach_another_advisors_contact_through_a_closed_lead` |
| 2 | Medio | Cualquiera que llega al contacto, por ejemplo con un lead viejo y cerrado, puede cargar el primer DNI, y ya no se puede corregir | No es código de este ticket (el perfil compartido es de EVP-177). Queda como riesgo en la sección 5 |
| 3 | Bajo | En el alta, un 422 por DNI deja grabado lo que escribió `ContactIdentityResolver` antes de la transacción (`last_seen_at`, y nombre o email si estaban vacíos) | Sin cambios: el patrón ya existía con los otros 422 del alta |
| 4 | Bajo | `saveProfile()` da por hecho que hay una transacción abierta | Sin cambios: los dos llamadores la abren. Queda anotado |
| 5 | Bajo | Faltaban tests: aislamiento por tenant en el alta, que el 422 no muestre el DNI guardado y el caso del punto 1 | Agregados |
| 6 | Bajo | El `PATCH` aceptaba 160 caracteres de nombre y el alta 200; un DNI sin dígitos ("S/D") bloqueaba para siempre la carga del real | Corregidos los dos, con test |

## 5. Pendientes y riesgos

- **El bloqueo no tiene vuelta atrás desde el panel ni la API.** Un DNI mal cargado solo se corrige con el ticket de override que el propio EVP-262 deja fuera de alcance, o tocando la base. Además, como el perfil es del contacto y no del lead, el primer DNI lo puede cargar cualquiera que llegue al contacto, incluso un asesor con un lead viejo y cerrado de ese cliente (hallazgo 2 de la revisión). Recomendación antes del deploy: que producto lo sepa y que quede por lo menos un procedimiento operativo auditado para corregir un DNI mal cargado.
- **Cambio de comportamiento en el alta:** un asesor ya no puede registrar un lead `WON` o `LOST` para un contacto que sigue otro asesor; recibe el mismo `409 LEAD_OF_ANOTHER_ADVISOR` que con las demás etapas. Los administradores y el asesor que sigue el contacto no cambian.
- **Cambio de comportamiento en `name`:** un `PATCH` con `name` vacío, solo espacios o `null` ahora devuelve `422` en lugar de ignorarse. En el panel, `LeadProfileEditor` (que el ticket no nombra) manda `name.trim()` y su input es `required`: un nombre de solo espacios ahora muestra el error de la API en un toast en lugar de guardar en silencio sin cambiar el nombre.
- **No se puede validar en staging:** staging despliega desde `develop`. Antes de producción, lo único que valida el hotfix es la instancia local de `main`.
- **Accesos de producción a verificar antes del deploy:** Railway (API) y Vercel (panel) despliegan desde `main`; `everprop:production-check --connections` en verde (este ticket no agrega forwards a `schema_versions`); `tenant_domains`, Sanctum, cookies y CORS no cambian, pero hay que confirmarlos. La prueba en el navegador en producción usa datos reales: necesita un lead de prueba y autorización expresa.
- **CI ya no revisa que `main` no reciba IA:** en los PR a `main` corre la política de `develop`, que desde EVP-191 (#231) solo valida el nombre de la rama. Para este hotfix se verificó a mano (tabla de arriba).
- **Sincronización con `develop`:** un merge en seco (`git merge-tree`, 2026-12-14) de `origin/main` sobre `origin/develop` da **34 conflictos sin este hotfix**: es la deuda del PR #197 (`main` → `develop`, abierto desde el 03/12). Con el hotfix son 36. Los dos nuevos, `ContactExtendedProfile.php` y `LeadExtendedProfileTest.php`, son triviales: en `develop` esos archivos son idénticos a los de `main`, así que se resuelven tomando la versión del hotfix. Recomendación:
  1. Llevar a `develop` ahora, con una rama `ticket/EVP-262-editar-nombre-bloquear-dni` desde `develop`, la parte de la API (`keepDocument()`, `saveProfile()`, la regla de `name`, el control de asesor en el alta `WON`/`LOST` y los tests) y el desbloqueo del nombre en `NewLeadForm` y `NewLeadDrawer`. Así staging y el próximo release desde `develop` ya tienen la regla del servidor, y no dependen de que alguien resuelva bien un conflicto. `develop` tiene el mismo hueco del alta `WON`/`LOST` (`AdminLeadController.php:292` en `origin/develop`), así que staging lo tiene hasta ese port.
  2. El bloqueo visual del DNI (`LeadExtendedProfileSection`, `lockDocumentNumber`) llega a `develop` con el sync de `main` (#197 o un PR `main` → `develop`), porque depende del frontend de EVP-180, que `develop` todavía no tiene.
