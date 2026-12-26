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
