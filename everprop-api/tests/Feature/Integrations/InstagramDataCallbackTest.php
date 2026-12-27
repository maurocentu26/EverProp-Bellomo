<?php

namespace Tests\Feature\Integrations;

use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Integrations\Notifications\IntegrationRevoked;
use App\Domain\Integrations\Services\IntegrationTokens;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Conversations\ConversationTestSupport;
use Tests\TestCase;

final class InstagramDataCallbackTest extends TestCase
{
    use ConversationTestSupport, DatabaseTransactions;

    private const SECRET = 'synthetic-instagram-secret';

    private const BASE = '/api/v1/webhooks/meta/instagram';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.meta.instagram_app_secret' => self::SECRET]);
        Http::preventStrayRequests();
        Notification::fake();
    }

    /** @return array{tenant: int, integration: int, channel: int, admin: User} */
    private function instagram(string $accountId, string $appScopedId, ?string $connectedAt = null): array
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->tenantWithIntegration();
        DB::table('integration_connections')->where('id', $integration)->update(['settings_json' => json_encode(['instagram_login' => true,
            'token_issued_at' => $connectedAt ?? now()->subDays(2)->toIso8601String()])]);
        $admin = $this->user($tenant, RoleCode::TENANT_ADMIN);
        app(IntegrationTokens::class)->store($tenant->id, $integration, 'synthetic-token-'.$accountId);
        $channel = (int) DB::table('channel_accounts')->insertGetId(['tenant_id' => $tenant->id, 'integration_id' => $integration,
            'public_id' => (string) Str::uuid(), 'channel_type' => 'INSTAGRAM_DM', 'provider_account_id' => $accountId,
            'display_name' => 'Instagram synthetic_'.$accountId, 'status' => 'ACTIVE',
            'metadata_json' => json_encode(['username' => 'synthetic_'.$accountId, 'app_scoped_id' => $appScopedId])]);

        return ['tenant' => $tenant->id, 'integration' => $integration, 'channel' => $channel, 'admin' => $admin];
    }

    /** @param array<string, mixed> $payload */
    private function signed(array $payload, string $secret = self::SECRET): string
    {
        $encode = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        $body = $encode(json_encode($payload + ['algorithm' => 'HMAC-SHA256', 'issued_at' => time()]));

        return $encode(hash_hmac('sha256', $body, $secret, true)).'.'.$body;
    }

    /** @return TestResponse<Response> */
    private function metaCallback(string $path, string $userId, ?int $issuedAt = null): TestResponse
    {
        return $this->post(self::BASE.$path, ['signed_request' => $this->signed(['user_id' => $userId] + ($issuedAt === null ? [] : ['issued_at' => $issuedAt]))]);
    }

    /** @return array<string, mixed> */
    private function state(int $channel, int $integration): array
    {
        return ['channel' => (array) DB::table('channel_accounts')->where('id', $channel)->first(),
            'integration' => (array) DB::table('integration_connections')->where('id', $integration)->first()];
    }

    public function test_deauthorize_revokes_only_the_named_account_and_keeps_its_ids_for_a_later_deletion(): void
    {
        $mine = $this->instagram('1111', '9001');
        $other = $this->instagram('2222', '9002');
        $this->metaCallback('/deauthorize', '9001')->assertOk();

        $this->assertDatabaseHas('integration_connections', ['id' => $mine['integration'], 'status' => 'REVOKED', 'access_token_ciphertext' => null]);
        $channel = DB::table('channel_accounts')->where('id', $mine['channel'])->first();
        $this->assertSame('DISCONNECTED', $channel->status);
        $this->assertSame('disconnected:'.$mine['channel'], $channel->provider_account_id);
        $this->assertSame(['username' => 'synthetic_1111', 'app_scoped_id' => '9001', 'disconnected_account_id' => '1111'], json_decode($channel->metadata_json, true));
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $mine['tenant'], 'action_code' => 'INSTAGRAM_DEAUTHORIZED', 'entity_id' => $mine['integration']]);
        Notification::assertSentToTimes($mine['admin'], IntegrationRevoked::class, 1);
        Notification::assertSentTo($mine['admin'], IntegrationRevoked::class, fn (IntegrationRevoked $n, array $c, User $u): bool => $n->toArray($u)['title'] === 'Instagram se desconectó'
            && $n->toArray($u)['action_url'] === '/admin/settings#instagram');
        // Cross-tenant: the other account and tenant are untouched.
        $this->assertDatabaseHas('integration_connections', ['id' => $other['integration'], 'status' => 'ACTIVE']);
        $this->assertDatabaseHas('channel_accounts', ['id' => $other['channel'], 'provider_account_id' => '2222', 'status' => 'ACTIVE']);
        $this->assertSame('synthetic-token-2222', app(IntegrationTokens::class)->forSending($other['tenant'], $other['integration']));
        $this->assertDatabaseMissing('audit_logs', ['tenant_id' => $other['tenant'], 'action_code' => 'INSTAGRAM_DEAUTHORIZED']);
        Notification::assertNotSentTo($other['admin'], IntegrationRevoked::class);

        // Repeating it changes nothing (already disconnected, ids kept, no second alert).
        $before = $this->state($mine['channel'], $mine['integration']);
        $this->metaCallback('/deauthorize', '9001')->assertOk();
        $this->assertEquals($before, $this->state($mine['channel'], $mine['integration']));
        Notification::assertSentToTimes($mine['admin'], IntegrationRevoked::class, 1);
        Http::assertNothingSent();
    }

    public function test_data_deletion_by_app_scoped_id_after_a_deauthorization_erases_identifiers_and_returns_a_verifiable_status(): void
    {
        $mine = $this->instagram('3333', '9003');
        $this->metaCallback('/deauthorize', '3333')->assertOk();
        $response = $this->metaCallback('/data-deletion', '9003')->assertOk();
        $code = $response->json('confirmation_code');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{16}-[a-f0-9]{16}$/', $code);
        $this->assertStringEndsWith(self::BASE.'/data-deletion/'.$code, $response->json('url'));

        $channel = DB::table('channel_accounts')->where('id', $mine['channel'])->first();
        $this->assertNull($channel->metadata_json);
        $this->assertSame('Instagram (datos eliminados)', $channel->display_name);
        $this->assertDatabaseHas('integration_connections', ['id' => $mine['integration'], 'name' => 'Instagram (datos eliminados)', 'status' => 'REVOKED', 'access_token_ciphertext' => null]);
        $this->assertSame($code, json_decode(DB::table('audit_logs')->where('tenant_id', $mine['tenant'])
            ->where('action_code', 'INSTAGRAM_DATA_DELETED')->value('metadata_json'), true)['confirmation_code']);
        Notification::assertSentToTimes($mine['admin'], IntegrationRevoked::class, 1); // the deletion of a revoked one does not alert again

        $this->get(self::BASE.'/data-deletion/'.$code)->assertOk()->assertSee('procesada')->assertDontSee('3333')->assertDontSee('9003');
        $this->get(self::BASE.'/data-deletion/'.substr($code, 0, 17).str_repeat('0', 16))->assertNotFound();
    }

    public function test_account_moved_between_tenants_deauthorize_touches_only_the_live_one_and_deletion_erases_both_in_their_own_tenant(): void
    {
        $old = $this->instagram('7777', '9007');
        $this->metaCallback('/deauthorize', '7777', time() - 60)->assertOk(); // tenant A lets it go
        $new = $this->instagram('7777', '9007', now()->toIso8601String()); // reconnected afterwards in tenant B
        $oldBefore = $this->state($old['channel'], $old['integration']);

        $this->metaCallback('/deauthorize', '7777')->assertOk();
        $this->assertEquals($oldBefore, $this->state($old['channel'], $old['integration']));
        $this->assertDatabaseHas('channel_accounts', ['id' => $new['channel'], 'status' => 'DISCONNECTED']);
        $this->assertSame(1, DB::table('audit_logs')->where('tenant_id', $old['tenant'])->where('action_code', 'INSTAGRAM_DEAUTHORIZED')->count());

        $this->metaCallback('/data-deletion', '7777')->assertOk();
        foreach ([$old, $new] as $side) {
            $this->assertNull(DB::table('channel_accounts')->where('id', $side['channel'])->value('metadata_json'));
            $this->assertSame(1, DB::table('audit_logs')->where('tenant_id', $side['tenant'])->where('action_code', 'INSTAGRAM_DATA_DELETED')->where('entity_id', $side['integration'])->count());
            $this->assertSame(0, DB::table('audit_logs')->where('tenant_id', $side['tenant'])->where('action_code', 'INSTAGRAM_DATA_DELETED')->where('entity_id', '<>', $side['integration'])->count());
        }
    }

    public function test_a_late_or_replayed_request_never_undoes_a_newer_connection(): void
    {
        $mine = $this->instagram('8888', '9008', now()->toIso8601String());
        $before = $this->state($mine['channel'], $mine['integration']);
        $this->metaCallback('/deauthorize', '8888', time() - 3600)->assertOk();
        $this->metaCallback('/data-deletion', '9008', time() - 3600)->assertOk();
        $this->assertEquals($before, $this->state($mine['channel'], $mine['integration']));
        // Too old or from the future: refused outright.
        $this->metaCallback('/deauthorize', '8888', time() - 8 * 86400)->assertStatus(400);
        $this->metaCallback('/deauthorize', '8888', time() + 3600)->assertStatus(400);
        $this->assertEquals($before, $this->state($mine['channel'], $mine['integration']));
        Notification::assertNothingSent();
    }

    public function test_a_channel_on_a_non_instagram_login_integration_is_never_cut(): void
    {
        $shared = $this->instagram('1212', '9012');
        DB::table('integration_connections')->where('id', $shared['integration'])->update(['settings_json' => json_encode(['token_issued_at' => now()->subDays(2)->toIso8601String()])]);
        $before = $this->state($shared['channel'], $shared['integration']);
        $this->metaCallback('/deauthorize', '1212')->assertOk();
        $this->metaCallback('/data-deletion', '1212')->assertOk();
        $this->assertEquals($before, $this->state($shared['channel'], $shared['integration']));
    }

    public function test_an_unknown_account_gets_the_same_answer_and_nothing_changes(): void
    {
        $other = $this->instagram('4444', '9004');
        $before = $this->state($other['channel'], $other['integration']);
        $audits = DB::table('audit_logs')->count();
        $this->metaCallback('/deauthorize', '5555')->assertOk()->assertExactJson(['data' => ['status' => 'OK']]);
        $this->metaCallback('/data-deletion', '5555')->assertOk()->assertJsonStructure(['url', 'confirmation_code']);
        $this->assertEquals($before, $this->state($other['channel'], $other['integration']));
        $this->assertSame($audits, DB::table('audit_logs')->count());
        Notification::assertNothingSent();
    }

    public function test_an_integer_user_id_is_accepted(): void
    {
        $mine = $this->instagram('6060', '9060');
        $this->post(self::BASE.'/deauthorize', ['signed_request' => $this->signed(['user_id' => 9060])])->assertOk();
        $this->assertDatabaseHas('channel_accounts', ['id' => $mine['channel'], 'status' => 'DISCONNECTED']);
    }

    public function test_a_busy_account_lock_answers_try_again_and_changes_nothing(): void
    {
        $mine = $this->instagram('1313', '9013');
        $before = $this->state($mine['channel'], $mine['integration']);
        config(['database.connections.instagram_lock_test' => config('database.connections.mysql')]);
        $other = DB::connection('instagram_lock_test');
        $lock = 'ig-connect:'.substr(hash('sha256', DB::getDatabaseName().':1313'), 0, 48);
        $this->assertSame(1, (int) $other->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lock])->acquired);
        try {
            $this->metaCallback('/deauthorize', '1313')->assertStatus(503)->assertExactJson(['error' => ['code' => 'TRY_AGAIN']]);
        } finally {
            $other->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lock]);
            DB::purge('instagram_lock_test');
        }
        $this->assertEquals($before, $this->state($mine['channel'], $mine['integration']));
    }

    public function test_bad_signatures_and_payloads_are_rejected_without_detail(): void
    {
        $mine = $this->instagram('6666', '9006');
        $valid = $this->signed(['user_id' => '6666']);
        [$signature] = explode('.', $valid);
        $tampered = rtrim(strtr(base64_encode(json_encode(['user_id' => '6666', 'algorithm' => 'HMAC-SHA256', 'issued_at' => time(), 'tampered' => true])), '+/', '-_'), '=');
        foreach ([
            null, '', 'no-dot', $valid.'.extra', $signature.'.'.$tampered, $this->signed(['user_id' => '6666'], 'other-secret'),
            $this->signed(['user_id' => '6666', 'algorithm' => 'none']), $this->signed(['user_id' => 'abc']), $this->signed([]),
            $this->signed(['user_id' => '6666', 'issued_at' => 'yesterday']), str_repeat('a', 4097).'.b',
        ] as $request) {
            foreach (['/deauthorize', '/data-deletion'] as $path) {
                $this->post(self::BASE.$path, $request === null ? [] : ['signed_request' => $request])
                    ->assertStatus(400)->assertExactJson(['error' => ['code' => 'INVALID_REQUEST']]);
            }
        }
        config(['services.meta.instagram_app_secret' => '']);
        $this->post(self::BASE.'/deauthorize', ['signed_request' => $valid])->assertStatus(400);
        $this->assertDatabaseHas('channel_accounts', ['id' => $mine['channel'], 'provider_account_id' => '6666', 'status' => 'ACTIVE']);
        $this->assertDatabaseHas('integration_connections', ['id' => $mine['integration'], 'status' => 'ACTIVE']);
    }
}
