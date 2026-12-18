<?php

namespace Tests\Feature\Conversations;

use App\Domain\AgentRuntime\Jobs\RunAgentJob;
use App\Domain\Conversations\Exceptions\ConversationConflict;
use App\Domain\Conversations\Jobs\DispatchOutboundJob;
use App\Domain\Conversations\Services\ConversationControl;
use App\Domain\Conversations\Services\InboundMessageService;
use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** EVP-250: fixed automatic notice for inbound media without text when the assistant is autonomous. */
final class UnsupportedMediaNoticeTest extends TestCase
{
    use ConversationTestSupport;

    /** @var list<int> */
    private array $tenants = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'conversations.web_rate_limit_per_minute' => 10_000,
            'conversations.ai_enabled' => true,
            'conversations.copilot_enabled' => true,
            'agent.llm_provider' => 'anthropic',
            'services.meta.app_secret' => self::APP_SECRET,
            'services.meta.webhook_verify_token' => 'verify-me',
            'services.meta.send_enabled' => false,
            'services.meta.send_fake' => false,
        ]);
        Queue::fake([RunAgentJob::class, DispatchOutboundJob::class]);
    }

    protected function tearDown(): void
    {
        $this->deleteSyntheticTenants($this->tenants);
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $conversationsSettings
     * @return array{tenant: Tenant, integration: int}
     */
    private function provisionTenant(array $conversationsSettings = ['ai_enabled' => true]): array
    {
        $provisioned = $this->tenantWithIntegration('META');
        $provisioned['tenant']->update(['settings_json' => ['conversations' => $conversationsSettings]]);
        $this->tenants[] = (int) $provisioned['tenant']->id;

        return $provisioned;
    }

    private function socialChannel(int $tenantId, int $integrationId, string $channelType, string $accountId): int
    {
        return (int) DB::table('channel_accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'integration_id' => $integrationId,
            'public_id' => (string) Str::uuid(),
            'channel_type' => $channelType,
            'provider_account_id' => $accountId,
            'display_name' => $channelType.' '.$accountId,
            'status' => 'ACTIVE',
        ]);
    }

    /** @param list<array<string, mixed>> $messaging */
    private function socialPayload(string $object, string $accountId, array $messaging): string
    {
        return json_encode([
            'object' => $object,
            'entry' => [[
                'id' => $accountId,
                'time' => now()->getTimestampMs(),
                'messaging' => $messaging,
            ]],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>
     */
    private function socialEvent(string $senderId, string $accountId, string $mid, array $message): array
    {
        return [
            'sender' => ['id' => $senderId],
            'recipient' => ['id' => $accountId],
            'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => $mid] + $message,
        ];
    }

    public function test_instagram_audio_without_text_sends_fixed_notice_without_running_agent(): void
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->provisionTenant();
        $accountId = 'IG-MEDIA-'.$tenant->id;
        $this->socialChannel($tenant->id, $integration, 'INSTAGRAM_DM', $accountId);

        $this->postWebhook($this->socialPayload('instagram', $accountId, [
            $this->socialEvent('IGSID-1', $accountId, 'mid.ig.audio.1', [
                'attachments' => [['type' => 'audio', 'payload' => ['url' => 'https://media.example.invalid/audio.mp4']]],
            ]),
        ]))->assertOk();

        Queue::assertNotPushed(RunAgentJob::class);
        Queue::assertPushed(DispatchOutboundJob::class, 1);

        $inbound = DB::table('messages')->where('tenant_id', $tenant->id)->where('direction', 'INBOUND')->sole();
        $outbound = DB::table('messages')->where('tenant_id', $tenant->id)->where('direction', 'OUTBOUND')->sole();
        $job = DB::table('outbound_jobs')->where('tenant_id', $tenant->id)->sole();
        $payload = json_decode((string) $job->payload_json, true);

        $this->assertSame('BOT', $outbound->sender_type);
        $this->assertSame('TEXT', $outbound->message_type);
        $this->assertSame(InboundMessageService::UNSUPPORTED_MEDIA_NOTICE, $outbound->text_body);
        $this->assertSame('QUEUED', $outbound->delivery_status);
        $this->assertSame('media-notice:'.$inbound->id, $job->idempotency_key);
        $this->assertSame(1, (int) $job->control_epoch);
        $this->assertArrayNotHasKey('handoff_notice', $payload);
    }

    public function test_messenger_image_without_text_sends_fixed_notice_without_running_agent(): void
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->provisionTenant();
        $accountId = 'FB-MEDIA-'.$tenant->id;
        $this->socialChannel($tenant->id, $integration, 'FACEBOOK_MESSENGER', $accountId);

        $this->postWebhook($this->socialPayload('page', $accountId, [
            $this->socialEvent('PSID-1', $accountId, 'mid.fb.img.1', [
                'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://media.example.invalid/photo.jpg']]],
            ]),
        ]))->assertOk();

        Queue::assertNotPushed(RunAgentJob::class);
        Queue::assertPushed(DispatchOutboundJob::class, 1);

        $outbound = DB::table('messages')->where('tenant_id', $tenant->id)->where('direction', 'OUTBOUND')->sole();
        $this->assertSame(InboundMessageService::UNSUPPORTED_MEDIA_NOTICE, $outbound->text_body);
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    public static function whatsappMediaTypes(): array
    {
        return [
            'audio' => ['audio', ['id' => 'MEDIA-AUD-1', 'mime_type' => 'audio/ogg']],
            'image' => ['image', ['id' => 'MEDIA-IMG-1', 'mime_type' => 'image/jpeg']],
            'video' => ['video', ['id' => 'MEDIA-VID-1', 'mime_type' => 'video/mp4']],
            'document' => ['document', ['id' => 'MEDIA-DOC-1', 'mime_type' => 'application/pdf', 'filename' => 'plano.pdf']],
        ];
    }

    /** @param array<string, mixed> $mediaPayload */
    #[DataProvider('whatsappMediaTypes')]
    public function test_whatsapp_media_without_caption_sends_fixed_notice_without_running_agent(string $nativeType, array $mediaPayload): void
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->provisionTenant();
        $phoneId = 'PN-MEDIA-'.$tenant->id;
        $this->whatsappChannel($tenant->id, $integration, $phoneId);

        $this->postWebhook($this->waPayload($phoneId, [[
            'from' => '5493881111111',
            'id' => 'wamid.media.'.$nativeType,
            'timestamp' => (string) now()->timestamp,
            'type' => $nativeType,
            $nativeType => $mediaPayload,
        ]]))->assertOk();

        Queue::assertNotPushed(RunAgentJob::class);
        Queue::assertPushed(DispatchOutboundJob::class, 1);

        $outbound = DB::table('messages')->where('tenant_id', $tenant->id)->where('direction', 'OUTBOUND')->sole();
        $this->assertSame(InboundMessageService::UNSUPPORTED_MEDIA_NOTICE, $outbound->text_body);
    }

    public function test_whatsapp_image_with_caption_dispatches_agent_and_sends_no_notice(): void
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->provisionTenant();
        $phoneId = 'PN-CAP-'.$tenant->id;
        $this->whatsappChannel($tenant->id, $integration, $phoneId);

        $this->postWebhook($this->waPayload($phoneId, [[
            'from' => '5493881111111',
            'id' => 'wamid.img.caption',
            'timestamp' => (string) now()->timestamp,
            'type' => 'image',
            'image' => ['id' => 'MEDIA-CAP-1', 'mime_type' => 'image/jpeg', 'caption' => '¿Cuánto sale este lote?'],
        ]]))->assertOk();

        Queue::assertPushed(RunAgentJob::class, 1);
        Queue::assertNotPushed(DispatchOutboundJob::class);
        $this->assertSame(0, DB::table('messages')->where('tenant_id', $tenant->id)->where('direction', 'OUTBOUND')->count());
        $this->assertSame(0, DB::table('outbound_jobs')->where('tenant_id', $tenant->id)->count());
    }

    public function test_instagram_story_mention_and_unsupported_events_stay_silent(): void
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->provisionTenant();
        $accountId = 'IG-SILENT-'.$tenant->id;
        $this->socialChannel($tenant->id, $integration, 'INSTAGRAM_DM', $accountId);

        $this->postWebhook($this->socialPayload('instagram', $accountId, [
            $this->socialEvent('IGSID-SILENT', $accountId, 'mid.story.mention', [
                'attachments' => [['type' => 'story_mention', 'payload' => ['url' => 'https://media.example.invalid/story']]],
            ]),
            $this->socialEvent('IGSID-SILENT', $accountId, 'mid.unsupported', [
                'is_unsupported' => true,
            ]),
        ]))->assertOk();

        $this->assertSame(2, DB::table('messages')->where('tenant_id', $tenant->id)->where('direction', 'INBOUND')->count());
        $this->assertSame(0, DB::table('messages')->where('tenant_id', $tenant->id)->where('direction', 'OUTBOUND')->count());
        $this->assertSame(0, DB::table('outbound_jobs')->where('tenant_id', $tenant->id)->count());
        Queue::assertNotPushed(RunAgentJob::class);
        Queue::assertNotPushed(DispatchOutboundJob::class);
    }

    public function test_replaying_same_provider_message_id_sends_only_one_notice(): void
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->provisionTenant();
        $accountId = 'IG-REPLAY-'.$tenant->id;
        $this->socialChannel($tenant->id, $integration, 'INSTAGRAM_DM', $accountId);

        $raw = $this->socialPayload('instagram', $accountId, [
            $this->socialEvent('IGSID-DUP', $accountId, 'mid.ig.dup', [
                'attachments' => [['type' => 'audio', 'payload' => ['url' => 'https://media.example.invalid/audio.mp4']]],
            ]),
        ]);

        $this->postWebhook($raw)->assertOk();
        $this->postWebhook($raw)->assertOk();

        $this->assertSame(1, DB::table('messages')->where('tenant_id', $tenant->id)->where('direction', 'INBOUND')->count());
        $this->assertSame(1, DB::table('messages')->where('tenant_id', $tenant->id)->where('direction', 'OUTBOUND')->count());
        $this->assertSame(1, DB::table('outbound_jobs')->where('tenant_id', $tenant->id)->count());
        Queue::assertPushed(DispatchOutboundJob::class, 1);
    }

    public function test_no_notice_when_human_active_or_waiting_human(): void
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->provisionTenant();
        $phoneId = 'PN-HUMAN-'.$tenant->id;
        $igAccount = 'IG-WAIT-'.$tenant->id;
        $this->whatsappChannel($tenant->id, $integration, $phoneId);
        $this->socialChannel($tenant->id, $integration, 'INSTAGRAM_DM', $igAccount);
        $advisor = $this->user($tenant, RoleCode::SALES_ADVISOR);

        // HUMAN_ACTIVE on WhatsApp
        $this->postWebhook($this->waPayload($phoneId, [$this->waText('wamid.hi.1', 'Hola')]))->assertOk();
        $waConvId = (int) DB::table('conversations')->where('tenant_id', $tenant->id)->where('provider_thread_id', 'wa:5493881111111')->value('id');
        app(ConversationControl::class)->takeover($tenant->id, $waConvId, $advisor);

        $this->postWebhook($this->waPayload($phoneId, [[
            'from' => '5493881111111',
            'id' => 'wamid.aud.human',
            'timestamp' => (string) now()->timestamp,
            'type' => 'audio',
            'audio' => ['id' => 'MEDIA-H-1', 'mime_type' => 'audio/ogg'],
        ]]))->assertOk();

        // WAITING_HUMAN on Instagram
        $this->postWebhook($this->socialPayload('instagram', $igAccount, [
            $this->socialEvent('IGSID-W', $igAccount, 'mid.w.text', ['text' => 'Quiero asesor']),
        ]))->assertOk();
        $igConvId = (int) DB::table('conversations')->where('tenant_id', $tenant->id)->where('provider_thread_id', 'ig:IGSID-W')->value('id');
        app(ConversationControl::class)->requestHuman($tenant->id, $igConvId, 1, 'Pide asesor');

        $this->postWebhook($this->socialPayload('instagram', $igAccount, [
            $this->socialEvent('IGSID-W', $igAccount, 'mid.w.img', [
                'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://media.example.invalid/w.jpg']]],
            ]),
        ]))->assertOk();

        Queue::assertPushed(RunAgentJob::class, 2); // only the 2 initial text messages
        Queue::assertNotPushed(DispatchOutboundJob::class);
        $this->assertSame(0, DB::table('messages')->where('tenant_id', $tenant->id)->where('direction', 'OUTBOUND')->count());
        $this->assertSame(0, DB::table('outbound_jobs')->where('tenant_id', $tenant->id)->count());
    }

    /** @return array<string, array{0: string}> */
    public static function nonAutonomousModes(): array
    {
        return [
            'copilot' => ['COPILOT'],
            'disabled' => ['DISABLED'],
        ];
    }

    #[DataProvider('nonAutonomousModes')]
    public function test_no_notice_when_channel_mode_is_copilot_or_disabled(string $mode): void
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->provisionTenant([
            'ai_enabled' => false,
            'copilot_enabled' => $mode === 'COPILOT',
            'channel_modes' => ['WHATSAPP' => $mode, 'INSTAGRAM_DM' => $mode],
        ]);
        $phoneId = 'PN-MODE-'.$tenant->id;
        $igAccount = 'IG-MODE-'.$tenant->id;
        $this->whatsappChannel($tenant->id, $integration, $phoneId);
        $this->socialChannel($tenant->id, $integration, 'INSTAGRAM_DM', $igAccount);

        $this->postWebhook($this->waPayload($phoneId, [[
            'from' => '5493881111111',
            'id' => 'wamid.mode.aud',
            'timestamp' => (string) now()->timestamp,
            'type' => 'audio',
            'audio' => ['id' => 'MEDIA-M-1', 'mime_type' => 'audio/ogg'],
        ]]))->assertOk();

        $this->postWebhook($this->socialPayload('instagram', $igAccount, [
            $this->socialEvent('IGSID-M', $igAccount, 'mid.mode.img', [
                'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://media.example.invalid/m.jpg']]],
            ]),
        ]))->assertOk();

        Queue::assertNotPushed(RunAgentJob::class);
        Queue::assertNotPushed(DispatchOutboundJob::class);
        $this->assertSame(0, DB::table('messages')->where('tenant_id', $tenant->id)->where('direction', 'OUTBOUND')->count());
        $this->assertSame(0, DB::table('outbound_jobs')->where('tenant_id', $tenant->id)->count());
    }

    public function test_cross_tenant_isolation_media_notice_never_touches_other_tenant(): void
    {
        ['tenant' => $tenantA, 'integration' => $integrationA] = $this->provisionTenant();
        ['tenant' => $tenantB, 'integration' => $integrationB] = $this->provisionTenant();
        $phoneA = 'PN-TENANT-A-'.$tenantA->id;
        $phoneB = 'PN-TENANT-B-'.$tenantB->id;
        $this->whatsappChannel($tenantA->id, $integrationA, $phoneA);
        $this->whatsappChannel($tenantB->id, $integrationB, $phoneB);

        $this->postWebhook($this->waPayload($phoneA, [[
            'from' => '5493881111111',
            'id' => 'wamid.tenantA.aud',
            'timestamp' => (string) now()->timestamp,
            'type' => 'audio',
            'audio' => ['id' => 'MEDIA-A-1', 'mime_type' => 'audio/ogg'],
        ]]))->assertOk();

        $this->assertSame(1, DB::table('conversations')->where('tenant_id', $tenantA->id)->count());
        $this->assertSame(1, DB::table('messages')->where('tenant_id', $tenantA->id)->where('direction', 'OUTBOUND')->count());
        $this->assertSame(1, DB::table('outbound_jobs')->where('tenant_id', $tenantA->id)->count());

        $this->assertSame(0, DB::table('conversations')->where('tenant_id', $tenantB->id)->count());
        $this->assertSame(0, DB::table('messages')->where('tenant_id', $tenantB->id)->count());
        $this->assertSame(0, DB::table('outbound_jobs')->where('tenant_id', $tenantB->id)->count());
        Queue::assertPushed(DispatchOutboundJob::class, fn (DispatchOutboundJob $job): bool => $job->tenantId === (int) $tenantA->id);

        $convAId = (int) DB::table('conversations')->where('tenant_id', $tenantA->id)->value('id');
        $this->expectException(ConversationConflict::class);
        app(ConversationControl::class)->queueBotNotice((int) $tenantB->id, $convAId, InboundMessageService::UNSUPPORTED_MEDIA_NOTICE, 'cross-tenant');
    }
}
