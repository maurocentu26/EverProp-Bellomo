# EVP-300: deploy de producción en el VPS Hostinger

- **Rama:** `ticket/EVP-300-deploy-vps`
- **Fecha:** 2026-12-18
- **Autoría:** Claude Code, con Mauro

Esta rama cubre una parte de EVP-300. El ticket es la migración completa y lo tiene Ramiro.

## 1. Qué pedía el ticket

EVP-300 migra producción de Railway a `everprop.app`, en el VPS Hostinger. El corte se hizo el 2026-12-18. Desde entonces Bellomo trabaja en el VPS y la base de Railway quedó en solo lectura.

Entre los riesgos, el ticket marca que `scripts/deploy.sh` está escrito para Caddy, mientras que el VPS usa un nginx compartido con otros clientes. Esta rama deja en el repo una forma de desplegar `main` en el VPS. Sin ella, las releases pendientes (#264 y #246) se compilan y etiquetan a mano.

**Fuera de alcance:**
- El staging en el VPS.
- La copia de backups fuera del VPS (EVP-187).
- Aplicar forwards.
- Desactivar el deploy automático de Railway.
- Automatizar el deploy desde GitHub Actions.

## 2. Qué se implementó

Todo está en `deploy/vps/`:

- **[remote-deploy.sh](../../deploy/vps/remote-deploy.sh).** Corre en el VPS con sudo. Tiene cuatro acciones:
  - **`plan`:** sin tocar nada, informa qué forwards de la release faltan en `schema_versions`, cuánta memoria y disco hay libres y si el compose del VPS difiere del repo.
  - **`deploy`:**
    1. Si faltan forwards, frena la API.
    2. Compila las imágenes `everprop-api:<sha>` y `everprop-panel:<sha>` de a una, con `nice`. Antes de cada una exige 1500 MB libres.
    3. Hace el backup con `scripts/backup-mysql.sh`.
    4. Etiqueta la versión que corre como `:rollback` y la nueva como `:current`.
    5. Recrea solo `api` y `worker`, o solo `panel`, con `--no-deps`.
    6. Verifica:
       - **API:** `/readyz` por el nginx local, `schema:verify` y `production-check --connections --webpush`.
       - **Panel:** `/healthz`.
    7. Si la verificación falla, vuelve solo a `:rollback`.
    8. Anota cada deploy en `/opt/everprop/deploys.log` y guarda los últimos 3 releases.
  - **`rollback`:** vuelve a la imagen anterior.
  - **`status`:** muestra qué versión corre y los últimos forwards aplicados.
- **[deploy.ps1](../../deploy/vps/deploy.ps1) y [deploy.sh](../../deploy/vps/deploy.sh).** Se corren en la máquina local, Windows o Linux/macOS. Empaquetan el código de un ref con `git archive` (por defecto `origin/main`) y el kit de `HEAD`, los suben por `scp` y llaman al script remoto.
- **[panel.Dockerfile](../../deploy/vps/panel.Dockerfile).** Es el Dockerfile del panel que hasta ahora existía solo en el VPS. Se usa con `-f` para no agregar archivos a `everprop-public/`, que también compila Vercel.
- **[compose.yaml](../../deploy/vps/compose.yaml).** Copia exacta de `/opt/everprop/compose.yaml`. El script no la sobrescribe.
- **[README.md](../../deploy/vps/README.md).** Es el runbook y reemplaza al de Caddy que está en el VPS.
- **`.gitattributes`.** Fuerza LF en los `.sh`, el yaml y el Dockerfile, porque con `core.autocrlf=true` llegaban con CRLF al VPS.

No hay variables nuevas ni cambios de esquema.

## 3. Por qué esta solución

- **Se reutiliza lo que ya funciona en el VPS:**
  - el compose y los contenedores;
  - `backup-mysql.sh`;
  - los comandos `everprop:schema:verify` y `everprop:production-check`.
- **El código se sube desde la máquina local** (`git archive` más `scp`) porque el VPS no tiene acceso al repo privado. Darle una deploy key queda para cuando se automatice desde Actions.
- **El kit sale de `HEAD`**, no del ref que se despliega, para poder desplegar `main` antes de que el kit llegue a `main`.
- **El script no aplica forwards.** `AGENTS.md` exige autorización expresa para aplicarlos. Además, `production-check` ya hace fallar el arranque si falta uno. El chequeo previo solo evita compilar y cortar en vano.
- **El rollback guarda una sola versión (`:rollback`).** `ponytail:` no hay historial de imágenes ni limpieza automática de imágenes; las viejas se borran a mano cuando el disco lo pida.

## 4. Cómo se verificó

Todo en el VPS de producción, sin cambiar nada: solo se usaron `plan` y `status`, y al final se borró lo que dejaron las pruebas.

- `bash -n` pasa en `remote-deploy.sh` y en `deploy.sh`, y el parser de PowerShell da 0 errores en `deploy.ps1`.
- **`status`:** la API corre `tag ensayo-71338bb` y el panel `tag ensayo-30569dc`. Los últimos forwards aplicados son `2026-12-09.001`, `2026-11-26.003` y `2026-11-14.001`.
- **`plan` sobre `main` (`71338bb`):** la base tiene todos los forwards. Memoria libre 2811 MB, disco libre 36 GB.
- **`plan` sobre `release/evp-298-catalogo-landing` (`9a39d52`):** falta solo `2026-10-22.001`.
- **`plan` sobre `release/evp-191-ia-conversaciones-a-main` (`087c570`):** faltan 16 forwards, de `2026-09-29.002` a `2026-12-13.001`.
- Un destino inválido da error y sale con 1.
- `/readyz` y `/healthz` responden 200 por `--resolve <host>:443:127.0.0.1`, la misma ruta que usa la verificación.

- Desde Windows, con el kit ya commiteado:
  - `deploy.ps1 status` da el mismo resultado que arriba.
  - `deploy.ps1 plan -Target all -Ref origin/release/evp-298-catalogo-landing` muestra API y panel pasando a `9a39d52`, y que falta solo `2026-10-22.001`.

### Primer deploy real (2026-12-18, #264 `9a39d52`)

**Antes del deploy**
- Con autorización de Mauro, backup `everprop-20261218T154611Z.sql.gz` y forward `2026-10-22.001` aplicado a mano.

**Primer intento: falló sin tocar producción**
- PowerShell 5.1 cortó el wrapper con la primera línea de stderr de `docker build`. Eso cerró el SSH y mató el script remoto mientras compilaba.
- Producción no cambió: no había imágenes nuevas ni tags movidos.
- Se corrigió en `34be3a5`: el script remoto corre con `setsid` y escribe a `run.log`, y el wrapper solo sigue ese log.

**Segundo intento: OK**
- Compiló las dos imágenes, hizo el backup y activó primero la API y después el panel.
- **API:** `/readyz` respondió 502 durante unos segundos y después OK. `schema:verify` dio PASS (61 tablas, 53 tenant, 127 FKs) y `production-check` dio todo OK, incluido `Schema: project landing`.
- **Panel:** `/healthz` OK.
- **Después del deploy:**
  - `GET /api/v1/public/landing/projects` responde 200 con `data: []`: no hay proyectos publicados.
  - `/login` del panel responde 200.
  - Contenedores con 0 reinicios, sin errores en los logs y 0 `failed_jobs`.
  - Quedan como `:rollback` las imágenes `ensayo-71338bb` y `ensayo-30569dc`.

**Sin verificar:**
- Un `rollback` real.
- `deploy.sh` de punta a punta: solo pasó `bash -n`.

El primer uso real conviene hacerlo con #264: `plan`, aplicar su forward con autorización y después `deploy`.

## 5. Pendientes y riesgos

- **Railway y Vercel siguen conectados a `main`.**
  - Antes de mergear una release, desactivar el deploy automático de Railway: su base está en solo lectura.
  - Vercel redirige a `everprop.app` por una regla de firewall.
- **Compilar en el VPS compartido sin swap tiene riesgo.** El mínimo de 1500 MB es una protección, no una garantía. Agregar swap se coordina con Ramiro.
- **El compose del VPS es la fuente real.** Si se cambia en el VPS, hay que actualizar la copia del repo; `plan` avisa si difieren.
- **`scripts/deploy.sh` y `RUNBOOK.md` del VPS (Caddy) quedan obsoletos.** No se borraron.
