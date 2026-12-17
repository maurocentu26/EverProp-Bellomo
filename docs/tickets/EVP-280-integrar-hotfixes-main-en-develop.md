# EVP-280 — Integrar en `develop` los hotfixes de `main`

Rama `ticket/EVP-280-integrar-hotfixes-main-en-develop`, desde `develop` (`db0a7d3`), con merge de `origin/main`. Fecha: 2026-12-14. Autor: Claude (Opus 5.5), a pedido de Mauro Centurión.

## 1. Qué pedía el ticket

Después de EVP-272 entraron a `main` tres hotfixes que `develop` no tenía (8 commits):
- #237 EVP-262: nombre del lead editable y DNI bloqueado una vez cargado;
- #244 EVP-185: plantilla de PR con el checklist de forward SQL;
- #243 EVP-235: motivo obligatorio al descartar un lead.

Es requisito de la release `develop` → `main` (EVP-191, PR 2), y lo pide el check de EVP-273.

## 2. Qué se implementó

Un merge de `origin/main`. Git combinó solo todo menos un archivo:

| Archivo | Resolución |
|---|---|
| `everprop-public/tests/mi-day-conformity.test.mjs` | Los stubs de `develop` (`QuickActionsMenu`, `LeadFollowUpEditor`) más el stub de `DiscardReasonDialog` que agrega `main`. |

Revisado a mano lo que git combinó solo: `AdminLeadController.php` (motivo de descarte en alta y cambio de etapa, `lost_reason` en listado y ficha, nombre editable), `AdvisorCockpit.tsx` y `leads/page.tsx` (diálogo de motivo al descartar). No hay bloques duplicados como en EVP-272.

## 3. Cómo se verificó

| Chequeo | Resultado |
|---|---|
| Marcadores de conflicto | 0 |
| `npx tsc --noEmit` | 0 errores |
| `npm run lint` | 0 errores (133 warnings, ya existían) |
| `npm run build` | OK |
| `node --test tests/*.test.mjs` | 297 pasan, 6 fallan. Los 6 fallan igual en `develop` sin el merge: traza del asistente, EVP-72, EVP-77, las 2 rutas de Conversaciones y el badge de EVP-232. |
| Backend (pint, phpstan, `php artisan test`) | Lo corre el CI `API quality` del PR en MySQL aislado. No se corrió en local: el único stack levantado es el de la demo de `main`. |

**Navegador** (panel en modo mock): en Mis Leads, pasar un lead a Descartado abre "Descartar lead" con los motivos; Cancelar deja la etapa como estaba.

## 4. Pendientes

- Si entra algo más a `main` antes del merge, volver a mergear `main` en la rama.
- Merge: lo hace una persona. Después sigue la release de EVP-191.
