# EVP-297 — CI: login a Docker Hub con token propio en API quality

Rama `ticket/EVP-297-docker-hub-login` · commits: ver el PR · fecha 2026-12-16 · autor: Claude (Claude Code) con Mauro Centurion

## 1. Qué pedía el ticket

Desde el 2026-12-16 ~20:15 UTC, `API quality › verify` falla al bajar imágenes de Docker Hub: primero `401 incorrect username or password` y, tras varios reintentos, `429 too many failed login attempts`. El workflow no hacía login, así que las credenciales rechazadas venían del runner hospedado de GitHub, no del repo (mismo runner 2.338.2 e imagen `ubuntu-24.04` 20261129.29.1 que el run de `develop` de las 19:49, que pasó).

Criterios de aceptación:
- Paso `docker/login-action@v4` después del checkout, con los secrets `DOCKERHUB_USERNAME` y `DOCKERHUB_TOKEN`.
- Sin secrets configurados, el paso se saltea y el job se comporta como antes.
- Con secrets, `verify` baja las imágenes y pasa "Build the isolated development image".
- Ningún valor secreto en código, informe, PR ni logs.

Fuera de alcance: crear el token y cargar los secrets, mirror de imágenes (`mirror.gcr.io`/GHCR), otros workflows.

## 2. Qué se implementó

- [`.github/workflows/api.yml`](../../.github/workflows/api.yml), job `verify`:
  - `env.DOCKERHUB_USERNAME` a nivel de job, tomado del secret. Hace falta porque el contexto `secrets` no se puede usar en el `if` de un paso.
  - Paso "Log in to Docker Hub" (`docker/login-action@v4`, última versión publicada al 2026-12-16), justo después del checkout y antes de cualquier `docker`. Corre solo si `DOCKERHUB_USERNAME` no está vacío.
- Flujo: el login escribe las credenciales de la cuenta propia para `docker.io` en la configuración de Docker del runner; `docker compose build`, `up` y `docker run` posteriores las usan en lugar de las del runner.
- Configuración nueva (sin valores): secrets de repositorio `DOCKERHUB_USERNAME` y `DOCKERHUB_TOKEN` (token de acceso de Docker Hub de solo lectura). **Todavía no están cargados.**

## 3. Por qué esta solución

- Es la acción oficial de Docker y la forma estándar de autenticar pulls en Actions; no agrega dependencias al proyecto.
- El `if` mantiene el CI igual que antes mientras no existan los secrets, para no romper PRs.
- Alternativas descartadas por ahora: esperar a que se arregle solo (no protege de que se repita), mover las imágenes a un mirror o a GHCR (más cambios: Dockerfile, `compose.yaml` y la imagen de redocly; queda como posible ticket aparte).
- Límite conocido: en PRs desde forks los secrets no están disponibles, así que el paso se saltea y esos PRs dependen de las credenciales del runner como antes. Hoy todos los PRs salen del mismo repo.

## 4. Cómo se verificó

- El YAML editado se parsea con `js-yaml`: el job tiene el `env` y el paso de login queda segundo, después de `actions/checkout@v4`.
- **No verificado todavía en GitHub Actions:** falta push, cargar los secrets y un run de `verify` que pase el build de la imagen. Sin secrets, el paso debería aparecer como salteado.
- Sin cambios de código PHP/TS ni de datos: no aplican tests, Pint, PHPStan ni las revisiones `tenant-isolation-reviewer`/`llm-security-reviewer`.

## 5. Pendientes y riesgos

- Una persona tiene que crear el token de Docker Hub (solo lectura) y cargar `DOCKERHUB_USERNAME` y `DOCKERHUB_TOKEN` en GitHub → Settings → Secrets and variables → Actions.
- PR #258 (EVP-L02) solo se beneficia cuando este cambio esté en `develop`.
- Ningún otro workflow (`web.yml`, `evals.yml`, `guard.yml`, `ticket-branch.yml`) usa Docker, así que no necesitan este cambio.
- Si el token es inválido, el paso de login falla con un error claro en lugar de un 401 en medio del build.
