<?php

namespace Tests\Feature\Conversations;

use App\Domain\AgentRuntime\Jobs\RunAgentJob;
use App\Domain\Conversations\Contracts\ChannelTransport;
use App\Domain\Conversations\Data\SendResult;
use App\Domain\Conversations\Services\ConversationControl;
use App\Domain\Conversations\Services\OutboundDispatcher;
use App\Domain\Conversations\Support\DroppedMetaEvents;
use App\Domain\Conversations\Transports\TransportRegistry;
use App\Domain\Identity\Enums\RoleCode;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** EVP-252: Meta (Instagram/Messenger) is_echo from an external advisor moves the conversation to manual mode. */
final class MetaEchoManualModeTest extends TestCase
{
    use ConversationTestSupport, DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'conversations.web_rate_limit_per_minute' => 10_000,
            'conversations.ai_enabled' => true,
            'services.meta.app_secret' => self::APP_SECRET,
            'services.meta.app_id' => 'everprop-meta-app',
            'services.meta.instagram_app_id' => 'everprop-ig-app',
            'services.meta.instagram_app_secret' => 'ig-secret',
            'services.meta.send_enabled' => false,
            'services.meta.send_fake' => false,
        ]);
        Queue::fake([RunAgentJob::class]);
        Cache::forget('meta-webhook-dropped:INCOMPLETE_EVENT:'.intdiv(time(), 3600));
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function socialChannels(): array
    {
        return [
            'instagram' => ['instagram', 'INSTAGRAM_DM', 'ig:'],
            'messenger' => ['page', 'FACEBOOK_MESSENGER', 'fb:'],
        ];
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
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function inboundEvent(string $senderId, string $accountId, string $mid, string $text, array $extra = []): array
    {
        return [
            'sender' => ['id' => $senderId],
            'recipient' => ['id' => $accountId],
            'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => $mid, 'text' => $text] + $extra,
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function echoEvent(string $accountId, string $recipientId, string $mid, ?string $text, array $extra = []): array
    {
        $message = array_filter([
            'mid' => $mid,
            'text' => $text,
            'is_echo' => true,
        ], fn (mixed $v): bool => $v !== null) + $extra;

        return [
            'sender' => ['id' => $accountId],
            'recipient' => ['id' => $recipientId],
            'timestamp' => now()->getTimestampMs(),
            'message' => $message,
        ];
    }

    #[DataProvider('socialChannels')]
    public function test_external_echo_on_ai_active_conversation_moves_to_human_active_and_fences_bot(
        string $object,
        string $channelType,
        string $prefix,
    ): void {
        ['tenant' => $tenant, 'integration' => $integration] = $this->tenantWithIntegration();
        $tenant->update(['settings_json' => ['conversations' => ['ai_enabled' => true]]]);
        $accountId = 'ACC-'.$object.'-1';
        $visitorId = 'VISITOR-'.$object.'-1';
        $channelId = $this->socialChannel($tenant->id, $integration, $channelType, $accountId);

        // 1. Customer starts conversation -> AI_ACTIVE (epoch 1)
        $this->postWebhook($this->socialPayload($object, $accountId, [
            $this->inboundEvent($visitorId, $accountId, 'mid.in.1', 'Hola, quiero info'),
        ]))->assertOk();

        $conversation = DB::table('conversations')
            ->where('tenant_id', $tenant->id)
            ->where('channel_account_id', $channelId)
            ->where('provider_thread_id', $prefix.$visitorId)
            ->first();
        $this->assertNotNull($conversation);
        $this->assertSame('AI_ACTIVE', $conversation->control_state);
        $this->assertSame(1, (int) $conversation->control_epoch);

        // Queue a pending bot reply and open an active chatbot session.
        $control = app(ConversationControl::class);
        $botDraft = $control->proposeBotReply($tenant->id, (int) $conversation->id, 1, 'Borrador IA', 'bot-echo-1');
        $agentId = (int) DB::table('chatbot_agents')->insertGetId([
            'tenant_id' => $tenant->id,
            'public_id' => (string) Str::uuid(),
            'name' => 'Agente '.$object,
            'mode' => 'AI',
            'status' => 'ACTIVE',
        ]);
        $sessionId = (int) DB::table('chatbot_sessions')->insertGetId([
            'tenant_id' => $tenant->id,
            'chatbot_agent_id' => $agentId,
            'conversation_id' => $conversation->id,
            'status' => 'ACTIVE',
            'started_at' => now(),
            'last_activity_at' => now(),
        ]);

        // 2. External advisor replies directly from Meta app / Business Suite (no EverProp app_id).
        $this->postWebhook($this->socialPayload($object, $accountId, [
            $this->echoEvent($accountId, $visitorId, 'mid.echo.ext.1', 'Hola! Te atiendo directo por acá'),
        ]))->assertOk();

        $this->assertDatabaseHas('messages', [
            'tenant_id' => $tenant->id,
            'conversation_id' => $conversation->id,
            'channel_account_id' => $channelId,
            'provider_message_id' => 'mid.echo.ext.1',
            'direction' => 'OUTBOUND',
            'sender_type' => 'USER',
            'message_type' => 'TEXT',
            'text_body' => 'Hola! Te atiendo directo por acá',
            'delivery_status' => 'SENT',
        ]);
        $this->assertDatabaseHas('conversations', [
            'id' => $conversation->id,
            'control_state' => 'HUMAN_ACTIVE',
            'control_epoch' => 2,
            'bot_mode' => 'HUMAN_ONLY',
            'controlled_by_user_id' => null,
            'status' => 'OPEN',
            'closed_at' => null,
        ]);
        $this->assertDatabaseHas('outbound_jobs', [
            'id' => $botDraft['job_id'],
            'status' => 'CANCELLED',
            'last_error_code' => 'STALE_CONTROL',
        ]);
        $this->assertDatabaseHas('messages', [
            'id' => $botDraft['message_id'],
            'delivery_status' => 'CANCELLED',
        ]);
        $session = DB::table('chatbot_sessions')->where('id', $sessionId)->first(['status', 'ended_at']);
        $this->assertSame('HANDED_OFF', $session->status);
        $this->assertNotNull($session->ended_at);

        $outbox = DB::table('domain_outbox')
            ->where('tenant_id', $tenant->id)
            ->where('aggregate_id', $conversation->id)
            ->where('event_type', 'CONVERSATION_TAKEN_OVER')
            ->first();
        $this->assertNotNull($outbox);
        $payload = json_decode((string) $outbox->payload_json, true);
        $this->assertSame(2, $payload['epoch']);
        $this->assertNull($payload['user_id']);
        $this->assertSame('meta_echo', $payload['source']);
        $this->assertSame('HUMAN_ACTIVE', $payload['state']);

        // Admin inbox renders the external outbound USER message cleanly even though controlled_by_user_id is null.
        $manager = $this->user($tenant, RoleCode::SALES_MANAGER);
        $this->actingAs($manager)->withHeaders($this->tenantHeaders($tenant))
            ->getJson("/api/v1/admin/conversations/{$conversation->public_id}/messages")
            ->assertOk()
            ->assertJsonPath('conversation.state', 'HUMAN_ACTIVE')
            ->assertJsonFragment([
                'direction' => 'OUTBOUND',
                'sender' => 'USER',
                'text' => 'Hola! Te atiendo directo por acá',
                'status' => 'SENT',
            ]);

        // 3. Subsequent customer message must NOT trigger RunAgentJob and increments unread_count.
        Queue::fake([RunAgentJob::class]);
        $this->postWebhook($this->socialPayload($object, $accountId, [
            $this->inboundEvent($visitorId, $accountId, 'mid.in.2', 'Gracias, ¿cuál es el horario?'),
        ]))->assertOk();

        Queue::assertNotPushed(RunAgentJob::class);
        $this->assertDatabaseHas('conversations', [
            'id' => $conversation->id,
            'control_state' => 'HUMAN_ACTIVE',
            'unread_count' => 1,
        ]);
    }

    #[DataProvider('socialChannels')]
    public function test_external_echo_on_brand_new_thread_creates_human_active_conversation(
        string $object,
        string $channelType,
        string $prefix,
    ): void {
        ['tenant' => $tenant, 'integration' => $integration] = $this->tenantWithIntegration();
        $tenant->update(['settings_json' => ['conversations' => ['ai_enabled' => true]]]);
        $accountId = 'ACC-NEW-'.$object;
        $visitorId = 'VISITOR-NEW-'.$object;
        $channelId = $this->socialChannel($tenant->id, $integration, $channelType, $accountId);

        $this->postWebhook($this->socialPayload($object, $accountId, [
            $this->echoEvent($accountId, $visitorId, 'mid.echo.new.1', 'Mensaje saliente inicial'),
        ]))->assertOk();

        $conversation = DB::table('conversations')
            ->where('tenant_id', $tenant->id)
            ->where('channel_account_id', $channelId)
            ->where('provider_thread_id', $prefix.$visitorId)
            ->first();
        $this->assertNotNull($conversation);
        $this->assertSame('HUMAN_ACTIVE', $conversation->control_state);
        $this->assertSame('HUMAN_ONLY', $conversation->bot_mode);
        $this->assertSame(2, (int) $conversation->next_sequence);
        $this->assertDatabaseHas('messages', [
            'tenant_id' => $tenant->id,
            'conversation_id' => $conversation->id,
            'sequence' => 1,
            'direction' => 'OUTBOUND',
            'sender_type' => 'USER',
            'provider_message_id' => 'mid.echo.new.1',
            'text_body' => 'Mensaje saliente inicial',
        ]);
        Queue::assertNothingPushed();
    }

    public function test_own_app_echo_and_existing_provider_message_id_echo_are_ignored(): void
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->tenantWithIntegration();
        $tenant->update(['settings_json' => ['conversations' => ['ai_enabled' => true]]]);
        $channelId = $this->socialChannel($tenant->id, $integration, 'INSTAGRAM_DM', 'IG-OWN');

        $this->postWebhook($this->socialPayload('instagram', 'IG-OWN', [
            $this->inboundEvent('IGSID-1', 'IG-OWN', 'mid.in.own', 'Hola'),
        ]))->assertOk();

        $conversation = DB::table('conversations')->where('tenant_id', $tenant->id)->first();
        $this->assertNotNull($conversation);

        // Simulate EverProp's own outbound message already saved with provider_message_id = 'mid.everprop.sent'.
        $control = app(ConversationControl::class);
        $draft = $control->proposeBotReply($tenant->id, (int) $conversation->id, 1, 'Respuesta bot', 'bot-own-1');
        $fake = new class implements ChannelTransport
        {
            public function send(array $channel, string $recipientProviderId, string $text, string $dispatchNonce, ?array $media = null, ?array $template = null): SendResult
            {
                return SendResult::accepted('mid.everprop.sent');
            }
        };
        app(TransportRegistry::class)->use('INSTAGRAM_DM', $fake);
        $this->assertSame('SENT', app(OutboundDispatcher::class)->dispatch($tenant->id, $draft['job_id']));

        // 1) Echo matching services.meta.app_id -> ignored.
        // 2) Echo WITHOUT app_id, but matching existing provider_message_id -> ignored idempotently.
        $this->postWebhook($this->socialPayload('instagram', 'IG-OWN', [
            $this->echoEvent('IG-OWN', 'IGSID-1', 'mid.echo.own.app', 'Eco con app_id propio', ['app_id' => 'everprop-meta-app']),
            $this->echoEvent('IG-OWN', 'IGSID-1', 'mid.everprop.sent', 'Respuesta bot'),
        ]))->assertOk();

        $this->assertDatabaseHas('conversations', [
            'id' => $conversation->id,
            'control_state' => 'AI_ACTIVE',
            'control_epoch' => 1,
            'bot_mode' => 'BOT_FIRST',
        ]);
        $this->assertSame(2, DB::table('messages')->where('tenant_id', $tenant->id)->where('channel_account_id', $channelId)->count());
        $this->assertDatabaseMissing('domain_outbox', ['aggregate_id' => $conversation->id, 'event_type' => 'CONVERSATION_TAKEN_OVER']);
    }

    public function test_duplicate_external_echo_is_idempotent_and_incomplete_echo_is_dropped(): void
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->tenantWithIntegration();
        $tenant->update(['settings_json' => ['conversations' => ['ai_enabled' => true]]]);
        $this->socialChannel($tenant->id, $integration, 'FACEBOOK_MESSENGER', 'FB-IDEM');

        $this->postWebhook($this->socialPayload('page', 'FB-IDEM', [
            $this->inboundEvent('PSID-1', 'FB-IDEM', 'mid.fb.in.1', 'Hola'),
        ]))->assertOk();

        $echoPayload = $this->socialPayload('page', 'FB-IDEM', [
            $this->echoEvent('FB-IDEM', 'PSID-1', 'mid.fb.echo.dup', 'Te respondo por Messenger'),
        ]);
        $this->postWebhook($echoPayload)->assertOk();
        $this->postWebhook($echoPayload)->assertOk();

        // Also send a second webhook with a DIFFERENT receipt digest but the SAME mid to verify processor-level dedupe.
        $echoPayloadDifferentTs = $this->socialPayload('page', 'FB-IDEM', [
            ['sender' => ['id' => 'FB-IDEM'], 'recipient' => ['id' => 'PSID-1'], 'timestamp' => now()->addSecond()->getTimestampMs(),
                'message' => ['mid' => 'mid.fb.echo.dup', 'text' => 'Te respondo por Messenger', 'is_echo' => true]],
        ]);
        $this->postWebhook($echoPayloadDifferentTs)->assertOk();

        $conversation = DB::table('conversations')->where('tenant_id', $tenant->id)->first();
        $this->assertSame(1, DB::table('messages')->where('tenant_id', $tenant->id)->where('provider_message_id', 'mid.fb.echo.dup')->count());
        $this->assertSame(2, (int) $conversation->control_epoch);
        $this->assertSame(1, DB::table('domain_outbox')->where('aggregate_id', $conversation->id)->where('event_type', 'CONVERSATION_TAKEN_OVER')->count());

        // Incomplete echo (recipient === accountId or missing mid) is counted as INCOMPLETE_EVENT and skipped.
        $this->postWebhook($this->socialPayload('page', 'FB-IDEM', [
            $this->echoEvent('FB-IDEM', 'FB-IDEM', 'mid.bad.recipient', 'Bad'),
            $this->echoEvent('FB-IDEM', 'PSID-1', '', 'Missing mid'),
        ]))->assertOk();
        $this->assertSame(2, DroppedMetaEvents::counts()['INCOMPLETE_EVENT']['this_hour']);
    }

    public function test_manager_and_assigned_advisor_can_resume_ai_after_external_echo(): void
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->tenantWithIntegration();
        $tenant->update(['settings_json' => ['conversations' => ['ai_enabled' => true]]]);
        $this->socialChannel($tenant->id, $integration, 'INSTAGRAM_DM', 'IG-RESUME');
        $manager = $this->user($tenant, RoleCode::SALES_MANAGER);
        $advisor = $this->user($tenant, RoleCode::SALES_ADVISOR);

        $this->postWebhook($this->socialPayload('instagram', 'IG-RESUME', [
            $this->inboundEvent('IGSID-R', 'IG-RESUME', 'mid.r.1', 'Hola'),
        ]))->assertOk();
        $this->postWebhook($this->socialPayload('instagram', 'IG-RESUME', [
            $this->echoEvent('IG-RESUME', 'IGSID-R', 'mid.r.echo', 'Respondido desde IG'),
        ]))->assertOk();

        $conversation = DB::table('conversations')->where('tenant_id', $tenant->id)->first();
        $this->assertSame('HUMAN_ACTIVE', $conversation->control_state);
        $this->assertNull($conversation->controlled_by_user_id);

        // Manager explicitly reactivates AI when controlled_by_user_id is null.
        $this->actingAs($manager)->withHeaders($this->tenantHeaders($tenant))
            ->postJson("/api/v1/admin/conversations/{$conversation->public_id}/resume", ['reason' => 'Vuelve al bot'])
            ->assertOk()
            ->assertJsonPath('data.state', 'AI_ACTIVE')
            ->assertJsonPath('data.epoch', 3);

        $this->assertDatabaseHas('conversations', [
            'id' => $conversation->id,
            'control_state' => 'AI_ACTIVE',
            'bot_mode' => 'BOT_FIRST',
            'control_epoch' => 3,
        ]);

        // Subsequent customer message dispatches RunAgentJob again.
        Queue::fake([RunAgentJob::class]);
        $this->postWebhook($this->socialPayload('instagram', 'IG-RESUME', [
            $this->inboundEvent('IGSID-R', 'IG-RESUME', 'mid.r.2', '¿Siguen ahí?'),
        ]))->assertOk();
        Queue::assertPushed(RunAgentJob::class, 1);

        // Second external echo while assigned to an advisor: assigned advisor can also resume (and takeover) cleanly.
        DB::table('conversations')->where('id', $conversation->id)->update(['assigned_user_id' => $advisor->id]);
        $this->postWebhook($this->socialPayload('instagram', 'IG-RESUME', [
            $this->echoEvent('IG-RESUME', 'IGSID-R', 'mid.r.echo.2', 'Otra respuesta externa'),
        ]))->assertOk();

        $this->actingAs($advisor)->withHeaders($this->tenantHeaders($tenant))
            ->postJson("/api/v1/admin/conversations/{$conversation->public_id}/resume", ['reason' => 'Asesor reanuda IA'])
            ->assertOk()
            ->assertJsonPath('data.state', 'AI_ACTIVE');

        // And takeover works when controlled_by_user_id is null on HUMAN_ACTIVE.
        $this->postWebhook($this->socialPayload('instagram', 'IG-RESUME', [
            $this->echoEvent('IG-RESUME', 'IGSID-R', 'mid.r.echo.3', 'Tercera respuesta externa'),
        ]))->assertOk();
        $this->actingAs($advisor)->withHeaders($this->tenantHeaders($tenant))
            ->postJson("/api/v1/admin/conversations/{$conversation->public_id}/takeover")
            ->assertOk()
            ->assertJsonPath('data.confirmed', true);
    }

    public function test_external_echo_never_touches_another_tenants_conversation_and_reopens_closed_thread(): void
    {
        ['tenant' => $a, 'integration' => $ia] = $this->tenantWithIntegration();
        ['tenant' => $b, 'integration' => $ib] = $this->tenantWithIntegration();
        $a->update(['settings_json' => ['conversations' => ['ai_enabled' => true]]]);
        $b->update(['settings_json' => ['conversations' => ['ai_enabled' => true]]]);

        $this->socialChannel($a->id, $ia, 'INSTAGRAM_DM', 'IG-TENANT-A');
        $channelB = $this->socialChannel($b->id, $ib, 'INSTAGRAM_DM', 'IG-TENANT-B');

        // Both tenants talk to the same visitor ID.
        $this->postWebhook($this->socialPayload('instagram', 'IG-TENANT-A', [
            $this->inboundEvent('SHARED-VISITOR', 'IG-TENANT-A', 'mid.a.1', 'Hola A'),
        ]))->assertOk();
        $this->postWebhook($this->socialPayload('instagram', 'IG-TENANT-B', [
            $this->inboundEvent('SHARED-VISITOR', 'IG-TENANT-B', 'mid.b.1', 'Hola B'),
        ]))->assertOk();

        $convA = DB::table('conversations')->where('tenant_id', $a->id)->first();
        $convB = DB::table('conversations')->where('tenant_id', $b->id)->first();
        $adminA = $this->user($a, RoleCode::TENANT_ADMIN);

        // Close Tenant A's conversation first to verify external echo reopens it cleanly.
        $this->actingAs($adminA)->withHeaders($this->tenantHeaders($a))
            ->postJson("/api/v1/admin/conversations/{$convA->public_id}/close")
            ->assertOk();
        $this->assertDatabaseHas('conversations', ['id' => $convA->id, 'control_state' => 'CLOSED', 'status' => 'RESOLVED']);

        // External echo on Tenant A with same recipient and same mid as a future/other message never touches Tenant B.
        $this->postWebhook($this->socialPayload('instagram', 'IG-TENANT-A', [
            $this->echoEvent('IG-TENANT-A', 'SHARED-VISITOR', 'mid.shared.echo', null, [
                'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://private.invalid/img.jpg']]],
            ]),
        ]))->assertOk();

        $this->assertDatabaseHas('conversations', [
            'id' => $convA->id,
            'control_state' => 'HUMAN_ACTIVE',
            'status' => 'OPEN',
            'closed_at' => null,
            'bot_mode' => 'HUMAN_ONLY',
        ]);
        $this->assertDatabaseHas('messages', [
            'tenant_id' => $a->id,
            'conversation_id' => $convA->id,
            'provider_message_id' => 'mid.shared.echo',
            'message_type' => 'SYSTEM',
            'direction' => 'OUTBOUND',
            'sender_type' => 'USER',
        ]);

        // Tenant B remains untouched in AI_ACTIVE at epoch 1 with only its original message.
        $this->assertDatabaseHas('conversations', [
            'id' => $convB->id,
            'channel_account_id' => $channelB,
            'control_state' => 'AI_ACTIVE',
            'control_epoch' => 1,
            'bot_mode' => 'BOT_FIRST',
        ]);
        $this->assertSame(1, DB::table('messages')->where('tenant_id', $b->id)->count());

        // Tenant B can receive the exact same provider_message_id on its own account without collision, and
        // Tenant B users get 404 when targeting Tenant A's external-manual conversation.
        $this->postWebhook($this->socialPayload('instagram', 'IG-TENANT-B', [
            $this->echoEvent('IG-TENANT-B', 'SHARED-VISITOR', 'mid.shared.echo', 'Eco propio de B'),
        ]))->assertOk();
        $this->assertDatabaseHas('conversations', ['id' => $convB->id, 'control_state' => 'HUMAN_ACTIVE', 'bot_mode' => 'HUMAN_ONLY']);

        $adminB = $this->user($b, RoleCode::TENANT_ADMIN);
        $this->actingAs($adminB)->withHeaders($this->tenantHeaders($b))
            ->getJson("/api/v1/admin/conversations/{$convA->public_id}/messages")->assertNotFound();
        $this->actingAs($adminB)->withHeaders($this->tenantHeaders($b))
            ->postJson("/api/v1/admin/conversations/{$convA->public_id}/resume", ['reason' => 'Cross'])
            ->assertNotFound();
        $this->actingAs($adminB)->withHeaders($this->tenantHeaders($b))
            ->postJson("/api/v1/admin/conversations/{$convA->public_id}/takeover")
            ->assertNotFound();
        $this->actingAs($adminB)->withHeaders($this->tenantHeaders($b))
            ->postJson("/api/v1/admin/conversations/{$convA->public_id}/close")
            ->assertNotFound();
    }

    public function test_role_and_assignment_boundaries_and_inflight_echo_settle_safety(): void
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->tenantWithIntegration();
        $tenant->update(['settings_json' => ['conversations' => ['ai_enabled' => true]]]);
        $channelId = $this->socialChannel($tenant->id, $integration, 'INSTAGRAM_DM', 'IG-RBAC');
        $assigned = $this->user($tenant, RoleCode::SALES_ADVISOR);
        $unassigned = $this->user($tenant, RoleCode::SALES_ADVISOR);
        $readOnly = $this->user($tenant, RoleCode::READ_ONLY);
        $rotator = $this->user($tenant, RoleCode::ROTATOR);

        $this->postWebhook($this->socialPayload('instagram', 'IG-RBAC', [
            $this->inboundEvent('IGSID-RBAC', 'IG-RBAC', 'mid.rbac.1', 'Hola'),
        ]))->assertOk();
        $this->postWebhook($this->socialPayload('instagram', 'IG-RBAC', [
            $this->echoEvent('IG-RBAC', 'IGSID-RBAC', 'mid.rbac.echo', 'Manual reply'),
        ]))->assertOk();

        $conv = DB::table('conversations')->where('tenant_id', $tenant->id)->first();
        DB::table('conversations')->where('id', $conv->id)->update(['assigned_user_id' => $assigned->id]);

        // Unassigned advisor gets 404; READ_ONLY and ROTATOR get 403; assigned advisor gets 409 on reply before takeover.
        $this->actingAs($unassigned)->withHeaders($this->tenantHeaders($tenant))
            ->getJson("/api/v1/admin/conversations/{$conv->public_id}/messages")->assertNotFound();
        $this->actingAs($unassigned)->withHeaders($this->tenantHeaders($tenant))
            ->postJson("/api/v1/admin/conversations/{$conv->public_id}/resume", ['reason' => 'No'])
            ->assertNotFound();
        $this->actingAs($readOnly)->withHeaders($this->tenantHeaders($tenant))
            ->postJson("/api/v1/admin/conversations/{$conv->public_id}/resume", ['reason' => 'No'])
            ->assertForbidden();
        $this->actingAs($rotator)->withHeaders($this->tenantHeaders($tenant))
            ->getJson("/api/v1/admin/conversations/{$conv->public_id}/messages")->assertForbidden();
        $this->actingAs($assigned)->withHeaders($this->tenantHeaders($tenant))
            ->postJson("/api/v1/admin/conversations/{$conv->public_id}/messages", ['idempotency_key' => (string) Str::uuid(), 'text' => 'Hola'])
            ->assertStatus(409);

        // Concurrent echo without app_id while an outbound send is PROCESSING: settle() deduplicates without crashing.
        $control = app(ConversationControl::class);
        $control->takeover($tenant->id, $conv->id, $assigned);
        $queued = $control->humanReply($tenant->id, $conv->id, $assigned, 'Saliendo', 'key-inflight-1');
        $nonce = (string) Str::uuid();
        DB::table('outbound_jobs')->where('id', $queued['job_id'])->update(['status' => 'PROCESSING', 'dispatch_nonce' => $nonce]);

        $this->postWebhook($this->socialPayload('instagram', 'IG-RBAC', [
            $this->echoEvent('IG-RBAC', 'IGSID-RBAC', 'mid.inflight.race', 'Saliendo'),
        ]))->assertOk();

        $dispatcher = app(OutboundDispatcher::class);
        $settle = new \ReflectionMethod($dispatcher, 'settle');
        $settle->setAccessible(true);
        $settle->invoke($dispatcher, $tenant->id, [
            'job_id' => $queued['job_id'],
            'nonce' => $nonce,
            'conversation_id' => $conv->id,
            'message_id' => $queued['message_id'],
            'channel' => ['id' => $channelId, 'integration_id' => $integration],
            'attempt' => 1,
            'control_epoch' => null,
        ], 'SENT', 'mid.inflight.race', null);

        $this->assertDatabaseHas('outbound_jobs', ['id' => $queued['job_id'], 'status' => 'SENT', 'provider_message_id' => 'mid.inflight.race']);
        $this->assertDatabaseHas('messages', ['id' => $queued['message_id'], 'delivery_status' => 'SENT', 'provider_message_id' => 'mid.inflight.race']);
        $this->assertSame(1, DB::table('messages')->where('tenant_id', $tenant->id)->where('provider_message_id', 'mid.inflight.race')->count());
    }
}
