<?php

namespace Tests\Feature\CRM;

use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Tenancy\Models\Tenant;
use App\Jobs\SendWebPush;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PortfolioAlertsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_expiring_expired_and_reassigned_notifications_are_durable_and_idempotent(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 9)->setTime(15, 0));
        [$tenant, $owner, $lead] = $this->fixture(now()->addDay()->format('Y-m-d H:i:s.v'));
        [, $expiredOwner] = $this->fixture(now()->subDay()->format('Y-m-d H:i:s.v'));
        $this->artisan('everprop:portfolio:alerts')->assertSuccessful();
        $this->artisan('everprop:portfolio:alerts')->assertSuccessful();
        self::assertSame(1, $owner->notifications()->count());
        self::assertSame('PORTFOLIO_EXPIRING', $owner->notifications()->first()->data['event_type']);
        self::assertSame('PORTFOLIO_EXPIRED', $expiredOwner->notifications()->first()->data['event_type']);
        $owner->notifications()->delete();
        $this->artisan('everprop:portfolio:alerts')->assertSuccessful();
        self::assertSame(0, $owner->notifications()->count());
        $newOwner = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        DB::table('leads')->where('tenant_id', $tenant->id)->where('id', $lead)->update(['assigned_user_id' => $newOwner->id]);
        DB::table('lead_portfolios')->where('tenant_id', $tenant->id)->where('lead_id', $lead)->update(['owner_user_id' => $newOwner->id]);
        $this->artisan('everprop:portfolio:alerts')->assertSuccessful();
        self::assertSame(1, $newOwner->notifications()->count());
        self::assertSame(0, $owner->notifications()->count());
        DB::table('lead_portfolios')->where('tenant_id', $tenant->id)->where('lead_id', $lead)->update(['cycle' => 2]);
        $this->artisan('everprop:portfolio:alerts')->assertSuccessful();
        self::assertSame(2, $newOwner->notifications()->count());
    }

    public function test_removed_inactive_or_mismatched_owners_never_receive_alerts(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 9)->setTime(15, 0));
        [$tenant, $owner, $lead] = $this->fixture(now()->addDay()->format('Y-m-d H:i:s.v'));
        [, $otherOwner] = $this->fixture(now()->addMonth()->format('Y-m-d H:i:s.v'));
        DB::table('lead_portfolios')->where('tenant_id', $tenant->id)->where('lead_id', $lead)->update(['removed_at' => now()]);
        $this->artisan('everprop:portfolio:alerts')->assertSuccessful();
        self::assertSame(0, $owner->notifications()->count());
        self::assertSame(0, $otherOwner->notifications()->count());
        DB::table('lead_portfolios')->where('tenant_id', $tenant->id)->where('lead_id', $lead)->update(['removed_at' => null]);
        DB::table('leads')->where('tenant_id', $tenant->id)->where('id', $lead)->update(['assigned_user_id' => null]);
        $this->artisan('everprop:portfolio:alerts')->assertSuccessful();
        self::assertSame(0, $owner->notifications()->count());
        DB::table('leads')->where('tenant_id', $tenant->id)->where('id', $lead)->update(['assigned_user_id' => $owner->id]);
        DB::table('users')->where('tenant_id', $tenant->id)->where('id', $owner->id)->update(['status' => 'DISABLED']);
        $this->artisan('everprop:portfolio:alerts')->assertSuccessful();
        self::assertSame(0, $owner->notifications()->count());
        self::assertSame(0, DB::table('lead_portfolio_alerts')->where('tenant_id', $tenant->id)->count());
    }

    public function test_failed_notification_rolls_back_claim_and_can_be_retried(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 9)->setTime(15, 0));
        [$tenant, $owner] = $this->fixture(now()->addDay()->format('Y-m-d H:i:s.v'));
        Event::listen(NotificationSending::class, function () {
            throw new \RuntimeException('Synthetic notification failure');
        });
        try {
            $this->artisan('everprop:portfolio:alerts')->run();
            self::fail('Expected notification failure');
        } catch (\RuntimeException $error) {
            self::assertSame('Synthetic notification failure', $error->getMessage());
        } finally {
            Event::forget(NotificationSending::class);
        }
        self::assertSame(0, DB::table('lead_portfolio_alerts')->where('tenant_id', $tenant->id)->count());
        self::assertSame(0, $owner->notifications()->count());
        $this->artisan('everprop:portfolio:alerts')->assertSuccessful();
        self::assertSame(1, $owner->notifications()->count());
    }

    public function test_renewal_changes_the_receipt_expiry_and_old_protection_is_not_renotified(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 9)->setTime(15, 0));
        [$tenant, $owner, $lead] = $this->fixture(now()->addDay()->format('Y-m-d H:i:s.v'));
        $this->artisan('everprop:portfolio:alerts')->assertSuccessful();
        DB::table('lead_portfolios')->where('tenant_id', $tenant->id)->where('lead_id', $lead)
            ->update(['expires_at' => now()->addMonth()->format('Y-m-d H:i:s.v')]);
        $this->artisan('everprop:portfolio:alerts')->assertSuccessful();
        self::assertSame(1, $owner->notifications()->count());
        $nextExpiry = now()->addDays(2)->format('Y-m-d H:i:s.v');
        DB::table('lead_portfolios')->where('tenant_id', $tenant->id)->where('lead_id', $lead)->update(['expires_at' => $nextExpiry]);
        $this->artisan('everprop:portfolio:alerts')->assertSuccessful();
        $this->artisan('everprop:portfolio:alerts')->assertSuccessful();
        self::assertSame(2, $owner->notifications()->count());
        self::assertSame(2, DB::table('lead_portfolio_alerts')->where('tenant_id', $tenant->id)->count());
    }

    public function test_a_renewal_after_chunk_read_is_rechecked_before_claiming_an_alert(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 9)->setTime(15, 0));
        [$tenant, $owner, $lead] = $this->fixture(now()->addDay()->format('Y-m-d H:i:s.v'));
        $renewed = false;
        DB::listen(function (QueryExecuted $query) use ($tenant, $lead, &$renewed): void {
            if (! $renewed && str_contains($query->sql, 'from `lead_portfolios`') && str_contains($query->sql, 'order by `id` asc')) {
                $renewed = true;
                DB::table('lead_portfolios')->where('tenant_id', $tenant->id)->where('lead_id', $lead)
                    ->update(['expires_at' => now()->addMonth()->format('Y-m-d H:i:s.v')]);
            }
        });
        $this->artisan('everprop:portfolio:alerts')->assertSuccessful();
        self::assertTrue($renewed);
        self::assertSame(0, $owner->notifications()->count());
        self::assertSame(0, DB::table('lead_portfolio_alerts')->where('tenant_id', $tenant->id)->count());
    }

    public function test_a_failure_after_database_notification_persistence_rolls_back_both_rows(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 9)->setTime(15, 0));
        [$tenant, $owner] = $this->fixture(now()->addDay()->format('Y-m-d H:i:s.v'));
        Event::listen(NotificationSent::class, function () {
            throw new \RuntimeException('Synthetic post-persistence failure');
        });
        try {
            $this->artisan('everprop:portfolio:alerts')->run();
            self::fail('Expected post-persistence failure');
        } catch (\RuntimeException $error) {
            self::assertSame('Synthetic post-persistence failure', $error->getMessage());
        } finally {
            Event::forget(NotificationSent::class);
        }
        self::assertSame(0, DB::table('lead_portfolio_alerts')->where('tenant_id', $tenant->id)->count());
        self::assertSame(0, $owner->notifications()->count());
        $this->artisan('everprop:portfolio:alerts')->assertSuccessful();
        self::assertSame(1, $owner->notifications()->count());
    }

    public function test_receipt_foreign_keys_reject_another_tenants_lead_or_owner(): void
    {
        [$tenant, $owner, $lead] = $this->fixture(now()->addDay()->format('Y-m-d H:i:s.v'));
        [, $foreignOwner, $foreignLead] = $this->fixture(now()->addDay()->format('Y-m-d H:i:s.v'));
        foreach ([[$foreignLead, $owner->id], [$lead, $foreignOwner->id]] as [$leadId, $userId]) {
            try {
                DB::table('lead_portfolio_alerts')->insert(['tenant_id' => $tenant->id, 'lead_id' => $leadId, 'user_id' => $userId,
                    'cycle' => 1, 'expires_at' => now()->addDay(), 'kind' => 'EXPIRING']);
                self::fail('Cross-tenant receipt must fail');
            } catch (QueryException $error) {
                self::assertSame('23000', $error->getCode());
            }
        }
        self::assertSame(0, DB::table('lead_portfolio_alerts')->where('tenant_id', $tenant->id)->count());
    }

    public function test_disabled_tenants_and_deleted_leads_or_owners_never_get_receipts(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 9)->setTime(15, 0));
        [$tenant, $owner, $lead] = $this->fixture(now()->addDay()->format('Y-m-d H:i:s.v'));
        DB::table('tenants')->where('id', $tenant->id)->update(['status' => 'SUSPENDED']);
        $this->artisan('everprop:portfolio:alerts')->assertSuccessful();
        DB::table('tenants')->where('id', $tenant->id)->update(['status' => 'ACTIVE']);
        DB::table('leads')->where('tenant_id', $tenant->id)->where('id', $lead)->update(['deleted_at' => now()]);
        $this->artisan('everprop:portfolio:alerts')->assertSuccessful();
        DB::table('leads')->where('tenant_id', $tenant->id)->where('id', $lead)->update(['deleted_at' => null]);
        DB::table('users')->where('tenant_id', $tenant->id)->where('id', $owner->id)->update(['deleted_at' => now()]);
        $this->artisan('everprop:portfolio:alerts')->assertSuccessful();
        self::assertSame(0, $owner->notifications()->count());
        self::assertSame(0, DB::table('lead_portfolio_alerts')->where('tenant_id', $tenant->id)->count());
    }

    public function test_custom_won_or_lost_stage_does_not_notify_even_if_open_flag_is_stale(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 9)->setTime(15, 0));
        foreach (['WON', 'LOST'] as $category) {
            [$tenant, $owner, $lead] = $this->fixture(now()->addDay()->format('Y-m-d H:i:s.v'));
            $stage = DB::table('pipeline_stages')->insertGetId(['tenant_id' => $tenant->id, 'code' => 'CUSTOM_'.$category, 'name' => 'Custom closed', 'category' => $category, 'position' => 2]);
            DB::table('leads')->where('tenant_id', $tenant->id)->where('id', $lead)->update(['stage_id' => $stage, 'is_open' => true]);
            $before = DB::table('lead_portfolios')->where('tenant_id', $tenant->id)->where('lead_id', $lead)->first();
            $this->artisan('everprop:portfolio:alerts')->assertSuccessful();
            self::assertSame(0, $owner->notifications()->count());
            self::assertSame(0, DB::table('lead_portfolio_alerts')->where('tenant_id', $tenant->id)->count());
            self::assertEquals($before, DB::table('lead_portfolios')->where('tenant_id', $tenant->id)->where('lead_id', $lead)->first());
        }
    }

    public function test_closed_won_or_lost_leads_do_not_get_expiration_reminders_or_change_evidence(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 9)->setTime(15, 0));
        foreach (['WON', 'LOST'] as $code) {
            [$tenant, $owner, $lead] = $this->fixture(now()->addDay()->format('Y-m-d H:i:s.v'));
            $stage = DB::table('pipeline_stages')->insertGetId(['tenant_id' => $tenant->id, 'code' => $code, 'name' => $code, 'category' => $code, 'position' => 2]);
            DB::table('leads')->where('tenant_id', $tenant->id)->where('id', $lead)->update(['stage_id' => $stage, 'is_open' => false]);
            $before = DB::table('lead_portfolios')->where('tenant_id', $tenant->id)->where('lead_id', $lead)->first();
            $this->artisan('everprop:portfolio:alerts')->assertSuccessful();
            self::assertSame(0, $owner->notifications()->count());
            self::assertSame(0, DB::table('lead_portfolio_alerts')->where('tenant_id', $tenant->id)->count());
            self::assertEquals($before, DB::table('lead_portfolios')->where('tenant_id', $tenant->id)->where('lead_id', $lead)->first());
        }
    }

    public function test_portfolio_push_uses_generic_text_and_keeps_its_same_origin_link(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 9)->setTime(15, 0));
        [$tenant, $owner, $lead] = $this->fixture(now()->addDay()->format('Y-m-d H:i:s.v'));
        $this->artisan('everprop:portfolio:alerts')->assertSuccessful();
        $notification = $owner->notifications()->sole();
        $payload = (new SendWebPush((int) $tenant->id, (int) $owner->id, $notification->id))->payload('QA tenant', $notification->id, $notification->data);
        self::assertStringNotContainsString('QA portfolio', json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertSame('Una protección de tu cartera está por vencer. Revisá el cliente en el panel.', $payload['body']);
        self::assertSame('/admin/leads/'.DB::table('leads')->where('tenant_id', $tenant->id)->where('id', $lead)->value('public_id'), $payload['url']);
        $unsafe = (new SendWebPush((int) $tenant->id, (int) $owner->id, $notification->id))->payload('QA tenant', $notification->id, array_replace($notification->data, ['action_url' => 'https://outside.example']));
        self::assertSame('/admin/notifications', $unsafe['url']);
    }

    /** @return array{Tenant,User,int} */
    private function fixture(string $expires): array
    {
        $tenant = Tenant::factory()->create(['timezone' => 'America/Argentina/Buenos_Aires']);
        $owner = User::factory()->for($tenant)->create(['role_code' => RoleCode::SALES_ADVISOR->value]);
        $contact = DB::table('contacts')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'display_name' => 'QA portfolio', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $stage = DB::table('pipeline_stages')->insertGetId(['tenant_id' => $tenant->id, 'code' => 'NEW', 'name' => 'New', 'category' => 'OPEN', 'position' => 1]);
        $lead = DB::table('leads')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'contact_id' => $contact, 'stage_id' => $stage, 'assigned_user_id' => $owner->id, 'source_channel' => 'WEB_FORM', 'source_kind' => 'CONTACT_FORM', 'title' => 'QA portfolio', 'first_touch_at' => now(), 'last_touch_at' => now()]);
        DB::table('lead_portfolios')->insert(['tenant_id' => $tenant->id, 'lead_id' => $lead, 'owner_user_id' => $owner->id, 'cycle' => 1, 'version' => 1, 'added_at' => now(), 'expires_at' => $expires, 'last_follow_up_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return [$tenant, $owner, $lead];
    }
}
