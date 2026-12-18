<?php

namespace Tests\Feature\CRM;

use App\Domain\CRM\Services\CreateOrGetOpenLeadProcedure;
use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Conversations\ConversationTestSupport;
use Tests\TestCase;

/** Stored procedure commits; synthetic tenant rows are cleaned instead of wrapping tests in a transaction. */
final class ReturningLeadRoutingTest extends TestCase
{
    use ConversationTestSupport;

    /** @var list<int> */
    private array $tenants = [];

    protected function tearDown(): void
    {
        $this->deleteSyntheticTenants($this->tenants);
        parent::tearDown();
    }

    /** @return list<array{string}> */
    public static function channels(): array
    {
        return [['WEB_FORM'], ['WEB_CHAT'], ['WHATSAPP'], ['INSTAGRAM_DM']];
    }

    #[DataProvider('channels')]
    public function test_discarded_contact_returns_through_the_rotation(string $channel): void
    {
        [$tenant, $oldOwner, $next, $contact, $pool] = $this->fixture();
        $discarded = $this->lead($tenant, $contact, $oldOwner, 'LOST');
        $result = $this->route($tenant, $contact, $channel);
        $this->assertTrue($result['created']);
        $this->assertSame($next->id, $result['assigned_user_id']);
        $this->assertNotSame($discarded, $result['lead_id']);
        $lead = DB::table('leads')->where('tenant_id', $tenant->id)->where('id', $result['lead_id'])->sole();
        $this->assertSame('ROUND_ROBIN', $lead->assignment_method);
        $this->assertSame($pool, (int) $lead->assignment_pool_id);
        $this->assertSame(2, (int) DB::table('assignment_pools')->where('tenant_id', $tenant->id)->where('id', $pool)->value('cursor_position'));
        $this->assertSame($oldOwner->id, (int) DB::table('leads')->where('id', $discarded)->value('assigned_user_id'));
        $this->assertSame('INITIAL_ROUND_ROBIN', DB::table('lead_assignments')->where('tenant_id', $tenant->id)->where('lead_id', $lead->id)->value('reason_code'));
    }

    public function test_custom_discarded_stage_uses_its_lost_category_not_its_code(): void
    {
        [$tenant, $oldOwner, $next, $contact] = $this->fixture();
        $id = $this->lead($tenant, $contact, $oldOwner, 'LOST');
        DB::table('pipeline_stages')->where('tenant_id', $tenant->id)->where('code', 'LOST')->update(['code' => 'NO_INTEREST']);
        $this->assertSame($next->id, $this->route($tenant, $contact)['assigned_user_id']);
        $this->assertSame($oldOwner->id, (int) DB::table('leads')->where('id', $id)->value('assigned_user_id'));
    }

    public function test_rotation_still_honors_daily_capacity_and_can_select_the_previous_owner_by_turn(): void
    {
        [$tenant, $oldOwner, $next, $contact] = $this->fixture();
        $this->lead($tenant, $contact, $oldOwner, 'LOST');
        DB::table('assignment_pool_members')->where('tenant_id', $tenant->id)->where('user_id', $next->id)
            ->update(['daily_capacity' => 1, 'assigned_today' => 1, 'assigned_date' => now('UTC')->toDateString()]);
        $result = $this->route($tenant, $contact);
        $this->assertSame($oldOwner->id, $result['assigned_user_id']);
        $this->assertSame('ROUND_ROBIN', DB::table('leads')->where('id', $result['lead_id'])->value('assignment_method'));
        $this->assertSame(1, (int) DB::table('assignment_pool_members')->where('tenant_id', $tenant->id)->where('user_id', $oldOwner->id)->value('total_assigned'));
    }

    public function test_open_lead_keeps_its_owner_and_does_not_advance_rotation(): void
    {
        [$tenant, $oldOwner, , $contact, $pool] = $this->fixture();
        $id = $this->lead($tenant, $contact, $oldOwner, 'NEW');
        $result = $this->route($tenant, $contact);
        $this->assertFalse($result['created']);
        $this->assertSame($id, $result['lead_id']);
        $this->assertSame($oldOwner->id, $result['assigned_user_id']);
        $this->assertSame(1, (int) DB::table('assignment_pools')->where('id', $pool)->value('cursor_position'));
    }

    public function test_latest_discarded_unassigned_lead_does_not_resurrect_an_older_owner(): void
    {
        [$tenant, $oldOwner, $next, $contact] = $this->fixture();
        $this->lead($tenant, $contact, $oldOwner, 'WON');
        $this->lead($tenant, $contact, null, 'LOST');
        $this->assertSame($next->id, $this->route($tenant, $contact)['assigned_user_id']);
    }

    public function test_inactive_latest_owner_does_not_resurrect_an_older_active_owner(): void
    {
        [$tenant, $oldOwner, $next, $contact] = $this->fixture();
        $this->lead($tenant, $contact, $oldOwner, 'WON');
        $inactive = User::factory()->for($tenant)->disabled()->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $this->lead($tenant, $contact, $inactive, 'WON');
        $this->assertSame($next->id, $this->route($tenant, $contact)['assigned_user_id']);
    }

    public function test_closed_non_discarded_lead_retains_existing_sticky_owner_behavior(): void
    {
        [$tenant, $oldOwner, , $contact] = $this->fixture();
        $this->lead($tenant, $contact, $oldOwner, 'WON');
        $result = $this->route($tenant, $contact);
        $this->assertSame($oldOwner->id, $result['assigned_user_id']);
        $this->assertSame('MANUAL', DB::table('leads')->where('id', $result['lead_id'])->value('assignment_method'));
    }

    public function test_no_eligible_advisor_keeps_the_unassigned_event_and_history(): void
    {
        [$tenant, $oldOwner, , $contact, $pool] = $this->fixture();
        $this->lead($tenant, $contact, $oldOwner, 'LOST');
        DB::table('assignment_pool_members')->where('tenant_id', $tenant->id)->where('pool_id', $pool)->update(['status' => 'PAUSED']);
        $result = $this->route($tenant, $contact);
        $this->assertNull($result['assigned_user_id']);
        $this->assertSame('UNASSIGNED', DB::table('lead_assignments')->where('tenant_id', $tenant->id)->where('lead_id', $result['lead_id'])->value('reason_code'));
        $this->assertSame('LEAD_CREATED_UNASSIGNED', DB::table('domain_outbox')->where('tenant_id', $tenant->id)->where('aggregate_id', $result['lead_id'])->value('event_type'));
    }

    public function test_manual_phone_reentry_stays_with_the_advisor_loading_it(): void
    {
        Notification::fake();
        [$tenant, $oldOwner, $loadingAdvisor, $contact, $pool] = $this->fixture();
        $this->lead($tenant, $contact, $oldOwner, 'LOST');
        $phone = '+5491155550234';
        DB::table('contacts')->where('tenant_id', $tenant->id)->where('id', $contact)->update(['phone_e164' => $phone]);
        DB::table('contact_identities')->insert(['tenant_id' => $tenant->id, 'contact_id' => $contact,
            'channel_type' => 'PHONE', 'provider_scope_id' => '', 'provider_user_id' => $phone,
            'first_seen_at' => now(), 'last_seen_at' => now()]);
        $id = $this->actingAs($loadingAdvisor)->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/v1/admin/leads', ['phone' => '11 5555-0234', 'name' => 'Returning QA'])
            ->assertCreated()->json('data.id');
        $lead = DB::table('leads')->where('tenant_id', $tenant->id)->where('public_id', $id)->sole();
        $this->assertSame($contact, (int) $lead->contact_id);
        $this->assertSame($loadingAdvisor->id, (int) $lead->assigned_user_id);
        $this->assertSame('MANUAL', $lead->assignment_method);
        $this->assertSame(1, (int) DB::table('assignment_pools')->where('id', $pool)->value('cursor_position'));
    }

    public function test_foreign_contact_is_rejected_without_advancing_either_tenants_rotation(): void
    {
        [$a, , , $contact, $poolA] = $this->fixture();
        [$b, , , , $poolB] = $this->fixture();
        try {
            $this->route($b, $contact);
            $this->fail('A foreign contact must not be routed.');
        } catch (PDOException $exception) {
            $this->assertStringContainsString('45000', $exception->getMessage());
        }
        $this->assertSame(0, DB::table('leads')->whereIn('tenant_id', [$a->id, $b->id])->count());
        $this->assertSame([1, 1], DB::table('assignment_pools')->whereIn('id', [$poolA, $poolB])->orderBy('id')->pluck('cursor_position')->map(fn ($value) => (int) $value)->all());
    }

    /** @return array{Tenant, User, User, int, int} */
    private function fixture(): array
    {
        $tenant = Tenant::factory()->create();
        $this->tenants[] = (int) $tenant->id;
        $old = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $next = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $position = 0;
        foreach (['NEW' => 'OPEN', 'LOST' => 'LOST', 'WON' => 'WON'] as $code => $category) {
            DB::table('pipeline_stages')->insert(['tenant_id' => $tenant->id, 'code' => $code, 'name' => $code, 'category' => $category, 'position' => ++$position, 'is_active' => true]);
        }
        $contact = (int) DB::table('contacts')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'display_name' => 'Returning QA', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $pool = (int) DB::table('assignment_pools')->insertGetId(['tenant_id' => $tenant->id, 'name' => 'QA rotation', 'purpose_code' => 'NEW_LEADS', 'strategy' => 'ROUND_ROBIN', 'is_default' => 1, 'status' => 'ACTIVE', 'cursor_position' => 1]);
        foreach ([$old, $next] as $index => $user) {
            DB::table('assignment_pool_members')->insert(['tenant_id' => $tenant->id, 'pool_id' => $pool, 'user_id' => $user->id, 'position' => $index + 1, 'status' => 'ACTIVE']);
        }

        return [$tenant, $old, $next, $contact, $pool];
    }

    private function lead(Tenant $tenant, int $contact, ?User $owner, string $code): int
    {
        return (int) DB::table('leads')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'contact_id' => $contact,
            'stage_id' => DB::table('pipeline_stages')->where('tenant_id', $tenant->id)->where('code', $code)->value('id'),
            'assigned_user_id' => $owner?->id, 'is_open' => $code === 'NEW', 'source_channel' => 'WEB_FORM', 'source_kind' => 'CONTACT_FORM',
            'title' => 'Returning QA', 'first_touch_at' => now(), 'last_touch_at' => now(), 'created_at' => '2026-12-09 10:00:00.000']);
    }

    /** @return array{lead_id: int, assigned_user_id: ?int, created: bool} */
    private function route(Tenant $tenant, int $contact, string $channel = 'WEB_FORM'): array
    {
        return app(CreateOrGetOpenLeadProcedure::class)->execute((int) $tenant->id, $contact, $channel, 'CONTACT_FORM', 'Returning QA', 'NORMAL', CarbonImmutable::now('UTC'));
    }
}
