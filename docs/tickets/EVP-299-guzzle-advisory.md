# EVP-299 — Actualizar `guzzlehttp/guzzle` por GHSA-jxpx-53gf-mvvw

Ramas `ticket/EVP-299-guzzle-advisory` (desde `develop`) y `hotfix/evp-299-guzzle-advisory` (desde `main`). Fecha: 2026-12-17. Autor: Claude (Opus 5.5), a pedido de Mauro Centurión.

## 1. Qué pedía el ticket

El 2026-12-17 se publicó GHSA-jxpx-53gf-mvvw (severidad alta): en Guzzle < 7.19.1, en servidores PHP de línea de comandos, un encabezado `Proxy` del pedido entrante se usa como proxy de los pedidos salientes. `main` y `develop` tenían 7.18.0, y `composer audit --locked` hacía fallar `API quality` en todo PR que tocara la API, incluida la release de EVP-191 (#246).

## 2. Qué se implementó

Solo `everprop-api/composer.lock`, en las dos ramas:

| Paquete | Antes | Después |
|---|---|---|
| `guzzlehttp/guzzle` | 7.18.0 | 7.19.1 |
| `guzzlehttp/psr7` | 2.13.7 | 2.13.8 |

Comando, con la imagen PHP 8.4 del proyecto (`everprop-api-php:local`):
`composer update guzzlehttp/guzzle --with 'guzzlehttp/guzzle:^7.19.1' --with-dependencies --no-install --no-scripts`.

### 2.1 Hotfix a `main`

`main` tenía además advisories abiertas que `develop` ya había cerrado con EVP-L02: `vlucas/phpdotenv` 5.6.4 y Symfony 8.1.12 (`error-handler`, `http-foundation`, `http-kernel`, `mailer`, `mime`, `routing`). `composer.json` es idéntico en las dos ramas, así que el hotfix usa el `composer.lock` de la rama de `develop` (el que staging ya corre, más Guzzle 7.19.1). Cambios respecto de `main`: Guzzle 7.19.1, psr7 2.13.8, phpdotenv 5.8.1, Symfony 8.1.15/8.2.x, polyfills y `phpoption` 1.10.0. Así `main` y `develop` quedan con el mismo lock.

## 3. Por qué esta solución

Sin la restricción, composer subía a Guzzle 8.8.1, con `psr7` 3 y `promises` 3: un cambio de versión mayor. Para un parche de seguridad se eligió la menor versión que cierra el advisory dentro de 7.x. `composer.json` no cambia.

## 4. Cómo se verificó

- `composer audit --locked`: sin advisories. `composer validate --strict`: válido.
- pint, phpstan y `php artisan test` en MySQL aislado: los corre el CI `API quality` de cada PR.

## 5. Pendientes

- Después del merge del hotfix a `main`, mergear `main` en `develop`.
- Mergear `develop` en la release de EVP-191 (#246) para que su CI vuelva a correr.
- Merge y despliegue requieren autorización expresa.
