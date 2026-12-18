# EVP-248 — Actualizar `laravel/pint` a `>=1.32.2` por advisory de seguridad (`composer audit` falla en CI)

Rama `hotfix/evp-248-laravel-pint-cve` (desde `main` en `fb07daa`) · fecha 2026-12-12 · Antigravity para Mauro Centurión

## 1. Qué pedía el ticket

El job `verify` (`API quality`) ejecuta `composer audit --locked`. Tras integrar `EVP-239` (#215) y `EVP-240` (#216), apareció una nueva advisory sobre `laravel/pint` (`v1.30.4`):

- `PKSA-dsy9-9bhh-pkx6` ([GHSA-x3fj-vxgr-g763](https://github.com/laravel/pint/security/advisories/GHSA-x3fj-vxgr-g763), `medium`): *Arbitrary file write outside the project*. Afecta `<1.32.2`.

El objetivo es actualizar `laravel/pint` a `>=1.32.2` cambiando solo `everprop-api/composer.lock` (con `--minimal-changes`, sin modificar `composer.json`) para dejar `composer audit --locked` en 0 advisories en `main` y destrabar `EVP-241` (#214), y luego sincronizar `develop`. Quedan fuera de alcance cambios de reglas de estilo, reformas de código o actualización de otros paquetes.

## 2. Qué se implementó

Dentro de un worktree limpio desde `origin/main` (`fb07daa`) y usando la imagen `everprop-api-php:local`:

```sh
composer update laravel/pint --with-dependencies --minimal-changes --no-install --no-scripts --no-interaction --no-progress
```

Composer resolvió `Lock file operations: 0 installs, 1 update, 0 removals`. Solo cambió [`everprop-api/composer.lock`](../../everprop-api/composer.lock):

| Paquete | Antes | Después |
|---|---|---|
| `laravel/pint` | `v1.30.4` | `v1.32.3` |

No cambiaron `composer.json`, `content-hash`, código de negocio ni esquema SQL.

## 3. Por qué esta solución

- Sigue el mismo criterio de `EVP-239` y `EVP-240`: `--minimal-changes` sobre el paquete afectado, manteniendo `"laravel/pint": "^1.27"` intacto en `composer.json`.
- `v1.32.3` satisface `^1.27` y resuelve `PKSA-dsy9-9bhh-pkx6` (`<1.32.2`).
- Se descartó ignorar la advisory en CI (`audit.ignore`) porque existe versión parcheada publicada.

## 4. Cómo se verificó

Entorno: worktree limpio `hotfix/evp-248-laravel-pint-cve`, imagen `everprop-api-php:local` (sin tocar el stack local ni el working tree de `develop`).

- `composer validate --strict`: PASS (`./composer.json is valid`).
- `composer audit --locked --no-interaction`: **No security vulnerability advisories found.**
- `pint --test`, `phpstan analyse`, `php artisan test` y política de `main`: se verifican en el workflow de CI del PR hacia `main`.
- **Port a `develop` (rama `ticket/EVP-248-laravel-pint-develop`, cherry-pick de `aff1698`):** verificado localmente en `everprop-api-php:local` con `composer validate --strict` PASS y `composer audit --locked --no-interaction` = `No security vulnerability advisories found.`.

## 5. Pendientes y riesgos

- Una vez mergeado a `develop`, actualizar las ramas de `EVP-242` (#218), `EVP-243` (#219) y `EVP-247` (#220) para que vuelvan a correr su CI en verde.
- Una vez mergeado a `main`, sincronizar `main → develop` (que también tiene `laravel/pint` en `v1.30.4`) y actualizar la rama de `EVP-241` (#214). Lo hace EVP-272.
- No requiere forwards SQL ni cambios de variables de entorno.
