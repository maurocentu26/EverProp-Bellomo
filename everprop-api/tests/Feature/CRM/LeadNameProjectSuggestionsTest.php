<?php

namespace Tests\Feature\CRM;

use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** EVP-336: project suggestions from the typed lead name, read-only and limited to the tenant and the advisor's scope. */
final class LeadNameProjectSuggestionsTest extends TestCase
{
    use DatabaseTransactions;

    private const LEADS = '/api/v1/admin/leads';

    private const PATH = '/api/v1/admin/lead-name-project-suggestions';

    public function test_suggests_clear_match_lists_ties_and_omitted_articles_and_skips_first_names(): void
    {
        [$tenant, $advisor] = $this->fixture();
        $valleverde = $this->project($tenant->id, 'Barrio Valleverde');
        $arbolada = $this->project($tenant->id, 'La Arbolada');
        $arbolada2 = $this->project($tenant->id, 'La arbolada 2');
        $rocio = $this->project($tenant->id, 'El Rocío');
        $before = $this->writeCounts();

        $this->as($advisor, $tenant)->postJson(self::PATH, ['name' => 'Mauro Valleverde'])->assertOk()
            ->assertExactJson(['data' => [['project_id' => $valleverde, 'project_name' => 'Barrio Valleverde', 'proposed_name' => 'Mauro']]]);
        // The specific phase wins over the generic name, as in the EVP-305 backfill.
        $this->as($advisor, $tenant)->postJson(self::PATH, ['name' => 'Juan - La Arbolada 2'])->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.project_id', $arbolada2)->assertJsonPath('data.0.proposed_name', 'Juan');
        // "Arbolada" may be "La Arbolada" or phase 2 without its number: the advisor picks.
        $tie = $this->as($advisor, $tenant)->postJson(self::PATH, ['name' => 'Juan Arbolada'])->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([$arbolada, $arbolada2], array_column($tie, 'project_id'));
        // Omitted article: a candidate here, while the backfill leaves it for manual review.
        $this->as($advisor, $tenant)->postJson(self::PATH, ['name' => 'Juan Rocío'])->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.project_id', $rocio);
        // A lone leading word may be the contact's first name.
        $this->as($advisor, $tenant)->postJson(self::PATH, ['name' => 'Rocío Pérez'])->assertOk()->assertExactJson(['data' => []]);
        $this->as($advisor, $tenant)->postJson(self::PATH, ['name' => 'Arbolada Gómez'])->assertOk()->assertExactJson(['data' => []]);
        $this->as($advisor, $tenant)->postJson(self::PATH, ['name' => 'Mauro Pérez'])->assertOk()->assertExactJson(['data' => []]);

        $this->assertSame($before, $this->writeCounts());
    }

    public function test_suggests_the_real_project_names_however_advisors_write_them(): void
    {
        [$tenant, $advisor] = $this->fixture();
        // Names from SeedBellomoOfficialCopy.
        foreach ([
            'Las Colinas 1', 'Las Colinas 2', 'La Arbolada 1', 'La Arbolada 2', 'El Rocío', 'Loteo San Pablo', 'Valle Verde', 'Santa Emilia',
            'Rincones de San Pedrito 1', 'Rincones de San Pedrito 2', 'Loteo Martín Raúl Galán', 'Huasi I', 'Huasi II', 'Huasi V (Córdoba)',
        ] as $project) {
            $this->project($tenant->id, $project);
        }
        $arboladas = ['La Arbolada 1', 'La Arbolada 2'];

        foreach ([
            // The name is only the project: suggested, and there is no person name to keep.
            ['ARBOLADA 2', ['La Arbolada 2'], ''], ['Arbolada2', ['La Arbolada 2'], ''], ['Arbolada', $arboladas, ''],
            ['Arbolada lote 5', $arboladas, ''], ['Rocío', ['El Rocío'], ''], ['Valleverde', ['Valle Verde'], ''],
            // Spaces, typos, the end of a long name and numeral styles.
            ['Mauro Valleverde', ['Valle Verde'], 'Mauro'], ['Valleverde Mauro', ['Valle Verde'], 'Mauro'],
            ['Mauro Arboleda', $arboladas, 'Mauro'], ['Juan Colina 2', ['Las Colinas 2'], 'Juan'],
            ['Mauro San Pedrito', ['Rincones de San Pedrito 1', 'Rincones de San Pedrito 2'], 'Mauro'],
            ['Mauro Huasi 2', ['Huasi II'], 'Mauro'], ['Mauro Huasi 5', ['Huasi V (Córdoba)'], 'Mauro'],
            ['Mauro Huasi', ['Huasi I', 'Huasi II', 'Huasi V (Córdoba)'], 'Mauro'],
            // The note in parentheses belongs to the project, never to the person; neither does a loose article.
            ['Huasi V (Córdoba)', ['Huasi V (Córdoba)'], ''], ['Mauro Huasi V Córdoba', ['Huasi V (Córdoba)'], 'Mauro'],
            ['Mauro Huasi V (Córdoba)', ['Huasi V (Córdoba)'], 'Mauro'], ['El Arbolada', $arboladas, ''],
            ['Juan Colina B', ['Las Colinas 1', 'Las Colinas 2'], 'Juan B'],
            // Common first names and surnames that resemble a project.
            ['Rocío Pérez', [], ''], ['Arbolada Mauro', [], ''], ['Juan Pablo', [], ''], ['María Emilia', [], ''], ['Raúl Pérez', [], ''],
            ['Juan Valverde', [], ''], ['Juan Molinas', [], ''], ['Juan Salinas', [], ''], ['Juan Pérez 2', [], ''],
        ] as [$name, $projects, $proposedName]) {
            // Each request counts against the route throttle, so the cases stay below its 60 per minute.
            $data = $this->as($advisor, $tenant)->postJson(self::PATH, ['name' => $name])->assertOk()->json('data');
            $this->assertSame($projects, array_column($data, 'project_name'), $name);
            $this->assertSame($projects === [] ? [] : [$proposedName], array_values(array_unique(array_column($data, 'proposed_name'))), $name);
        }
    }

    public function test_other_tenant_deleted_and_out_of_scope_projects_are_never_suggested(): void
    {
        [$tenant, $advisor] = $this->fixture();
        [$other, $otherAdvisor] = $this->fixture();
        $this->project($other->id, 'Valleverde');
        $this->project($tenant->id, 'Altos del Cerro', deleted: true);

        $this->as($advisor, $tenant)->postJson(self::PATH, ['name' => 'Mauro Valleverde'])->assertOk()->assertExactJson(['data' => []]);
        $this->as($advisor, $tenant)->postJson(self::PATH, ['name' => 'Mauro Altos del Cerro'])->assertOk()->assertExactJson(['data' => []]);

        // Same project name in both tenants: each tenant only gets its own public id.
        $mine = $this->project($tenant->id, 'Las Colinas');
        $theirs = $this->project($other->id, 'Las Colinas');
        $this->as($advisor, $tenant)->postJson(self::PATH, ['name' => 'Ana Colinas'])->assertOk()
            ->assertExactJson(['data' => [['project_id' => $mine, 'project_name' => 'Las Colinas', 'proposed_name' => 'Ana']]]);
        $this->as($otherAdvisor, $other)->postJson(self::PATH, ['name' => 'Ana Colinas'])->assertOk()->assertJsonPath('data.0.project_id', $theirs);
        // A user of tenant A cannot resolve tenant B.
        $this->assertContains($this->as($advisor, $other)->postJson(self::PATH, ['name' => 'Ana Colinas'])->status(), [403, 404]);

        [$noneTenant, $none] = $this->fixture('NONE');
        $this->project($noneTenant->id, 'Valleverde');
        $this->as($none, $noneTenant)->postJson(self::PATH, ['name' => 'Mauro Valleverde'])->assertOk()->assertExactJson(['data' => []]);

        [$scopedTenant, $scoped] = $this->fixture('SCOPED');
        $hidden = $this->project($scopedTenant->id, 'Valleverde');
        $this->as($scoped, $scopedTenant)->postJson(self::PATH, ['name' => 'Mauro Valleverde'])->assertOk()->assertExactJson(['data' => []]);
        $scope = [
            'tenant_id' => $scopedTenant->id, 'user_id' => $scoped->id, 'scope_type' => 'PROJECT',
            'project_id' => DB::table('projects')->where('public_id', $hidden)->value('id'), 'property_id' => null,
            'category_code' => null, 'can_view' => false, 'can_edit' => false, 'can_manage_prices' => false,
        ];
        DB::table('user_inventory_scopes')->insert($scope);
        $this->as($scoped, $scopedTenant)->postJson(self::PATH, ['name' => 'Mauro Valleverde'])->assertOk()->assertExactJson(['data' => []]);
        DB::table('user_inventory_scopes')->where('user_id', $scoped->id)->update(['can_view' => true]);
        $this->as($scoped, $scopedTenant)->postJson(self::PATH, ['name' => 'Mauro Valleverde'])->assertOk()
            ->assertJsonPath('data.0.project_id', $hidden);
    }

    public function test_roles_without_lead_creation_are_forbidden_and_name_is_validated(): void
    {
        [$tenant] = $this->fixture();
        $this->project($tenant->id, 'Valleverde');
        // ROTATOR: RotatorRoleBoundary (EVP-21) does not list this route yet; pinned until product decides otherwise.
        foreach ([RoleCode::READ_ONLY, RoleCode::BOT_OPERATOR, RoleCode::ASSISTANT_TESTER, RoleCode::ROTATOR] as $role) {
            $user = User::factory()->for($tenant)->create(['role_code' => $role->value]);
            $this->as($user, $tenant)->postJson(self::PATH, ['name' => 'Mauro Valleverde'])->assertForbidden();
        }

        [, $advisor] = $this->fixture();
        $advisorTenant = Tenant::query()->findOrFail($advisor->tenant_id);
        $this->as($advisor, $advisorTenant)->postJson(self::PATH, [])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->as($advisor, $advisorTenant)->postJson(self::PATH, ['name' => str_repeat('a', 201)])->assertUnprocessable();
    }

    public function test_lead_sheet_suggests_until_dismissed_and_never_again_for_anyone(): void
    {
        [$tenant, $advisor] = $this->fixture();
        $manager = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_MANAGER->value]);
        $arbolada = $this->project($tenant->id, 'La Arbolada 2');
        $path = $this->leadPath($tenant, $advisor, 'ARBOLADA 2');
        $untitled = $this->leadPath($tenant, $advisor, 'Interés: Arbolada 2');
        DB::table('contacts')->where('tenant_id', $tenant->id)->where('display_name', 'Interés: Arbolada 2')->update(['display_name' => null]);
        $this->as($advisor, $tenant)->getJson($untitled)->assertOk()->assertJsonPath('data.0.project_id', $arbolada);
        $other = $this->leadPath($tenant, $advisor, 'Mauro Arbolada');
        $before = $this->writeCounts();

        foreach ([$advisor, $manager] as $user) {
            $this->as($user, $tenant)->getJson($path)->assertOk()
                ->assertExactJson(['data' => [['project_id' => $arbolada, 'project_name' => 'La Arbolada 2', 'proposed_name' => '']]]);
        }
        $this->assertSame($before, $this->writeCounts());

        $this->as($advisor, $tenant)->deleteJson($path)->assertOk();
        $this->as($advisor, $tenant)->deleteJson($path)->assertOk(); // A repeated "No" adds nothing.
        foreach ([$advisor, $manager] as $user) {
            $this->as($user, $tenant)->getJson($path)->assertOk()->assertExactJson(['data' => []]);
        }
        $entries = DB::table('audit_logs')->where('tenant_id', $tenant->id)->where('action_code', 'LEAD_PROJECT_SUGGESTION_DISMISSED')->get();
        $this->assertCount(1, $entries);
        $this->assertSame([$advisor->id, 'LEAD'], [(int) $entries[0]->actor_user_id, $entries[0]->entity_type]);
        // Only that lead is settled.
        $this->as($advisor, $tenant)->getJson($other)->assertOk()->assertJsonPath('data.0.project_id', $arbolada);
    }

    public function test_lead_sheet_does_not_suggest_after_an_interest_even_if_removed_or_with_a_linked_unit(): void
    {
        [$tenant, $advisor] = $this->fixture();
        $project = $this->project($tenant->id, 'Valle Verde');
        $path = $this->leadPath($tenant, $advisor, 'Mauro Valleverde');
        $interests = str_replace('/project-suggestions', '/interests', $path);

        $interest = $this->as($advisor, $tenant)->postJson($interests, ['project_id' => $project, 'operation' => 'SALE'])->assertCreated()->json('data.id');
        $this->as($advisor, $tenant)->getJson($path)->assertOk()->assertExactJson(['data' => []]);
        $this->as($advisor, $tenant)->deleteJson("$interests/$interest")->assertOk();
        $this->as($advisor, $tenant)->getJson($path)->assertOk()->assertExactJson(['data' => []]);

        $linked = $this->leadPath($tenant, $advisor, 'Ana Valleverde');
        $this->as($advisor, $tenant)->getJson($linked)->assertOk()->assertJsonPath('data.0.project_id', $project);
        $property = DB::table('properties')->insertGetId([
            'tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'title' => 'Unit', 'operation' => 'SALE', 'category' => 'LOT',
            'status' => 'AVAILABLE', 'city' => 'Salta', 'province' => 'Salta',
        ]);
        DB::table('lead_properties')->insert([
            'tenant_id' => $tenant->id, 'lead_id' => DB::table('leads')->where('public_id', explode('/', $linked)[5])->value('id'),
            'property_id' => $property, 'linked_at' => now(),
        ]);
        $this->as($advisor, $tenant)->getJson($linked)->assertOk()->assertExactJson(['data' => []]);
    }

    public function test_lead_sheet_suggestion_respects_tenant_assignment_role_and_inventory_scope(): void
    {
        [$tenant, $advisor] = $this->fixture();
        [$other, $otherAdvisor] = $this->fixture();
        $this->project($tenant->id, 'Valle Verde');
        $theirs = $this->project($other->id, 'Valle Verde');
        $path = $this->leadPath($tenant, $advisor, 'Mauro Valleverde');
        $colleague = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $readOnly = User::factory()->for($tenant)->create(['role_code' => RoleCode::READ_ONLY->value]);

        foreach (['getJson', 'deleteJson'] as $call) {
            $this->as($otherAdvisor, $other)->{$call}($path)->assertNotFound();
            $this->as($colleague, $tenant)->{$call}($path)->assertForbidden();
            $this->as($readOnly, $tenant)->{$call}($path)->assertForbidden();
            $this->as($advisor, $tenant)->{$call}(self::LEADS.'/not-a-uuid/project-suggestions')->assertNotFound();
        }
        $this->assertSame(0, DB::table('audit_logs')->where('action_code', 'LEAD_PROJECT_SUGGESTION_DISMISSED')->whereIn('tenant_id', [$tenant->id, $other->id])->count());
        // ROTATOR manages leads in the sheet (EVP-21), interests included, so it gets the suggestion here.
        $rotator = User::factory()->for($tenant)->create(['role_code' => RoleCode::ROTATOR->value]);
        $this->as($rotator, $tenant)->getJson($path)->assertOk()->assertJsonCount(1, 'data');
        $deleted = $this->leadPath($tenant, $advisor, 'Juan Valleverde');
        DB::table('leads')->where('public_id', explode('/', $deleted)[5])->update(['deleted_at' => now(), 'is_open' => false]);
        $this->as($advisor, $tenant)->getJson($deleted)->assertNotFound();
        // Dismissing in one tenant leaves the other one alone.
        $otherPath = $this->leadPath($other, $otherAdvisor, 'Mauro Valleverde');
        $this->as($advisor, $tenant)->deleteJson($path)->assertOk();
        $this->as($otherAdvisor, $other)->getJson($otherPath)->assertOk()->assertJsonPath('data.0.project_id', $theirs);

        [$noneTenant, $none] = $this->fixture('NONE');
        $this->project($noneTenant->id, 'Valle Verde');
        $this->as($none, $noneTenant)->getJson($this->leadPath($noneTenant, $none, 'Mauro Valleverde'))->assertOk()->assertExactJson(['data' => []]);
    }

    private function leadPath(Tenant $tenant, User $advisor, string $name): string
    {
        $contact = DB::table('contacts')->insertGetId([
            'tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'display_name' => $name, 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
        DB::table('pipeline_stages')->insertOrIgnore([
            'tenant_id' => $tenant->id, 'code' => 'NEW', 'name' => 'New', 'category' => 'OPEN', 'position' => 1,
        ]);
        DB::table('leads')->insert([
            'tenant_id' => $tenant->id, 'public_id' => $uuid = (string) Str::uuid(), 'contact_id' => $contact,
            'stage_id' => DB::table('pipeline_stages')->where('tenant_id', $tenant->id)->value('id'), 'assigned_user_id' => $advisor->id,
            'source_channel' => 'MANUAL', 'source_kind' => 'ADMIN', 'title' => $name, 'first_touch_at' => now(), 'last_touch_at' => now(),
        ]);

        return self::LEADS."/$uuid/project-suggestions";
    }

    /** @return array{int, int, int} */
    private function writeCounts(): array
    {
        return [DB::table('leads')->count(), DB::table('lead_interests')->count(), DB::table('audit_logs')->count()];
    }

    /** @return array{Tenant, User} */
    private function fixture(string $visibility = 'ALL'): array
    {
        $tenant = Tenant::factory()->create();
        $advisor = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        DB::table('user_inventory_settings')->insert([
            'tenant_id' => $tenant->id, 'user_id' => $advisor->id, 'workspace_mode' => 'BOTH', 'visibility_mode' => $visibility,
            'can_manage_inventory' => false, 'can_manage_prices' => false, 'can_view_prices' => true,
        ]);

        return [$tenant, $advisor];
    }

    private function project(int $tenantId, string $name, bool $deleted = false): string
    {
        $uuid = (string) Str::uuid();
        DB::table('projects')->insert([
            'tenant_id' => $tenantId, 'public_id' => $uuid, 'name' => $name, 'project_type' => 'BUILDING',
            'status' => 'PLANNING', 'progress' => 0, 'total_units' => 0, 'city' => 'Salta', 'province' => 'Salta',
            'deleted_at' => $deleted ? now() : null,
        ]);

        return $uuid;
    }

    private function as(User $user, Tenant $tenant): self
    {
        $this->app['auth']->forgetGuards();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }

        return $this->actingAs($user)->withHeaders(['X-Everprop-Tenant' => $tenant->public_id, 'Origin' => 'http://localhost:5173']);
    }
}
