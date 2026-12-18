<?php

namespace Tests\Feature\CRM;

use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PortfolioTest extends TestCase
{
    use DatabaseTransactions;

    public function test_add_is_idempotent_uses_last_follow_up_and_exposes_badge_and_list(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 9)->setTime(15, 0));
        [$tenant, $user, $leadId, $uuid] = $this->fixture();
        $this->signIn($tenant, $user);
        $this->getJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertOk()->assertJsonPath('data.eligibility.missing', 2);
        $this->postJson("/api/v1/admin/leads/{$uuid}/portfolio", ['tenant_id' => $tenant->id])->assertUnprocessable()->assertJsonValidationErrors('tenant_id');
        $this->postJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertStatus(422)->assertJsonPath('error.code', 'NOT_ELIGIBLE');
        $this->followUp($tenant->id, $leadId, $user->id, now()->subDay());
        $this->followUp($tenant->id, $leadId, $user->id, now()->subHours(2));
        $added = $this->postJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertCreated()->assertJsonPath('data.holder.id', $user->public_id)->assertJsonPath('data.status', 'ACTIVE');
        $expires = $added->json('data.expires_at');
        $this->postJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertOk()->assertJsonPath('data.expires_at', $expires);
        $this->getJson('/api/v1/admin/portfolio')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.totals.active', 1)->assertJsonPath('meta.by_advisor', null);
        $this->getJson('/api/v1/admin/leads?in_portfolio=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.portfolio.holder_id', $user->public_id);
        $this->getJson("/api/v1/admin/leads/{$uuid}")->assertOk()->assertJsonPath('data.portfolio.status', 'ACTIVE');
    }

    public function test_entry_projects_come_from_active_interests_and_skip_deleted_projects(): void
    {
        // EVP-272: main's EVP-241 test adapted to develop, where projects come from lead_interests (EVP-178).
        [$tenant, $user, $leadId, $uuid] = $this->fixture();
        $this->followUp($tenant->id, $leadId, $user->id, now()->subDay());
        $this->followUp($tenant->id, $leadId, $user->id, now()->subHour());
        $this->signIn($tenant, $user);
        $this->postJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertCreated()->assertJsonPath('data.projects', []);
        $project = (string) Str::uuid();
        foreach ([[$project, 'La Arbolada', null, null], [(string) Str::uuid(), 'Borrado', now(), null], [(string) Str::uuid(), 'Interés borrado', null, now()]] as [$public, $name, $deletedAt, $interestDeletedAt]) {
            $projectId = $this->project($tenant->id, $public, $name, $deletedAt);
            DB::table('lead_interests')->insert(['public_id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'lead_id' => $leadId, 'project_id' => $projectId, 'operation' => 'SALE', 'deleted_at' => $interestDeletedAt]);
        }
        // Another tenant's project with the same name never shows up, and the schema rejects a cross-tenant interest.
        [$other, , $otherLead] = $this->fixture();
        $otherProject = $this->project($other->id, (string) Str::uuid(), 'La Arbolada', null);
        DB::table('lead_interests')->insert(['public_id' => (string) Str::uuid(), 'tenant_id' => $other->id, 'lead_id' => $otherLead, 'project_id' => $otherProject, 'operation' => 'SALE']);
        $this->getJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertOk()
            ->assertJsonPath('data.entry.projects', [['id' => $project, 'name' => 'La Arbolada']]);
        try {
            DB::transaction(fn () => DB::table('lead_interests')->insert(['public_id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'lead_id' => $leadId, 'project_id' => $otherProject, 'operation' => 'SALE']));
            $this->fail('A lead_interests row pointing at another tenant\'s project must be rejected.');
        } catch (QueryException $e) {
            $this->assertSame('23000', $e->getCode());
        }
    }

    public function test_no_follow_up_stage_change_assignment_or_scheduled_job_adds_an_eligible_lead(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 9)->setTime(15, 0));
        [$tenant, $advisor, $leadId, $uuid] = $this->fixture();
        DB::table('pipeline_stages')->insert(['tenant_id' => $tenant->id, 'code' => 'NEGOTIATION', 'name' => 'Negociación', 'category' => 'OPEN', 'position' => 2]);
        $manager = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_MANAGER->value]);
        $newOwner = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $this->signIn($tenant, $advisor);
        foreach ([2, 1] as $hoursAgo) {
            $this->postJson("/api/v1/admin/leads/{$uuid}/follow-ups", ['type' => 'whatsapp', 'occurred_at' => now()->subHours($hoursAgo)->toISOString(), 'summary' => 'Intento', 'result' => 'Sin respuesta'])->assertCreated();
        }
        $this->putJson("/api/v1/admin/leads/{$uuid}", ['stage' => 'NEGOTIATION'])->assertOk();
        $this->actingAs($manager)->putJson("/api/v1/admin/leads/{$uuid}", ['agent_id' => $newOwner->public_id])->assertOk();
        $this->artisan('everprop:portfolio:alerts')->assertSuccessful();
        $this->artisan('everprop:leads:follow-up-alerts')->assertSuccessful();

        $this->actingAs($newOwner)->getJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertOk()
            ->assertJsonPath('data.entry', null)->assertJsonPath('data.eligibility.eligible', true)->assertJsonPath('data.can_add', true);
        self::assertSame(0, DB::table('lead_portfolios')->where('tenant_id', $tenant->id)->count());
        $this->postJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertCreated();
        self::assertSame(1, DB::table('lead_portfolios')->where('tenant_id', $tenant->id)->where('lead_id', $leadId)->count());
    }

    public function test_project_filter_is_resolved_on_the_server_with_totals_scope_and_tenant_isolation(): void
    {
        [$tenant, $ana, $arbolada, $arboladaUuid] = $this->fixture();
        $bruno = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $manager = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_MANAGER->value]);
        [$verde, $verdeUuid] = $this->lead($tenant->id, $bruno->id);
        [$none, $noneUuid] = $this->lead($tenant->id, $ana->id);
        [$dropped, $droppedUuid] = $this->lead($tenant->id, $bruno->id);
        foreach ([[$arbolada, $ana], [$verde, $bruno], [$none, $ana], [$dropped, $bruno]] as [$lead, $owner]) {
            $this->portfolio($tenant->id, $lead, $owner->id);
        }
        [$projectA, $projectB, $projectC, $gone] = array_map(fn () => (string) Str::uuid(), range(1, 4));
        $a = $this->project($tenant->id, $projectA, 'La Arbolada', null);
        $b = $this->project($tenant->id, $projectB, 'Valle Verde', null);
        $c = $this->project($tenant->id, $projectC, 'San Pablo', null);
        $deleted = $this->project($tenant->id, $gone, 'Borrado', now());
        $this->interest($tenant->id, $arbolada, $a);
        $this->interest($tenant->id, $arbolada, $b);
        $this->unit($tenant->id, $verde, $b); // a linked unit counts as much as an interest
        // None of these is a live project of interest: discarded sheet, discarded unit, deleted project.
        $this->interest($tenant->id, $dropped, $c, 'DISCARDED');
        $this->unit($tenant->id, $dropped, $c, 'DISCARDED');
        $this->interest($tenant->id, $dropped, $deleted);
        // Same project name in another tenant.
        [$foreign, $foreignUser, $foreignLead] = $this->fixture();
        $foreignProject = (string) Str::uuid();
        $this->interest($foreign->id, $foreignLead, $this->project($foreign->id, $foreignProject, 'La Arbolada', null));
        $this->portfolio($foreign->id, $foreignLead, $foreignUser->id);

        $this->signIn($tenant, $manager);
        $list = function (array $query) {
            $response = $this->getJson('/api/v1/admin/portfolio?'.http_build_query($query))->assertOk();
            $ids = $response->json('data.*.lead_id');
            sort($ids);
            $totals = $response->json('meta.totals');
            self::assertSame(count($ids), $totals['active'] + $totals['expiring'], 'totals follow the filter');

            return [$ids, $response];
        };
        $sorted = function (string ...$ids): array {
            sort($ids);

            return $ids;
        };
        [$ids, $all] = $list([]);
        self::assertSame($sorted($arboladaUuid, $verdeUuid, $noneUuid, $droppedUuid), $ids);
        self::assertSame(['La Arbolada', 'Valle Verde'], $all->json('meta.projects.*.name'));
        self::assertSame([$projectA, $projectB], $all->json('meta.projects.*.id'));
        self::assertSame([['id' => $projectB, 'name' => 'Valle Verde']], array_column($all->json('data'), 'projects', 'lead_id')[$verdeUuid]);

        self::assertSame([$arboladaUuid], $list(['project_id' => [$projectA]])[0]);
        [$ids, $verdeList] = $list(['project_id' => [$projectB]]);
        self::assertSame($sorted($arboladaUuid, $verdeUuid), $ids);
        self::assertSame([1, 1], array_column($verdeList->json('meta.by_advisor'), 'active'));
        self::assertSame(['La Arbolada', 'Valle Verde'], $verdeList->json('meta.projects.*.name'), 'options survive the filter');
        self::assertSame($sorted($arboladaUuid, $verdeUuid), $list(['project_id' => [$projectA, $projectB]])[0], 'OR, no duplicates');
        self::assertSame($sorted($noneUuid, $droppedUuid), $list(['without_project' => 1])[0]);
        self::assertSame($sorted($arboladaUuid, $noneUuid, $droppedUuid), $list(['project_id' => [$projectA], 'without_project' => 1])[0]);
        self::assertSame([$verdeUuid], $list(['project_id' => [$projectB], 'advisor' => $bruno->public_id])[0], 'AND with the advisor');
        foreach ([$foreignProject, $gone, (string) Str::uuid()] as $unknown) {
            self::assertSame([], $list(['project_id' => [$unknown]])[0]);
        }
        $this->getJson('/api/v1/admin/portfolio?project_id[]=1')->assertUnprocessable()->assertJsonValidationErrors('project_id.0');
        $this->getJson('/api/v1/admin/portfolio?project_id='.$projectA)->assertUnprocessable()->assertJsonValidationErrors('project_id');
        $this->getJson('/api/v1/admin/portfolio?tenant_id='.$foreign->id)->assertUnprocessable()->assertJsonValidationErrors('tenant_id');

        // The advisor keeps to their own portfolio, with or without the filter, options included.
        $this->actingAs($bruno);
        self::assertSame([$verdeUuid], $list(['project_id' => [$projectA, $projectB]])[0]);
        self::assertSame([$verdeUuid], $list(['project_id' => [$projectB], 'advisor' => $ana->public_id])[0]);
        self::assertSame(['Valle Verde'], $list([])[1]->json('meta.projects.*.name'));
        $reader = User::factory()->for($tenant)->create(['role_code' => RoleCode::READ_ONLY->value]);
        $this->actingAs($reader);
        self::assertSame([$arboladaUuid], $list(['project_id' => [$projectA]])[0]);
        $rotator = User::factory()->for($tenant)->create(['role_code' => RoleCode::ROTATOR->value]);
        $this->actingAs($rotator)->getJson('/api/v1/admin/portfolio?project_id[]='.$projectA)->assertForbidden();
    }

    public function test_permissions_and_tenant_isolation_follow_contract(): void
    {
        [$tenant, $advisor, $leadId, $uuid] = $this->fixture();
        $this->followUp($tenant->id, $leadId, $advisor->id, now()->subDay());
        $this->followUp($tenant->id, $leadId, $advisor->id, now()->subHour());
        $this->signIn($tenant, $advisor);
        $this->postJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertCreated();
        $other = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $this->actingAs($other)->getJson('/api/v1/admin/portfolio?advisor='.$advisor->public_id)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertForbidden();
        $this->deleteJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertForbidden();
        $reader = User::factory()->for($tenant)->create(['role_code' => RoleCode::READ_ONLY->value]);
        $this->actingAs($reader)->getJson('/api/v1/admin/portfolio')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertForbidden();
        $rotator = User::factory()->for($tenant)->create(['role_code' => RoleCode::ROTATOR->value]);
        $this->actingAs($rotator)->getJson('/api/v1/admin/portfolio')->assertForbidden();
        [$foreign, $foreignUser, $foreignLead, $foreignUuid] = $this->fixture();
        $this->actingAs($advisor);
        $this->getJson("/api/v1/admin/leads/{$foreignUuid}/portfolio")->assertNotFound();
        $this->postJson("/api/v1/admin/leads/{$foreignUuid}/portfolio")->assertNotFound();
        $this->actingAs($foreignUser)->getJson('/api/v1/admin/portfolio')->assertNotFound();
    }

    public function test_settings_readable_by_advisor_writable_by_manager_and_audited_without_losing_other_settings(): void
    {
        [$tenant, $advisor] = $this->fixture();
        DB::table('tenants')->where('id', $tenant->id)->update(['settings_json' => json_encode(['other' => ['keep' => true]])]);
        $this->signIn($tenant, $advisor);
        $this->getJson('/api/v1/admin/portfolio-settings')->assertOk()->assertJsonPath('data.min_follow_ups', 2);
        $data = ['min_follow_ups' => 3, 'window_business_days' => 12, 'protection_business_days' => 20];
        $this->putJson('/api/v1/admin/portfolio-settings', $data)->assertForbidden();
        $manager = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_MANAGER->value]);
        $this->actingAs($manager)->putJson('/api/v1/admin/portfolio-settings', $data)->assertOk()->assertJsonPath('data.min_follow_ups', 3);
        $this->putJson('/api/v1/admin/portfolio-settings', [...$data, 'min_follow_ups' => 0])->assertUnprocessable()->assertJsonValidationErrors('min_follow_ups');
        self::assertTrue(json_decode(DB::table('tenants')->where('id', $tenant->id)->value('settings_json'), true)['other']['keep']);
        self::assertSame(1, DB::table('audit_logs')->where('tenant_id', $tenant->id)->where('action_code', 'PORTFOLIO_SETTINGS_UPDATED')->count());
    }

    public function test_renewal_transfer_won_attribution_and_discard_are_atomic_and_audited(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 9)->setTime(15, 0));
        [$tenant, $advisor, $leadId, $uuid] = $this->fixture();
        foreach (['WON', 'LOST'] as $position => $code) {
            DB::table('pipeline_stages')->insert(['tenant_id' => $tenant->id, 'code' => 'CUSTOM_'.$code, 'name' => $code, 'category' => $code, 'position' => $position + 2]);
        }
        $this->followUp($tenant->id, $leadId, $advisor->id, now()->subDays(2));
        $this->followUp($tenant->id, $leadId, $advisor->id, now()->subDay());
        $this->signIn($tenant, $advisor);
        $before = $this->postJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertCreated()->json('data.expires_at');
        $this->postJson("/api/v1/admin/leads/{$uuid}/follow-ups", ['type' => 'whatsapp', 'occurred_at' => now()->toISOString(), 'summary' => 'Intento', 'result' => 'Sin respuesta'])->assertCreated();
        $renewed = $this->getJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertOk()->json('data.entry.expires_at');
        self::assertGreaterThan($before, $renewed);
        $manager = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_MANAGER->value]);
        $newOwner = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $this->actingAs($manager)->putJson("/api/v1/admin/leads/{$uuid}", ['agent_id' => $newOwner->public_id])->assertOk();
        $this->getJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertOk()->assertJsonPath('data.entry.holder.id', $newOwner->public_id)->assertJsonPath('data.entry.expires_at', $renewed);
        $this->putJson("/api/v1/admin/leads/{$uuid}", ['stage' => 'CUSTOM_WON'])->assertOk();
        $this->putJson("/api/v1/admin/leads/{$uuid}", ['stage' => 'CUSTOM_WON'])->assertOk();
        $events = DB::table('audit_logs')->where('tenant_id', $tenant->id)->where('action_code', 'PORTFOLIO_WON')->get();
        self::assertCount(1, $events);
        self::assertSame($newOwner->public_id, json_decode($events[0]->after_json, true)['holder_public_id']);
        $this->putJson("/api/v1/admin/leads/{$uuid}", ['stage' => 'CUSTOM_LOST', 'lost_reason' => 'COMPETITOR'])->assertOk(); // EVP-235
        $this->getJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertOk()->assertJsonPath('data.entry', null)->assertJsonPath('data.eligibility.reason', 'LEAD_CLOSED');
        $this->getJson('/api/v1/admin/leads?in_portfolio=1')->assertOk()->assertJsonCount(0, 'data');
        foreach (['ADDED', 'RENEWED', 'TRANSFERRED', 'WON', 'REMOVED'] as $event) {
            self::assertSame(1, DB::table('audit_logs')->where('tenant_id', $tenant->id)->where('action_code', 'PORTFOLIO_'.$event)->count(), $event);
        }
    }

    public function test_business_days_expiry_and_reentry_do_not_auto_revive_expired_portfolio(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 4)->setTime(15, 0)); // Friday
        [$tenant, $advisor, $leadId, $uuid] = $this->fixture();
        DB::table('tenants')->where('id', $tenant->id)->update(['settings_json' => json_encode(['crm' => ['portfolio' => ['min_follow_ups' => 2, 'window_business_days' => 2, 'protection_business_days' => 1]]])]);
        $this->followUp($tenant->id, $leadId, $advisor->id, now()->subDay());
        $this->followUp($tenant->id, $leadId, $advisor->id, now());
        $this->signIn($tenant, $advisor);
        $this->postJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertCreated()->assertJsonPath('data.expires_at', '2026-12-08T02:59:59.999Z'); // Monday end, UTC+3
        $this->travelTo(now('UTC')->setDate(2026, 12, 8)->setTime(15, 0));
        $this->getJson('/api/v1/admin/portfolio')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.totals.expired', 1);
        $this->getJson('/api/v1/admin/portfolio?status=EXPIRED')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.business_days_left', 0);
        $this->postJson("/api/v1/admin/leads/{$uuid}/follow-ups", ['type' => 'whatsapp', 'occurred_at' => now()->toISOString(), 'summary' => 'Intento', 'result' => 'Sin respuesta'])->assertCreated();
        $this->getJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertOk()->assertJsonPath('data.entry.status', 'EXPIRED')->assertJsonPath('data.eligibility.missing', 1);
        $this->postJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertStatus(422);
        $this->followUp($tenant->id, $leadId, $advisor->id, now()->subMinute());
        $this->postJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertCreated()->assertJsonPath('data.status', 'EXPIRING');
        self::assertSame(2, (int) DB::table('lead_portfolios')->where('tenant_id', $tenant->id)->where('lead_id', $leadId)->value('cycle'));
        self::assertSame(1, DB::table('audit_logs')->where('tenant_id', $tenant->id)->where('action_code', 'PORTFOLIO_EXPIRED')->count());
        $this->deleteJson("/api/v1/admin/leads/{$uuid}/portfolio", ['reason' => 'No respondió'])->assertNoContent();
        $this->deleteJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertNoContent();
    }

    public function test_window_excludes_future_and_old_records_and_settings_do_not_recalculate_existing_expiry(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 7)->setTime(15, 0)); // Monday, D=2 includes Friday
        [$tenant, $advisor, $leadId, $uuid] = $this->fixture();
        DB::table('tenants')->where('id', $tenant->id)->update(['settings_json' => json_encode(['crm' => ['portfolio' => ['min_follow_ups' => 2, 'window_business_days' => 2, 'protection_business_days' => 10]]])]);
        $manager = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_MANAGER->value]);
        $this->followUp($tenant->id, $leadId, $manager->id, now()->subDays(3)); // any author counts
        $this->followUp($tenant->id, $leadId, $advisor->id, now()->subDays(4)); // Thursday outside
        $this->followUp($tenant->id, $leadId, $advisor->id, now()->addDay()); // future outside
        $this->signIn($tenant, $manager);
        $this->getJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertOk()->assertJsonPath('data.eligibility.follow_ups_in_window', 1);
        $this->postJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertStatus(422); // admin/manager cannot bypass
        $this->followUp($tenant->id, $leadId, $advisor->id, now()->subHour());
        $expires = $this->withHeader('Idempotency-Key', 'qa-portfolio-key-1')->postJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertCreated()->assertJsonPath('data.holder.id', $advisor->public_id)->json('data.expires_at');
        $this->postJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertOk()->assertJsonPath('data.expires_at', $expires);
        $this->putJson('/api/v1/admin/portfolio-settings', ['min_follow_ups' => 1, 'window_business_days' => 1, 'protection_business_days' => 1])->assertOk();
        $this->getJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertOk()->assertJsonPath('data.entry.expires_at', $expires);
        $this->getJson('/api/v1/admin/portfolio?advisor='.$advisor->public_id)->assertOk()->assertJsonPath('meta.by_advisor.0.id', $advisor->public_id)->assertJsonPath('meta.by_advisor.0.active', 1);
        $this->getJson('/api/v1/admin/portfolio?status=INVALID')->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_expired_retention_and_computed_status_filters_agree_with_badges(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 9)->setTime(15, 0));
        [$tenant, $advisor, $leadId, $uuid] = $this->fixture();
        $this->followUp($tenant->id, $leadId, $advisor->id, now()->subDay());
        $this->followUp($tenant->id, $leadId, $advisor->id, now());
        $this->signIn($tenant, $advisor);
        $this->postJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertCreated();
        DB::table('lead_portfolios')->where('tenant_id', $tenant->id)->where('lead_id', $leadId)->update(['expires_at' => '2026-12-15 02:59:59.999']); // Monday: 3 business days
        $this->getJson('/api/v1/admin/portfolio?status=EXPIRING')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.totals.expiring', 1)->assertJsonPath('data.0.status', 'EXPIRING');
        $this->getJson('/api/v1/admin/portfolio?status=ACTIVE')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/admin/leads/{$uuid}")->assertOk()->assertJsonPath('data.portfolio.status', 'EXPIRING');
        DB::table('lead_portfolios')->where('tenant_id', $tenant->id)->where('lead_id', $leadId)->update(['expires_at' => now()->subDays(31)]);
        $this->getJson('/api/v1/admin/portfolio?status=EXPIRED')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.totals.expired', 0);
        $this->getJson("/api/v1/admin/leads/{$uuid}/portfolio")->assertOk()->assertJsonPath('data.entry', null);
        $this->getJson("/api/v1/admin/leads/{$uuid}")->assertOk()->assertJsonPath('data.portfolio', null);
    }

    public function test_schema_rejects_a_cross_tenant_holder_even_if_application_validation_is_bypassed(): void
    {
        [$tenant, $advisor, $leadId] = $this->fixture();
        [$foreign, $foreignUser] = $this->fixture();
        try {
            DB::table('lead_portfolios')->insert(['tenant_id' => $tenant->id, 'lead_id' => $leadId, 'owner_user_id' => $foreignUser->id, 'added_at' => now(), 'expires_at' => now()->addDay(), 'last_follow_up_at' => now()]);
            self::fail('Cross-tenant holder must violate the composite foreign key');
        } catch (QueryException $error) {
            self::assertSame('23000', (string) $error->getCode());
        }
    }

    /** @return array{Tenant, User, int, string} */
    private function fixture(): array
    {
        $tenant = Tenant::factory()->create(['timezone' => 'America/Argentina/Buenos_Aires']);
        $user = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $contact = DB::table('contacts')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'display_name' => 'Portfolio QA', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $stage = DB::table('pipeline_stages')->insertGetId(['tenant_id' => $tenant->id, 'code' => 'NEW', 'name' => 'New', 'category' => 'OPEN', 'position' => 1]);
        $uuid = (string) Str::uuid();
        $lead = DB::table('leads')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => $uuid, 'contact_id' => $contact, 'stage_id' => $stage, 'assigned_user_id' => $user->id, 'source_channel' => 'WEB_FORM', 'source_kind' => 'CONTACT_FORM', 'title' => 'Portfolio QA', 'first_touch_at' => now(), 'last_touch_at' => now()]);

        return [$tenant, $user, $lead, $uuid];
    }

    /** @return array{int, string} */
    private function lead(int $tenant, int $owner): array
    {
        $contact = DB::table('contacts')->insertGetId(['tenant_id' => $tenant, 'public_id' => (string) Str::uuid(), 'display_name' => 'Portfolio QA', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $uuid = (string) Str::uuid();

        return [DB::table('leads')->insertGetId(['tenant_id' => $tenant, 'public_id' => $uuid, 'contact_id' => $contact, 'stage_id' => DB::table('pipeline_stages')->where('tenant_id', $tenant)->value('id'),
            'assigned_user_id' => $owner, 'source_channel' => 'WEB_FORM', 'source_kind' => 'CONTACT_FORM', 'title' => 'Portfolio QA', 'first_touch_at' => now(), 'last_touch_at' => now()]), $uuid];
    }

    private function portfolio(int $tenant, int $lead, int $owner): void
    {
        DB::table('lead_portfolios')->insert(['tenant_id' => $tenant, 'lead_id' => $lead, 'owner_user_id' => $owner, 'added_at' => now(), 'expires_at' => now()->addDays(20), 'last_follow_up_at' => now()]);
    }

    private function interest(int $tenant, int $lead, int $project, string $status = 'ACTIVE'): void
    {
        DB::table('lead_interests')->insert(['public_id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'lead_id' => $lead, 'project_id' => $project, 'operation' => 'SALE', 'status' => $status]);
    }

    private function unit(int $tenant, int $lead, int $project, string $status = 'ACTIVE'): void
    {
        $property = DB::table('properties')->insertGetId(['tenant_id' => $tenant, 'project_id' => $project, 'public_id' => (string) Str::uuid(), 'title' => 'Unit', 'operation' => 'SALE', 'category' => 'HOUSE', 'status' => 'AVAILABLE', 'city' => 'Salta', 'province' => 'Salta']);
        DB::table('lead_properties')->insert(['tenant_id' => $tenant, 'lead_id' => $lead, 'property_id' => $property, 'status' => $status]);
    }

    private function project(int $tenant, string $public, string $name, mixed $deletedAt): int
    {
        return DB::table('projects')->insertGetId(['tenant_id' => $tenant, 'public_id' => $public, 'name' => $name, 'project_type' => 'LAND_DEVELOPMENT',
            'status' => 'PRE_SALE', 'progress' => 0, 'total_units' => 1, 'city' => 'Salta', 'province' => 'Salta', 'deleted_at' => $deletedAt]);
    }

    private function signIn(Tenant $tenant, User $user): void
    {
        $this->actingAs($user)->withHeaders(['X-Everprop-Tenant' => $tenant->public_id, 'Origin' => 'http://localhost:5173']);
    }

    private function followUp(int $tenant, int $lead, int $user, mixed $at): void
    {
        DB::table('lead_follow_ups')->insert(['tenant_id' => $tenant, 'lead_id' => $lead, 'user_id' => $user, 'public_id' => (string) Str::uuid(), 'type' => 'whatsapp', 'occurred_at' => $at, 'summary' => 'QA', 'result' => 'Sin respuesta', 'created_at' => now(), 'updated_at' => now()]);
    }
}
