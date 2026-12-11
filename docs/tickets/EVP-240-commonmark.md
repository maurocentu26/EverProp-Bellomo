# EVP-240 — Actualizar `league/commonmark` por advisories (composer audit falla en CI)

Rama `ticket/EVP-240-commonmark` · 2026-12-10 · Claude Code / Mauro Centurión

## 1. Qué pedía el ticket

El job `verify` (`API quality`) ejecuta `composer audit --locked`. Desde el 2026-12-10 21:17 falla en `develop` (`7515428`, `c7da443`, `05508fb`) y en los PR abiertos contra `develop` (por ejemplo #210, `EVP-232`). La corrida de las 21:16 había pasado con el mismo lock: la causa son advisories recién incorporadas a la base de auditoría, no un cambio de código.

Paquete afectado: `league/commonmark` `2.10.3`, con 3 advisories:

- `PKSA-2bmm-q557-5vc9` (medium): expresiones regulares ineficientes que permiten denegación de servicio. Afecta `<=2.10.8`.
- `PKSA-r8hh-2rbv-9n38` (medium): backtracking excesivo al parsear la lista de atributos de `AttributesExtension`. Afecta `>=2.0.0,<2.10.8`.
- `PKSA-m1cp-gj4q-vmzp` (low): `max_delimiters_per_line` cuenta de menos las secuencias largas de delimitadores. Afecta `>=2.6.0,<2.10.8`.

El objetivo es dejar `composer audit --locked` sin advisories cambiando solo `everprop-api/composer.lock`. Quedaba fuera de alcance tocar `composer.json`, el código de negocio o el esquema SQL.

## 2. Qué se implementó

Dentro del contenedor PHP 8.4 (`everprop-api-php:local`, Composer 2.11.3), con el worktree de la rama montado y partiendo de `origin/develop` (`05508fb`):

```sh
composer update league/commonmark --with-dependencies --minimal-changes --no-install --no-scripts --no-interaction --no-progress
```

Composer resolvió `Lock file operations: 0 installs, 1 update, 0 removals`. Solo cambió [`everprop-api/composer.lock`](../../everprop-api/composer.lock):

| Paquete | Antes | Después |
|---|---|---|
| `league/commonmark` | `2.10.3` | `2.10.11` |

Sus dependencias (`league/config`, `dflydev/dot-access-data`, `nette/schema`, `nette/utils`, polyfills de Symfony) quedaron en la misma versión. En sus entradas del lock, Composer 2.11 solo agregó el campo de metadatos `published-time`, que el lock ya usaba en otros 34 paquetes. No cambian `content-hash`, `composer.json`, el código ni el esquema.

La aplicación no usa `league/commonmark` directamente: lo usa Laravel (`Str::markdown`, mails en Markdown).

## 3. Por qué esta solución

- Se siguió el mismo criterio que `EVP-239`, `EVP-238` y `EVP-231`: `--minimal-changes` sobre el paquete afectado, sin tocar las restricciones de `composer.json` (`2.10.11` cumple la restricción `^2.8.1` con la que Laravel lo requiere).
- `2.10.11` es la versión más baja publicada que deja `composer audit` sin advisories, porque `PKSA-2bmm-q557-5vc9` también afecta a `2.10.8`.
- Se descartó ignorar las advisories en CI (`audit.ignore`). El ticket lo reserva para cuando no haya una versión corregida, y sí la hay.

## 4. Cómo se verificó

Entorno: stack aislado del proyecto Compose `evp240`, con el mismo flujo que el job `API quality / verify`: `bootstrap-local.ps1` con secretos generados, imagen propia, `composer install`, `import-schema.ps1` sobre MySQL 8.4 y Redis vacíos, y luego los checks. No se tocó el stack local `everprop-api` ni sus bases.

- `composer audit --locked --no-interaction` antes del cambio: las 3 advisories de arriba.
- `import-schema.ps1` (baseline más todos los forward de `develop`): `EverProp schema contract verified.`
- `composer validate --strict`: PASS (`./composer.json is valid`).
- `composer audit --locked --no-interaction`: **No security vulnerability advisories found.**
- `composer show league/commonmark` (instalado): `2.10.11`.
- `./vendor/bin/pint --test`: **PASS (380 files)**.
- `./vendor/bin/phpstan analyse --no-progress --memory-limit=1G`: **[OK] No errors**.
- `php artisan test --no-coverage` (Unit y Feature, MySQL y Redis): **1260 passed, 2 skipped** (8179 aserciones, 227,8 s).

No se corrieron localmente los E2E (vertical API y navegador) ni el build de la imagen de producción del job. Quedan para el CI del PR.

## 5. Pendientes y riesgos

- Una vez integrado en `develop`, hay que mergear `develop` en las ramas de ticket abiertas (por ejemplo `EVP-232`, PR #210) y volver a correr el CI.
- Si `main` necesita el mismo lock para que pase `API quality`, portarlo en una rama `hotfix/evp-240-commonmark` (como se hizo con `EVP-238`).
- No requiere migraciones SQL ni variables de entorno nuevas.

## 6. Port a `main` (`hotfix/evp-240-commonmark`)

- **Fecha y origen:** 2026-12-11, Claude Code (Opus 5.5) para Mauro Centurión. Port de `dc11acd`, que entró a `develop` por #212, sobre `origin/main` (`2eac857`).
- **Motivo:** el PR #214 (EVP-241) falla en `API quality / verify` porque `composer audit --locked` encuentra advisories sobre el lock de `main`.
- **Qué cambia:** solo `everprop-api/composer.lock`, con `composer update league/commonmark:2.10.11`. El único paquete que cambia es `league/commonmark`, de 2.10.3 a 2.10.11, la misma versión que en `develop`.
- **Dependencia con EVP-239:** este hotfix solo no deja `composer audit` en 0, porque quedan 13 advisories de `laravel/framework`, `nesbot/carbon` y `guzzlehttp/guzzle` que corrige EVP-239 (`hotfix/evp-239-laravel-carbon-guzzle-cves`). Combinados, el audit da **No security vulnerability advisories found**, y el bloque de `league/commonmark` del lock combinado es idéntico al de esta rama. Los dos PR tienen que entrar a `main`.
- **Verificación local:** Docker con PHP 8.4 y MySQL 8.4. `bellomo_crm_test` se reconstruyó con el baseline (hash verificado) y los 19 forwards de `main`; `everprop:schema:verify --env=testing` pasa.
  - `composer validate --strict`: válido.
  - `composer audit --locked`: 13 advisories, todos de los paquetes de EVP-239.
  - `pint --test`: PASS (211 archivos). `phpstan analyse`: sin errores.
  - `php artisan test`: 213 aprobados, 0 fallos (1506 assertions).
