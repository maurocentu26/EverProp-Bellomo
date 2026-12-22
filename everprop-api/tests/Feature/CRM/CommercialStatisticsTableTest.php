<?php

namespace Tests\Feature\CRM;

use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\MySqlBuilder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CommercialStatisticsTableTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['tenancy.allow_local_resolver' => true]);
    }

    private function lead(Tenant $tenant, string $stage, string $created, ?User $advisor = null, ?string $won = null, string $source = 'MANUAL'): int
    {
        $code = 'TABLE_'.$stage;
        $stageId = DB::table('pipeline_stages')->where('tenant_id', $tenant->id)->where('code', $code)->value('id')
            ?? DB::table('pipeline_stages')->insertGetId([
                'tenant_id' => $tenant->id, 'code' => $code, 'name' => $code, 'category' => $stage,
                'position' => DB::table('pipeline_stages')->where('tenant_id', $tenant->id)->count() + 1,
            ]);
        $contact = DB::table('contacts')->insertGetId([
            'tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'display_name' => 'Synthetic',
            'first_seen_at' => $created, 'last_seen_at' => $created,
        ]);

        return (int) DB::table('leads')->insertGetId([
            'tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'contact_id' => $contact,
            'stage_id' => $stageId, 'assigned_user_id' => $advisor?->id, 'title' => 'Synthetic',
            'source_channel' => $source, 'source_kind' => 'FORM', 'is_open' => $stage === 'OPEN', 'first_touch_at' => $created,
            'last_touch_at' => $created, 'created_at' => $created, 'won_at' => $won,
        ]);
    }

    private function project(Tenant $tenant, string $name): int
    {
        return (int) DB::table('projects')->insertGetId([
            'tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'name' => $name,
            'project_type' => 'LAND_DEVELOPMENT', 'status' => 'PRE_SALE', 'city' => 'Salta', 'province' => 'Salta',
        ]);
    }

    private function interest(Tenant $tenant, int $lead, int $project): void
    {
        DB::table('lead_interests')->insert([
            'tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'lead_id' => $lead,
            'project_id' => $project, 'operation' => 'SALE',
        ]);
    }

    private function visit(Tenant $tenant, int $lead, string $at, User $advisor, bool $cancelled = false): void
    {
        DB::table('visits')->insert([
            'tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'lead_id' => $lead,
            'assigned_user_id' => $advisor->id, 'scheduled_at' => $at, 'status' => $cancelled ? 'CANCELLED' : 'SCHEDULED',
            'cancelled_at' => $cancelled ? $at : null,
        ]);
    }

    private function portfolio(Tenant $tenant, int $lead, User $owner, string $added, string $expires): int
    {
        return (int) DB::table('lead_portfolios')->insertGetId([
            'tenant_id' => $tenant->id, 'lead_id' => $lead, 'owner_user_id' => $owner->id,
            'added_at' => $added, 'expires_at' => $expires, 'last_follow_up_at' => $added, 'created_at' => $added,
        ]);
    }

    /** @param array<string, mixed>|null $before */
    private function audit(Tenant $tenant, int $portfolio, string $action, string $occurred, ?array $before = null, ?User $owner = null): void
    {
        DB::table('audit_logs')->insert([
            'tenant_id' => $tenant->id, 'entity_type' => 'LEAD_PORTFOLIO', 'entity_id' => $portfolio,
            'action_code' => 'PORTFOLIO_'.$action, 'actor_type' => 'SYSTEM', 'occurred_at' => $occurred,
            'before_json' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_json' => $owner === null ? null : json_encode(['owner_user_id' => $owner->id], JSON_THROW_ON_ERROR),
        ]);
    }

    public function test_table_counts_events_once_by_local_month_and_preserves_tenant_and_role_boundaries(): void
    {
        $tenant = Tenant::factory()->create();
        $admin = User::factory()->for($tenant)->create(['role_code' => RoleCode::TENANT_ADMIN->value]);
        $advisor = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $owner = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $foreign = User::factory()->create(['role_code' => RoleCode::SALES_ADVISOR->value]);

        $alpha = $this->project($tenant, 'Alfa');
        $beta = $this->project($tenant, 'Beta');
        $closed = $this->lead($tenant, 'WON', '2026-09-20 15:00:00', $advisor, '2026-10-01 03:00:00');
        $ambiguous = $this->lead($tenant, 'WON', '2026-10-01 02:59:59', null, '2026-11-01 02:59:59');
        foreach ([$closed, $ambiguous] as $wonLead) {
            $this->interest($tenant, $wonLead, $alpha);
            $this->interest($tenant, $wonLead, $beta);
        }
        // A repeated interest in the same project must not create another project bucket.
        $this->interest($tenant, $closed, $alpha);
        $unit = DB::table('properties')->insertGetId([
            'tenant_id' => $tenant->id, 'project_id' => $beta, 'public_id' => (string) Str::uuid(),
            'operation' => 'SALE', 'category' => 'LOT', 'title' => 'Lote de prueba', 'status' => 'SOLD',
            'city' => 'Salta', 'province' => 'Salta',
        ]);
        DB::table('lead_properties')->insert([
            'tenant_id' => $tenant->id, 'lead_id' => $closed, 'property_id' => $unit, 'status' => 'CONVERTED',
        ]);
        $portfolio = $this->portfolio($tenant, $closed, $advisor, '2026-09-24 14:00:00', '2026-10-08 15:00:00');
        $this->audit($tenant, $portfolio, 'WON', '2026-10-01 03:00:00.001', owner: $owner);
        $wa = $this->lead($tenant, 'OPEN', '2026-10-01 03:00:00', $advisor, source: 'WHATSAPP');
        $this->lead($tenant, 'LOST', '2026-05-01 03:00:00', $advisor);
        $this->lead($tenant, 'OPEN', '2026-04-01 03:00:00');
        $deleted = $this->lead($tenant, 'OPEN', '2026-10-01 03:00:00', $advisor);
        DB::table('leads')->where('tenant_id', $tenant->id)->where('id', $deleted)->update(['deleted_at' => '2026-10-02 03:00:00']);
        $badLead = $this->lead($foreign->tenant, 'WON', '2026-09-20 15:00:00', $foreign, '2026-10-01 03:00:00', 'WHATSAPP');
        $this->interest($foreign->tenant, $badLead, $this->project($foreign->tenant, 'Beta'));
        $this->visit($foreign->tenant, $badLead, '2026-10-04 03:00:00', $foreign);
        $this->portfolio($foreign->tenant, $badLead, $foreign, '2026-09-24 14:00:00', '2026-10-08 15:00:00');
        $this->visit($tenant, $closed, '2026-10-01 02:59:59', $owner);
        $this->visit($tenant, $closed, '2026-10-01 03:00:00', $owner);
        $this->visit($tenant, $closed, '2026-10-02 03:00:00', $owner, true);
        $this->visit($tenant, $wa, '2026-10-05 03:00:00', $advisor);

        $this->actingAs($admin)->withHeaders(['X-Everprop-Tenant' => $tenant->public_id, 'Origin' => 'http://localhost:5173']);
        $url = '/api/v1/admin/commercial-statistics?from=2026-09-01&to=2026-10-31';
        $this->getJson($url)->assertOk()->assertJsonMissingPath('data.table')->assertJsonPath('data.current.active', 2);
        $this->getJson($url.'&include_table=invalid')->assertUnprocessable();
        $url .= '&include_table=1';
        $result = $this->getJson($url)->assertOk()
            ->assertJsonPath('data.table.months', ['2026-09', '2026-10'])
            ->assertJsonPath('data.table.operations_by_project.totals', [0, 2])
            ->assertJsonPath('data.table.operations_by_advisor.totals', [0, 2])
            ->assertJsonPath('data.table.new_leads_by_project.totals', [2, 1])
            ->assertJsonPath('data.table.new_leads_by_advisor.totals', [2, 1])
            ->assertJsonPath('data.table.interviews', [1, 2])
            ->assertJsonPath('data.table.whatsapp', [null, 1])
            ->assertJsonPath('data.current.active', 2);
        $this->assertSame([0, 1], collect((array) $result->json('data.table.operations_by_project.rows'))->firstWhere('name', 'Beta')['values']);
        $this->assertSame([0, 1], collect((array) $result->json('data.table.operations_by_project.rows'))->firstWhere('name', 'Varios proyectos')['values']);
        $this->assertSame([0, 1], collect((array) $result->json('data.table.operations_by_advisor.rows'))->firstWhere('id', $owner->public_id)['values']);
        $this->assertSame([2, 0], collect((array) $result->json('data.table.new_leads_by_project.rows'))->firstWhere('name', 'Varios proyectos')['values']);
        $this->assertSame([0, 1], collect((array) $result->json('data.table.new_leads_by_project.rows'))->firstWhere('name', 'Sin proyecto')['values']);

        $this->getJson($url.'&advisor='.$owner->public_id)->assertOk()
            ->assertJsonPath('data.total.period_won', 1)
            ->assertJsonPath('data.table.operations_by_advisor.total', 1)
            ->assertJsonPath('data.table.new_leads_by_advisor.total', 0)
            ->assertJsonPath('data.table.interviews', [1, 1]);
        $this->getJson($url.'&advisor=unassigned')->assertOk()
            ->assertJsonPath('data.table.operations_by_advisor.total', 1)
            ->assertJsonPath('data.current.active', 1)
            ->assertJsonPath('data.table.interviews', [0, 0]);

        $projectUuid = DB::table('projects')->where('tenant_id', $tenant->id)->where('id', $alpha)->value('public_id');
        $this->getJson($url.'&stage=TABLE_WON&project_id='.$projectUuid)->assertOk()
            ->assertJsonPath('data.table.new_leads_by_project.total', 2)
            ->assertJsonPath('data.table.interviews', [1, 1]);
        $betaUuid = DB::table('projects')->where('tenant_id', $tenant->id)->where('id', $beta)->value('public_id');
        $this->getJson($url.'&project_ids[]='.$projectUuid.'&project_ids[]='.$betaUuid)->assertOk()
            ->assertJsonPath('data.table.new_leads_by_advisor.totals', [2, 0])
            ->assertJsonPath('data.table.operations_by_project.totals', [0, 2])
            ->assertJsonPath('data.table.interviews', [1, 1]);
        $this->getJson($url.'&without_project=1')->assertOk()
            ->assertJsonPath('data.table.new_leads_by_project.totals', [0, 1])
            ->assertJsonPath('data.table.operations_by_project.total', 0)
            ->assertJsonPath('data.table.interviews', [0, 1])
            ->assertJsonPath('data.table.whatsapp', [null, 1]);
        $this->actingAs($advisor)->getJson($url)->assertForbidden();
    }

    public function test_project_rows_only_include_selected_projects_in_the_filtered_cohort(): void
    {
        $tenant = Tenant::factory()->create();
        $admin = User::factory()->for($tenant)->create(['role_code' => RoleCode::TENANT_ADMIN->value]);
        $advisor = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $alpha = $this->project($tenant, 'Alfa');
        $beta = $this->project($tenant, 'Beta');
        $outside = $this->project($tenant, 'Fuera del filtro');

        $linkUnit = static function (int $lead, int $project, string $status) use ($tenant): void {
            $unit = DB::table('properties')->insertGetId([
                'tenant_id' => $tenant->id, 'project_id' => $project, 'public_id' => (string) Str::uuid(),
                'operation' => 'SALE', 'category' => 'LOT', 'title' => 'Lote de prueba', 'city' => 'Salta', 'province' => 'Salta',
            ]);
            DB::table('lead_properties')->insert([
                'tenant_id' => $tenant->id, 'lead_id' => $lead, 'property_id' => $unit, 'status' => $status,
            ]);
        };
        $legacy = $this->lead($tenant, 'OPEN', '2026-10-02 15:00:00', $advisor);
        $linkUnit($legacy, $alpha, 'ACTIVE');
        $this->interest($tenant, $legacy, $outside);

        $multiple = $this->lead($tenant, 'OPEN', '2026-10-02 15:00:00', $advisor);
        $linkUnit($multiple, $alpha, 'ACTIVE');
        $this->interest($tenant, $multiple, $alpha);
        $this->interest($tenant, $multiple, $beta);

        $soldOutside = $this->lead($tenant, 'WON', '2026-10-02 15:00:00', $advisor, '2026-10-04 15:00:00');
        $this->interest($tenant, $soldOutside, $beta);
        $linkUnit($soldOutside, $outside, 'CONVERTED');

        $soldInside = $this->lead($tenant, 'WON', '2026-10-02 15:00:00', $advisor, '2026-10-04 15:00:00');
        $this->interest($tenant, $soldInside, $outside);
        $linkUnit($soldInside, $beta, 'CONVERTED');

        $excluded = $this->lead($tenant, 'OPEN', '2026-10-02 15:00:00', $advisor);
        $this->interest($tenant, $excluded, $outside);
        $linkUnit($excluded, $beta, 'DISCARDED');
        $this->interest($tenant, $this->lead($tenant, 'OPEN', '2026-09-02 15:00:00', $advisor), $alpha);
        $this->interest($tenant, $this->lead($tenant, 'OPEN', '2026-10-02 15:00:00'), $beta);
        $archived = $this->project($tenant, 'Archivado');
        $archivedSale = $this->lead($tenant, 'WON', '2026-10-02 15:00:00', $advisor, '2026-10-04 15:00:00');
        $linkUnit($archivedSale, $archived, 'CONVERTED');
        DB::table('projects')->where('tenant_id', $tenant->id)->where('id', $archived)->update(['deleted_at' => '2026-10-05']);

        $this->actingAs($admin)->withHeaders(['X-Everprop-Tenant' => $tenant->public_id, 'Origin' => 'http://localhost:5173']);
        $selected = DB::table('projects')->where('tenant_id', $tenant->id)->whereIn('id', [$alpha, $beta])->orderBy('id')->pluck('public_id')->all();
        $url = '/api/v1/admin/commercial-statistics?'.http_build_query([
            'from' => '2026-10-01', 'to' => '2026-10-31', 'advisor' => $advisor->public_id, 'include_table' => 1,
        ]);
        $all = $this->getJson($url)->assertOk()
            ->assertJsonPath('data.table.operations_by_project.total', 3);
        // EVP-334: unfiltered rows read linked units too, so a link and an interest in different projects is «Varios proyectos».
        $this->assertSame(['Sin proyecto' => 1, 'Varios proyectos' => 4, 'Fuera del filtro' => 1],
            array_column((array) $all->json('data.table.new_leads_by_project.rows'), 'total', 'name'));
        $this->getJson($url.'&without_project=1')->assertOk()
            ->assertJsonPath('data.table.new_leads_by_project.rows.0.name', 'Sin proyecto')
            ->assertJsonPath('data.table.new_leads_by_project.total', 1)
            ->assertJsonPath('data.table.operations_by_project.total', 0);

        $url .= '&'.http_build_query(['project_ids' => $selected]);
        $filtered = $this->getJson($url)->assertOk()
            ->assertJsonPath('data.total.leads', 4)
            ->assertJsonPath('data.table.new_leads_by_project.total', 4)
            ->assertJsonPath('data.table.new_leads_by_advisor.total', 4);
        $this->assertSame(['Varios proyectos' => 1, 'Alfa' => 1, 'Beta' => 2],
            array_column((array) $filtered->json('data.table.new_leads_by_project.rows'), 'total', 'name'));
        $filtered->assertJsonPath('data.total.period_won', 1)
            ->assertJsonPath('data.table.operations_by_project.total', 1)
            ->assertJsonPath('data.table.operations_by_advisor.total', 1)
            ->assertJsonPath('data.table.operations_by_project.rows.0.name', 'Beta');
        $this->assertEquals(1, collect((array) $filtered->json('data.series'))->sum('period_won'));
        $this->getJson(str_replace('&include_table=1', '', $url))->assertOk()->assertJsonPath('data.total.period_won', 1);
        $this->getJson($url.'&stage=TABLE_OPEN')->assertOk()
            ->assertJsonPath('data.table.new_leads_by_project.total', 2)
            ->assertJsonPath('data.table.operations_by_project.total', 0);

        Schema::swap(new class(DB::connection()) extends MySqlBuilder
        {
            public function hasTable($table): bool
            {
                return $table !== 'lead_interests' && parent::hasTable($table);
            }
        });
        $legacyOnly = $this->getJson($url)->assertOk()->assertJsonPath('data.table.new_leads_by_project.total', 3);
        $this->assertSame(['Alfa' => 2, 'Beta' => 1],
            array_column((array) $legacyOnly->json('data.table.new_leads_by_project.rows'), 'total', 'name'));
    }

    public function test_unfiltered_project_rows_read_linked_units_like_the_filtered_view(): void
    {
        // EVP-334: web form, assistant and manual links only write lead_properties; unfiltered rows used to read interests alone.
        $tenant = Tenant::factory()->create();
        $admin = User::factory()->for($tenant)->create(['role_code' => RoleCode::TENANT_ADMIN->value]);
        $alpha = $this->project($tenant, 'Alfa');
        $linkUnit = static function (Tenant $owner, int $lead, int $project): void {
            $unit = DB::table('properties')->insertGetId([
                'tenant_id' => $owner->id, 'project_id' => $project, 'public_id' => (string) Str::uuid(),
                'operation' => 'SALE', 'category' => 'LOT', 'title' => 'Lote de prueba', 'city' => 'Salta', 'province' => 'Salta',
            ]);
            DB::table('lead_properties')->insert(['tenant_id' => $owner->id, 'lead_id' => $lead, 'property_id' => $unit, 'status' => 'ACTIVE']);
        };
        $linkUnit($tenant, $this->lead($tenant, 'OPEN', '2026-10-02 15:00:00'), $alpha);
        $this->interest($tenant, $this->lead($tenant, 'OPEN', '2026-10-02 15:00:00'), $alpha);
        $this->lead($tenant, 'OPEN', '2026-10-02 15:00:00');

        $foreign = Tenant::factory()->create();
        $linkUnit($foreign, $this->lead($foreign, 'OPEN', '2026-10-02 15:00:00'), $this->project($foreign, 'Ajeno'));
        $this->interest($foreign, $this->lead($foreign, 'OPEN', '2026-10-02 15:00:00'), $this->project($foreign, 'Alfa'));

        $this->actingAs($admin)->withHeaders(['X-Everprop-Tenant' => $tenant->public_id, 'Origin' => 'http://localhost:5173']);
        $url = '/api/v1/admin/commercial-statistics?from=2026-10-01&to=2026-10-31&include_table=1';
        $all = $this->getJson($url)->assertOk()->assertJsonPath('data.table.new_leads_by_project.total', 3);
        $this->assertSame(['Sin proyecto' => 1, 'Alfa' => 2], array_column((array) $all->json('data.table.new_leads_by_project.rows'), 'total', 'name'));

        $alphaUuid = DB::table('projects')->where('tenant_id', $tenant->id)->where('id', $alpha)->value('public_id');
        $this->getJson($url.'&project_id='.$alphaUuid)->assertOk()->assertJsonPath('data.table.new_leads_by_project.total', 2);
        $this->getJson($url.'&without_project=1')->assertOk()->assertJsonPath('data.table.new_leads_by_project.total', 1);
    }

    public function test_a_converted_unit_without_a_project_only_counts_as_a_closing_without_project(): void
    {
        $tenant = Tenant::factory()->create();
        $admin = User::factory()->for($tenant)->create(['role_code' => RoleCode::TENANT_ADMIN->value]);
        $alpha = $this->project($tenant, 'Alfa');
        $alfaUuid = DB::table('projects')->where('tenant_id', $tenant->id)->where('id', $alpha)->value('public_id');
        $lead = $this->lead($tenant, 'WON', '2026-10-02 15:00:00', won: '2026-10-04 15:00:00');
        $this->interest($tenant, $lead, $alpha);
        $unit = DB::table('properties')->insertGetId([
            'tenant_id' => $tenant->id, 'project_id' => null, 'public_id' => (string) Str::uuid(),
            'operation' => 'SALE', 'category' => 'HOUSE', 'title' => 'Unidad sin proyecto', 'city' => 'Salta', 'province' => 'Salta',
        ]);
        DB::table('lead_properties')->insert([
            'tenant_id' => $tenant->id, 'lead_id' => $lead, 'property_id' => $unit, 'status' => 'CONVERTED',
        ]);

        $this->actingAs($admin)->withHeaders(['X-Everprop-Tenant' => $tenant->public_id, 'Origin' => 'http://localhost:5173']);
        $url = '/api/v1/admin/commercial-statistics?from=2026-10-01&to=2026-10-31&include_table=1';
        $this->getJson($url.'&project_id='.$alfaUuid)->assertOk()
            ->assertJsonPath('data.total.leads', 1)
            ->assertJsonPath('data.total.period_won', 0)
            ->assertJsonPath('data.table.operations_by_project.total', 0);

        $this->getJson($url.'&without_project=1')->assertOk()
            ->assertJsonPath('data.total.leads', 0)
            ->assertJsonPath('data.total.period_won', 1)
            ->assertJsonPath('data.table.operations_by_project.rows.0.name', 'Sin proyecto')
            ->assertJsonPath('data.table.operations_by_project.total', 1);
        $this->getJson($url.'&without_project=1&project_ids[]='.$alfaUuid)->assertOk()
            ->assertJsonPath('data.total.leads', 1)
            ->assertJsonPath('data.total.period_won', 1)
            ->assertJsonPath('data.table.operations_by_project.rows.0.name', 'Sin proyecto');
        $this->getJson('/api/v1/admin/commercial-statistics?all_time=1&include_table=1&without_project=1')->assertOk()
            ->assertJsonPath('data.from', '2026-10-04')
            ->assertJsonPath('data.total.period_won', 1);

        $namedUnit = DB::table('properties')->insertGetId([
            'tenant_id' => $tenant->id, 'project_id' => $alpha, 'public_id' => (string) Str::uuid(),
            'operation' => 'SALE', 'category' => 'LOT', 'title' => 'Unidad de Alfa', 'city' => 'Salta', 'province' => 'Salta',
        ]);
        DB::table('lead_properties')->insert([
            'tenant_id' => $tenant->id, 'lead_id' => $lead, 'property_id' => $namedUnit, 'status' => 'CONVERTED',
        ]);
        $this->getJson($url.'&without_project=1&project_ids[]='.$alfaUuid)->assertOk()
            ->assertJsonPath('data.total.period_won', 1)
            ->assertJsonPath('data.table.operations_by_project.total', 1)
            ->assertJsonPath('data.table.operations_by_project.rows.0.name', 'Alfa');
        $this->getJson($url.'&without_project=1')->assertOk()
            ->assertJsonPath('data.total.period_won', 1)
            ->assertJsonPath('data.table.operations_by_project.rows.0.name', 'Sin proyecto');
    }

    public function test_protected_portfolio_reconstructs_cycles_and_owners_without_double_counting_months(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20 14:00:00', 'UTC'));
        $tenant = Tenant::factory()->create();
        $manager = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_MANAGER->value]);
        $firstOwner = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $lastOwner = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $lead = $this->lead($tenant, 'OPEN', '2023-06-01 10:00:00', $lastOwner);
        $id = $this->portfolio($tenant, $lead, $firstOwner, '2026-12-10 11:00:00', '2027-01-10 04:00:00');
        $oldCycle = ['added_at' => '2026-09-23 13:00:00', 'expires_at' => '2026-10-05 07:00:00', 'removed_at' => null];
        DB::table('lead_portfolios')->where('tenant_id', $tenant->id)->where('id', $id)
            ->update(['created_at' => $oldCycle['added_at'], 'cycle' => 2]);
        $this->audit($tenant, $id, 'ADDED', $oldCycle['added_at']);
        $this->audit($tenant, $id, 'TRANSFERRED', '2026-09-26 17:00:00', $oldCycle + ['owner_user_id' => $firstOwner->id]);
        $this->audit($tenant, $id, 'ADDED', '2026-12-10 11:00:00', $oldCycle + ['owner_user_id' => $lastOwner->id]);

        // Expiration at local midnight contributes nothing to the new month.
        $expired = $this->lead($tenant, 'OPEN', '2026-09-02 14:00:00', $lastOwner);
        $this->portfolio($tenant, $expired, $firstOwner, '2026-09-20 09:00:00', '2026-10-01 03:00:00');

        $this->actingAs($manager)->withHeaders(['X-Everprop-Tenant' => $tenant->public_id, 'Origin' => 'http://localhost:5173']);
        $url = '/api/v1/admin/commercial-statistics?from=2026-09-01&to=2026-12-31&include_table=1';
        $response = $this->getJson($url)->assertOk()
            ->assertJsonPath('data.table.portfolio_available', true)
            ->assertJsonPath('data.table.portfolio_by_advisor.totals', [2, 1, 0, 1])
            ->assertJsonPath('data.table.portfolio_by_advisor.total', 4);
        $rows = collect((array) $response->json('data.table.portfolio_by_advisor.rows'));
        $this->assertSame([1, 0, 0, 1], $rows->firstWhere('id', $firstOwner->public_id)['values']);
        $this->assertSame([1, 1, 0, 0], $rows->firstWhere('id', $lastOwner->public_id)['values']);
        $this->getJson($url.'&advisor='.$firstOwner->public_id)->assertOk()
            ->assertJsonPath('data.table.portfolio_by_advisor.totals', [1, 0, 0, 1]);
        $this->getJson('/api/v1/admin/commercial-statistics?from=2026-09-01&to=2026-10-31&include_table=1')->assertOk()
            ->assertJsonPath('data.table.portfolio_by_advisor.totals', [2, 1]);
        $allTime = $this->getJson('/api/v1/admin/commercial-statistics?all_time=1&include_table=1')->assertOk()
            ->assertJsonPath('data.table.from', '2026-01-01')
            ->assertJsonPath('data.table.to', '2026-12-20')
            ->assertJsonCount(12, 'data.table.months');
        $this->assertSame('2026-12', $allTime->json('data.table.months.11'));
    }
}
