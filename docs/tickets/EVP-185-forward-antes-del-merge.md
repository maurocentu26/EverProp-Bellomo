# EVP-185 — Proceso: aplicar forwards SQL en staging antes de mergear a develop

Rama `hotfix/evp-185-forward-antes-del-merge` (desde `main` 6d502a6, por pedido de Ramiro) · un commit en la rama (ver `git log`) · fecha 2026-12-14 · Claude (Opus 5.5) con Ramiro Ruggeri

## 1. Qué pedía el ticket

El 2026-11-22 staging quedó caído (502) al mergear EVP-178 (#165): el forward `2026-11-21.001_lead_interests.sql` no estaba aplicado y `production-check` frenó el arranque. Mergear a `develop` despliega staging solo, pero el SQL no se aplica solo.

Alcance:

- En `TICKETS.md`, un paso obligatorio para los PR con forward SQL: backup, aplicar en staging, verificar `schema_versions` y `schema:verify`, y recién entonces mergear. En producción, el mismo orden antes de cada deploy.
- Una plantilla de PR con el checklist "¿Incluye forward SQL?" y "Aplicado en staging (versión en `schema_versions`)".

Criterio: los dos archivos actualizados y `check-pr-policy.mjs` en OK.

Esta rama rehace el trabajo del 2026-11-22 (commit `587b178`). Ese commit quedó solo en la PC con Windows, nunca se subió, y no está en el remoto.

## 2. Qué se implementó

- [`.github/pull_request_template.md`](../../.github/pull_request_template.md), nueva, con el formato que ya usan los PR del repo (ticket e informe, objetivo, cambios, verificación, pendiente) más el bloque "Forward SQL", que abre con la regla (primero staging, después el merge) y sigue con el checklist: no incluye o incluye, registro en `ProductionCheck` y su test, backup, versión en `schema_versions`, `schema:verify` y `production-check`, y producción.

No toca código, esquema ni configuración.

**`TICKETS.md` no está en este PR.** `main` no tiene ese archivo: vive solo en `develop`. Traerlo entero a `main` sería sumar todo el proceso de `develop`, fuera del alcance del ticket. La parte de `TICKETS.md` quedó hecha en la rama local `ticket/EVP-185-forward-antes-del-merge` (commit `3aa802a`, sin subir):
- sección 3, subsección nueva "PR con forward SQL: primero staging, después el merge";
- sección 5, el ítem del checklist de cierre.
La plantilla se sostiene sola: el checklist trae los pasos.

## 3. Por qué esta solución

- **El procedimiento ya existía en `develop`:** "Aplicar el SQL" en `docs/eversys-conversations/go-live.md` (un archivo por vez, sin `--force`, `lock_wait_timeout`). La regla nueva remite a ese procedimiento en vez de copiarlo.
- **La plantilla recuerda; no bloquea.** Un check de CI que lea el checklist no sabe si el forward se aplicó de verdad en staging. Lo que frena un deploy roto ya existe: `production-check`. La plantilla busca que eso no pase.
- En `develop`, `AGENTS.md` ya pide contrastar `schema_versions` en cada despliegue; el de `main` no lo dice. Faltaba decir que eso va **antes** del merge, porque el merge es el despliegue.

## 4. Cómo se verificó

- `BASE=main HEAD=hotfix/evp-185-forward-antes-del-merge PR_TREE=<árbol del commit> node .github/scripts/check-pr-policy.mjs`: OK (nombre de rama y árbol sin IA ni conversaciones).
- `node --test .github/scripts/check-pr-policy.test.mjs`: 4 pasan, 0 fallan.
- Los comandos citados existen: `everprop:schema:verify` (`VerifySchemaCommand.php`) y `everprop:production-check --connections` (`ProductionCheck.php`).
- Sin revisiones obligatorias: no toca datos ni IA.

## 5. Pendientes y riesgos

- GitHub toma la plantilla de la rama por defecto del repo, que es `main`: al mergear este PR, todos los PR nuevos la muestran, también los que van a `develop`.
- **Falta la regla en `TICKETS.md`, que vive en `develop`.** Hay que decidir si va como port a `develop`, igual que EVP-262 (#237 a `main` y #238 a `develop`). Antes de subirla hay que actualizar la rama de `develop` para que traiga la misma plantilla, o mergear primero `main` en `develop`; si no, las dos versiones de la plantilla chocan.
- La regla depende de que alguien con acceso a staging aplique el forward antes de aprobar el merge: es un paso humano, con autorización (invariante 11).
