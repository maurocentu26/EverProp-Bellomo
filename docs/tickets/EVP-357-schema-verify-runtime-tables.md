# EVP-357 — schema:verify: aceptar cache/cache_locks/sessions sobrantes cuando su driver no es database

Rama `ticket/EVP-357-schema-verify-runtime-tables` desde `develop` (`69803b27`) · hotfix a `main` propuesto con el mismo cambio · 26 de diciembre de 2026 · Claude Code con Mauro Centurión

## 1. Qué pedía el ticket
El deploy a producción del hotfix de EVP-355 (#316, run 52005553044) falló en `deploy/vps/remote-deploy.sh:177`, que corre `php artisan everprop:schema:verify`, y volvió a `bb58490`. [EVP-357](https://eversys.atlassian.net/browse/EVP-357)

La causa:
- El 23/12, producción pasó de `CACHE_STORE=database` a `redis`. Es obligatorio para el state OAuth de Meta (`MessengerOnboarding.php:42`, `InstagramOnboarding.php:32`).
- Las tablas `cache` y `cache_locks` quedaron en la base.
- El verificador solo las esperaba con el driver `database`, así que `tables` (75 contra 73) y `global_tables` fallaban.
- Hasta corregirlo, todo deploy a producción falla, y producción sigue sin el `composer.lock` de EVP-355.

Criterios:
- Una tabla de runtime se exige cuando su driver es `database`, y se acepta si existe con otro driver.
- Cualquier otra tabla global no declarada sigue fallando.
- Hay pruebas y documentación.

Fuera de alcance: borrar las tablas en producción, cambiar drivers de cualquier entorno y tocar `remote-deploy.sh`.

## 2. Qué se implementó
- [SchemaContractVerifier.php](../../everprop-api/app/Domain/Shared/Infrastructure/Database/SchemaContractVerifier.php): las tablas de `runtime_tables` cuentan como esperadas si su driver es `database` o si ya están entre las tablas globales de la base. Para eso, la lista de globales se calcula antes que las tablas de runtime. El resto del verificador no cambia. Es el mismo criterio que ya se usaba con las FKs de inventario: exigidas en un caso, aceptadas si existen en el otro.
- [SchemaContractVerifierTest.php](../../everprop-api/tests/Feature/SchemaContractVerifierTest.php): dos pruebas nuevas.
  - Una tabla de runtime sobrante con otro driver pasa, y las ausentes no se esperan.
  - Una tabla global no declarada sigue fallando.

  Una DDL dentro del test haría commit de la transacción de `DatabaseTransactions`. Por eso la tabla existente `notifications` se declara en la config como tabla de runtime y hace de sobrante. La prueba de EVP-183 sigue cubriendo que el driver `database` exige las tablas.
- [docs/database-contract.md](../../everprop-api/docs/database-contract.md): se documenta el caso del sobrante.

No hay cambios de esquema, forwards, variables ni configuración de entornos.

## 3. Por qué esta solución
- Es la única salida que no toca producción. Volver a `CACHE_STORE=database` rompe el onboarding de Meta, y borrar las tablas va contra la regla de cambios aditivos.
- La verificación sigue siendo estricta: una tabla de runtime ausente con su driver en `database` falla, y una global desconocida también.
- Límite conocido: si alguien crea a mano una tabla llamada `cache`, `cache_locks` o `sessions`, sin columnas de tenant, se acepta. Son nombres reservados de Laravel, así que el riesgo es bajo.

## 4. Cómo se verificó
Entorno: instancia aislada `everprop-evp355` (PHP 8.4, MySQL 8.4, Redis), con el esquema importado desde cero y el lock de `develop` (`d45f9984`).

- Pruebas puntuales (`SchemaContractVerifierTest`, `CollectionSchemaTest`, `ProductionEnvironmentTest`): 13 pasan, con 116 aserciones.
- Mutación: con el cambio revertido, la prueba nueva del sobrante falla. Con el cambio, pasa.
- De punta a punta, sobre la base sintética del stack (no la de test):
  - Con `cache`, `cache_locks` y `sessions` creadas, `CACHE_STORE=redis` y `SESSION_DRIVER=database`, que es el caso de producción, `everprop:schema:verify` da 75/75 y «EverProp schema contract verified».
  - Con `CACHE_STORE=database` y sin `cache_locks`, falla (74 contra 75).
  - Después se borraron las tres tablas de esa base sintética, y la verificación con la configuración por defecto vuelve a pasar.
- `pint --test`: PASS, 403 archivos. `phpstan --memory-limit=1G`: `[OK] No errors`.
- `php artisan test --no-coverage`: 1534 pruebas pasan, con 12489 aserciones y 2 omitidas (las mismas de antes), en 502 s.
- No se probó contra la base de producción.
- Revisión: el cambio no toca queries tenant-scoped, IA ni forwards. Corresponde una revisión de reconciliación de esquema (`schema-migration-guardian`), pero ese agente no estaba disponible en esta sesión. Queda para la revisión humana del PR.

## 5. Pendientes y riesgos
- Hay que integrar este cambio a `develop` y el hotfix a `main` (`hotfix/evp-357-schema-verify-runtime-tables`). Después, con autorización, se reintenta el deploy a producción y se verifica que quede en la versión nueva con el lock de EVP-355 y que el panel también se active.
- Antes del deploy hay que revisar, como siempre, los forwards (`schema_versions`), los dominios, CORS/R2, los hosts/Sanctum/cookies, los proveedores, la base y el storage. Este cambio no agrega ninguno de esos.
- `bellomito-staging` tiene la misma deriva histórica (EVP-62). Con este cambio también deja de fallar ahí si su caché no usa `database`.
