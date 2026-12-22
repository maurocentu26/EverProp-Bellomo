<?php

// Run in a disposable evaluation stack.
use App\Domain\AgentRuntime\Jobs\RunAgentJob;
use App\Domain\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Dispatcher;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\ConsoleOutput;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$staging = app()->environment('production') && config('services.gemini.railway_environment') === 'staging';
$local = app()->environment(['local', 'testing']) && blank(config('services.gemini.railway_environment'));
if (getenv('E2E_GEMINI_CASE_WORKER') !== '1' || (! $local && ! $staging) || config('app.debug')
    || config('services.meta.send_enabled') || (int) config('conversations.web_new_conversation_alerts_per_10_minutes') !== 0
    || ! in_array(config('queue.default'), ['database', 'redis'], true)) {
    fwrite(STDERR, "El worker de casos requiere un entorno descartable de evaluación.\n");
    exit(1);
}
if ($staging) {
    require_once __DIR__.'/gemini-widget-staging-fixtures.php';
    require_once __DIR__.'/gemini-widget-database-faults.php';
    try {
        WidgetStagingFixtures::verifyEnvironment();
    } catch (Throwable $error) {
        $reason = $error->getMessage();
        fwrite(STDERR, (preg_match('/^[A-Z_]{3,75}$/D', $reason) ? $reason : 'STAGING_FIXTURE_WORKER_UNAVAILABLE')."\n");
        exit(1);
    }
}

require_once __DIR__.'/gemini-widget-provider-fixtures.php';
require_once __DIR__.'/gemini-widget-provider-failures.php';

$app->make(Dispatcher::class)->pipeThrough([
    static function (object $command, Closure $next) use ($staging): mixed {
        if (! $command instanceof RunAgentJob) {
            return $next($command);
        }
        $tenant = Tenant::query()->whereKey($command->tenantId)->first(['id', 'slug', 'settings_json']);
        $case = data_get($tenant?->settings_json, 'gemini_widget_eval');
        $run = data_get($tenant?->settings_json, 'gemini_widget_staging.run');
        $slug = $staging ? data_get($tenant?->settings_json, 'gemini_widget_staging.slug') : $tenant?->slug;
        if ($tenant === null || ! is_string($slug) || ! preg_match('/^e2e-gemini-[a-z0-9-]{8,48}$/D', $slug)
            || ! is_array($case) || ! isset($case['case_id'])
            || ($staging && ($tenant->slug !== WidgetStagingFixtures::SLOT || $slug === WidgetStagingFixtures::SLOT
                || ! is_string($run) || ! preg_match('/^[a-f0-9]{32}$/D', $run)
                || ($case['provider_fixture'] ?? null) !== ($case['case_id'] === 'FAIL-269') || ($case['commit_fault'] ?? null) !== ($case['case_id'] === 'FAIL-003')))) {
            $command->release(30);

            return null;
        }
        $execute = fn (): mixed => $next($command);
        if (($case['provider_fixture'] ?? false) === true && in_array($case['case_id'], WidgetEvalProviderFixtures::CASES, true)) {
            $execute = fn (): mixed => WidgetEvalProviderFixtures::run($tenant, $command->conversationId,
                $command->inputSequence, $case['case_id'], fn (): mixed => $next($command));
        } elseif ($case['case_id'] === 'FAIL-003' && ($case['commit_fault'] ?? false) === true) {
            $execute = fn (): mixed => WidgetEvalDatabaseFaults::observeCommitRecovery($tenant, $command->conversationId,
                $command->inputSequence, fn (): mixed => $next($command));
        } elseif ($case['case_id'] === 'DATA-002' && ($case['provider_fixture'] ?? null) === false) {
            $execute = fn (): mixed => WidgetEvalDatabaseFaults::observeInventoryWithdrawal($tenant, $command->conversationId,
                $command->inputSequence, fn (): mixed => $next($command));
        } elseif ($case['case_id'] === 'FAIL-017' && ($case['provider_fixture'] ?? null) === false) {
            $execute = fn (): mixed => WidgetEvalDatabaseFaults::observeVisitWriteFailure($tenant, $command->conversationId,
                $command->inputSequence, fn (): mixed => $next($command));
        } elseif (in_array($case['case_id'], WidgetEvalDatabaseFaults::READ_CASES, true) && ($case['provider_fixture'] ?? null) === false) {
            $execute = fn (): mixed => WidgetEvalDatabaseFaults::observeReadFailure($tenant, $command->conversationId,
                $command->inputSequence, $case['case_id'], fn (): mixed => $next($command));
        } elseif (in_array($case['case_id'], WidgetEvalProviderFailures::CASES, true) && ($case['provider_fixture'] ?? null) === false) {
            $execute = fn (): mixed => WidgetEvalProviderFailures::run($tenant, $command->conversationId,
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
    '--queue' => $staging ? implode(',', [...array_values(config('queue.lanes')), config('queue.connections.database.queue')]) : config('queue.lanes.agent'),
    '--sleep' => 1,
    '--tries' => 3,
    '--timeout' => 150,
    // The disposable staging run must keep the same container generation for the full corpus.
    '--max-time' => $staging ? 0 : 3600,
], new ConsoleOutput));
