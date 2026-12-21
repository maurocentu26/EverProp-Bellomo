#!/usr/bin/env bash
set -euo pipefail

die() { printf 'ERROR [staging]: %s\n' "$*" >&2; exit 1; }
docker_local() { docker --host unix:///var/run/docker.sock "$@"; }

[[ "${DEPLOY_ENV:-}" == staging ]] || die 'se requiere DEPLOY_ENV=staging'

for service in api worker; do
  name="everprop-staging-$service"
  identity=$(docker_local inspect --type container --format '{{.Id}}|{{.Name}}|{{.State.Running}}|{{index .Config.Labels "com.docker.compose.project"}}|{{index .Config.Labels "com.docker.compose.project.working_dir"}}|{{index .Config.Labels "com.docker.compose.service"}}|{{index .Config.Labels "org.opencontainers.image.revision"}}' "$name") ||
    die "no se pudo verificar el contenedor $service"
  IFS='|' read -r id container running project directory container_service revision <<<"$identity"
  [[ "$id" =~ ^[a-f0-9]{64}$ && "$container" == "/$name" && "$running" == true &&
     "$project" == everprop-staging && "$directory" == /opt/everprop-staging && "$container_service" == "$service" &&
     "$revision" =~ ^[a-f0-9]{7,40}$ ]] || die "la identidad del contenedor $service no corresponde a staging"

  result=$(timeout 20 docker --host unix:///var/run/docker.sock exec -i --workdir /var/www/html "$id" php -d display_errors=0 2>/dev/null <<'PHP'
<?php

use App\Domain\AgentRuntime\Llm\LlmClient;
use Illuminate\Contracts\Console\Kernel;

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

echo json_encode([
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
], JSON_THROW_ON_ERROR), "\n";
PHP
  ) || die "no se pudo relevar la configuración efectiva de $service"
  [[ "$result" == '{"staging_identity":'*'}' && "$result" != *$'\n'* ]] ||
    die "respuesta inválida del diagnóstico de $service"
  printf '%s revision=%s %s\n' "$service" "$revision" "$result"
done
