<?php

namespace Tests\Feature\CRM;

use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OfficeVisitTest extends TestCase
{
    use DatabaseTransactions;

    public function test_office_visits_on_different_dates_are_distinct_and_same_date_is_replayed(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 9)->setTime(15, 0));
        [$tenant, $advisor, $lead] = $this->fixture();
        $this->actingAs($advisor)->withHeaders(['X-Everprop-Tenant' => $tenant->public_id, 'Origin' => 'http://localhost:5173']);
        $body = ['lead_id' => $lead, 'scheduled_at' => now()->addHour()->toISOString()];
        $first = $this->postJson('/api/v1/admin/visits', $body)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/admin/visits', $body)->assertOk()->assertJsonPath('data.id', $first)->assertJsonPath('data.replayed', true);
        $this->postJson('/api/v1/admin/visits', array_replace($body, ['scheduled_at' => now()->addDay()->toISOString()]))->assertCreated();
        $this->getJson('/api/v1/admin/visits')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.propertyTitle', 'Oficina');
        $this->getJson('/api/v1/admin/visits/today')->assertOk()->assertJsonPath('data.0.propertyTitle', 'Oficina');
    }

    public function test_office_visit_is_not_visible_to_other_advisors_or_tenants(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 9)->setTime(15, 0));
        [$tenant, $advisor, $lead] = $this->fixture();
        $this->actingAs($advisor)->withHeaders(['X-Everprop-Tenant' => $tenant->public_id, 'Origin' => 'http://localhost:5173']);
        $this->postJson('/api/v1/admin/visits', ['lead_id' => $lead, 'scheduled_at' => now()->addHour()->toISOString()])->assertCreated();
        $other = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $this->actingAs($other)->getJson('/api/v1/admin/visits')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/admin/visits/today')->assertOk()->assertJsonCount(0, 'data');
        [$foreignTenant, $foreignUser] = $this->fixture();
        $this->actingAs($foreignUser)->withHeaders(['X-Everprop-Tenant' => $foreignTenant->public_id])->getJson('/api/v1/admin/visits')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/admin/visits/today')->assertOk()->assertJsonCount(0, 'data');
    }

    /** @return array{Tenant, User, string} */
    private function fixture(): array
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $contact = DB::table('contacts')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'display_name' => 'Office QA', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $stage = DB::table('pipeline_stages')->insertGetId(['tenant_id' => $tenant->id, 'code' => 'NEW', 'name' => 'New', 'category' => 'OPEN', 'position' => 1]);
        $id = (string) Str::uuid();
        DB::table('leads')->insert(['tenant_id' => $tenant->id, 'public_id' => $id, 'contact_id' => $contact, 'stage_id' => $stage, 'assigned_user_id' => $user->id, 'source_channel' => 'WEB_FORM', 'source_kind' => 'CONTACT_FORM', 'title' => 'Office QA', 'first_touch_at' => now(), 'last_touch_at' => now()]);

        return [$tenant, $user, $id];
    }
}
