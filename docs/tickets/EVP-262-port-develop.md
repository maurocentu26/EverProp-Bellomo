# EVP-262 — Port a develop: nombre del lead editable y DNI bloqueado una vez cargado

Rama `ticket/EVP-262-editar-nombre-bloquear-dni` (desde `develop` en `3823f1c`) · fecha 2026-12-14 · Claude Code (Opus 5.5) para Ramiro Ruggeri

El ticket entró primero a producción como hotfix (rama `hotfix/evp-262-editar-nombre-bloquear-dni`, PR #237 contra `main`). Su informe completo está en [`EVP-262-editar-nombre-bloquear-dni.md`](EVP-262-editar-nombre-bloquear-dni.md), copiado aquí sin cambios para que el sync `main` → `develop` no genere un conflicto add/add. Este archivo cubre solo lo propio del port.

## 1. Qué pedía el ticket

Lo mismo que el hotfix: nombre del lead editable, y DNI del contacto que no se puede modificar ni borrar una vez cargado, ni desde el panel ni desde la API. El port existe para que `develop` y staging tengan la regla del servidor sin esperar al sync de `main` (PR #197, abierto desde el 03/12, con 34 conflictos en un merge en seco).

Fuera de alcance del port: el bloqueo visual del DNI en el panel. Depende del frontend de EVP-180 (`LeadExtendedProfileSection`, la pestaña "Datos del cliente"), que `develop` todavía no tiene: hoy el panel de `develop` no muestra el DNI en ningún lado. Llega con el sync de `main`.

## 2. Qué se implementó

**Backend (`everprop-api`)**, idéntico al hotfix salvo el último punto:
- [`ContactExtendedProfile.php`](../../everprop-api/app/Domain/CRM/Support/ContactExtendedProfile.php): se tomó la versión del hotfix. En `develop` el archivo era idéntico al de `main`, así que el cambio es solo `keepDocument()`: devuelve el patch sin el DNI reenviado con los mismos dígitos, o `null` si lo cambia o lo borra. Un valor guardado sin dígitos ("S/D") no bloquea.
- [`AdminLeadController.php`](../../everprop-api/app/Domain/CRM/Http/Controllers/AdminLeadController.php): los mismos cambios que el hotfix, línea por línea (comparados con `diff` sobre los dos diffs):
  - `store()`: un `SALES_ADVISOR` recibe `409 LEAD_OF_ANOTHER_ADVISOR` también con etapa `WON` o `LOST` cuando otro asesor sigue el contacto.
  - `update()`: `name` pasa a `sometimes|required|string|max:200` y se aplica con `isset()`; `first_name` se corta a los 120 caracteres de la columna.
  - `saveProfile()`: llama a `keepDocument()` y lanza `ValidationException` sobre `profile.personal.documentNumber`.
- [`LeadExtendedProfileTest.php`](../../everprop-api/tests/Feature/CRM/LeadExtendedProfileTest.php): se tomó la versión del hotfix. En `develop` era idéntico al de `main`, así que suma los 8 tests de EVP-262.
- [`AgentTurnTest.php`](../../everprop-api/tests/Feature/AgentRuntime/AgentTurnTest.php) (propio del port, pedido por la revisión): `test_local_phone_formats_are_kept_as_declared_not_as_e164` ahora arranca con un contacto que ya tiene DNI. Verifica que la tool de IA, al guardar el teléfono declarado, conserva `extended.personal.documentNumber` y que el DNI sigue bloqueado. Antes no había un test que fijara que la IA no pisa el perfil del CRM.

**Panel (`everprop-public`)**:
- [`NewLeadForm.tsx`](../../everprop-public/src/components/admin/NewLeadForm.tsx): se quitan del nombre (`#lead-name`) el `disabled`/`readOnly`, el badge "Bloqueado en edición", los estilos de solo lectura, la leyenda y el import de `Lock`, que no se usaba en otro lado. No se agrega `lockDocumentNumber`, porque `develop` no tiene el campo DNI.
- [`NewLeadDrawer.tsx`](../../everprop-public/src/components/admin/NewLeadDrawer.tsx): se quita `disabled={isCompleting && Boolean(initialLead?.name)}` del nombre. Es el mismo cambio que en el hotfix.
- [`leads-redesign.test.mjs`](../../everprop-public/tests/leads-redesign.test.mjs): `formView` acepta `props` y un stub de `updateEverpropLead`. Se agregan 2 de los 4 tests de frontend del hotfix: el nombre editable en la edición (con el guardado del nombre recortado) y el drawer sin `disabled` ni `readOnly`. Los otros dos prueban el candado del DNI, que no se porta.

Sin forward SQL, configuración ni variables nuevas.

## 3. Por qué esta solución

- **El código de la API es el mismo que el del hotfix.** Así el sync de `main` resuelve esos archivos sin decisiones: `ContactExtendedProfile.php`, `LeadExtendedProfileTest.php` y el informe del hotfix quedan idénticos en las dos ramas, y en `AdminLeadController.php` las líneas cambiadas son las mismas.
- **Otros escritores del perfil en `develop`.** Se buscaron todos los usos de `contacts.profile_json`. Fuera de `saveProfile()`, el único que escribe es la tool de IA `AgentRuntime/Tools/ContactDetails::fill()`: decodifica el perfil completo bajo `lockForUpdate()`, toca solo `declared_phone` y `unverified_fields` y reescribe el resto intacto, así que nunca toca `extended` ni el DNI. Los demás (`AdminConversationController`, `ConversationNeedsAttention`, `DerivarAAsesor`, `AdminVisitRequestController`, `ConversationKpis`) solo leen.
- **Por qué no se espera al sync de `main`:** `develop` tiene el mismo hueco del alta `WON`/`LOST` (el test del asesor ajeno dio 201 en vez de 409 contra `develop`), así que staging lo tiene hoy.
- **Alternativa descartada:** portar también el bloqueo visual del DNI. Habría que traer a `develop` el frontend de EVP-180, que es el trabajo del PR #197.

## 4. Cómo se verificó

Entorno: Mac local, Docker Desktop, instancia aislada de `develop` (proyecto Compose `everprop-api-dev262`, puerto 18091, volúmenes propios generados por `scripts/mac/up.sh primera-vez`). Baseline y forwards importados; `everprop:schema:verify` PASS (71 tablas, 65 de tenant, 159 FK).

**Tests escritos primero.** Contra el código de `develop` sin el port:
- Backend: 6 de los 14 tests de `LeadExtendedProfileTest` fallaron (nombre en blanco aceptado con 200, DNI cambiado con 200, alta que pisa el DNI con 201, asesor ajeno con `LOST` recibido con 201, nombre de 200 caracteres con 422, sin bloqueo para "S/D"). Los otros 2 tests de EVP-262 cubren guardas que ya estaban bien.
- Panel: los 2 tests nuevos fallaron.

Después del port:

| Comando | Resultado |
|---|---|
| `php artisan test --filter='LeadExtendedProfileTest\|ManualLeadContactTest'` | 23 passed (294 assertions) |
| `php artisan test --filter=AgentTurnTest` (con la aserción nueva del DNI) | 70 passed, 1 skipped (894 assertions) |
| `node --test tests/leads-redesign.test.mjs tests/lead-search.test.mjs` (lo que corre CI) | 11/11 |
| `npx tsc --noEmit` | sin errores |
| `vendor/bin/pint --test` | PASS, 391 archivos |
| `vendor/bin/phpstan analyse --memory-limit=1G` | `[OK] No errors` |
| `php artisan test` (suite completa, MySQL) | 1399 passed (9498 assertions), 2 skipped: el eval contra el modelo real (`EVAL_LLM`) y el benchmark de búsqueda (`KNOWLEDGE_BENCH`). Los dos se activan por variable y no corrieron, así que no hubo nada facturable. Con el test de IA agregado: 1399 passed (9500 assertions), ver la nota de abajo |
| `node evals/validate.mjs` | OK, 304 casos válidos |
| `npm run lint` | 0 errores, 132 warnings, ninguno en las líneas tocadas |
| `npm run build` | OK |

Las seis últimas filas corrieron juntas con `scripts/mac/check.sh` sobre la instancia aislada (exit 0).

**Nota sobre la suite (ya existía, no la causa el port):** después de agregar la aserción en `AgentTurnTest`, dos corridas seguidas de la suite completa dieron entre 15 y 19 fallos. Todos fueron `429` del chat público, en `AgentTurnTest`, `OutOfHoursAssistantTest`, `ConversationNotesTest` y `ConversationAttachmentsTest`; los dos últimos no los toca el port. La causa es el limitador `public-chat-read`: 120 lecturas por minuto por IP, guardadas en Redis, que no se limpia entre tests. Cuando la suite corre rápido, pasa el límite dentro del mismo minuto. Evidencia:
- Las dos clases que fallaron, corridas solas: 77 passed.
- La suite completa con `CONVERSATIONS_WEB_READ_RATE_LIMIT_PER_MINUTE` y `CONVERSATIONS_WEB_RATE_LIMIT_PER_MINUTE` altos: 1399 passed (9500 assertions).

**Revisión `tenant-isolation-reviewer`** (subagente aparte, de solo lectura, sobre los cambios sin commitear): sin hallazgos BLOQUEANTES ni ALTOS y sin fugas entre tenants. El port no abre caminos nuevos hacia el DNI. Corrió `LeadExtendedProfileTest`, `ConversationLeadTest`, `ManualLeadContactTest` y dos tests de `AgentTurnTest` (todos en verde), y confirmó que las líneas cambiadas de la API son idénticas a las del hotfix. Lo verificó así:
- En `develop` solo escriben `profile_json` `saveProfile()` y `ContactDetails::fill()`, que conserva `extended`.
- No hay unificación de contactos, ni `JSON_SET`/`upsert` sobre el perfil, ni procedimientos SQL que lo escriban.
- Las tools de IA no aceptan DNI.
- El alta desde conversaciones responde `LEAD_OF_ANOTHER_ADVISOR`.
- Ningún endpoint de `develop` devuelve el perfil sin `viewSensitiveProfile()`; el `interests` de `show()` oculta documento e ingresos.

| # | Severidad | Hallazgo | Qué se hizo |
|---|---|---|---|
| 1 | Medio, ya existía | El alta manual sobre un contacto **sin** lead abierto (por ejemplo, el cliente `WON` de Ana que vuelve) le asigna el lead nuevo a quien lo carga, y así ve su perfil sensible. El alta desde conversaciones (`sp_create_or_get_open_lead`) en cambio se lo devuelve a Ana si su último lead no fue `LOST`. Con EVP-262 se suma que el 422 o 201 sobre el DNI sirve para averiguarlo, aunque el asesor ya lo ve con el `GET`, y que el primer DNI queda fijo | Sin cambios en el port: es la regla de a quién vuelve un cliente, una decisión de producto, y aplica igual a `main`. Queda en la sección 5 |
| 2 | Medio, ya existía | Un lead cerrado viejo sigue dando lectura y escritura sobre el perfil del contacto que hoy sigue otro asesor | Sin cambios: el perfil compartido es de EVP-177. Queda en la sección 5 (es el hallazgo 2 de la revisión del hotfix) |
| 3 | Bajo | Ningún test fijaba que la tool de IA conserve el DNI al escribir `profile_json` | Agregado en `AgentTurnTest` |

## 5. Pendientes y riesgos

- **Los riesgos del hotfix valen igual acá** (sección 5 de su informe): el DNI no se puede corregir una vez cargado, y los asesores ya no pueden registrar un lead `WON` o `LOST` de un cliente que sigue otro asesor.
- **Decisión de producto pendiente, ya existía en `main` y `develop`: de quién es un cliente que vuelve.** El alta manual le da el lead nuevo, y con él el perfil sensible, a quien lo carga. El alta desde conversaciones se lo devuelve al asesor anterior si su último lead no fue `LOST`. Hay que definir una sola regla y aplicarla a las dos altas. También hay que decidir si un lead cerrado viejo debería seguir viendo y editando el perfil del contacto. Propuesta: un ticket aparte que alcance a `main` y a `develop`.
- **Suite inestable en local:** el limitador del chat público guarda sus contadores en Redis y los tests no lo limpian, así que la suite completa puede dar `429` según cuánto tarde (ver la sección 4). Conviene un ticket chico que fije esos límites altos en `phpunit.xml` o limpie el limitador en `TestCase`. Así un fallo de CI no se confunde con una regresión.
- **Orden de los merges:** este PR a `develop` y el #237 a `main` son independientes. Cuando se resuelva el #197, los archivos de este ticket no deberían generar conflictos nuevos: los de la API quedan iguales en las dos ramas, y en `NewLeadForm.tsx` y `NewLeadDrawer.tsx` el sync ya tenía conflictos por EVP-180.
- **El bloqueo visual del DNI** llega a `develop` con el sync de `main`. Hasta entonces la API lo hace cumplir igual, y el panel de `develop` no muestra el campo.
- **Staging:** el cambio no toca dominios, CORS, Sanctum, cookies, `tenant_domains` ni variables, y no trae forwards. Después del merge falta probarlo desde el navegador de staging: editar el nombre de un lead y confirmar que un `PATCH` con otro DNI devuelve 422. Tiene que ser con datos de prueba.
- **Sin prueba en el navegador local:** a diferencia del hotfix, el port no se probó en el navegador. La parte del panel es solo el desbloqueo del nombre, y la cubren los dos tests de frontend.
