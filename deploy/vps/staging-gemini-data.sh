#!/usr/bin/env bash
set -euo pipefail

die() { printf 'ERROR [staging QA data]: %s\n' "$*" >&2; exit 1; }
docker_local() { docker --host unix:///var/run/docker.sock "$@"; }

[[ ${DEPLOY_ENV:-} == staging ]] || die 'se requiere DEPLOY_ENV=staging'
[[ $# -ge 2 && $# -le 4 && -f $1 && $2 =~ ^[a-f0-9]{64}$ ]] || die 'se requieren el SQL de QA y su SHA-256'
schema_source=$1
schema_hash=$2
revision=${3:-}
[[ -z $revision || $revision =~ ^[a-f0-9]{40}$ ]] || die 'la revisión de QA debe ser completa'
profile=${4:-}
[[ -z $profile || ( $profile == compact && -n $revision ) ]] || die 'el perfil compacto requiere una revisión de QA'
printf '%s  %s\n' "$schema_hash" "$schema_source" | sha256sum --check --status || die 'el SQL de QA cambió en la transferencia'

kit=$(cd "$(dirname "$0")" && pwd)
state=${E2E_GEMINI_DATA_DIR:-/opt/everprop-staging/gemini-qa-data}
project=everprop-staging-e2e-data
volume=${project}_qa_mysql
[[ $state == /* && ! -L $state ]] || die 'el directorio de QA debe ser absoluto y privado'
mkdir -p -m 0700 -- "$state"
[[ -O $state && $(stat -c %a -- "$state") == 700 ]] || die 'el directorio de QA debe pertenecer al operador y tener modo 0700'
exec 9>"$state/setup.lock"
flock -n 9 || die 'ya se está preparando la base descartable'

data_dir=$state
active_revision="$state/database-active"
overlay=()
if [[ -n $revision ]]; then
    data_dir="$state/database-$revision"
    mkdir -p -m 0700 -- "$data_dir"
    [[ ! -L $data_dir && -O $data_dir && $(stat -c %a -- "$data_dir") == 700 ]] ||
        die 'el directorio de la revisión debe ser privado'
    volume="${project}_qa_mysql_$revision"
    export E2E_GEMINI_MYSQL_VOLUME="$volume"
    overlay=(-f "$data_dir/staging-gemini-data-volume.compose.yaml")
fi
[[ ! -L $active_revision ]] || die 'la referencia de la base activa debe ser un archivo privado'
if [[ -f $active_revision ]]; then
    [[ -O $active_revision && $(stat -c %a -- "$active_revision") == 600 ]] ||
        die 'la referencia de la base activa debe pertenecer al operador'
    [[ -n $revision ]] || die 'indicar la revisión al operar sobre una base de QA versionada'
fi

docker_local info --format '{{.ServerVersion}}' >/dev/null || die 'Docker local no está disponible'
volume_identity=$(docker_local volume inspect --format '{{index .Labels "com.docker.compose.project"}}|{{index .Labels "com.docker.compose.volume"}}' "$volume" 2>/dev/null || true)
network_identity=$(docker_local network inspect --format '{{.Internal}}|{{index .Labels "com.docker.compose.project"}}' "$project" 2>/dev/null || true)
[[ -z $volume_identity || $volume_identity == "$project|qa_mysql" ]] || die 'el volumen pertenece a otro proyecto'
[[ -z $network_identity || $network_identity == "true|$project" ]] || die 'la red de QA no pertenece al proyecto aislado'

export E2E_GEMINI_SCHEMA_FILE="$data_dir/schema.sql"
export E2E_GEMINI_MYSQL_ENV_FILE="$data_dir/mysql.env"
compose_file="$data_dir/staging-gemini-data.compose.yaml"
if [[ -n $volume_identity ]]; then
    [[ -f $E2E_GEMINI_SCHEMA_FILE && -f $E2E_GEMINI_MYSQL_ENV_FILE && -f $compose_file ]] ||
        die 'la instancia existente requiere sus archivos de inicialización originales'
else
    memory_mib=$(awk '/^MemAvailable:/ {print int($2/1024)}' /proc/meminfo)
    [[ ${memory_mib:-0} -ge 768 ]] || die 'se requieren 768 MiB disponibles para iniciar MySQL y Redis de QA'
fi

persist_file() {
    local input=$1 destination=$2 mode=$3
    [[ ! -L $destination ]] || die 'se encontró un enlace en el directorio de QA'
    if [[ -e $destination ]]; then
        cmp -s -- "$input" "$destination" || die "el archivo de QA existente $(basename "$destination") difiere"
    else
        install -m "$mode" -- "$input" "$destination"
    fi
}
persist_file "$schema_source" "$E2E_GEMINI_SCHEMA_FILE" 0644
persist_file "$kit/staging-gemini-data.compose.yaml" "$compose_file" 0600
persist_file "$kit/staging-gemini-data-grant.sql" "$data_dir/staging-gemini-data-grant.sql" 0644
if [[ ${#overlay[@]} != 0 ]]; then
    persist_file "$kit/staging-gemini-data-volume.compose.yaml" "${overlay[1]}" 0600
fi

compact_compose="$data_dir/staging-gemini-data-compact.compose.yaml"
if [[ -e $compact_compose || -L $compact_compose ]]; then
    [[ -n $revision ]] || die 'la configuración compacta requiere un volumen versionado'
    profile=compact
elif [[ $profile == compact ]]; then
    [[ -z $volume_identity ]] || die 'el perfil compacto no se aplica a una base ya inicializada'
fi
if [[ $profile == compact ]]; then
    persist_file "$kit/staging-gemini-data-compact.cnf" "$data_dir/staging-gemini-data-compact.cnf" 0644
    persist_file "$kit/staging-gemini-data-compact.compose.yaml" "$compact_compose" 0600
    overlay+=(-f "$compact_compose")
fi

[[ ! -L $E2E_GEMINI_MYSQL_ENV_FILE ]] || die 'se encontró un enlace en las credenciales de QA'
if [[ ! -e $E2E_GEMINI_MYSQL_ENV_FILE ]]; then
    secret_file=$(mktemp "$data_dir/.mysql.env.XXXXXXXX")
    trap 'rm -f -- "$secret_file"' EXIT
    root_password=$(openssl rand -hex 24)
    app_password=$(openssl rand -hex 24)
    printf 'MYSQL_ROOT_PASSWORD=%s\nMYSQL_PASSWORD=%s\n' "$root_password" "$app_password" > "$secret_file"
    mv -- "$secret_file" "$E2E_GEMINI_MYSQL_ENV_FILE"
    unset root_password app_password
fi
[[ -O $E2E_GEMINI_MYSQL_ENV_FILE && $(stat -c %a -- "$E2E_GEMINI_MYSQL_ENV_FILE") == 600 ]] || die 'las credenciales deben tener modo 0600'

if [[ -n $revision && ( ! -f $active_revision || $(cat "$active_revision") != "$revision" ) ]]; then
    current_mysql="$project-mysql-1"
    current_volume=""
    if [[ $(docker_local ps --filter "name=^/$current_mysql$" --filter "label=com.docker.compose.project=$project" --format '{{.Names}}') == "$current_mysql" ]]; then
        current_volume=$(docker_local inspect --format '{{range .Mounts}}{{if eq .Destination "/var/lib/mysql"}}{{.Name}}{{end}}{{end}}' "$current_mysql")
    fi
    if [[ -n $current_volume && $current_volume != "$volume" ]]; then
        settled=$(docker_local exec "$current_mysql" sh -ec '
            MYSQL_PWD="$MYSQL_PASSWORD" exec mysql --protocol=TCP -h 127.0.0.1 -u everprop_e2e \
                --batch --skip-column-names everprop_staging_e2e -e "$1"
        ' mysql "SELECT (SELECT COUNT(*) FROM jobs) + (SELECT COUNT(*) FROM chatbot_runs WHERE status='STARTED') + (SELECT COUNT(*) FROM usage_ledger WHERE status IN ('RESERVED','UNKNOWN'))")
        [[ $settled == 0 ]] || die 'la revisión anterior tiene trabajos o consumos sin conciliar'
    fi
    # Recreate only the private test runtime. Its prior data volume and review files remain available.
    if [[ $current_volume != "$volume" ]]; then
        for owner in everprop-staging-e2e-runtime everprop-staging-e2e-fixtures "$project"; do
            mapfile -t running < <(docker_local ps --filter "label=com.docker.compose.project=$owner" --format '{{.ID}}')
            if [[ ${#running[@]} != 0 ]]; then docker_local stop --time 20 "${running[@]}" >/dev/null; fi
        done
    fi
fi

compose() { docker_local compose --project-name "$project" -f "$compose_file" "${overlay[@]}" "$@"; }
compose up -d --pull missing --wait --wait-timeout 180
[[ $(docker_local network inspect --format '{{.Internal}}|{{index .Labels "com.docker.compose.project"}}' "$project") == "true|$project" ]] ||
    die 'la red de datos resultante no está aislada'
for service in mysql redis; do
    container=$(compose ps -q "$service")
    bindings=$(docker_local inspect --type container --format '{{len .HostConfig.PortBindings}}' "$container")
    [[ $bindings == 0 ]] || die "el servicio $service publicó un puerto"
done

if [[ $profile == compact ]]; then
    durability=$(compose exec -T mysql sh -c '
        MYSQL_PWD="$MYSQL_PASSWORD" exec mysql --protocol=TCP -h 127.0.0.1 -u everprop_e2e \
            --batch --skip-column-names -e "$1"
    ' mysql 'SELECT @@innodb_redo_log_capacity, @@innodb_flush_log_at_trx_commit, @@sync_binlog, @@log_bin')
    [[ $durability == $'33554432\t1\t1\t1' ]] || die 'MySQL no acreditó el tamaño de redo y la durabilidad de la base de QA'
fi

if [[ -z $volume_identity ]]; then
    witness=$(compose exec -T mysql sh -c '
        MYSQL_PWD="$MYSQL_PASSWORD" exec mysql --protocol=TCP -h 127.0.0.1 -u everprop_e2e \
            --batch --skip-column-names everprop_staging_e2e -e "$1"
    ' mysql 'SELECT (SELECT COUNT(*) FROM tenants), (SELECT COUNT(*) FROM users)')
    [[ $witness == $'0\t0' ]] || die 'la base descartable inicial no quedó vacía'
fi
if [[ -n $revision ]]; then
    selection=$(mktemp "$state/.database-active.XXXXXXXX")
    printf '%s\n' "$revision" > "$selection"
    mv -- "$selection" "$active_revision"
fi
printf 'staging-qa-data ready project=%s schema=%s\n' "$project" "$schema_hash"
