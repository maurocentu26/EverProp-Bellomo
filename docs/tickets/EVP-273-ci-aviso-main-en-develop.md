# EVP-273 — CI: avisar cuando `develop` no contiene todo `main`

Rama `ticket/EVP-273-ci-aviso-main-en-develop` (desde `develop` @ `3823f1c`) · fecha 2026-12-14 · Claude (agente) con Ramiro Ruggeri

## 1. Qué pedía el ticket

La regla "después de cada merge a `main`, mergear `main` en `develop`" dependía de que alguien se acordara. El 2026-12-14, `develop` estaba 33 commits atrás de `main`, contando merges (ver EVP-272).

El ticket pide:

- un aviso en cada PR a `develop`, con la cantidad y los títulos de los commits de `main` que faltan en la base;
- un check neutral (amarillo) que no bloquee, hasta que el equipo decida hacerlo obligatorio (EVP-186);
- que la política se siga leyendo desde `develop` protegido (EVP-30).

## 2. Qué se implementó

- **`.github/scripts/check-main-in-develop.mjs`:** `git log BASE..origin/main` sobre el historial de `develop`.
  - Si faltan commits, imprime el resumen y una anotación `::warning`.
  - Escribe el job summary, el archivo del informe y los outputs `missing` y `title`.
  - Si el head del PR ya trae todo `main` (el PR de sincronización), lo dice: "Este PR trae todo main". Así el aviso no confunde en el PR que lo arregla.
  - Muestra hasta 30 títulos y después "… y N más".
- **`.github/scripts/check-main-in-develop.test.mjs`:** test con un repo git de prueba.
  - Con 2 commits de `main` afuera: cantidad exacta, títulos, anotación y `missing=2` desde la CLI.
  - El PR de sincronización: "trae todo main".
  - Con `main` integrado: sin aviso y `missing=0`.
- **`.github/workflows/ticket-branch.yml`:** job nuevo `main-in-develop`, solo para PRs a `develop`.
  - Hace checkout de `develop` con historial completo (`fetch-depth: 0`): el script y la cuenta salen de `develop`, no del PR (EVP-30).
  - Crea el check run `develop contiene main` (`checks: write`): `neutral` si faltan commits, `success` si no.
  - Ese paso tiene `continue-on-error`: en un PR desde un fork el token es de solo lectura, y la anotación y el summary se siguen viendo.
  - El job nunca falla por el atraso.
  - Mientras `develop` no tenga el script, como pasa en este mismo PR, el job deja un `::notice` y termina OK.
  - Los pasos de tests de política ahora corren `.github/scripts/*.test.mjs`, con lo que también corre el test nuevo.
- **`CLAUDE.md`:** una línea en la regla de ramas, para que se sepa que el check existe.

## 3. Por qué así

- **Se compara contra la base del PR**, como pide el ticket, y no contra el head. Se toma `develop` tal como lo baja el checkout al correr el job, no el `base.sha` del evento: así una re-ejecución refleja el `develop` de hoy.
  - Contra el head, una rama de ticket cortada antes de una sincronización avisaría aunque `develop` ya estuviera al día.
  - El dato que importa es si `develop` está atrasado.
- **Se usa un check run propio** porque un job de Actions no puede terminar en "neutral". La anotación `::warning` es el respaldo cuando no hay permiso para crear checks.
- **Sin merge automático**, que estaba fuera de alcance.

## 4. Cómo se verificó

Local, Mac, Node 26, 2026-12-14:

- `node --test .github/scripts/*.test.mjs`: 5 pass, 0 fail. Son los 4 tests de política más el nuevo.
- **Mutación:** con el rango invertido (`main..base`), el test nuevo falla (0 pass, 1 fail).
- **Contra el repo real:**
  - `BASE_SHA=origin/develop`: "develop no tiene 33 commits de main", la misma cifra que `git rev-list --count origin/develop..origin/main`.
  - Con `HEAD_SHA` en la rama de EVP-272 (#245): "Este PR trae todo main".
  - Con `BASE_SHA=bd9abea` (`develop` como quedaría con #245): "develop contiene todo main", sin aviso.
- El YAML parsea con los jobs `name` y `main-in-develop`.
- El test aísla la CLI de las variables del runner (`GITHUB_STEP_SUMMARY`, `GITHUB_OUTPUT`). Como corre dentro del job `name`, sin eso dejaría en el summary de cada PR un aviso falso con los commits del repo de prueba. Verificado con `GITHUB_STEP_SUMMARY=<archivo> node --test …`: el archivo queda vacío.
- **No verificado localmente:** la creación del check run en GitHub (`gh api …/check-runs`). En este PR no se ejecuta: `develop` todavía no tiene el script, así que el paso de la cuenta sale por el `::notice` y el del check se saltea. Se ve recién en el primer PR a `develop` después del merge.

## 5. Pendientes

- **Para que el aviso valga en la práctica, primero tiene que entrar EVP-272 (#245).** Hasta entonces, todo PR a `develop` va a mostrar el aviso de 33 commits.
- Hacerlo obligatorio queda para EVP-186: habría que cambiar `neutral` por `failure` y sumarlo a la protección de `develop`.
- No toca la app, la base ni los entornos: no hay accesos de staging ni de producción que verificar.
