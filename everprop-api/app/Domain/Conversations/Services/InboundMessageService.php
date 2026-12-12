<?php

namespace App\Domain\Conversations\Services;

use App\Domain\AgentRuntime\Jobs\RunAgentJob;
use App\Domain\Conversations\Data\InboundMessage;
use App\Domain\Conversations\Exceptions\ConversationConflict;
use App\Domain\Conversations\Jobs\DispatchOutboundJob;
use App\Domain\Conversations\Notifications\ConversationNeedsAttention;
use App\Domain\CRM\Services\ContactIdentityResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Persists a normalized inbound message exactly once per (tenant, channel, provider message id),
 * assigns the next per-conversation sequence and records a domain_outbox event in the same
 * transaction. The tenant always comes from the verified channel account, never from the payload.
 */
final class InboundMessageService
{
    /**
     * EVP-115: a text message gets its own assistant turn only if it has a non-whitespace character. The SQL
     * form is used to find that message again; ICU [:space:] covers every ASCII \s, so a message the PHP check
     * skips is never seen as text by the query (which would leave the earlier question unanswered).
     */
    public const HAS_TEXT_SQL = "text_body REGEXP '[^[:space:]]'";

    /** Message types whose non-empty text_body triggers an assistant turn (WhatsApp captions share IMAGE/DOCUMENT). */
    public const TEXT_TURN_TYPES = ['TEXT', 'IMAGE', 'DOCUMENT'];

    /** EVP-250: fixed notice when a visitor sends audio, photo, video or document without text. */
    public const UNSUPPORTED_MEDIA_NOTICE = 'Por acá no puedo escuchar audios ni ver fotos ni archivos. ¿Me escribís tu consulta en texto?';

    /** @var list<string> */
    private const MEDIA_TYPES = ['AUDIO', 'IMAGE', 'VIDEO', 'DOCUMENT'];

    /** EVP-242: channel types whose assistant mode the tenant admin sets one by one; the assistant never answers any other type. */
    public const AI_CHANNELS = ['WEB_CHAT', 'INSTAGRAM_DM', 'FACEBOOK_MESSENGER', 'WHATSAPP'];

    /** Panel mode => [assistant answers, copilot drafts], as AdminAiSettingsController always stored them. */
    public const MODE_SWITCHES = ['AUTONOMOUS' => [true, true], 'COPILOT' => [false, true], 'DISABLED' => [false, false]];

    public static function hasText(?string $text): bool
    {
        return $text !== null && preg_match('/\S/', $text) === 1;
    }

    public function isFileWithoutText(InboundMessage $message): bool
    {
        if (self::hasText($message->text)) {
            return false;
        }

        return in_array($message->type, self::MEDIA_TYPES, true)
            || ($message->type === 'SYSTEM' && in_array($message->metadata['event_kind'] ?? null, self::MEDIA_TYPES, true));
    }

    public function __construct(private readonly ContactIdentityResolver $contacts) {}

    /** @return array{message_id: int, conversation_id: int, conversation_public_id: string, sequence: int, replayed: bool} */
    public function accept(InboundMessage $message): array
    {
        $existing = $this->existing($message);
        if ($existing !== null) {
            return $existing + ['replayed' => true];
        }

        // Idempotent and self-transactional: resolved before the main transaction.
        $contact = $this->contacts->resolve(
            $message->tenantId,
            ['display_name' => $message->senderDisplayName, 'phone_e164' => $message->senderPhoneE164],
            ['channel_type' => $message->identityChannelType, 'provider_user_id' => $message->senderProviderId, 'display_name' => $message->senderDisplayName],
            $message->occurredAt,
        );
        $identityId = (int) DB::table('contact_identities')
            ->where('tenant_id', $message->tenantId)
            ->where('channel_type', $message->identityChannelType)
            ->where('provider_scope_id', '')
            ->where('provider_user_id', trim($message->senderProviderId))
            ->value('id');

        // G2: the assistant answers text turns of conversations under bot control (checked again in the job).
        // Read before storing so the message's transaction knows whether a person must be told (EVP-126).
        // A failed read must not 500 (a retry would replay and skip the rest): fail closed, i.e. assistant off.
        // EVP-242: the mode of this message's channel (Instagram can be on while the web chat is off), read once.
        $ai = rescue(function () use ($message): bool {
            $channel = self::channelTypeOf($message->tenantId, $message->channelAccountId);

            return $channel !== null && self::aiEnabled($message->tenantId, $channel);
        }, false, false);

        try {
            $result = DB::transaction(fn (): array => $this->persist($message, $contact['id'], $identityId ?: null, $ai), 3);
        } catch (UniqueConstraintViolationException) {
            // A concurrent delivery of the same provider message won the unique key.
            return ($this->existing($message) ?? throw new \RuntimeException('Inbound message dedupe failed.')) + ['replayed' => true];
        }

        if ($ai && $result['bot_handles'] && $message->type === 'TEXT' && self::hasText($message->text)) {
        if ($ai && in_array($message->type, self::TEXT_TURN_TYPES, true) && self::hasText($message->text)) {
            // EVP-115: delayed so a burst ("hola" / "quería saber" / "precio") gets one turn: earlier turns see the
            // newer text and skip as superseded; the last one answers all of them.
            RunAgentJob::dispatch($message->tenantId, $result['conversation_id'], $result['sequence'])
                ->delay(max(0, (int) config('agent.burst_window_seconds')));
        } elseif ($ai && $this->isFileWithoutText($message)) {
            // EVP-250: fixed notice without invoking the LLM; a failure after storing must not 500 the webhook.
            rescue(fn () => $this->unsupportedMediaNotice($message->tenantId, $result['conversation_id'], (string) $result['message_id']));
        } elseif (! $ai) {
            // Assistant switched off (rollback) while this conversation was under bot control: nobody would
            // answer it and it would not show under "Esperan asesor". Hand it to a human. The message is already
            // stored: a failure here must not turn into a 500 (a retry would replay and skip this), the sweep recovers it.
            rescue(fn () => self::handOffOrphanedBotConversation($message->tenantId, $result['conversation_id']));
        }

        // EVP-L02: outside business hours, a visitor waiting for a person gets one fixed notice per episode. Like
        // the handoff above, a failure must not 500 after the message is stored.
        if ($result['waiting_episode']) {
            rescue(fn () => $this->awayNotice($message->tenantId, $result['conversation_id'], (string) $result['message_id']));
        }
        unset($result['waiting_episode'], $result['bot_handles']);

        return $result;
    }

    /** @return array{message_id: int, conversation_id: int, conversation_public_id: string, sequence: int, replayed: bool, waiting_episode: bool, bot_handles: bool} */
    private function persist(InboundMessage $message, int $contactId, ?int $identityId, bool $ai): array
    {
        $now = CarbonImmutable::now('UTC');
        $conversation = $this->lockOrCreateConversation($message, $contactId, $now, $ai);
        $sequence = (int) $conversation->next_sequence;

        $messageId = (int) DB::table('messages')->insertGetId([
            'tenant_id' => $message->tenantId,
            'conversation_id' => $conversation->id,
            'channel_account_id' => $message->channelAccountId,
            'sequence' => $sequence,
            'contact_identity_id' => $identityId,
            'provider_message_id' => $message->providerMessageId,
            'direction' => 'INBOUND',
            'sender_type' => 'CONTACT',
            'message_type' => $message->type,
            'text_body' => $message->text,
            'media_json' => $message->media === null ? null : json_encode($message->media, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'metadata_json' => $message->metadata === [] ? null : json_encode($message->metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'delivery_status' => 'RECEIVED',
            'occurred_at' => $message->occurredAt->utc()->format('Y-m-d H:i:s.v'),
            // Receipt time in UTC, independent of the DB session time zone: ChannelPolicy caps occurred_at with it.
            'created_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.v'),
        ]);

        $reopen = $conversation->control_state === 'CLOSED';
        app(ConversationControl::class)->reopenFromInbound($conversation, $sequence);
        $state = $reopen ? 'WAITING_HUMAN' : $conversation->control_state;
        $botHandles = in_array($state, ConversationControl::BOT_STATES, true);
        DB::table('conversations')->where('tenant_id', $message->tenantId)->where('id', $conversation->id)->update([
            'next_sequence' => $sequence + 1,
            'unread_count' => $botHandles ? 0 : DB::raw('unread_count + 1'),
            'first_inbound_at' => $conversation->first_inbound_at ?? $now->format('Y-m-d H:i:s.v'),
            'last_inbound_at' => $now->format('Y-m-d H:i:s.v'),
            'last_activity_at' => $now->format('Y-m-d H:i:s.v'),
            'control_state' => $state,
            'state_version' => DB::raw('state_version + 1'),
            'status' => 'OPEN',
            'closed_at' => null,
        ]);

        // EVP-120: inbound messages do not spam notifications during active chats; notifications fire on concrete
        // handoffs (ConversationControl::requestHuman), when a closed chat reopens, or (EVP-126) with the assistant off,
        // on the first unanswered message of an episode, which no handoff will ever announce. The conversation row lock
        // serializes concurrent messages of the thread, so only the first one sees unread_count = 0; provider
        // redeliveries never get here (dedupe by provider message id). sendFor notifies after commit.
        $waitingEpisode = $state === 'WAITING_HUMAN' && ($reopen || (int) $conversation->unread_count === 0);
        $alert = fn () => ConversationNeedsAttention::sendFor((object) [
            'tenant_id' => $message->tenantId, 'public_id' => $conversation->public_id,
            'controlled_by_user_id' => $reopen ? null : $conversation->controlled_by_user_id, 'assigned_user_id' => $conversation->assigned_user_id,
            'reason' => $reopen ? 'REOPENED: El cliente volvió a escribir en una conversación cerrada.' : 'NEW_CONVERSATION: Mensaje nuevo sin respuesta con el asistente apagado.',
        ]);
        if ($reopen || ($waitingEpisode && ! $ai && $message->identityChannelType !== 'WEB_CHAT')) {
            $alert();
        } elseif ($waitingEpisode && ! $ai) {
            // Anonymous web sessions are cheap to open: cap these alerts per tenant (counted after commit, so a
            // retried transaction does not spend twice). Past the cap the chat still shows under "Esperan asesor".
            DB::afterCommit(fn () => RateLimiter::attempt('new-conv-alert:'.$message->tenantId, max(0, (int) config('conversations.web_new_conversation_alerts_per_10_minutes')), $alert, 600));
        }

        DB::table('domain_outbox')->insert([
            'tenant_id' => $message->tenantId,
            'aggregate_type' => 'CONVERSATION',
            'aggregate_id' => $conversation->id,
            'event_type' => 'MESSAGE_INBOUND_RECEIVED',
            'idempotency_key' => 'message-inbound:'.$messageId,
            'payload_json' => json_encode([
                'schema_version' => 1,
                'conversation_id' => (int) $conversation->id,
                'message_id' => $messageId,
                'sequence' => $sequence,
                'channel_account_id' => $message->channelAccountId,
            ], JSON_THROW_ON_ERROR),
            'status' => 'PENDING',
            'available_at' => $now->format('Y-m-d H:i:s.v'),
        ]);

        return [
            'message_id' => $messageId,
            'conversation_id' => (int) $conversation->id,
            'conversation_public_id' => (string) $conversation->public_id,
            'sequence' => $sequence,
            'replayed' => false,
            // EVP-L02: first unanswered message of an episode waiting for a person (an away notice may follow).
            'waiting_episode' => $waitingEpisode,
            'bot_handles' => $botHandles,
        ];
    }

    private function lockOrCreateConversation(InboundMessage $message, int $contactId, CarbonImmutable $now, bool $ai): object
    {
        $find = fn (bool $lock) => DB::table('conversations')
            ->where('tenant_id', $message->tenantId)
            ->where('channel_account_id', $message->channelAccountId)
            ->where('provider_thread_id', $message->threadId)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first();

        // Plain read first (no gap locks). Existing conversation: lock its row by primary key.
        $existing = $find(false);
        if ($existing !== null) {
            return DB::table('conversations')->where('tenant_id', $message->tenantId)->where('id', $existing->id)->lockForUpdate()->first();
        }

        // New conversation: serialize creators on the channel row, then use a locking (current) read.
        DB::table('channel_accounts')->where('tenant_id', $message->tenantId)->where('id', $message->channelAccountId)->lockForUpdate()->first();
        $conversation = $find(true);
        if ($conversation !== null) {
            return $conversation;
        }

        // $ai is the single read accept() made for this message: a second read here could disagree (switch flipped
        // in between) and create a WAITING_HUMAN conversation that neither the alert nor the coordinator announces.
        DB::table('conversations')->insert([
            'tenant_id' => $message->tenantId,
            'public_id' => (string) Str::uuid(),
            'contact_id' => $contactId,
            'channel_account_id' => $message->channelAccountId,
            'provider_thread_id' => $message->threadId,
            'status' => 'OPEN',
            'bot_mode' => $ai ? 'BOT_FIRST' : 'HUMAN_FIRST',
            // With the assistant off for this tenant's channel nobody would answer an AI_ACTIVE conversation.
            'control_state' => $ai ? 'AI_ACTIVE' : 'WAITING_HUMAN',
            'last_activity_at' => $now->format('Y-m-d H:i:s.v'),
        ]);

        return $find(true) ?? throw new \RuntimeException('Conversation could not be created.');
    }

    private function awayNotice(int $tenantId, int $conversationId, string $key): void
    {
        $hours = app(BusinessHours::class);
        if ($hours->isOpen($tenantId)) {
            return;
        }
        $jobId = app(ConversationControl::class)->queueAwayNotice($tenantId, $conversationId, $hours->awayMessage($tenantId), $key);
        if ($jobId !== null) {
            DispatchOutboundJob::dispatch($tenantId, $jobId);
        }
    }

    private function unsupportedMediaNotice(int $tenantId, int $conversationId, string $key): void
    {
        $jobId = app(ConversationControl::class)->queueBotNotice($tenantId, $conversationId, self::UNSUPPORTED_MEDIA_NOTICE, $key);
        if ($jobId !== null) {
            DispatchOutboundJob::dispatch($tenantId, $jobId);
        }
    }

    /** Assistant off: moves a conversation still under bot control to WAITING_HUMAN (epoch-fenced, tenant-scoped). */
    public static function handOffOrphanedBotConversation(int $tenantId, int $conversationId): bool
    {
        $conversation = DB::table('conversations')->where('tenant_id', $tenantId)->where('id', $conversationId)->first(['control_state', 'control_epoch']);
        if ($conversation === null || ! in_array($conversation->control_state, ConversationControl::BOT_STATES, true)) {
            return false;
        }
        try {
            app(ConversationControl::class)->requestHuman($tenantId, $conversationId, (int) $conversation->control_epoch, 'AI_DISABLED: asistente apagado');

            return true;
        } catch (ConversationConflict) {
            return false; // control moved meanwhile
        }
    }

    /**
     * EVP-142: when a message really happened. Meta can deliver webhooks out of order, so `sequence` (receipt order)
     * is not the conversation's order. Inbound uses the channel's timestamp capped at our receipt (a future-dated
     * one can't jump ahead, as in ChannelPolicy); our own messages use theirs. `sequence` stays the polling cursor.
     */
    public static function chronologicalAt(object $message): CarbonImmutable
    {
        $at = CarbonImmutable::parse($message->occurred_at, 'UTC');

        return $message->direction === 'INBOUND' && $message->created_at !== null
            ? $at->min(CarbonImmutable::parse($message->created_at, 'UTC')) : $at;
    }

    /**
     * The assistant answers this tenant's conversations of a channel type (channel_accounts.channel_type) only when
     * the platform allows it (env, global kill switch) AND the tenant's admin switched it on for that channel (EVP-L01,
     * off by default; EVP-242 per channel). Read from the database on every call so a switch takes effect without a
     * redeploy. Fail-safe: in production a synchronous queue would run the model call inside the visitor's (or Meta's
     * webhook) request and lose delayed retries, so the assistant stays off. The channel is required: an unknown or
     * empty one reads as off.
     */
    public static function aiEnabled(int $tenantId, string $channelType): bool
    {
        return self::aiAvailable() && self::tenantSwitches($tenantId, $channelType)[0];
    }

    /** Platform-level gate for the assistant, before any tenant switch. */
    public static function aiAvailable(): bool
    {
        return (bool) config('conversations.ai_enabled', false)
            && ! (app()->isProduction() && config('queue.connections.'.config('queue.default').'.driver') === 'sync');
    }

    /** Copilot drafts for this tenant: platform switch, a configured provider and the tenant's own switch. */
    public static function copilotEnabled(int $tenantId, string $channelType): bool
    {
        return self::copilotAvailable() && self::tenantSwitches($tenantId, $channelType)[1];
    }

    public static function copilotAvailable(): bool
    {
        return (bool) config('conversations.copilot_enabled') && config('agent.llm_provider') !== 'disabled';
    }

    /** The channel type of one of this tenant's channel accounts (null if it is not the tenant's). */
    public static function channelTypeOf(int $tenantId, int $channelAccountId): ?string
    {
        $type = DB::table('channel_accounts')->where('tenant_id', $tenantId)->where('id', $channelAccountId)->value('channel_type');

        return $type === null ? null : (string) $type;
    }

    /**
     * Tenant switches live in tenants.settings_json.conversations (ADR 0005 exception until tenant_config_versions
     * exists, like usage.monthly_cap_micros). `ai_enabled` / `copilot_enabled` are the tenant default; EVP-242:
     * `channel_modes` {"INSTAGRAM_DM": "AUTONOMOUS", ...} overrides it for one of AI_CHANNELS. A tenant that never
     * set a channel keeps the default in those channels (no change on deploy). Missing, malformed or non-true = off:
     * a channel mode present but not one of MODE_SWITCHES, or a channel_modes that is not an object, is DISABLED.
     *
     * @return array<string, array{0: bool, 1: bool}> [assistant, copilot] per AI_CHANNELS entry, '*' = tenant default
     */
    public static function channelSwitches(mixed $conversations): array
    {
        $c = is_array($conversations) ? $conversations : [];
        $switches = ['*' => [($c['ai_enabled'] ?? false) === true, ($c['copilot_enabled'] ?? false) === true]];
        $own = $c['channel_modes'] ?? [];
        foreach (self::AI_CHANNELS as $channel) {
            $mode = is_array($own) ? ($own[$channel] ?? null) : 'MALFORMED';
            $switches[$channel] = $mode === null ? $switches['*'] : (self::MODE_SWITCHES[is_string($mode) ? $mode : ''] ?? self::MODE_SWITCHES['DISABLED']);
        }

        return $switches;
    }

    /** @param array{0: bool, 1: bool} $switch */
    public static function modeOf(array $switch): string
    {
        return $switch[0] ? 'AUTONOMOUS' : ($switch[1] ? 'COPILOT' : 'DISABLED');
    }

    /** @return array{0: bool, 1: bool} one read of the tenant's settings: [assistant, copilot]; other channel types are off */
    private static function tenantSwitches(int $tenantId, string $channelType): array
    {
        if (! in_array($channelType, self::AI_CHANNELS, true)) {
            return self::MODE_SWITCHES['DISABLED'];
        }
        $settings = json_decode((string) DB::table('tenants')->where('id', $tenantId)->value('settings_json'), true);

        return self::channelSwitches(is_array($settings) ? ($settings['conversations'] ?? null) : null)[$channelType];
    }

    /** @return array{message_id: int, conversation_id: int, conversation_public_id: string, sequence: int}|null */
    private function existing(InboundMessage $message): ?array
    {
        if ($message->providerMessageId === null) {
            return null;
        }

        $row = DB::table('messages as m')
            ->join('conversations as c', fn ($j) => $j->on('c.id', '=', 'm.conversation_id')->on('c.tenant_id', '=', 'm.tenant_id'))
            ->where('m.tenant_id', $message->tenantId)
            ->where('m.channel_account_id', $message->channelAccountId)
            ->where('m.provider_message_id', $message->providerMessageId)
            ->first(['m.id', 'm.conversation_id', 'm.sequence', 'c.public_id']);

        return $row === null ? null : [
            'message_id' => (int) $row->id,
            'conversation_id' => (int) $row->conversation_id,
            'conversation_public_id' => (string) $row->public_id,
            'sequence' => (int) $row->sequence,
        ];
    }
}
