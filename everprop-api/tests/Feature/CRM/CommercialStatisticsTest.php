<?php

namespace Tests\Feature\CRM;

use App\Domain\CRM\Services\LeadInterests;
use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CommercialStatisticsTest extends TestCase
{
    use DatabaseTransactions;

    private function lead(Tenant $tenant, User $advisor, string $code, string $created, ?string $won = null): string
    {
        $stage = DB::table('pipeline_stages')->where('tenant_id', $tenant->id)->where('code', $code)->value('id')
            ?? DB::table('pipeline_stages')->insertGetId(['tenant_id' => $tenant->id, 'code' => $code, 'name' => $code, 'category' => in_array($code, ['WON', 'LOST'], true) ? $code : 'OPEN', 'position' => DB::table('pipeline_stages')->where('tenant_id', $tenant->id)->count() + 1]);
        $contact = DB::table('contacts')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'display_name' => 'Synthetic', 'first_seen_at' => $created, 'last_seen_at' => $created]);
        $id = (string) Str::uuid();
        DB::table('leads')->insert(['tenant_id' => $tenant->id, 'public_id' => $id, 'contact_id' => $contact, 'stage_id' => $stage, 'assigned_user_id' => $advisor->id, 'source_channel' => 'WEB', 'source_kind' => 'FORM', 'title' => 'Synthetic', 'is_open' => $code === 'NEW', 'first_touch_at' => $created, 'last_touch_at' => $created, 'created_at' => $created, 'won_at' => $won]);

        return $id;
    }

    private function conversation(Tenant $tenant, string $leadUuid, User $owner, string $at): void
    {
        $suffix = Str::random(8);
        $integration = DB::table('integration_connections')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'provider' => 'META', 'name' => 'Synthetic '.$suffix, 'status' => 'ACTIVE']);
        $channel = DB::table('channel_accounts')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'integration_id' => $integration, 'channel_type' => 'WHATSAPP', 'provider_account_id' => 'stats-'.$suffix, 'display_name' => 'Synthetic']);
        DB::table('conversations')->insert(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'channel_account_id' => $channel, 'assigned_user_id' => $owner->id,
            'contact_id' => DB::table('leads')->where('tenant_id', $tenant->id)->where('public_id', $leadUuid)->value('contact_id'), 'first_inbound_at' => $at, 'last_activity_at' => $at]);
    }

    public function test_all_time_bounds_and_stage_or_project_conversations_never_cross_tenants(): void
    {
        // EVP-272: all_time has no date window and conversations now follow stage and project, so tenant B must stay out of every path.
        $tenant = Tenant::factory()->create();
        $admin = User::factory()->for($tenant)->create(['role_code' => RoleCode::TENANT_ADMIN->value]);
        $advisor = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $other = User::factory()->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $project = (string) Str::uuid();
        $projectId = DB::table('projects')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => $project, 'name' => 'Synthetic A', 'project_type' => 'LAND_DEVELOPMENT', 'status' => 'PRE_SALE', 'progress' => 0, 'total_units' => 1, 'city' => 'Salta', 'province' => 'Salta']);
        $otherProjectId = DB::table('projects')->insertGetId(['tenant_id' => $other->tenant_id, 'public_id' => (string) Str::uuid(), 'name' => 'Synthetic A', 'project_type' => 'LAND_DEVELOPMENT', 'status' => 'PRE_SALE', 'progress' => 0, 'total_units' => 1, 'city' => 'Salta', 'province' => 'Salta']);
        $new = $this->lead($tenant, $advisor, 'NEW', '2026-08-01 15:00:00');
        $won = $this->lead($tenant, $advisor, 'WON', '2026-09-01 15:00:00', '2026-09-02 15:00:00');
        $foreign = $this->lead($other->tenant, $other, 'NEW', '2020-01-01 15:00:00');
        foreach ([[$tenant->id, $new, $projectId], [$other->tenant_id, $foreign, $otherProjectId]] as [$tenantId, $uuid, $interestProject]) {
            DB::table('lead_interests')->insert(['public_id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'operation' => 'SALE', 'project_id' => $interestProject,
                'lead_id' => DB::table('leads')->where('tenant_id', $tenantId)->where('public_id', $uuid)->value('id')]);
        }
        $this->conversation($tenant, $new, $advisor, '2026-08-01 15:00:00');
        $this->conversation($tenant, $won, $advisor, '2026-09-01 15:00:00');
        $this->conversation($other->tenant, $foreign, $other, '2020-01-01 15:00:00');
        $this->actingAs($admin)->withHeaders(['X-Everprop-Tenant' => $tenant->public_id, 'Origin' => 'http://localhost:5173']);
        $base = '/api/v1/admin/commercial-statistics?';
        $this->getJson($base.'all_time=1')->assertOk()->assertJsonPath('data.from', '2026-08-01')->assertJsonPath('data.total.leads', 2)->assertJsonPath('data.total.conversations', 2);
        $this->getJson($base.'all_time=1&stage=NEW')->assertOk()->assertJsonPath('data.total.leads', 1)->assertJsonPath('data.total.conversations', 1);
        $this->getJson($base.'all_time=1&project_id='.$project)->assertOk()->assertJsonPath('data.from', '2026-08-01')->assertJsonPath('data.total.leads', 1)->assertJsonPath('data.total.conversations', 1);
        $this->getJson($base.'from=2020-01-01&to=2020-12-31&stage=NEW')->assertOk()->assertJsonPath('data.total.leads', 0)->assertJsonPath('data.total.conversations', 0);
    }

    public function test_cohort_period_closures_timezone_rates_and_tenant_boundaries(): void
    {
        $tenant = Tenant::factory()->create();
        $admin = User::factory()->for($tenant)->create(['role_code' => RoleCode::TENANT_ADMIN->value]);
        $advisor = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $other = User::factory()->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $this->lead($tenant, $advisor, 'WON', '2026-10-01 03:00:00', '2026-10-01 04:00:00');
        $this->lead($tenant, $advisor, 'LOST', '2026-10-01 10:00:00');
        $this->lead($tenant, $advisor, 'NEW', '2026-10-02 02:59:59');
        $this->lead($tenant, $advisor, 'NEW', '2026-10-02 03:00:00');
        $this->lead($tenant, $advisor, 'WON', '2026-09-01 10:00:00', '2026-10-01 12:00:00');
        $this->lead($tenant, $advisor, 'WON', '2026-09-01 10:00:00');
        $this->lead($other->tenant, $other, 'WON', '2026-10-01 10:00:00', '2026-10-01 11:00:00');
        $this->actingAs($admin)->withHeaders(['X-Everprop-Tenant' => $tenant->public_id, 'Origin' => 'http://localhost:5173']);
        $path = '/api/v1/admin/commercial-statistics?from=2026-10-01&to=2026-10-01';
        $this->getJson($path)->assertOk()->assertJsonPath('data.total.leads', 3)->assertJsonPath('data.total.won', 1)->assertJsonPath('data.total.active', 1)->assertJsonPath('data.total.lost', 1)->assertJsonPath('data.total.period_won', 2)->assertJsonPath('data.total.conversion', 33.33)->assertJsonPath('data.total.close_rate', 50)->assertJsonPath('data.total.undated_won', 1)->assertJsonPath('data.total.response_minutes', null)->assertJsonPath('data.series.0.leads', 3)->assertJsonPath('data.series.0.period_won', 2);
        $this->getJson($path.'&advisor='.$other->public_id)->assertNotFound();
        $this->getJson($path.'&tenant_id='.$other->tenant_id)->assertUnprocessable();
        $this->getJson('/api/v1/admin/commercial-statistics?from=2026-10-03&to=2026-10-01')->assertUnprocessable();
        $this->actingAs($advisor)->getJson($path)->assertForbidden();
    }

    public function test_empty_denominators_validation_and_stage_close_dates(): void
    {
        $tenant = Tenant::factory()->create();
        $admin = User::factory()->for($tenant)->create(['role_code' => RoleCode::TENANT_ADMIN->value]);
        $lead = $this->lead($tenant, $admin, 'NEW', '2026-10-01 10:00:00');
        $this->lead($tenant, $admin, 'WON', '2026-09-01 10:00:00');
        $this->lead($tenant, $admin, 'LOST', '2026-09-01 10:00:00');
        $this->actingAs($admin)->withHeaders(['X-Everprop-Tenant' => $tenant->public_id, 'Origin' => 'http://localhost:5173']);
        $this->getJson('/api/v1/admin/commercial-statistics?from=2020-01-01&to=2020-01-01')->assertOk()
            ->assertJsonPath('data.total.conversion', null)->assertJsonPath('data.total.close_rate', null)->assertJsonPath('data.total.resolution_minutes', null);
        $this->getJson('/api/v1/admin/commercial-statistics?from=2020-01-01&to=2026-01-01')->assertUnprocessable();
        $this->getJson('/api/v1/admin/commercial-statistics?from=not-a-date&to=2026-01-01')->assertUnprocessable();
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'WON'])->assertOk();
        $row = DB::table('leads')->where('tenant_id', $tenant->id)->where('public_id', $lead)->first();
        $this->assertNotNull($row->won_at);
        $this->assertNull($row->lost_at);
        $created = $this->postJson('/api/v1/admin/leads', ['phone' => '11 5555-0101', 'name' => 'Synthetic closed', 'stage' => 'WON'])->assertCreated();
        $this->assertNotNull(DB::table('leads')->where('tenant_id', $tenant->id)->where('title', 'Interés: Synthetic closed')->value('won_at'));
        $this->travel(1)->hours();
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'WON', 'notes' => 'Same stage'])->assertOk();
        $this->assertSame($row->won_at, DB::table('leads')->where('tenant_id', $tenant->id)->where('public_id', $lead)->value('won_at'));
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'LOST', 'lost_reason' => 'COMPETITOR'])->assertOk(); // EVP-235: a discard carries its reason
        $row = DB::table('leads')->where('tenant_id', $tenant->id)->where('public_id', $lead)->first();
        $this->assertNull($row->won_at);
        $this->assertNotNull($row->lost_at);
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'NEW'])->assertOk();
        $row = DB::table('leads')->where('tenant_id', $tenant->id)->where('public_id', $lead)->first();
        $this->assertNull($row->won_at);
        $this->assertNull($row->lost_at);
        $this->assertSame(1, $row->is_open);
    }

    public function test_human_response_weighted_average_and_current_resolution_exclude_bots_pending_and_reopened(): void
    {
        $tenant = Tenant::factory()->create();
        $admin = User::factory()->for($tenant)->create(['role_code' => RoleCode::TENANT_ADMIN->value]);
        $advisor = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $integration = DB::table('integration_connections')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'provider' => 'META', 'name' => 'Synthetic', 'status' => 'ACTIVE']);
        $channel = DB::table('channel_accounts')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'integration_id' => $integration, 'channel_type' => 'WHATSAPP', 'provider_account_id' => 'stats', 'display_name' => 'Synthetic']);
        foreach ([[$admin, 10, true], [$advisor, 30, true], [$advisor, 50, false], [$advisor, null, false]] as [$owner, $minutes, $resolved]) {
            $uuid = $this->lead($tenant, $owner, 'NEW', '2026-10-01 10:00:00');
            $lead = DB::table('leads')->where('tenant_id', $tenant->id)->where('public_id', $uuid)->first();
            $conversation = DB::table('conversations')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'contact_id' => $lead->contact_id, 'channel_account_id' => $channel, 'assigned_user_id' => $owner->id, 'first_inbound_at' => '2026-10-01 10:00:00', 'last_activity_at' => '2026-10-01 12:00:00', 'status' => $resolved ? 'RESOLVED' : 'OPEN', 'closed_at' => $resolved ? '2026-10-01 12:00:00' : null]);
            foreach ([['BOT', 'SENT', '10:01:00'], ['USER', 'FAILED', '10:02:00'], ['USER', 'QUEUED', '10:03:00'], ['USER', 'SENT', '09:59:00'], ['USER', 'DELIVERED', $minutes === null ? null : '10:'.$minutes.':00']] as $sequence => [$sender, $status, $time]) {
                if ($time === null) {
                    continue;
                }
                DB::table('messages')->insert(['tenant_id' => $tenant->id, 'conversation_id' => $conversation, 'channel_account_id' => $channel, 'sequence' => $sequence + 1, 'direction' => 'OUTBOUND', 'sender_type' => $sender, 'message_type' => 'TEXT', 'delivery_status' => $status, 'occurred_at' => '2026-10-01 '.$time, 'sent_at' => $time === '10:10:00' ? '2026-10-01 10:20:00' : null]);
            }
        }
        $this->actingAs($admin)->withHeaders(['X-Everprop-Tenant' => $tenant->public_id, 'Origin' => 'http://localhost:5173']);
        $path = '/api/v1/admin/commercial-statistics?from=2026-10-01&to=2026-10-01';
        $this->getJson($path)->assertOk()->assertJsonPath('data.total.conversations', 4)->assertJsonPath('data.total.answered', 3)->assertJsonPath('data.total.response_minutes', 33.33)->assertJsonPath('data.total.resolved', 2)->assertJsonPath('data.total.resolution_minutes', 120);
        $this->getJson($path.'&advisor='.$advisor->public_id)->assertOk()->assertJsonPath('data.total.conversations', 3)->assertJsonPath('data.total.response_minutes', 40);
    }

    public function test_all_time_ignores_conversations_without_an_inbound_message_in_any_tenant(): void
    {
        // EVP-334: an advisor-started WhatsApp has no first_inbound_at; resolved, it produced negative resolution times.
        $this->travelTo('2026-12-20 12:00:00');
        $tenant = Tenant::factory()->create();
        $admin = User::factory()->for($tenant)->create(['role_code' => RoleCode::TENANT_ADMIN->value]);
        $other = User::factory()->create(['role_code' => RoleCode::TENANT_ADMIN->value]);
        foreach ([[$tenant, $admin], [$other->tenant, $other]] as [$owner, $user]) {
            $lead = DB::table('leads')->where('tenant_id', $owner->id)->where('public_id', $this->lead($owner, $user, 'NEW', '2026-10-01 10:00:00'))->first();
            $integration = DB::table('integration_connections')->insertGetId(['tenant_id' => $owner->id, 'public_id' => (string) Str::uuid(), 'provider' => 'META', 'name' => 'Synthetic', 'status' => 'ACTIVE']);
            $channel = DB::table('channel_accounts')->insertGetId(['tenant_id' => $owner->id, 'public_id' => (string) Str::uuid(), 'integration_id' => $integration, 'channel_type' => 'WHATSAPP', 'provider_account_id' => 'stats-'.Str::random(8), 'display_name' => 'Synthetic']);
            foreach (['2026-10-01 10:00:00', null] as $inbound) {
                $conversation = DB::table('conversations')->insertGetId(['tenant_id' => $owner->id, 'public_id' => (string) Str::uuid(), 'contact_id' => $lead->contact_id,
                    'channel_account_id' => $channel, 'assigned_user_id' => $user->id, 'first_inbound_at' => $inbound, 'status' => 'RESOLVED',
                    'closed_at' => '2026-10-01 11:00:00', 'last_activity_at' => '2026-10-01 11:00:00']);
                DB::table('messages')->insert(['tenant_id' => $owner->id, 'conversation_id' => $conversation, 'channel_account_id' => $channel, 'sequence' => 1,
                    'direction' => 'OUTBOUND', 'sender_type' => 'USER', 'message_type' => 'TEXT', 'delivery_status' => 'SENT', 'occurred_at' => '2026-10-01 10:30:00']);
            }
        }
        $this->actingAs($admin)->withHeaders(['X-Everprop-Tenant' => $tenant->public_id, 'Origin' => 'http://localhost:5173']);
        foreach (['all_time=1', 'from=2026-10-01&to=2026-10-31'] as $query) {
            $this->getJson('/api/v1/admin/commercial-statistics?'.$query)->assertOk()
                ->assertJsonPath('data.total.conversations', 1)->assertJsonPath('data.total.answered', 1)->assertJsonPath('data.total.response_minutes', 30)
                ->assertJsonPath('data.total.resolved', 1)->assertJsonPath('data.total.resolution_minutes', 60);
        }
    }

    public function test_in_portfolio_counts_cohort_leads_with_live_protection_without_crossing_tenants(): void
    {
        // EVP-334: the KPI read a leads.in_portfolio column that never existed; protection lives in lead_portfolios.
        $this->travelTo('2026-10-20 12:00:00');
        $tenant = Tenant::factory()->create();
        $admin = User::factory()->for($tenant)->create(['role_code' => RoleCode::TENANT_ADMIN->value]);
        $advisor = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $other = User::factory()->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $protect = function (Tenant $owner, User $user, string $created, string $expires, ?string $removed = null): void {
            DB::table('lead_portfolios')->insert(['tenant_id' => $owner->id, 'owner_user_id' => $user->id,
                'lead_id' => DB::table('leads')->where('tenant_id', $owner->id)->where('public_id', $this->lead($owner, $user, 'NEW', $created))->value('id'),
                'added_at' => '2026-10-02 10:00:00', 'expires_at' => $expires, 'last_follow_up_at' => '2026-10-02 10:00:00', 'removed_at' => $removed, 'created_at' => '2026-10-02 10:00:00']);
        };
        $protect($tenant, $advisor, '2026-10-01 10:00:00', '2026-11-01 10:00:00');
        $protect($tenant, $admin, '2026-10-01 10:00:00', '2026-11-01 10:00:00');
        $protect($tenant, $advisor, '2026-10-01 10:00:00', '2026-10-10 10:00:00');
        $protect($tenant, $advisor, '2026-10-01 10:00:00', '2026-11-01 10:00:00', '2026-10-05 10:00:00');
        $protect($tenant, $advisor, '2026-09-01 10:00:00', '2026-11-01 10:00:00');
        $this->lead($tenant, $advisor, 'NEW', '2026-10-01 10:00:00');
        $protect($other->tenant, $other, '2026-10-01 10:00:00', '2026-11-01 10:00:00');

        $this->actingAs($admin)->withHeaders(['X-Everprop-Tenant' => $tenant->public_id, 'Origin' => 'http://localhost:5173']);
        $path = '/api/v1/admin/commercial-statistics?from=2026-10-01&to=2026-10-31';
        $this->getJson($path)->assertOk()->assertJsonPath('data.total.leads', 5)->assertJsonPath('data.total.in_portfolio', 2);
        $this->getJson($path.'&advisor='.$advisor->public_id)->assertOk()->assertJsonPath('data.total.leads', 4)->assertJsonPath('data.total.in_portfolio', 1);
        $this->getJson('/api/v1/admin/commercial-statistics?all_time=1')->assertOk()->assertJsonPath('data.total.in_portfolio', 3);
    }

    public function test_low_privilege_roles_are_denied_and_archived_advisors_keep_their_attribution(): void
    {
        $tenant = Tenant::factory()->create();
        $manager = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_MANAGER->value]);
        $advisor = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value, 'deleted_at' => now(), 'display_name' => 'Archived advisor']);
        $this->lead($tenant, $advisor, 'NEW', '2026-10-01 10:00:00');
        $path = '/api/v1/admin/commercial-statistics?from=2026-10-01&to=2026-10-01';
        $this->actingAs($manager)->withHeaders(['X-Everprop-Tenant' => $tenant->public_id, 'Origin' => 'http://localhost:5173']);
        $this->getJson($path.'&advisor='.$advisor->public_id)->assertOk()->assertJsonPath('data.advisors.0.name', 'Archived advisor (dado de baja)')->assertJsonPath('data.total.leads', 1);
        foreach ([RoleCode::ROTATOR, RoleCode::READ_ONLY, RoleCode::SALES_ADVISOR] as $role) {
            $user = User::factory()->for($tenant)->create(['role_code' => $role->value]);
            $this->actingAs($user)->getJson($path)->assertForbidden();
        }
    }

    public function test_project_filter_combines_with_advisor_and_period_without_crossing_tenants_or_double_counting(): void
    {
        $tenant = Tenant::factory()->create();
        $admin = User::factory()->for($tenant)->create(['role_code' => RoleCode::TENANT_ADMIN->value]);
        $advisor = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $otherAdvisor = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $otherTenant = Tenant::factory()->create();
        $projects = [];
        foreach ([[$tenant, null], [$tenant, null], [$tenant, now()], [$otherTenant, null]] as $index => [$owner, $deletedAt]) {
            $uuid = (string) Str::uuid();
            $id = DB::table('projects')->insertGetId(['tenant_id' => $owner->id, 'public_id' => $uuid, 'name' => 'Project '.$index,
                'project_type' => 'BUILDING', 'status' => 'PLANNING', 'progress' => 0, 'total_units' => 2, 'city' => 'Salta', 'province' => 'Salta',
                'deleted_at' => $deletedAt]);
            $projects[] = ['id' => $id, 'uuid' => $uuid, 'tenant' => $owner];
        }
        $target = $this->lead($tenant, $advisor, 'NEW', '2026-10-01 10:00:00');
        $this->lead($tenant, $otherAdvisor, 'NEW', '2026-10-01 11:00:00');
        $this->lead($tenant, $advisor, 'NEW', '2026-09-01 10:00:00');
        $leadId = DB::table('leads')->where('tenant_id', $tenant->id)->where('public_id', $target)->value('id');
        foreach ([0, 0] as $index) {
            $propertyId = DB::table('properties')->insertGetId(['tenant_id' => $tenant->id, 'project_id' => $projects[$index]['id'],
                'public_id' => (string) Str::uuid(), 'title' => 'Unit', 'operation' => 'SALE', 'category' => 'HOUSE',
                'status' => 'AVAILABLE', 'city' => 'Salta', 'province' => 'Salta']);
            DB::table('lead_properties')->insert(['tenant_id' => $tenant->id, 'lead_id' => $leadId, 'property_id' => $propertyId]);
        }
        $integration = DB::table('integration_connections')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'provider' => 'META', 'name' => 'Synthetic', 'status' => 'ACTIVE']);
        $channel = DB::table('channel_accounts')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'integration_id' => $integration, 'channel_type' => 'WHATSAPP', 'provider_account_id' => 'stats-project', 'display_name' => 'Synthetic']);
        DB::table('conversations')->insert(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(),
            'contact_id' => DB::table('leads')->where('id', $leadId)->value('contact_id'), 'channel_account_id' => $channel,
            'assigned_user_id' => $advisor->id, 'first_inbound_at' => '2026-10-01 10:00:00', 'last_activity_at' => '2026-10-01 10:00:00']);
        $this->actingAs($admin)->withHeaders(['X-Everprop-Tenant' => $tenant->public_id, 'Origin' => 'http://localhost:5173']);
        $path = '/api/v1/admin/commercial-statistics?from=2026-10-01&to=2026-10-01';
        $this->getJson($path)->assertOk()->assertJsonPath('data.total.leads', 2)->assertJsonPath('data.total.in_portfolio', 0)->assertJsonCount(2, 'data.project_options');
        $this->getJson($path.'&project_id='.$projects[0]['uuid'])->assertOk()->assertJsonPath('data.total.leads', 1)->assertJsonPath('data.total.conversations', 1)->assertJsonPath('data.series.0.leads', 1);
        $this->getJson($path.'&project_id='.$projects[0]['uuid'].'&advisor='.$otherAdvisor->public_id)->assertOk()->assertJsonPath('data.total.leads', 0);
        $this->getJson($path.'&project_id='.$projects[1]['uuid'])->assertOk()->assertJsonPath('data.total.leads', 0)->assertJsonPath('data.total.conversations', 0);
        $this->getJson($path.'&project_id='.$projects[2]['uuid'])->assertNotFound();
        $this->getJson($path.'&project_id='.$projects[3]['uuid'])->assertNotFound();
        $this->getJson($path.'&project_id=invalid')->assertUnprocessable();
    }

    public function test_multiple_projects_and_unassigned_project_filter_share_a_tenant_scoped_lead_cohort(): void
    {
        $tenant = Tenant::factory()->create();
        $admin = User::factory()->for($tenant)->create(['role_code' => RoleCode::TENANT_ADMIN->value]);
        $advisor = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $otherTenant = Tenant::factory()->create();
        $foreignAdvisor = User::factory()->for($otherTenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $projects = [];
        foreach ([$tenant, $tenant, $tenant, $otherTenant] as $index => $owner) {
            $uuid = (string) Str::uuid();
            $id = DB::table('projects')->insertGetId(['tenant_id' => $owner->id, 'public_id' => $uuid, 'name' => 'Synthetic '.$index,
                'project_type' => 'BUILDING', 'status' => 'PLANNING', 'progress' => 0, 'total_units' => 2, 'city' => 'Salta', 'province' => 'Salta']);
            $projects[] = ['id' => $id, 'uuid' => $uuid];
        }
        $date = '2026-10-01 10:00:00';
        $both = $this->lead($tenant, $advisor, 'NEW', $date);
        $onlySecond = $this->lead($tenant, $admin, 'CONTACTED', $date);
        $neither = $this->lead($tenant, $advisor, 'NEW', $date);
        $onlyThird = $this->lead($tenant, $advisor, 'NEW', $date);
        $onlySecondOld = $this->lead($tenant, $advisor, 'NEW', '2026-09-01 10:00:00');
        $foreign = $this->lead($otherTenant, $foreignAdvisor, 'NEW', $date);
        $propertyId = DB::table('properties')->insertGetId(['tenant_id' => $tenant->id, 'project_id' => $projects[0]['id'],
            'public_id' => (string) Str::uuid(), 'title' => 'Synthetic unit', 'operation' => 'SALE', 'category' => 'HOUSE',
            'status' => 'AVAILABLE', 'city' => 'Salta', 'province' => 'Salta']);
        $bothId = DB::table('leads')->where('tenant_id', $tenant->id)->where('public_id', $both)->value('id');
        DB::table('lead_properties')->insert(['tenant_id' => $tenant->id, 'lead_id' => $bothId, 'property_id' => $propertyId, 'status' => 'CONVERTED']);
        $neitherId = DB::table('leads')->where('tenant_id', $tenant->id)->where('public_id', $neither)->value('id');
        DB::table('lead_properties')->insert(['tenant_id' => $tenant->id, 'lead_id' => $neitherId, 'property_id' => $propertyId,
            'metadata_json' => json_encode(['source' => 'lead_interest'], JSON_THROW_ON_ERROR)]);
        foreach ([
            [$tenant, $both, 1, null], [$tenant, $onlySecond, 1, null], [$tenant, $onlySecondOld, 1, null],
            [$tenant, $neither, 0, now()], [$tenant, $neither, 2, null], [$tenant, $onlyThird, 2, null], [$otherTenant, $foreign, 3, null],
        ] as [$owner, $lead, $project, $deletedAt]) {
            DB::table('lead_interests')->insert(['public_id' => (string) Str::uuid(), 'tenant_id' => $owner->id, 'operation' => 'SALE',
                'project_id' => $projects[$project]['id'], 'lead_id' => DB::table('leads')->where('tenant_id', $owner->id)->where('public_id', $lead)->value('id'),
                'property_id' => $lead === $neither && $project === 0 ? $propertyId : null,
                'status' => $lead === $neither && $project === 2 ? 'DISCARDED' : 'ACTIVE',
                'deleted_at' => $deletedAt]);
        }
        (new LeadInterests)->syncUnitLink($tenant->id, (int) $neitherId, (int) $propertyId, $admin->id);
        $this->assertDatabaseHas('lead_properties', ['tenant_id' => $tenant->id, 'lead_id' => $neitherId, 'property_id' => $propertyId, 'status' => 'DISCARDED']);
        $this->conversation($tenant, $both, $advisor, $date);
        $this->conversation($tenant, $onlySecond, $admin, $date);
        $this->conversation($tenant, $neither, $advisor, $date);
        $this->conversation($tenant, $onlyThird, $advisor, $date);
        $this->conversation($otherTenant, $foreign, $foreignAdvisor, $date);

        $this->actingAs($admin)->withHeaders(['X-Everprop-Tenant' => $tenant->public_id, 'Origin' => 'http://localhost:5173']);
        $path = '/api/v1/admin/commercial-statistics?from=2026-10-01&to=2026-10-01';
        $single = '&project_ids[]='.$projects[0]['uuid'];
        $multiple = $single.'&project_ids[]='.$projects[1]['uuid'];
        $this->getJson($path.$single)->assertOk()->assertJsonPath('data.total.leads', 1)->assertJsonPath('data.total.conversations', 1);
        $this->getJson($path.'&project_id='.$projects[2]['uuid'])->assertOk()->assertJsonPath('data.total.leads', 1)->assertJsonPath('data.total.conversations', 1);
        $this->getJson($path.$multiple)->assertOk()
            ->assertJsonPath('data.total.leads', 2)->assertJsonPath('data.series.0.leads', 2)
            ->assertJsonPath('data.current.total_leads', 3)->assertJsonPath('data.total.conversations', 2);
        $this->getJson($path.$multiple.'&advisor='.$advisor->public_id.'&stage=NEW')->assertOk()
            ->assertJsonPath('data.total.leads', 1)->assertJsonPath('data.current.total_leads', 2)->assertJsonPath('data.total.conversations', 1);
        $this->getJson($path.'&without_project=1')->assertOk()
            ->assertJsonPath('data.total.leads', 1)->assertJsonPath('data.current.total_leads', 1)->assertJsonPath('data.total.conversations', 1);
        $this->getJson($path.$multiple.'&without_project=1')->assertOk()->assertJsonPath('data.total.leads', 3)->assertJsonPath('data.total.conversations', 3);
        $this->getJson($path.$single.'&project_id='.$projects[1]['uuid'])->assertOk()->assertJsonPath('data.total.leads', 2);
        $this->getJson($path.$single.'&project_ids[]='.$projects[3]['uuid'])->assertNotFound();
        $this->getJson($path.$single.'&project_ids[]='.(string) Str::uuid())->assertNotFound();
        $this->getJson($path.str_repeat($single, 51))->assertUnprocessable();
        $this->getJson($path.'&project_ids[invalid]='.$projects[0]['uuid'])->assertUnprocessable();
        $this->getJson($path.'&project_ids[]=invalid')->assertUnprocessable();
        $this->actingAs($advisor)->getJson($path.$multiple)->assertForbidden();
    }

    public function test_all_time_stage_filter_and_current_portfolio_snapshot_respect_tenant_boundaries(): void
    {
        $tenant = Tenant::factory()->create();
        $admin = User::factory()->for($tenant)->create(['role_code' => RoleCode::TENANT_ADMIN->value]);
        $advisor = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $otherTenant = Tenant::factory()->create();
        $otherUser = User::factory()->for($otherTenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);

        $projectUuid = (string) Str::uuid();
        $projectId = DB::table('projects')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => $projectUuid, 'name' => 'La Arbolada',
            'project_type' => 'LAND_DEVELOPMENT', 'status' => 'PRE_SALE', 'progress' => 10, 'total_units' => 10, 'city' => 'Salta', 'province' => 'Salta']);
        $propertyId = DB::table('properties')->insertGetId(['tenant_id' => $tenant->id, 'project_id' => $projectId,
            'public_id' => (string) Str::uuid(), 'title' => 'Lote 1', 'operation' => 'SALE', 'category' => 'LOT',
            'status' => 'AVAILABLE', 'city' => 'Salta', 'province' => 'Salta']);

        $otherProjectId = DB::table('projects')->insertGetId(['tenant_id' => $otherTenant->id, 'public_id' => (string) Str::uuid(), 'name' => 'Other Project',
            'project_type' => 'BUILDING', 'status' => 'PLANNING', 'progress' => 0, 'total_units' => 1, 'city' => 'Salta', 'province' => 'Salta']);
        $otherPropertyId = DB::table('properties')->insertGetId(['tenant_id' => $otherTenant->id, 'project_id' => $otherProjectId,
            'public_id' => (string) Str::uuid(), 'title' => 'Unit X', 'operation' => 'SALE', 'category' => 'HOUSE',
            'status' => 'AVAILABLE', 'city' => 'Salta', 'province' => 'Salta']);

        $octNewUuid = $this->lead($tenant, $advisor, 'NEW', '2026-10-01 10:00:00');
        $sepContactedUuid = $this->lead($tenant, $advisor, 'CONTACTED', '2026-09-01 10:00:00');
        $sepWonUuid = $this->lead($tenant, $advisor, 'WON', '2026-09-01 12:00:00', '2026-09-15 12:00:00');
        $otherTenantLeadUuid = $this->lead($otherTenant, $otherUser, 'NEW', '2026-10-01 10:00:00');

        foreach ([$octNewUuid, $sepContactedUuid, $sepWonUuid] as $leadUuid) {
            $id = DB::table('leads')->where('tenant_id', $tenant->id)->where('public_id', $leadUuid)->value('id');
            DB::table('lead_properties')->insert(['tenant_id' => $tenant->id, 'lead_id' => $id, 'property_id' => $propertyId]);
        }
        $otherLeadId = DB::table('leads')->where('tenant_id', $otherTenant->id)->where('public_id', $otherTenantLeadUuid)->value('id');
        DB::table('lead_properties')->insert(['tenant_id' => $otherTenant->id, 'lead_id' => $otherLeadId, 'property_id' => $otherPropertyId]);

        $octNewId = DB::table('leads')->where('tenant_id', $tenant->id)->where('public_id', $octNewUuid)->value('id');
        $sepContactedId = DB::table('leads')->where('tenant_id', $tenant->id)->where('public_id', $sepContactedUuid)->value('id');
        DB::table('lead_follow_ups')->insert([
            ['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'lead_id' => $octNewId, 'user_id' => $advisor->id, 'type' => 'call', 'occurred_at' => '2026-10-01 11:00:00', 'summary' => 'Llamada', 'result' => 'Interesado'],
            ['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'lead_id' => $sepContactedId, 'user_id' => $advisor->id, 'type' => 'note', 'occurred_at' => '2026-09-02 11:00:00', 'summary' => 'Nota interna', 'result' => 'Solo nota'],
        ]);
        DB::table('pipeline_stages')->insert(['tenant_id' => $otherTenant->id, 'code' => 'CUSTOM_OTHER', 'name' => 'Custom', 'category' => 'OPEN', 'position' => 99]);
        // EVP-272: a lead tied to the project only through an active interest (EVP-178) counts like a linked property; a deleted interest does not.
        $interestUuid = $this->lead($tenant, $advisor, 'CONTACTED', '2026-08-01 10:00:00');
        $deletedInterestUuid = $this->lead($tenant, $advisor, 'CONTACTED', '2026-08-01 11:00:00');
        foreach ([[$interestUuid, null], [$deletedInterestUuid, now()]] as [$leadUuid, $deletedAt]) {
            DB::table('lead_interests')->insert(['public_id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'operation' => 'SALE', 'project_id' => $projectId,
                'lead_id' => DB::table('leads')->where('tenant_id', $tenant->id)->where('public_id', $leadUuid)->value('id'), 'deleted_at' => $deletedAt]);
        }

        $this->actingAs($admin)->withHeaders(['X-Everprop-Tenant' => $tenant->public_id, 'Origin' => 'http://localhost:5173']);

        $octUrl = '/api/v1/admin/commercial-statistics?from=2026-10-01&to=2026-10-01&project_id='.$projectUuid;
        $this->getJson($octUrl)->assertOk()
            ->assertJsonPath('data.all_time', false)
            ->assertJsonPath('data.total.leads', 1)
            ->assertJsonPath('data.advisors.0.current_active', 3)
            ->assertJsonPath('data.current.total_leads', 4)
            ->assertJsonPath('data.current.active', 3)
            ->assertJsonPath('data.current.active_contacted', 1)
            ->assertJsonPath('data.current.won', 1)
            ->assertJsonPath('data.current.lost', 0)
            ->assertJsonPath('data.current.by_advisor.0.active', 3)
            ->assertJsonPath('data.current.by_advisor.0.active_contacted', 1)
            ->assertJsonCount(3, 'data.stage_options');

        $this->getJson($octUrl.'&stage=CONTACTED')->assertOk()
            ->assertJsonPath('data.total.leads', 0)
            ->assertJsonPath('data.current.total_leads', 2)
            ->assertJsonPath('data.current.active', 2)
            ->assertJsonPath('data.current.active_contacted', 0);

        $this->getJson('/api/v1/admin/commercial-statistics?all_time=1&project_id='.$projectUuid)->assertOk()
            ->assertJsonPath('data.all_time', true)
            ->assertJsonPath('data.from', '2026-08-01')
            ->assertJsonPath('data.total.leads', 4)
            ->assertJsonPath('data.total.active', 3)
            ->assertJsonPath('data.total.won', 1)
            ->assertJsonPath('data.total.period_won', 1);

        $this->getJson($octUrl.'&stage=CUSTOM_OTHER')->assertNotFound();
        $this->getJson('/api/v1/admin/commercial-statistics?project_id='.$projectUuid)->assertUnprocessable();
        $this->getJson('/api/v1/admin/commercial-statistics?from=2020-01-01&to=2026-01-01')->assertUnprocessable();
    }
}
