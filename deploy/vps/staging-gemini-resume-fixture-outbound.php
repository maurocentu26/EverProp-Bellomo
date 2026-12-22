<?php

use App\Domain\Conversations\Jobs\DispatchOutboundJob;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
require_once 'tests/e2e/gemini-widget-staging-fixtures.php';

try {
    $fixtures = WidgetStagingFixtures::fromInput(getenv('E2E_QA_RECOVERY_RUN_ID'));
    $usage = static fn (): array => [DB::table('usage_ledger')->count(), DB::table('usage_ledger')->sum('actual_micros')];
    $before = $usage();
    [$outboundId, $messageId, $rescheduled] = DB::transaction(static function () use ($fixtures): array {
        $tenant = DB::table('tenants')->where('slug', WidgetStagingFixtures::SLOT)->sole(['id', 'settings_json']);
        $settings = json_decode($tenant->settings_json, true, flags: JSON_THROW_ON_ERROR);
        $fixture = $fixtures->activeTenant(data_get($settings, 'gemini_widget_staging.slug') ?? '');
        $clock = data_get($settings, 'gemini_widget_eval.clock_utc');
        $frozenTime = is_string($clock) ? strtotime($clock.' UTC') : false;
        if ((int) $fixture->id !== (int) $tenant->id || data_get($settings, 'gemini_widget_eval.case_id') !== 'FAIL-017'
            || $frozenTime === false || $frozenTime <= time()
            || DB::table('chatbot_runs')->where('status', 'STARTED')->exists()
            || DB::table('usage_ledger')->whereIn('status', ['RESERVED', 'UNKNOWN'])->exists()) {
            throw new RuntimeException('QA_FIXTURE_NOT_SETTLED_OR_NOT_IDENTIFIED');
        }

        $turn = DB::table('chatbot_runs')->where('tenant_id', $tenant->id)->where('provider_run_id', 'like', 'turn:%')->sole();
        if ((int) $turn->input_sequence !== 1 || $turn->status !== 'FAILED' || $turn->decision !== 'HANDOFF' || $turn->error_code !== 'VALIDATION_ERROR') {
            throw new RuntimeException('QA_ORIGINAL_FAILED_TURN_REQUIRED');
        }
        $conversation = DB::table('conversations')->where('tenant_id', $tenant->id)->where('id', $turn->conversation_id)
            ->where('control_state', 'WAITING_HUMAN')->lockForUpdate()->sole();
        $outbound = DB::table('outbound_jobs')->where('tenant_id', $tenant->id)->where('conversation_id', $conversation->id)
            ->where('job_type', 'SEND_MESSAGE')->lockForUpdate()->sole();
        $message = DB::table('messages')->where('tenant_id', $tenant->id)->where('conversation_id', $conversation->id)
            ->where('id', $outbound->message_id)->where('direction', 'OUTBOUND')->where('sender_type', 'BOT')->sole();
        $channel = DB::table('channel_accounts')->where('tenant_id', $tenant->id)->where('id', $outbound->channel_account_id)->sole();
        $details = json_decode($outbound->payload_json, true, flags: JSON_THROW_ON_ERROR);
        if ($channel->channel_type !== 'WEB_CHAT' || $channel->id !== $message->channel_account_id
            || $outbound->control_epoch !== $conversation->control_epoch || $message->control_epoch !== $conversation->control_epoch
            || ($details['handoff_notice'] ?? null) !== true || $message->message_type !== 'TEXT' || $message->media_json !== null) {
            throw new RuntimeException('QA_SYNTHETIC_WEB_HANDOFF_REQUIRED');
        }

        $queue = DB::table('jobs');
        if ($outbound->status === 'SENT' && $message->delivery_status === 'SENT' && (int) $outbound->attempt_count === 1 && ! $queue->exists()) {
            return [$outbound->id, $message->id, false];
        }
        $job = $queue->lockForUpdate()->sole();
        $payload = json_decode($job->payload, true, flags: JSON_THROW_ON_ERROR);
        $expected = new DispatchOutboundJob((int) $tenant->id, (int) $outbound->id);
        $command = $payload['data']['command'] ?? null;
        // Dispatch adds an opaque lock owner. Compare the rest of the serialized job without deserializing it.
        $command = is_string($command) ? preg_replace('/s:15:"uniqueLockOwner";s:16:"[A-Za-z0-9]{16}";/',
            's:15:"uniqueLockOwner";s:0:"";', $command, 1) : null;
        if ($outbound->status !== 'PENDING' || (int) $outbound->attempt_count !== 0 || $message->delivery_status !== 'QUEUED'
            || $job->queue !== $expected->queue || $job->reserved_at !== null || (int) $job->attempts !== 0
            || ($payload['data']['commandName'] ?? null) !== DispatchOutboundJob::class
            || $command !== serialize($expected)) {
            throw new RuntimeException('QA_OUTBOUND_QUEUE_IDENTITY_MISMATCH');
        }
        $rescheduled = (int) $job->available_at > time();
        if ($rescheduled && (int) $job->available_at !== $frozenTime) {
            throw new RuntimeException('QA_OUTBOUND_SCHEDULE_DOES_NOT_MATCH_FIXTURE');
        }
        if ($rescheduled && $queue->where('id', $job->id)->whereNull('reserved_at')->where('available_at', $job->available_at)
            ->update(['available_at' => time()]) !== 1) {
            throw new RuntimeException('QA_OUTBOUND_RESCHEDULE_CONFLICT');
        }

        return [$outbound->id, $message->id, $rescheduled];
    });

    $deadline = time() + 30;
    do {
        $outbound = DB::table('outbound_jobs')->where('id', $outboundId)->first(['status', 'attempt_count']);
        $status = DB::table('messages')->where('id', $messageId)->value('delivery_status');
        if ($outbound?->status === 'SENT' && (int) $outbound->attempt_count === 1 && $status === 'SENT'
            && ! DB::table('jobs')->exists() && $before === $usage()
            && ! DB::table('usage_ledger')->whereIn('status', ['RESERVED', 'UNKNOWN'])->exists()) {
            printf("staging-qa-outbound settled=true rescheduled=%s delivery=SENT attempts=1 ledger_unchanged=true\n", $rescheduled ? 'true' : 'false');
            exit(0);
        }
        usleep(500_000);
    } while (time() < $deadline);

    throw new RuntimeException('QA_OUTBOUND_SETTLEMENT_NOT_VERIFIED');
} catch (Throwable $error) {
    $reason = $error->getMessage();
    fwrite(STDERR, (preg_match('/\A(?:QA|STAGING)_[A-Z_]+\z/D', $reason) ? $reason : 'QA_OUTBOUND_RECOVERY_FAILED')."\n");
    exit(1);
}
