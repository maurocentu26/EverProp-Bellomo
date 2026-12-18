# EVP-191 — Release de `develop` a `main` (PR 2: IA y conversaciones apagadas)

Rama `release/evp-191-ia-conversaciones-a-main` · base `bd9abea` (EVP-272: `develop` @ `3823f1c` + `main` @ `6d502a6`) · fecha 2026-12-14 · Claude (agente) con Ramiro Ruggeri

## 1. Qué pedía el ticket

Llevar a producción el sistema completo de `develop`. Incluye el módulo de IA y conversaciones: bandeja, conocimiento, solicitudes de visita y asistente. Sale apagado por variables, como autorizó producto el 2026-12-14 (PR 1, #231, ya en `develop`).

El PR tiene que traer:

- el ensayo con un esquema igual al de producción y los forwards aplicados de a uno;
- el plan de forwards: orden, qué bloquea cada uno y cómo se vuelve atrás.

## 2. Qué trae la release

- 666 commits que `main` no tiene: 819 archivos, +95.443 / −2.719. `main` no tiene nada que falte acá: `git rev-list HEAD..origin/main` = 0.
- Sale de la rama de EVP-272 (PR #245, CI en verde, sin mergear), que integra `main` en `develop`.
  - **Cuando #245 entre a `develop`**, mergear `origin/develop` en esta rama antes del merge a `main`. No se esperan cambios de contenido.
  - Hasta entonces, el PR a `main` incluye cambios que todavía no se revisaron en `develop`.
- **2026-12-17:** se mergeó `origin/develop` @ `c0e5c5b` (lo que staging ya desplegó). Suma EVP-257 (leads compactos en Mi Día y Mis Leads mobile, etapa por inmueble) y EVP-L02 (videos de landing y sync de multimedia desde R2, `composer.lock` sin CVEs). Sin conflictos ni forwards nuevos. Panel: tsc y lint sin errores, build OK, `node --test` 299 pasan y 5 fallan igual que en `develop`. Backend: CI del PR.
- **2026-12-17 (2):** el CI de la API falló por GHSA-jxpx-53gf-mvvw (Guzzle < 7.19.1, publicado ese día). Se corrigió con EVP-299: hotfix a `main` (#261, desplegado en producción), #260 a `develop` y `main` en `develop` (#262). Se mergeó `origin/develop` @ `2e1fa0f` en esta rama: `composer audit` sin advisories y `main`/`develop` con el mismo `composer.lock`.
- **2026-12-18:** producción pasó al VPS Hostinger (EVP-300) y corre EVP-298 (#264, ya en `main`). Railway quedó con el deploy automático apagado. Se mergeó `origin/develop` @ `9696551` en esta rama: trae #264 (vía EVP-316, #273, sin los 8 conflictos) y el kit `deploy/vps/` (#271). En producción ya están `2026-10-22.001` y `2026-11-26.003`: faltan 15 forwards. El deploy se hace con `deploy/vps/deploy.ps1`; la lista de pasos para el VPS reemplaza la de Railway de §5 y §6.
- Sin código nuevo. Esta rama solo suma este informe y dos punteros de documentación: en el informe del PR 1 y en `go-live.md`.
- `check-pr-policy.mjs` desde `develop` (`BASE=main HEAD=release/evp-191-ia-conversaciones-a-main`): `OK`.

### Flags apagados por defecto

Se verificó en el código. `docker/production/environment.example` los trae todos en `false` o `disabled`, menos `META_INSTAGRAM_ONBOARDING_ENABLED`, que no figura (solo está en `.env.example`): hay que declararlo a mano en Railway.

| Variable | Default en código | Efecto apagado |
|---|---|---|
| `CONVERSATIONS_AI_ENABLED` | `false` | el asistente no responde |
| `CONVERSATIONS_COPILOT_ENABLED` | `false` | sin borradores de IA |
| `AGENT_LLM_PROVIDER` | `disabled` | ninguna llamada facturable a un LLM |
| `META_SEND_ENABLED` | `false` | no sale nada hacia Meta |
| `META_ONBOARDING_ENABLED` / `META_MESSENGER_ONBOARDING_ENABLED` / `META_INSTAGRAM_ONBOARDING_ENABLED` | `false` | no se puede conectar WhatsApp, Messenger ni Instagram |

Conviene declararlos igual, en `false` o `disabled`, en las variables de Railway del api, del worker y del scheduler. Así no dependen del default.

## 3. Ensayo local (2026-12-14, Mac, Docker, MySQL 8.4)

### 3.1 Esquema de partida

- Stack aislado `everprop-api-rel191` (puerto 18095), levantado desde `main` @ `6d502a6`.
  - `import-schema.sh`: baseline más los 20 archivos forward de `main` (19 versiones, porque `2026-10-07.001` está dos veces), hasta `2026-12-09.001`. Quedan 13 filas en `schema_versions`: algunos forwards viejos no se registran.
  - `schema:verify` de `main`: PASS en `bellomo_crm` y `bellomo_crm_test`.
- Es "igual a producción" **si producción aplicó todos los forwards de `main`**. Dos cosas no se pueden ver desde acá:
  - las FKs extra de `2026-09-15.002`;
  - el volumen real de datos.
  
  Por eso el paso 1 del plan corre los chequeos contra el restore del backup.

### 3.2 Datos sintéticos

Sin datos reales, para ejercitar los forwards que tocan datos:

- tenant `bellomo`:
  - proyectos `Loteo San Pablo 1` (`legacy_id` 70) y `Loteo San Pablo 2` (73), con 2 unidades cada uno;
  - otro proyecto (`Edificio Synthetic`);
  - un lead con `lead_properties` hacia una unidad de San Pablo 2;
  - dos usuarios con `user_inventory_scopes` sobre los dos proyectos, con permisos distintos para probar la combinación;
  - `project_intakes` en los dos proyectos y `project_intake_units` en San Pablo 2.
- tenant `synthetic-otro`: un `Loteo San Pablo 2` con `legacy_id` 73, que no tiene que cambiar.

### 3.3 Chequeos previos

Son los de `go-live.md`, en solo lectura:

- transacciones largas: 0;
- sticky routing presente;
- `conversations`: 0;
- WhatsApp duplicado entre tenants: 0;
- `jobs` y `failed_jobs` presentes;
- `TOTAL_ROW_VERSIONS` de `integration_connections`: 0.

### 3.4 Aplicación

Un archivo por vez, en el orden de §4, en las dos bases:

- `SET SESSION lock_wait_timeout = 10;` antes de cada archivo;
- cliente `mysql` **en modo batch** (`mysql <base> < archivo`), sin `--force`, controlando el código de salida de cada uno. Ver en §4 por qué no `source` interactivo.

Resultados:

- Los 17 dieron `rc=0`, con entre 0,08 y 0,28 s cada uno. **Los tiempos no sirven para producción**: hay 6 unidades.
- **Re-ejecución:** se corrieron los 17 otra vez sobre `bellomo_crm`, sin errores y con los datos idénticos. Se comparó una foto antes y después de `schema_versions`, proyectos, `lead_interests`, scopes, `audit_logs` e intakes.

### 3.5 Resultado de los forwards de datos

| Qué se verificó | Resultado |
|---|---|
| `schema_versions` | las 17 versiones registradas, sin faltantes |
| Proyecto canónico (id de San Pablo 1) | renombrado `Loteo San Pablo`, `total_units` 4 |
| San Pablo 2 de `bellomo` | soft-delete (`deleted_at`) |
| San Pablo 2 de `synthetic-otro` | intacto: mismo nombre, sin borrar y con su unidad |
| Unidades | las 4 de San Pablo 1 y 2 quedaron en el canónico; el otro proyecto no cambió |
| `lead_interests` (backfill de 11-21.001 + reasignación de 11-26.003) | 1 fila: el lead apunta al canónico con su unidad original |
| `user_inventory_scopes` | un scope por usuario en el canónico: el usuario que tenía los dos quedó con uno y `can_edit` combinado; el que tenía solo San Pablo 2 pasó al canónico con sus permisos |
| `project_intakes` / `project_intake_units` | `uq_project_intakes_project` admite uno por proyecto: como el canónico ya tenía, el intake de San Pablo 2 **se borra** (`DELETE`); las `project_intake_units` pasan al canónico |
| `audit_logs` | `PROJECT_UNIFIED` y `PROJECT_MERGED_INTO_CANONICAL` con `forward` `2026-11-26.003` |

### 3.6 Código de la release sobre el esquema nuevo

- **`schema:verify`:** PASS en las dos bases. Da 71 tablas, 65 de tenant, 159 FKs, 2 procedures y 3 vistas, igual que una instalación limpia de `develop`.
- **`everprop:production-check --connections`:** los 27 chequeos `Schema:` dan OK, más `Trusted proxies not a wildcard`. Entre los de esquema están `Loteo San Pablo unified` y `project assistant financing`.
  - Los FAIL son de configuración local y en producción tienen que dar OK: `APP_ENV`, HTTPS, sesiones seguras, hosts de tenant y orígenes HTTPS.
- **`php artisan test`:** 1394 passed, 2 skipped, 0 failed (9426 aserciones), sobre `bellomo_crm_test` migrada con los 17 forwards. No es una base limpia.
- **Hallazgo:** con la imagen PHP construida desde el Dockerfile de `main`, falla `BackupDatabaseTest`.
  - Causa: `mysqldump: not found`. La release agrega `COPY --from=mysql:8.4 /usr/bin/mysqldump` al Dockerfile (EVP-92).
  - Con la imagen reconstruida pasa todo.
  - En Railway (`builder: DOCKERFILE`) la imagen se reconstruye en cada deploy, así que no hace falta nada extra. Pero **no hay que reutilizar una imagen vieja**.
- **Comandos programados:** se corrió cada uno una vez sobre los datos sintéticos.
  - Nuevos: `conversations:reconcile`, `leads:follow-up-alerts`, `portfolio:alerts`, `integrations:refresh-tokens` y `outbox:prune`. Todos OK, con 0 envíos.
  - Modificado: `collections:notify`. Ya estaba en `main`; ahora avisa una vez por etapa y manda web push. OK, con 0 envíos.
  - `collections:notify-upcoming` (también cambió, §5.1) no se corrió en el ensayo. Lo cubre `CollectionEmailTest` de la suite, que pasa.
  - `outbound_jobs` y `messages` siguen en 0.
  - `backup:database` sin bucket: `BACKUP_BUCKET is not configured; nothing was dumped.`
- **Navegador:** panel (árbol `bd9abea`, `NEXT_PUBLIC_DATA_MODE=api`) contra esta API, con un administrador sintético (`@e2e.invalid`).
  - Login OK.
  - Mi Día muestra el lead sintético con `Loteo San Pablo · SP2 Lote 1`. Prueba de punta a punta que la unificación y el backfill quedaron bien.
  - Proyectos lista solo `Loteo San Pablo` y `Edificio Synthetic`.
  - Conversaciones, Conocimiento IA y Solicitudes de visita cargan vacías. Cobranzas carga.
  - Configuración muestra WhatsApp, Instagram y Messenger con "todavía no está habilitada en este entorno".
  - `GET /api/v1/admin/conversations-ai`: `mode: DISABLED`, `ai_available: false`, `copilot_available: false` y los 4 canales en `DISABLED`.
- **Gate de frontend:** es el mismo árbol que EVP-272 (`bd9abea`), ver su informe §4.
  - tsc 0 errores; lint 0 errores (133 warnings); build OK.
  - `node --test` 286/292. Las 6 fallas ya estaban en `develop` @ `3823f1c`.

### 3.7 Vuelta atrás probada

Se volvió el código del stack a `main` @ `6d502a6`, con el esquema ya migrado:

- `production-check --connections`: los 14 chequeos `Schema:` de `main` dan OK. El contenedor arranca.
- `php artisan test` de `main`: 221 passed, 1 failed.
  - La falla es `SchemaContractVerifierTest`: cuenta tablas y FKs (56/51/121 contra 71/65/159).
  - `schema:verify` de `main` da FAIL por la misma razón.
  - Ninguno de los dos corre en el arranque (`entrypoint.sh` corre `production-check`), así que no impiden el rollback.
- El procedure nuevo `sp_create_or_get_open_lead` (12-09.002) es compatible con el código de `main`: pasan sus tests de alta de leads.

## 4. Plan de forwards para producción

**Regla de `go-live.md`:** el SQL no se aplica solo y va **antes** del merge.

- `production-check` corta el arranque si falta casi cualquiera de los 17 forwards.
  - No detecta tres: `2026-09-30.002` y `2026-10-15.001` (índices) y `2026-10-02.001` (columna del token). Para esos, el único control son las 17 versiones en `schema_versions` (§4.2).
  - Solo el api tiene healthcheck (`/readyz` en `railway.json`): ahí Railway mantiene el deploy anterior. El worker y el scheduler no tienen healthcheck y reinician con `ALWAYS`. No hay que contar con que conserven el deploy anterior.
- Ventana de bajo tráfico, sin importación de inventario corriendo.
- Arrancar después del minuto :05. Mientras se aplican los forwards corre el scheduler de `main`, que a las :00 lanza `collections:notify` y `collections:notify-upcoming`. Este último escribe en `collection_email_attempts`, que el forward 8 copia. `leads:follow-up-alerts` y `portfolio:alerts` recién corren después del deploy.
- Usuario de migraciones, un archivo por vez, **siempre en modo batch**, que corta en el primer error. Con `mysql --init-command='SET SESSION lock_wait_timeout=10' <base> < everprop-api/database/schema/forward/<archivo>.sql`, sin `--force`, confirmar el código de salida 0 antes de pasar al siguiente.
- **No usar `source` desde una sesión interactiva de `mysql`.** Ahí el cliente muestra el error y sigue con la sentencia siguiente, con o sin `--force`.
  - En `2026-11-26.003`, un `1205` en un `UPDATE` dejaría correr el resto hasta el `COMMIT`. La unificación quedaría a medias (San Pablo 2 con `deleted_at` y unidades sin mover) y la versión registrada. Una re-ejecución ya no lo arregla.
  - En `2026-11-26.002`, registraría la versión sin el CHECK.
  - En batch, si `2026-11-26.003` corta dentro de la transacción, el cliente sale, la conexión se cierra y MySQL hace rollback. Se corrige la causa y se re-ejecuta el archivo.
- Nunca con un glob `forward/*.sql`.

| # | Forward | Qué hace | Lock / algoritmo | Qué bloquea mientras corre | Si falla / vuelta atrás |
|---|---|---|---|---|---|
| 1 | `2026-09-29.002_conversation_runtime` | 4 tablas nuevas; `ALTER` con guarda en `conversations`, `messages` (×2), `outbound_jobs` (×2) y `channel_accounts` | `COPY` en las 4 tablas alteradas: FKs nuevas en `conversations`, `messages` y `outbound_jobs`; CHECK nuevo o cambiado en esas tres; columna generada `STORED` en `channel_accounts`. Lock breve de metadatos sobre los padres de las FKs nuevas: `users`, `channel_accounts`, `messages`, `conversations` y `tenants` | escrituras en esas tablas (en `main` casi vacías); el riesgo es esperar un lock | DDL atómico: corregir la causa (`1205` lock → reintentar; `1062` → chequeo de WhatsApp) y re-ejecutar el mismo archivo |
| 2 | `2026-09-29.003_agent_runtime` | tablas `knowledge_documents`, `knowledge_chunks` (FULLTEXT), `tool_executions`, `visit_requests`; columnas y FK en `chatbot_runs` | `COPY` de `chatbot_runs` (FK nueva) y su índice `INPLACE`. Las 4 tablas nuevas toman lock breve de metadatos sobre sus padres: `tenants`, `projects`, `users`, `conversations`, `chatbot_runs`, `contacts`, `properties` y `visits` | escrituras en `chatbot_runs`; el riesgo es esperar el lock de `properties`, `contacts` o `users` detrás de una transacción larga | re-ejecutar |
| 3 | `2026-09-30.002_conversation_sweep_index` | índice en `conversations` | `INPLACE, LOCK=NONE` | nada | re-ejecutar |
| 4 | `2026-10-02.001_integration_token_ciphertext` | columna nullable en `integration_connections` | `INSTANT` (lock de metadatos breve) | nada; antes: `TOTAL_ROW_VERSIONS` < 64 | con `ER_INNODB_MAX_ROW_VERSION`, re-ejecutar el archivo vuelve a fallar (fija `INSTANT`): correr a mano el `ALTER` con `ALGORITHM=INPLACE` (tabla chica) y después el archivo, que saltea el `ALTER` y registra la versión |
| 5 | `2026-10-11.001_web_push_out_of_hours` | columnas en `web_push_subscriptions` | `INSTANT` | nada | re-ejecutar |
| 6 | `2026-10-15.001_chatbot_runs_tenant_started` | índice en `chatbot_runs` | `INPLACE, LOCK=NONE` | nada | re-ejecutar |
| 7 | `2026-10-20.001_lead_follow_up_alerts` | 2 columnas en `users` + tabla `lead_follow_up_alerts` | `INSTANT` + `CREATE` con FK a `leads` y `users` (lock breve) | nada; el riesgo es esperar el lock de `leads` o `users` | re-ejecutar |
| 8 | `2026-10-21.001_collection_email_sequence` | CHECK de `kind`, columna generada `STORED` y unique en `collection_email_attempts` | `COPY` de `collection_email_attempts` (CHECK + columna `STORED`); el unique, `INPLACE, LOCK=NONE` | registro de emails de cobranza (tabla chica, con filas de EVP-32) | re-ejecutar |
| 9 | `2026-10-22.001_project_landing` | tablas `project_landing` y `project_landing_assets` | `CREATE` con FK a `projects` (lock breve) | nada | re-ejecutar |
| 10 | `2026-11-21.001_lead_interests` | tabla `lead_interests` + **backfill** desde `lead_properties` | `CREATE` con FK a `leads`, `projects`, `properties` y `tenants` (lock breve) + `INSERT … SELECT` | cambios en `lead_properties` y en las `properties` vinculadas a un lead mientras copia (segundos): en `REPEATABLE READ` el `INSERT … SELECT` toma locks compartidos sobre las filas que lee | re-ejecutable (sin duplicados); la tabla no la lee el código de `main` |
| 11 | `2026-11-25.001_residential_property_details` | 9 columnas de vivienda y 3 CHECK en `properties`; no agrega índices | **`ALGORITHM=COPY`**: la tabla ya tiene el FULLTEXT `ft_properties_asset_picker` y el forward suma CHECKs, así que no puede ser `INSTANT` | **escrituras en `properties`**: edición de inventario, precios e importaciones. Las lecturas siguen. Referencia: ~3,6 s cada 50.000 filas | re-ejecutar; aplicarlo con el inventario quieto |
| 12 | `2026-11-26.001_assistant_test_sessions` | 2 tablas nuevas | `CREATE` con FK a `conversations`, `users` y `tenants` (lock breve) | nada | re-ejecutar |
| 13 | `2026-11-26.002_assistant_tester_role` | CHECK de `users.role_code` suma `ASSISTANT_TESTER` | `COPY` de `users` (tabla chica) | escrituras en `users` (segundos) | completo es re-ejecutable (probado). Pero el `DROP CHECK` no tiene guarda: si corta entre el `DROP` y el `ADD` (p. ej. `1205`), re-ejecutar el archivo falla en el `DROP` con `3821` (`Check constraint 'ck_users_role' is not found in the table`). En ese caso, correr a mano solo el `ADD CONSTRAINT` y el `INSERT` en `schema_versions` del mismo archivo |
| 14 | `2026-11-26.003_unify_loteo_san_pablo` | **datos**: une San Pablo 1 y 2 de `bellomo` y `bellomito-staging` (ver §5) | transacción; `UPDATE` en 9 tablas; `DELETE` del intake duplicado, de los scopes de San Pablo 2 de usuarios que ya tenían el canónico (los permisos se suman con `GREATEST`) y de landing y assets duplicados | filas de esos proyectos mientras corre | **sin vuelta atrás sin backup**: `audit_logs` guarda del canónico el nombre y `total_units`, y del duplicado el nombre, `legacy_id` y `deleted_at`. No guarda cada fila movida ni los scopes, assets o landing borrados |
| 15 | `2026-12-09.002_discarded_lead_round_robin` | reemplaza `sp_create_or_get_open_lead` (`DROP` + `CREATE`) | lock de metadatos del procedure | **altas de leads en el instante entre DROP y CREATE** (milisegundos): el formulario web responde error y el cliente reintenta | re-ejecutar; el de `main` está en `2026-09-29.001` si hiciera falta, pero el código de `main` funciona con el nuevo (§3.7) |
| 16 | `2026-12-09.003_lead_portfolio_alerts` | tabla `lead_portfolio_alerts` | `CREATE` con FK a `leads`, `users` y `tenants` (lock breve) | nada | re-ejecutar |
| 17 | `2026-12-13.001_project_assistant_financing` | columnas en `projects` y `knowledge_documents` | `INSTANT` | nada | re-ejecutar |

`2026-09-30.001_queue_tables` ya está en `main`: entre `main` y `develop` solo cambian comentarios. No se vuelve a aplicar.

### 4.1 Chequeos previos en producción

Todos son de solo lectura. Correrlos primero contra el restore de EVP-187 y después en producción:

1. Los 7 chequeos de `go-live.md` (Fase 1, "Aplicar el SQL"). `conversations` y `channel_accounts` de WhatsApp tienen que dar 0.
2. Versiones aplicadas: `SELECT version FROM schema_versions ORDER BY version;`.
   - Tiene que terminar en `2026-12-09.001` y no traer ninguna de las 17.
   - Si ya hay alguna, saltear ese archivo: todos son re-ejecutables, pero no hace falta repetirlos.
3. Volumen para estimar las ventanas:
   ```sql
   SELECT table_name, table_rows FROM information_schema.tables
   WHERE table_schema = DATABASE()
     AND table_name IN ('properties','users','chatbot_runs','collection_email_attempts','lead_properties','messages','outbound_jobs');
   ```
4. Lo que va a tocar la unificación: `SELECT p.id, t.slug, p.name, p.legacy_id, p.deleted_at, (SELECT COUNT(*) FROM properties x WHERE x.project_id = p.id) unidades FROM projects p JOIN tenants t ON t.id = p.tenant_id WHERE t.slug IN ('bellomo','bellomito-staging') AND (p.legacy_id IN (70,73) OR p.name LIKE '%SAN PABLO%');`. Sumar `SELECT project_id, COUNT(*) FROM project_intakes WHERE project_id IN (<ids de arriba>) GROUP BY 1;` (si los dos tienen intake, se borra el de San Pablo 2). Anotar el resultado en el ticket antes de aplicar.
5. `SHOW GRANTS` del usuario de migraciones. Lo práctico es darlos a nivel de base (`<base>.*`): los forwards crean 15 tablas y tocan muchas otras. Hacen falta `SELECT`, `INSERT`, `UPDATE`, `DELETE`, `CREATE`, `ALTER`, `INDEX`, `REFERENCES`, `CREATE TEMPORARY TABLES`, `CREATE ROUTINE` y `ALTER ROUTINE`.
   - `ALTER TABLE` pide `ALTER`, `CREATE` e `INSERT` sobre cada tabla que altera. Con `INSERT` solo sobre `schema_versions`, el primer `ALTER` de `2026-09-29.002` falla con `1142`.
   - `2026-11-21.001` hace `INSERT … SELECT` desde `lead_properties` y `properties`.
   - `2026-11-26.003` crea una tabla temporal, inserta en `audit_logs` y hace `UPDATE` y `DELETE` sobre los datos de los proyectos.
   - `2026-12-09.002` necesita `ALTER ROUTINE` para el `DROP PROCEDURE` y `CREATE ROUTINE` para el `CREATE`. Si falta solo `CREATE ROUTINE`, el `DROP` pasa, el `CREATE` falla y las altas de leads quedan sin procedure hasta re-ejecutar.
   - `DROP` no hace falta.
6. `SHOW GRANTS` del usuario de la app, el que usan el api, el worker y el scheduler:
   - si los permisos son por base (`<base>.*`), las 15 tablas nuevas quedan cubiertas;
   - si son por tabla, otorgar `SELECT, INSERT, UPDATE, DELETE` sobre cada tabla nueva después de aplicar los forwards, como en EVP-241;
   - si `EXECUTE` sobre `sp_create_or_get_open_lead` está dado a nivel de rutina, volver a darlo apenas termina `2026-12-09.002`. Con `automatic_sp_privileges=ON` (el default), el `DROP PROCEDURE` borra los permisos de esa rutina para todos los usuarios, y las altas de leads fallan con `1370`.

### 4.2 Chequeos posteriores

- Las 17 versiones en `schema_versions`.
- `everprop:schema:verify` contra el valor que dio el restore. En una instalación limpia da 71/65/159; producción puede tener FKs extra de `2026-09-15.002`.
- La unificación: un único `Loteo San Pablo` activo en `bellomo`, San Pablo 2 con `deleted_at`, las unidades sumadas en el canónico y las 2 filas en `audit_logs`.
- `lead_interests`, apenas termina el forward 10: `SELECT COUNT(*) FROM lead_properties lp WHERE NOT EXISTS (SELECT 1 FROM lead_interests li WHERE li.tenant_id = lp.tenant_id AND li.lead_id = lp.lead_id AND li.property_id = lp.property_id);` tiene que dar 0.
  - El backfill crea una fila por lead y unidad, no por proyecto.
  - Más tarde puede dar más de 0 sin que sea un error: tanto el código de `main` como el de la release crean vínculos en `lead_properties` sin ficha en `lead_interests`.
- Después del merge: `everprop:production-check --connections` todo OK en el api, el worker y el scheduler.

### 4.3 Vuelta atrás

- **App:** redeployar en Railway el commit anterior de `main` (`6d502a6`). El esquema queda, porque es compatible hacia atrás (§3.7).
  - No se probó un caso: el código viejo leyendo datos que el nuevo escribió después del deploy, por ejemplo usuarios con rol `ASSISTANT_TESTER`.
- **IA:** sale apagada. Si después se enciende, el rollback por cliente es el de `go-live.md` (EVP-L01), sin redeploy.
- **Esquema:** no hay migraciones hacia atrás. Si un forward falla a mitad (en modo batch), se corrige la causa y se re-ejecuta **el mismo archivo**, con dos excepciones:
  - `2026-11-26.002` (13): si cortó entre el `DROP CHECK` y el `ADD`, correr a mano solo el `ADD CONSTRAINT` y el `INSERT` en `schema_versions`.
  - `2026-10-02.001` (4): con `ER_INNODB_MAX_ROW_VERSION`, correr a mano el `ALTER` con `ALGORITHM=INPLACE` y después re-ejecutar el archivo.
- **Datos:** solo la unificación (14) no se puede deshacer en caliente. Restaurar el backup completo es el último recurso y pierde lo escrito desde el dump.

## 5. Cambios que se ven y decisiones antes del merge

El mensaje al equipo decía "para el cliente no cambia nada". Es cierto para la IA y Meta, pero la release trae tres cambios que se ven:

1. **Emails de cobranza a los compradores (EVP-53): decidido, salen.**
   - Es el modelo Ecogas que Ramiro aprobó con Bellomo el 2026-10-21 (`EVP-53-cobranzas-ecogas-fase1.md`). Llega a producción con esta release.
   - Hoy `main` manda solo `UPCOMING` ("tu cuota está por vencer").
   - Con la release, `collections:notify-upcoming` también manda, solo:
     - `DUE_TODAY`;
     - `PAST_DUE`: cuotas con 3 a 10 días de atraso (`COLLECTIONS_PAST_DUE_DAYS` y `COLLECTIONS_PAST_DUE_MAX_DAYS`).
   - La deuda de más de 10 días no recibe nada automático; eso sigue en manos de una persona (`collections:email`).
   - Sale si producción tiene `COLLECTIONS_MAIL_ENABLED=true` (EVP-32), un tenant y datos de pago configurados. Revisar esa configuración en el deploy.
   - El tope de 200 (`COLLECTIONS_MAIL_MAX_PER_RUN`) es uno solo por corrida para los tres tipos. Se procesan en este orden: `DUE_TODAY`, `PAST_DUE` y `UPCOMING`. Si hay muchas cuotas vencidas, los tipos nuevos usan el cupo primero y el `UPCOMING` de hoy pasa a la corrida siguiente, una hora después.
2. **Loteo San Pablo (EVP-214).**
   - San Pablo 1 y 2 pasan a ser un solo proyecto "Loteo San Pablo" en el panel y en todo lo que lea `projects`.
   - Toca datos reales de Bellomo y no se deshace sin backup: confirmar con Bellomo que lo quieren ahora.
3. **Panel del equipo de Bellomo.**
   - Aparecen menús nuevos:
     - Conversaciones y Solicitudes de visita, también para asesores;
     - Conocimiento IA y Web (editor de la landing de proyectos, EVP-55), en el menú de administración;
     - Probar asistente, para `TENANT_ADMIN` y `SUPER_ADMIN`.
   - También alertas de seguimiento y de cartera cada hora, en el panel y por web push si hay VAPID configurado.
   - Cambian las alertas de cobranzas (`collections:notify`, cada hora):
     - la campana avisa una vez por cuota y etapa (vence hoy, en mora), no todos los días;
     - con VAPID también mandan web push, solo para cuotas que vencen hoy o vencieron en los últimos 10 días.
   - Son internas, pero el equipo las va a notar: conviene avisarles.

## 6. Accesos de producción por verificar antes del despliegue

Una prueba local no valida producción. Antes del merge falta:

- [ ] **EVP-187**: backup con `--routines` y restore probado en un MySQL 8.4 aparte. Anotar `MAX(applied_at)` y conteos.
- [ ] Los 17 forwards contra `schema_versions` (§4), aplicados antes del merge y con autorización expresa (X04).
- [ ] Permisos del usuario de migraciones y del usuario de la app (§4.1, ítems 5 y 6).
- [ ] `TRUSTED_PROXIES`: **no puede ser `*`**. Con `*` el contenedor no arranca (check nuevo de EVP-132). En Railway: `REMOTE_ADDR`.
- [ ] La misma `APP_KEY` y la misma `QUEUE_CONNECTION` en el api, el worker y el scheduler.
  - El worker ahora consume las colas `webhooks,outbound,agent,default` (`QUEUE_WORKER_QUEUES`, opcional).
- [ ] Flags de §2 declarados explícitamente. `USAGE_GLOBAL_CAP_MICROS` en el valor aprobado.
- [ ] Backup diario en la app (EVP-92), a las 06:00 UTC:
  - Opción 1: `BACKUP_*` en el scheduler, con un bucket R2 propio (Bucket Lock y un token *Object Read & Write* limitado a ese bucket, según `docs/backup-restore.md`).
    - El usuario de MySQL de la app necesita `GRANT SHOW_ROUTINE ON *.*`. En Railway se da a mano como root: `docker/mysql/init/10-create-users.sh` solo corre en el MySQL del `compose.yaml` local.
    - Si ese usuario es solo DML/`EXECUTE`, como piden `docs/security.md` y `docs/railway-backend.md`, `mysqldump` también necesita `SHOW VIEW` (hay 3 vistas) y `EVENT` (por `--events`) sobre la base.
    - Confirmarlo con `SHOW GRANTS` y con el primer dump a mano (paso 7 de `docs/backup-restore.md`).
  - Opción 2: aceptar que, sin bucket, el comando falle todos los días en el log del scheduler.
- [ ] Dominios definitivos, CORS (incluido R2), `tenant_domains`, Sanctum y cookies del panel y la API.
- [ ] Credenciales y permisos de proveedores. Meta queda sin configurar mientras los flags estén apagados.
- [ ] Base de datos y storage del entorno.
- [ ] Después del deploy: probar en el navegador de producción con una cuenta real de Bellomo:
  - login, leads, inventario (San Pablo unificado), cobranzas;
  - Conversaciones vacía;
  - Configuración con la IA apagada y sin conexión a Meta.
- [ ] Después del merge a `main`: mergear `main` en `develop` (lo va a vigilar EVP-273).

Merge, deploy y SQL de producción requieren autorización expresa de Mauro o Ramiro en el momento.

## 7. Qué no se verificó

- El estado real de producción: forwards aplicados, FKs extra y volumen de `properties` para estimar la ventana del forward 11.
- El tiempo de los `COPY` con datos reales.
- Railway: el build de la imagen nueva y el arranque con `production-check` en producción.
- Los permisos reales de los usuarios de MySQL de producción (§4.1, ítems 5 y 6). En el ensayo se aplicó como root.
- `collections:notify-upcoming` sobre datos con cuotas: solo lo cubren los tests de la suite.
- El panel desplegado en Vercel contra la API de producción.
