<?php

namespace Tests\Feature\AgentRuntime;

use App\Domain\AgentRuntime\Coordinator\AgentCoordinator;
use App\Domain\AgentRuntime\Jobs\RunAgentJob;
use App\Domain\AgentRuntime\Tools\ContactConfirmation;
use App\Domain\AgentRuntime\Tools\ToolContext;
use App\Domain\AgentRuntime\Tools\ToolGateway;
use App\Domain\Conversations\Jobs\DispatchOutboundJob;
use App\Domain\Conversations\Notifications\ConversationNeedsAttention;
use App\Domain\Conversations\Services\ConversationControl;
use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Conversations\ConversationTestSupport;
use Tests\TestCase;

final class RegistrarContactoTest extends TestCase
{
    use ConversationTestSupport;

    /** @var list<int> */
    private array $tenants = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['conversations.ai_enabled' => true]);
    }

    protected function tearDown(): void
    {
        $this->deleteSyntheticTenants($this->tenants);
        parent::tearDown();
    }

    /** @return array{tenant: Tenant, advisor: User, conversation_id: int, contact_id: int, channel_id: int, public_id: string, run_id: int} */
    private function setupConversation(string $input = 'Hola', ?string $whatsAppSender = null): array
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->tenantWithIntegration($whatsAppSender === null ? 'WEB' : 'META');
        $this->tenants[] = (int) $tenant->id;
        $tenant->update(['settings_json' => ['conversations' => ['ai_enabled' => true]]]);

        $advisor = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role_code' => RoleCode::SALES_ADVISOR->value,
            'status' => 'ACTIVE',
        ]);

        DB::table('pipeline_stages')->insert([
            'tenant_id' => $tenant->id,
            'code' => 'NEW',
            'name' => 'New',
            'category' => 'OPEN',
            'position' => 1,
            'is_active' => true,
        ]);

        $poolId = (int) DB::table('assignment_pools')->insertGetId([
            'tenant_id' => $tenant->id,
            'name' => 'Default Pool',
            'purpose_code' => 'NEW_LEADS',
            'strategy' => 'ROUND_ROBIN',
            'is_default' => 1,
            'status' => 'ACTIVE',
        ]);

        DB::table('assignment_pool_members')->insert([
            'tenant_id' => $tenant->id,
            'pool_id' => $poolId,
            'user_id' => $advisor->id,
            'position' => 1,
            'status' => 'ACTIVE',
        ]);

        if ($whatsAppSender === null) {
            $contactId = (int) DB::table('contacts')->insertGetId([
                'tenant_id' => $tenant->id,
                'public_id' => (string) Str::uuid(),
                'display_name' => 'Visitante Web',
                'first_seen_at' => now(),
                'last_seen_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $channelId = (int) DB::table('channel_accounts')->insertGetId([
                'tenant_id' => $tenant->id,
                'integration_id' => $integration,
                'public_id' => (string) Str::uuid(),
                'channel_type' => 'WEB_CHAT',
                'provider_account_id' => 'web-test',
                'display_name' => 'Web Chat',
            ]);

            $convPublicId = (string) Str::uuid();
            $conversationId = (int) DB::table('conversations')->insertGetId([
                'tenant_id' => $tenant->id,
                'public_id' => $convPublicId,
                'contact_id' => $contactId,
                'channel_account_id' => $channelId,
                'provider_thread_id' => 'web:'.$convPublicId,
                'status' => 'OPEN',
                'bot_mode' => 'BOT_FIRST',
                'control_state' => 'AI_ACTIVE',
                'control_epoch' => 1,
                'next_sequence' => 2,
                'last_activity_at' => now(),
            ]);

            $inputMsgId = (int) DB::table('messages')->insertGetId([
                'tenant_id' => $tenant->id,
                'conversation_id' => $conversationId,
                'channel_account_id' => $channelId,
                'sequence' => 1,
                'direction' => 'INBOUND',
                'sender_type' => 'CONTACT',
                'message_type' => 'TEXT',
                'text_body' => $input,
                'occurred_at' => now(),
            ]);
        } else {
            Queue::fake([RunAgentJob::class, DispatchOutboundJob::class]);
            config(['services.meta.app_secret' => self::APP_SECRET]);
            $phoneId = 'PN-EVP327-'.$tenant->id;
            $channelId = $this->whatsappChannel((int) $tenant->id, $integration, $phoneId);
            $this->postWebhook($this->waPayload($phoneId, [$this->waText('wamid.evp327', $input, $whatsAppSender)]))->assertOk();
            $conversation = DB::table('conversations')->where('tenant_id', $tenant->id)->where('channel_account_id', $channelId)->first();
            $conversationId = (int) $conversation->id;
            $convPublicId = (string) $conversation->public_id;
            $contactId = (int) $conversation->contact_id;
            $inputMsgId = (int) DB::table('messages')->where('tenant_id', $tenant->id)->where('conversation_id', $conversationId)->value('id');
        }

        $sessionId = (int) DB::table('chatbot_sessions')->insertGetId([
            'tenant_id' => $tenant->id,
            'chatbot_agent_id' => DB::table('chatbot_agents')->insertGetId([
                'tenant_id' => $tenant->id,
                'public_id' => (string) Str::uuid(),
                'name' => AgentCoordinator::AGENT_NAME,
                'mode' => 'AI',
                'status' => 'ACTIVE',
                'prompt_version' => 'test',
            ]),
            'conversation_id' => $conversationId,
            'status' => 'ACTIVE',
            'started_at' => now(),
            'last_activity_at' => now(),
        ]);

        $runId = (int) DB::table('chatbot_runs')->insertGetId([
            'tenant_id' => $tenant->id,
            'session_id' => $sessionId,
            'conversation_id' => $conversationId,
            'control_epoch' => 1,
            'input_sequence' => 1,
            'input_message_id' => $inputMsgId,
            'provider_run_id' => 'turn:'.$conversationId.':1',
            'model_provider' => 'gemini',
            'model_name' => 'gemini-3.1-flash-lite',
            'prompt_version' => 'test',
            'decision' => 'REPLY',
            'status' => 'STARTED',
            'started_at' => now(),
        ]);

        return [
            'tenant' => $tenant,
            'advisor' => $advisor,
            'conversation_id' => $conversationId,
            'contact_id' => $contactId,
            'channel_id' => $channelId,
            'public_id' => $convPublicId,
            'run_id' => $runId,
        ];
    }

    public function test_contact_confirmation_omits_display_name_and_unsubmitted_fields(): void
    {
        $setup = $this->setupConversation();
        $tenantId = (int) $setup['tenant']->id;
        $context = new ToolContext(
            $tenantId,
            $setup['conversation_id'],
            $setup['contact_id'],
            $setup['channel_id'],
            'WEB_CHAT',
            $setup['run_id'],
            1,
            1,
            (string) Str::uuid()
        );

        // Pre-fill the contact with existing data.
        DB::table('contacts')->where('tenant_id', $tenantId)->where('id', $setup['contact_id'])
            ->update([
                'display_name' => 'Adversarial\nNombre:',
                'email' => 'existing@example.test',
                'phone_e164' => '+5493881110000',
                'profile_json' => json_encode(['declared_phone' => '+54 9 388 999 9999']),
            ]);

        $gateway = app(ToolGateway::class);
        $service = app(ContactConfirmation::class);

        $args = ['notes' => 'Test unsubmitted fields'];
        $this->assertFalse($gateway->execute($context, 'registrar_contacto', $args)['ok']);
        $summary = $service->summary($context);

        $this->assertStringNotContainsString('Adversarial', $summary);
        $this->assertStringNotContainsString('existing@example.test', $summary);
        $this->assertStringNotContainsString('+5493881110000', $summary);
        $this->assertStringNotContainsString('+54 9 388 999 9999', $summary);
        $this->assertStringNotContainsString('Nombre:', $summary);
        $this->assertStringNotContainsString('Correo:', $summary);
        $this->assertStringNotContainsString('Teléfono:', $summary);

        // Tenant 2 must remain isolated and likewise avoid reading unsubmitted profile data.
        $otherSetup = $this->setupConversation('Mi número es +54 9 388 444-5555');
        $otherTenantId = (int) $otherSetup['tenant']->id;
        DB::table('contacts')->where('tenant_id', $otherTenantId)->where('id', $otherSetup['contact_id'])
            ->update(['display_name' => 'Tenant Dos Secreto', 'email' => 'tenant2@example.test']);
        $otherContext = new ToolContext(
            $otherTenantId,
            $otherSetup['conversation_id'],
            $otherSetup['contact_id'],
            $otherSetup['channel_id'],
            'INSTAGRAM_DM',
            $otherSetup['run_id'],
            1,
            1,
            (string) Str::uuid()
        );
        $this->assertFalse($gateway->execute($otherContext, 'registrar_contacto', ['contact_phone' => '+5493884445555'])['ok']);
        $otherSummary = $service->summary($otherContext);
        $this->assertStringNotContainsString('Tenant Dos Secreto', $otherSummary);
        $this->assertStringNotContainsString('tenant2@example.test', $otherSummary);
        $this->assertStringContainsString('+5493884445555', $otherSummary);
    }

    public function test_free_text_contact_and_handoff_summaries_do_not_repeat_a_third_partys_contact(): void
    {
        $setup = $this->setupConversation('Mi número es +54 9 388 555-0155');
        $tenantId = (int) $setup['tenant']->id;
        $context = new ToolContext($tenantId, $setup['conversation_id'], $setup['contact_id'], $setup['channel_id'],
            'WEB_CHAT', $setup['run_id'], 1, 1, (string) Str::uuid());
        $gateway = app(ToolGateway::class);
        $arguments = ['contact_name' => 'Ana Prueba', 'contact_phone' => '+5493885550155',
            'notes' => 'Quiere anotarse por Huasi y brindó el contacto de su vecino: +54 9 388 555 0166, vecino@example.test'];

        $this->assertFalse($gateway->execute($context, 'registrar_contacto', $arguments)['ok']);
        $summary = app(ContactConfirmation::class)->summary($context);
        $this->assertStringContainsString('Teléfono: "+5493885550155"', $summary);
        $this->assertStringContainsString('Consulta: "Quiere anotarse por Huasi y brindó el contacto de su vecino: [contacto omitido], [contacto omitido]"', $summary);
        $this->assertStringNotContainsString('0166', $summary);
        $this->assertStringNotContainsString('vecino@example.test', $summary);
        $this->assertSame(0, DB::table('leads')->where('tenant_id', $tenantId)->count());

        $service = app(ContactConfirmation::class);
        $reply = app(ConversationControl::class)->proposeBotReply($tenantId, $context->conversationId, $context->epoch, $summary, 'privacy-summary');
        $service->bind($context, $summary, $reply);
        DB::table('messages')->where('tenant_id', $tenantId)->where('id', $reply['message_id'])->update(['delivery_status' => 'SENT']);
        $context = $this->appendInput($context, 'sí');
        $confirmed = $service->receive($context);
        $this->assertNotNull($confirmed);
        $this->assertStringNotContainsString('0166', $confirmed['arguments']['notes']);
        $this->assertTrue($gateway->execute($context, $confirmed['tool'], $confirmed['arguments'])['ok']);
        $payload = json_decode((string) DB::table('domain_outbox')->where('tenant_id', $tenantId)
            ->where('event_type', 'LEAD_CONTACT_CAPTURED')->value('payload_json'), true);
        $this->assertStringNotContainsString('0166', $payload['notes']);
        $this->assertStringNotContainsString('vecino@example.test', $payload['notes']);

        $result = $gateway->execute($context, 'derivar_a_asesor', ['reason' => 'USER_REQUEST',
            'summary' => $arguments['notes'], 'contact_phone' => $arguments['contact_phone']]);
        $this->assertTrue($result['ok']);
        $this->assertSame('Quiere anotarse por Huasi y brindó el contacto de su vecino: [contacto omitido], [contacto omitido]', $context->handoff['summary']);
        $this->assertSame('+5493885550155', DB::table('contacts')->where('tenant_id', $tenantId)->where('id', $setup['contact_id'])->value('phone_e164'));
    }

    public function test_contact_confirmation_uses_whatsapp_identity_even_if_the_crm_phone_is_different(): void
    {
        foreach ([true, false] as $explicit) {
            $setup = $this->setupConversation('Hola', '12025550109');
            $tenantId = (int) $setup['tenant']->id;
            $context = new ToolContext($tenantId, $setup['conversation_id'], $setup['contact_id'], $setup['channel_id'],
                'WHATSAPP', $setup['run_id'], 1, 1, (string) Str::uuid());
            DB::table('contacts')->where('tenant_id', $tenantId)->where('id', $context->contactId)
                ->update(['phone_e164' => '+12025550121']);

            $gateway = app(ToolGateway::class);
            $confirmation = app(ContactConfirmation::class);
            $this->assertSame('VALIDATION_ERROR',
                $gateway->execute($context, 'registrar_contacto', ['contact_phone' => '+12025550121'])['error']['code']);
            $this->assertNull($confirmation->summary($context));

            $context = $this->appendInput($context, 'Anotá mi consulta.');
            $arguments = $explicit ? ['contact_phone' => '+12025550109'] : [];
            $this->assertFalse($gateway->execute($context, 'registrar_contacto', $arguments)['ok']);
            $summary = $confirmation->summary($context);
            $this->assertNotNull($summary);
            $this->assertStringStartsWith("¿Anoto tu consulta así?\n\n", $summary);
            $this->assertStringContainsString('Teléfono: "+12025550109"', $summary);
            $this->assertStringNotContainsString('+12025550121', $summary);

            $reply = app(ConversationControl::class)->proposeBotReply($tenantId, $context->conversationId, 1, $summary, 'summary:whatsapp');
            $confirmation->bind($context, $summary, $reply);
            DB::table('messages')->where('tenant_id', $tenantId)->where('id', $reply['message_id'])->update(['delivery_status' => 'SENT']);
            $yes = $this->appendInput($context, 'sí');
            $confirmed = $confirmation->receive($yes);
            $this->assertSame($arguments, $confirmed['arguments']);
            $this->assertTrue($gateway->execute($yes, $confirmed['tool'], $confirmed['arguments'])['ok']);
            $this->assertSame('+12025550121', DB::table('contacts')->where('tenant_id', $tenantId)->where('id', $context->contactId)->value('phone_e164'));
        }
    }

    public function test_creates_lead_without_property_and_assigns_conversation_to_advisor(): void
    {
        $setup = $this->setupConversation('Soy Juan Pérez, mi número es +54 9 388 555-1234');
        $tenantId = (int) $setup['tenant']->id;
        $context = new ToolContext(
            $tenantId,
            $setup['conversation_id'],
            $setup['contact_id'],
            $setup['channel_id'],
            'WEB_CHAT',
            $setup['run_id'],
            1,
            1,
            (string) Str::uuid()
        );

        $gateway = app(ToolGateway::class);
        $args = [
            'contact_name' => 'Juan Pérez',
            'contact_phone' => '+54 9 388 555 1234',
            'notes' => 'Busca departamento de 2 dormitorios',
        ];
        $context = $this->confirm($context, $args);
        $result = $gateway->execute($context, 'registrar_contacto', $args);

        $this->assertTrue($result['ok']);
        $this->assertSame('PERSISTED', $result['data']['status']);

        // Lead exists and is associated
        $lead = DB::table('leads')->where('tenant_id', $tenantId)->where('public_id', $result['data']['lead_id'])->first();
        $this->assertNotNull($lead);
        $this->assertSame($setup['advisor']->id, (int) $lead->assigned_user_id);
        // EVP-352: the advisor sees what the visitor asked on the lead itself, labeled as the visitor's words.
        $this->assertSame('[Asistente, dicho por el visitante] Busca departamento de 2 dormitorios', $lead->notes);
        $this->assertSame('Juan Pérez', DB::table('contacts')->where('tenant_id', $tenantId)->where('id', $setup['contact_id'])->value('display_name'));

        // Conversation assigned to lead owner while remaining in AI_ACTIVE
        $conv = DB::table('conversations')->where('tenant_id', $tenantId)->where('id', $setup['conversation_id'])->first();
        $this->assertSame($setup['advisor']->id, (int) $conv->assigned_user_id);
        $this->assertSame('AI_ACTIVE', $conv->control_state);

        // Session and outbox recorded
        $session = DB::table('chatbot_sessions')->where('tenant_id', $tenantId)->where('conversation_id', $setup['conversation_id'])->first();
        $this->assertSame((int) $lead->id, (int) $session->lead_id);

        $outbox = DB::table('domain_outbox')->where('tenant_id', $tenantId)->where('event_type', 'LEAD_CONTACT_CAPTURED')->first();
        $this->assertNotNull($outbox);

        // Advisor can see the conversation in the inbox
        $this->actingAs($setup['advisor'])
            ->withHeaders($this->tenantHeaders($setup['tenant']))
            ->getJson('/api/v1/admin/conversations')
            ->assertOk()
            ->assertJsonFragment(['id' => $setup['public_id']]);
    }

    public function test_replay_is_idempotent(): void
    {
        $setup = $this->setupConversation('Soy María Gomez, mi número es +54 9 388 444-5678');
        $tenantId = (int) $setup['tenant']->id;
        $context = new ToolContext(
            $tenantId,
            $setup['conversation_id'],
            $setup['contact_id'],
            $setup['channel_id'],
            'WEB_CHAT',
            $setup['run_id'],
            1,
            1,
            (string) Str::uuid()
        );

        $gateway = app(ToolGateway::class);
        $args = [
            'contact_name' => 'María Gomez',
            'contact_phone' => '+54 9 388 444 5678',
        ];

        $context = $this->confirm($context, $args);
        $res1 = $gateway->execute($context, 'registrar_contacto', $args);
        $this->assertTrue($res1['ok']);
        $this->assertFalse($res1['meta']['replayed']);

        $res2 = $gateway->execute($context, 'registrar_contacto', $args);
        $this->assertTrue($res2['ok']);
        $this->assertTrue($res2['meta']['replayed']);
        $this->assertSame($res1['data']['lead_id'], $res2['data']['lead_id']);

        $this->assertSame(1, DB::table('leads')->where('tenant_id', $tenantId)->count());
    }

    public function test_does_not_override_existing_assigned_user(): void
    {
        $setup = $this->setupConversation('Mi número es +54 9 388 111-2222');
        $tenantId = (int) $setup['tenant']->id;

        $otherAdvisor = User::factory()->create([
            'tenant_id' => $tenantId,
            'role_code' => RoleCode::SALES_ADVISOR->value,
            'status' => 'ACTIVE',
        ]);

        DB::table('conversations')->where('tenant_id', $tenantId)->where('id', $setup['conversation_id'])
            ->update(['assigned_user_id' => $otherAdvisor->id]);

        $context = new ToolContext(
            $tenantId,
            $setup['conversation_id'],
            $setup['contact_id'],
            $setup['channel_id'],
            'WEB_CHAT',
            $setup['run_id'],
            1,
            1,
            (string) Str::uuid()
        );

        $gateway = app(ToolGateway::class);
        $args = [
            'contact_phone' => '+54 9 388 111 2222',
        ];
        $context = $this->confirm($context, $args);
        $result = $gateway->execute($context, 'registrar_contacto', $args);

        $this->assertTrue($result['ok']);

        $conv = DB::table('conversations')->where('tenant_id', $tenantId)->where('id', $setup['conversation_id'])->first();
        $this->assertSame($otherAdvisor->id, (int) $conv->assigned_user_id);
    }

    public function test_rejects_web_contact_coordinates_without_visitor_evidence(): void
    {
        $setup = $this->setupConversation(
            'Consulté por +54 9 388 555 0123 99 y por mia@ejemplo.test.otro; pregunté por noana@example.test. '
            .'La fecha es 20-12-2026. Mi D.N.I. es 20.345.678. El código es 3885550188-A.'
        );
        $tenant = (int) $setup['tenant']->id;
        $context = new ToolContext($tenant, $setup['conversation_id'], $setup['contact_id'], $setup['channel_id'],
            'WEB_CHAT', $setup['run_id'], 1, 1, (string) Str::uuid());
        DB::table('contacts')->where('tenant_id', $tenant)->where('id', $context->contactId)->update([
            'phone_e164' => '+5493885550111',
            'email' => 'crm@example.test',
            'profile_json' => json_encode(['declared_phone' => '0388 15 555 0115'], JSON_THROW_ON_ERROR),
        ]);
        $gateway = app(ToolGateway::class);
        $future = $this->appendInput($context, 'Mi teléfono es +54 9 388 555 0133');
        $advisor = $this->appendInput($future, 'Su correo es asesor@example.test');
        DB::table('messages')->where('tenant_id', $tenant)->where('conversation_id', $context->conversationId)
            ->where('sequence', $advisor->inputSequence)->update(['direction' => 'OUTBOUND', 'sender_type' => 'USER']);
        $foreign = $this->setupConversation('Mi correo es otro@example.test');
        $other = (int) DB::table('conversations')->insertGetId([
            'tenant_id' => $tenant, 'contact_id' => $context->contactId, 'channel_account_id' => $context->channelAccountId,
            'public_id' => (string) Str::uuid(), 'provider_thread_id' => 'web:other', 'status' => 'OPEN', 'bot_mode' => 'BOT_FIRST',
            'control_state' => 'AI_ACTIVE', 'control_epoch' => 1, 'next_sequence' => 1, 'last_activity_at' => now(),
        ]);
        $this->appendInput(new ToolContext($tenant, $other, $context->contactId, $context->channelAccountId,
            'WEB_CHAT', $context->runId, 1, 0, $context->traceId), 'Escribime a fuera@example.test');

        foreach ([
            ['contact_phone' => '+5493885550123'],
            ['contact_email' => 'mia@ejemplo.test'],
            ['contact_email' => 'ana@example.test'],
            ['contact_phone' => '20122026'],
            ['contact_phone' => '20345678'],
            ['contact_phone' => '3885550188'],
            ['contact_phone' => '+5493885550111'],
            ['contact_email' => 'crm@example.test'],
            ['contact_phone' => '0388155550115'],
            ['contact_phone' => '+5493885550133'],
            ['contact_email' => 'otro@example.test'],
            ['contact_email' => 'fuera@example.test'],
        ] as $arguments) {
            $result = $gateway->execute($context, 'registrar_contacto', $arguments);
            $this->assertSame('VALIDATION_ERROR', $result['error']['code']);
            $this->assertNull(app(ContactConfirmation::class)->summary($context));
        }
        $this->assertSame('VALIDATION_ERROR', $gateway->execute($advisor, 'registrar_contacto', ['contact_email' => 'asesor@example.test'])['error']['code']);
        $this->assertNull(app(ContactConfirmation::class)->summary($advisor));
        $this->assertSame(0, DB::table('leads')->where('tenant_id', $tenant)->count());
        $this->assertSame(0, DB::table('tool_executions')->whereIn('tenant_id', [$tenant, $foreign['tenant']->id])->count());
    }

    public function test_accepts_normalized_phone_and_email_written_in_visitor_messages(): void
    {
        $setup = $this->setupConversation('Mi teléfono es +54 9 (388) 555-0155. Mi correo es Ana+Lotes@Ejemplo.test.');
        $context = new ToolContext((int) $setup['tenant']->id, $setup['conversation_id'], $setup['contact_id'], $setup['channel_id'],
            'WEB_CHAT', $setup['run_id'], 1, 1, (string) Str::uuid());
        $arguments = ['contact_phone' => '5493885550155', 'contact_email' => 'ana+lotes@ejemplo.test'];

        $confirmed = $this->confirm($context, $arguments);
        $this->assertTrue(app(ToolGateway::class)->execute($confirmed, 'registrar_contacto', $arguments)['ok']);
        $contact = DB::table('contacts')->where('tenant_id', $context->tenantId)->where('id', $context->contactId)->first();
        $this->assertSame('+5493885550155', $contact->phone_e164);
        $this->assertSame('ana+lotes@ejemplo.test', $contact->email);
    }

    public function test_accepts_a_local_phone_sent_on_its_own(): void
    {
        $setup = $this->setupConversation('(0388) 15 412-3456');
        $context = new ToolContext((int) $setup['tenant']->id, $setup['conversation_id'], $setup['contact_id'], $setup['channel_id'],
            'WEB_CHAT', $setup['run_id'], 1, 1, (string) Str::uuid());
        $arguments = ['contact_phone' => '0388 15 412-3456'];

        $confirmed = $this->confirm($context, $arguments);
        $this->assertTrue(app(ToolGateway::class)->execute($confirmed, 'registrar_contacto', $arguments)['ok']);
        // EVP-352: like the panel, a national number is Argentine and reaches the lead's phone field.
        $contact = DB::table('contacts')->where('tenant_id', $context->tenantId)->where('id', $context->contactId)->first();
        $this->assertSame('+5493884123456', $contact->phone_e164);
        $this->assertArrayNotHasKey('declared_phone', json_decode($contact->profile_json, true));
        $this->assertSame('Sin nombre - WEB', $contact->display_name);
    }

    public function test_a_yes_cannot_commit_a_preexisting_unfounded_proposal(): void
    {
        $setup = $this->setupConversation();
        $context = new ToolContext((int) $setup['tenant']->id, $setup['conversation_id'], $setup['contact_id'], $setup['channel_id'],
            'WEB_CHAT', $setup['run_id'], 1, 1, (string) Str::uuid());
        $summary = '¿Anoto el teléfono +12025550155?';
        $confirmation = app(ContactConfirmation::class);
        DB::table('chatbot_sessions')->where('tenant_id', $context->tenantId)->where('conversation_id', $context->conversationId)
            ->update(['state_json' => json_encode(['contact_confirmation' => [
                'run_id' => $context->runId, 'epoch' => 1, 'tool' => 'registrar_contacto', 'summary' => $summary,
                'arguments' => ['contact_phone' => '+12025550155'],
            ]], JSON_THROW_ON_ERROR)]);
        $reply = app(ConversationControl::class)->proposeBotReply($context->tenantId, $context->conversationId, 1, $summary, 'legacy-summary');
        $confirmation->bind($context, $summary, $reply);
        DB::table('messages')->where('tenant_id', $context->tenantId)->where('id', $reply['message_id'])->update(['delivery_status' => 'SENT']);
        $yes = $this->appendInput($context, 'sí');
        $this->assertSame('REPLIED', app(AgentCoordinator::class)->handle($yes->tenantId, $yes->conversationId, $yes->inputSequence));
        $this->assertSame('¿A qué teléfono te podemos contactar?', DB::table('messages')->where('tenant_id', $yes->tenantId)
            ->where('conversation_id', $yes->conversationId)->where('sender_type', 'BOT')->orderByDesc('sequence')->value('text_body'));
        $this->assertSame('AI_ACTIVE', DB::table('conversations')->where('tenant_id', $yes->tenantId)
            ->where('id', $yes->conversationId)->value('control_state'));
        $this->assertSame(0, DB::table('domain_outbox')->where('tenant_id', $yes->tenantId)->where('aggregate_type', 'LEAD')->count());
        $this->assertSame(0, DB::table('leads')->where('tenant_id', $context->tenantId)->count());
        $this->assertSame(0, DB::table('tool_executions')->where('tenant_id', $context->tenantId)->count());
        $this->assertNull(DB::table('contacts')->where('tenant_id', $context->tenantId)->value('phone_e164'));
    }

    public function test_requires_reachable_contact_on_web_chat(): void
    {
        $setup = $this->setupConversation();
        $tenantId = (int) $setup['tenant']->id;

        $context = new ToolContext(
            $tenantId,
            $setup['conversation_id'],
            $setup['contact_id'],
            $setup['channel_id'],
            'WEB_CHAT',
            $setup['run_id'],
            1,
            1,
            (string) Str::uuid()
        );

        $gateway = app(ToolGateway::class);
        $result = $gateway->execute($context, 'registrar_contacto', [
            'contact_name' => 'Solo Nombre',
        ]);

        $this->assertFalse($result['ok']);
        $this->assertSame('VALIDATION_ERROR', $result['error']['code']);
    }

    public function test_rejects_premature_calls_corrections_and_model_changes_without_crm_effects(): void
    {
        $setup = $this->setupConversation('Mi correo es ana@example.test');
        $context = new ToolContext((int) $setup['tenant']->id, $setup['conversation_id'], $setup['contact_id'], $setup['channel_id'],
            'WEB_CHAT', $setup['run_id'], 1, 1, (string) Str::uuid());
        $args = ['contact_name' => 'Ana', 'contact_email' => 'ana@example.test', 'notes' => 'Consulta departamento'];
        $service = app(ContactConfirmation::class);
        $gateway = app(ToolGateway::class);
        DB::table('chatbot_sessions')->where('tenant_id', $context->tenantId)->update(['state_json' => '{"other_feature":{"keep":true}}']);
        // EVP-103: a plain "sí" now confirms; a yes carrying a correction still does not.
        foreach ([['Sí, pero cambiá el teléfono', 'TEXT', 'SENT'], ['Mi correo correcto es otro@example.test', 'TEXT', 'SENT'],
            ['Confirmo mis datos', 'TEXT', 'QUEUED'], ['Confirmo mis datos', 'SYSTEM', 'SENT']] as [$text, $type, $status]) {
            $this->assertFalse($gateway->execute($context, 'registrar_contacto', $args)['ok']);
            $summary = $service->summary($context);
            $this->assertStringContainsString('ana@example.test', $summary);
            $reply = app(ConversationControl::class)->proposeBotReply($context->tenantId, $context->conversationId, 1, $summary, 'summary:'.$context->inputSequence);
            $service->bind($context, $summary, $reply);
            DB::table('messages')->where('id', $reply['message_id'])->update(['delivery_status' => $status]);
            // Even an exact phrase cannot confirm a summary that was never sent.
            $context = $this->appendInput($context, $text);
            DB::table('messages')->where('tenant_id', $context->tenantId)->where('conversation_id', $context->conversationId)
                ->where('sequence', $context->inputSequence)->update(['message_type' => $type,
                    'metadata_json' => json_encode(['confirmed' => true, 'text' => 'Confirmo mis datos'], JSON_THROW_ON_ERROR)]);
            $this->assertNull($service->receive($context));
            $this->assertSame(0, DB::table('leads')->where('tenant_id', $context->tenantId)->count());
            $this->assertSame(0, DB::table('domain_outbox')->where('tenant_id', $context->tenantId)->count());
            $this->assertNull(DB::table('contacts')->where('id', $context->contactId)->value('email'));
        }
        $args['contact_email'] = 'other@example.test';
        $context = $this->appendInput($context, 'Te paso mi correo nuevo, other@example.test.');
        $context = $this->confirm($context, $args);
        $altered = array_replace($args, ['contact_email' => 'model-change@example.test']);
        $this->assertFalse($gateway->execute($context, 'registrar_contacto', $altered)['ok']);
        $this->assertSame(0, DB::table('leads')->where('tenant_id', $context->tenantId)->count());
        $this->assertTrue($gateway->execute($context, 'registrar_contacto', $args)['ok']);
        $this->assertSame('other@example.test', DB::table('contacts')->where('id', $context->contactId)->value('email'));
        $state = json_decode(DB::table('chatbot_sessions')->where('tenant_id', $context->tenantId)->value('state_json'), true);
        $this->assertSame(['keep' => true], $state['other_feature']);
    }

    public function test_a_foreign_conversation_or_stale_epoch_cannot_reuse_confirmation(): void
    {
        $a = $this->setupConversation('Mi correo es ana@example.test');
        $b = $this->setupConversation();
        $context = new ToolContext((int) $a['tenant']->id, $a['conversation_id'], $a['contact_id'], $a['channel_id'],
            'WEB_CHAT', $a['run_id'], 1, 1, (string) Str::uuid());
        $args = ['contact_email' => 'ana@example.test'];
        $context = $this->confirm($context, $args);
        $state = DB::table('chatbot_sessions')->where('tenant_id', $context->tenantId)->value('state_json');
        DB::table('chatbot_sessions')->where('tenant_id', $b['tenant']->id)->update(['state_json' => $state]);
        $foreign = new ToolContext((int) $b['tenant']->id, $b['conversation_id'], $b['contact_id'], $b['channel_id'],
            'WEB_CHAT', $b['run_id'], 1, $context->inputSequence, (string) Str::uuid());
        $this->assertNull(app(ContactConfirmation::class)->receive($foreign));
        $this->assertFalse(app(ToolGateway::class)->execute($foreign, 'registrar_contacto', $args)['ok']);
        DB::table('conversations')->where('id', $context->conversationId)->update(['control_epoch' => 2]);
        $this->assertSame('STALE_CONTROL', app(ToolGateway::class)->execute($context, 'registrar_contacto', $args)['error']['code']);
        $this->assertSame(0, DB::table('leads')->whereIn('tenant_id', [$a['tenant']->id, $b['tenant']->id])->count());
        $this->assertSame(0, DB::table('tool_executions')->whereIn('tenant_id', [$a['tenant']->id, $b['tenant']->id])->count());
    }

    public function test_derivar_a_asesor_with_contact_details_creates_lead_assigns_advisor_and_updates_display_name(): void
    {
        Notification::fake();
        $setup = $this->setupConversation('Soy Carlos Méndez, mi teléfono es +54 9 388 555 9876');
        $foreignSetup = $this->setupConversation();
        $tenantId = (int) $setup['tenant']->id;
        $foreignTenantId = (int) $foreignSetup['tenant']->id;
        DB::table('contacts')->where('tenant_id', $foreignTenantId)->where('id', $foreignSetup['contact_id'])
            ->update(['phone_e164' => '+5493885559876']);
        $otherAdvisor = User::factory()->create([
            'tenant_id' => $tenantId,
            'role_code' => RoleCode::SALES_ADVISOR->value,
            'status' => 'ACTIVE',
        ]);

        $context = new ToolContext(
            $tenantId,
            $setup['conversation_id'],
            $setup['contact_id'],
            $setup['channel_id'],
            'WEB_CHAT',
            $setup['run_id'],
            1,
            1,
            (string) Str::uuid()
        );

        // Name alone on WEB_CHAT updates display_name but does not create an unreachable lead.
        $nameOnly = app(ToolGateway::class)->execute($context, 'derivar_a_asesor', [
            'reason' => 'USER_REQUEST',
            'summary' => 'Quiere hablar con un asesor',
            'contact_name' => 'Carlos Méndez',
        ]);
        $this->assertTrue($nameOnly['ok']);
        $this->assertSame('Carlos Méndez', DB::table('contacts')->where('tenant_id', $tenantId)->where('id', $setup['contact_id'])->value('display_name'));
        $this->assertSame(0, DB::table('leads')->where('tenant_id', $tenantId)->count());

        // With reachable phone, lead is created and assigned to the tenant's rotated advisor.
        $res = app(ToolGateway::class)->execute($context, 'derivar_a_asesor', [
            'reason' => 'USER_REQUEST',
            'summary' => 'Quiere hablar con un asesor por tasación',
            'contact_name' => 'Carlos Méndez',
            'contact_phone' => '+54 9 388 555 9876',
        ]);

        $this->assertTrue($res['ok']);
        $this->assertSame('+5493885559876', DB::table('contacts')->where('tenant_id', $tenantId)->where('id', $setup['contact_id'])->value('phone_e164'));
        $lead = DB::table('leads')->where('tenant_id', $tenantId)->first(['notes', 'qualification', 'priority']);
        $this->assertSame(['[Asistente, dicho por el visitante] Quiere hablar con un asesor por tasación', 'UNQUALIFIED', 'NORMAL'],
            [$lead->notes, $lead->qualification, $lead->priority]);
        $this->assertSame($setup['advisor']->id, (int) DB::table('conversations')->where('tenant_id', $tenantId)->where('id', $setup['conversation_id'])->value('assigned_user_id'));
        $this->assertSame(0, DB::table('leads')->where('tenant_id', $foreignTenantId)->count());
        $this->assertNull(DB::table('conversations')->where('tenant_id', $foreignTenantId)->where('id', $foreignSetup['conversation_id'])->value('assigned_user_id'));

        app(ConversationControl::class)->requestHuman(
            $tenantId,
            $setup['conversation_id'],
            1,
            'ADVISOR_REQUESTED: Quiere hablar con un asesor por tasación',
        );

        Notification::assertSentToTimes($setup['advisor'], ConversationNeedsAttention::class, 1);
        Notification::assertNotSentTo($otherAdvisor, ConversationNeedsAttention::class);
        Notification::assertNotSentTo($foreignSetup['advisor'], ConversationNeedsAttention::class);

        $this->actingAs($setup['advisor'])
            ->withHeaders($this->tenantHeaders($setup['tenant']))
            ->getJson('/api/v1/admin/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.contact_name', 'Carlos Méndez');

        // Switching AI off blocks derivar_a_asesor from mutating contacts or leads.
        $foreignSetup['tenant']->update(['settings_json' => ['conversations' => ['ai_enabled' => false]]]);
        $disabledContext = new ToolContext(
            $foreignTenantId,
            $foreignSetup['conversation_id'],
            $foreignSetup['contact_id'],
            $foreignSetup['channel_id'],
            'WEB_CHAT',
            $foreignSetup['run_id'],
            1,
            1,
            (string) Str::uuid()
        );
        $blocked = app(ToolGateway::class)->execute($disabledContext, 'derivar_a_asesor', [
            'reason' => 'USER_REQUEST',
            'summary' => 'Intento con IA apagada',
            'contact_name' => 'Intruso',
        ]);
        $this->assertFalse($blocked['ok']);
        $this->assertSame('STALE_CONTROL', $blocked['error']['code']);
        $this->assertSame('Visitante Web', DB::table('contacts')->where('tenant_id', $foreignTenantId)->where('id', $foreignSetup['contact_id'])->value('display_name'));
    }

    /** EVP-352: the qualified client of the real Gemini runs, whose phone was only in the handoff summary. */
    public function test_qualified_handoff_moves_the_visitors_phone_to_its_field_and_qualifies_the_lead(): void
    {
        $setup = $this->setupConversation('Busco un lote en Colinas, lo pago de contado y quiero ir a verlo. Soy Martín, mi cel es 388 555 0102');
        $foreign = $this->setupConversation('Hola');
        $tenantId = (int) $setup['tenant']->id;
        $context = new ToolContext($tenantId, $setup['conversation_id'], $setup['contact_id'], $setup['channel_id'],
            'WEB_CHAT', $setup['run_id'], 1, 1, (string) Str::uuid());

        $result = app(ToolGateway::class)->execute($context, 'derivar_a_asesor', ['reason' => 'QUALIFIED_LEAD',
            'summary' => 'Busca: lote en Colinas; Pago: contado; Quiere: visitar. Contacto: Martín, +54 9 388 555 0102.']);

        $this->assertTrue($result['ok']);
        $contact = DB::table('contacts')->where('tenant_id', $tenantId)->where('id', $setup['contact_id'])->first();
        $this->assertSame('+5493885550102', $contact->phone_e164);
        $lead = DB::table('leads')->where('tenant_id', $tenantId)->first();
        $this->assertNotNull($lead);
        $this->assertSame(['QUALIFIED', 'HIGH', 'WEB_CHAT'], [$lead->qualification, $lead->priority, $lead->source_channel]);
        // The note keeps the request, never the number (it lives in the phone field).
        $this->assertSame('[Asistente, dicho por el visitante] Busca: lote en Colinas; Pago: contado; Quiere: visitar. Contacto: Martín, [contacto omitido].', $lead->notes);
        $this->assertSame('Sin nombre - WEB', $contact->display_name);
        $this->assertSame(0, DB::table('leads')->where('tenant_id', $foreign['tenant']->id)->count());

        // A second handoff in the same conversation neither repeats the note nor lowers what an advisor set.
        DB::table('leads')->where('tenant_id', $tenantId)->update(['priority' => 'URGENT']);
        $this->assertTrue(app(ToolGateway::class)->execute($context, 'derivar_a_asesor', ['reason' => 'QUALIFIED_LEAD',
            'summary' => 'Busca: lote en Colinas; Pago: contado; Quiere: visitar. Contacto: Martín, +54 9 388 555 0102.'])['ok']);
        $again = DB::table('leads')->where('tenant_id', $tenantId)->first();
        $this->assertSame([$lead->notes, 'URGENT'], [$again->notes, $again->priority]);
    }

    /** EVP-352: the server never takes a phone, email or name the visitor did not write, not even one of another tenant. */
    public function test_handoff_ignores_contact_data_the_visitor_never_wrote(): void
    {
        $foreign = $this->setupConversation('Soy Laura Ajena, mi cel es 388 555 0177 y mi mail laura@ajena.test');
        $setup = $this->setupConversation('Quiero hablar con un asesor');
        $tenantId = (int) $setup['tenant']->id;
        $context = new ToolContext($tenantId, $setup['conversation_id'], $setup['contact_id'], $setup['channel_id'],
            'WEB_CHAT', $setup['run_id'], 1, 1, (string) Str::uuid());

        $result = app(ToolGateway::class)->execute($context, 'derivar_a_asesor', ['reason' => 'USER_REQUEST',
            'summary' => 'Pide un asesor. Contacto: 388 555 0177, laura@ajena.test', 'contact_name' => 'Laura Ajena',
            'contact_phone' => '+54 9 388 555 0177', 'contact_email' => 'laura@ajena.test']);

        $this->assertTrue($result['ok']);
        $contact = DB::table('contacts')->where('tenant_id', $tenantId)->where('id', $setup['contact_id'])->first();
        $this->assertSame(['Visitante Web', null, null], [$contact->display_name, $contact->phone_e164, $contact->email]);
        $this->assertSame(0, DB::table('leads')->where('tenant_id', $tenantId)->count());
        $this->assertSame('Pide un asesor. Contacto: [contacto omitido], [contacto omitido]', $context->handoff['summary']);
        $this->assertNull(DB::table('contacts')->where('tenant_id', $foreign['tenant']->id)->value('phone_e164'));
    }

    /** LLM security review: of two numbers the visitor wrote none is guessed as theirs, and a name never carries digits. */
    public function test_handoff_does_not_guess_between_two_numbers_nor_take_a_name_with_digits(): void
    {
        $setup = $this->setupConversation('Soy Ana, el cel de mi vecino es 388 555 0177 y el mío 388 555 0102');
        $tenantId = (int) $setup['tenant']->id;
        $context = new ToolContext($tenantId, $setup['conversation_id'], $setup['contact_id'], $setup['channel_id'],
            'WEB_CHAT', $setup['run_id'], 1, 1, (string) Str::uuid());

        $result = app(ToolGateway::class)->execute($context, 'derivar_a_asesor', ['reason' => 'USER_REQUEST',
            'summary' => 'Pide un asesor. Vecino: 388 555 0177; propio: 388 555 0102', 'contact_name' => 'Ana 3885550177']);

        $this->assertTrue($result['ok']);
        $contact = DB::table('contacts')->where('tenant_id', $tenantId)->where('id', $setup['contact_id'])->first();
        $this->assertSame(['Visitante Web', null], [$contact->display_name, $contact->phone_e164]);
    }

    /** Tenant isolation review: what another visitor of the same tenant wrote in another conversation does not count. */
    public function test_handoff_ignores_contact_data_written_in_another_conversation_of_the_same_tenant(): void
    {
        $setup = $this->setupConversation('Quiero hablar con un asesor');
        $tenantId = (int) $setup['tenant']->id;
        $other = (array) DB::table('conversations')->where('id', $setup['conversation_id'])->first();
        unset($other['id']);
        $other['public_id'] = (string) Str::uuid();
        $other['provider_thread_id'] = 'web:'.Str::uuid();
        $otherId = (int) DB::table('conversations')->insertGetId($other);
        DB::table('messages')->insert(['tenant_id' => $tenantId, 'conversation_id' => $otherId, 'channel_account_id' => $setup['channel_id'],
            'sequence' => 1, 'direction' => 'INBOUND', 'sender_type' => 'CONTACT', 'message_type' => 'TEXT',
            'text_body' => 'Soy Laura Vecina, mi cel es 388 555 0177 y mi mail laura@vecina.test', 'occurred_at' => now()]);
        $context = new ToolContext($tenantId, $setup['conversation_id'], $setup['contact_id'], $setup['channel_id'],
            'WEB_CHAT', $setup['run_id'], 1, 1, (string) Str::uuid());

        $result = app(ToolGateway::class)->execute($context, 'derivar_a_asesor', ['reason' => 'USER_REQUEST',
            'summary' => 'Pide un asesor.', 'contact_name' => 'Laura Vecina',
            'contact_phone' => '+54 9 388 555 0177', 'contact_email' => 'laura@vecina.test']);

        $this->assertTrue($result['ok']);
        $contact = DB::table('contacts')->where('tenant_id', $tenantId)->where('id', $setup['contact_id'])->first();
        $this->assertSame(['Visitante Web', null, null], [$contact->display_name, $contact->phone_e164, $contact->email]);
        $this->assertSame(0, DB::table('leads')->where('tenant_id', $tenantId)->count());
    }

    /** EVP-352: "Usuario", "cliente" or "Yo" are not names; the lead shows the channel instead. */
    public function test_placeholder_names_are_dropped_and_the_lead_is_named_by_channel(): void
    {
        foreach (['Usuario', 'cliente', 'Yo', '(Nombre del visitante)'] as $placeholder) {
            $setup = $this->setupConversation('Yo quiero que me contacten, soy cliente nuevo, mi mail es usuario.demo@example.test');
            $context = new ToolContext((int) $setup['tenant']->id, $setup['conversation_id'], $setup['contact_id'], $setup['channel_id'],
                'WEB_CHAT', $setup['run_id'], 1, 1, (string) Str::uuid());
            $arguments = ['contact_name' => $placeholder, 'contact_email' => 'usuario.demo@example.test'];

            $this->assertFalse(app(ToolGateway::class)->execute($context, 'registrar_contacto', $arguments)['ok']);
            $this->assertStringNotContainsString('Nombre:', (string) app(ContactConfirmation::class)->summary($context), $placeholder);
            $confirmed = $this->confirm($context, ['contact_email' => 'usuario.demo@example.test']);
            $this->assertTrue(app(ToolGateway::class)->execute($confirmed, 'registrar_contacto', ['contact_email' => 'usuario.demo@example.test'])['ok']);
            $this->assertSame('Sin nombre - WEB', DB::table('contacts')->where('tenant_id', $context->tenantId)->where('id', $context->contactId)->value('display_name'));
        }
    }

    private function appendInput(ToolContext $context, string $text): ToolContext
    {
        $sequence = (int) DB::table('messages')->where('tenant_id', $context->tenantId)->where('conversation_id', $context->conversationId)->max('sequence') + 1;
        DB::table('messages')->insert(['tenant_id' => $context->tenantId, 'conversation_id' => $context->conversationId,
            'channel_account_id' => $context->channelAccountId, 'sequence' => $sequence, 'direction' => 'INBOUND', 'sender_type' => 'CONTACT',
            'message_type' => 'TEXT', 'text_body' => $text, 'occurred_at' => now()]);
        DB::table('conversations')->where('id', $context->conversationId)->update(['next_sequence' => $sequence + 1]);

        return new ToolContext($context->tenantId, $context->conversationId, $context->contactId, $context->channelAccountId,
            $context->channelType, $context->runId, $context->epoch, $sequence, $context->traceId);
    }

    /** @param array<string, mixed> $arguments */
    private function confirm(ToolContext $context, array $arguments): ToolContext
    {
        $service = app(ContactConfirmation::class);
        $context = $this->appendInput($context, 'Nueva consulta');
        $service->receive($context);
        $this->assertFalse(app(ToolGateway::class)->execute($context, 'registrar_contacto', $arguments)['ok']);
        $summary = $service->summary($context);
        $reply = app(ConversationControl::class)->proposeBotReply($context->tenantId, $context->conversationId, $context->epoch, $summary, 'summary:'.$context->inputSequence);
        $service->bind($context, $summary, $reply);
        DB::table('messages')->where('id', $reply['message_id'])->update(['delivery_status' => 'SENT']);
        $context = $this->appendInput($context, '  CONFIRMO MIS DATOS  ');
        $this->assertEquals(['tool' => 'registrar_contacto', 'arguments' => $arguments], $service->receive($context));

        return $context;
    }
}
