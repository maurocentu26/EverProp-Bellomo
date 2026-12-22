#!/usr/bin/env bash
# Applies only the EVP-326 forward before deploying the staging candidate.
set -euo pipefail
umask 077

die() { printf 'ERROR [staging]: %s\n' "$*" >&2; exit 1; }
docker_local() { docker --host unix:///var/run/docker.sock "$@"; }

[[ "${DEPLOY_ENV:-}" == staging ]] || die 'se requiere DEPLOY_ENV=staging'
[[ "$(id -u)" == 0 ]] || die 'ejecutar como root'
[[ $# == 1 && -f "$1" ]] || die 'uso: staging-visit-forward.sh <code.tar>'

BASE=/opt/everprop-staging
NAME=everprop-staging-mysql
API_NAME=everprop-staging-api
FORWARD_DIR=everprop-api/database/schema/forward
VERSION=2026-12-21.001
MEMBER=$FORWARD_DIR/${VERSION}_project_visit_requests.sql
SHA256=ab5272602ddf266a46d608ce47808e0d7f93fd062723b77bfe376554b7d1afbf
archive=$(realpath -e -- "$1") || die 'no se pudo localizar el archivo de código'
[[ -d "$BASE" && "$(realpath -e -- "$BASE")" == "$BASE" && "$(stat -c '%u' -- "$BASE")" == 0 ]] ||
  die 'directorio base de staging inválido'
permissions=$(stat -c '%a' -- "$BASE")
(( (8#$permissions & 0022) == 0 )) || die 'el directorio base de staging admite escritura ajena'

lock="$BASE/.deploy.lock"
[[ ! -L "$lock" && ( ! -e "$lock" || -f "$lock" ) ]] || die 'lock de staging inválido'
exec 9>>"$lock"
flock -n 9 || die 'hay otra operación de staging en curso'

identity=$(docker_local inspect --type container --format '{{.Id}}|{{.Name}}|{{.State.Running}}|{{index .Config.Labels "com.docker.compose.project"}}|{{index .Config.Labels "com.docker.compose.project.working_dir"}}|{{index .Config.Labels "com.docker.compose.service"}}|{{range .Mounts}}{{if eq .Destination "/var/lib/mysql"}}{{.Type}}:{{.Name}}{{end}}{{end}}' "$NAME") ||
  die 'MySQL de staging no está disponible'
IFS='|' read -r mysql_id container running project workdir service mount <<<"$identity"
[[ "$mysql_id" =~ ^[a-f0-9]{64}$ && "$container" == "/$NAME" && "$running" == true &&
   "$project" == everprop-staging && "$workdir" == "$BASE" && "$service" == mysql ]] ||
  die 'la identidad del contenedor MySQL no corresponde a staging'

[[ "$mount" =~ ^volume:[a-zA-Z0-9][a-zA-Z0-9_.-]*$ ]] || die 'el montaje /var/lib/mysql de staging no es un volumen Compose verificable'
volume_identity=$(docker_local volume inspect --format '{{.Driver}}|{{index .Labels "com.docker.compose.project"}}|{{index .Labels "com.docker.compose.volume"}}|{{if .Options}}custom{{end}}' "${mount#volume:}") ||
  die 'no se pudieron verificar los metadatos del volumen MySQL'
[[ "$volume_identity" == 'local|everprop-staging|mysql_data|' ]] ||
  die 'el volumen /var/lib/mysql no acredita pertenecer al proyecto Compose de staging'

# Select the schema already configured inside the pinned staging container. The password stays there.
mysql_client() {
  docker_local exec -i "$mysql_id" sh -eu -c '
    : "${MYSQL_ROOT_PASSWORD:?falta la contraseña de MySQL}"
    case "${MYSQL_DATABASE:-}" in
      ""|*[!a-zA-Z0-9_]*|mysql|information_schema|performance_schema|sys) exit 1 ;;
    esac
    export MYSQL_PWD="$MYSQL_ROOT_PASSWORD"
    client=$1
    shift
    case "$client" in
      mysql)
        exec mysql --protocol=socket --user=root --batch --skip-column-names --database="$MYSQL_DATABASE" "$@"
        ;;
      mysqldump)
        exec mysqldump --protocol=socket --user=root --single-transaction --quick --no-tablespaces \
          --routines --triggers --events --hex-blob --set-gtid-purged=OFF --databases "$MYSQL_DATABASE"
        ;;
      *) exit 1 ;;
    esac
  ' sh "$@"
}

# Confirm the current API uses the same MySQL server and schema as the forward.
api_identity=$(docker_local inspect --type container --format '{{.Id}}|{{.Name}}|{{.State.Running}}|{{index .Config.Labels "com.docker.compose.project"}}|{{index .Config.Labels "com.docker.compose.project.working_dir"}}|{{index .Config.Labels "com.docker.compose.service"}}' "$API_NAME") ||
  die 'la API de staging no está disponible'
IFS='|' read -r api_id api_container api_running api_project api_workdir api_service <<<"$api_identity"
[[ "$api_id" =~ ^[a-f0-9]{64}$ && "$api_container" == "/$API_NAME" && "$api_running" == true &&
   "$api_project" == everprop-staging && "$api_workdir" == "$BASE" && "$api_service" == api ]] ||
  die 'la identidad del contenedor API no corresponde a staging'

fingerprint='SELECT SHA2(CONCAT(@@server_uuid, CHAR(58), DATABASE()), 256) AS fingerprint'
mysql_fingerprint=$(mysql_client mysql --execute="$fingerprint") || die 'no se pudo identificar la base de staging'
api_fingerprint=$(timeout 15 docker --host unix:///var/run/docker.sock exec --workdir /var/www/html "$api_id" php -r '
    require "vendor/autoload.php";
    $app = require "bootstrap/app.php";
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $row = $app["db"]->connection()->selectOne($argv[1], [], false);
    echo $row->fingerprint;
  ' -- "$fingerprint" 2>/dev/null) || die 'no se pudo confirmar la conexión a MySQL de la API de staging'
[[ "$mysql_fingerprint" =~ ^[a-f0-9]{64}$ && "$api_fingerprint" == "$mysql_fingerprint" ]] ||
  die 'la API de staging no usa la misma base a migrar'

schema_shape() {
  mysql_client mysql --execute "$(cat <<'SQL'
WITH project_fk AS (
  SELECT TABLE_NAME, CONSTRAINT_NAME
  FROM information_schema.KEY_COLUMN_USAGE
  WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_SCHEMA = DATABASE()
    AND REFERENCED_TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'projects'
  GROUP BY TABLE_NAME, CONSTRAINT_NAME
  HAVING COUNT(*) = 2 AND SUM(
    (ORDINAL_POSITION = 1 AND COLUMN_NAME = 'tenant_id' AND REFERENCED_COLUMN_NAME = 'tenant_id')
    OR (ORDINAL_POSITION = 2 AND COLUMN_NAME = 'project_id' AND REFERENCED_COLUMN_NAME = 'id')
  ) = 2
), target_check AS (
  SELECT 1 FROM information_schema.TABLE_CONSTRAINTS AS tc
  JOIN information_schema.CHECK_CONSTRAINTS AS cc
    ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
  WHERE tc.TABLE_SCHEMA = DATABASE() AND tc.TABLE_NAME = 'visit_requests'
    AND tc.CONSTRAINT_NAME = 'ck_visit_requests_target' AND tc.ENFORCED = 'YES'
    AND REGEXP_REPLACE(LOWER(cc.CHECK_CLAUSE), '[[:space:]()`]', '') IN (
      'property_idisnull<>project_idisnull', 'property_idisnull!=project_idisnull'
    )
), visit_columns AS (
  SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('visit_requests', 'visits')
)
SELECT
  EXISTS(SELECT 1 FROM schema_versions WHERE version = '2026-09-29.003'),
  EXISTS(SELECT 1 FROM schema_versions WHERE version = '2026-12-21.001'),
  EXISTS(SELECT 1 FROM visit_columns WHERE TABLE_NAME = 'visit_requests' AND COLUMN_NAME = 'project_id'),
  (
    (SELECT COUNT(*) FROM visit_columns WHERE TABLE_NAME = 'visit_requests'
      AND COLUMN_NAME IN ('property_id', 'project_id') AND COLUMN_TYPE = 'bigint unsigned' AND IS_NULLABLE = 'YES') = 2
    AND EXISTS(SELECT 1 FROM project_fk WHERE TABLE_NAME = 'visit_requests' AND CONSTRAINT_NAME = 'fk_visit_requests_project')
    AND EXISTS(SELECT 1 FROM target_check)
  ),
  EXISTS(SELECT 1 FROM visit_columns WHERE TABLE_NAME = 'visits' AND COLUMN_NAME = 'project_id'),
  (
    EXISTS(SELECT 1 FROM visit_columns WHERE TABLE_NAME = 'visits'
      AND COLUMN_NAME = 'project_id' AND COLUMN_TYPE = 'bigint unsigned' AND IS_NULLABLE = 'YES')
    AND EXISTS(SELECT 1 FROM project_fk WHERE TABLE_NAME = 'visits' AND CONSTRAINT_NAME = 'fk_visits_project')
  )
SQL
)"
}

# Derive the same registered forward list as remote-deploy.sh, without unpacking any archive paths.
members=$(tar --list --file "$archive" --wildcards --no-recursion -- "$FORWARD_DIR/*.sql") ||
  die 'no se pudieron enumerar los forwards del artefacto'
mapfile -t forward_members <<<"$members"
declare -A seen=()
for path in "${forward_members[@]}"; do
  [[ "$path" =~ ^everprop-api/database/schema/forward/[0-9]{4}-[0-9]{2}-[0-9]{2}\.[0-9]{3}_[a-zA-Z0-9_.-]+\.sql$ ]] ||
    die 'ruta de forward inesperada en el artefacto'
  [[ -z "${seen[$path]:-}" ]] || die 'hay forwards repetidos en el artefacto'
  seen["$path"]=listed
done
[[ "${seen[$MEMBER]:-}" == listed ]] || die 'el artefacto no contiene el forward autorizado'

manifest=$(tar --extract --file "$archive" --to-command '
  if grep -F "INTO schema_versions" >/dev/null; then
    printf "registered %s\n" "$TAR_FILENAME"
  else
    rc=$?
    [ "$rc" -eq 1 ] || exit "$rc"
    printf "baseline %s\n" "$TAR_FILENAME"
  fi
' -- "${forward_members[@]}") || die 'no se pudo relevar el registro de los forwards del artefacto'
applied=$(mysql_client mysql --execute='SELECT version FROM schema_versions') || die 'no se pudo leer schema_versions de staging'
while read -r kind path; do
  [[ -n "$path" && "${seen[$path]:-}" == listed && ( "$kind" == registered || "$kind" == baseline ) ]] ||
    die 'el artefacto no pudo acreditar sus forwards como archivos regulares'
  seen["$path"]=checked
  if [[ "$kind" == registered && "$path" != "$MEMBER" ]]; then
    required=${path##*/}
    required=${required%%_*}
    grep -qxF "$required" <<<"$applied" || die "falta el forward previo $required; solo se autorizó $VERSION"
  fi
done <<<"$manifest"
for path in "${forward_members[@]}"; do
  [[ "${seen[$path]}" == checked ]] || die 'el artefacto contiene un forward que no es un archivo regular'
done

backup_dir="$BASE/staging-migration-backups"
if [[ ! -e "$backup_dir" ]]; then
  mkdir -m 700 -- "$backup_dir"
fi
[[ -d "$backup_dir" && ! -L "$backup_dir" && "$(stat -c '%u:%a' -- "$backup_dir")" == 0:700 ]] ||
  die 'el directorio de backups debe ser privado y pertenecer a root'

forward=$(mktemp "$backup_dir/.forward-2026-12-21.001.XXXXXX")
trap 'rm -- "$forward"' EXIT
tar --extract --to-stdout --file "$archive" -- "$MEMBER" >"$forward" || die 'no se encontró el forward autorizado en el artefacto'
printf '%s  %s\n' "$SHA256" "$forward" | sha256sum --check --status || die 'SHA256 del forward incorrecto'

shape=$(schema_shape) || die 'no se pudo leer el esquema de staging'
[[ "$shape" =~ ^[01]$'\t'[01]$'\t'[01]$'\t'[01]$'\t'[01]$'\t'[01]$ ]] || die 'respuesta de esquema inesperada'
read -r baseline registered requests_has requests_ok visits_has visits_ok <<<"$shape"
[[ "$baseline" == 1 ]] || die 'falta el forward previo del runtime de conversaciones'
[[ "$requests_has" == "$requests_ok" && "$visits_has" == "$visits_ok" ]] ||
  die 'el esquema contiene cambios parciales incompatibles; revisar antes de aplicar'
if [[ "$registered" == 1 ]]; then
  [[ "$requests_ok" == 1 && "$visits_ok" == 1 ]] || die 'el registro del forward no coincide con el esquema'
  echo 'Staging ya tiene 2026-12-21.001 y su esquema está verificado.'
  exit 0
fi

db_bytes=$(mysql_client mysql --execute='SELECT COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()') ||
  die 'no se pudo estimar el tamaño de la base de staging'
backup_free=$(df -Pk -- "$backup_dir" | awk 'END {print $4}')
mysql_free=$(docker_local exec "$mysql_id" df -Pk /var/lib/mysql | awk 'END {print $4}')
for size in "$db_bytes" "$backup_free" "$mysql_free"; do
  [[ "$size" =~ ^[0-9]{1,15}$ ]] || die 'no se pudo comprobar el espacio disponible'
done
# SQL dump, potential ALTER TABLE copy and margin, even when both paths share a filesystem.
(( 10#$backup_free * 1024 >= 3 * 10#$db_bytes + 512 * 1024 * 1024 )) || die 'espacio insuficiente para el backup de staging'
(( 10#$mysql_free * 1024 >= 10#$db_bytes + 256 * 1024 * 1024 )) || die 'espacio insuficiente en el volumen MySQL de staging'

pending=$(mktemp "$backup_dir/pre-2026-12-21.001-$(date -u +%Y%m%dT%H%M%SZ)-XXXXXX.sql.gz.pending")
mysql_client mysqldump | gzip -1 >"$pending" || die 'falló el backup; se conserva el archivo pendiente para diagnóstico'
gzip -dc -- "$pending" | awk '
  /^CREATE TABLE `schema_versions`/ { schema = 1 }
  /^-- Dump completed on / { complete = 1 }
  END { exit !(schema && complete) }
' || die 'el backup no pasó la verificación de integridad'
backup="${pending%.pending}"
mv -- "$pending" "$backup" || die 'no se pudo guardar el backup verificado'
printf 'Backup de staging verificado en %s\n' "$backup"

mysql_client mysql <"$forward" || die 'falló el forward; se conserva el backup de staging'
[[ "$(schema_shape)" == $'1\t1\t1\t1\t1\t1' ]] || die 'la verificación posterior del forward de staging falló'
echo 'Staging 2026-12-21.001 aplicado y verificado.'
