# EVP-238 — Actualizar `web-token/jwt-library` y `spomky-labs/pki-framework` por advisories de seguridad

Rama `ticket/EVP-238-jwt-pki-cves` · 2026-12-09 · Claude / Mauro Centurión

## 1. Qué pedía el ticket

El job `verify` (`API quality`) ejecuta `composer audit --locked` y falla en los PR abiertos contra `develop` (por ejemplo #202, EVP-230) por advisories publicados después del último CI verde de `develop` (2026-12-03). Sobre el lock de `develop` hay 15 advisories en 2 paquetes:

- `web-token/jwt-library` `4.2.8`: `PKSA-jdx3-g8fs-b4gf` (afecta `<4.2.9`), `PKSA-y3xw-khw2-xjb1` y `PKSA-b2k6-xbsy-xh97` (afectan `<4.2.10`).
- `spomky-labs/pki-framework` `1.6.3` (dependencia de la anterior): 12 advisories, todos corregidos en `1.6.4`.

El objetivo es dejar `composer audit --locked` en 0 advisories cambiando solo `everprop-api/composer.lock`.

## 2. Qué se implementó

Dentro del contenedor PHP 8.4:

```sh
composer update web-token/jwt-library spomky-labs/pki-framework --with web-token/jwt-library:4.2.10 --minimal-changes --no-install --no-scripts --no-interaction --no-progress
```

Solo cambió `everprop-api/composer.lock` (sin cambios en `composer.json`, código ni esquema):

| Paquete | Antes | Después |
|---|---|---|
| `web-token/jwt-library` | `4.2.8` | `4.2.10` |
| `spomky-labs/pki-framework` | `1.6.3` | `1.6.4` |

## 3. Por qué esta solución

Sin la restricción `--with`, Composer elegía `web-token/jwt-library` `4.3.1`, que además agrega al lock `web-token/jwt-rsa15` y `web-token/jwt-unsecured` (los algoritmos débiles separados en 4.3). `4.2.10` corrige los mismos advisories sin sumar paquetes ni cambiar de línea menor, igual que EVP-199 y EVP-231.

## 4. Cómo se verificó

Local, Docker `everprop-api-php:local` (PHP 8.4) con MySQL 8.4, sobre `origin/develop` `d697f1d` más este cambio:

- `composer validate --strict`: PASS.
- `composer audit --locked`: **No security vulnerability advisories found.**
- `vendor/bin/pint --test`: PASS (375 archivos).
- `vendor/bin/phpstan analyse`: sin errores.
- `php artisan test` sobre `bellomo_crm_test` (baseline + 33 forwards, `everprop:schema:verify --env=testing` PASS): 1234 PASS, 2 skipped, 0 FAIL (7803 aserciones).

## 5. Pendientes y riesgos

- `main` usa el mismo lock: hace falta portar este cambio con una rama `hotfix/evp-238-jwt-pki-cves` para destrabar `API quality` en `main`.
- Los PR abiertos contra `develop` (#202, #198) necesitan traer `develop` después de integrar este ticket para que `composer audit` pase.
- No requiere migraciones ni cambios de variables de entorno.

## 6. Port a `main` (`hotfix/evp-238-jwt-pki-cves`)

- Fecha: 2026-12-09. Cherry-pick limpio de `cabd8eb` (integrado en `develop` por #203, merge `53fb7af`) sobre `origin/main` (`9c81f4b`). `main` tenía las mismas versiones (`jwt-library` `4.2.8`, `pki-framework` `1.6.3`) y las líneas cambiadas del lock son idénticas a las de `develop`.
- Local, Docker PHP 8.4 y MySQL 8.4, con `bellomo_crm_test` reconstruida con los 19 forwards de `main` (`everprop:schema:verify --env=testing` PASS):
  - `composer validate --strict`: PASS.
  - `composer audit --locked`: **No security vulnerability advisories found.**
  - `pint --test`: PASS (210 archivos) · `phpstan analyse`: sin errores.
  - `php artisan test`: 213 PASS, 0 FAIL (1506 aserciones).
- `check-pr-policy.mjs` hacia `main` (nombre de rama y árbol sin IA/conversaciones): OK.
