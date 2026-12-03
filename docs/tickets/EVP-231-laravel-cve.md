# EVP-231 — Actualizar `laravel/framework` por CVE-2026-142611

Rama `ticket/EVP-231-laravel-cve` · 2026-12-03 · Antigravity / Mauro Centurión

## 1. Qué pedía el ticket

El job `verify` (`API quality`) ejecuta `composer audit --locked` y desde el 2026-12-03T00:16:13Z falla por un advisory de seguridad nuevo:
- `laravel/framework`: `v13.40.0` (`PKSA-nbbk-znnv-3y2b` / `CVE-2026-142611`, *Laravel: Empty array key validation bypass*, afecta `<12.73.0|>=13.0.0,<13.43.0`).

El objetivo es actualizar `laravel/framework` únicamente en `everprop-api/composer.lock` (sin tocar `composer.json` ni arrastrar bumps innecesarios) para dejar `composer audit --locked` en 0 advisories y destrabar CI en `develop` y `main`.

## 2. Qué se implementó

Se ejecutó dentro del contenedor PHP 8.4:

```sh
composer update laravel/framework --minimal-changes --no-install --no-scripts --no-interaction --no-progress
```

Solo cambió `everprop-api/composer.lock` (sin cambios en `composer.json`, código de aplicación ni esquema):

| Paquete | Antes | Después |
|---|---|---|
| `laravel/framework` | `v13.40.0` | `v13.45.0` |

## 3. Por qué esta solución

Se usó `--minimal-changes` en lugar de `--with-dependencies` para no arrastrar saltos mayores innecesarios (`guzzlehttp/guzzle` 8.x, `brick/math` 1.x o `symfony/*` 8.2.0) y limitar el cambio estrictamente al paquete afectado por `CVE-2026-142611`.

## 4. Cómo se verificó

- `composer validate --strict` (PHP 8.4 en Docker `everprop-api-php:local`): PASS.
- `composer audit --locked --no-interaction`: **No security vulnerability advisories found.**
- La suite completa de backend (`pint`, `phpstan`, `php artisan test` en MySQL 8.4) corre en el workflow `API quality` de GitHub sobre este PR (en local se validó únicamente el lockfile sin reinstalar `vendor` en este worktree).

## 5. Pendientes y riesgos

- Portar este cambio a `main` sobre `hotfix/evp-213-symfony-cves` (`hotfix/evp-231-laravel-cve`) para destrabar también `API quality` en `main` (incluido PR #194 de EVP-159).
- No requiere migraciones ni cambios de variables de entorno.
