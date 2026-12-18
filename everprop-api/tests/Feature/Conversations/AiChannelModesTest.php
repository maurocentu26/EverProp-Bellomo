<?php

namespace Tests\Feature\Conversations;

use App\Domain\AgentRuntime\Coordinator\AgentCoordinator;
use App\Domain\AgentRuntime\Coordinator\CopilotFailure;
use App\Domain\AgentRuntime\Jobs\RunAgentJob;
use App\Domain\AgentRuntime\Tools\DerivarAAsesor;
use App\Domain\AgentRuntime\Tools\ToolContext;
use App\Domain\AgentRuntime\Tools\ToolError;
use App\Domain\AgentRuntime\Tools\ToolExecutions;
use App\Domain\Conversations\Exceptions\ConversationConflict;
use App\Domain\Conversations\Services\ConversationControl;
use App\Domain\Conversations\Services\InboundMessageService;
use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/** EVP-242: assistant mode per channel (web, Instagram, Messenger, WhatsApp), defaulting to the tenant's previous mode. */
final class AiChannelModesTest extends TestCase
{
    use ConversationTestSupport, DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['conversations.web_rate_limit_per_minute' => 10_000, 'conversations.ai_enabled' => true,
            'conversations.copilot_enabled' => true, 'agent.llm_provider' => 'anthropic',
            'services.meta.app_secret' => self::APP_SECRET, 'services.meta.send_enabled' => false, 'services.meta.send_fake' => false]);
        Queue::fake([RunAgentJob::class]); // the webhook receipt runs; the assistant's turn is not under test
    }

    /** @param array<string, mixed>|null $settings
     * @return array{tenant: Tenant, widget: string} */
    private function tenantWithChannels(?array $settings = null): array
    {
        ['tenant' => $tenant, 'integration' => $meta] = $this->tenantWithIntegration();
        $tenant->update(['settings_json' => $settings]);
        // The account meta:simulate addresses by default (its --setup would also switch the tenant default on).
        DB::table('channel_accounts')->insert([
            'tenant_id' => $tenant->id, 'integration_id' => $meta, 'public_id' => (string) Str::uuid(), 'channel_type' => 'INSTAGRAM_DM',
            'provider_account_id' => 'local-ig-'.$tenant->id, 'display_name' => 'Instagram', 'status' => 'ACTIVE',
        ]);
        $web = (int) DB::table('integration_connections')->insertGetId([
            'tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'provider' => 'WEB', 'name' => 'Web', 'status' => 'ACTIVE',
        ]);

        return ['tenant' => $tenant, 'widget' => $this->webChannel($tenant->id, $web)['public_id']];
    }

    private function setMode(Tenant $tenant, string $channel, string $mode): void
    {
        $this->actingAs($this->user($tenant, RoleCode::TENANT_ADMIN))->withHeaders($this->tenantHeaders($tenant))
            ->putJson('/api/v1/admin/conversations-ai', ['channel' => $channel, 'mode' => $mode])
            ->assertOk()->assertJsonPath("data.channels.$channel", $mode);
    }

    private function instagramDm(Tenant $tenant, string $sender): object
    {
        $this->artisan('meta:simulate', ['channel' => 'instagram', 'sender' => $sender, 'text' => 'Hola, ¿tienen departamentos?', '--tenant' => $tenant->slug])
            ->assertSuccessful();

        return DB::table('conversations')->where('tenant_id', $tenant->id)->where('provider_thread_id', 'ig:'.$sender)->sole();
    }

    private function webMessage(Tenant $tenant, string $widget): object
    {
        $token = (string) $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/v1/public/chat/sessions', ['widget_id' => $widget])->assertCreated()->json('data.token');
        $this->withToken($token)->postJson('/api/v1/public/chat/messages', ['client_message_id' => (string) Str::uuid(), 'text' => 'Hola'])->assertCreated();

        return DB::table('conversations as c')->join('channel_accounts as ca', 'ca.id', '=', 'c.channel_account_id')
            ->where('c.tenant_id', $tenant->id)->where('ca.channel_type', 'WEB_CHAT')->latest('c.id')->first(['c.*']);
    }

    public function test_instagram_on_and_web_off_open_their_conversations_accordingly_and_the_reverse(): void
    {
        ['tenant' => $tenant, 'widget' => $widget] = $this->tenantWithChannels();
        $this->setMode($tenant, 'INSTAGRAM_DM', 'AUTONOMOUS');
        $this->setMode($tenant, 'WEB_CHAT', 'DISABLED');

        $dm = $this->instagramDm($tenant, 'IGSID-ON');
        $this->assertSame('AI_ACTIVE', $dm->control_state);
        Queue::assertPushed(RunAgentJob::class, fn ($job) => $job->tenantId === $tenant->id && $job->conversationId === (int) $dm->id);
        $web = $this->webMessage($tenant, $widget);
        $this->assertSame('WAITING_HUMAN', $web->control_state);
        Queue::assertNotPushed(RunAgentJob::class, fn ($job) => $job->conversationId === (int) $web->id);

        // The reverse. Switching Instagram off hands its bot conversation to a person; the web one is untouched.
        $this->setMode($tenant, 'INSTAGRAM_DM', 'DISABLED');
        $this->setMode($tenant, 'WEB_CHAT', 'AUTONOMOUS');
        $this->assertSame('WAITING_HUMAN', DB::table('conversations')->where('id', $dm->id)->value('control_state'));
        $this->assertSame('WAITING_HUMAN', $this->instagramDm($tenant, 'IGSID-OFF')->control_state);
        $this->assertSame('AI_ACTIVE', $this->webMessage($tenant, $widget)->control_state);

        $audit = DB::table('audit_logs')->where('tenant_id', $tenant->id)->where('action_code', 'CONVERSATIONS_AI_SETTINGS_UPDATED')->orderBy('id')->get();
        $this->assertCount(4, $audit, 'one row per channel change, a pinned default included');
        $before = json_decode($audit[2]->before_json, true);
        $after = json_decode($audit[2]->after_json, true);
        $this->assertSame(['INSTAGRAM_DM', 'INSTAGRAM_DM'], [$before['channel'], $after['channel']]);
        $this->assertSame(['AUTONOMOUS', 'DISABLED'], [$before['channels']['INSTAGRAM_DM'], $after['channels']['INSTAGRAM_DM']]);
        $this->assertTrue($before['ai_enabled']);
        $this->assertFalse($after['ai_enabled']);
    }

    public function test_a_tenant_with_the_previous_single_mode_keeps_it_in_every_channel(): void
    {
        ['tenant' => $on, 'widget' => $widget] = $this->tenantWithChannels(['conversations' => ['ai_enabled' => true, 'copilot_enabled' => true]]);
        $copilot = $this->tenantWithChannels(['conversations' => ['ai_enabled' => false, 'copilot_enabled' => true]])['tenant'];
        $legacy = $this->tenantWithChannels(['conversations' => ['ai_enabled' => true, 'copilot_enabled' => false]])['tenant'];

        foreach (InboundMessageService::AI_CHANNELS as $channel) {
            $this->assertTrue(InboundMessageService::aiEnabled($on->id, $channel), $channel);
            $this->assertFalse(InboundMessageService::aiEnabled($copilot->id, $channel), $channel);
            $this->assertTrue(InboundMessageService::copilotEnabled($copilot->id, $channel), $channel);
            $this->assertFalse(InboundMessageService::copilotEnabled($legacy->id, $channel), 'an old assistant-without-copilot pair stays as it was');
        }
        // Channel types without a panel mode (no adapter opens conversations on them) and unknown ones fail closed.
        foreach (['INSTAGRAM_COMMENT', 'META_LEAD_AD', ''] as $channel) {
            $this->assertFalse(InboundMessageService::aiEnabled($on->id, $channel), $channel);
            $this->assertFalse(InboundMessageService::copilotEnabled($on->id, $channel), $channel);
        }
        $this->actingAs($this->user($on, RoleCode::TENANT_ADMIN))->withHeaders($this->tenantHeaders($on))->getJson('/api/v1/admin/conversations-ai')
            ->assertOk()->assertJsonPath('data.mode', 'AUTONOMOUS')
            ->assertJsonPath('data.channels', ['WEB_CHAT' => 'AUTONOMOUS', 'INSTAGRAM_DM' => 'AUTONOMOUS', 'FACEBOOK_MESSENGER' => 'AUTONOMOUS', 'WHATSAPP' => 'AUTONOMOUS']);
        $this->assertSame('AI_ACTIVE', $this->instagramDm($on, 'IGSID-LEGACY')->control_state);
        $this->assertSame('AI_ACTIVE', $this->webMessage($on, $widget)->control_state);
        $this->assertSame('WAITING_HUMAN', $this->instagramDm($copilot, 'IGSID-COPILOT')->control_state);

        // The single tenant-wide call is still the kill switch (go-live rollback): every channel, pinned ones included.
        $this->setMode($on, 'INSTAGRAM_DM', 'AUTONOMOUS');
        $this->actingAs($this->user($on, RoleCode::TENANT_ADMIN))->withHeaders($this->tenantHeaders($on))
            ->putJson('/api/v1/admin/conversations-ai', ['ai_enabled' => false, 'copilot_enabled' => false])->assertOk()
            ->assertJsonPath('data.mode', 'DISABLED')
            ->assertJsonPath('data.channels', ['WEB_CHAT' => 'DISABLED', 'INSTAGRAM_DM' => 'DISABLED', 'FACEBOOK_MESSENGER' => 'DISABLED', 'WHATSAPP' => 'DISABLED']);
        $this->assertSame(['WAITING_HUMAN'], DB::table('conversations')->where('tenant_id', $on->id)->distinct()->pluck('control_state')->all(), 'web and Instagram swept');
        $this->assertArrayNotHasKey('channel_modes', json_decode(DB::table('tenants')->where('id', $on->id)->value('settings_json'), true)['conversations']);
        $audit = DB::table('audit_logs')->where('tenant_id', $on->id)->where('action_code', 'CONVERSATIONS_AI_SETTINGS_UPDATED')->orderByDesc('id')->first();
        $this->assertSame(['INSTAGRAM_DM' => 'AUTONOMOUS'], json_decode($audit->before_json, true)['channel_modes']);
        $this->assertNull(json_decode($audit->after_json, true)['channel']);
    }

    public function test_a_malformed_channel_mode_reads_as_off_even_with_the_default_on(): void
    {
        $base = ['ai_enabled' => true, 'copilot_enabled' => true];
        $lowercase = $this->tenantWithChannels(['conversations' => $base + ['channel_modes' => ['INSTAGRAM_DM' => 'disabled', 'WEB_CHAT' => ['AUTONOMOUS']]]])['tenant'];
        $notAnObject = $this->tenantWithChannels(['conversations' => $base + ['channel_modes' => 'AUTONOMOUS']])['tenant'];

        $this->assertFalse(InboundMessageService::aiEnabled($lowercase->id, 'INSTAGRAM_DM'));
        $this->assertFalse(InboundMessageService::copilotEnabled($lowercase->id, 'WEB_CHAT'));
        $this->assertTrue(InboundMessageService::aiEnabled($lowercase->id, 'WHATSAPP'), 'a channel without its own mode keeps the default');
        foreach (InboundMessageService::AI_CHANNELS as $channel) {
            $this->assertFalse(InboundMessageService::aiEnabled($notAnObject->id, $channel), $channel);
        }
        $this->assertSame('WAITING_HUMAN', $this->instagramDm($lowercase, 'IGSID-MALFORMED')->control_state);
    }

    public function test_the_reconcile_sweep_hands_off_only_the_tenant_and_channel_switched_off(): void
    {
        $on = ['ai_enabled' => true, 'copilot_enabled' => true];
        ['tenant' => $a, 'widget' => $widgetA] = $this->tenantWithChannels(['conversations' => $on]);
        $b = $this->tenantWithChannels(['conversations' => $on])['tenant'];
        $c = $this->tenantWithChannels(['conversations' => $on])['tenant'];
        [$dmA, $webA, $dmB, $dmC] = [$this->instagramDm($a, 'IGSID-A'), $this->webMessage($a, $widgetA), $this->instagramDm($b, 'IGSID-B'), $this->instagramDm($c, 'IGSID-C')];
        // C: no switch at all (missing keys read as off and must still be swept, i.e. SQL NULLs do not hide the row).
        DB::table('tenants')->where('id', $c->id)->update(['settings_json' => json_encode(['conversations' => (object) []])]);
        // A switches Instagram off behind the panel's back (a failed immediate sweep): only reconcile is left.
        DB::table('tenants')->where('id', $a->id)->update(['settings_json' => json_encode(['conversations' => $on + ['channel_modes' => ['INSTAGRAM_DM' => 'DISABLED']]])]);
        DB::table('tenants')->where('id', $b->id)->update(['settings_json' => json_encode(['conversations' => $on + ['channel_modes' => ['INSTAGRAM_DM' => 'AUTONOMOUS']]])]);

        $this->artisan('everprop:conversations:reconcile')->assertSuccessful();

        $this->assertSame('WAITING_HUMAN', DB::table('conversations')->where('id', $dmA->id)->value('control_state'));
        $this->assertSame('AI_ACTIVE', DB::table('conversations')->where('id', $webA->id)->value('control_state'), "A's web chat keeps its assistant");
        $this->assertSame('AI_ACTIVE', DB::table('conversations')->where('id', $dmB->id)->value('control_state'), "B's Instagram is not A's");
        $this->assertSame('WAITING_HUMAN', DB::table('conversations')->where('id', $dmC->id)->value('control_state'));
    }

    public function test_a_reply_resume_copilot_and_handoff_follow_the_conversations_channel(): void
    {
        ['tenant' => $tenant, 'widget' => $widget] = $this->tenantWithChannels(['conversations' => ['ai_enabled' => true, 'copilot_enabled' => true]]);
        $dm = $this->instagramDm($tenant, 'IGSID-GUARDS');
        $web = $this->webMessage($tenant, $widget);
        DB::table('tenants')->where('id', $tenant->id)->update(['settings_json' => json_encode(['conversations' => [
            'ai_enabled' => true, 'copilot_enabled' => true, 'channel_modes' => ['INSTAGRAM_DM' => 'DISABLED'],
        ]])]);

        // A reply prepared before Instagram went off is not sent; the web chat's still is.
        try {
            app(ConversationControl::class)->proposeBotReply($tenant->id, (int) $dm->id, (int) $dm->control_epoch, 'Hola', 'turn-ig');
            $this->fail('the Instagram reply should have been rejected');
        } catch (ConversationConflict $e) {
            $this->assertSame('AI_DISABLED', $e->code_);
        }
        app(ConversationControl::class)->proposeBotReply($tenant->id, (int) $web->id, (int) $web->control_epoch, 'Hola', 'turn-web');

        // The handoff tool of an Instagram turn stops too (no contact data written, no lead).
        $context = new ToolContext($tenant->id, (int) $dm->id, (int) $dm->contact_id, (int) $dm->channel_account_id, 'INSTAGRAM_DM',
            0, (int) $dm->control_epoch, (int) $dm->next_sequence - 1, (string) Str::uuid());
        try {
            app(DerivarAAsesor::class)->execute($context, ['reason' => 'USER_REQUEST', 'summary' => 'Quiere hablar con alguien'], app(ToolExecutions::class));
            $this->fail('the handoff tool should have been stopped');
        } catch (ToolError $e) {
            $this->assertSame('STALE_CONTROL', $e->errorCode);
        }

        // Resume and copilot of an Instagram conversation under human control are refused.
        $admin = $this->user($tenant, RoleCode::TENANT_ADMIN);
        DB::table('conversations')->where('id', $dm->id)->update(['control_state' => 'HUMAN_ACTIVE', 'controlled_by_user_id' => $admin->id]);
        try {
            app(ConversationControl::class)->resume($tenant->id, (int) $dm->id, $admin, 'volver a la IA');
            $this->fail('resume should be refused with Instagram off');
        } catch (ConversationConflict $e) {
            $this->assertSame('AI_DISABLED', $e->code_);
        }
        try {
            app(AgentCoordinator::class)->suggest($tenant->id, (int) $dm->id);
            $this->fail('the copilot should be off for Instagram');
        } catch (CopilotFailure $e) {
            $this->assertSame('COPILOT_DISABLED', $e->errorCode);
        }
        $this->actingAs($admin)->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/v1/admin/conversations/'.$dm->public_id.'/messages')->assertOk()
            ->assertJsonPath('conversation.ai_enabled', false)->assertJsonPath('conversation.copilot_enabled', false);
        $this->actingAs($admin)->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/v1/admin/conversations/'.$web->public_id.'/messages')->assertOk()
            ->assertJsonPath('conversation.ai_enabled', true)->assertJsonPath('conversation.copilot_enabled', true);
    }

    public function test_changing_a_channel_of_one_tenant_never_changes_another(): void
    {
        $settings = ['conversations' => ['ai_enabled' => true, 'copilot_enabled' => true]];
        [$a, $b] = [$this->tenantWithChannels($settings)['tenant'], $this->tenantWithChannels($settings)['tenant']];
        $dmB = $this->instagramDm($b, 'IGSID-B');
        $rawB = DB::table('tenants')->where('id', $b->id)->value('settings_json');

        $this->setMode($a, 'INSTAGRAM_DM', 'DISABLED');
        // An admin of A pointed at B's host neither reads nor changes B's channel.
        $adminA = $this->user($a, RoleCode::TENANT_ADMIN);
        $this->actingAs($adminA)->withHeaders($this->tenantHeaders($b))
            ->putJson('/api/v1/admin/conversations-ai', ['channel' => 'INSTAGRAM_DM', 'mode' => 'DISABLED'])->assertNotFound();

        $this->assertFalse(InboundMessageService::aiEnabled($a->id, 'INSTAGRAM_DM'));
        $this->assertTrue(InboundMessageService::aiEnabled($a->id, 'WEB_CHAT'));
        $this->assertTrue(InboundMessageService::aiEnabled($b->id, 'INSTAGRAM_DM'));
        $this->assertSame($rawB, DB::table('tenants')->where('id', $b->id)->value('settings_json'));
        $this->assertSame('AI_ACTIVE', DB::table('conversations')->where('id', $dmB->id)->value('control_state'), "A's sweep never touches B");
        $this->assertSame(0, DB::table('audit_logs')->where('tenant_id', $b->id)->where('action_code', 'CONVERSATIONS_AI_SETTINGS_UPDATED')->count());
        $this->assertSame('AI_ACTIVE', $this->instagramDm($b, 'IGSID-B2')->control_state);
    }

    public function test_only_admins_set_a_channel_and_only_valid_channels_and_modes(): void
    {
        $tenant = $this->tenantWithChannels()['tenant'];
        foreach ([RoleCode::SALES_ADVISOR, RoleCode::SALES_MANAGER, RoleCode::BOT_OPERATOR, RoleCode::READ_ONLY, RoleCode::ROTATOR] as $role) {
            $this->actingAs($this->user($tenant, $role))->withHeaders($this->tenantHeaders($tenant))
                ->putJson('/api/v1/admin/conversations-ai', ['channel' => 'INSTAGRAM_DM', 'mode' => 'AUTONOMOUS'])->assertForbidden();
        }
        $admin = $this->user($tenant, RoleCode::TENANT_ADMIN);
        foreach ([['channel' => 'INSTAGRAM_DM'], ['channel' => 'INSTAGRAM_COMMENT', 'mode' => 'AUTONOMOUS'], ['channel' => 'INSTAGRAM_DM', 'mode' => 'ON'],
            ['channel' => 'INSTAGRAM_DM', 'mode' => 'AUTONOMOUS', 'ai_enabled' => true], ['channel' => ['INSTAGRAM_DM'], 'mode' => 'AUTONOMOUS'], ['mode' => null]] as $payload) {
            $this->actingAs($admin)->withHeaders($this->tenantHeaders($tenant))->putJson('/api/v1/admin/conversations-ai', $payload)->assertUnprocessable();
        }
        $this->assertFalse(InboundMessageService::aiEnabled($tenant->id, 'INSTAGRAM_DM'));
        $this->assertSame(0, DB::table('audit_logs')->where('tenant_id', $tenant->id)->count());
    }

    public function test_a_channel_switched_off_stops_its_queued_turns_tools_and_sweep_only(): void
    {
        ['tenant' => $tenant, 'widget' => $widget] = $this->tenantWithChannels(['conversations' => ['ai_enabled' => true, 'copilot_enabled' => true]]);
        $dm = $this->instagramDm($tenant, 'IGSID-SWEEP');
        $web = $this->webMessage($tenant, $widget);
        // Switched off behind the panel's back (e.g. a failed sweep): only the reconcile command and the fences remain.
        DB::table('tenants')->where('id', $tenant->id)->update(['settings_json' => json_encode(['conversations' => [
            'ai_enabled' => true, 'copilot_enabled' => true, 'channel_modes' => ['INSTAGRAM_DM' => 'DISABLED'],
        ]])]);

        $context = new ToolContext($tenant->id, (int) $dm->id, (int) $dm->contact_id, (int) $dm->channel_account_id, 'INSTAGRAM_DM',
            0, (int) $dm->control_epoch, (int) $dm->next_sequence - 1, (string) Str::uuid());
        try {
            app(ToolExecutions::class)->once($context, 'registrar_interes', ['x' => 1], fn (): array => []);
            $this->fail('the tool should have been stopped');
        } catch (ToolError $e) {
            $this->assertSame('STALE_CONTROL', $e->errorCode);
        }

        $this->artisan('everprop:conversations:reconcile')->assertSuccessful();
        $this->assertSame('WAITING_HUMAN', DB::table('conversations')->where('id', $dm->id)->value('control_state'));
        $this->assertSame('AI_ACTIVE', DB::table('conversations')->where('id', $web->id)->value('control_state'), 'the web chat keeps its assistant');

        DB::table('conversations')->where('id', $dm->id)->update(['control_state' => 'AI_ACTIVE']);
        $this->assertSame('SKIPPED_AI_DISABLED', app(AgentCoordinator::class)->handle($tenant->id, (int) $dm->id, (int) $dm->next_sequence - 1));
        $this->assertSame(0, DB::table('chatbot_runs')->where('tenant_id', $tenant->id)->count(), 'no run, no reservation, no model call');
    }
}
