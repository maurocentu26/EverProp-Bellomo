# EVP-335 — Actualizar league/commonmark a 2.11.1 por advisory GHSA-3jp3-hwvj-8g9p

Rama `ticket/EVP-335-commonmark` desde `develop` (`1a8c2d45`) · hotfix a `main` en `hotfix/evp-335-commonmark` · 22 de diciembre de 2026 · Claude Code con Mauro Centurión

## 1. Qué pedía el ticket
El objetivo es que `composer audit` vuelva a pasar en CI. Desde el 22/12 el check `verify` corta todos los PR a `develop`, por ejemplo [#297](https://github.com/maurocentu26/EverProp-Bellomo/pull/297) ([corrida](https://github.com/maurocentu26/EverProp-Bellomo/actions/runs/51102765117)). La causa es el advisory PKSA-pfdn-kcbw-n4m7 / [GHSA-3jp3-hwvj-8g9p](https://github.com/thephpleague/commonmark/security/advisories/GHSA-3jp3-hwvj-8g9p), de severidad media y publicado el 22/12 a las 01:50 UTC. Permite eludir `max_autocompleted_cells` y `max_placeholder_entries`, y con unos 32 KB de Markdown se agota un `memory_limit` de 128M. Afecta a las versiones >=2.6.0,<2.11.1, y `develop` y `main` tenían 2.10.11. [EVP-335](https://eversys.atlassian.net/browse/EVP-335)

Fuera de alcance: actualizar otros paquetes.

## 2. Qué se cambió
Se actualizó solo la entrada de `league/commonmark`, de 2.10.11 a 2.11.1, en [composer.lock](../../everprop-api/composer.lock). Se usó `composer update league/commonmark` en PHP 8.4 dentro de Docker, y Composer informó "0 installs, 1 update, 0 removals". `composer.json` no cambia, porque el paquete llega como dependencia de `laravel/framework` (`^2.8.1`). No hay cambios de esquema, configuración ni variables.

Los `composer.lock` de `develop` y `main` eran idénticos antes del cambio (mismo blob `73f3acf3`), así que el hotfix a `main` puede aplicar exactamente el mismo archivo.

## 3. Por qué esta solución
2.11.1 es la primera versión corregida y entra en la restricción de Laravel. Limitar la actualización a un paquete deja quietas las demás dependencias. Se siguió el mismo camino que EVP-240, EVP-328 y EVP-333.

## 4. Cómo se verificó
Entorno: instancia Compose aislada `everprop-evp335`, con PHP 8.4, MySQL 8.4 y Redis en Docker. El esquema se importó desde cero y el baseline SHA-256 está verificado. El `vendor` se instaló limpio desde el `composer.lock` nuevo.

- `composer audit --locked --no-interaction`: «No security vulnerability advisories found». Antes daba el advisory de `league/commonmark`, igual que la corrida de CI citada.
- `composer validate --strict`: válido.
- Se comparó `composer.lock` contra `develop`. La única entrada que cambia es la de `league/commonmark` (versión, referencia, `branch-alias`, financiamiento y fechas), y `content-hash` no cambia.
- La instalación limpia reporta `InstalledVersions` = 2.11.1, y `Str::markdown('**hola**')` devuelve `<p><strong>hola</strong></p>`.
- `vendor/bin/pint --test` pasa y `vendor/bin/phpstan analyse --memory-limit=2G` da `[OK] No errors`.
- `php artisan test`: 1513 pruebas pasan, con 12189 aserciones y 2 omitidas (las mismas que ya venían omitidas).
- Nota de entorno local, sin impacto en el repo: la primera actualización reutilizó un `vendor` copiado de otro worktree. El contenedor corre sin capacidades (`cap_drop: ALL`) y no pudo sobrescribir los metadatos de Composer. Por eso se rehízo la instalación limpia y se repitió toda la verificación sobre ella.
- No se probó el hotfix sobre `main`. Su `composer.lock` era idéntico al de `develop` antes del cambio, así que recibe el mismo archivo.

## 5. Pendientes y riesgos
- Después de integrar a `develop`, hay que volver a correr el check `verify` de los PR abiertos, empezando por #297 (EVP-334) y #298 (EVP-322, que también ejecuta `verify` porque cambia `everprop-public/package-lock.json`), sobre la base actualizada.
- El hotfix a `main` (rama `hotfix/evp-335-commonmark` con el mismo `composer.lock`), su integración y el retorno de `main` a `develop` siguen el flujo de release. El despliegue y su verificación en cada entorno son pasos posteriores y requieren autorización.
- El usuario autorizó el 2026-12-22 el commit, el push y los dos PR (a `develop` y el hotfix a `main`). El merge de cada PR y el despliegue quedan para revisión humana.
