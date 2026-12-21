# EVP-328 — Actualizar JMESPath

Rama `ticket/EVP-328-actualizar-jmespath` desde `develop` (`64e3ee8`). Álvaro Ruggeri y Codex. 21 de diciembre de 2026.

## 1. Qué pedía el ticket

Corregir la alerta GHSA-c9fr-hwjh-j52m. `develop` y `main` traían `mtdowling/jmespath.php` 2.9.2 como dependencia de `aws/aws-sdk-php`. La auditoría de Composer detenía GitHub Actions antes de las pruebas de la API. [EVP-328](https://eversys.atlassian.net/browse/EVP-328) · [Corrida bloqueada](https://github.com/maurocentu26/EverProp-Bellomo/actions/runs/50795718568)

## 2. Qué se cambió

Se actualizó a 2.11.0 solo la entrada de `mtdowling/jmespath.php` en [composer.lock](../../everprop-api/composer.lock). Composer resolvió la versión en PHP 8.4 con `composer update mtdowling/jmespath.php --with-dependencies --no-install --no-scripts`. Se conservaron los metadatos del resto del lockfile, que la versión local de Composer normalizaba. Los lockfiles originales de `develop` y `main` coincidían byte por byte, por lo que el hotfix puede aplicar exactamente la misma entrada desde `main`. El cambio usa el esquema y la configuración existentes.

## 3. Por qué esta solución

La 2.11.0 es compatible con las dependencias ya fijadas y corrige la alerta que afecta a versiones anteriores a la 2.9.4. Limitar el cambio a un paquete conserva las versiones de AWS SDK y sus demás dependencias.

## 4. Cómo se verificó

- `composer validate --strict` y `composer audit --locked --no-interaction` pasaron en PHP 8.4.26. Composer informó cero alertas y confirmó la versión 2.11.0.
- Se comparó el JSON completo del lockfile con el de `develop`. La única entrada modificada fue la del paquete indicado.
- Una consulta sintética de JMESPath devolvió el resultado esperado con la dependencia instalada. Pint aprobó 402 archivos y PHPStan terminó sin errores.
- Suite completa en MySQL 8.4.11 y Redis aislados, con cliente `mysqldump` de MySQL 8.4 y configuración de dominios de pruebas equivalente a CI. Pasaron 1.499 de 1.501 casos, con 11.937 aserciones. Se omitieron dos pruebas optativas.

## 5. Pendientes

- Revisar e integrar el PR a `develop`. Después, ejecutar de nuevo los checks de los PRs [#287](https://github.com/maurocentu26/EverProp-Bellomo/pull/287), [#288](https://github.com/maurocentu26/EverProp-Bellomo/pull/288) y [#289](https://github.com/maurocentu26/EverProp-Bellomo/pull/289) sobre la base actualizada.
- La revisión del hotfix a `main`, su integración y el retorno de `main` a `develop` siguen el flujo de release. El cambio de dependencia se verificó en un entorno local aislado. La aprobación del despliegue y la verificación en los entornos correspondientes son pasos posteriores.
