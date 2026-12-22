#!/usr/bin/env bash
set -euo pipefail

die() { printf 'ERROR [staging QA runtime]: %s\n' "$*" >&2; exit 1; }
docker_local() { docker --host unix:///var/run/docker.sock "$@"; }

[[ ${DEPLOY_ENV:-} == staging && ( $# -le 1 || $# == 3 || $# == 4 ) ]] ||
    die 'se requiere staging, y para una release derivada también sus dos IDs de imagen'
release=${1:-}
[[ -z $release || $release =~ ^[a-f0-9]{40}$ ]] || die 'la revisión privada debe ser completa'
database_reuse=${4:-}
[[ -z $database_reuse || ( $database_reuse =~ ^[a-f0-9]{40}$ && $database_reuse != "$release" ) ]] || die 'origen de base inválido'
declare -A derived_ids
if [[ $# -ge 3 ]]; then
    [[ -n $release && $2 =~ ^sha256:[a-f0-9]{64}$ && $3 =~ ^sha256:[a-f0-9]{64}$ ]] ||
        die 'se requieren los dos IDs acreditados de la release derivada'
    derived_ids=([api]="$2" [panel]="$3")
fi
kit=$(cd "$(dirname "$0")" && pwd)
state=${E2E_GEMINI_DATA_DIR:-/opt/everprop-staging/gemini-qa-data}
runtime_dir="$state/runtime"
project=everprop-staging-e2e-runtime
data_network=everprop-staging-e2e-data
mysql_container="$data_network-mysql-1"

[[ $state == /* && -d $state && ! -L $state && -O $state && $(stat -c %a -- "$state") == 700 ]] || die 'se requiere el directorio privado ya preparado por qa-data'
if [[ -n $database_reuse ]]; then
    [[ /proc/$$/fd/9 -ef $state/setup.lock ]] || die 'reutilizar la base requiere el bloqueo de activación'
else
    exec 9>"$state/setup.lock"
fi
flock -n 9 || die 'hay otra operación de QA'
data_dir=$state
active_revision="$state/database-active"
if [[ -f $active_revision ]]; then
    [[ ! -L $active_revision && -O $active_revision && $(stat -c %a -- "$active_revision") == 600 ]] ||
        die 'la referencia de datos activa debe ser privada'
    [[ -n $release && $(cat "$active_revision") == "${database_reuse:-$release}" ]] ||
        die 'la base activa de QA corresponde a otra operación'
    data_dir="$state/database-${database_reuse:-$release}"
elif [[ -n $release ]]; then
    die 'falta preparar la base de la revisión privada'
fi
[[ $(docker_local network inspect --format '{{.Internal}}|{{index .Labels "com.docker.compose.project"}}' "$data_network") == "true|$data_network" ]] || die 'la red de datos de QA no está aislada'
[[ $(docker_local inspect --type container --format '{{.State.Health.Status}}|{{index .Config.Labels "com.docker.compose.project"}}|{{index .Config.Labels "com.docker.compose.service"}}' "$mysql_container") == "healthy|$data_network|mysql" ]] || die 'MySQL de QA no está listo'

data_query() {
    docker_local exec -i "$mysql_container" sh -c '
        MYSQL_PWD="$MYSQL_PASSWORD" exec mysql --protocol=TCP -h 127.0.0.1 -u everprop_e2e \
            --batch --skip-column-names everprop_staging_e2e -e "$1"
    ' mysql "$1"
}
if [[ -n $database_reuse ]]; then
    run_file="$state/widget-runs/$database_reuse/run-id"
    [[ -f $run_file && ! -L $run_file && -O $run_file && $(stat -c %a -- "$run_file") == 600 ]] || die 'falta la corrida dueña de la base reutilizada'
    run_id=$(cat "$run_file")
    [[ $run_id =~ ^[a-f0-9]{32}$ ]] || die 'identidad de corrida inválida'
    mounted=$(docker_local inspect --type container --format '{{range .Mounts}}{{if eq .Destination "/var/lib/mysql"}}{{.Name}}{{end}}{{end}}' "$mysql_container")
    [[ $mounted == "${data_network}_qa_mysql_$database_reuse" ]] || die 'el montaje de la base reutilizada cambió'
    pending=$(data_query "SELECT (SELECT COUNT(*) FROM tenants WHERE NOT (JSON_UNQUOTE(JSON_EXTRACT(settings_json,'$.gemini_widget_staging.run')) <=> '$run_id'))
        + (SELECT COUNT(*) FROM jobs) + (SELECT COUNT(*) FROM chatbot_runs WHERE status='STARTED')
        + (SELECT COUNT(*) FROM usage_ledger WHERE status IN ('RESERVED','UNKNOWN'))
        + (SELECT COUNT(*) FROM outbound_jobs WHERE status IN ('PENDING','PROCESSING','RETRY','UNKNOWN'))
        + (SELECT COUNT(*) FROM web_push_subscriptions)")
    [[ $pending == 0 ]] || die 'la base reutilizada tiene datos ajenos, trabajos o consumos pendientes'
else
    empty=$(data_query 'SELECT (SELECT COUNT(*) FROM tenants), (SELECT COUNT(*) FROM users), (SELECT COUNT(*) FROM jobs), (SELECT COUNT(*) FROM web_push_subscriptions)')
    [[ $empty == $'0\t0\t0\t0' ]] || die 'la instancia de QA debe estar vacía para iniciar el runtime'
fi
expected_db=$(data_query "SELECT SHA2(CONCAT(DATABASE(), '|', @@server_uuid), 256)")
[[ $expected_db =~ ^[a-f0-9]{64}$ ]] || die 'no se pudo identificar la base aislada'

source_api=everprop-staging-api
source_sha=$(docker_local inspect --type container --format '{{index .Config.Labels "org.opencontainers.image.revision"}}' "$source_api") || die 'no se pudo identificar la revisión de staging'
[[ $source_sha =~ ^[a-f0-9]{40}$ ]] || die 'la imagen fuente requiere el SHA completo'
source_status=$(bash "$kit/staging-gemini-preflight.sh" "$source_sha") || die 'no se pudo comprobar el runtime fuente'
grep -q '^staging-runtime .*"matchesExpected":true' <<< "$source_status" || die 'API, worker y panel fuente deben ejecutar la misma revisión'
revision=${release:-$source_sha}
prefix=everprop-staging
if [[ -n $release ]]; then prefix=everprop-staging-qa; fi
export E2E_GEMINI_API_IMAGE="$prefix-api:${revision:0:7}"
export E2E_GEMINI_PANEL_IMAGE="$prefix-panel:${revision:0:7}"
declare -A source_images
for service in api panel; do
    image_tag="$prefix-$service:${revision:0:7}"
    image_info=$(docker_local inspect --type image --format '{{.Id}}|{{index .Config.Labels "org.opencontainers.image.revision"}}|{{index .Config.Labels "everprop.deploy"}}' "$image_tag")
    IFS='|' read -r image_id image_revision build_source <<< "$image_info"
    [[ $image_id =~ ^sha256:[a-f0-9]{64}$ && $image_revision == "$revision" ]] ||
        die "la imagen $service no corresponde a la revisión solicitada"
    if [[ -n ${derived_ids[$service]:-} ]]; then
        [[ $build_source == staging-qa-delta && $image_id == "${derived_ids[$service]}" ]] ||
            die "la imagen $service no corresponde a la derivación acreditada de QA"
    elif [[ -n $release ]]; then
        [[ $build_source == github-actions ]] || die "la imagen $service no se generó en GitHub Actions"
    else
        [[ $image_id == $(docker_local inspect --type container --format '{{.Image}}' "everprop-staging-$service") ]] ||
            die "la imagen $service fijada no corresponde a la instancia fuente"
    fi
    source_images[$service]=$image_id
done

if [[ -z $(docker_local ps -q --filter "label=com.docker.compose.project=$project") ]]; then
    memory_mib=$(awk '/^MemAvailable:/ {print int($2/1024)}' /proc/meminfo)
    [[ ${memory_mib:-0} -ge 960 ]] || die 'se requieren 960 MiB disponibles para iniciar el runtime de QA en el VPS compartido'
fi

mkdir -p -m 0700 -- "$runtime_dir"
[[ ! -L $runtime_dir && -O $runtime_dir && $(stat -c %a -- "$runtime_dir") == 700 ]] || die 'el directorio del runtime de QA debe ser privado'
compose_file="$runtime_dir/staging-gemini-runtime.compose.yaml"
export E2E_GEMINI_RUNTIME_ENV_FILE="$runtime_dir/runtime.env"
mysql_env="$data_dir/mysql.env"
[[ -f $mysql_env && ! -L $mysql_env && -O $mysql_env && $(stat -c %a -- "$mysql_env") == 600 ]] || die 'faltan las credenciales privadas de MySQL de QA'
db_password=$(sed -n 's/^MYSQL_PASSWORD=//p' "$mysql_env")
[[ $db_password =~ ^[a-f0-9]{48}$ ]] || die 'las credenciales de MySQL de QA no tienen el formato esperado'

app_key=""
if [[ -e $E2E_GEMINI_RUNTIME_ENV_FILE ]]; then
    [[ ! -L $E2E_GEMINI_RUNTIME_ENV_FILE && -O $E2E_GEMINI_RUNTIME_ENV_FILE && $(stat -c %a -- "$E2E_GEMINI_RUNTIME_ENV_FILE") == 600 ]] || die 'la configuración del runtime debe ser privada'
    app_key=$(sed -n 's/^APP_KEY=//p' "$E2E_GEMINI_RUNTIME_ENV_FILE")
else
    app_key="base64:$(openssl rand -base64 32)"
fi
[[ $app_key =~ ^base64:[A-Za-z0-9+/]{43}=$ ]] || die 'la clave de aplicación de QA no tiene el formato esperado'

private_config=$(mktemp "$runtime_dir/.runtime-env.XXXXXXXX")
provider_diagnostic=$(mktemp "$runtime_dir/.provider-diagnostic.XXXXXXXX")
compose_attempted=false
runtime_verified=false
cleanup() {
    rm -f -- "$private_config" "$provider_diagnostic"
    if [[ $compose_attempted == true && $runtime_verified != true ]]; then
        compose stop >/dev/null 2>&1 || true
    fi
}
trap cleanup EXIT
printf 'APP_KEY=%s\nDB_PASSWORD=%s\n' "$app_key" "$db_password" > "$private_config"
if ! docker_local exec -i -e E2E_GEMINI_RUNTIME_OPERATION=provider --workdir /var/www/html "$source_api" php -d display_errors=0 \
    < "$kit/staging-gemini-runtime-config.php" >> "$private_config" 2> "$provider_diagnostic"; then
    reason=$(grep -m1 -E '^QA_RUNTIME_[A-Z_]+$' "$provider_diagnostic" || true)
    die "la configuración autorizada de Gemini en staging no está disponible${reason:+ ($reason)}"
fi
unset app_key db_password
config_fields=$(cut -d= -f1 "$private_config" | paste -sd, -)
[[ $config_fields == 'APP_KEY,DB_PASSWORD,GEMINI_API_KEY,AGENT_LLM_MODEL,GEMINI_INPUT_MICROS_PER_TOKEN,GEMINI_OUTPUT_MICROS_PER_TOKEN,GEMINI_BUDGET_USD' ]] ||
    die 'la configuración de QA está incompleta'

if ! cmp -s -- "$private_config" "$E2E_GEMINI_RUNTIME_ENV_FILE"; then
    mv -- "$private_config" "$E2E_GEMINI_RUNTIME_ENV_FILE"
fi
source "$kit/staging-gemini-tls.sh"
prepare_staging_qa_tls "$state/ingress"
install -m 0600 -- "$kit/staging-gemini-runtime.compose.yaml" "$compose_file"
worker_overlay=()
if [[ -n $release ]]; then
    source_dir="$(dirname "$(dirname "$kit")")/everprop-api/tests/e2e"
    export E2E_GEMINI_RELEASE="$runtime_dir/case-worker-$release"
    install -d -m 0700 -- "$E2E_GEMINI_RELEASE/everprop-api/tests/e2e"
    worker_sources="$E2E_GEMINI_RELEASE/everprop-api/tests/e2e"
    worker_files=(gemini-widget-staging-fixtures.php gemini-widget-case-worker.php gemini-widget-database-faults.php
        gemini-widget-provider-failures.php gemini-widget-provider-fixtures.php)
    for file in "${worker_files[@]}"; do
        [[ -f $source_dir/$file && ! -L $source_dir/$file && ! -L $worker_sources/$file ]] ||
            die "falta el archivo del worker de casos $file"
        if [[ -e $worker_sources/$file ]]; then
            cmp -s -- "$source_dir/$file" "$worker_sources/$file" || die "cambió el archivo del worker de casos $file"
        else
            install -m 0644 -- "$source_dir/$file" "$worker_sources/$file"
        fi
    done
    worker_digest=$(cd "$source_dir" && sha256sum "${worker_files[@]}" | cut -d ' ' -f1 | tr -d '\n' | sha256sum)
    worker_overlay=(-f "$runtime_dir/staging-gemini-case-worker.compose.yaml")
    install -m 0600 -- "$kit/staging-gemini-case-worker.compose.yaml" "${worker_overlay[1]}"
fi
compose() { docker_local compose --project-name "$project" -f "$compose_file" "${worker_overlay[@]}" "$@"; }
compose_attempted=true
compose up -d --no-build --pull never --wait --wait-timeout 150

web_network=everprop-staging-e2e-web
egress_network="${project}_egress"
[[ $(docker_local network inspect --format '{{.Internal}}|{{index .Labels "com.docker.compose.project"}}' "$web_network") == "true|$project" ]] ||
    die 'la red web de QA no está aislada'
declare -A service_networks=(
    [api]="$data_network $web_network"
    [worker]="$data_network $egress_network"
    [panel]="$web_network"
)
for service in api worker panel; do
    container=$(compose ps -q "$service")
    image=${source_images[api]}
    [[ $service != panel ]] || image=${source_images[panel]}
    identity=$(docker_local inspect --type container --format '{{.Image}}|{{len .HostConfig.PortBindings}}' "$container")
    [[ $identity == "$image|0" ]] || die "el servicio $service cambió de imagen o publicó puertos"
    networks=$(docker_local inspect --type container --format '{{range $name, $_ := .NetworkSettings.Networks}}{{$name}}{{"\n"}}{{end}}' "$container" | sed '/^$/d' | LC_ALL=C sort | paste -sd" " -)
    [[ $networks == "${service_networks[$service]}" ]] || die "el servicio $service está conectado a redes inesperadas"
    if [[ $service != panel ]]; then
        db=$(docker_local exec -i -e E2E_GEMINI_RUNTIME_OPERATION=attest --workdir /var/www/html "$container" php -d display_errors=0 \
            < "$kit/staging-gemini-runtime-config.php" 2>/dev/null) || die "el servicio $service no verificó su configuración de QA"
        [[ $db == "$expected_db" ]] || die "el servicio $service no está conectado a la base aislada"
    fi
done
case_worker=false
if [[ -n $release ]]; then
    private_status=$(E2E_GEMINI_PRIVATE_QA=1 E2E_GEMINI_VERIFY_FIXTURE_DB=1 bash "$kit/staging-gemini-preflight.sh" "$revision") ||
        die 'falló la comprobación del entorno privado'
    grep -Eq "^worker revision=$revision .*\"fixture_case_worker\":\"${worker_digest%% *}\"" <<< "$private_status" ||
        die 'el worker de casos no acreditó sus archivos y su proceso'
    case_worker=true
fi
runtime_verified=true
printf 'staging-qa-runtime ready revision=%s api=true worker=true panel=true db_isolated=true published_ports=0 case_worker=%s\n' "$revision" "$case_worker"
