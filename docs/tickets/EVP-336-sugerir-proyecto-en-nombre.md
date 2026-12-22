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
