#!/usr/bin/env bash
set -euo pipefail
umask 077

die() { printf 'ERROR [staging QA activation]: %s\n' "$*" >&2; exit 1; }
docker_local() { docker --host unix:///var/run/docker.sock "$@"; }
[[ ${DEPLOY_ENV:-} == staging && ( $# == 5 || $# == 6 || $# == 7 || $# == 12 ) && $3 =~ ^[a-f0-9]{40}$ ]] || die 'se requiere staging y una release derivada'
reuse_from=${6:-}
[[ -z $reuse_from || $reuse_from =~ ^[a-f0-9]{40}$ ]] || die 'revisión de origen inválida'
pinned_database=${7:-}
[[ $# != 7 || ( -n $reuse_from && $pinned_database =~ ^[a-f0-9]{40}$ ) ]] || die 'revisión física esperada inválida'

if [[ $# == 12 ]]; then
    [[ -n $reuse_from && ( $pinned_database == - || $pinned_database =~ ^[a-f0-9]{40}$ ) ]] ||
        die 'la medición por fases requiere reutilizar una base privada'
    if [[ $pinned_database == - ]]; then pinned_database=; fi
    widget_artifacts=$8
    widget_scratch=$9
    reserve=${10}
    containerd_root=${11}
    browser_digest=${12}
    [[ $widget_scratch =~ ^[1-9][0-9]{0,14}$ ]] || die 'presupuesto de trabajo del widget inválido'
    if [[ $containerd_root == - ]]; then containerd_root=; fi
fi
kit=$(cd "$(dirname "$0")" && pwd)
state=${E2E_GEMINI_DATA_DIR:-/opt/everprop-staging/gemini-qa-data}
[[ $state == /* && -d $state && ! -L $state && -O $state && $(stat -c %a -- "$state") == 700 ]] || die 'directorio de QA inválido'
if [[ -n $reuse_from ]]; then
    exec 9>"$state/setup.lock"
    flock -n 9 || die 'hay otra operación de QA'
fi
active="$state/database-active"
[[ -f $active && ! -L $active && -O $active && $(stat -c %a -- "$active") == 600 ]] || die 'falta la referencia privada anterior'
database_revision=$(cat "$active")
[[ $database_revision =~ ^[a-f0-9]{40}$ ]] || die 'revisión física de MySQL inválida'
[[ -z $pinned_database || $database_revision == "$pinned_database" ]] || die 'no coincide la base física de QA esperada'
runtime_dir="$state/runtime"
data_dir="$state/database-$database_revision"
data_project=everprop-staging-e2e-data
runtime_project=everprop-staging-e2e-runtime
fixtures_project=everprop-staging-e2e-fixtures
previous=$(docker_local inspect --type container --format '{{index .Config.Labels "org.opencontainers.image.revision"}}' "$runtime_project-api-1")
[[ $previous =~ ^[a-f0-9]{40}$ && $previous != "$3" ]] || die 'se requiere una revisión anterior distinta'
if [[ -n $reuse_from ]]; then
    [[ $reuse_from == "$previous" && -f $1 && ! -L $1 && $2 =~ ^[a-f0-9]{64}$ ]] || die 'no coincide el QA de origen o su SQL'
    printf '%s  %s\n' "$2" "$1" | sha256sum --check --status || die 'el SQL transferido cambió'
    cmp -s -- "$1" "$data_dir/schema.sql" || die 'el SQL de la base activa difiere'
    for recipe in staging-gemini-data.compose.yaml staging-gemini-data-volume.compose.yaml \
        staging-gemini-data-compact.compose.yaml staging-gemini-data-compact.cnf staging-gemini-data-grant.sql; do
        cmp -s -- "$kit/$recipe" "$data_dir/$recipe" || die "cambió la receta de la base: $recipe"
    done
fi

preflight() {
    E2E_GEMINI_PRIVATE_QA=1 E2E_GEMINI_VERIFY_FIXTURE_DB=1 bash "$kit/staging-gemini-preflight.sh" "$1"
}
db_fingerprint() {
    docker_local exec "$data_project-mysql-1" sh -ec '
        MYSQL_PWD="$MYSQL_PASSWORD" exec mysql --protocol=TCP -h 127.0.0.1 -u everprop_e2e \
          --batch --skip-column-names everprop_staging_e2e -e "$1"
    ' mysql "SELECT SHA2(CONCAT(DATABASE(),'|',@@server_uuid),256)"
}
select_digest() {
    local -a digests
    mapfile -t digests < <(sed -n 's/.*"fixture_fingerprint":"\([a-f0-9]\{64\}\)".*/\1/p' <<< "$1")
    [[ ${#digests[@]} -eq 2 && ${digests[0]} == "${digests[1]}" ]] || return 1
    printf '%s\n' "${digests[0]}"
}
before=$(preflight "$previous") || die 'no se pudo acreditar el QA anterior'
previous_fixture_fingerprint=$(select_digest "$before")
previous_db=$(db_fingerprint)
[[ $previous_fixture_fingerprint =~ ^[a-f0-9]{64}$ && $previous_db =~ ^[a-f0-9]{64}$ ]] ||
    die 'no se acreditó la base anterior'

export E2E_GEMINI_SCHEMA_FILE="$data_dir/schema.sql"
export E2E_GEMINI_MYSQL_ENV_FILE="$data_dir/mysql.env"
export E2E_GEMINI_MYSQL_VOLUME="${data_project}_qa_mysql_$database_revision"
previous_volume=$(docker_local inspect --type container --format '{{range .Mounts}}{{if eq .Destination "/var/lib/mysql"}}{{.Name}}{{end}}{{end}}' "$data_project-mysql-1")
[[ $previous_volume == "$E2E_GEMINI_MYSQL_VOLUME" ]] || die 'el montaje no corresponde a la base anterior'
data_files=(-f "$data_dir/staging-gemini-data.compose.yaml" -f "$data_dir/staging-gemini-data-volume.compose.yaml")
if [[ -f $data_dir/staging-gemini-data-compact.compose.yaml ]]; then
    data_files+=(-f "$data_dir/staging-gemini-data-compact.compose.yaml")
fi
export E2E_GEMINI_RUNTIME_ENV_FILE="$runtime_dir/runtime.env"
export E2E_GEMINI_RELEASE="$runtime_dir/case-worker-$previous"
export E2E_GEMINI_API_IMAGE="everprop-staging-qa-api:${previous:0:7}"
export E2E_GEMINI_PANEL_IMAGE="everprop-staging-qa-panel:${previous:0:7}"
runtime_files=(-f "$runtime_dir/staging-gemini-runtime.compose.yaml" -f "$runtime_dir/staging-gemini-case-worker.compose.yaml")
declare -A previous_images
for service in api panel; do
    tag="everprop-staging-qa-$service:${previous:0:7}"
    old_id=$(docker_local inspect --type container --format '{{.Image}}' "$runtime_project-$service-1")
    [[ $old_id =~ ^sha256:[a-f0-9]{64}$ && $(docker_local image inspect --format '{{.Id}}' "$tag") == "$old_id" ]] ||
        die "la imagen anterior de $service no está disponible"
    previous_images[$service]=$old_id
done
[[ -f $E2E_GEMINI_RUNTIME_ENV_FILE && ! -L $E2E_GEMINI_RUNTIME_ENV_FILE && -O $E2E_GEMINI_RUNTIME_ENV_FILE &&
    $(stat -c %a -- "$E2E_GEMINI_RUNTIME_ENV_FILE") == 600 ]] || die 'falta la configuración privada anterior'
for recipe in staging-gemini-runtime.compose.yaml staging-gemini-case-worker.compose.yaml; do
    cmp -s -- "$kit/$recipe" "$runtime_dir/$recipe" || die "el recipe anterior cambió: $recipe"
done
docker_local compose --project-name "$data_project" "${data_files[@]}" config -q
docker_local compose --project-name "$runtime_project" "${runtime_files[@]}" config -q
fixture_id=$(docker_local ps --no-trunc --filter "label=com.docker.compose.project=$fixtures_project" \
    --filter "name=^/$fixtures_project$" --format '{{.ID}}')
[[ -z $fixture_id || $fixture_id =~ ^[a-f0-9]{64}$ ]] || die 'ejecutor de fixtures ambiguo'
check_widget_capacity() {
    printf 'staging-qa-capacity phase=%s\n' "$1"
    bash "$kit/staging-gemini-release-capacity.sh" "$widget_artifacts" "$2" "$reserve" "${state%/*}" "$containerd_root" "$browser_digest" "$state"
}

if [[ $# == 12 ]]; then
    activation_scratch=$((32 * 1024 * 1024))
    if (( widget_scratch > activation_scratch )); then activation_scratch=$widget_scratch; fi
    check_widget_capacity before-reuse-activation "$activation_scratch"
fi
saved=$(mktemp "$runtime_dir/.pre-activation.XXXXXXXX")
install -m 0600 -- "$E2E_GEMINI_RUNTIME_ENV_FILE" "$saved"
fixtures_paused=false

recover() {
    local owner running selection service verified
    local -a containers
    for owner in "$runtime_project" "$fixtures_project"; do
        running=$(docker_local ps --filter "label=com.docker.compose.project=$owner" --format '{{.ID}}') || return 1
        if [[ -n $running ]]; then
            mapfile -t containers <<< "$running"
            docker_local stop --time 20 "${containers[@]}" >/dev/null || return 1
        fi
    done
    if [[ -z $reuse_from ]]; then
        docker_local compose --project-name "$data_project" "${data_files[@]}" up -d --no-build --pull never --wait --wait-timeout 180 || return 1
    fi
    [[ $(db_fingerprint) == "$previous_db" ]] || return 1
    install -m 0600 -- "$saved" "$E2E_GEMINI_RUNTIME_ENV_FILE" || return 1
    selection=$(mktemp "$state/.database-active.XXXXXXXX") || return 1
    printf '%s\n' "$database_revision" > "$selection" || return 1
    mv -- "$selection" "$active" || return 1
    docker_local compose --project-name "$runtime_project" "${runtime_files[@]}" up -d --no-build --pull never --wait --wait-timeout 150 || return 1
    verified=$(preflight "$previous") || return 1
    [[ $(select_digest "$verified") == "$previous_fixture_fingerprint" ]] || return 1
    for service in api panel; do
        [[ $(docker_local inspect --type container --format '{{.Image}}' "$runtime_project-$service-1") == "${previous_images[$service]}" ]] || return 1
    done
    if [[ -n $fixture_id ]]; then docker_local start "$fixture_id" >/dev/null || return 1; fi
    printf 'staging-qa-activation restored revision=%s\n' "$previous"
}

finish() {
    local result=$?
    trap - EXIT
    if (( result != 0 )); then
        if ! cmp -s <(preflight "$previous" 2>/dev/null) <(printf '%s\n' "$before") ||
           [[ $(cat "$active") != "$database_revision" || $fixtures_paused == true ]]; then
            recover || die "la recuperación requiere intervención en el QA privado. Configuración preservada en $saved"
        fi
    fi
    unlink -- "$saved"
    exit "$result"
}
trap finish EXIT
if [[ -n $reuse_from ]]; then
    if [[ -n $fixture_id ]]; then
        fixtures_paused=true
        docker_local stop --time 20 "$fixture_id" >/dev/null
    fi
    bash "$kit/staging-gemini-runtime.sh" "$3" "$4" "$5" "$database_revision"
    [[ $(cat "$active") == "$database_revision" && $(db_fingerprint) == "$previous_db" ]] || die 'cambió la base física de QA'
    verified=$(preflight "$3")
    [[ $(select_digest "$verified") == "$previous_fixture_fingerprint" ]] || die 'cambió la huella de la base activa'
    if [[ $# == 12 ]]; then
        check_widget_capacity after-reuse-activation "$widget_scratch"
    fi
    printf 'staging-qa-data reused database_revision=%s runtime_revision=%s\n' "$database_revision" "$3"
else
    bash "$kit/staging-gemini-data.sh" "$1" "$2" "$3" compact
    bash "$kit/staging-gemini-runtime.sh" "$3" "$4" "$5"
fi
