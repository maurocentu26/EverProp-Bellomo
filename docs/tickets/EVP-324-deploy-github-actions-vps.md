# EVP-324 — Automatizar deploy a staging y producción en VPS Hostinger con GitHub Actions

Rama `ticket/EVP-324-deploy-github-actions-vps` · base `origin/develop` · fecha 2026-12-20 · autor (agente Antigravity + Mauro Centurión)

## 1. Qué pedía el ticket
Configurar el pipeline de despliegue automático con GitHub Actions hacia el VPS Hostinger para ambos entornos:
- **Staging** (`staging.everprop.app` / `/opt/everprop-staging`): automático en `push` a `develop`.
- **Producción** (`everprop.app` / `/opt/everprop`): automático en `push` a `main`, frenado por aprobación manual en GitHub Environment (`production` con Required Reviewers).
- **Compilación en GitHub Actions** y transferencia de imágenes al VPS para evitar consumir RAM en el VPS compartido (~2.4 GB libres, 0 MB de swap).
- Soporte de disparo manual (`workflow_dispatch`) para ejecutar `plan`, `deploy`, `rollback` o `status`.

Fuera de alcance: aplicar forwards SQL automáticamente, encender el scheduler o modificar secretos/nginx del VPS.

## 2. Qué se implementó
- `deploy/vps/remote-deploy.sh`:
  - Parametrización por `DEPLOY_ENV=production|staging` (por defecto `production`, 100 % compatible con `deploy.ps1` / `deploy.sh`):
    - `production`: `/opt/everprop`, `everprop-*`, `everprop.app` / `api.everprop.app`, `HEALTHCHECK_MODE=edge`, `REQUIRE_BACKUP=1`.
    - `staging`: `/opt/everprop-staging`, `everprop-staging-*`, `staging.everprop.app` / `api-staging.everprop.app`, `HEALTHCHECK_MODE=internal` (valida `/readyz` con `Host: api-staging.everprop.app` y `/login` en `127.0.0.1:3000` dentro de los contenedores para no fallar con el `401` del Basic Auth de nginx; `/healthz` en Next.js hace rewrite hacia `api-staging`), `REQUIRE_BACKUP=0` si aún no existe `scripts/backup-mysql.sh`.
  - Soporte explícito de `SKIP_BUILD=1` para fallar de forma segura si falta la imagen precompilada en lugar de lanzar un `docker build` en el VPS.
- `deploy/vps/deploy.sh`:
  - Pasa `DEPLOY_ENV` al script remoto y aísla el directorio temporal por entorno (`/tmp/everprop-deploy-${DEPLOY_ENV}`).
- `.github/workflows/deploy-vps.yml`:
  - Triggers: `push` a `develop` (staging), `push` a `main` (production con gate de environment) y `workflow_dispatch` (`plan|deploy|rollback|status`, `staging|production`, `all|api|panel`).
  - Concurrencia global `group: deploy-vps` (`cancel-in-progress: false`).
  - Compila imágenes Docker en el runner de GitHub Actions con Buildx + caché `type=gha`, las comprime (`docker save | gzip -1`), las transfiere por `scp` con host key fijada (`StrictHostKeyChecking=yes`) y las carga con `docker load` antes de invocar `remote-deploy.sh` desacoplado con `setsid`.
- `deploy/vps/README.md`:
  - Documentación completa de ambos entornos y guía única de alta de `deploy-ci` en el VPS + Environments y secrets en GitHub (`VPS_HOST`, `VPS_PORT`, `VPS_USER`, `VPS_SSH_KEY`, `VPS_HOST_KEY`).

## 3. Por qué esta solución
- Reutiliza `remote-deploy.sh` y todas sus garantías de producción (`EVP-300`): chequeo de forwards contra `schema_versions` sin aplicarlos, `flock`, backup de MySQL, verificación post-deploy y rollback automático a `:rollback`.
- Compilar en GitHub Actions elimina el riesgo de OOM en el VPS compartido de 8 GB sin swap.
- Usar `HEALTHCHECK_MODE=internal` en staging evita exponer credenciales de Basic Auth en scripts o abrir `/healthz` sin autorización.

## 4. Cómo se verificó
- Relevamiento de solo lectura sobre el VPS (`everprop-vps`): confirmados `/opt/everprop-staging`, `compose.yaml`, contenedores `everprop-staging-*`, dominios `staging.everprop.app` / `api-staging.everprop.app`, Basic Auth (`401` en borde) y respuesta `200` interna de `everprop-staging-api` con `Host: api-staging.everprop.app`.
- Validación YAML de `.github/workflows/deploy-vps.yml` con `js-yaml`: **OK**.
- Validación de sintaxis `bash -n` en `deploy/vps/remote-deploy.sh` y `deploy/vps/deploy.sh`: **OK**.
- Prueba en vivo en GitHub Actions (run `50723088907`):
  - Primera corrida: compilación en Actions, transferencia SSH con `deploy-ci`, `docker load`, `/readyz` y `schema:verify` OK; falló `production-check --webpush` por falta de claves VAPID en `/opt/everprop-staging/api.env`.
  - Tras generar claves VAPID propias de staging (con backup) y relanzar: `everprop-staging-api` y `everprop-staging-worker` pasaron 46/46 checks en verde (`d08396f`). El panel falló porque `/healthz` en Next.js hace rewrite a `api-staging.everprop.app/healthz` (401 por Basic Auth), mientras `/login` respondió `200`; corregido en `wait_healthy_internal_panel`.

## 5. Pendientes y riesgos
- Antes del primer disparo real desde Actions, completar la configuración única de `deploy/vps/README.md` (usuario `deploy-ci` + `sudoers` en el VPS, Environments `staging` y `production` con Required Reviewers y los 5 secrets en GitHub).
- En cada release con forwards SQL pendientes, el workflow frenará la API hasta que los forwards se apliquen con backup y autorización expresa (`AGENTS.md`).
- Push de la rama y apertura de PR hacia `develop` quedan sujetos a autorización expresa del usuario.
