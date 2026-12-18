# EVP-316 — Integrar en `develop` el port de EVP-298 (#264)

Rama `ticket/EVP-316-integrar-evp298-en-develop`, desde `develop`, con merge de `origin/release/evp-298-catalogo-landing` (`9a39d52`). Fecha: 2026-12-18. Autor: Claude (Opus 5.5), a pedido de Mauro Centurión.

## 1. Por qué

Producción (VPS Hostinger) corre `9a39d52`: el catálogo de la landing portado a `main` sin IA (#264). Cuando #264 entre a `main`, `develop` tiene que contenerlo (check EVP-273), y la release de EVP-191 (#246) choca con él en 8 archivos. Esta rama resuelve esos choques una vez, en `develop`.

El PR se abre cuando #264 esté en `main`. Si para entonces `main` cambió, se vuelve a mergear `origin/main` en la rama.

## 2. Resolución

Criterio de EVP-272: donde el port tiene una versión recortada de algo que `develop` ya tiene completo, queda `develop`. Lo que solo trae el port, entra.

| Archivo | Resolución |
|---|---|
| `ProductionCheck.php` | Los chequeos de `develop` más el del port: "Schema: project landing" exige también la fila `2026-10-22.001` en `schema_versions`. |
| `ProductionEnvironmentTest.php` | El de `develop` más la prueba negativa del port: sin `2026-10-22.001`, `--connections` falla. |
| `config/database-contract.php` | `develop` (71 tablas, incluye los forwards de IA y conversaciones). |
| `openapi.yaml` | `develop`. Comparado por rutas y esquemas: el port no agrega nada; solo le falta el rol `ASSISTANT_TESTER`. |
| `ProjectIntakeTest.php`, `ProjectLandingTest.php` | `develop` (el port les sacó las aserciones del asistente). |
| `navigation.ts` | `develop` (íconos del menú de IA). |
| `ProjectWebEditor.tsx` | `develop` más el arreglo del port: "Ver Landing en Vivo" abre `https://bellomojujuy.com.ar/desarrollos` en lugar de `http://localhost:3001/desarrollos`. |

Revisado lo que git combinó solo: en `config/filesystems.php` quedaba el disco `r2` dos veces (lo agregaron las dos ramas, idéntico). Se dejó uno; el archivo queda igual que en `develop`.

Diferencia final con `develop`: el informe de EVP-298, el chequeo y su prueba negativa, y la URL de la landing.

## 3. Verificación

| Chequeo | Resultado |
|---|---|
| Marcadores de conflicto | 0 |
| `git rev-list HEAD..origin/release/evp-298-catalogo-landing` | 0 |
| `npx eslint ProjectWebEditor.tsx` | 0 errores |
| Backend (pint, phpstan, `php artisan test`) | Lo corre el CI `API quality` del PR en MySQL aislado. No se corrió en local: había otro stack `everprop-api` levantado, de otra carpeta y ajeno a esta tarea. |

## 4. Pendientes

- Abrir el PR cuando #264 esté en `main`. Merge: lo hace una persona.
- Después, actualizar #246 con `develop`: los 8 conflictos con #264 desaparecen.
