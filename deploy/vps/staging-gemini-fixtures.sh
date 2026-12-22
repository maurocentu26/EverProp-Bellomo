#!/usr/bin/env bash
set -euo pipefail

die() { printf 'ERROR [staging QA fixtures]: %s\n' "$*" >&2; exit 1; }
docker_local() { docker --host unix:///var/run/docker.sock "$@"; }

[[ ${DEPLOY_ENV:-} == staging && $# -eq 0 ]] || die 'se requiere DEPLOY_ENV=staging, sin argumentos'
kit=$(cd "$(dirname "$0")" && pwd)
root=$(cd "$kit/../.." && pwd)
state=${E2E_GEMINI_DATA_DIR:-/opt/everprop-staging/gemini-qa-data}
runtime="$state/runtime"
fixtures="$state/fixtures"
runtime_env="$runtime/runtime.env"
project=everprop-staging-e2e-fixtures
data_network=everprop-staging-e2e-data
runtime_project=everprop-staging-e2e-runtime

[[ $state == /* && -d $state && ! -L $state && -O $state && $(stat -c %a -- "$state") == 700 ]] ||
    die 'se requiere el directorio privado de QA'
exec 9>"$state/setup.lock"
flock -n 9 || die 'hay otra operación de QA'
[[ -d $runtime && ! -L $runtime && -O $runtime && $(stat -c %a -- "$runtime") == 700 ]] ||
    die 'se requiere el runtime privado de QA'
[[ -f $runtime_env && ! -L $runtime_env && -O $runtime_env && $(stat -c %a -- "$runtime_env") == 600 ]] ||
    die 'se requiere la configuración privada del runtime de QA'
[[ $(docker_local network inspect --format '{{.Internal}}|{{index .Labels "com.docker.compose.project"}}' "$data_network") == "true|$data_network" ]] ||
    die 'la red de datos no corresponde a QA'

identity_format='{{.Id}}|{{.State.Running}}|{{.State.Health.Status}}|{{index .Config.Labels "com.docker.compose.project"}}|{{index .Config.Labels "com.docker.compose.project.working_dir"}}|{{index .Config.Labels "com.docker.compose.service"}}|{{.Image}}|{{index .Config.Labels "org.opencontainers.image.revision"}}'
declare -A runtime_identity runtime_id runtime_image runtime_revision
for service in api worker panel; do
    name="$runtime_project-$service-1"
    info=$(docker_local inspect --type container --format "$identity_format" "$name") || die "falta $service en QA"
    IFS='|' read -r id running health owner directory member image revision <<< "$info"
    [[ $id =~ ^[a-f0-9]{64}$ && $running == true && $health == healthy && $owner == "$runtime_project" &&
        $directory == "$runtime" && $member == "$service" && $image =~ ^sha256:[a-f0-9]{64}$ && $revision =~ ^[a-f0-9]{40}$ ]] ||
        die "$service no corresponde al runtime privado de QA"
    [[ $(docker_local inspect --type image --format '{{index .Config.Labels "org.opencontainers.image.revision"}}' "$image") == "$revision" ]] ||
        die "la imagen de $service no coincide con su etiqueta OCI"
    runtime_identity[$service]=$info
    runtime_id[$service]=$id
    runtime_image[$service]=$image
    runtime_revision[$service]=$revision
done
revision=${runtime_revision[api]}
[[ ${runtime_revision[worker]} == "$revision" && ${runtime_revision[panel]} == "$revision" &&
    ${runtime_image[worker]} == "${runtime_image[api]}" ]] || die 'el runtime de QA no comparte una sola revisión'
base_image="everprop-staging-api:${revision:0:7}"
if [[ -e $state/database-active || -L $state/database-active ]]; then
    [[ -f $state/database-active && ! -L $state/database-active && -O $state/database-active &&
        $(stat -c %a -- "$state/database-active") == 600 && $(cat "$state/database-active") =~ ^[a-f0-9]{40}$ ]] ||
        die 'la revisión física de QA no es válida'
    base_image="everprop-staging-qa-api:${revision:0:7}"
fi
[[ $(docker_local inspect --type image --format '{{.Id}}' "$base_image") == "${runtime_image[api]}" ]] ||
    die 'la imagen base no corresponde a la API de QA'

attest() {
    docker_local exec -i --workdir /var/www/html "$1" php -d display_errors=0 2>/dev/null <<'PHP'
<?php
use App\Domain\AgentRuntime\Llm\GeminiChatClient;
use App\Domain\AgentRuntime\Llm\LlmClient;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$provider = app(LlmClient::class);
$input = (float) config('agent.input_micros_per_token');
$output = (float) config('agent.output_micros_per_token');
$globalCap = (int) config('usage.global_cap_micros');
$tenantCap = (int) config('usage.default_tenant_cap_micros');
$prefix = (string) config('cache.prefix');
if (! $app->environment('production') || config('app.debug') || config('services.gemini.railway_environment') !== 'staging'
    || ! $provider instanceof GeminiChatClient || ! is_finite($input) || ! is_finite($output)
    || min($input, $output, $globalCap, $tenantCap) <= 0 || ! config('conversations.ai_enabled')
    || config('services.meta.send_enabled') || (int) config('conversations.web_new_conversation_alerts_per_10_minutes') !== 0
    || config('tenancy.allow_local_resolver') || config('tenancy.hosts') !== ['api-staging.everprop.app' => 'e2e-gemini-staging-slot']
    || config('cache.default') !== 'redis' || ! str_starts_with($prefix, 'everprop_staging_e2e_')
    || config('queue.default') !== 'database' || DB::connection()->getDriverName() !== 'mysql'
    || DB::connection()->getDatabaseName() !== 'everprop_staging_e2e'
    || ! in_array(config('queue.connections.database.connection'), [null, DB::getDefaultConnection()], true)) {
    exit(1);
}

if (getenv('E2E_GEMINI_STAGING_FIXTURES') === '1') {
    require_once 'tests/e2e/gemini-widget-staging-fixtures.php';
    $fingerprint = WidgetStagingFixtures::verifyEnvironment();
} else {
    $db = DB::selectOne('SELECT DATABASE() AS database_name, @@server_uuid AS server_id, CURRENT_USER() AS account', [], false);
    if ($db?->database_name !== 'everprop_staging_e2e' || ! str_starts_with((string) $db->account, 'everprop_e2e@')
        || DB::table('web_push_subscriptions')->exists()) {
        exit(1);
    }
    $fingerprint = hash('sha256', implode('|', [$db->database_name, $db->server_id, $prefix]));
}

echo hash('sha256', json_encode([$fingerprint, $provider->model(), $input, $output, $globalCap, $tenantCap], JSON_THROW_ON_ERROR)), "\n";
PHP
}

expected=$(attest "${runtime_id[api]}") || die 'la API no acreditó su configuración aislada'
[[ $expected =~ ^[a-f0-9]{64}$ && $(attest "${runtime_id[worker]}") == "$expected" ]] ||
    die 'la API y el worker no comparten base, caché, modelo, tarifas y límites'

fixture_inputs=(
    deploy/vps/staging-gemini-fixtures.Dockerfile
    everprop-api/tests/e2e/gemini-widget-case-worker.php
    everprop-api/tests/e2e/gemini-widget-database-faults.php
    everprop-api/tests/e2e/gemini-widget-probe.php
    everprop-api/tests/e2e/gemini-widget-provider-failures.php
    everprop-api/tests/e2e/gemini-widget-provider-fixtures.php
    everprop-api/tests/e2e/gemini-widget-staging-fixtures.php
    everprop-api/tests/Feature/Evals/EvalCaseSupport.php
)
harness=$(cd "$root" && sha256sum "${fixture_inputs[@]}" | sha256sum)
harness=${harness%% *}
[[ $harness =~ ^[a-f0-9]{64}$ ]] || die 'no se pudo fijar el código de los fixtures'
export E2E_GEMINI_FIXTURE_IMAGE="$project:${revision:0:12}-${harness:0:12}"
image_format='{{.Id}}|{{index .Config.Labels "org.opencontainers.image.revision"}}|{{index .Config.Labels "com.everprop.qa-fixtures.base"}}|{{index .Config.Labels "com.everprop.qa-fixtures.harness"}}'

active_image=$(docker_local ps --filter "name=^/$project$" --format '{{.Image}}')
if [[ -n $active_image && $active_image != "$E2E_GEMINI_FIXTURE_IMAGE" ]]; then
    die 'hay un ejecutor de otro código activo en QA'
fi
if ! docker_local inspect --type image "$E2E_GEMINI_FIXTURE_IMAGE" >/dev/null 2>&1; then
    tar -C "$root" -cf - -- "${fixture_inputs[@]}" |
        timeout 120s docker --host unix:///var/run/docker.sock build --network none --pull=false \
            -f deploy/vps/staging-gemini-fixtures.Dockerfile \
            --build-arg "STAGING_API_IMAGE=$base_image" \
            --label "com.everprop.qa-fixtures.base=${runtime_image[api]}" \
            --label "com.everprop.qa-fixtures.harness=$harness" \
            -t "$E2E_GEMINI_FIXTURE_IMAGE" -
fi
image_info=$(docker_local inspect --type image --format "$image_format" "$E2E_GEMINI_FIXTURE_IMAGE")
IFS='|' read -r image_id image_revision image_base image_harness <<< "$image_info"
[[ $image_id =~ ^sha256:[a-f0-9]{64}$ && $image_revision == "$revision" && $image_base == "${runtime_image[api]}" &&
    $image_harness == "$harness" ]] || die 'la imagen de fixtures no acredita el código o la base esperados'

mkdir -p -m 0700 -- "$fixtures"
[[ ! -L $fixtures && -O $fixtures && $(stat -c %a -- "$fixtures") == 700 ]] ||
    die 'el directorio del ejecutor de QA debe ser privado'
compose_file="$fixtures/staging-gemini-fixtures.compose.yaml"
private_env=$(mktemp "$fixtures/.fixture-env.XXXXXXXX")
started=false
verified=false
cleanup() {
    if [[ -f $private_env ]]; then
        unlink -- "$private_env"
    fi
    if [[ $started == true && $verified != true ]]; then
        compose stop >/dev/null 2>&1 || true
    fi
}
trap cleanup EXIT
grep -E '^(APP_KEY|DB_PASSWORD|AGENT_LLM_MODEL|GEMINI_INPUT_MICROS_PER_TOKEN|GEMINI_OUTPUT_MICROS_PER_TOKEN|GEMINI_BUDGET_USD)=' \
    "$runtime_env" > "$private_env"
fields=$(cut -d= -f1 "$private_env" | LC_ALL=C sort | paste -sd, -)
[[ $fields == 'AGENT_LLM_MODEL,APP_KEY,DB_PASSWORD,GEMINI_BUDGET_USD,GEMINI_INPUT_MICROS_PER_TOKEN,GEMINI_OUTPUT_MICROS_PER_TOKEN' ]] ||
    die 'la configuración aislada para los fixtures está incompleta'
grep -Eq '^APP_KEY=base64:[A-Za-z0-9+/]{43}=$' "$private_env" &&
    grep -Eq '^DB_PASSWORD=[a-f0-9]{48}$' "$private_env" &&
    grep -Eq '^AGENT_LLM_MODEL=gemini-[a-z0-9.-]+$' "$private_env" &&
    [[ $(grep -Ec '^GEMINI_(INPUT_MICROS_PER_TOKEN|OUTPUT_MICROS_PER_TOKEN|BUDGET_USD)=[0-9]+([.][0-9]+)?([eE][+-]?[0-9]+)?$' "$private_env") == 3 ]] ||
    die 'la configuración aislada para los fixtures es inválida'

compose() { docker_local compose --project-name "$project" -f "$compose_file" "$@"; }
if [[ -z $active_image ]]; then
    mv -- "$private_env" "$fixtures/fixture.env"
    install -m 0600 -- "$kit/staging-gemini-fixtures.compose.yaml" "$compose_file"
    started=true
    compose up -d --no-build --pull never
fi

container_info=$(docker_local inspect --type container \
    --format '{{.Id}}|{{.Image}}|{{.State.Running}}|{{index .Config.Labels "com.docker.compose.project"}}|{{index .Config.Labels "com.docker.compose.project.working_dir"}}|{{index .Config.Labels "com.docker.compose.service"}}|{{.HostConfig.ReadonlyRootfs}}|{{len .HostConfig.PortBindings}}|{{range $network, $_ := .NetworkSettings.Networks}}{{$network}}{{end}}|{{len .NetworkSettings.Networks}}' "$project")
IFS='|' read -r fixture_id fixture_image fixture_running fixture_project fixture_dir fixture_service fixture_ro fixture_ports fixture_net fixture_nets <<< "$container_info"
[[ $fixture_id =~ ^[a-f0-9]{64}$ && $fixture_image == "$image_id" && $fixture_running == true &&
    $fixture_project == "$project" && $fixture_dir == "$fixtures" && $fixture_service == fixtures &&
    $fixture_ro == true && $fixture_ports == 0 && $fixture_net == "$data_network" && $fixture_nets == 1 ]] ||
    die 'el ejecutor no corresponde al contenedor privado de fixtures'
[[ $(attest "$fixture_id") == "$expected" ]] ||
    die 'el ejecutor no comparte la base, caché, modelo, tarifas y límites aislados'
for service in api worker panel; do
    [[ $(docker_local inspect --type container --format "$identity_format" "$runtime_project-$service-1") == "${runtime_identity[$service]}" ]] ||
        die "$service cambió durante la preparación de fixtures"
done
verified=true
printf 'staging-qa-fixtures ready revision=%s db_isolated=true published_ports=0 network=internal\n' "$revision"
