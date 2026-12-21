<?php

// Run only on the agent lane of the disposable local evaluation stack.
use App\Domain\AgentRuntime\Jobs\RunAgentJob;
use App\Domain\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Dispatcher;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\ConsoleOutput;

require __DIR__.'/../../vendor/autoload.php';
require_once __DIR__.'/gemini-widget-provider-fixtures.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (getenv('E2E_GEMINI_CASE_WORKER') !== '1' || ! app()->environment(['local', 'testing'])
    || config('app.debug') || filled(config('services.gemini.railway_environment'))
    || config('services.meta.send_enabled') || config('conversations.web_new_conversation_alerts_per_10_minutes') > 0
    || ! in_array(config('queue.default'), ['database', 'redis'], true)) {
    fwrite(STDERR, "El worker de casos requiere el entorno local descartable de evaluación.\n");
    exit(1);
}

$app->make(Dispatcher::class)->pipeThrough([
    static function (object $command, Closure $next): mixed {
        if (! $command instanceof RunAgentJob) {
            return $next($command);
        }
        $tenant = Tenant::query()->whereKey($command->tenantId)->first(['id', 'slug', 'settings_json']);
        $case = data_get($tenant?->settings_json, 'gemini_widget_eval');
        if ($tenant === null || ! preg_match('/^e2e-gemini-[a-z0-9-]{8,48}$/D', $tenant->slug)
            || ! is_array($case) || ! isset($case['case_id'])) {
            $command->release(30);

            return null;
        }
        $execute = fn (): mixed => $next($command);
        if (($case['provider_fixture'] ?? false) === true && in_array($case['case_id'], WidgetEvalProviderFixtures::CASES, true)) {
            $execute = fn (): mixed => WidgetEvalProviderFixtures::run($tenant, $command->conversationId,
                $command->inputSequence, $case['case_id'], fn (): mixed => $next($command));
        }
        $clock = $case['clock_utc'] ?? null;
        if ($clock === null) {
            return $execute();
        }
        $previousClock = CarbonImmutable::getTestNow();
        CarbonImmutable::setTestNow(CarbonImmutable::parse($clock, 'UTC'));
        try {
            return $execute();
        } finally {
            CarbonImmutable::setTestNow($previousClock);
        }
    },
]);

exit(Artisan::call('queue:work', [
    'connection' => config('queue.default'),
    '--queue' => config('queue.lanes.agent'),
    '--sleep' => 1,
    '--tries' => 3,
    '--timeout' => 150,
    '--max-time' => 3600,
], new ConsoleOutput));
