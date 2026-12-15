<?php

namespace Tests\Feature\CRM;

use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** EVP-235: a discarded lead always carries its reason, in leads.lost_reason and in the contact history. */
final class LeadDiscardReasonTest extends TestCase
{
    use DatabaseTransactions;

    private int $phone = 0;

    private function tenant(string $noInterest = 'LOST'): Tenant
    {
        $tenant = Tenant::factory()->create();
        foreach ([['NEW', 'OPEN'], ['WON', 'WON'], ['LOST', 'LOST'], ['NO_INTEREST', $noInterest]] as $position => [$code, $category]) {
            DB::table('pipeline_stages')->insert(['tenant_id' => $tenant->id, 'code' => $code, 'name' => $code, 'category' => $category, 'position' => $position + 1]);
        }

        return $tenant;
    }

    private function user(Tenant $tenant, RoleCode $role): User
    {
        return User::factory()->for($tenant)->create(['role_code' => $role->value]);
    }

    private function as(Tenant $tenant, User $user): self
    {
        // Several tenants or users in one test: drop the cached guard and controllers (they hold the previous request's TenantContext).
        $this->app['auth']->forgetGuards();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }

        return $this->withHeaders(['X-Everprop-Tenant' => $tenant->public_id, 'Origin' => 'http://localhost:5173'])->actingAs($user);
    }

    /** @param array<string, mixed> $body */
    private function lead(Tenant $tenant, User $by, array $body = []): string
    {
        $this->phone++;

        return $this->as($tenant, $by)->postJson('/api/v1/admin/leads', $body + ['phone' => '+54911555600'.str_pad((string) $this->phone, 2, '0', STR_PAD_LEFT), 'name' => 'Cliente '.$this->phone])
            ->assertCreated()->json('data.id');
    }

    private function row(string $lead): object
    {
        return DB::table('leads')->where('public_id', $lead)->first();
    }

    /** @return list<array<string, mixed>> */
    private function discardNotes(string $lead): array
    {
        return DB::table('lead_follow_ups')->where('lead_id', $this->row($lead)->id)->where('type', 'note')->where('summary', 'Lead descartado')
            ->orderBy('id')->get(['result', 'user_id'])->map(fn ($n) => (array) $n)->all();
    }

    public function test_discarding_needs_a_reason_from_the_list(): void
    {
        $tenant = $this->tenant();
        $admin = $this->user($tenant, RoleCode::TENANT_ADMIN);
        $lead = $this->lead($tenant, $admin);

        $this->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'LOST'])->assertUnprocessable()->assertJsonValidationErrors('lost_reason');
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'LOST', 'lost_reason' => 'NOT_A_REASON'])->assertUnprocessable()->assertJsonValidationErrors('lost_reason');
        // A stage of the LOST category is a discard whatever its code.
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'NO_INTEREST'])->assertUnprocessable()->assertJsonValidationErrors('lost_reason');

        $row = $this->row($lead);
        $this->assertSame('NEW', DB::table('pipeline_stages')->where('id', $row->stage_id)->value('code'));
        $this->assertTrue((bool) $row->is_open);
        $this->assertNull($row->lost_reason);
        $this->assertSame([], $this->discardNotes($lead));
    }

    public function test_reason_is_stored_shown_and_kept_in_the_history(): void
    {
        $tenant = $this->tenant();
        $admin = $this->user($tenant, RoleCode::TENANT_ADMIN);
        $lead = $this->lead($tenant, $admin);

        $this->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'LOST', 'lost_reason' => 'NO_INSTALLMENT'])->assertOk();

        $row = $this->row($lead);
        $this->assertSame('No llega a la cuota', $row->lost_reason);
        $this->assertNotNull($row->lost_at);
        $this->assertFalse((bool) $row->is_open);
        $this->getJson('/api/v1/admin/leads/'.$lead)->assertOk()->assertJsonPath('data.lost_reason', 'No llega a la cuota');
        $this->assertSame([['result' => 'Motivo: No llega a la cuota', 'user_id' => $admin->id]], $this->discardNotes($lead));
        $this->getJson('/api/v1/admin/leads/'.$lead.'/follow-ups')->assertOk()->assertJsonFragment(['summary' => 'Lead descartado', 'result' => 'Motivo: No llega a la cuota']);
    }

    public function test_other_needs_its_text(): void
    {
        $tenant = $this->tenant();
        $admin = $this->user($tenant, RoleCode::TENANT_ADMIN);
        $lead = $this->lead($tenant, $admin);

        $this->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'LOST', 'lost_reason' => 'OTHER'])->assertUnprocessable()->assertJsonValidationErrors('lost_reason_detail');
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'LOST', 'lost_reason' => 'OTHER', 'lost_reason_detail' => '   '])->assertUnprocessable()->assertJsonValidationErrors('lost_reason_detail');
        $this->assertNull($this->row($lead)->lost_reason);

        $this->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'LOST', 'lost_reason' => 'OTHER', 'lost_reason_detail' => '  Se mudó a Salta  '])->assertOk();
        $this->assertSame('Otro: Se mudó a Salta', $this->row($lead)->lost_reason);

        // The text only matters for Otro: a listed reason ignores it.
        $other = $this->lead($tenant, $admin);
        $this->patchJson('/api/v1/admin/leads/'.$other, ['stage' => 'LOST', 'lost_reason' => 'COMPETITOR', 'lost_reason_detail' => 'ignorado'])->assertOk();
        $this->assertSame('Compró en la competencia', $this->row($other)->lost_reason);
    }

    public function test_creating_a_discarded_lead_needs_a_reason(): void
    {
        $tenant = $this->tenant();
        $admin = $this->user($tenant, RoleCode::TENANT_ADMIN);

        $this->as($tenant, $admin)->postJson('/api/v1/admin/leads', ['phone' => '+5491155569999', 'name' => 'Sin motivo', 'stage' => 'LOST'])
            ->assertUnprocessable()->assertJsonValidationErrors('lost_reason');
        $this->assertSame(0, DB::table('leads')->where('tenant_id', $tenant->id)->count());

        $lead = $this->lead($tenant, $admin, ['stage' => 'LOST', 'lost_reason' => 'LOCATION']);
        $this->assertSame('No le gustó la ubicación / el lugar', $this->row($lead)->lost_reason);
        $this->assertSame([['result' => 'Motivo: No le gustó la ubicación / el lugar', 'user_id' => $admin->id]], $this->discardNotes($lead));

        // Other stages ignore a stray reason.
        $won = $this->lead($tenant, $admin, ['stage' => 'WON', 'lost_reason' => 'LOCATION']);
        $this->assertNull($this->row($won)->lost_reason);
        $this->assertSame([], $this->discardNotes($won));
    }

    public function test_advisor_can_only_discard_own_leads(): void
    {
        $tenant = $this->tenant();
        $admin = $this->user($tenant, RoleCode::TENANT_ADMIN);
        $ana = $this->user($tenant, RoleCode::SALES_ADVISOR);
        $beto = $this->user($tenant, RoleCode::SALES_ADVISOR);
        $lead = $this->lead($tenant, $admin, ['agent_id' => $ana->public_id]);

        // Forbidden comes before the reason check: an outsider learns nothing from the validation.
        $this->as($tenant, $beto)->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'LOST'])->assertForbidden();
        $this->as($tenant, $beto)->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'LOST', 'lost_reason' => 'COMPETITOR'])->assertForbidden();
        $this->assertNull($this->row($lead)->lost_reason);
        $this->assertTrue((bool) $this->row($lead)->is_open);
        $this->assertSame([], $this->discardNotes($lead));

        $this->as($tenant, $ana)->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'LOST', 'lost_reason' => 'COMPETITOR'])->assertOk();
        $this->assertSame([['result' => 'Motivo: Compró en la competencia', 'user_id' => $ana->id]], $this->discardNotes($lead));
    }

    public function test_another_tenant_cannot_discard(): void
    {
        $tenant = $this->tenant();
        $outside = $this->tenant();
        $lead = $this->lead($tenant, $this->user($tenant, RoleCode::TENANT_ADMIN));

        $this->as($outside, $this->user($outside, RoleCode::TENANT_ADMIN));
        // Not found comes before the reason check, with or without a reason.
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'LOST'])->assertNotFound();
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'LOST', 'lost_reason' => 'COMPETITOR'])->assertNotFound();
        $this->assertNull($this->row($lead)->lost_reason);
        $this->assertSame([], $this->discardNotes($lead));
    }

    public function test_read_only_users_cannot_discard(): void
    {
        $tenant = $this->tenant();
        $lead = $this->lead($tenant, $this->user($tenant, RoleCode::TENANT_ADMIN));
        $viewer = $this->user($tenant, RoleCode::READ_ONLY);

        $this->as($tenant, $viewer)->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'LOST'])->assertForbidden();
        $this->as($tenant, $viewer)->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'LOST', 'lost_reason' => 'COMPETITOR'])->assertForbidden();
        $this->assertNull($this->row($lead)->lost_reason);
        $this->assertSame([], $this->discardNotes($lead));
    }

    public function test_the_stage_category_comes_from_the_own_tenant(): void
    {
        // Same stage code in two tenants: a discard in one, an open stage in the other.
        $lostHere = $this->tenant('LOST');
        $openThere = $this->tenant('OPEN');
        $lostAdmin = $this->user($lostHere, RoleCode::TENANT_ADMIN);
        $openAdmin = $this->user($openThere, RoleCode::TENANT_ADMIN);

        $this->as($lostHere, $lostAdmin)->postJson('/api/v1/admin/leads', ['phone' => '+5491155569901', 'name' => 'Cliente A', 'stage' => 'NO_INTEREST'])
            ->assertUnprocessable()->assertJsonValidationErrors('lost_reason');
        $created = $this->as($openThere, $openAdmin)->postJson('/api/v1/admin/leads', ['phone' => '+5491155569902', 'name' => 'Cliente B', 'stage' => 'NO_INTEREST'])
            ->assertCreated()->json('data.id');
        $this->assertNull($this->row($created)->lost_reason);
        $this->assertSame([], $this->discardNotes($created));

        $lostLead = $this->lead($lostHere, $lostAdmin);
        $openLead = $this->lead($openThere, $openAdmin);
        $this->as($lostHere, $lostAdmin)->patchJson('/api/v1/admin/leads/'.$lostLead, ['stage' => 'NO_INTEREST'])
            ->assertUnprocessable()->assertJsonValidationErrors('lost_reason');
        $this->as($openThere, $openAdmin)->patchJson('/api/v1/admin/leads/'.$openLead, ['stage' => 'NO_INTEREST'])->assertOk();
        $this->assertNull($this->row($openLead)->lost_reason);
        $this->assertSame([], $this->discardNotes($openLead));
    }

    public function test_reopening_clears_the_current_reason_but_keeps_the_history(): void
    {
        $tenant = $this->tenant();
        $admin = $this->user($tenant, RoleCode::TENANT_ADMIN);
        $lead = $this->lead($tenant, $admin);
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'LOST', 'lost_reason' => 'NO_DOWN_PAYMENT'])->assertOk();

        $this->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'NEW'])->assertOk();
        $row = $this->row($lead);
        $this->assertNull($row->lost_reason);
        $this->assertNull($row->lost_at);
        $this->getJson('/api/v1/admin/leads/'.$lead)->assertOk()->assertJsonPath('data.lost_reason', null);
        $this->assertSame([['result' => 'Motivo: No llega al anticipo', 'user_id' => $admin->id]], $this->discardNotes($lead));

        // Discarding again asks for a fresh reason and adds a second entry.
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'LOST'])->assertUnprocessable()->assertJsonValidationErrors('lost_reason');
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'LOST', 'lost_reason' => 'LOCATION'])->assertOk();
        $this->assertSame('No le gustó la ubicación / el lugar', $this->row($lead)->lost_reason);
        $this->assertSame(['Motivo: No llega al anticipo', 'Motivo: No le gustó la ubicación / el lugar'], array_column($this->discardNotes($lead), 'result'));
    }

    public function test_editing_a_discarded_lead_without_moving_it_needs_no_new_reason(): void
    {
        $tenant = $this->tenant();
        $admin = $this->user($tenant, RoleCode::TENANT_ADMIN);
        $lead = $this->lead($tenant, $admin);
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'LOST', 'lost_reason' => 'COMPETITOR'])->assertOk();

        $this->patchJson('/api/v1/admin/leads/'.$lead, ['notes' => 'Volver a llamar en marzo'])->assertOk();
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'LOST', 'notes' => 'Sigue igual'])->assertOk();
        // Between two LOST-category stages it is still the same discard: no second reason, no second entry.
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['stage' => 'NO_INTEREST'])->assertOk();

        $this->assertSame('Compró en la competencia', $this->row($lead)->lost_reason);
        $this->assertCount(1, $this->discardNotes($lead));
    }

    public function test_the_list_returns_the_reason(): void
    {
        $tenant = $this->tenant();
        $admin = $this->user($tenant, RoleCode::TENANT_ADMIN);
        $lead = $this->lead($tenant, $admin, ['stage' => 'LOST', 'lost_reason' => 'NO_INSTALLMENT']);

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->getJson('/api/v1/admin/leads')->assertOk()->json('data');
        $listed = collect($rows)->firstWhere('id', $lead);
        $this->assertSame('No llega a la cuota', $listed['lost_reason']);
    }
}
