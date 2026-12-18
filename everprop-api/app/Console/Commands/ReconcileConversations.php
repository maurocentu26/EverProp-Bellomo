<?php

namespace App\Console\Commands;

use App\Domain\AgentRuntime\Coordinator\PromptBuilder;
use App\Domain\Conversations\Exceptions\ConversationConflict;
use App\Domain\Conversations\Jobs\DispatchOutboundJob;
use App\Domain\Conversations\Jobs\ProcessMetaWebhookReceipt;
use App\Domain\Conversations\Services\BusinessHours;
use App\Domain\Conversations\Services\ConversationControl;
use App\Domain\Conversations\Services\InboundMessageService;
use App\Domain\Conversations\Services\OutboundDispatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Recovery sweep (S03/S07): Redis is not the source of truth. Platform job: it intentionally
 * sweeps every tenant; it only moves states forward and dispatches by (tenant_id, id).
 * - PROCESSING jobs whose lease expired become UNKNOWN (the worker may have died after the HTTP
 *   call); they are never resent automatically.
 * - PENDING/RETRY jobs that are due are re-enqueued (lost queue message, Redis restart).
 */
final class ReconcileConversations extends Command
{
    protected $signature = 'everprop:conversations:reconcile';

    protected $description = 'Mark expired dispatch leases UNKNOWN, re-enqueue due outbound jobs and WhatsApp webhook receipts, and hand off stuck assistant turns';

    public function handle(): int
    {
        $expired = DB::table('outbound_jobs')->where('status', 'PROCESSING')->where('lease_expires_at', '<', now())
            ->update(['status' => 'UNKNOWN', 'last_error_code' => 'LEASE_EXPIRED', 'lease_expires_at' => null]);
        DB::table('messages as m')->join('outbound_jobs as j', fn ($j) => $j->on('j.message_id', '=', 'm.id')->on('j.tenant_id', '=', 'm.tenant_id'))
            ->where('j.status', 'UNKNOWN')->where('m.delivery_status', 'QUEUED')->update(['m.delivery_status' => 'UNKNOWN']);
        // A late SENT from a worker whose lease expired is still accepted by the dispatcher (same nonce).

        // EVP-127: a bot reply stuck in UNKNOWN by a dead worker hands the conversation to a person, like any undelivered
        // bot reply. Selected by state, not by this sweep's update: a handoff that errors is retried next sweep, and once
        // done the conversation is no longer under the bot with that epoch, so it never alerts twice.
        $lost = DB::table('outbound_jobs as j')->join('conversations as c', fn ($j) => $j->on('c.id', '=', 'j.conversation_id')->on('c.tenant_id', '=', 'j.tenant_id'))
            ->where('j.status', 'UNKNOWN')->where('j.last_error_code', 'LEASE_EXPIRED')->whereNotNull('j.control_epoch')
            ->whereColumn('c.control_epoch', 'j.control_epoch')->whereIn('c.control_state', ConversationControl::BOT_STATES)
            ->limit(200)->get(['j.tenant_id', 'j.conversation_id', 'j.control_epoch']);
        foreach ($lost as $job) {
            try {
                DB::transaction(fn () => app(OutboundDispatcher::class)->handOffUndelivered((int) $job->tenant_id, (int) $job->conversation_id,
                    (int) $job->control_epoch, 'UNKNOWN', 'LEASE_EXPIRED', 0), 3);
            } catch (\Throwable $e) {
                report($e); // one bad row must not stop the sweep
            }
        }

        $due = DB::table('outbound_jobs')->whereIn('status', ['PENDING', 'RETRY'])->where('scheduled_at', '<=', now())
            ->whereNotNull('message_id')->orderBy('scheduled_at')->limit(500)->get(['id', 'tenant_id']);
        foreach ($due as $job) {
            DispatchOutboundJob::dispatch((int) $job->tenant_id, (int) $job->id);
        }

        // Meta webhook receipts stored before the 200 whose job was lost, is due for retry, or whose worker died
        // (PROCESSING lease in next_attempt_at expired). Processing is idempotent; after 10 attempts → DEAD_LETTER.
        $whatsapp = fn () => DB::table('webhook_receipts')->where('provider', 'META')
            ->whereIn('provider_object', ['whatsapp_messages', 'messenger_messages', 'instagram_messages']);
        $whatsapp()->whereIn('processing_status', ['RECEIVED', 'RETRY', 'PROCESSING'])->where('attempt_count', '>=', 10)
            ->update(['processing_status' => 'DEAD_LETTER', 'last_error_code' => 'MAX_ATTEMPTS']);
        $whatsapp()->where('processing_status', 'PROCESSING')->where('next_attempt_at', '<', now())
            ->update(['processing_status' => 'RETRY', 'last_error_code' => 'LEASE_EXPIRED']);
        $receipts = $whatsapp()
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('processing_status', 'RECEIVED')->where('received_at', '<', now()->subMinutes(2)))
                ->orWhere(fn ($q) => $q->where('processing_status', 'RETRY')->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))))
            ->orderBy('received_at')->limit(200)->get(['id', 'tenant_id']);
        foreach ($receipts as $receipt) {
            ProcessMetaWebhookReceipt::dispatch((int) $receipt->tenant_id, (int) $receipt->id);
        }
        // Failed receipts keep the client text only until expires_at (30 days) for review; so do recorded post comments
        // (EVP-147: VERIFIED receipts, never processed yet), which are not in the processing set above.
        DB::table('webhook_receipts')->where('provider', 'META')
            ->whereIn('provider_object', ['whatsapp_messages', 'messenger_messages', 'instagram_messages', 'instagram_comments', 'facebook_comments'])
            ->where('expires_at', '<', now())->where('raw_payload', '!=', DB::raw("CAST('".ProcessMetaWebhookReceipt::REDACTED."' AS JSON)"))
            ->update(['raw_payload' => ProcessMetaWebhookReceipt::REDACTED]);

        // Assistant turns that died mid-way (worker crash): fail them and hand the conversation to a human,
        // so a visitor is never left in AI_ACTIVE without an answer.
        $stuck = DB::table('chatbot_runs')->where('status', 'STARTED')->where('started_at', '<', now()->subMinutes(5))
            ->whereNotNull('conversation_id')->limit(200)->get(['id', 'tenant_id', 'conversation_id', 'control_epoch', 'provider_run_id']);
        foreach ($stuck as $run) {
            $copilot = str_starts_with((string) $run->provider_run_id, 'suggest:');
            $fail = fn () => DB::table('chatbot_runs')->where('tenant_id', $run->tenant_id)->where('id', $run->id)->where('status', 'STARTED')
                ->update(['status' => 'FAILED', 'decision' => $copilot ? 'IGNORE' : 'HANDOFF', 'error_code' => 'RUN_TIMEOUT', 'completed_at' => now()]);
            try {
                // Reservations of a dead run may have reached the provider: keep them as UNKNOWN (never silently freed).
                DB::table('usage_ledger')->where('tenant_id', $run->tenant_id)->where('operation_key', 'like', 'llm:'.$run->id.':%')
                    ->where('status', 'RESERVED')->update(['status' => 'UNKNOWN']);
                if ($copilot) {
                    $fail(); // a draft nobody received: the advisor already has the conversation

                    continue;
                }
                $result = app(ConversationControl::class)->requestHuman((int) $run->tenant_id, (int) $run->conversation_id, (int) $run->control_epoch,
                    'TOOL_FAILURE: turno del asistente vencido', app(PromptBuilder::class)->unavailableNotice(rescue(fn () => app(BusinessHours::class)->backPhrase((int) $run->tenant_id), null)), 'run:'.$run->id);
                // Marked FAILED only after the handoff: if it errors, the next sweep retries it.
                $fail();
                if ($result['notice_job_id'] !== null) {
                    DispatchOutboundJob::dispatch((int) $run->tenant_id, $result['notice_job_id']);
                }
            } catch (ConversationConflict) {
                $fail(); // control already moved on (advisor or newer epoch)
            } catch (\Throwable $e) {
                report($e); // one bad row must not stop the sweep
            }
        }

        // Assistant switched off (globally or for a tenant, EVP-L01): OPEN conversations left under bot control with
        // a recent unanswered visitor go to humans. Bounded to recent activity: rows that predate the runtime got
        // control_state AI_ACTIVE by column default (forward 2026-09-29.002) and must not flood the inbox.
        $orphaned = 0;
        // Conversations of a (tenant, channel) whose assistant is on are excluded up front, so they cannot fill the
        // 500-row page (EVP-242: per channel). Conservative: anything the SQL cannot read as on is decided per row below.
        $mode = "JSON_EXTRACT(t.settings_json, CONCAT('$.conversations.channel_modes.', ca.channel_type))";
        $aiOn = "ca.channel_type IN ('".implode("','", InboundMessageService::AI_CHANNELS)."') AND ("
            ."JSON_UNQUOTE($mode) = 'AUTONOMOUS' OR ($mode IS NULL"
            ." AND COALESCE(JSON_TYPE(JSON_EXTRACT(t.settings_json, '$.conversations.channel_modes')), 'OBJECT') = 'OBJECT'"
            ." AND JSON_EXTRACT(t.settings_json, '$.conversations.ai_enabled') = CAST('true' AS JSON)))";
        $candidates = DB::table('conversations as c')
            ->join('channel_accounts as ca', fn ($j) => $j->on('ca.id', '=', 'c.channel_account_id')->on('ca.tenant_id', '=', 'c.tenant_id'))
            ->join('tenants as t', 't.id', '=', 'c.tenant_id')
            ->whereIn('c.control_state', ConversationControl::BOT_STATES)
            // NULL (a missing key) must not exclude the row: NOT NULL is NULL in SQL.
            ->when(InboundMessageService::aiAvailable(), fn ($q) => $q->whereRaw("NOT COALESCE(($aiOn), FALSE)"))
            ->where('c.status', 'OPEN')->whereNull('c.closed_at')
            ->where('c.last_inbound_at', '>=', now()->subHours((int) config('conversations.ai_off_sweep_hours', 72)))
            ->where(fn ($q) => $q->whereNull('c.last_outbound_at')->orWhereColumn('c.last_inbound_at', '>', 'c.last_outbound_at'))
            // ponytail: oldest unanswered first; >500 rows failing on every run would still starve the rest (then page by id).
            ->orderBy('c.last_inbound_at')->limit(500)->get(['c.id', 'c.tenant_id', 'ca.channel_type']);
        foreach ($candidates as $c) {
            if (InboundMessageService::aiEnabled((int) $c->tenant_id, (string) $c->channel_type)) {
                continue; // this channel's assistant is on (or was switched on after the list above was read)
            }
            try {
                $orphaned += (int) InboundMessageService::handOffOrphanedBotConversation((int) $c->tenant_id, (int) $c->id);
            } catch (\Throwable $e) {
                report($e); // one bad row must not stop the sweep
            }
        }

        $this->info("expired={$expired} requeued={$due->count()} webhook_receipts={$receipts->count()} stuck_runs={$stuck->count()} ai_off_handoffs={$orphaned}");

        return self::SUCCESS;
    }
}
