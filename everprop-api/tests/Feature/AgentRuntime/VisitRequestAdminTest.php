<?php

namespace Tests\Feature\AgentRuntime;

use App\Domain\AgentRuntime\Jobs\RunAgentJob;
use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Conversations\ConversationTestSupport;
use Tests\TestCase;

/** S13: only a human turns a REQUESTED visit into a SCHEDULED one. */
final class VisitRequestAdminTest extends TestCase
{
    use ConversationTestSupport, DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['conversations.web_rate_limit_per_minute' => 10_000, 'conversations.ai_enabled' => false]);
        Queue::fake([RunAgentJob::class]);
    }

    public function test_confirm_creates_one_scheduled_visit_and_scopes_are_enforced(): void
    {
        [$tenant, $requestId, $conversationId] = $this->request();
        $manager = $this->user($tenant, RoleCode::SALES_MANAGER);
        $advisor = $this->user($tenant, RoleCode::SALES_ADVISOR);
        $otherAdvisor = $this->user($tenant, RoleCode::SALES_ADVISOR);
        $readOnly = $this->user($tenant, RoleCode::READ_ONLY);
        ['tenant' => $other] = $this->tenantWithIntegration();
        $outsider = $this->user($other, RoleCode::TENANT_ADMIN);
        $when = now()->addDays(2)->setTime(13, 0)->toIso8601String();
        $h = $this->tenantHeaders($tenant);

        $this->actingAs($advisor)->withHeaders($h)->getJson('/api/v1/admin/visit-requests')->assertOk()->assertJsonPath('data.0.id', $requestId)
            ->assertJsonPath('data.0.contact.phone', '+5493885550000');
        DB::table('conversations')->where('id', $conversationId)->update(['assigned_user_id' => $otherAdvisor->id]);
        $this->actingAs($advisor)->withHeaders($h)->getJson('/api/v1/admin/visit-requests')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($advisor)->withHeaders($h)->postJson("/api/v1/admin/visit-requests/$requestId/confirm", ['scheduled_at' => $when])->assertNotFound();
        $this->actingAs($readOnly)->withHeaders($h)->postJson("/api/v1/admin/visit-requests/$requestId/confirm", ['scheduled_at' => $when])->assertForbidden();
        $this->actingAs($outsider)->withHeaders($this->tenantHeaders($other))->postJson("/api/v1/admin/visit-requests/$requestId/confirm", ['scheduled_at' => $when])->assertNotFound();

        $first = $this->actingAs($manager)->withHeaders($h)->postJson("/api/v1/admin/visit-requests/$requestId/confirm", ['scheduled_at' => $when])->assertOk();
        $again = $this->actingAs($manager)->withHeaders($h)->postJson("/api/v1/admin/visit-requests/$requestId/confirm", ['scheduled_at' => $when])->assertOk();
        $this->assertSame($first->json('data.visit_id'), $again->json('data.visit_id'));
        $this->assertSame(1, DB::table('visits')->where('tenant_id', $tenant->id)->where('status', 'SCHEDULED')->count());
        $this->assertSame('+5493885550000', DB::table('visits')->where('tenant_id', $tenant->id)->value('guest_phone'));
        $this->actingAs($manager)->withHeaders($h)->postJson("/api/v1/admin/visit-requests/$requestId/decline")->assertStatus(409);
    }

    public function test_project_requests_are_visible_and_can_be_confirmed_once_without_a_property(): void
    {
        [$tenant, $requestId, , $projectId, $projectPublicId] = $this->request(project: true);
        $advisor = $this->user($tenant, RoleCode::SALES_ADVISOR);
        ['tenant' => $other] = $this->tenantWithIntegration();
        $outsider = $this->user($other, RoleCode::TENANT_ADMIN);
        $when = now()->addDays(2)->setTime(13, 0)->toIso8601String();
        $headers = $this->tenantHeaders($tenant);

        $this->actingAs($outsider)->withHeaders($this->tenantHeaders($other))
            ->getJson('/api/v1/admin/visit-requests')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/admin/visit-requests/$requestId/confirm", ['scheduled_at' => $when])->assertNotFound();

        $this->actingAs($advisor)->withHeaders($headers)->getJson('/api/v1/admin/visit-requests')->assertOk()
            ->assertJsonPath('data.0.project', ['id' => $projectPublicId, 'name' => 'Santa Emilia'])
            ->assertJsonPath('data.0.property', null);
        $this->assertSame(0, DB::table('visits')->where('tenant_id', $tenant->id)->count());

        $visitId = $this->postJson("/api/v1/admin/visit-requests/$requestId/confirm", ['scheduled_at' => $when])
            ->assertOk()->assertJsonPath('data.status', 'CONFIRMED')->json('data.visit_id');
        $this->postJson("/api/v1/admin/visit-requests/$requestId/confirm", ['scheduled_at' => $when])
            ->assertOk()->assertJsonPath('data.visit_id', $visitId);
        $this->assertDatabaseHas('visits', ['tenant_id' => $tenant->id, 'public_id' => $visitId,
            'status' => 'SCHEDULED', 'property_id' => null, 'project_id' => $projectId]);
        $this->getJson('/api/v1/admin/visits')->assertOk()
            ->assertJsonPath('data.0.propertyTitle', 'Santa Emilia')->assertJsonPath('data.0.propertyId', null);
    }

    public function test_confirming_a_visit_of_an_unassigned_lead_puts_it_in_the_advisor_agenda_once(): void
    {
        [$tenant, $requestId, $conversationId] = $this->request();
        $leadId = $this->lead($tenant, $conversationId, null);
        $advisor = $this->user($tenant, RoleCode::SALES_ADVISOR);
        $manager = $this->user($tenant, RoleCode::SALES_MANAGER);
        $when = now()->addDays(2)->setTime(13, 0)->toIso8601String();
        DB::table('visits')->insert(['tenant_id' => $tenant->id, 'public_id' => $earlier = (string) Str::uuid(), 'lead_id' => $leadId,
            'property_id' => DB::table('properties')->where('tenant_id', $tenant->id)->value('id'), 'assigned_user_id' => $manager->id,
            'created_by_user_id' => $manager->id, 'scheduled_at' => now()->addDay(), 'status' => 'SCHEDULED']);

        $visitId = $this->actingAs($advisor)->withHeaders($this->tenantHeaders($tenant))
            ->postJson("/api/v1/admin/visit-requests/$requestId/confirm", ['scheduled_at' => $when])->assertOk()->json('data.visit_id');
        $this->postJson("/api/v1/admin/visit-requests/$requestId/confirm", ['scheduled_at' => $when])
            ->assertOk()->assertJsonPath('data.visit_id', $visitId);

        // The visit a manager had already booked for that lead moves to its new owner too.
        $agenda = $this->getJson('/api/v1/admin/visits')->assertOk()->json('data.*.id');
        $this->assertEqualsCanonicalizing([$earlier, $visitId], $agenda);
        $this->assertDatabaseHas('conversations', ['id' => $conversationId, 'assigned_user_id' => $advisor->id]);
        $this->assertDatabaseHas('leads', ['id' => $leadId, 'assigned_user_id' => $advisor->id]);
        $this->assertSame(1, DB::table('lead_assignments')->where('lead_id', $leadId)->where('to_user_id', $advisor->id)->count());
    }

    public function test_a_visit_confirmed_by_a_manager_goes_to_the_advisor_who_owns_the_lead(): void
    {
        [$tenant, $requestId, $conversationId] = $this->request();
        $owner = $this->user($tenant, RoleCode::SALES_ADVISOR);
        $other = $this->user($tenant, RoleCode::SALES_ADVISOR);
        $leadId = $this->lead($tenant, $conversationId, (int) $owner->id);
        $when = now()->addDays(2)->setTime(13, 0)->toIso8601String();
        $headers = $this->tenantHeaders($tenant);

        $this->actingAs($other)->withHeaders($headers)
            ->postJson("/api/v1/admin/visit-requests/$requestId/confirm", ['scheduled_at' => $when])->assertStatus(409);
        $this->assertDatabaseHas('visit_requests', ['public_id' => $requestId, 'status' => 'REQUESTED']);
        $visitId = $this->actingAs($this->user($tenant, RoleCode::SALES_MANAGER))->withHeaders($headers)
            ->postJson("/api/v1/admin/visit-requests/$requestId/confirm", ['scheduled_at' => $when])->assertOk()->json('data.visit_id');

        $this->actingAs($owner)->withHeaders($headers)->getJson('/api/v1/admin/visits')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $visitId);
        $this->actingAs($other)->withHeaders($headers)->getJson('/api/v1/admin/visits')->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseHas('leads', ['id' => $leadId, 'assigned_user_id' => $owner->id]);
    }

    public function test_provisioning_command_creates_the_widget_once_and_updates_origins(): void
    {
        $tenant = Tenant::factory()->create();

        $this->artisan('everprop:channels:web-chat', ['--tenant' => $tenant->slug, '--panel-origin' => ['https://panel.example']])->assertSuccessful();
        $this->artisan('everprop:channels:web-chat', ['--tenant' => $tenant->slug, '--panel-origin' => ['https://panel.example', 'https://www.panel.example'], '--site' => ['https://bellomo.example']])
            ->expectsOutputToContain("EVERSYS_WIDGET_FRAME_ANCESTORS=\"'self' https://bellomo.example\"")->assertSuccessful();
        $this->artisan('everprop:channels:web-chat', ['--tenant' => $tenant->slug, '--panel-origin' => ['https://bad.example/path']])->assertFailed();

        $channels = DB::table('channel_accounts')->where('tenant_id', $tenant->id)->where('channel_type', 'WEB_CHAT')->get();
        $this->assertCount(1, $channels);
        $this->assertSame(['https://panel.example', 'https://www.panel.example'], json_decode($channels[0]->metadata_json, true)['allowed_origins']);
    }

    /** The lead the assistant opens for the visitor before the visit is requested. */
    private function lead(Tenant $tenant, int $conversationId, ?int $ownerId): int
    {
        $contactId = (int) DB::table('conversations')->where('id', $conversationId)->value('contact_id');
        $stage = DB::table('pipeline_stages')->insertGetId(['tenant_id' => $tenant->id, 'code' => 'NEW', 'name' => 'New', 'category' => 'OPEN', 'position' => 1]);
        $leadId = (int) DB::table('leads')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'contact_id' => $contactId,
            'stage_id' => $stage, 'assigned_user_id' => $ownerId, 'source_channel' => 'WEB_CHAT', 'source_kind' => 'CONVERSATION',
            'title' => 'Consulta', 'first_touch_at' => now(), 'last_touch_at' => now()]);
        DB::table('chatbot_sessions')->insert([
            'tenant_id' => $tenant->id, 'conversation_id' => $conversationId, 'lead_id' => $leadId, 'status' => 'ACTIVE',
            'chatbot_agent_id' => DB::table('chatbot_agents')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(),
                'name' => 'Asistente', 'mode' => 'AI', 'status' => 'ACTIVE', 'prompt_version' => 'test']),
            'started_at' => now(), 'last_activity_at' => now(),
        ]);

        return $leadId;
    }

    /** @return array{Tenant, string, int, int|null, string|null} */
    private function request(bool $project = false): array
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->tenantWithIntegration('WEB');
        $channel = $this->webChannel($tenant->id, $integration);
        $token = $this->withHeaders($this->tenantHeaders($tenant))->postJson('/api/v1/public/chat/sessions', ['widget_id' => $channel['public_id']])->json('data.token');
        $this->withHeaders($this->tenantHeaders($tenant))->withToken($token)
            ->postJson('/api/v1/public/chat/messages', ['client_message_id' => (string) Str::uuid(), 'text' => 'Quiero visitar'])->assertCreated();
        $this->flushHeaders();
        $conversation = DB::table('conversations')->where('tenant_id', $tenant->id)->first(['id', 'contact_id']);
        DB::table('contacts')->where('id', $conversation->contact_id)->update(['phone_e164' => '+5493885550000', 'display_name' => 'Ana']);
        $projectPublicId = $project ? (string) Str::uuid() : null;
        $projectId = $project ? (int) DB::table('projects')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => $projectPublicId,
            'name' => 'Santa Emilia', 'project_type' => 'LAND_DEVELOPMENT', 'status' => 'PRE_SALE', 'city' => 'Jujuy', 'province' => 'Jujuy']) : null;
        $propertyId = $project ? null : (int) DB::table('properties')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'code' => 'L-1',
            'title' => 'Lote 1', 'operation' => 'SALE', 'category' => 'LOT', 'city' => 'Jujuy', 'province' => 'Jujuy']);
        $publicId = (string) Str::uuid();
        DB::table('visit_requests')->insert(['tenant_id' => $tenant->id, 'public_id' => $publicId, 'conversation_id' => $conversation->id,
            'contact_id' => $conversation->contact_id, 'property_id' => $propertyId, 'status' => 'REQUESTED',
            ...($project ? ['project_id' => $projectId] : []),
            'preferred_slots_json' => json_encode([['start_utc' => now()->addDay()->toIso8601String(), 'end_utc' => now()->addDay()->addHour()->toIso8601String(), 'timezone' => 'America/Argentina/Jujuy']])]);

        return [$tenant, $publicId, (int) $conversation->id, $projectId, $projectPublicId];
    }
}
