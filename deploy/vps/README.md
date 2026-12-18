# Deploy de producción en el VPS Hostinger (EVP-300)

Producción corre en `/opt/everprop` del VPS:
- `everprop.app` sirve el panel y `api.everprop.app` la API.
- El TLS y los puertos 80/443 los maneja el nginx de borde compartido con otros clientes (`arcometal_nginx`). Este kit no toca nginx.

| Archivo | Para qué |
|---|---|
| `deploy.ps1` / `deploy.sh` | Se corren en tu máquina. Empaquetan el código de un ref (`git archive`), lo suben y llaman al script remoto. |
| `remote-deploy.sh` | Corre en el VPS con sudo. Compila, hace backup, cambia de versión, verifica y vuelve atrás solo si algo falla. |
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

## Railway y Vercel

Railway (`awake-dedication`) y Vercel (`ever-prop-bellomo`) siguen conectados a `main`:
- **Railway:** desactivar su deploy automático, porque la base de Railway quedó en solo lectura.
- **Vercel:** redirige a `everprop.app` por una regla de firewall, así que su build no afecta.
