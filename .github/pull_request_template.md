Ticket: [EVP-XX](https://eversys.atlassian.net/browse/EVP-XX) · Informe: `docs/tickets/EVP-XX-<descripcion-corta>.md`

## Objetivo

## Cambios

## Verificación

## Evidencia Gemini

Para cambios en el runtime, prompt, corpus o widget web, completar estas verificaciones antes de abrir el PR.

- [ ] Evaluación local aislada y en tenant sintético de staging, con revisión humana en escritorio y a 390 px.
- [ ] Resumen vigente en `docs/tickets/evidence/EVP-XX/gemini-run.json`.

## Pendiente

## Forward SQL
Primero staging, después el merge: mergear a `develop` despliega staging, pero el SQL no se aplica solo.

- [ ] Este PR no incluye forward SQL.
- [ ] Incluye forward SQL: `AAAA-MM-DD.NNN_descripcion.sql`, registrado en `ProductionCheck` y `ProductionEnvironmentTest`.
  - [ ] Backup de staging hecho.
  - [ ] Aplicado en staging: la versión `AAAA-MM-DD.NNN` figura en `schema_versions`.
  - [ ] `everprop:schema:verify` y `everprop:production-check --connections` OK en staging.
  - [ ] En producción: se aplica antes del deploy de `main`, con autorización.
