# Deploy en el VPS Hostinger — Producción y Staging (EVP-300 / EVP-324)

Stacks en el VPS:
- **Producción (`DEPLOY_ENV=production`):** `/opt/everprop` · `everprop.app` (panel) y `api.everprop.app` (API).
- **Staging (`DEPLOY_ENV=staging`):** `/opt/everprop-staging` · `staging.everprop.app` (panel) y `api-staging.everprop.app` (API).
- El TLS y los puertos 80/443 los maneja el nginx de borde compartido con otros clientes (`arcometal_nginx`). Este kit no toca nginx.

| Archivo | Para qué |
|---|---|
| `.github/workflows/deploy-vps.yml` | Pipeline automático en GitHub Actions: compila las imágenes en el runner (protege al VPS de 0 swap), las sube por SSH y ejecuta `remote-deploy.sh`. |
| `deploy.ps1` / `deploy.sh` | Se corren en tu máquina. Empaquetan el código de un ref (`git archive`), lo suben y llaman al script remoto. |
| `remote-deploy.sh` | Corre en el VPS con sudo. Soporta `DEPLOY_ENV=production\|staging`, omite compilar si recibe imágenes precompiladas (`SKIP_BUILD=1`), verifica forwards, hace backup, cambia de versión, valida salud y vuelve atrás solo si falla. |
| `panel.Dockerfile` | Imagen del panel Next.js. La URL de la API queda fija en el build. |
| `compose.yaml` | Copia de `/opt/everprop/compose.yaml`. El script no la sobrescribe: si difiere, solo avisa. |

## Requisitos

- Acceso SSH al VPS con sudo y un alias `everprop-vps` en `~/.ssh/config` (otro host: `-VpsHost` o `VPS=`).
- El kit sale de lo commiteado en la rama actual (`HEAD`). El código sale del ref que se pase, por defecto `origin/main`.

## Uso

```powershell
.\deploy\vps\deploy.ps1 status
.\deploy\vps\deploy.ps1 plan -Target all                      # revisa sin tocar nada
.\deploy\vps\deploy.ps1 deploy -Target api -Ref origin/main
.\deploy\vps\deploy.ps1 rollback -Target panel
```

En Linux o macOS: `bash deploy/vps/deploy.sh plan all origin/main` (misma acción, destino y ref).

`-Target` puede ser `api` (API y worker), `panel` o `all`.

## Qué hace `deploy`

1. **Forwards.** Compara los forwards del release con `schema_versions`. Si falta alguno, frena la API sin tocar nada.
2. **Compilación.** Compila de a una imagen, `everprop-api:<sha>` y `everprop-panel:<sha>`, con prioridad baja. Antes de cada una exige 1500 MB libres (`MIN_MEM_MB`), porque el VPS es compartido y no tiene swap. Si la imagen ya existe, no recompila.
3. **Backup.** Si se despliega la API, corre `scripts/backup-mysql.sh`.
4. **Cambio de versión.** Etiqueta la imagen que corre como `:rollback`, la nueva como `:current`, y recrea solo esos contenedores (`--no-deps`). MySQL no se toca.
5. **Verificación.**
   - API: `/readyz` por el nginx local, `everprop:schema:verify` y `everprop:production-check --connections --webpush`.
   - Panel: `/healthz`.
6. **Vuelta atrás automática.** Si la verificación falla, vuelve a `:rollback` y termina con error.
7. **Registro.** Anota el resultado en `/opt/everprop/deploys.log` y guarda solo los últimos 3 releases en `/opt/everprop/releases`.

Las imágenes viejas no se borran solas. Cuando el disco lo pida, revisar con `docker image ls everprop-*`.

## Releases con forwards

El script **nunca aplica forwards**. Pasos:

1. Correr `plan` para ver qué falta.
2. Con autorización expresa, hacer un backup (`sudo bash /opt/everprop/scripts/backup-mysql.sh`).
3. Aplicar los forwards en orden, en `everprop-mysql`.
4. Correr `deploy`. Si se aplican los forwards antes del deploy, el código viejo tiene que tolerarlos; si no, ir con ventana.

## Lo que no hace

- No enciende el scheduler. Encenderlo activa los recordatorios de cobranza y requiere decisión explícita:
  `docker compose --profile scheduler up -d scheduler`.
- No cambia `api.env` ni secretos. Para rotarlos, editar `/opt/everprop/api.env` y correr
  `docker compose --profile backend up -d --force-recreate api worker`.
- No copia los backups fuera del VPS (EVP-187).

## Deploy automático con GitHub Actions (EVP-324)

El workflow `.github/workflows/deploy-vps.yml` opera ambos entornos con concurrencia global (`group: deploy-vps`):

- **Staging (`develop`):** cada `push` a `develop` que toque `everprop-api/**`, `everprop-public/**` o `deploy/vps/**` compila las imágenes en GitHub Actions y despliega automáticamente en `/opt/everprop-staging`.
- **Producción (`main`):** cada `push` a `main` entra al environment `production` y **espera aprobación manual** (Required Reviewers) antes de tocar `/opt/everprop`.
- **Manual (`workflow_dispatch`):** permite correr `plan`, `deploy`, `rollback` o `status` sobre `staging` o `production` (`all` / `api` / `panel`).

### Configuración única (fuera de Git)

1. **En el VPS** (crear usuario SSH dedicado `deploy-ci` con llave Ed25519):
   ```bash
   sudo adduser --disabled-password --gecos "GitHub Actions Deploy" deploy-ci
   sudo mkdir -p /home/deploy-ci/.ssh
   # Pegar la clave pública en /home/deploy-ci/.ssh/authorized_keys (permisos 700 / 600)
   ```
   Agregar en `/etc/sudoers.d/everprop-deploy-ci` (permisos `0440`, validado con `visudo -cf`):
   ```text
   deploy-ci ALL=(root) NOPASSWD: /usr/bin/docker load, /usr/bin/setsid *
   ```
2. **En GitHub (`Settings → Environments`):**
   - Crear los environments `staging` y `production`.
   - En `production`, activar **Required reviewers** con los aprobadores de despliegue.
   - Cargar en ambos environments (o a nivel repositorio si comparten acceso) los secrets:
     - `VPS_HOST`: IP o hostname del VPS Hostinger.
     - `VPS_PORT`: puerto SSH (opcional, por defecto `22`).
     - `VPS_USER`: `deploy-ci`.
     - `VPS_SSH_KEY`: clave privada Ed25519 correspondiente a `deploy-ci`.
     - `VPS_HOST_KEY`: salida de `ssh-keyscan -p <puerto> <VPS_HOST>` (host key fijada, sin `StrictHostKeyChecking=no`).

## Railway y Vercel

Railway (`awake-dedication`) y Vercel (`ever-prop-bellomo`) siguen conectados a `main`:
- **Railway:** desactivar su deploy automático, porque la base de Railway quedó en solo lectura.
- **Vercel:** redirige a `everprop.app` por una regla de firewall, así que su build no afecta.
