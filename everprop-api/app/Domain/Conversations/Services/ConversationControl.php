<?php

namespace App\Domain\Conversations\Services;

use App\Domain\AgentRuntime\Jobs\RunAgentJob;
use App\Domain\Conversations\Exceptions\ConversationConflict;
use App\Domain\Conversations\Notifications\ConversationNeedsAttention;
use App\Domain\CRM\Notifications\LeadAssignedNotification;
use App\Domain\Identity\Enums\RoleCode;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Single writer of the conversation control state (ADR D11).
 *
 * Every transition locks the conversation row, which is also what the dispatcher locks before
 * starting a send. That shared row lock is the serialization point: a takeover either happens
 * before a bot send is claimed (the send is cancelled) or after it (TRANSITION_PENDING until the
 * provider call resolves). Never hold this lock during an LLM or HTTP call.
 */
final class ConversationControl
{
    public const BOT_STATES = ['AI_ACTIVE', 'WAITING_TOOL'];

    /** @return array{state: string, epoch: int, pending_send: bool} */
    public function takeover(int $tenantId, int $conversationId, User $user): array
    {
        return DB::transaction(function () use ($tenantId, $conversationId, $user): array {
            $conversation = $this->lock($tenantId, $conversationId);
            if ($conversation->control_state === 'CLOSED') {
                throw new ConversationConflict('CONVERSATION_CLOSED', 'La conversación está cerrada.');
            }
            if (in_array($conversation->control_state, ['HUMAN_ACTIVE', 'TRANSITION_PENDING'], true)
                && $conversation->controlled_by_user_id !== null
                && (int) $conversation->controlled_by_user_id !== (int) $user->id) {
                throw new ConversationConflict('ALREADY_CONTROLLED', 'Otro asesor ya tiene el control de la conversación.');
            }

            $epoch = (int) $conversation->control_epoch + 1;
            // Bot output of previous epochs that has not started sending is cancelled now.
            $this->cancelPendingBotSends($tenantId, $conversationId, $epoch);
            $inFlight = DB::table('outbound_jobs')->where('tenant_id', $tenantId)->where('conversation_id', $conversationId)
                ->whereNotNull('control_epoch')->whereIn('status', ['PROCESSING', 'UNKNOWN'])->exists();
            $state = $inFlight ? 'TRANSITION_PENDING' : 'HUMAN_ACTIVE';

            $this->write($tenantId, $conversationId, [
                'control_state' => $state,
                'control_epoch' => $epoch,
                'controlled_by_user_id' => $user->id,
                'assigned_user_id' => $user->id,
                'bot_mode' => 'HUMAN_ONLY',
            ]);
            DB::table('chatbot_sessions')->where('tenant_id', $tenantId)->where('conversation_id', $conversationId)
                ->where('status', 'ACTIVE')->update(['status' => 'HANDED_OFF', 'handoff_user_id' => $user->id, 'ended_at' => now()]);
            $this->outbox($tenantId, $conversationId, 'CONVERSATION_TAKEN_OVER', ['epoch' => $epoch, 'user_id' => $user->id, 'state' => $state]);

            return ['state' => $state, 'epoch' => $epoch, 'pending_send' => $inFlight];
        }, 3);
    }

    /**
     * Explicit, audited resume. Never happens by timeout.
     * If the latest non-internal, non-cancelled message is an inbound text from the lead,
     * dispatches an AI turn so the lead is answered right away; otherwise waits for the lead.
     *
     * @return array{state: string, epoch: int}
     */
    public function resume(int $tenantId, int $conversationId, User $user, string $reason): array
    {
        $pendingSequence = null;

        $result = DB::transaction(function () use ($tenantId, $conversationId, $user, $reason, &$pendingSequence): array {
            $conversation = $this->lock($tenantId, $conversationId);
            if (! InboundMessageService::aiEnabled($tenantId, (string) InboundMessageService::channelTypeOf($tenantId, (int) $conversation->channel_account_id))) {
                throw new ConversationConflict('AI_DISABLED', 'La IA todavía no está habilitada para responder.');
            }
            if (! in_array($conversation->control_state, ['HUMAN_ACTIVE', 'WAITING_HUMAN'], true)) {
                throw new ConversationConflict('INVALID_TRANSITION', 'Solo se puede reanudar la IA desde control humano.');
            }
            $epoch = (int) $conversation->control_epoch + 1;
            $this->write($tenantId, $conversationId, [
                'control_state' => 'AI_ACTIVE', 'control_epoch' => $epoch, 'controlled_by_user_id' => null, 'bot_mode' => 'BOT_FIRST',
            ]);
            $this->outbox($tenantId, $conversationId, 'CONVERSATION_AI_RESUMED', ['epoch' => $epoch, 'user_id' => $user->id, 'reason' => mb_substr($reason, 0, 500)]);

            // The visitor's last unanswered text, even if a photo or audio came after it (EVP-115).
            $thread = fn () => DB::table('messages')->where('tenant_id', $tenantId)->where('conversation_id', $conversationId);
            $answered = (int) $thread()->where('direction', 'OUTBOUND')->where('delivery_status', '!=', 'CANCELLED')->max('sequence');
            $pending = $thread()->where('direction', 'INBOUND')->whereIn('message_type', InboundMessageService::TEXT_TURN_TYPES)->where('sequence', '>', $answered)
                ->whereRaw(InboundMessageService::HAS_TEXT_SQL)->max('sequence');

            if ($pending !== null) {
                $pendingSequence = (int) $pending;
                DB::table('chatbot_runs')->where('tenant_id', $tenantId)
                    ->where('provider_run_id', 'turn:'.$conversationId.':'.$pendingSequence)
                    ->update(['provider_run_id' => DB::raw("CONCAT(provider_run_id, ':e', COALESCE(control_epoch, 0))")]);
            }

            return ['state' => 'AI_ACTIVE', 'epoch' => $epoch];
        }, 3);

        if ($pendingSequence !== null) {
            RunAgentJob::dispatch($tenantId, $conversationId, $pendingSequence);
        }

        return $result;
    }

    /**
     * Bot asks for a human. The AI stops producing output for this conversation. An optional notice
     * ("te paso con un asesor") is queued under the NEW epoch and flagged as a handoff notice, so it
     * survives the cancellation of older bot drafts but dies if an advisor takes over first.
     * The assignee is only suggested (e.g. the lead owner) and never overrides an existing one.
     *
     * @return array{state: string, epoch: int, notice_job_id: ?int}
     */
    public function requestHuman(int $tenantId, int $conversationId, int $expectedEpoch, string $reason, ?string $notice = null, ?string $noticeKey = null, ?int $suggestedAssigneeId = null): array
    {
        return DB::transaction(function () use ($tenantId, $conversationId, $expectedEpoch, $reason, $notice, $noticeKey, $suggestedAssigneeId): array {
            $conversation = $this->lock($tenantId, $conversationId);
            $this->assertBotControl($conversation, $expectedEpoch);
            $epoch = (int) $conversation->control_epoch + 1;
            $this->cancelPendingBotSends($tenantId, $conversationId, $epoch);
            $changes = [
                'control_state' => 'WAITING_HUMAN',
                'control_epoch' => $epoch,
                'bot_mode' => 'HUMAN_FIRST',
                'unread_count' => DB::raw('GREATEST(unread_count, 1)'),
            ];
            $candidateAssigneeId = $suggestedAssigneeId;
            if ($conversation->assigned_user_id === null && $candidateAssigneeId === null) {
                $leadOwnerId = DB::table('leads')
                    ->where('tenant_id', $tenantId)
                    ->where('contact_id', $conversation->contact_id)
                    ->where('is_open', 1)
                    ->whereNull('deleted_at')
                    ->orderByDesc('id')
                    ->value('assigned_user_id');
                $candidateAssigneeId = $leadOwnerId !== null ? (int) $leadOwnerId : null;
            }
            // The suggestion comes from CRM data: only an active user of this tenant who can attend is assigned.
            if ($conversation->assigned_user_id === null && $candidateAssigneeId !== null && $this->isEligibleAssignee($tenantId, $candidateAssigneeId)) {
                $changes['assigned_user_id'] = $candidateAssigneeId;
            }
            $this->write($tenantId, $conversationId, $changes);
            $this->outbox($tenantId, $conversationId, 'CONVERSATION_HANDOFF_REQUESTED', ['epoch' => $epoch, 'reason' => mb_substr($reason, 0, 500)]);
            ConversationNeedsAttention::sendFor((object) [
                'tenant_id' => $tenantId,
                'public_id' => $conversation->public_id,
                'controlled_by_user_id' => null,
                'assigned_user_id' => $changes['assigned_user_id'] ?? $conversation->assigned_user_id,
                'reason' => $reason,
            ]);
            // The assistant session ends with the handoff, atomically.
            DB::table('chatbot_sessions')->where('tenant_id', $tenantId)->where('conversation_id', $conversationId)->where('status', 'ACTIVE')
                ->update(['status' => 'HANDED_OFF', 'handoff_reason' => mb_substr($reason, 0, 500), 'ended_at' => now(), 'last_activity_at' => now()]);

            $noticeJobId = null;
            if ($notice !== null && $noticeKey !== null) {
                $fresh = $this->lock($tenantId, $conversationId);
                $noticeJobId = $this->queueOutbound($fresh, $notice, 'BOT', null, $epoch, 'handoff:'.$noticeKey, true)['job_id'];
            }

            return ['state' => 'WAITING_HUMAN', 'epoch' => $epoch, 'notice_job_id' => $noticeJobId];
        }, 3);
    }

    /**
     * Associates the lead's owner with the conversation if unassigned, without changing the control state.
     * When a new lead was created, notifies the assigned advisor.
     *
     * @param  array{lead_id: int, assigned_user_id: ?int, created: bool}  $lead
     */
    public function assignLead(int $tenantId, int $conversationId, array $lead, bool $notify = true, ?int $expectedEpoch = null): ?int
    {
        $assigneeId = $lead['assigned_user_id'] ?? null;
        if ($assigneeId === null) {
            if ($notify && $lead['created']) {
                rescue(fn () => $this->notifyUnassigned($tenantId, $conversationId, (int) $lead['lead_id']));
            }

            return null;
        }

        return DB::transaction(function () use ($tenantId, $conversationId, $lead, $assigneeId, $notify, $expectedEpoch): ?int {
            $conversation = $this->lock($tenantId, $conversationId);
            if ($expectedEpoch !== null && (! in_array($conversation->control_state, self::BOT_STATES, true) || (int) $conversation->control_epoch !== $expectedEpoch)) {
                return $conversation->assigned_user_id ? (int) $conversation->assigned_user_id : null;
            }
            if ($conversation->assigned_user_id !== null || ! $this->isEligibleAssignee($tenantId, (int) $assigneeId)) {
                return $conversation->assigned_user_id ? (int) $conversation->assigned_user_id : null;
            }

            $this->write($tenantId, $conversationId, ['assigned_user_id' => $assigneeId]);
            $this->outbox($tenantId, $conversationId, 'CONVERSATION_LEAD_ASSIGNED', [
                'assigned_user_id' => $assigneeId,
                'lead_id' => $lead['lead_id'],
                'lead_created' => $lead['created'],
            ]);

            if ($notify && $lead['created']) {
                rescue(function () use ($tenantId, $conversation, $lead, $assigneeId): void {
                    $user = User::query()
                        ->where('tenant_id', $tenantId)
                        ->where('id', $assigneeId)
                        ->where('status', 'ACTIVE')
                        ->first();
                    if ($user) {
                        $contact = DB::table('contacts')
                            ->where('tenant_id', $tenantId)
                            ->where('id', $conversation->contact_id)
                            ->first(['display_name', 'phone_e164', 'email']);
                        $contactName = $contact?->display_name ?: ($contact?->phone_e164 ?: ($contact?->email ?: 'Nuevo Contacto'));
                        $leadPublicId = (string) DB::table('leads')->where('tenant_id', $tenantId)->where('id', $lead['lead_id'])->value('public_id');
                        $user->notify(new LeadAssignedNotification(
                            leadPublicId: $leadPublicId,
                            leadName: $contactName,
                            eventType: 'LEAD_CREATED',
                            title: 'Nuevo lead de chat asignado',
                            message: "Ha ingresado un nuevo lead desde el chat: '{$contactName}'",
                            actionUrl: "/admin/conversaciones?c={$conversation->public_id}"
                        ));
                    }
                });
            }

            return (int) $assigneeId;
        }, 3);
    }

    /** EVP-136: the chatbot created a lead the rotation could not assign; admins and managers take it from the conversation. */
    private function notifyUnassigned(int $tenantId, int $conversationId, int $leadId): void
    {
        $row = DB::table('conversations')->join('contacts', fn ($j) => $j->on('contacts.id', '=', 'conversations.contact_id')->on('contacts.tenant_id', '=', 'conversations.tenant_id'))
            ->where('conversations.tenant_id', $tenantId)->where('conversations.id', $conversationId)
            ->first(['conversations.public_id', 'contacts.display_name', 'contacts.phone_e164', 'contacts.email']);
        $leadPublicId = DB::table('leads')->where('tenant_id', $tenantId)->where('id', $leadId)->value('public_id');
        if ($row === null || $leadPublicId === null) {
            return;
        }
        LeadAssignedNotification::sendUnassigned($tenantId, (string) $leadPublicId, $row->display_name ?: ($row->phone_e164 ?: ($row->email ?: 'Nuevo Contacto')),
            'del chat', "/admin/conversaciones?c={$row->public_id}");
    }

    public function isEligibleAssignee(int $tenantId, int $userId): bool
    {
        return DB::table('users')->where('tenant_id', $tenantId)
            ->where('id', $userId)
            ->where('status', 'ACTIVE')
            ->whereNull('deleted_at')
            ->whereIn('role_code', ['TENANT_ADMIN', 'SALES_MANAGER', 'SALES_ADVISOR'])
            ->exists();
    }

    public function close(int $tenantId, int $conversationId, User $user): void
    {
        DB::transaction(function () use ($tenantId, $conversationId, $user): void {
            $conversation = $this->lock($tenantId, $conversationId);
            $epoch = (int) $conversation->control_epoch + 1;
            $this->cancelPendingBotSends($tenantId, $conversationId, $epoch);
            $this->write($tenantId, $conversationId, ['control_state' => 'CLOSED', 'control_epoch' => $epoch, 'status' => 'RESOLVED', 'closed_at' => now()]);
            $this->outbox($tenantId, $conversationId, 'CONVERSATION_CLOSED', ['epoch' => $epoch, 'user_id' => $user->id]);
        }, 3);
    }

    /** @return array{state: string, epoch: int, replayed: bool} */
    public function reopen(int $tenantId, int $conversationId, User $user, int $expectedEpoch): array
    {
        return DB::transaction(function () use ($tenantId, $conversationId, $user, $expectedEpoch): array {
            $conversation = $this->lock($tenantId, $conversationId);
            // Recheck permissions under the same lock as the transition, including reassignment races.
            abort_unless($user->isActive() && (int) $user->tenant_id === $tenantId
                && in_array($user->role(), [RoleCode::TENANT_ADMIN, RoleCode::SALES_MANAGER, RoleCode::SALES_ADVISOR], true), 403);
            abort_if($user->role() === RoleCode::SALES_ADVISOR && (int) $conversation->assigned_user_id !== (int) $user->id, 403);
            $key = 'conversation-reopen:'.$conversationId.':'.$expectedEpoch;
            $previous = DB::table('domain_outbox')->where('tenant_id', $tenantId)->where('idempotency_key', $key)->first();
            if ($previous !== null) {
                $payload = json_decode($previous->payload_json, true, flags: JSON_THROW_ON_ERROR);

                return ['state' => $payload['state'], 'epoch' => $payload['epoch'], 'replayed' => true];
            }
            if ($conversation->control_state !== 'CLOSED' || (int) $conversation->control_epoch !== $expectedEpoch) {
                throw new ConversationConflict('STALE_CONTROL', 'La conversación cambió. Actualizá la bandeja antes de reabrirla.');
            }

            $result = $this->reopenLocked($conversation, $user, (int) $conversation->next_sequence, $key);
            if ($result['state'] === 'WAITING_HUMAN') {
                ConversationNeedsAttention::sendFor((object) ['tenant_id' => $tenantId, 'public_id' => $conversation->public_id,
                    'controlled_by_user_id' => null, 'assigned_user_id' => $conversation->assigned_user_id]);
            }

            return $result;
        }, 3);
    }

    /** Called inside inbound's transaction after locking the thread and storing its new message. */
    public function reopenFromInbound(object $conversation, int $sequence): void
    {
        if ($conversation->control_state === 'CLOSED') {
            $this->reopenLocked($conversation, null, $sequence, 'conversation-recontact:'.$conversation->id.':'.$conversation->control_epoch);
        }
    }

    /** @return array{state: string, epoch: int, replayed: bool} */
    private function reopenLocked(object $conversation, ?User $actor, int $sequence, string $key): array
    {
        $tenantId = (int) $conversation->tenant_id;
        $id = (int) $conversation->id;
        $epoch = (int) $conversation->control_epoch + 1;
        $assignee = $actor === null ? null : DB::table('users')->where('tenant_id', $tenantId)
            ->where('id', $conversation->assigned_user_id)->where('status', 'ACTIVE')->whereNull('deleted_at')
            ->whereIn('role_code', ['TENANT_ADMIN', 'SALES_MANAGER', 'SALES_ADVISOR'])->value('id');
        $this->cancelPendingBotSends($tenantId, $id, $epoch);
        $pending = $assignee !== null && DB::table('outbound_jobs')->where('tenant_id', $tenantId)->where('conversation_id', $id)
            ->whereNotNull('control_epoch')->whereIn('status', ['PROCESSING', 'UNKNOWN'])->exists();
        $state = $assignee === null ? 'WAITING_HUMAN' : ($pending ? 'TRANSITION_PENDING' : 'HUMAN_ACTIVE');
        $this->write($tenantId, $id, ['control_state' => $state, 'control_epoch' => $epoch,
            'controlled_by_user_id' => $assignee, 'status' => 'OPEN', 'closed_at' => null, 'bot_mode' => 'HUMAN_ONLY']);
        DB::table('domain_outbox')->insert([
            'tenant_id' => $tenantId, 'aggregate_type' => 'CONVERSATION', 'aggregate_id' => $id,
            'event_type' => 'CONVERSATION_REOPENED', 'idempotency_key' => $key,
            'payload_json' => json_encode(['schema_version' => 1, 'conversation_id' => $id, 'epoch' => $epoch,
                'state' => $state, 'sequence' => $sequence, 'user_id' => $actor?->id, 'reason' => $actor === null ? 'RECONTACT' : 'MANUAL'], JSON_THROW_ON_ERROR),
            'status' => 'PENDING', 'available_at' => now(),
        ]);
        DB::table('audit_logs')->insert([
            'tenant_id' => $tenantId, 'actor_user_id' => $actor?->id, 'actor_type' => $actor === null ? 'SYSTEM' : 'USER',
            'action_code' => 'CONVERSATION_REOPENED', 'entity_type' => 'CONVERSATION', 'entity_id' => $id,
            'before_json' => json_encode(['state' => 'CLOSED', 'epoch' => (int) $conversation->control_epoch], JSON_THROW_ON_ERROR),
            'after_json' => json_encode(['state' => $state, 'epoch' => $epoch, 'sequence' => $sequence], JSON_THROW_ON_ERROR), 'occurred_at' => now(),
        ]);

        return ['state' => $state, 'epoch' => $epoch, 'replayed' => false];
    }

    /**
     * Stores a bot reply as a QUEUED message + outbound job bound to the epoch the generation started
     * with. Rejects with STALE_CONTROL if control changed meanwhile: the draft is discarded, not sent.
     *
     * @param  list<string>  $projectIds
     * @return array{message_id: int, job_id: int, sequence: int, replayed: bool}
     */
    public function proposeBotReply(int $tenantId, int $conversationId, int $expectedEpoch, string $text, string $idempotencyKey, array $projectIds = []): array
    {
        return DB::transaction(function () use ($tenantId, $conversationId, $expectedEpoch, $text, $idempotencyKey, $projectIds): array {
            $conversation = $this->lock($tenantId, $conversationId);
            $this->assertBotControl($conversation, $expectedEpoch);
            // Switched off while the model was thinking (EVP-L01): the reply must not go out.
            $channel = (string) InboundMessageService::channelTypeOf($tenantId, (int) $conversation->channel_account_id);
            if (! InboundMessageService::aiEnabled($tenantId, $channel)) {
                throw new ConversationConflict('AI_DISABLED', 'La IA está apagada para este cliente.');
            }

            return $this->queueOutbound($conversation, $text, 'BOT', null, $expectedEpoch, 'bot:'.$idempotencyKey,
                projectIds: $channel === 'WEB_CHAT' ? $projectIds : []);
        }, 3);
    }

    /**
     * Human reply: only the controlling advisor, and only under human control.
     *
     * @param  array<string, mixed>|null  $media  stored attachment (ConversationAttachments::store); $text is then its caption
     * @return array{message_id: int, job_id: int, sequence: int, replayed: bool}
     */
    public function humanReply(int $tenantId, int $conversationId, User $user, string $text, string $idempotencyKey, ?array $media = null): array
    {
        return DB::transaction(function () use ($tenantId, $conversationId, $user, $text, $idempotencyKey, $media): array {
            $conversation = $this->lock($tenantId, $conversationId);
            if ($conversation->control_state !== 'HUMAN_ACTIVE' || (int) $conversation->controlled_by_user_id !== (int) $user->id) {
                throw new ConversationConflict('NOT_IN_CONTROL', 'Tomá el control de la conversación antes de responder.');
            }
            $key = 'user:'.$user->id.':c'.$conversationId.':'.$idempotencyKey;
            // Same rule the dispatcher enforces, checked up front so the advisor keeps the draft and sees why.
            // A retry of an already queued reply is a replay, not a new send: it skips the check.
            $channel = (array) DB::table('channel_accounts')->where('tenant_id', $tenantId)->where('id', $conversation->channel_account_id)->first();
            $blocked = DB::table('outbound_jobs')->where('tenant_id', $tenantId)->where('idempotency_key', $key)->exists()
                ? null : app(ChannelPolicy::class)->check($tenantId, $conversationId, $channel);
            if ($blocked === 'OUTSIDE_SERVICE_WINDOW') {
                throw new ConversationConflict($blocked, 'Pasaron más de 24 horas desde el último mensaje del cliente por WhatsApp. Solo se puede escribir con una plantilla aprobada, o esperar a que el cliente vuelva a escribir.');
            }
            if ($blocked !== null) {
                throw new ConversationConflict($blocked, 'Este canal no está disponible para enviar mensajes.');
            }

            return $this->queueOutbound($conversation, $text, 'USER', $user->id, null, $key, media: $media);
        }, 3);
    }

    /**
     * Approved WhatsApp template from the advisor in control: the only send allowed outside the 24 h window.
     * Stored with its rendered text so the thread reads like any reply.
     *
     * @param  array{name: string, language: string, body: string}  $template
     * @param  list<string>  $params
     * @return array{message_id: int, job_id: int, sequence: int, replayed: bool}
     */
    public function humanTemplate(int $tenantId, int $conversationId, User $user, array $template, array $params, string $idempotencyKey): array
    {
        return DB::transaction(function () use ($tenantId, $conversationId, $user, $template, $params, $idempotencyKey): array {
            $conversation = $this->lock($tenantId, $conversationId);
            if ($conversation->control_state !== 'HUMAN_ACTIVE' || (int) $conversation->controlled_by_user_id !== (int) $user->id) {
                throw new ConversationConflict('NOT_IN_CONTROL', 'Tomá el control de la conversación antes de responder.');
            }
            $key = 'user:'.$user->id.':c'.$conversationId.':'.$idempotencyKey;
            $channel = (array) DB::table('channel_accounts')->where('tenant_id', $tenantId)->where('id', $conversation->channel_account_id)->first();
            $blocked = DB::table('outbound_jobs')->where('tenant_id', $tenantId)->where('idempotency_key', $key)->exists()
                ? null : app(ChannelPolicy::class)->check($tenantId, $conversationId, $channel, $template['name']);
            if ($blocked !== null) {
                throw new ConversationConflict($blocked, $blocked === 'TEMPLATE_NOT_APPROVED'
                    ? 'Esa plantilla no está aprobada para este número. Actualizá la lista de plantillas.' : 'Este canal no está disponible para enviar mensajes.');
            }

            return $this->queueOutbound($conversation, WhatsAppTemplates::render($template['body'], $params), 'USER', $user->id, null, $key,
                template: ['name' => $template['name'], 'language' => $template['language'], 'params' => $params]);
        }, 3);
    }

    /**
     * EVP-91: first WhatsApp message to a lead's contact that has no thread yet on this number. Meta only accepts
     * an approved template to open a conversation, so the thread is created under the advisor's control together
     * with that template. A replay of the same key returns the first result; an existing thread is never reused.
     *
     * @param  array<string, mixed>  $channel  ACTIVE WhatsApp channel_accounts row of the tenant
     * @param  array{name: string, language: string, body: string}  $template
     * @param  list<string>  $params
     * @return array{conversation_public_id: string, message_id: int, job_id: int, sequence: int, replayed: bool}
     */
    public function startWithTemplate(int $tenantId, array $channel, int $contactId, string $waId, User $user, array $template, array $params, string $idempotencyKey): array
    {
        return DB::transaction(function () use ($tenantId, $channel, $contactId, $waId, $user, $template, $params, $idempotencyKey): array {
            $key = 'user:'.$user->id.':start:'.$channel['id'].':'.$waId.':'.$idempotencyKey;
            $text = WhatsAppTemplates::render($template['body'], $params);
            $payload = ['name' => $template['name'], 'language' => $template['language'], 'params' => $params];
            $thread = fn () => DB::table('conversations')->where('tenant_id', $tenantId)->where('channel_account_id', $channel['id'])
                ->where('provider_thread_id', 'wa:'.$waId)->lockForUpdate()->first();
            // Serialize starters on the channel row, like inbound creation does.
            DB::table('channel_accounts')->where('tenant_id', $tenantId)->where('id', $channel['id'])->lockForUpdate()->first();
            $conversation = $thread();
            if ($conversation !== null) {
                if (DB::table('outbound_jobs')->where('tenant_id', $tenantId)->where('idempotency_key', $key)->exists()) {
                    return ['conversation_public_id' => (string) $conversation->public_id]
                        + $this->queueOutbound($conversation, $text, 'USER', $user->id, null, $key, template: $payload);
                }
                throw new ConversationConflict('CONVERSATION_EXISTS', 'Este cliente ya tiene una conversación: abrila desde la bandeja.');
            }
            $blocked = app(ChannelPolicy::class)->check($tenantId, 0, $channel, $template['name']);
            if ($blocked !== null) {
                throw new ConversationConflict($blocked, $blocked === 'TEMPLATE_NOT_APPROVED'
                    ? 'Esa plantilla no está aprobada para este número. Actualizá la lista de plantillas.' : 'Este canal no está disponible para enviar mensajes.');
            }
            $identity = DB::table('contact_identities')->where('tenant_id', $tenantId)->where('channel_type', 'WHATSAPP')
                ->where('provider_scope_id', '')->where('provider_user_id', $waId)->value('contact_id');
            if ($identity !== null && (int) $identity !== $contactId) {
                throw new ConversationConflict('IDENTITY_OF_ANOTHER_CONTACT', 'Ese número de WhatsApp pertenece a otro contacto: revisalo en Leads.');
            }
            $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.v');
            if ($identity === null) {
                // So the client's reply resolves to the lead's contact instead of creating a new one.
                DB::table('contact_identities')->insert([
                    'tenant_id' => $tenantId, 'contact_id' => $contactId, 'channel_type' => 'WHATSAPP', 'provider_scope_id' => '',
                    'provider_user_id' => $waId, 'identity_hash' => hash('sha256', "WHATSAPP\0".$waId, true),
                    'is_primary' => 0, 'is_verified' => 0, 'first_seen_at' => $now, 'last_seen_at' => $now,
                ]);
            }
            DB::table('conversations')->insert([
                'tenant_id' => $tenantId, 'public_id' => (string) Str::uuid(), 'contact_id' => $contactId,
                'channel_account_id' => $channel['id'], 'provider_thread_id' => 'wa:'.$waId, 'status' => 'OPEN',
                'bot_mode' => 'HUMAN_ONLY', 'control_state' => 'HUMAN_ACTIVE', 'controlled_by_user_id' => $user->id,
                'assigned_user_id' => $user->id, 'last_activity_at' => $now,
            ]);
            $conversation = $thread();
            $this->outbox($tenantId, (int) $conversation->id, 'CONVERSATION_STARTED_BY_USER', ['user_id' => $user->id, 'template' => $template['name']]);

            return ['conversation_public_id' => (string) $conversation->public_id]
                + $this->queueOutbound($conversation, $text, 'USER', $user->id, null, $key, template: $payload);
        }, 3);
    }

    /**
     * Internal note (S04). Stored as an INTERNAL message in the thread's sequence: the widget, the
     * assistant's history and the transports only read INBOUND/OUTBOUND, so it never leaves the team.
     * Idempotent per author and key through the existing unique provider_message_id.
     *
     * @return array{sequence: int, replayed: bool}
     */
    public function addNote(int $tenantId, int $conversationId, User $user, string $text, string $idempotencyKey): array
    {
        return DB::transaction(function () use ($tenantId, $conversationId, $user, $text, $idempotencyKey): array {
            $conversation = $this->lock($tenantId, $conversationId);
            $key = 'note:c'.$conversationId.':u'.$user->id.':'.$idempotencyKey;
            $existing = DB::table('messages')->where('tenant_id', $tenantId)->where('conversation_id', $conversationId)
                ->where('provider_message_id', $key)->first(['sequence', 'text_body']);
            if ($existing !== null) {
                if ($existing->text_body !== $text) {
                    throw new ConversationConflict('IDEMPOTENCY_CONFLICT', 'La clave ya se usó con otro contenido.');
                }

                return ['sequence' => (int) $existing->sequence, 'replayed' => true];
            }
            $sequence = (int) $conversation->next_sequence;
            DB::table('messages')->insert([
                'tenant_id' => $tenantId, 'conversation_id' => $conversationId, 'channel_account_id' => $conversation->channel_account_id,
                'sequence' => $sequence, 'provider_message_id' => $key, 'direction' => 'INTERNAL', 'sender_type' => 'USER',
                'message_type' => 'TEXT', 'text_body' => $text, 'metadata_json' => json_encode(['author_user_id' => $user->id], JSON_THROW_ON_ERROR),
                'occurred_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.v'),
            ]);
            // A note is not customer activity: it does not reorder the inbox or touch unread counts.
            DB::table('conversations')->where('tenant_id', $tenantId)->where('id', $conversationId)->update(['next_sequence' => $sequence + 1]);

            return ['sequence' => $sequence, 'replayed' => false];
        }, 3);
    }

    /**
     * Records an outbound reply sent directly by an advisor outside EverProp (e.g. Meta Business Suite /
     * Instagram app echo) and moves the conversation to manual control with epoch fencing.
     *
     * @param  array<string, mixed>  $metadata
     * @return array{message_id: int, conversation_id: int, sequence: int, state: string, epoch: int, replayed: bool}
     */
    public function recordExternalHumanReply(
        int $tenantId,
        int $channelAccountId,
        int $contactId,
        string $threadId,
        string $providerMessageId,
        string $messageType,
        ?string $text,
        array $metadata,
        CarbonImmutable $occurredAt,
    ): array {
        return DB::transaction(function () use (
            $tenantId,
            $channelAccountId,
            $contactId,
            $threadId,
            $providerMessageId,
            $messageType,
            $text,
            $metadata,
            $occurredAt,
        ): array {
            $existingMessage = DB::table('messages')
                ->where('tenant_id', $tenantId)
                ->where('channel_account_id', $channelAccountId)
                ->where('provider_message_id', $providerMessageId)
                ->first(['id', 'conversation_id', 'sequence']);
            if ($existingMessage !== null) {
                $conv = DB::table('conversations')
                    ->where('tenant_id', $tenantId)
                    ->where('id', $existingMessage->conversation_id)
                    ->first(['control_state', 'control_epoch']);

                return [
                    'message_id' => (int) $existingMessage->id,
                    'conversation_id' => (int) $existingMessage->conversation_id,
                    'sequence' => (int) $existingMessage->sequence,
                    'state' => (string) ($conv->control_state ?? 'HUMAN_ACTIVE'),
                    'epoch' => (int) ($conv->control_epoch ?? 1),
                    'replayed' => true,
                ];
            }

            $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.v');
            $conversation = $this->lockOrCreateExternalConversation($tenantId, $channelAccountId, $contactId, $threadId, $now);

            // Re-check under the conversation lock for race-safe idempotency.
            $existingUnderLock = DB::table('messages')
                ->where('tenant_id', $tenantId)
                ->where('channel_account_id', $channelAccountId)
                ->where('provider_message_id', $providerMessageId)
                ->first(['id', 'sequence']);
            if ($existingUnderLock !== null) {
                return [
                    'message_id' => (int) $existingUnderLock->id,
                    'conversation_id' => (int) $conversation->id,
                    'sequence' => (int) $existingUnderLock->sequence,
                    'state' => (string) $conversation->control_state,
                    'epoch' => (int) $conversation->control_epoch,
                    'replayed' => true,
                ];
            }

            $sequence = (int) $conversation->next_sequence;
            $occurred = $occurredAt->utc()->format('Y-m-d H:i:s.v');
            $messageId = (int) DB::table('messages')->insertGetId([
                'tenant_id' => $tenantId,
                'conversation_id' => $conversation->id,
                'channel_account_id' => $channelAccountId,
                'sequence' => $sequence,
                'provider_message_id' => $providerMessageId,
                'direction' => 'OUTBOUND',
                'sender_type' => 'USER',
                'message_type' => $messageType,
                'text_body' => $text,
                'metadata_json' => $metadata === [] ? null : json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'delivery_status' => 'SENT',
                'occurred_at' => $occurred,
                'sent_at' => $occurred,
                'created_at' => $now,
            ]);

            $conversationId = (int) $conversation->id;
            $epoch = (int) $conversation->control_epoch + 1;
            $this->cancelPendingBotSends($tenantId, $conversationId, $epoch);
            $inFlight = DB::table('outbound_jobs')
                ->where('tenant_id', $tenantId)
                ->where('conversation_id', $conversationId)
                ->whereNotNull('control_epoch')
                ->whereIn('status', ['PROCESSING', 'UNKNOWN'])
                ->exists();
            $state = $inFlight ? 'TRANSITION_PENDING' : 'HUMAN_ACTIVE';

            $convUpdate = [
                'control_state' => $state,
                'control_epoch' => $epoch,
                'bot_mode' => 'HUMAN_ONLY',
                'next_sequence' => $sequence + 1,
                'last_outbound_at' => $now,
                'last_activity_at' => $now,
                'status' => 'OPEN',
                'closed_at' => null,
                'state_version' => DB::raw('state_version + 1'),
            ];
            if ($conversation->control_state === 'CLOSED') {
                $convUpdate['controlled_by_user_id'] = null;
            }
            DB::table('conversations')
                ->where('tenant_id', $tenantId)
                ->where('id', $conversationId)
                ->update($convUpdate);

            DB::table('chatbot_sessions')
                ->where('tenant_id', $tenantId)
                ->where('conversation_id', $conversationId)
                ->where('status', 'ACTIVE')
                ->update(['status' => 'HANDED_OFF', 'ended_at' => $now]);

            DB::table('domain_outbox')->insert([
                'tenant_id' => $tenantId,
                'aggregate_type' => 'CONVERSATION',
                'aggregate_id' => $conversationId,
                'event_type' => 'CONVERSATION_TAKEN_OVER',
                'idempotency_key' => 'conversation_taken_over:'.$conversationId.':echo:'.$messageId.':'.$epoch,
                'payload_json' => json_encode([
                    'schema_version' => 1,
                    'conversation_id' => $conversationId,
                    'epoch' => $epoch,
                    'user_id' => null,
                    'source' => 'meta_echo',
                    'state' => $state,
                ], JSON_THROW_ON_ERROR),
                'status' => 'PENDING',
                'available_at' => $now,
            ]);

            return [
                'message_id' => $messageId,
                'conversation_id' => $conversationId,
                'sequence' => $sequence,
                'state' => $state,
                'epoch' => $epoch,
                'replayed' => false,
            ];
        }, 3);
    }

    private function lockOrCreateExternalConversation(
        int $tenantId,
        int $channelAccountId,
        int $contactId,
        string $threadId,
        string $now,
    ): object {
        $find = fn (bool $lock) => DB::table('conversations')
            ->where('tenant_id', $tenantId)
            ->where('channel_account_id', $channelAccountId)
            ->where('provider_thread_id', $threadId)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first();

        $existing = $find(false);
        if ($existing !== null) {
            return $this->lock($tenantId, (int) $existing->id);
        }

        DB::table('channel_accounts')->where('tenant_id', $tenantId)->where('id', $channelAccountId)->lockForUpdate()->first();
        $conversation = $find(true);
        if ($conversation !== null) {
            return $conversation;
        }

        DB::table('conversations')->insert([
            'tenant_id' => $tenantId,
            'public_id' => (string) Str::uuid(),
            'contact_id' => $contactId,
            'channel_account_id' => $channelAccountId,
            'provider_thread_id' => $threadId,
            'status' => 'OPEN',
            'bot_mode' => 'HUMAN_ONLY',
            'control_state' => 'HUMAN_ACTIVE',
            'last_activity_at' => $now,
        ]);

        return $find(true) ?? throw new \RuntimeException('Conversation could not be created.');
    }

    /** Called by the dispatcher once an in-flight send resolved; completes a pending takeover. */
    public function settleTransition(int $tenantId, int $conversationId): void
    {
        $conversation = $this->lock($tenantId, $conversationId);
        if ($conversation->control_state !== 'TRANSITION_PENDING') {
            return;
        }
        $stillInFlight = DB::table('outbound_jobs')->where('tenant_id', $tenantId)->where('conversation_id', $conversationId)
            ->whereNotNull('control_epoch')->whereIn('status', ['PROCESSING', 'UNKNOWN'])->exists();
        if (! $stillInFlight) {
            $this->write($tenantId, $conversationId, ['control_state' => 'HUMAN_ACTIVE']);
        }
    }

    /**
     * EVP-L02: fixed out-of-hours notice for a conversation waiting for a person. Sent with the handoff-notice flag
     * (the dispatcher already lets those through under WAITING_HUMAN) and the current epoch, so a takeover cancels it.
     * Idempotent per inbound message, at most one every 12 h per conversation; nothing once an advisor took control.
     */
    public function queueAwayNotice(int $tenantId, int $conversationId, string $text, string $key): ?int
    {
        return DB::transaction(function () use ($tenantId, $conversationId, $text, $key): ?int {
            $conversation = $this->lock($tenantId, $conversationId);
            if ($conversation->control_state !== 'WAITING_HUMAN') {
                return null;
            }
            // At most one every 12 h per conversation: reading the chat resets the alert episode, not the visitor's wait.
            // ponytail: LIKE on the key prefix is fine per conversation; an indexed notice column if it ever matters.
            $recent = DB::table('outbound_jobs')->where('tenant_id', $tenantId)->where('conversation_id', $conversationId)
                ->where('idempotency_key', 'like', 'away:%')->where('scheduled_at', '>=', now('UTC')->subHours(12)->format('Y-m-d H:i:s.v'))->exists(); // app clock, like queueOutbound
            if ($recent) {
                return null;
            }

            return $this->queueOutbound($conversation, $text, 'BOT', null, (int) $conversation->control_epoch, 'away:'.$key, true)['job_id'];
        }, 3);
    }

    /**
     * EVP-250: fixed bot notice for unsupported inbound media without text. Epoch-fenced under the conversation
     * lock (without handoff_notice, so a takeover cancels it) and re-checks the channel's assistant mode.
     */
    public function queueBotNotice(int $tenantId, int $conversationId, string $text, string $key): ?int
    {
        return DB::transaction(function () use ($tenantId, $conversationId, $text, $key): ?int {
            $conversation = $this->lock($tenantId, $conversationId);
            if (! in_array($conversation->control_state, self::BOT_STATES, true)) {
                return null;
            }
            $channelType = InboundMessageService::channelTypeOf($tenantId, (int) $conversation->channel_account_id);
            if ($channelType === null || ! InboundMessageService::aiEnabled($tenantId, $channelType)) {
                return null;
            }
            $queued = $this->queueOutbound($conversation, $text, 'BOT', null, (int) $conversation->control_epoch, 'media-notice:'.$key, false);

            return $queued['replayed'] ? null : $queued['job_id'];
        }, 3);
    }

    public function lock(int $tenantId, int $conversationId): object
    {
        return DB::table('conversations')->where('tenant_id', $tenantId)->where('id', $conversationId)
            ->lockForUpdate()->first() ?? throw new ConversationConflict('NOT_FOUND', 'Conversación inexistente.', 404);
    }

    private function assertBotControl(object $conversation, int $expectedEpoch): void
    {
        if ((int) $conversation->control_epoch !== $expectedEpoch || ! in_array($conversation->control_state, self::BOT_STATES, true)) {
            throw new ConversationConflict('STALE_CONTROL', 'La conversación cambió de responsable.');
        }
    }

    /**
     * @param  array<string, mixed>|null  $media
     * @param  array{name: string, language: string, params: list<string>}|null  $template
     * @param  list<string>  $projectIds
     * @return array{message_id: int, job_id: int, sequence: int, replayed: bool}
     */
    private function queueOutbound(object $conversation, string $text, string $sender, ?int $userId, ?int $epoch, string $key, bool $handoffNotice = false, ?array $media = null, ?array $template = null, array $projectIds = []): array
    {
        $tenantId = (int) $conversation->tenant_id;
        $metadata = $projectIds === [] ? null : json_encode(['rich_project_ids' => $projectIds], JSON_THROW_ON_ERROR);
        // The same key must refer to the same text, attachment, and projects.
        $contentHash = hash('sha256', $text.($media === null ? '' : "\0".$media['sha256']).($metadata === null ? '' : "\0".$metadata));
        $existing = DB::table('outbound_jobs')->where('tenant_id', $tenantId)->where('idempotency_key', $key)->first(['id', 'message_id', 'payload_json']);
        if ($existing !== null) {
            $payload = json_decode((string) $existing->payload_json, true, 512, JSON_THROW_ON_ERROR);
            if (($payload['text_sha256'] ?? null) !== $contentHash) {
                throw new ConversationConflict('IDEMPOTENCY_CONFLICT', 'La clave ya se usó con otro contenido.');
            }

            return ['message_id' => (int) $existing->message_id, 'job_id' => (int) $existing->id,
                'sequence' => (int) DB::table('messages')->where('tenant_id', $tenantId)->where('id', $existing->message_id)->value('sequence'), 'replayed' => true];
        }

        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.v');
        $sequence = (int) $conversation->next_sequence;
        $messageId = (int) DB::table('messages')->insertGetId([
            'tenant_id' => $tenantId, 'conversation_id' => $conversation->id, 'channel_account_id' => $conversation->channel_account_id,
            'sequence' => $sequence, 'control_epoch' => $epoch, 'direction' => 'OUTBOUND', 'sender_type' => $sender,
            'message_type' => $template !== null ? 'TEMPLATE' : ($media['kind'] ?? 'TEXT'), 'text_body' => $media !== null && $text === '' ? null : $text,
            'media_json' => $media === null ? null : json_encode($media, JSON_THROW_ON_ERROR),
            'metadata_json' => $metadata, 'delivery_status' => 'QUEUED', 'occurred_at' => $now,
        ]);
        $jobId = (int) DB::table('outbound_jobs')->insertGetId([
            'tenant_id' => $tenantId, 'channel_account_id' => $conversation->channel_account_id, 'conversation_id' => $conversation->id,
            'message_id' => $messageId, 'control_epoch' => $epoch, 'requested_by_user_id' => $userId, 'idempotency_key' => $key,
            'job_type' => 'SEND_MESSAGE', 'payload_json' => json_encode(['text_sha256' => $contentHash] + ($template !== null ? ['template' => $template] : []) + ($handoffNotice ? ['handoff_notice' => true] : []), JSON_THROW_ON_ERROR),
            'status' => 'PENDING', 'scheduled_at' => $now,
        ]);
        DB::table('conversations')->where('tenant_id', $tenantId)->where('id', $conversation->id)->update([
            'next_sequence' => $sequence + 1, 'last_outbound_at' => $now, 'last_activity_at' => $now, 'state_version' => DB::raw('state_version + 1'),
        ]);

        return ['message_id' => $messageId, 'job_id' => $jobId, 'sequence' => $sequence, 'replayed' => false];
    }

    private function cancelPendingBotSends(int $tenantId, int $conversationId, int $newEpoch): void
    {
        $jobs = DB::table('outbound_jobs')->where('tenant_id', $tenantId)->where('conversation_id', $conversationId)
            ->whereNotNull('control_epoch')->where('control_epoch', '<', $newEpoch)->whereIn('status', ['PENDING', 'RETRY']);
        $messageIds = (clone $jobs)->pluck('message_id')->filter()->all();
        $jobs->update(['status' => 'CANCELLED', 'last_error_code' => 'STALE_CONTROL']); // $jobs is tenant-scoped above
        if ($messageIds !== []) {
            DB::table('messages')->where('tenant_id', $tenantId)->whereIn('id', $messageIds)->update(['delivery_status' => 'CANCELLED']);
        }
    }

    /** @param array<string, mixed> $changes */
    private function write(int $tenantId, int $conversationId, array $changes): void
    {
        DB::table('conversations')->where('tenant_id', $tenantId)->where('id', $conversationId)
            ->update($changes + ['state_version' => DB::raw('state_version + 1'), 'last_activity_at' => now()]);
    }

    /** @param array<string, mixed> $payload */
    private function outbox(int $tenantId, int $conversationId, string $type, array $payload): void
    {
        DB::table('domain_outbox')->insert([
            'tenant_id' => $tenantId, 'aggregate_type' => 'CONVERSATION', 'aggregate_id' => $conversationId, 'event_type' => $type,
            'idempotency_key' => strtolower($type).':'.$conversationId.':'.Str::uuid(),
            'payload_json' => json_encode(['schema_version' => 1, 'conversation_id' => $conversationId] + $payload, JSON_THROW_ON_ERROR),
            'status' => 'PENDING', 'available_at' => now(),
        ]);
    }
}
