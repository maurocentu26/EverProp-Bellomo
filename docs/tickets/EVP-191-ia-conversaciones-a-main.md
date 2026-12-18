# EVP-191 — IA y conversaciones a `main` (PR 1: política)

## Qué cambia

- `.github/scripts/check-pr-policy.mjs`: se quita la exclusión de IA/conversaciones en `main` (regex `excluded`, `fingerprints` y `checkMainTree`). El check `Ticket branch / name` valida solo el nombre de rama: `main` sigue aceptando únicamente `release/*` o `hotfix/*`, y `develop` solo `ticket/EVP-XX-...` o `main`.
- `.github/scripts/check-pr-policy.test.mjs`: se reemplaza el test del árbol por uno que confirma que una `release/*` hacia `main` pasa aunque traiga el módulo. Los tests de nombres de rama y de política confiable quedan igual.
- `CLAUDE.md`, `TICKETS.md`, `docs/proceso-de-trabajo.md`, `docs/eversys-conversations/meta-checklist.md` y `handoff-codex-meta.md`: la regla "nunca va a `main`" pasa a "va a `main` apagado por variables".

## Por qué

Producto autorizó el 2026-12-14 integrar el módulo de IA y conversaciones a `main`. Revierte `debb84f` y es requisito para conectar los activos reales de Bellomo en producción (EVP-190).

## Cómo se verificó

- `node --test .github/scripts/check-pr-policy.test.mjs`: 4 pass, 0 fail (local, Node, 2026-12-14).
- La política se lee siempre desde `develop` protegido (EVP-30): este PR tiene que mergearse a `develop` antes de abrir la `release/*` a `main` (PR 2).

## Pendiente (PR 2 y producción)

El PR 2 (release, ensayo de los 17 forwards y plan para producción) está en `EVP-191-release-a-main.md`.

- Rama `release/evp-191-...` desde `develop` con este cambio, con los flags apagados en producción: `CONVERSATIONS_AI_ENABLED=false`, `CONVERSATIONS_COPILOT_ENABLED=false`, `AGENT_LLM_PROVIDER=disabled`, `META_SEND_ENABLED=false`, `META_ONBOARDING_ENABLED=false`, `META_INSTAGRAM_ONBOARDING_ENABLED=false`.
- Antes del merge a `main` faltan verificar los accesos de producción: backup y restore probado (EVP-187), forwards SQL pendientes contra `schema_versions`, worker y scheduler con la misma `APP_KEY`, dominios, CORS/R2, `tenant_domains`/Sanctum/cookies, credenciales y permisos de Meta, base y storage. Una prueba local o de staging no valida producción.
- Merge, despliegue y SQL de producción requieren autorización expresa.
