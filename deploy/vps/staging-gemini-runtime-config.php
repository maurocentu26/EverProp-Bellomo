<?php

use App\Domain\AgentRuntime\Llm\GeminiChatClient;
use App\Domain\AgentRuntime\Llm\LlmClient;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

function failQaRuntimeConfig(string $code): never
{
    file_put_contents('php://stderr', $code."\n");
    exit(1);
}

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
try {
    $app->make(Kernel::class)->bootstrap();
} catch (Throwable) {
    failQaRuntimeConfig('QA_RUNTIME_BOOTSTRAP_FAILED');
}

$model = app(LlmClient::class);
$inputRate = (float) config('agent.input_micros_per_token');
$outputRate = (float) config('agent.output_micros_per_token');
$cap = min((int) config('usage.global_cap_micros'), (int) config('usage.default_tenant_cap_micros'));
if (! $app->environment('production') || config('services.gemini.railway_environment') !== 'staging') {
    failQaRuntimeConfig('QA_RUNTIME_NOT_STAGING');
}
if (! $model instanceof GeminiChatClient) {
    failQaRuntimeConfig('QA_RUNTIME_PROVIDER_DISABLED');
}
if (! is_finite($inputRate) || ! is_finite($outputRate) || min($inputRate, $outputRate, $cap) <= 0) {
    failQaRuntimeConfig('QA_RUNTIME_BUDGET_UNAVAILABLE');
}

$operation = getenv('E2E_GEMINI_RUNTIME_OPERATION');
if ($operation === 'provider') {
    $key = (string) config('services.gemini.key');
    if (! preg_match('~\A[A-Za-z0-9_.:/=+-]+\z~D', $key) || ! preg_match('/\Agemini-[a-z0-9.-]+\z/D', $model->model())) {
        failQaRuntimeConfig('QA_RUNTIME_PROVIDER_CONFIG_FORMAT');
    }
    // The caller writes to a private file on the VPS. Do not log this stream.
    printf("GEMINI_API_KEY=%s\nAGENT_LLM_MODEL=%s\nGEMINI_INPUT_MICROS_PER_TOKEN=%s\nGEMINI_OUTPUT_MICROS_PER_TOKEN=%s\nGEMINI_BUDGET_USD=%.6F\n",
        $key, $model->model(), $inputRate, $outputRate, $cap / 1_000_000);
    exit(0);
}

if ($operation !== 'attest' || config('app.debug') || config('services.meta.send_enabled')
    || (int) config('conversations.web_new_conversation_alerts_per_10_minutes') !== 0
    || config('tenancy.allow_local_resolver')
    || config('tenancy.hosts') !== ['api-staging.everprop.app' => 'e2e-gemini-staging-slot']
    || config('queue.default') !== 'database' || config('cache.default') !== 'redis'
    || ! str_starts_with((string) config('cache.prefix'), 'everprop_staging_e2e_')) {
    exit(1);
}

$db = DB::selectOne('SELECT DATABASE() AS db_name, @@server_uuid AS server_id, CURRENT_USER() AS account', [], false);
if ($db?->db_name !== 'everprop_staging_e2e' || ! str_starts_with((string) $db->account, 'everprop_e2e@')) {
    exit(1);
}

echo hash('sha256', $db->db_name.'|'.$db->server_id), "\n";
