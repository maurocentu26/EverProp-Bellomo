# EVP-239 — Actualizar `laravel/framework`, `nesbot/carbon` y `guzzlehttp/guzzle` por advisories de seguridad

Rama `ticket/EVP-239-laravel-carbon-guzzle-cves` · 2026-12-10 · Antigravity / Mauro Centurión

## 1. Qué pedía el ticket

El job `verify` (`API quality`) ejecuta `composer audit --locked` y fallaba en los PR abiertos contra `develop` (por ejemplo #195, `EVP-159`) por 15 advisories publicadas entre el 2026-12-09 y el 2026-12-10 sobre el lock de `develop`:

- `laravel/framework` `v13.45.0`: 8 advisories `medium` (`PKSA-h3t8-9js4-fnmt`, `PKSA-xdzw-wz88-g4fr`, `PKSA-wc5q-4dzj-9kcd`, `PKSA-5dj2-fd25-jhbd`, `PKSA-3hwq-8887-7jyg`, `PKSA-t3j2-z489-s8s7`, `CVE-2026-114508`, `CVE-2025-27515`), corregidas en `>=13.46.0`.
- `nesbot/carbon` `3.13.1`: 2 advisories `medium` (`CVE-2026-141398`, `CVE-2026-140253`), afectan `<=3.15.1`.
- `guzzlehttp/guzzle` `7.15.3`: 5 advisories `low`/`medium` (`PKSA-3vmw-783p-b41f`, `PKSA-qbjw-g7cw-56zd`, `PKSA-3rbx-zm6m-g9fw`, `PKSA-ts7w-qjfc-3p2g`, `PKSA-w3q2-571g-f8mk`), corregidas en `>=7.17.4`.

El objetivo es dejar `composer audit --locked` en 0 advisories cambiando únicamente `everprop-api/composer.lock`.

## 2. Qué se implementó

Dentro del contenedor PHP 8.4 (`everprop-api-php:local`) sobre un worktree limpio desde `origin/develop` (`a37fcb3`):

```sh
composer update laravel/framework nesbot/carbon guzzlehttp/guzzle guzzlehttp/promises guzzlehttp/psr7 --with guzzlehttp/guzzle:^7.17.4 --minimal-changes --no-install --no-scripts --no-interaction --no-progress
```

Solo cambió `everprop-api/composer.lock` (sin cambios en `composer.json`, código de negocio ni esquema SQL):

| Paquete | Antes | Después |
|---|---|---|
| `laravel/framework` | `v13.45.0` | `v13.46.0` |
| `nesbot/carbon` | `3.13.1` | `3.15.2` |
| `guzzlehttp/guzzle` | `7.15.3` | `7.18.0` |
| `guzzlehttp/promises` | `2.5.2` | `2.6.2` |
| `guzzlehttp/psr7` | `2.13.0` | `2.13.7` |
| `symfony/polyfill-time` | *(nuevo, requerido por `nesbot/carbon`)* | `v1.42.0` |

## 3. Por qué esta solución

Se fijó `--with guzzlehttp/guzzle:^7.17.4` junto con `--minimal-changes` para evitar un salto de versión mayor a Guzzle 8.x y limitar la actualización estrictamente a los paquetes afectados y sus dependencias directas requeridas (`guzzlehttp/promises ^2.6.2` y `guzzlehttp/psr7 ^2.13.7`), siguiendo el mismo criterio que `EVP-231` y `EVP-238`.

## 4. Cómo se verificó

Local, Docker `everprop-api-php:local` (PHP 8.4) con MySQL 8.4 y Redis, en worktree aislado sobre `origin/develop` (`a37fcb3`) con `composer install` de los paquetes actualizados:

- `composer validate --strict`: PASS.
- `composer audit --locked --no-interaction`: **No security vulnerability advisories found.**
- `./vendor/bin/pint --test`: **PASS (375 files)**.
- `./vendor/bin/phpstan analyse --no-progress`: **PASS (No errors)**.
- `php artisan test tests/Unit`: **620 passed** (1044 aserciones).
- `php artisan test tests/Feature/CRM/CommercialStatisticsTest.php tests/Feature/Inventory/ProjectLandingTest.php tests/Feature/ProductionEnvironmentTest.php`: **31 passed** (320 aserciones).
- Suite completa de `Feature` delegada al job `API quality / verify` en GitHub Actions al subir el PR.

## 5. Pendientes y riesgos

- Si `main` requiere el mismo lock para destrabar `API quality`, portar este cambio en una rama `hotfix/evp-239-laravel-carbon-guzzle-cves`.
- Los PR abiertos contra `develop` (como #195) deberán traer `develop` una vez integrado este ticket para que `composer audit` pase en verde.
- No requiere migraciones SQL ni cambios de variables de entorno.
