<?php

namespace App\Domain\Conversations\Services;

use App\Domain\Conversations\Data\InboundMessage;
use App\Domain\Conversations\Jobs\FetchMetaContactProfile;
use App\Domain\Conversations\Support\DroppedMetaEvents;
use App\Domain\CRM\Services\ContactIdentityResolver;
use App\Domain\Integrations\Services\IntegrationTokens;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Applies one signed WhatsApp webhook change. Runs in the worker from a durable receipt (Plan W6):
 * every step is idempotent (inbound dedupe by provider message id, monotonic statuses), so a retry
 * of the same change never duplicates anything.
 */
final class MetaWebhookProcessor
{
    private const STATUS_RANK = ['QUEUED' => 1, 'UNKNOWN' => 1, 'SENT' => 2, 'DELIVERED' => 3, 'READ' => 4];

    /** Meta events that mean our access to the WABA is gone (account_update, Tech Provider W6). */
    private const ACCESS_LOST = ['ACCOUNT_DELETED', 'ACCOUNT_OFFBOARDED', 'PARTNER_REMOVED', 'PARTNER_APP_UNINSTALLED'];

    public function __construct(
        private readonly InboundMessageService $inbound,
        private readonly IntegrationTokens $tokens,
        private readonly ContactIdentityResolver $contacts,
        private readonly ConversationControl $control,
    ) {}

    /**
     * entry.id is the WABA. Access-loss events revoke every connection to that WABA (any tenant that
     * holds it; normally one) and alert its admins. ACCOUNT_RECONNECTED never revives anything: a new
     * Embedded Signup with a new token is required. Other events are informational and ignored.
     *
     * @param  array<string, mixed>  $value
     */
    public function accountUpdate(string $wabaId, array $value): void
    {
        $event = is_string($value['event'] ?? null) ? $value['event'] : '';
        $partnerApp = $value['waba_info']['partner_app_id'] ?? null;
        $otherPartner = is_scalar($partnerApp) && (string) $partnerApp !== '' && (string) $partnerApp !== (string) config('services.meta.app_id');
        if (! in_array($event, self::ACCESS_LOST, true) || ($event === 'PARTNER_APP_UNINSTALLED' && $otherPartner)) {
            Log::info('whatsapp.webhook.account_update_ignored', ['event' => mb_substr($event, 0, 64)]);

            return;
        }
        $integrations = DB::table('integration_connections')->where('provider', 'META')->where('settings_json->waba_id', $wabaId)->get(['id', 'tenant_id']);
        foreach ($integrations as $integration) {
            $this->tokens->revoke((int) $integration->tenant_id, (int) $integration->id, null, 'META_'.$event);
        }
    }

    /**
     * Channel for a phone_number_id (unique platform-wide, 2026-09-29.002), or null.
     *
     * @return object{id: int|string, tenant_id: int|string, integration_id: int|string, status: string, metadata_json: string|null, provider: string, integration_status: string}|null
     */
    public function channelFor(string $phoneNumberId): ?object
    {
        return $phoneNumberId === '' ? null : DB::table('channel_accounts as ca')
            ->join('integration_connections as ic', fn ($j) => $j->on('ic.id', '=', 'ca.integration_id')->on('ic.tenant_id', '=', 'ca.tenant_id'))
            ->where('ca.whatsapp_phone_number_id', $phoneNumberId)
            ->first(['ca.id', 'ca.tenant_id', 'ca.integration_id', 'ca.status', 'ca.metadata_json', 'ic.provider', 'ic.status as integration_status']);
    }

    /**
     * Channel for a Messenger Page ID or Instagram professional account ID, or null when unmapped or ambiguous.
     *
     * @return object{id: int|string, tenant_id: int|string, integration_id: int|string, status: string, provider: string, integration_status: string}|null
     */
    public function socialChannelFor(string $channelType, string $accountId, bool $instagramLogin = false): ?object
    {
        if ($accountId === '' || ! in_array($channelType, ['INSTAGRAM_DM', 'FACEBOOK_MESSENGER'], true)) {
            return null;
        }
        // ponytail: unicidad por consulta; columna generada + índice único (como whatsapp_phone_number_id) si un Page llega a conectarse a dos tenants.
        $rows = DB::table('channel_accounts as ca')
            ->join('integration_connections as ic', fn ($j) => $j->on('ic.id', '=', 'ca.integration_id')->on('ic.tenant_id', '=', 'ca.tenant_id'))
            ->where('ca.channel_type', $channelType)
            ->where('ca.provider_account_id', $accountId)
            ->where('ca.status', 'ACTIVE')
            ->where('ic.provider', 'META')
            ->where('ic.status', 'ACTIVE')
            ->limit(2)
            ->get(['ca.id', 'ca.tenant_id', 'ca.integration_id', 'ca.status', 'ic.provider', 'ic.status as integration_status', 'ic.settings_json']);

        if ($rows->count() !== 1) {
            return null;
        }
        $channel = $rows->first();
        $settings = json_decode((string) $channel->settings_json, true) ?: [];

        return ($settings['instagram_login'] ?? false) === $instagramLogin ? $channel : null;
    }

    /** @param list<array<string, mixed>> $messaging */
    public function social(string $object, string $accountId, array $messaging, int $tenantId, int $integrationId, bool $instagramLogin = false): bool
    {
        $channelType = $object === 'instagram' ? 'INSTAGRAM_DM' : ($object === 'page' ? 'FACEBOOK_MESSENGER' : '');
        $channel = $this->socialChannelFor($channelType, $accountId, $instagramLogin);
        if ($channel === null || (int) $channel->tenant_id !== $tenantId || (int) $channel->integration_id !== $integrationId) {
            Log::warning('meta.webhook.unmapped_social_account', ['channel_type' => $channelType, 'mapped' => $channel !== null]);

            return false;
        }

        $identityType = $object === 'instagram' ? 'INSTAGRAM' : 'FACEBOOK';
        $prefix = $object === 'instagram' ? 'ig:' : 'fb:';

        foreach ($this->arrays($messaging) as $event) {
            $msg = is_array($event['message'] ?? null) ? $event['message'] : null;
            if ($msg === null) {
                if (is_array($event['postback'] ?? null)) {
                    $this->handleSocialPostback($object, $channelType, $accountId, $identityType, $prefix, $channel, $event, $event['postback']);
                }

                continue;
            }
            if (($msg['is_echo'] ?? false) === true) {
                $this->handleSocialEcho($object, $channelType, $accountId, $identityType, $prefix, $channel, $event, $msg, $instagramLogin);

                continue;
            }
            $senderId = $this->validSocialSender($event, $channelType, $accountId);
            if ($senderId === null) {
                continue;
            }
            $mid = is_scalar($msg['mid'] ?? null) ? trim((string) $msg['mid']) : '';
            if ($mid === '') {
                DroppedMetaEvents::record('INCOMPLETE_EVENT', $channelType, $accountId);

                continue;
            }
            $isQuickReply = is_array($msg['quick_reply'] ?? null);
            $rawText = is_string($msg['text'] ?? null) ? $msg['text'] : null;
            $text = $rawText !== null && (! $isQuickReply || trim($rawText) !== '')
                ? mb_substr($rawText, 0, 4096)
                : null;
            $replyToMid = is_scalar($msg['reply_to']['mid'] ?? null) ? trim((string) $msg['reply_to']['mid']) : null;

            $this->acceptSocialInbound(
                object: $object,
                channel: $channel,
                identityType: $identityType,
                senderId: $senderId,
                threadId: $prefix.$senderId,
                providerMessageId: mb_substr($mid, 0, 191),
                type: $text !== null ? 'TEXT' : 'SYSTEM',
                text: $text,
                occurredAt: $this->socialTimestamp($event['timestamp'] ?? null),
                eventKind: $text !== null ? ($isQuickReply ? 'INTERACTIVE' : null) : $this->socialEventKind($msg),
                replyToMid: $replyToMid !== null && $replyToMid !== '' ? mb_substr($replyToMid, 0, 191) : null,
            );
        }

        return true;
    }

    /**
     * Validates an inbound social sender ID. Self-messages ($senderId === $accountId) are ignored silently;
     * missing or malformed sender IDs are recorded as INCOMPLETE_EVENT.
     *
     * @param  array<string, mixed>  $event
     */
    private function validSocialSender(array $event, string $channelType, string $accountId): ?string
    {
        $senderId = is_scalar($event['sender']['id'] ?? null) ? trim((string) $event['sender']['id']) : '';
        if ($senderId === $accountId) {
            return null;
        }
        if ($senderId === '' || preg_match('/\A[0-9A-Za-z_.-]{1,128}\z/', $senderId) !== 1) {
            DroppedMetaEvents::record('INCOMPLETE_EVENT', $channelType, $accountId);

            return null;
        }

        return $senderId;
    }

    /**
     * Handles a Meta Messenger/Instagram postback (ice breakers, "Empezar" / Get Started button, persistent menu).
     * Accepts only `postback.title` as visitor text and discards `postback.payload` completely.
     *
     * @param  array<string, mixed>  $event
     * @param  array<string, mixed>  $postback
     */
    private function handleSocialPostback(
        string $object,
        string $channelType,
        string $accountId,
        string $identityType,
        string $prefix,
        object $channel,
        array $event,
        array $postback,
    ): void {
        $senderId = $this->validSocialSender($event, $channelType, $accountId);
        if ($senderId === null) {
            return;
        }

        $title = is_string($postback['title'] ?? null) ? trim($postback['title']) : '';
        if ($title === '') {
            DroppedMetaEvents::record('INCOMPLETE_EVENT', $channelType, $accountId);

            return;
        }
        $title = mb_substr($title, 0, 512);

        $mid = is_scalar($postback['mid'] ?? null) ? trim((string) $postback['mid']) : '';
        $providerMessageId = $mid !== ''
            ? mb_substr($mid, 0, 191)
            : 'pb:'.hash('sha256', $channel->tenant_id.'|'.$channel->id.'|'.$channelType.'|'.$accountId.'|'.$senderId.'|'.(is_scalar($event['timestamp'] ?? null) ? (string) $event['timestamp'] : '').'|'.$title.'|'.(is_scalar($postback['payload'] ?? null) ? (string) $postback['payload'] : ''));

        $replyToMid = is_scalar($postback['reply_to']['mid'] ?? null)
            ? trim((string) $postback['reply_to']['mid'])
            : (is_scalar($event['reply_to']['mid'] ?? null) ? trim((string) $event['reply_to']['mid']) : null);

        $this->acceptSocialInbound(
            object: $object,
            channel: $channel,
            identityType: $identityType,
            senderId: $senderId,
            threadId: $prefix.$senderId,
            providerMessageId: $providerMessageId,
            type: 'TEXT',
            text: $title,
            occurredAt: $this->socialTimestamp($event['timestamp'] ?? null),
            eventKind: 'INTERACTIVE',
            replyToMid: $replyToMid !== null && $replyToMid !== '' ? mb_substr($replyToMid, 0, 191) : null,
        );
    }

    private function acceptSocialInbound(
        string $object,
        object $channel,
        string $identityType,
        string $senderId,
        string $threadId,
        string $providerMessageId,
        string $type,
        ?string $text,
        CarbonImmutable $occurredAt,
        ?string $eventKind,
        ?string $replyToMid,
    ): void {
        $result = $this->inbound->accept(new InboundMessage(
            tenantId: (int) $channel->tenant_id,
            channelAccountId: (int) $channel->id,
            identityChannelType: $identityType,
            senderProviderId: $senderId,
            threadId: $threadId,
            providerMessageId: $providerMessageId,
            type: $type,
            text: $text,
            media: null,
            occurredAt: $occurredAt,
            senderDisplayName: null,
            senderPhoneE164: null,
            metadata: array_filter([
                'native_object' => $object,
                'event_kind' => $eventKind,
                'reply_to_mid' => $replyToMid,
            ]),
        ));
        // EVP-359: the person wrote to the channel, so Meta lets us read their profile name. The message is stored:
        // a failure here only leaves the contact without a name, never fails or replays the receipt.
        if (! $result['replayed']) {
            rescue(fn () => FetchMetaContactProfile::dispatchIfNeeded((int) $channel->tenant_id, (int) $channel->id, $identityType, $senderId));
        }
    }

    /**
     * Handles a Meta Messenger/Instagram echo (`is_echo: true`): ignores echoes of EverProp's own sends
     * (matching app_id or already recorded provider_message_id), and records external advisor replies from
     * Business Suite / Meta apps while shifting the conversation to manual mode.
     *
     * @param  array<string, mixed>  $event
     * @param  array<string, mixed>  $msg
     */
    private function handleSocialEcho(
        string $object,
        string $channelType,
        string $accountId,
        string $identityType,
        string $prefix,
        object $channel,
        array $event,
        array $msg,
        bool $instagramLogin,
    ): void {
        $mid = is_scalar($msg['mid'] ?? null) ? trim((string) $msg['mid']) : '';
        $senderId = is_scalar($event['sender']['id'] ?? null) ? trim((string) $event['sender']['id']) : '';
        $recipientId = is_scalar($event['recipient']['id'] ?? null) ? trim((string) $event['recipient']['id']) : '';
        if ($mid === '' || $senderId !== $accountId || $recipientId === '' || $recipientId === $accountId || preg_match('/\A[0-9A-Za-z_.-]{1,128}\z/', $recipientId) !== 1) {
            DroppedMetaEvents::record('INCOMPLETE_EVENT', $channelType, $accountId);

            return;
        }

        $appId = is_scalar($msg['app_id'] ?? null) ? trim((string) $msg['app_id']) : '';
        $ourAppId = trim((string) config('services.meta.app_id', ''));
        $igAppId = $instagramLogin ? trim((string) config('services.meta.instagram_app_id', '')) : '';
        if ($appId !== '' && (($ourAppId !== '' && $appId === $ourAppId) || ($igAppId !== '' && $appId === $igAppId))) {
            return;
        }

        $tenantId = (int) $channel->tenant_id;
        $channelAccountId = (int) $channel->id;
        $providerMessageId = mb_substr($mid, 0, 191);
        if (DB::table('messages')
            ->where('tenant_id', $tenantId)
            ->where('channel_account_id', $channelAccountId)
            ->where('provider_message_id', $providerMessageId)
            ->exists()) {
            return;
        }

        $text = is_string($msg['text'] ?? null) ? mb_substr($msg['text'], 0, 4096) : null;
        $type = $text !== null ? 'TEXT' : 'SYSTEM';
        $eventKind = $text === null ? $this->socialEventKind($msg) : null;
        $occurredAt = $this->socialTimestamp($event['timestamp'] ?? null);

        $contact = $this->contacts->resolve(
            $tenantId,
            ['display_name' => null, 'phone_e164' => null],
            ['channel_type' => $identityType, 'provider_user_id' => $recipientId, 'display_name' => null],
            $occurredAt,
        );

        $metadata = array_filter([
            'source' => 'meta_echo',
            'native_object' => $object,
            'event_kind' => $eventKind,
        ], fn (mixed $v): bool => $v !== null);

        $this->control->recordExternalHumanReply(
            tenantId: $tenantId,
            channelAccountId: $channelAccountId,
            contactId: $contact['id'],
            threadId: $prefix.$recipientId,
            providerMessageId: $providerMessageId,
            messageType: $type,
            text: $text,
            metadata: $metadata,
            occurredAt: $occurredAt,
        );
    }

    private function socialTimestamp(mixed $ts): CarbonImmutable
    {
        return is_numeric($ts)
            ? CarbonImmutable::createFromTimestampUTC((int) ((int) $ts > 9_999_999_999 ? intdiv((int) $ts, 1000) : (int) $ts))
            : CarbonImmutable::now('UTC');
    }

    /** @param array<string, mixed> $value */
    public function messages(array $value, ?string $wabaId, int $tenantId, int $integrationId): bool
    {
        $phoneNumberId = is_scalar($value['metadata']['phone_number_id'] ?? null) ? (string) $value['metadata']['phone_number_id'] : '';
        $channel = $this->channelFor($phoneNumberId);

        // The tenant comes only from this verified mapping; anything else fails closed.
        $expectedWaba = $channel === null ? null : (json_decode((string) $channel->metadata_json, true)['waba_id'] ?? null);
        if ($channel === null || (int) $channel->tenant_id !== $tenantId || (int) $channel->integration_id !== $integrationId
            || $channel->status !== 'ACTIVE' || $channel->provider !== 'META' || $channel->integration_status !== 'ACTIVE'
            || ($expectedWaba !== null && $expectedWaba !== $wabaId)) {
            Log::warning('whatsapp.webhook.unmapped_phone_number', ['mapped' => $channel !== null]);

            return false;
        }
        $names = collect($this->arrays($value['contacts'] ?? null))
            ->filter(fn ($c) => is_scalar($c['wa_id'] ?? null))
            ->mapWithKeys(fn ($c) => [(string) $c['wa_id'] => is_string($c['profile']['name'] ?? null) ? $c['profile']['name'] : null]);

        foreach ($this->arrays($value['messages'] ?? null) as $message) {
            $from = is_scalar($message['from'] ?? null) ? (string) $message['from'] : '';
            $id = is_scalar($message['id'] ?? null) ? (string) $message['id'] : '';
            if ($from === '' || $id === '' || preg_match('/\A[0-9]{6,20}\z/', $from) !== 1) {
                DroppedMetaEvents::record('INCOMPLETE_EVENT', 'WHATSAPP', $phoneNumberId);

                continue;
            }
            $type = is_string($message['type'] ?? null) ? $message['type'] : 'unknown';
            $body = $message['text']['body'] ?? null;
            $this->inbound->accept(new InboundMessage(
                tenantId: (int) $channel->tenant_id,
                channelAccountId: (int) $channel->id,
                identityChannelType: 'WHATSAPP',
                senderProviderId: $from,
                threadId: 'wa:'.$from,
                providerMessageId: mb_substr($id, 0, 191),
                type: $this->messageType($type),
                text: $type === 'text' && is_string($body) ? mb_substr($body, 0, 4096)
                    : (in_array($type, ['image', 'document'], true) && is_string($message[$type]['caption'] ?? null) ? mb_substr($message[$type]['caption'], 0, 4096) : null),
                media: in_array($type, ['image', 'document'], true) && is_scalar($message[$type]['id'] ?? null) ? array_filter([
                    'kind' => $type === 'image' ? 'IMAGE' : 'DOCUMENT', 'provider_media_id' => mb_substr((string) $message[$type]['id'], 0, 64),
                    'mime' => is_string($message[$type]['mime_type'] ?? null) ? mb_substr($message[$type]['mime_type'], 0, 100) : null,
                    'name' => is_string($message[$type]['filename'] ?? null) ? mb_substr($message[$type]['filename'], 0, 120) : null,
                ]) : null,
                occurredAt: $this->timestamp($message['timestamp'] ?? null),
                senderDisplayName: is_string($names[$from] ?? null) ? mb_substr($names[$from], 0, 200) : null,
                senderPhoneE164: '+'.$from,
                // Minimized: only the campaign identifiers needed for attribution.
                metadata: array_filter([
                    'native_type' => $type,
                    'event_kind' => $this->whatsAppEventKind($message, $type),
                    'context_id' => is_scalar($message['context']['id'] ?? null) ? (string) $message['context']['id'] : null,
                    'referral' => is_array($message['referral'] ?? null) ? array_filter(array_intersect_key($message['referral'], array_flip(['source_type', 'source_id', 'ctwa_clid'])), 'is_scalar') ?: null : null,
                ]),
            ));
        }

        foreach ($this->arrays($value['statuses'] ?? null) as $status) {
            $this->applyStatus((int) $channel->tenant_id, (int) $channel->id, $status);
        }

        return true;
    }

    /** Safe presentation categories only; never retain attachment payloads or contact details. */
    /** @param array<string, mixed> $message */
    private function socialEventKind(array $message): string
    {
        if (($message['is_unsupported'] ?? false) === true) {
            return 'UNSUPPORTED';
        }
        $attachments = $this->arrays($message['attachments'] ?? null);
        if (count($attachments) === 1) {
            return match ($attachments[0]['type'] ?? null) {
                'image' => 'IMAGE', 'video' => 'VIDEO', 'audio' => 'AUDIO', 'file' => 'DOCUMENT',
                default => 'ATTACHMENT',
            };
        }

        if ($attachments !== []) {
            return 'ATTACHMENT';
        }

        return is_array($message['quick_reply'] ?? null) ? 'INTERACTIVE' : 'UNKNOWN';
    }

    /** @param array<string, mixed> $message */
    private function whatsAppEventKind(array $message, string $type): ?string
    {
        if ($type === 'text') {
            return null;
        }
        if ($type === 'contacts') {
            return $this->arrays($message['contacts'] ?? null) !== [] ? 'CONTACT' : 'UNKNOWN';
        }
        if (in_array($type, ['interactive', 'button'], true)) {
            return is_array($message[$type] ?? null) ? 'INTERACTIVE' : 'UNKNOWN';
        }

        return in_array($type, ['image', 'document', 'video', 'audio', 'location', 'sticker', 'reaction'], true)
            && is_array($message[$type] ?? null) ? $this->messageType($type) : 'UNKNOWN';
    }

    /** Never expose raw provider metadata in inbox DTOs. */
    public static function presentEventKind(mixed $kind): ?string
    {
        return is_string($kind) && in_array($kind, [
            'CONTACT', 'INTERACTIVE', 'IMAGE', 'DOCUMENT', 'VIDEO', 'AUDIO', 'LOCATION',
            'STICKER', 'REACTION', 'UNSUPPORTED', 'ATTACHMENT', 'UNKNOWN',
        ], true) ? $kind : null;
    }

    /** @param array<string, mixed> $status */
    private function applyStatus(int $tenantId, int $channelId, array $status): void
    {
        $new = is_string($status['status'] ?? null) ? strtoupper($status['status']) : '';
        $providerId = is_scalar($status['id'] ?? null) ? (string) $status['id'] : '';
        if ($providerId === '' || ! in_array($new, ['SENT', 'DELIVERED', 'READ', 'FAILED'], true)) {
            return;
        }

        DB::transaction(function () use ($tenantId, $channelId, $providerId, $new, $status): void {
            $message = DB::table('messages')->where('tenant_id', $tenantId)->where('channel_account_id', $channelId)
                ->where('provider_message_id', $providerId)->where('direction', 'OUTBOUND')->lockForUpdate()->first(['id', 'delivery_status']);
            if ($message === null) {
                return;
            }
            $current = (string) $message->delivery_status;
            // Out-of-order callbacks never move a message backwards (READ never returns to SENT).
            $advance = $new === 'FAILED'
                ? in_array($current, ['QUEUED', 'SENT', 'UNKNOWN'], true)
                : self::STATUS_RANK[$new] > (self::STATUS_RANK[$current] ?? 99);
            if (! $advance) {
                return;
            }
            $at = $this->timestamp($status['timestamp'] ?? null)->format('Y-m-d H:i:s.v');
            DB::table('messages')->where('tenant_id', $tenantId)->where('id', $message->id)->update(array_filter([
                'delivery_status' => $new,
                'sent_at' => $new === 'SENT' ? $at : null,
                'delivered_at' => $new === 'DELIVERED' ? $at : null,
                'read_at' => $new === 'READ' ? $at : null,
                'failed_at' => $new === 'FAILED' ? $at : null,
                'provider_error_code' => $new === 'FAILED' ? mb_substr(is_scalar($status['errors'][0]['code'] ?? null) ? (string) $status['errors'][0]['code'] : 'FAILED', 0, 80) : null,
            ], fn ($v) => $v !== null));
        });
    }

    /** @return list<array<string, mixed>> */
    public function arrays(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    private function messageType(string $native): string
    {
        return match ($native) {
            'text' => 'TEXT', 'image' => 'IMAGE', 'video' => 'VIDEO', 'audio' => 'AUDIO', 'document' => 'DOCUMENT',
            'location' => 'LOCATION', 'contacts' => 'CONTACT', 'sticker' => 'STICKER', 'reaction' => 'REACTION',
            'interactive', 'button' => 'INTERACTIVE', default => 'SYSTEM',
        };
    }

    private function timestamp(mixed $value): CarbonImmutable
    {
        return is_numeric($value) ? CarbonImmutable::createFromTimestampUTC((int) $value) : CarbonImmutable::now('UTC');
    }
}
