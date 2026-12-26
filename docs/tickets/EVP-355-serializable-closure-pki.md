# EVP-355 — Actualizar laravel/serializable-closure, spomky-labs/pki-framework y nesbot/carbon por advisories

Rama `ticket/EVP-355-serializable-closure-pki` desde `develop` (`e09a8e45`) · hotfix a `main` propuesto con el mismo `composer.lock` · 25 de diciembre de 2026 · Claude Code con Mauro Centurión

Ampliación del 26 de diciembre de 2026 (`nesbot/carbon`): rama `ticket/EVP-355-carbon-3-17` desde `develop` (`e2477ceb`, que ya incluye #315). El mismo cambio se agrega como commit nuevo al hotfix `hotfix/evp-355-serializable-closure-pki`.

## 1. Qué pedía el ticket
El objetivo es que `composer audit --locked` vuelva a pasar en el job `verify` del workflow **API quality**. Desde el 2026-12-23 corta todos los PR, por ejemplo [#313](https://github.com/maurocentu26/EverProp-Bellomo/pull/313) (EVP-352) y [#314](https://github.com/maurocentu26/EverProp-Bellomo/pull/314) (EVP-353), que no fallan por su código. El último `verify` verde en `develop` fue el 2026-12-22. [EVP-355](https://eversys.atlassian.net/browse/EVP-355)

Advisories:
- `laravel/serializable-closure` v2.0.15: PKSA-tncg-n8t3-8p29, severidad alta, afecta <v2.0.16.
- `spomky-labs/pki-framework` 1.6.4: PKSA-5fcg-ymjr-sx1z, severidad media, afecta >=1.6.2,<1.6.5. Se publicó el 2026-12-23.

`develop` y `main` tenían esas versiones en `everprop-api/composer.lock`.

Ampliación del 2026-12-26: con #315 ya en `develop`, `verify` volvió a fallar por dos advisories de `nesbot/carbon`, publicados el 2026-12-26 a las 11:54 UTC, que afectan <3.17.0. `develop` y `main` tenían 3.15.2. Mauro autorizó sumarlos a este ticket.
- PKSA-b3p7-s4gx-q5h5, severidad media: `translateTimeString()`.
- PKSA-nd2j-dhbc-377c, severidad baja: `CarbonInterval::createFromFormat()`.

Fuera de alcance: actualizar otros paquetes.

## 2. Qué se cambió
Solo [composer.lock](../../everprop-api/composer.lock). Se corrió `composer update laravel/serializable-closure spomky-labs/pki-framework --with-dependencies --no-install --no-scripts` en PHP 8.4 (imagen de desarrollo del repo, en Docker). Composer informó "0 installs, 2 updates, 0 removals":

| Paquete | Antes | Después |
|---|---|---|
| `laravel/serializable-closure` | v2.0.15 | v2.2.0 |
| `spomky-labs/pki-framework` | 1.6.4 | 1.7.0 |

- `composer.json` no cambia, y `content-hash` tampoco. Los dos paquetes llegan como dependencias transitivas: `laravel/framework` trae el primero y `web-token/jwt-library` el segundo.
- `pki-framework` 1.7.0 agrega el requisito `symfony/polyfill-intl-normalizer ^1.20`. Ese paquete ya estaba en el lock, así que no se instala nada nuevo.
- Por `--with-dependencies`, Composer volvió a escribir las entradas de `brick/math` y `psr/clock`. Solo les agregó el campo `published-time`, sin cambiar su versión ni su referencia.
- No hay cambios de esquema, configuración ni variables.

Los `composer.lock` de `develop` y `main` eran idénticos antes del cambio (mismo blob `a4ae942d`). Por eso el hotfix a `main` puede aplicar exactamente el mismo archivo.

Ampliación de carbon: `composer update nesbot/carbon --no-install --no-scripts` (sin `--with-dependencies`). Composer informó "0 installs, 1 update, 0 removals": `nesbot/carbon` pasa de 3.15.2 a 3.17.0. Solo cambia esa entrada del lock (versión, referencia, financiamiento y fechas), y `content-hash` no cambia. El lock de `develop` y el del hotfix eran el mismo antes de este cambio (blob `483b65ea`), así que los dos reciben el mismo archivo.

## 3. Por qué esta solución
Composer eligió la última versión que permite la restricción vigente. Las dos son menores de la misma versión mayor y corrigen los advisories. Se siguió el mismo camino que EVP-238, EVP-333 y EVP-335. Si se prefiere un cambio mínimo, se puede fijar v2.0.16 y 1.6.5. Se dejó la última versión para no tener que volver a actualizar pronto.

Para carbon también se probó `--with-dependencies`. Esa opción sumaba otras cuatro actualizaciones que no hacen falta para el advisory: `carbonphp/carbon-doctrine-types` 3.2.1, `symfony/clock` v8.2.0, `symfony/translation` v8.1.15 y `symfony/translation-contracts` v3.8.1. Como 3.17.0 resuelve con las dependencias actuales y el audit queda limpio igual, se dejó solo carbon, para tocar lo mínimo.

## 4. Cómo se verificó
Entorno: instancia Compose aislada `everprop-evp355` (puerto 18355), con PHP 8.4, MySQL 8.4 y Redis en Docker. Los secretos se generaron con `scripts/bootstrap-local.ps1`, como en CI. El esquema se importó desde cero con `scripts/import-schema.ps1`, y el baseline SHA-256 y el contrato quedaron verificados. El `vendor` se instaló limpio desde el `composer.lock` nuevo. No se usó la base del stack por defecto `everprop-api`.

- `composer audit --locked --no-interaction`: «No security vulnerability advisories found».
- `composer validate --strict`: válido.
- `composer show` reporta instaladas v2.2.0 y 1.7.0.
- `vendor/bin/pint --test`: PASS, 403 archivos.
- `vendor/bin/phpstan analyse --memory-limit=1G`: `[OK] No errors`.
- `php artisan test --no-coverage`: 1527 pruebas pasan, con 12418 aserciones y 2 omitidas, en 418 s. Son las mismas 2 que ya venían omitidas en EVP-335.
- Nota de entorno local, sin impacto en el repo: Docker no tenía más rangos de direcciones para redes nuevas, porque las ocupan las redes de los stacks de otros tickets. Por eso el stack se levantó con un override fuera del repo que fija las subredes `10.203.55.0/24` y `10.203.56.0/24`. No se tocaron las redes de los otros stacks.
- No se probó el hotfix sobre `main`, porque su `composer.lock` era idéntico al de `develop` antes del cambio.

Ampliación de carbon, en la misma instancia `everprop-evp355` (volúmenes y esquema conservados; `vendor` actualizado con `composer install` desde el lock nuevo):
- `composer audit --locked`: «No security vulnerability advisories found». `composer validate --strict`: válido.
- `composer show` reporta carbon 3.17.0, serializable-closure 2.2.0 y pki-framework 1.7.0.
- `pint --test`: PASS, 403 archivos. `phpstan --memory-limit=1G`: `[OK] No errors`.
- `php artisan test --no-coverage`: 1527 pruebas pasan, con 12418 aserciones y 2 omitidas (las mismas de antes), en 718 s.

## 5. Pendientes y riesgos
- #315 se integró a `develop` (`e2477ceb`). Después de integrar el PR de carbon, hay que volver a correr `verify` en los PR abiertos, empezando por #313 y #314.
- El hotfix a `main` (rama `hotfix/evp-355-serializable-closure-pki` con el mismo `composer.lock`), su integración y el retorno de `main` a `develop` siguen el flujo de release. El despliegue y su verificación en cada entorno son pasos posteriores y requieren autorización.
- El merge de cada PR y el despliegue quedan para revisión humana.
