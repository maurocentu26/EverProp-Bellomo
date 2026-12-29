# EVP-336 — Alta de lead: sugerir el proyecto de interés cuando el nombre lo menciona

Rama `ticket/EVP-336-sugerir-proyecto-en-nombre` · 2026-12-22 · Claude para Mauro Centurión

## 1. Qué pedía el ticket

Aunque el alta ya tiene selector de proyecto (EVP-301), los asesores siguen escribiendo el proyecto en el nombre del lead ("Mauro Valleverde"). EVP-305 limpia los leads existentes, pero había dejado fuera de alcance avisar al cargar. El ticket pide que, al salir del campo Nombre en **Nuevo lead**, el panel sugiera el proyecto sin bloquear el alta. **Asignar** elige el proyecto y su categoría, y opcionalmente quita el proyecto del nombre. **No** deja todo como está y no vuelve a preguntar por ese nombre. La detección debía reutilizar el detector de EVP-305 desde un endpoint `POST` de solo lectura, con el mismo permiso que el alta y sin duplicar lógica en el frontend. Empates, fase omitida o artículo "El" faltante se ofrecen como candidatos. Una palabra suelta al comienzo que puede ser nombre de pila no se sugiere. El comando batch no cambia y no hay cambios de esquema. [EVP-336](https://eversys.atlassian.net/browse/EVP-336)

Fuera de alcance: edición del nombre desde la ficha, leads que llegan por web, WhatsApp o Meta, unidades escritas en el nombre y los leads que EVP-305 dejó como `AMBIGUO`.

## 2. Qué se implementó

- [LeadNameProjectMatcher.php:76](../../everprop-api/app/Domain/CRM/Services/LeadNameProjectMatcher.php#L76): nuevo `candidates()`. La búsqueda y el filtro de "la coincidencia más específica gana" pasaron a `bestMatches()` ([línea 92](../../everprop-api/app/Domain/CRM/Services/LeadNameProjectMatcher.php#L92)), que comparten `match()` (batch, sin cambios de comportamiento) y `candidates()`. Cada coincidencia distingue ahora `firstNameRisk` ([línea 115](../../everprop-api/app/Domain/CRM/Services/LeadNameProjectMatcher.php#L115)), la palabra suelta inicial que puede ser nombre de pila, del resto de motivos de revisión. `candidates()` descarta solo los casos con `firstNameRisk` y devuelve uno por proyecto, con el nombre propuesto sin el fragmento.
- [LeadInterestController.php:45](../../everprop-api/app/Domain/CRM/Http/Controllers/LeadInterestController.php#L45): `nameProjectSuggestions()`. Toma el tenant de `TenantContext`. Exige `LeadAccessPolicy::viewAny` y rechaza `READ_ONLY`, igual que el alta. Valida `name` (requerido, máx. 200). Lee solo los proyectos que el actor puede elegir (`InventoryAccess::scopeProjects`, que filtra `tenant_id` y el alcance de inventario, más el soft delete del modelo). Responde `project_id` (UUID público), `project_name` y `proposed_name`. No escribe ni registra el nombre.
- [routes/api.php:107](../../everprop-api/routes/api.php#L107): `POST /api/v1/admin/lead-name-project-suggestions`, con `throttle:60,1,lead-name-suggestions`. El prefijo propio evita compartir contador con otras rutas con throttle del mismo usuario. Es `POST` para que el nombre no quede en URLs ni en logs de acceso.
- [everprop-api.ts:825](../../everprop-public/src/lib/everprop-api.ts#L825): `loadEverpropLeadNameProjectSuggestions()`.
- [NewLeadForm.tsx:468](../../everprop-public/src/components/admin/NewLeadForm.tsx#L468): al salir del campo Nombre (solo en alta y en modo API) consulta una vez por nombre. Si falla, no muestra nada. El aviso ([línea 851](../../everprop-public/src/components/admin/NewLeadForm.tsx#L851)) se muestra mientras el nombre siga igual y el proyecto sugerido no esté elegido. Con un candidato muestra **Asignar**. Con varios, un botón por proyecto. **No** y la casilla "Quitar el proyecto del nombre", marcada por defecto, aparecen siempre que el nombre resultante tenga al menos 2 caracteres. `applyNameSuggestion` ([línea 486](../../everprop-public/src/components/admin/NewLeadForm.tsx#L486)) usa los mismos manejadores de categoría y proyecto del formulario. El interés lo sigue creando el alta existente (`POST /leads/{lead}/interests` con el proyecto elegido).
- Sin forwards SQL, sin configuración ni variables nuevas.

## 3. Por qué esta solución

- Se reutilizó el detector de EVP-305 tal cual, con sus protecciones (palabras completas, tildes, términos genéricos, "Arbolada 2" gana sobre "La Arbolada"). Duplicarlo en TypeScript habría perdido la protección de nombres de pila.
- Un aviso no bloqueante en lugar de un modal: el modal interrumpe cada alta y termina cerrándose sin leer.
- Los proyectos salen de `scopeProjects` y no de toda la tabla. Así no se sugiere un proyecto que el asesor no puede elegir, que además devolvería 404 al crear el interés.
- Simplificación deliberada: se consulta al salir del campo, no mientras se escribe. Alcanza para el flujo y evita llamadas por tecla.

## 4. Cómo se verificó

- Backend, en Docker con PHP 8.4 y MySQL 8.4 (stack local `everprop-api`): `php artisan test tests/Feature/CRM/LeadNameProjectSuggestionsTest.php tests/Feature/CRM/BackfillLeadInterestsFromNameTest.php tests/Feature/CRM/LeadInterestsTest.php`, **26 aprobadas (353 aserciones)**. El test nuevo cubre:
  - coincidencia clara con nombre propuesto, fase específica, empate con dos candidatos y artículo omitido;
  - nombres de pila sin sugerencia;
  - proyecto de otro tenant, eliminado, con visibilidad `NONE` o fuera del alcance de un asesor `SCOPED` (sin fila o con `can_view = false`): nunca se sugiere, y sí se sugiere al darle alcance;
  - mismo nombre de proyecto en dos tenants: cada uno recibe solo su UUID; un usuario del tenant A con el tenant B resuelto recibe 403/404;
  - `READ_ONLY`, `BOT_OPERATOR`, `ASSISTANT_TESTER` y `ROTATOR` reciben 403;
  - validación, y que el endpoint no cambia `leads`, `lead_interests` ni `audit_logs`. Los 16 tests de EVP-305 pasan sin modificarlos.
  - La base de tests local no tenía los forwards posteriores al 2026-11-26 y tres tests de `LeadInterestsTest` fallaban por `lead_portfolios` inexistente, un problema previo al cambio. Se aplicaron esos forwards solo a `bellomo_crm_test` local y los tres pasaron.
- `pint --test` (4 archivos) y `phpstan analyse` de los archivos tocados: sin errores.
- Frontend: `eslint` de los dos archivos tocados, sin errores (solo advertencias previas); `tsc --noEmit`, sin errores; `npm run build` completo, exitoso.
- Navegador: stack aislado `everprop-evp336` (esquema importado con `scripts/import-schema.ps1`, verificado con `everprop:schema:verify`) con datos sintéticos (tenant de prueba, un asesor y cuatro proyectos) y el panel en `localhost:3336`.
  - "Mauro Valleverde" → aviso → **Asignar**: el nombre queda "Mauro" y se eligen Loteos y Barrio Valleverde. Al guardar, la base tiene el contacto "Mauro" y un interés `SALE` en Barrio Valleverde sin unidad.
  - "Juan Arbolada" muestra "La Arbolada" y "La arbolada 2". **No** cierra el aviso, el formulario queda igual y al volver a salir del campo no se hace otra consulta.
  - La consulta viaja como `POST` sin el nombre en la URL.
- Revisión `tenant-isolation-reviewer` (subagente independiente, solo lectura): **sin hallazgos BLOQUEANTES ni ALTOS**. Confirmó:
  - tenant desde `TenantContext`;
  - filtro explícito por `tenant_id` y alcance de inventario en `scopeProjects` (el mismo criterio que usa el alta del interés);
  - soft delete excluido;
  - que el endpoint no escribe ni registra el nombre;
  - que `match()` y el comando batch no cambian.

  Hallazgos MEDIOS:
  - throttle con contador compartido: corregido con el prefijo propio;
  - pruebas negativas incompletas: agregadas (mismo nombre en dos tenants, tenant ajeno, `NONE`, `can_view = false`, roles sin capacidad);
  - el rol `ROTATOR` recibe 403: ver sección 5.

## 5. Pendientes y riesgos

- Merge a `develop` pendiente de revisión humana del PR.
- **Rol ROTATOR (decisión de producto):** el rotador puede crear leads, pero `RotatorRoleBoundary` (lista provisoria de EVP-21) no incluye esta ruta, así que recibe 403. El panel no muestra nada y el alta sigue normal. No se amplió esa lista porque es un límite de rol acordado con el cliente. El test fija el 403 actual. Si producto decide incluirlo, hay que agregar la ruta a `$isLeadAction` y cambiar ese test por 200.
- Para producción no hay forwards ni variables nuevas. Valen igual los chequeos de accesos de cada despliegue (dominios, CORS, hosts de tenant, Sanctum).
- Riesgo principal: ruido por falsos positivos. Se controla con la protección de nombres de pila y porque nada se aplica sin confirmación.

## 6. Ajuste del 2026-12-28: nombres reales y leads cuyo nombre es solo el loteo

Rama `ticket/EVP-336-sugerencia-nombres-reales`, desde `develop` en `e853a449`.

**Problema.** La sugerencia estaba desplegada, pero no reconocía formas comunes de escribir los proyectos. El ejemplo del ticket, "Mauro Valleverde", no sugería nada: el proyecto se llama "Valle Verde" y la búsqueda comparaba palabra por palabra. Los tests usaban un proyecto sintético, "Barrio Valleverde", y no lo detectaron. Además, entraron leads cuyo nombre es solo el loteo ("ARBOLADA 2") y se pidió sugerir también en ese caso.

**Qué cambia en la detección.** `candidates()` en `LeadNameProjectMatcher.php`, que ahora tiene su propia búsqueda:

| Caso | Antes | Ahora |
|---|---|---|
| Mauro Valleverde | nada | Valle Verde |
| Mauro San Pedrito | nada | Rincones de San Pedrito 1 y 2 |
| Mauro Arboleda (un error de tipeo) | nada | La Arbolada 1 y 2 |
| Mauro Huasi 2 | todos los Huasi, nombre "Mauro 2" | Huasi II, nombre "Mauro" |
| Arbolada (solo el proyecto) | nada | La Arbolada 1 y 2, sin ofrecer recortar el nombre |

- `match()` y el comando batch de EVP-305 no cambian. `bestMatches()` solo extrae a un método el tramo que incluye "Loteo La…".
- Esta parte no cambia el endpoint del alta, los permisos, el frontend ni el esquema. La ficha se describe en la sección 7.

**Qué no se sugiere, a propósito.**
- Una primera palabra suelta seguida de otra: "Rocío Pérez", "Arbolada Mauro".
- Una sola palabra de un proyecto de varias: "Juan Pablo" (San Pablo), "María Emilia" (Santa Emilia), "Mauro Galán".
- Apellidos parecidos: "Valverde", "Molinas", "Salinas". El error de tipeo tolerado es de una letra, en nombres de 7 o más, y nunca la primera.
- "Rocío", sola, sí sugiere El Rocío: es el costo de aceptar nombres que son solo el proyecto.

**Verificación (2026-12-28, local, PHP 8.4 y MySQL 8.4).**
- `php artisan test` de `LeadNameProjectSuggestionsTest`, `BackfillLeadInterestsFromNameTest` y `LeadInterestsTest`: 27 aprobadas (437 aserciones), con las correcciones de la revisión incluidas. El test nuevo usa los nombres de `SeedBellomoOfficialCopy`. Los 16 de EVP-305 pasan sin modificarlos.
- `pint --test` y `phpstan analyse` de los archivos tocados: sin errores.
- Revisión `tenant-isolation-reviewer` (subagente independiente, solo lectura): sin hallazgos BLOQUEANTES ni ALTOS. No encontró fugas entre tenants, escrituras ni registro del nombre, y `match()` es equivalente al de `develop`. Se corrigió, con casos nuevos en el test:
  - MEDIO: con "Huasi V (Córdoba)", la aclaración entre paréntesis quedaba como nombre de la persona;
  - BAJO: "El Arbolada" proponía "El" como nombre;
  - BAJO: "Juan Colina B" perdía la inicial "B";
  - BAJO: "Valle Verde Mauro" no sugería si el proyecto está cargado como "Valleverde" (sin caso propio en el test).
- Después de esas correcciones: `match()` comparado con el de `develop` en 40.000 nombres al azar, sin diferencias; Pint y PHPStan sin errores.
- Límites conocidos que quedan: "Juan Arboleda" sugiere La Arbolada aunque Arboleda sea apellido; un proyecto futuro como "San Juan Pablo II" se sugeriría para "Juan Pablo Gómez", y uno como "Edificio B1" para "María B Gómez".
- Navegador: stack aislado `everprop-evp336` (esquema importado y verificado con `scripts/import-schema.ps1`), panel en `localhost:3000`, usuario sintético de `tests/e2e/seed.php` y los 35 nombres de proyecto del inventario local.
  - "ARBOLADA 2" → sugiere La Arbolada 2, sin la casilla de recortar. **Asignar** elige Loteos y La Arbolada 2, y el nombre no cambia.
  - "Mauro Valleverde" → sugiere Valle Verde. **Asignar** elige el proyecto y deja "Mauro".
  - "Mauro Huasi V (Córdoba)" → sugiere Huasi V (Córdoba) y propone "Mauro".
- **No verificado:** los nombres de proyectos cargados en staging y producción.

## 7. Sugerencia en la ficha del lead (2026-12-28)

**Pedido.** Que la ficha de un lead también sugiera asignar el proyecto y que, si no se acepta, no vuelva a mostrarse. Amplía el alcance original por pedido directo de Mauro Centurión; la descripción de Jira todavía no lo refleja.

**Cómo funciona.**
- El aviso aparece arriba de las pestañas si el nombre visible del lead menciona un proyecto que el usuario puede elegir. Usa la misma detección que el alta.
- **Asignar** crea el interés (`POST /leads/{lead}/interests`), igual que el editor de intereses. No cambia el nombre del lead.
- **No** se guarda en el servidor y oculta el aviso de ese lead para todos los usuarios y dispositivos. Un "No" respondido en el alta también cuenta.
- No se sugiere si el lead tuvo alguna vez un interés, aunque se haya quitado, o si tiene un inmueble vinculado.
- `READ_ONLY` no ve el aviso.

**Implementación.**
- `GET` y `DELETE /api/v1/admin/leads/{lead}/project-suggestions` en `LeadInterestController`, con el mismo control de tenant, rol y asesor asignado que los intereses.
- El "No" es una entrada de `audit_logs` (`LEAD_PROJECT_SUGGESTION_DISMISSED`), con quién y cuándo. Evita una columna y un forward. Consecuencia: si algún día se purga `audit_logs`, hay que conservar ese `action_code` o los avisos reaparecen. Hoy ningún proceso del repo la purga.
- `leads:backfill-interests-from-name` (EVP-305) ahora respeta ese "No": informa el lead como `AMBIGUO` y no le crea el interés, no le cambia el nombre ni lo elimina.
- Panel: `LeadProjectSuggestion.tsx`, usado en `LeadDetailView.tsx`.
- Sin forwards SQL ni configuración nueva.

**Diferencia por rol.** El `ROTATOR` ve la sugerencia en la ficha, porque ya puede gestionar intereses ahí, pero no en el alta (ver sección 5).

**Revisión `tenant-isolation-reviewer`** (subagente independiente, solo lectura): sin hallazgos BLOQUEANTES ni ALTOS.
- Corregidos: el backfill ignoraba el "No" (MEDIO); **Asignar** podía repetirse si la ficha no recargaba; el aviso quedaba viejo al editar el nombre; contacto sin nombre con título visible; huecos en los tests. Las correcciones no tuvieron una segunda revisión.
- Quedan: dos personas que asignan a la vez, o un reintento tras un corte de red, pueden duplicar el interés (ya pasaba con el editor de intereses). Si el alta se reintenta tras un corte, el "No" del alta puede perderse y la ficha pregunta una vez más.

**Verificación.**
- API, stack aislado `everprop-evp336` (PHP 8.4, MySQL 8.4): `php artisan test tests/Feature/CRM`, 165 aprobadas (1977 aserciones). Los tests nuevos cubren el "No" permanente para otro usuario y sin duplicados, interés previo o quitado, inmueble vinculado, otro tenant (404), asesor no asignado y `READ_ONLY` (403), `ROTATOR` (200), lead eliminado (404), alcance `NONE` y que el backfill respete el "No".
- Panel: `node --test tests/*.test.mjs`, 357 aprobadas; `npm run build`, exitoso.
- `pint --test` y `phpstan analyse` de los archivos tocados, `tsc --noEmit` y `eslint`: sin errores.
- Navegador, `localhost:3000`, usuario gerente y leads sintéticos:
  - "ARBOLADA 2": sugiere La Arbolada 2. **No** oculta el aviso y no vuelve al recargar.
  - "Mauro Valleverde": **Asignar** crea el interés en Valle Verde (`SALE`, `LOT`), el aviso desaparece y el nombre no cambia.
  - "Lucía Fernández": sin aviso.
  - "Pedro Arbolada", dado de alta respondiendo **No**: la ficha no pregunta.
  - "Rosa Arbolada", en 375 px: ofrece La Arbolada 1 y 2.
- **No verificado:** staging, producción y los nombres de proyectos cargados ahí.

**Encontrado al probar, fuera de este ticket:** el alta indica que alcanza con teléfono o correo, pero la API exige teléfono y rechaza con 422 un lead cargado solo con correo (EVP-176). El ajuste del formulario corresponde a EVP-179, en curso.
