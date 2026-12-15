Ticket: [EVP-XX](https://eversys.atlassian.net/browse/EVP-XX) · Informe: `docs/tickets/EVP-XX-<descripcion-corta>.md`

## Objetivo

## Cambios

## Verificación

## Pendiente

## Forward SQL
Primero staging, después el merge: mergear a `develop` despliega staging, pero el SQL no se aplica solo.

- [ ] Este PR no incluye forward SQL.
- [ ] Incluye forward SQL: `AAAA-MM-DD.NNN_descripcion.sql`, registrado en `ProductionCheck` y `ProductionEnvironmentTest`.
  - [ ] Backup de staging hecho.
  - [ ] Aplicado en staging: la versión `AAAA-MM-DD.NNN` figura en `schema_versions`.
  - [ ] `everprop:schema:verify` y `everprop:production-check --connections` OK en staging.
  - [ ] En producción: se aplica antes del deploy de `main`, con autorización.
