<?php

namespace Tests\Feature\AgentRuntime;

use App\Domain\AgentRuntime\Jobs\RunAgentJob;
use App\Domain\AgentRuntime\VisitRequests\VisitRequestAlerts;
use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Tenancy\Models\Tenant;
use App\Jobs\SendWebPush;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Feature\Conversations\ConversationTestSupport;
use Tests\TestCase;

/** EVP-342: a visit request reaches the people who can confirm it, once, and never names the client. */
final class VisitRequestAlertsTest extends TestCase
{
    use ConversationTestSupport, DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['conversations.web_rate_limit_per_minute' => 10_000, 'conversations.ai_enabled' => false]);
        Queue::fake([RunAgentJob::class, SendWebPush::class]);
        $this->travelTo(CarbonImmutable::parse('2026-12-22 15:00', 'America/Argentina/Jujuy'));
    }

    public function test_an_unassigned_request_alerts_the_sales_team_of_that_tenant_once(): void
    {
        [$tenant, $request] = $this->request();
        [$other] = $this->request();
        $team = [$this->user($tenant, RoleCode::SALES_ADVISOR), $this->user($tenant, RoleCode::SALES_MANAGER), $this->user($tenant, RoleCode::TENANT_ADMIN)];
        $outside = [$this->user($tenant, RoleCode::READ_ONLY), $this->user($tenant, RoleCode::ASSISTANT_TESTER), $this->user($other, RoleCode::SALES_ADVISOR),
            User::factory()->for($tenant)->disabled()->create(['role_code' => RoleCode::SALES_ADVISOR->value])];

        $this->alert($request);
        $this->alert($request);

        foreach ($team as $user) {
            $alert = $this->alerts($user)[0];
            $this->assertSame(['VISIT_REQUESTED', 'Pidieron visitar Lote 1 el miércoles 23/12 a las 10:00.'], [$alert['event_type'], $alert['message']]);
            $this->assertStringNotContainsString('Ana', json_encode($alert, JSON_THROW_ON_ERROR));
            $this->assertCount(1, $this->alerts($user));
        }
        foreach ($outside as $user) {
            $this->assertSame([], $this->alerts($user));
        }
        $push = (new SendWebPush($tenant->id, $team[0]->id, 'id'))->payload('Bellomo', 'id', $this->alerts($team[0])[0]);
        $this->assertSame(['title' => 'Bellomo', 'body' => 'Un cliente pidió una visita. Confirmala o proponé otro horario.',
            'tag' => 'visit_requested', 'url' => '/admin/solicitudes-visita'], $push);
    }

    public function test_an_assigned_request_alerts_its_advisor_and_supervisors_if_that_advisor_left(): void
    {
        [$tenant, $request] = $this->request();
        [$owner, $other, $manager] = [$this->user($tenant, RoleCode::SALES_ADVISOR), $this->user($tenant, RoleCode::SALES_ADVISOR), $this->user($tenant, RoleCode::SALES_MANAGER)];
        DB::table('conversations')->where('id', $request->conversation_id)->update(['assigned_user_id' => $owner->id]);

        $this->alert($request);
        $this->assertSame([1, 0, 0], array_map(fn (User $u) => count($this->alerts($u)), [$owner, $other, $manager]));

        $owner->forceFill(['status' => 'DISABLED'])->save();
        $this->alert($request);
        $this->assertSame([1, 0, 1], array_map(fn (User $u) => count($this->alerts($u)), [$owner, $other, $manager]));
    }

    public function test_assistant_test_sessions_and_web_floods_do_not_alert(): void
    {
        [$tenant, $request] = $this->request();
        $advisor = $this->user($tenant, RoleCode::SALES_ADVISOR);
        config(['conversations.web_new_conversation_alerts_per_10_minutes' => 1]);
        RateLimiter::hit('visit-alert:'.$tenant->id, 600);
        $this->alert($request);
        $this->assertSame([], $this->alerts($advisor));
        RateLimiter::clear('visit-alert:'.$tenant->id);
        DB::table('assistant_test_sessions')->insert(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'conversation_id' => $request->conversation_id]);
        $this->alert($request);
        $this->travel(2)->hours();
        $this->artisan('everprop:visit-requests:remind')->assertSuccessful();

        $this->assertSame([], $this->alerts($advisor));
    }

    public function test_a_waiting_request_is_reminded_once_to_its_advisor_and_supervisors(): void
    {
        [$tenant, $request] = $this->request();
        [$owner, $other, $manager] = [$this->user($tenant, RoleCode::SALES_ADVISOR), $this->user($tenant, RoleCode::SALES_ADVISOR), $this->user($tenant, RoleCode::SALES_MANAGER)];
        DB::table('conversations')->where('id', $request->conversation_id)->update(['assigned_user_id' => $owner->id]);

        $this->travel(59)->minutes();
        $this->artisan('everprop:visit-requests:remind')->assertSuccessful();
        $this->assertSame([], $this->alerts($owner));

        $this->travel(2)->minutes();
        $this->artisan('everprop:visit-requests:remind')->assertSuccessful();
        $this->travel(1)->hours();
        $this->artisan('everprop:visit-requests:remind')->assertSuccessful();

        $this->assertSame([1, 0, 1], array_map(fn (User $u) => count($this->alerts($u)), [$owner, $other, $manager]));
        $this->assertSame(['VISIT_REQUEST_REMINDER', 'Una visita sigue sin confirmar'], [$this->alerts($manager)[0]['event_type'], $this->alerts($manager)[0]['title']]);
        $this->assertTrue(collect(app(Schedule::class)->events())->contains(fn ($e) => str_contains((string) $e->command, 'everprop:visit-requests:remind')));
    }

    public function test_reminders_wait_for_opening_time_skip_expired_or_answered_requests_and_stay_until_each_is_answered(): void
    {
        [$tenant, $first] = $this->request();
        $manager = $this->user($tenant, RoleCode::SALES_MANAGER);
        $day = [['09:00', '18:00']];
        $tenant->forceFill(['settings_json' => ['conversations' => ['business_hours' => array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri'], $day) + ['sat' => [], 'sun' => []]]]])->save();
        $this->copy($first, ['public_id' => $second = (string) Str::uuid()]);
        $this->copy($first, ['status' => 'DECLINED']);
        $this->copy($first, ['preferred_slots_json' => $this->slots('2026-12-22 17:00')]);

        $this->travelTo(CarbonImmutable::parse('2026-12-22 22:00', 'America/Argentina/Jujuy'));
        $this->artisan('everprop:visit-requests:remind')->assertSuccessful();
        $this->assertSame([], $this->alerts($manager));

        $this->travelTo(CarbonImmutable::parse('2026-12-23 09:05', 'America/Argentina/Jujuy'));
        $this->artisan('everprop:visit-requests:remind')->assertSuccessful();
        $this->assertSame(2, $manager->unreadNotifications()->count());

        $this->actingAs($manager)->withHeaders($this->tenantHeaders($tenant))->postJson("/api/v1/admin/visit-requests/{$first->public_id}/decline")->assertOk();
        $this->assertSame(1, $manager->unreadNotifications()->count());
        $this->postJson("/api/v1/admin/visit-requests/{$second}/decline")->assertOk();
        $this->assertSame(0, $manager->unreadNotifications()->count());
    }

    public function test_a_visit_about_to_start_is_reminded_without_waiting_an_hour(): void
    {
        [$tenant, $request] = $this->request();
        $advisor = $this->user($tenant, RoleCode::SALES_ADVISOR);
        DB::table('visit_requests')->where('id', $request->id)->update(['preferred_slots_json' => $this->slots('2026-12-22 16:05')]);

        $this->travel(14)->minutes();
        $this->artisan('everprop:visit-requests:remind')->assertSuccessful();
        $this->assertSame([], $this->alerts($advisor));

        $this->travel(2)->minutes();
        $this->artisan('everprop:visit-requests:remind')->assertSuccessful();
        $this->assertCount(1, $this->alerts($advisor));
    }

    public function test_an_advisor_who_would_be_refused_is_not_the_one_told(): void
    {
        [$tenant, $request] = $this->request();
        [$advisor, $leadOwner, $manager] = [$this->user($tenant, RoleCode::SALES_ADVISOR), $this->user($tenant, RoleCode::SALES_ADVISOR), $this->user($tenant, RoleCode::SALES_MANAGER)];
        $stage = DB::table('pipeline_stages')->insertGetId(['tenant_id' => $tenant->id, 'code' => 'NEW', 'name' => 'New', 'category' => 'OPEN', 'position' => 1]);
        $lead = DB::table('leads')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'contact_id' => $request->contact_id, 'stage_id' => $stage,
            'assigned_user_id' => $leadOwner->id, 'source_channel' => 'WEB_CHAT', 'source_kind' => 'CONVERSATION', 'title' => 'Consulta', 'first_touch_at' => now(), 'last_touch_at' => now()]);
        $agent = DB::table('chatbot_agents')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'name' => 'Asistente', 'mode' => 'AI', 'status' => 'ACTIVE', 'prompt_version' => 'test']);
        DB::table('chatbot_sessions')->insert(['tenant_id' => $tenant->id, 'conversation_id' => $request->conversation_id, 'lead_id' => $lead, 'status' => 'ACTIVE',
            'chatbot_agent_id' => $agent, 'started_at' => now(), 'last_activity_at' => now()]);

        $this->alert($request);
        $this->assertSame([0, 1, 1], array_map(fn (User $u) => count($this->alerts($u)), [$advisor, $leadOwner, $manager]));

        DB::table('notifications')->delete();
        DB::table('conversations')->where('id', $request->conversation_id)->update(['assigned_user_id' => $advisor->id]);
        $this->alert($request);
        $this->assertSame([0, 0, 1], array_map(fn (User $u) => count($this->alerts($u)), [$advisor, $leadOwner, $manager]));
    }

    public function test_a_reminder_that_could_not_be_stored_is_tried_again(): void
    {
        [$tenant] = $this->request();
        $advisor = $this->user($tenant, RoleCode::SALES_ADVISOR);
        $this->travel(61)->minutes();
        Event::listen(NotificationSending::class, fn () => throw new \RuntimeException('down'));

        $this->artisan('everprop:visit-requests:remind')->assertSuccessful();
        $this->assertSame([], $this->alerts($advisor));
        Event::forget(NotificationSending::class);
        $this->artisan('everprop:visit-requests:remind')->assertSuccessful();
        $this->assertCount(1, $this->alerts($advisor));
    }

    public function test_a_request_made_before_a_long_closure_is_still_reminded_once(): void
    {
        [$tenant, $request] = $this->request();
        $advisor = $this->user($tenant, RoleCode::SALES_ADVISOR);
        DB::table('visit_requests')->where('id', $request->id)->update(['preferred_slots_json' => $this->slots('2027-01-10 10:00')]);

        $this->travel(12)->days();
        $this->artisan('everprop:visit-requests:remind')->assertSuccessful();
        $this->artisan('everprop:visit-requests:remind')->assertSuccessful();

        $this->assertCount(1, $this->alerts($advisor));
    }

    public function test_a_broken_push_queue_neither_loses_the_alerts_nor_skips_the_next_person(): void
    {
        [$tenant, $request] = $this->request();
        $team = [$this->user($tenant, RoleCode::SALES_ADVISOR), $this->user($tenant, RoleCode::SALES_MANAGER)];
        Queue::fake([RunAgentJob::class]);
        config(['webpush.private_key' => 'configured', 'webpush.connection' => 'missing']);
        Exceptions::fake();

        $this->alert($request);

        $this->assertSame([1, 1], array_map(fn (User $u) => count($this->alerts($u)), $team));
        Exceptions::assertReportedCount(2);
    }

    public function test_answering_a_request_clears_the_alert_for_everyone(): void
    {
        $requests = [$this->request(), $this->request()];
        foreach (['confirm' => ['scheduled_at' => '2026-12-23T13:00:00Z'], 'decline' => []] as $action => $body) {
            [$tenant, $request] = array_shift($requests);
            [$advisor, $other] = [$this->user($tenant, RoleCode::SALES_ADVISOR), $this->user($tenant, RoleCode::SALES_ADVISOR)];
            $this->alert($request);

            $this->actingAs($advisor)->withHeaders($this->tenantHeaders($tenant))
                ->postJson("/api/v1/admin/visit-requests/{$request->public_id}/{$action}", $body)->assertOk();

            $this->assertSame(0, $other->unreadNotifications()->count(), $action);
            $this->assertCount(1, $this->alerts($other));
        }
    }

    private function alert(object $request): void
    {
        app(VisitRequestAlerts::class)->requested((int) $request->tenant_id, (int) $request->id, 'WEB_CHAT');
    }

    /** @return list<array<string, mixed>> */
    private function alerts(User $user): array
    {
        return array_values($user->notifications()->get()->map(fn ($n) => $n->data)->all());
    }

    /** @param array<string, mixed> $changes */
    private function copy(object $request, array $changes = []): void
    {
        DB::table('visit_requests')->insert($changes + ['public_id' => (string) Str::uuid()] + collect((array) $request)->except('id')->all());
    }

    private function slots(string $start): string
    {
        $start = CarbonImmutable::parse($start, 'America/Argentina/Jujuy')->utc();

        return json_encode([['start_utc' => $start->toIso8601String(), 'end_utc' => $start->addHour()->toIso8601String(), 'timezone' => 'America/Argentina/Jujuy']], JSON_THROW_ON_ERROR);
    }

    /** @return array{Tenant, object} */
    private function request(): array
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->tenantWithIntegration('WEB');
        $channel = $this->webChannel($tenant->id, $integration);
        $token = $this->withHeaders($this->tenantHeaders($tenant))->postJson('/api/v1/public/chat/sessions', ['widget_id' => $channel['public_id']])->json('data.token');
        $this->withHeaders($this->tenantHeaders($tenant))->withToken($token)
            ->postJson('/api/v1/public/chat/messages', ['client_message_id' => (string) Str::uuid(), 'text' => 'Quiero visitar'])->assertCreated();
        $this->flushHeaders();
        $conversation = DB::table('conversations')->where('tenant_id', $tenant->id)->first(['id', 'contact_id']);
        DB::table('contacts')->where('id', $conversation->contact_id)->update(['phone_e164' => '+5493885550000', 'display_name' => 'Ana']);
        $propertyId = DB::table('properties')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'code' => 'L-1',
            'title' => 'Lote 1', 'operation' => 'SALE', 'category' => 'LOT', 'city' => 'Jujuy', 'province' => 'Jujuy']);
        $id = DB::table('visit_requests')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'conversation_id' => $conversation->id,
            'contact_id' => $conversation->contact_id, 'property_id' => $propertyId, 'status' => 'REQUESTED',
            'preferred_slots_json' => $this->slots('2026-12-23 10:00'), 'created_at' => now('UTC')->format('Y-m-d H:i:s.v')]);

        return [$tenant, DB::table('visit_requests')->where('id', $id)->first()];
    }
}
