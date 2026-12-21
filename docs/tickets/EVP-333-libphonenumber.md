# EVP-333 — Actualizar libphonenumber-for-php

Rama `ticket/EVP-333-libphonenumber` desde `develop` (`f9b7ddd`). 21 de diciembre de 2026.

## 1. Qué pedía el ticket

El 2026-12-21 a las 14:23 UTC se publicó el advisory PKSA-bwjr-ntkx-rszd / GHSA-3cvc (*Quadratic run time in findNumbers()*) para `giggsey/libphonenumber-for-php` ≤ 9.0.45. `develop` y `main` tenían 9.0.43, y `composer audit --locked` volvió a cortar el CI de `develop`, de `main` y de los PRs abiertos, justo después de EVP-328. [EVP-333](https://eversys.atlassian.net/browse/EVP-333)

## 2. Qué se cambió

Solo la entrada de `giggsey/libphonenumber-for-php` en `everprop-api/composer.lock`: 9.0.43 → 9.0.46, con `composer update giggsey/libphonenumber-for-php --no-install --no-scripts` en PHP 8.4. `composer.json` ya admite `^9.0`.

## 3. Cómo se verificó

- `composer audit --locked`: sin advisories, tampoco el de jmespath, ya corregido en EVP-328.
- El diff del lockfile toca solo ese paquete.
- La suite completa corre en CI con la dependencia instalada. Es un parche de la misma versión mayor.

## 4. Pendientes

`main` recibe el cambio con la release de `develop` a `main` (EVP-332), sin hotfix aparte.
