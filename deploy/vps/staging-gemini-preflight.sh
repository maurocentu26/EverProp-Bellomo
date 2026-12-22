#!/usr/bin/env bash
set -euo pipefail

die() { printf 'ERROR [staging]: %s\n' "$*" >&2; exit 1; }
docker_local() { docker --host unix:///var/run/docker.sock "$@"; }

[[ "${DEPLOY_ENV:-}" == staging ]] || die 'se requiere DEPLOY_ENV=staging'
expected=${1:-}
[[ "$expected" == "" || "$expected" =~ ^[0-9a-f]{40}$ ]] || die 'se requiere una revisión Git completa'

format='{{.Id}}|{{.Name}}|{{.State.Running}}|{{index .Config.Labels "com.docker.compose.project"}}|{{index .Config.Labels "com.docker.compose.project.working_dir"}}|{{index .Config.Labels "com.docker.compose.service"}}|{{index .Config.Labels "org.opencontainers.image.revision"}}|{{.Image}}|{{.State.StartedAt}}'
runtime_project=everprop-staging
runtime_dir=/opt/everprop-staging
suffix=""
private_qa=${E2E_GEMINI_PRIVATE_QA:-0}
if [[ $private_qa == 1 ]]; then
  [[ -n $expected && ${E2E_GEMINI_VERIFY_FIXTURE_DB:-0} == 1 ]] || die 'QA privado requiere acreditar la revisión y la base'
  runtime_project=everprop-staging-e2e-runtime
  runtime_dir="${E2E_GEMINI_DATA_DIR:-/opt/everprop-staging/gemini-qa-data}/runtime"
  suffix=-1
  format+='|{{.State.Health.Status}}|{{len .HostConfig.PortBindings}}'
  qa_network=everprop-staging-e2e-data
  [[ $(docker_local network inspect --format '{{.Internal}}|{{index .Labels "com.docker.compose.project"}}' "$qa_network") == "true|$qa_network" ]] ||
    die 'la red de datos de QA no está aislada'
elif [[ $private_qa != 0 ]]; then
  die 'perfil de diagnóstico inválido'
fi
declare -A identities names ids revisions images
for service in api worker panel; do
  name="$runtime_project-$service$suffix"
  identity=$(docker_local inspect --type container --format "$format" "$name") ||
    die "no se pudo verificar el contenedor $service"
  IFS='|' read -r id container running project directory container_service revision image started health ports <<<"$identity"
  [[ "$id" =~ ^[a-f0-9]{64}$ && "$container" == "/$name" && "$running" == true &&
     "$project" == "$runtime_project" && "$directory" == "$runtime_dir" && "$container_service" == "$service" &&
     "$revision" =~ ^[0-9a-f]{7,40}$ && "$image" =~ ^sha256:[a-f0-9]{64}$ && "$started" =~ ^[0-9T:.-]+Z$ ]] ||
    die "la identidad del contenedor $service no corresponde a staging"
  [[ $private_qa == 0 || ( $health == healthy && $ports == 0 && $revision == "$expected" ) ]] ||
    die "el contenedor $service no acredita salud, aislamiento y revisión en QA"
  image_revision=$(docker_local inspect --type image --format '{{index .Config.Labels "org.opencontainers.image.revision"}}' "$image") ||
    die "no se pudo verificar la revisión de la imagen $service"
  [[ "$image_revision" == "$revision" ]] || die "la revisión de la imagen $service difiere del contenedor"
  names[$service]=$name
  identities[$service]=$identity
  ids[$service]=$id
  revisions[$service]=$revision
  images[$service]=$image
done

for service in api worker; do
  id=${ids[$service]}
  result=$(timeout 20 docker --host unix:///var/run/docker.sock exec -i \
    -e "E2E_GEMINI_VERIFY_FIXTURE_DB=${E2E_GEMINI_VERIFY_FIXTURE_DB:-0}" --workdir /var/www/html "$id" php -d display_errors=0 2>/dev/null <<'PHP'
<?php

use App\Domain\AgentRuntime\Llm\LlmClient;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$model = app(LlmClient::class);
$hosts = config('tenancy.hosts', []);
$classify = static function (mixed $selector): string {
    if (! is_string($selector) || $selector === '') {
        return 'unmapped';
    }

    return preg_match('/\A(?:bellomito-staging|e2e-gemini-[a-z0-9-]{8,48})\z/D', $selector) === 1
        ? 'test_slug' : 'requires_operator_verification';
};

$readiness = [
    'staging_identity' => config('services.gemini.railway_environment') === 'staging',
    'gemini_requested' => config('agent.llm_provider') === 'gemini',
    'gemini_staging_enabled' => config('services.gemini.staging_enabled') === true,
    'gemini_key_configured' => filled(config('services.gemini.key')),
    'gemini_active' => $model->provider() === 'gemini',
    'gemini_model_selected' => preg_match('/\Agemini-[a-z0-9.-]+\z/D', (string) $model->model()) === 1,
    'conversation_ai_enabled' => config('conversations.ai_enabled') === true,
    'positive_rates' => min((float) config('agent.input_micros_per_token'), (float) config('agent.output_micros_per_token')) > 0,
    'positive_ledger_caps' => min((int) config('usage.global_cap_micros'), (int) config('usage.default_tenant_cap_micros')) > 0,
    'meta_sending_disabled' => ! config('services.meta.send_enabled'),
    'web_operator_alerts_disabled' => (int) config('conversations.web_new_conversation_alerts_per_10_minutes') === 0,
    'local_tenant_override_disabled' => ! config('tenancy.allow_local_resolver'),
    'panel_signing_configured' => filled(config('tenancy.panel_signing_key')),
    'panel_host_mapping' => $classify($hosts['staging.everprop.app'] ?? null),
    'api_host_mapping' => $classify($hosts['api-staging.everprop.app'] ?? null),
];
if (getenv('E2E_GEMINI_VERIFY_FIXTURE_DB') === '1') {
    $readiness['fixture_fingerprint'] = null;
    $readiness['fixture_case_worker'] = null;
    $readiness['fixture_model'] = $readiness['gemini_model_selected'] ? $model->model() : null;
    $slot = 'e2e-gemini-staging-slot';
    $panel = $hosts['staging.everprop.app'] ?? null;
    $cachePrefix = (string) config('cache.prefix');
    if ($readiness['staging_identity'] && app()->environment('production') && ! config('app.debug')
        && $readiness['meta_sending_disabled'] && $readiness['web_operator_alerts_disabled']
        && $readiness['local_tenant_override_disabled'] && ($hosts['api-staging.everprop.app'] ?? null) === $slot
        && array_diff(array_keys($hosts), ['api-staging.everprop.app', 'staging.everprop.app']) === []
        && ($readiness['panel_signing_configured'] ? $panel === $slot : in_array($panel, [null, $slot], true))
        && config('queue.default') === 'database'
        && in_array(config('queue.connections.database.connection'), [null, DB::getDefaultConnection()], true)
        && str_starts_with($cachePrefix, 'everprop_staging_e2e_')
        && DB::connection()->getDriverName() === 'mysql' && DB::connection()->getDatabaseName() === 'everprop_staging_e2e') {
        $identity = DB::selectOne('SELECT DATABASE() AS database_name, CURRENT_USER() AS account, @@server_uuid AS server_id', [], false);
        if ($identity?->database_name === 'everprop_staging_e2e' && ! str_starts_with(strtolower((string) $identity->account), 'root@')
            && ! DB::table('web_push_subscriptions')->exists()) {
            $readiness['fixture_fingerprint'] = hash('sha256', implode('|', [$identity->database_name, $identity->server_id, $cachePrefix]));
            if (getenv('E2E_GEMINI_CASE_WORKER') === '1' && getenv('E2E_GEMINI_STAGING_FIXTURES') === '1'
                && @file_get_contents('/proc/1/cmdline') === "php\0tests/e2e/gemini-widget-case-worker.php\0"
                && is_file('tests/e2e/gemini-widget-case-worker.php') && is_file('tests/e2e/gemini-widget-staging-fixtures.php')
                && is_file('tests/e2e/gemini-widget-database-faults.php') && is_file('tests/e2e/gemini-widget-provider-failures.php')
                && is_file('tests/e2e/gemini-widget-provider-fixtures.php')) {
                require_once 'tests/e2e/gemini-widget-staging-fixtures.php';
                $readiness['fixture_case_worker'] = WidgetStagingFixtures::caseWorkerDigest();
            }
        }
    }
}
echo json_encode($readiness, JSON_THROW_ON_ERROR), "\n";
PHP
  ) || die "no se pudo relevar la configuración efectiva de $service"
  [[ "$result" == '{"staging_identity":'*'}' && "$result" != *$'\n'* ]] ||
    die "respuesta inválida del diagnóstico de $service"
  printf '%s revision=%s %s\n' "$service" "${revisions[$service]}" "$result"
done

for service in api worker panel; do
  current=$(docker_local inspect --type container --format "$format" "${names[$service]}") ||
    die "no se pudo confirmar el contenedor $service"
  [[ "$current" == "${identities[$service]}" ]] || die "el contenedor $service cambió durante la consulta"
done

same_image=false
[[ "${images[api]}" != "${images[worker]}" ]] || same_image=true
matches=false
if [[ "$same_image" == true && "$expected" != "" && "${revisions[api]}" == "$expected" &&
      "${revisions[worker]}" == "$expected" && "${revisions[panel]}" == "$expected" ]]; then
  matches=true
fi
generation=$(printf '%s\n' "${identities[api]}" "${identities[worker]}" "${identities[panel]}" | sha256sum)
printf 'staging-runtime {"panelOrigin":"https://staging.everprop.app","expected":"%s","api":"%s","worker":"%s","panel":"%s","apiWorkerSameImage":%s,"matchesExpected":%s,"generation":"%s"}\n' \
  "$expected" "${revisions[api]}" "${revisions[worker]}" "${revisions[panel]}" "$same_image" "$matches" "${generation%% *}"
