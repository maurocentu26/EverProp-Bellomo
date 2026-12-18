<?php

namespace Tests\Feature\Conversations;

use App\Domain\AgentRuntime\Jobs\RunAgentJob;
use App\Domain\Conversations\Exceptions\DeliveryAmbiguous;
use App\Domain\Conversations\Jobs\ProcessMetaWebhookReceipt;
use App\Domain\Conversations\Services\ConversationControl;
use App\Domain\Conversations\Services\InboundMessageService;
use App\Domain\Conversations\Services\MetaWebhookProcessor;
use App\Domain\Conversations\Services\OutboundDispatcher;
use App\Domain\Conversations\Transports\MetaMessengerTransport;
use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Integrations\Services\IntegrationTokens;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MetaSocialWebhookTest extends TestCase
{
    use ConversationTestSupport, DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'conversations.web_rate_limit_per_minute' => 10_000,
            'conversations.ai_enabled' => true,
            'services.meta.app_secret' => self::APP_SECRET,
            'services.meta.webhook_verify_token' => 'verify-me',
            'services.meta.send_enabled' => false,
            'services.meta.send_fake' => false,
        ]);
        Queue::fake([RunAgentJob::class]);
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

    public function test_synthetic_nontext_shapes_keep_only_safe_categories_and_original_text(): void
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->tenantWithIntegration();
        $this->socialChannel($tenant->id, $integration, 'INSTAGRAM_DM', 'IG-EVENTS');
        $shapes = [
            ['is_unsupported' => true],
            ['attachments' => [['type' => 'image', 'payload' => ['url' => 'https://private.invalid/image']]]],
            ['attachments' => [['type' => 'future-card', 'payload' => ['phone' => '+15550000000']]]],
            [],
            ['text' => 'Original phone +15550000000', 'is_unsupported' => true],
        ];
        foreach ($shapes as $i => $shape) {
            $event = $this->socialMessage('IG-VISITOR', 'IG-EVENTS', 'mid.shape.'.$i, '');
            $event['message'] = ['mid' => 'mid.shape.'.$i] + $shape;
            $raw = $this->socialPayload('instagram', 'IG-EVENTS', [$event]);
            $this->postWebhook($raw)->assertOk();
            $this->postWebhook($raw)->assertOk();
        }
        $messages = DB::table('messages')->where('tenant_id', $tenant->id)->where('direction', 'INBOUND')->orderBy('sequence')->get();
        $this->assertCount(5, $messages);
        $outbound = DB::table('messages')->where('tenant_id', $tenant->id)->where('direction', 'OUTBOUND')->get();
        $this->assertCount(1, $outbound);
        $this->assertSame(InboundMessageService::UNSUPPORTED_MEDIA_NOTICE, $outbound[0]->text_body);
        foreach (['UNSUPPORTED', 'IMAGE', 'ATTACHMENT', 'UNKNOWN', null] as $i => $expected) {
            $metadata = json_decode($messages[$i]->metadata_json, true);
            $this->assertSame($expected, $metadata['event_kind'] ?? null);
            $this->assertSame($i === 4 ? 'Original phone +15550000000' : null, $messages[$i]->text_body);
            $this->assertArrayNotHasKey('attachments', $metadata);
            $this->assertStringNotContainsString('private.invalid', $messages[$i]->metadata_json);
            $this->assertStringNotContainsString('15550000000', $messages[$i]->metadata_json);
        }
        $this->assertNull(MetaWebhookProcessor::presentEventKind(['url' => 'private']));
        $this->assertNull(MetaWebhookProcessor::presentEventKind('future-card'));
    }

    public function test_admin_inbox_exposes_only_allowlisted_event_categories_inside_the_tenant(): void
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->tenantWithIntegration();
        $this->socialChannel($tenant->id, $integration, 'INSTAGRAM_DM', 'IG-DTO');
        $event = $this->socialMessage('IG-VISITOR', 'IG-DTO', 'mid.dto.unsupported', '');
        $event['message'] = ['mid' => 'mid.dto.unsupported', 'is_unsupported' => true];
        $this->postWebhook($this->socialPayload('instagram', 'IG-DTO', [$event]))->assertOk();
        $thread = DB::table('conversations')->where('tenant_id', $tenant->id)->first();
        $viewer = $this->user($tenant, RoleCode::TENANT_ADMIN);
        $this->actingAs($viewer)->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/v1/admin/conversations')
            ->assertOk()->assertJsonPath('data.0.id', $thread->public_id)
            ->assertJsonPath('data.0.last_message.event_kind', 'UNSUPPORTED')
            ->assertJsonPath('data.0.last_message.text', null);
        $response = $this->getJson('/api/v1/admin/conversations/'.$thread->public_id.'/messages')
            ->assertOk()->assertJsonPath('data.0.event_kind', 'UNSUPPORTED')
            ->assertJsonPath('data.0.type', 'SYSTEM')->assertJsonPath('data.0.text', null);
        $this->assertArrayNotHasKey('metadata_json', $response->json('data.0'));

        // Even older or corrupted stored metadata cannot expose an arbitrary provider value.
        DB::table('messages')->where('tenant_id', $tenant->id)->update([
            'metadata_json' => json_encode(['event_kind' => 'https://private.invalid/contact', 'phone' => '+15550000000']),
        ]);
        $this->getJson('/api/v1/admin/conversations')->assertOk()->assertJsonPath('data.0.last_message.event_kind', null);
        $response = $this->getJson('/api/v1/admin/conversations/'.$thread->public_id.'/messages')
            ->assertOk()->assertJsonPath('data.0.event_kind', null)->assertJsonPath('data.0.text', null);
        $this->assertStringNotContainsString('private.invalid', $response->getContent());
        $this->assertStringNotContainsString('15550000000', $response->getContent());

        ['tenant' => $other] = $this->tenantWithIntegration();
        $this->actingAs($this->user($other, RoleCode::TENANT_ADMIN))->withHeaders($this->tenantHeaders($other))
            ->getJson('/api/v1/admin/conversations')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/admin/conversations/'.$thread->public_id.'/messages')->assertNotFound();
    }

    /** EVP-147: post comments are recorded (durable, deduplicated, redacted later) instead of dropped, but not processed. */
    public function test_post_comments_are_recorded_as_ignored_receipts_without_creating_conversations(): void
    {
        Queue::fake([ProcessMetaWebhookReceipt::class, RunAgentJob::class]);
        ['tenant' => $tenant, 'integration' => $integration] = $this->tenantWithIntegration();
        $this->socialChannel($tenant->id, $integration, 'INSTAGRAM_DM', 'IG-COMMENTS');
        $this->socialChannel($tenant->id, $integration, 'FACEBOOK_MESSENGER', 'PAGE-COMMENTS');
        $changes = fn (string $object, string $account, array $changes) => json_encode(['object' => $object,
            'entry' => [['id' => $account, 'time' => now()->getTimestampMs(), 'changes' => $changes]]], JSON_THROW_ON_ERROR);
        $igComment = $changes('instagram', 'IG-COMMENTS', [['field' => 'comments', 'value' => [
            'id' => '17865799348089039', 'text' => '¿precio del 12A?', 'from' => ['id' => '555', 'username' => 'ana'], 'media' => ['id' => '9001']]]]);

        $this->postWebhook($igComment)->assertOk();
        $this->postWebhook($igComment)->assertOk(); // Meta redelivers: still one receipt
        $this->postWebhook($changes('page', 'PAGE-COMMENTS', [
            ['field' => 'feed', 'value' => ['item' => 'comment', 'comment_id' => '1_2', 'message' => 'Info', 'post_id' => '1']],
            ['field' => 'feed', 'value' => ['item' => 'post', 'post_id' => '1']], // a page's own post: only logged
        ]))->assertOk();
        $this->postWebhook($changes('instagram', 'IG-UNKNOWN', [['field' => 'comments', 'value' => ['id' => '1', 'text' => 'x']]]))->assertOk();

        $receipts = DB::table('webhook_receipts')->where('tenant_id', $tenant->id)->get(['provider_object', 'processing_status', 'expires_at']);
        $this->assertEqualsCanonicalizing(['instagram_comments', 'facebook_comments'], $receipts->pluck('provider_object')->all());
        $this->assertSame(['VERIFIED'], $receipts->pluck('processing_status')->unique()->values()->all());
        $this->assertNotNull($receipts->first()->expires_at);
        $this->assertSame(0, DB::table('webhook_receipts')->where('provider_object', 'instagram_comments')->where('provider_object_id', 'IG-UNKNOWN')->count());
        $this->assertSame(0, DB::table('conversations')->where('tenant_id', $tenant->id)->count());
        Queue::assertNotPushed(ProcessMetaWebhookReceipt::class);

        // The reconciler never processes them and redacts the client's text once expired.
        DB::table('webhook_receipts')->where('tenant_id', $tenant->id)->update(['expires_at' => now()->subMinute()]);
        $this->artisan('everprop:conversations:reconcile')->assertSuccessful();
        Queue::assertNotPushed(ProcessMetaWebhookReceipt::class);
        $payloads = DB::table('webhook_receipts')->where('tenant_id', $tenant->id)->pluck('raw_payload')->implode(' ');
        $this->assertStringNotContainsString('precio', $payloads);
        $this->assertSame(['VERIFIED'], DB::table('webhook_receipts')->where('tenant_id', $tenant->id)->distinct()->pluck('processing_status')->all());
    }

    /**
     * @param  list<array<string, mixed>>  $messaging
     */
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

    /** @return array<string, mixed> */
    private function socialMessage(string $senderId, string $accountId, string $mid, string $text, bool $echo = false, ?string $appId = null): array
    {
        return [
            'sender' => ['id' => $senderId],
            'recipient' => ['id' => $accountId],
            'timestamp' => now()->getTimestampMs(),
            'message' => array_filter([
                'mid' => $mid,
                'text' => $text,
                'is_echo' => $echo ?: null,
                'app_id' => $appId,
            ], fn ($v) => $v !== null),
        ];
    }

    public function test_instagram_login_has_separate_handshake_signature_and_delivery_mode(): void
    {
        config(['services.meta.instagram_app_secret' => 'instagram-secret', 'services.meta.instagram_webhook_verify_token' => 'ig-verify']);
        $this->get('/api/v1/webhooks/meta/instagram?hub_mode=subscribe&hub_verify_token=ig-verify&hub_challenge=123')->assertOk()->assertSee('123');
        $this->get('/api/v1/webhooks/meta/instagram?hub_mode=subscribe&hub_verify_token=verify-me&hub_challenge=123')->assertForbidden();
        ['tenant' => $tenant, 'integration' => $integration] = $this->tenantWithIntegration();
        DB::table('integration_connections')->where('id', $integration)->update(['settings_json' => json_encode(['instagram_login' => true])]);
        $this->socialChannel($tenant->id, $integration, 'INSTAGRAM_DM', '123456');
        $raw = $this->socialPayload('instagram', '123456', [$this->socialMessage('789', '123456', 'mid.login', 'Hola')]);
        $post = fn (string $body, string $secret) => $this->call('POST', '/api/v1/webhooks/meta/instagram', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret),
        ], $body);
        $post($raw, self::APP_SECRET)->assertUnauthorized();
        $this->postWebhook($raw)->assertOk();
        $this->assertDatabaseMissing('messages', ['provider_message_id' => 'mid.login']);
        $post($this->socialPayload('page', '123456', [$this->socialMessage('789', '123456', 'mid.page', 'Wrong object')]), 'instagram-secret')->assertOk();
        $this->assertDatabaseMissing('messages', ['provider_message_id' => 'mid.page']);
        $post($raw, 'instagram-secret')->assertOk();
        $post($raw, 'instagram-secret')->assertOk();
        $this->assertSame(1, DB::table('messages')->where('tenant_id', $tenant->id)->where('provider_message_id', 'mid.login')->count());
    }

    public function test_instagram_login_rechecks_mode_in_worker_and_rejects_ambiguous_ownership(): void
    {
        Queue::fake([ProcessMetaWebhookReceipt::class]);
        config(['services.meta.instagram_app_secret' => 'instagram-secret']);
        ['tenant' => $a, 'integration' => $ia] = $this->tenantWithIntegration();
        ['tenant' => $b, 'integration' => $ib] = $this->tenantWithIntegration();
        DB::table('integration_connections')->where('id', $ia)->update(['settings_json' => json_encode(['instagram_login' => true])]);
        $this->socialChannel($a->id, $ia, 'INSTAGRAM_DM', '123456');
        $raw = $this->socialPayload('instagram', '123456', [$this->socialMessage('789', '123456', 'mid.mode', 'Hola')]);
        $post = fn () => $this->call('POST', '/api/v1/webhooks/meta/instagram', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, 'instagram-secret'),
        ], $raw);
        config(['services.meta.instagram_app_secret' => '']);
        $post()->assertStatus(503);
        config(['services.meta.instagram_app_secret' => 'instagram-secret']);
        $post()->assertOk();
        $receipt = (int) DB::table('webhook_receipts')->where('tenant_id', $a->id)->value('id');
        DB::table('integration_connections')->where('id', $ia)->update(['settings_json' => '{}']);
        (new ProcessMetaWebhookReceipt($a->id, $receipt))->handle(app(MetaWebhookProcessor::class));
        $this->assertDatabaseHas('webhook_receipts', ['id' => $receipt, 'processing_status' => 'REJECTED', 'last_error_code' => 'CHANNEL_CHANGED']);
        DB::table('integration_connections')->where('id', $ia)->update(['settings_json' => json_encode(['instagram_login' => true])]);
        $this->socialChannel($b->id, $ib, 'INSTAGRAM_DM', '123456');
        $post()->assertOk();
        $this->assertNull(app(MetaWebhookProcessor::class)->socialChannelFor('INSTAGRAM_DM', '123456', true));
        $this->assertDatabaseMissing('messages', ['provider_message_id' => 'mid.mode']);
    }

    public function test_instagram_login_transport_uses_account_endpoint_and_encrypted_token(): void
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->tenantWithIntegration();
        DB::table('integration_connections')->where('id', $integration)->update(['settings_json' => json_encode(['instagram_login' => true])]);
        app(IntegrationTokens::class)->store($tenant->id, $integration, 'ig-private-token');
        $id = $this->socialChannel($tenant->id, $integration, 'INSTAGRAM_DM', '123456');
        $channel = (array) DB::table('channel_accounts')->find($id);
        config(['services.meta.send_enabled' => true]);
        Http::preventStrayRequests();
        Http::fake(['graph.instagram.com/*' => Http::response(['message_id' => 'ig-out'], 200)]);
        $result = app(MetaMessengerTransport::class)->send($channel, '789', 'Hola', 'nonce');
        $this->assertTrue($result->accepted);
        Http::assertSent(fn ($request) => $request->url() === 'https://graph.instagram.com/'.config('services.meta.graph_version').'/123456/messages'
            && $request->hasHeader('Authorization', 'Bearer ig-private-token')
            && $request->data() === ['recipient' => ['id' => '789'], 'message' => ['text' => 'Hola']]);
        $channel['tenant_id']++;
        $this->assertSame('CHANNEL_NOT_CONFIGURED', app(MetaMessengerTransport::class)->send($channel, '789', 'No', 'nonce')->errorCode);
        Http::assertSentCount(1);
    }

    public function test_invalid_signature_is_rejected_on_neutral_meta_webhook(): void
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->tenantWithIntegration();
        $this->socialChannel($tenant->id, $integration, 'INSTAGRAM_DM', 'IG-ACC-1');
        $raw = $this->socialPayload('instagram', 'IG-ACC-1', [$this->socialMessage('IGSID-1', 'IG-ACC-1', 'm_ig_1', 'Hola')]);

        $this->call('POST', '/api/v1/webhooks/meta', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, 'wrong-secret'),
        ], $raw)->assertStatus(401);

        $this->assertSame(0, DB::table('messages')->where('tenant_id', $tenant->id)->count());
    }

    public function test_instagram_and_messenger_webhooks_create_conversations_identities_and_ignore_echoes(): void
    {
        config(['services.meta.app_id' => 'everprop-meta-app']);
        ['tenant' => $tenant, 'integration' => $integration] = $this->tenantWithIntegration();
        $tenant->update(['settings_json' => ['conversations' => ['ai_enabled' => true]]]);
        $igChannel = $this->socialChannel($tenant->id, $integration, 'INSTAGRAM_DM', 'IG-ACC-10');
        $fbChannel = $this->socialChannel($tenant->id, $integration, 'FACEBOOK_MESSENGER', 'FB-PAGE-20');

        $igPayload = $this->socialPayload('instagram', 'IG-ACC-10', [
            $this->socialMessage('IGSID-USER-1', 'IG-ACC-10', 'mid.ig.1', 'Hola desde Instagram!'),
            $this->socialMessage('IG-ACC-10', 'IGSID-USER-1', 'mid.ig.echo', 'Eco propio', true, 'everprop-meta-app'),
        ]);
        $fbPayload = $this->socialPayload('page', 'FB-PAGE-20', [
            $this->socialMessage('PSID-USER-2', 'FB-PAGE-20', 'mid.fb.1', 'Hola desde Messenger!'),
        ]);

        // Redeliver Instagram payload twice to verify idempotency
        $this->postWebhook($igPayload)->assertOk();
        $this->postWebhook($igPayload)->assertOk();
        $this->postWebhook($fbPayload)->assertOk();

        $this->assertSame(1, DB::table('messages')->where('tenant_id', $tenant->id)->where('channel_account_id', $igChannel)->count());
        $this->assertSame(1, DB::table('messages')->where('tenant_id', $tenant->id)->where('channel_account_id', $fbChannel)->count());

        $this->assertDatabaseHas('conversations', [
            'tenant_id' => $tenant->id,
            'channel_account_id' => $igChannel,
            'provider_thread_id' => 'ig:IGSID-USER-1',
            'control_state' => 'AI_ACTIVE',
        ]);
        $this->assertDatabaseHas('conversations', [
            'tenant_id' => $tenant->id,
            'channel_account_id' => $fbChannel,
            'provider_thread_id' => 'fb:PSID-USER-2',
            'control_state' => 'AI_ACTIVE',
        ]);

        $this->assertDatabaseHas('contact_identities', [
            'tenant_id' => $tenant->id,
            'channel_type' => 'INSTAGRAM',
            'provider_user_id' => 'IGSID-USER-1',
        ]);
        $this->assertDatabaseHas('contact_identities', [
            'tenant_id' => $tenant->id,
            'channel_type' => 'FACEBOOK',
            'provider_user_id' => 'PSID-USER-2',
        ]);

        Queue::assertPushed(RunAgentJob::class, 2);
    }

    public function test_unmapped_or_ambiguous_social_account_fails_closed(): void
    {
        ['tenant' => $a, 'integration' => $ia] = $this->tenantWithIntegration();
        ['tenant' => $b, 'integration' => $ib] = $this->tenantWithIntegration();
        $this->socialChannel($a->id, $ia, 'INSTAGRAM_DM', 'IG-DUP');
        $this->socialChannel($b->id, $ib, 'INSTAGRAM_DM', 'IG-DUP');

        $this->postWebhook($this->socialPayload('instagram', 'IG-UNKNOWN', [
            $this->socialMessage('U1', 'IG-UNKNOWN', 'mid.u1', 'Hola'),
        ]))->assertOk();

        $this->postWebhook($this->socialPayload('instagram', 'IG-DUP', [
            $this->socialMessage('U2', 'IG-DUP', 'mid.u2', 'Hola'),
        ]))->assertOk();

        $this->assertSame(0, DB::table('messages')->whereIn('tenant_id', [$a->id, $b->id])->count());
    }

    public function test_receipt_is_rejected_if_social_account_moves_to_another_tenant(): void
    {
        Queue::fake([ProcessMetaWebhookReceipt::class]);
        ['tenant' => $a, 'integration' => $ia] = $this->tenantWithIntegration();
        ['tenant' => $b, 'integration' => $ib] = $this->tenantWithIntegration();
        $channelA = $this->socialChannel($a->id, $ia, 'FACEBOOK_MESSENGER', 'FB-MOVE');

        $this->postWebhook($this->socialPayload('page', 'FB-MOVE', [
            $this->socialMessage('PSID-9', 'FB-MOVE', 'mid.move.1', 'Secreto de A'),
        ]))->assertOk();

        $receiptId = (int) DB::table('webhook_receipts')->where('tenant_id', $a->id)->value('id');
        DB::table('channel_accounts')->where('id', $channelA)->update(['provider_account_id' => 'FB-OLD']);
        $this->socialChannel($b->id, $ib, 'FACEBOOK_MESSENGER', 'FB-MOVE');

        (new ProcessMetaWebhookReceipt($a->id, $receiptId))->handle(app(MetaWebhookProcessor::class));

        $this->assertDatabaseHas('webhook_receipts', [
            'id' => $receiptId,
            'processing_status' => 'REJECTED',
            'last_error_code' => 'CHANNEL_CHANGED',
        ]);
        $this->assertDatabaseMissing('messages', ['provider_message_id' => 'mid.move.1']);
    }

    public function test_messenger_transport_and_dispatcher_handle_outcomes_and_24h_window(): void
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->tenantWithIntegration();
        $channelId = $this->socialChannel($tenant->id, $integration, 'INSTAGRAM_DM', 'IG-SEND-1');
        $channel = (array) DB::table('channel_accounts')->find($channelId);
        $transport = app(MetaMessengerTransport::class);
        Http::preventStrayRequests();

        // Disabled by default
        $this->assertSame('CHANNEL_SEND_DISABLED', $transport->send($channel, 'IGSID-5', 'hola', 'nonce-1')->errorCode);

        // Media unsupported
        $this->assertSame('MEDIA_UNSUPPORTED', $transport->send($channel, 'IGSID-5', 'hola', 'nonce-1', ['kind' => 'IMAGE', 'mime' => 'image/jpeg', 'name' => 'x.jpg', 'contents' => 'x'])->errorCode);

        // Fake send mode works locally
        config(['services.meta.send_fake' => true]);
        $fakeResult = $transport->send($channel, 'IGSID-5', 'hola', 'nonce-fake');
        $this->assertTrue($fakeResult->accepted);
        $this->assertSame('fake:nonce-fake', $fakeResult->providerMessageId);
        config(['services.meta.send_fake' => false]);

        // Live Graph API outcomes via Http::fake
        config(['services.meta.send_enabled' => true, 'services.webhooks.secrets' => ['wa-token-'.$tenant->id => 'page-token']]);
        Http::fake([
            'graph.facebook.com/*' => Http::sequence()
                ->push(['recipient_id' => 'IGSID-5', 'message_id' => 'm_out_1'], 200)
                ->push(['error' => ['code' => 190]], 401)
                ->push('', 502),
        ]);

        $ok = $transport->send($channel, 'IGSID-5', 'hola', 'nonce-2');
        $this->assertTrue($ok->accepted);
        $this->assertSame('m_out_1', $ok->providerMessageId);

        $revoked = $transport->send($channel, 'IGSID-5', 'hola', 'nonce-3');
        $this->assertFalse($revoked->accepted);
        $this->assertSame('META_TOKEN_REVOKED', $revoked->errorCode);

        // Re-activate integration to test 502 ambiguity and 24h window via OutboundDispatcher
        DB::table('integration_connections')->where('id', $integration)->update(['status' => 'ACTIVE', 'access_token_secret_ref' => 'wa-token-'.$tenant->id]);
        try {
            $transport->send($channel, 'IGSID-5', 'hola', 'nonce-4');
            $this->fail('Expected DeliveryAmbiguous on 502');
        } catch (DeliveryAmbiguous) {
        }

        // End-to-end outbound dispatch with expired 24h service window
        $this->postWebhook($this->socialPayload('instagram', 'IG-SEND-1', [
            $this->socialMessage('IGSID-WIN', 'IG-SEND-1', 'mid.win.1', 'Consulta vieja'),
        ]))->assertOk();

        $conversationId = (int) DB::table('conversations')->where('tenant_id', $tenant->id)->where('provider_thread_id', 'ig:IGSID-WIN')->value('id');
        DB::table('messages')->where('tenant_id', $tenant->id)->where('conversation_id', $conversationId)->update([
            'occurred_at' => CarbonImmutable::now('UTC')->subHours(25)->format('Y-m-d H:i:s.v'),
            'created_at' => CarbonImmutable::now('UTC')->subHours(25)->format('Y-m-d H:i:s.v'),
        ]);

        $draft = app(ConversationControl::class)->proposeBotReply($tenant->id, $conversationId, 1, 'Respuesta fuera de ventana', 'gen-win-1');
        $status = app(OutboundDispatcher::class)->dispatch($tenant->id, (int) $draft['job_id']);
        $this->assertSame('FAILED', $status);
        $this->assertDatabaseHas('outbound_jobs', ['id' => $draft['job_id'], 'status' => 'FAILED', 'last_error_code' => 'OUTSIDE_SERVICE_WINDOW']);
    }

    public function test_meta_simulate_command_provisions_channels_and_delivers_signed_webhook(): void
    {
        ['tenant' => $tenant] = $this->tenantWithIntegration();

        $this->artisan('meta:simulate', [
            'channel' => 'instagram',
            'sender' => 'IGSID-SIM-99',
            'text' => 'Hola desde meta:simulate!',
            '--tenant' => $tenant->slug,
            '--setup' => true,
        ])->assertSuccessful();

        $this->assertDatabaseHas('conversations', [
            'tenant_id' => $tenant->id,
            'provider_thread_id' => 'ig:IGSID-SIM-99',
        ]);
        $this->assertDatabaseHas('messages', [
            'tenant_id' => $tenant->id,
            'text_body' => 'Hola desde meta:simulate!',
        ]);
    }
}
