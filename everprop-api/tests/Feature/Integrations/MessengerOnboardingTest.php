<?php

namespace Tests\Feature\Integrations;

use App\Domain\AgentRuntime\Jobs\RunAgentJob;
use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Integrations\Services\IntegrationTokens;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Conversations\ConversationTestSupport;
use Tests\TestCase;

/** EVP-245: Messenger Page connection with Facebook Login for Business, against a simulated Meta. */
final class MessengerOnboardingTest extends TestCase
{
    use ConversationTestSupport, DatabaseTransactions;

    private const BASE = '/api/v1/admin/integrations/messenger';

    private const REDIRECT = 'http://localhost:5173/integrations/messenger/callback';

    private const PAGE = '1122334455';

    private const PAGE_TOKEN = 'synthetic-page-token';

    private const USER_TOKEN = 'synthetic-long-user-token';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.meta.messenger_onboarding_enabled' => true, 'services.meta.app_id' => '222', 'services.meta.app_secret' => self::APP_SECRET,
            'services.meta.messenger_login_config_id' => '333', 'services.meta.messenger_redirect_uri' => self::REDIRECT, 'services.meta.messenger_redirect_uris' => [],
            'services.meta.graph_version' => 'v24.0', 'services.meta.send_enabled' => false, 'services.meta.send_fake' => false,
            'conversations.web_rate_limit_per_minute' => 10_000,
            'cache.default' => 'array', 'session.driver' => 'array', 'sanctum.stateful' => ['localhost:5173']]);
        Queue::fake([RunAgentJob::class]);
        Http::preventStrayRequests();
    }

    /** @return array{Tenant, User} */
    private function admin(RoleCode $role = RoleCode::TENANT_ADMIN, ?Tenant $tenant = null): array
    {
        $tenant ??= Tenant::factory()->create();
        config(['tenancy.hosts' => ['localhost' => $tenant->slug]]);
        $user = $this->user($tenant, $role);
        $this->actingAs($user)->withSession([])->withCredentials()->withHeaders($this->tenantHeaders($tenant));

        return [$tenant, $user];
    }

    private function begin(): string
    {
        $url = $this->postJson(self::BASE.'/authorize')->assertOk()->json('data.authorization_url');
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertSame('www.facebook.com', parse_url($url, PHP_URL_HOST));
        $this->assertSame(['222', '333', self::REDIRECT, 'code'], [$params['client_id'], $params['config_id'], $params['redirect_uri'], $params['response_type']]);
        $this->assertArrayNotHasKey('client_secret', $params);
        $this->withCookie(config('session.cookie'), app('session')->getId());

        return $params['state'];
    }

    /** Runs the callback step and returns the state, now holding the listed Pages. */
    private function pages(): string
    {
        $state = $this->begin();
        $response = $this->postJson(self::BASE.'/pages', ['state' => $state, 'code' => 'synthetic-code'])->assertOk()
            ->assertJsonPath('data.pages', [['id' => self::PAGE, 'name' => 'Inmobiliaria Sintética']]);
        $this->assertStringNotContainsString(self::PAGE_TOKEN, $response->getContent());

        return $state;
    }

    /** @param array<string, mixed> $overrides */
    private function meta(array $overrides = []): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake($overrides + [
            'graph.facebook.com/v24.0/oauth/access_token*' => fn (Request $r) => Http::response(['access_token' => isset($r['fb_exchange_token']) ? self::USER_TOKEN : 'short-user-token']),
            'graph.facebook.com/v24.0/me/permissions*' => Http::response(['data' => array_map(fn ($p) => ['permission' => $p, 'status' => 'granted'],
                ['pages_show_list', 'pages_messaging', 'pages_manage_metadata', 'business_management', 'public_profile'])]),
            'graph.facebook.com/v24.0/me/accounts*' => Http::response(['data' => [
                ['id' => self::PAGE, 'name' => 'Inmobiliaria Sintética', 'access_token' => self::PAGE_TOKEN, 'tasks' => ['MANAGE', 'MESSAGING', 'MODERATE']],
                ['id' => '999888777', 'name' => 'Página sin mensajes', 'access_token' => 'other-page-token', 'tasks' => ['ANALYZE']],
            ]]),
            'graph.facebook.com/v24.0/'.self::PAGE.'/subscribed_apps' => Http::response(['success' => true]),
        ]);
    }

    private function dm(string $mid): string
    {
        return json_encode(['object' => 'page', 'entry' => [['id' => self::PAGE, 'time' => now()->getTimestampMs(), 'messaging' => [[
            'sender' => ['id' => 'PSID-SYNTHETIC'], 'recipient' => ['id' => self::PAGE], 'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => $mid, 'text' => 'Hola, consulto por un lote'],
        ]]]]], JSON_THROW_ON_ERROR);
    }

    public function test_admin_connects_a_page_and_a_dm_reaches_that_tenant_once(): void
    {
        [$tenant] = $this->admin();
        $this->meta();
        $result = $this->postJson(self::BASE.'/connect', ['state' => $this->pages(), 'page_id' => self::PAGE])->assertCreated()
            ->assertJsonPath('data.page_id', self::PAGE)->assertJsonPath('data.page_name', 'Inmobiliaria Sintética')->assertJsonPath('data.status', 'ACTIVE');
        $integration = DB::table('integration_connections')->where('tenant_id', $tenant->id)->where('public_id', $result->json('data.id'))->first();
        $this->assertSame(self::PAGE_TOKEN, app(IntegrationTokens::class)->forSending($tenant->id, $integration->id));
        $this->assertStringNotContainsString(self::PAGE_TOKEN, (string) $integration->access_token_ciphertext);
        $this->assertDatabaseHas('channel_accounts', ['tenant_id' => $tenant->id, 'integration_id' => $integration->id, 'channel_type' => 'FACEBOOK_MESSENGER', 'provider_account_id' => self::PAGE, 'status' => 'ACTIVE']);
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $tenant->id, 'action_code' => 'MESSENGER_CONNECTED', 'entity_id' => $integration->id]);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'https://graph.facebook.com/v24.0/'.self::PAGE.'/subscribed_apps'
            && $r['subscribed_fields'] === 'messages' && $r->hasHeader('Authorization', 'Bearer '.self::PAGE_TOKEN));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'oauth/access_token') && ($r['redirect_uri'] ?? null) === self::REDIRECT && $r['code'] === 'synthetic-code');
        $list = $this->getJson(self::BASE.'/config')->assertOk()->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.connections.0.page_name', 'Inmobiliaria Sintética')->assertJsonPath('data.connections.0.status', 'ACTIVE');
        // The WhatsApp card does not list the Messenger integration.
        $this->getJson('/api/v1/admin/integrations/whatsapp/config')->assertOk()->assertJsonPath('data.connections', []);
        foreach ([$result, $list] as $response) {
            foreach ([self::PAGE_TOKEN, self::USER_TOKEN, self::APP_SECRET] as $secret) {
                $this->assertStringNotContainsString($secret, $response->getContent());
            }
        }

        $raw = $this->dm('mid.evp245.1');
        $this->postWebhook($raw)->assertOk();
        $this->postWebhook($raw)->assertOk();
        $this->assertSame(1, DB::table('messages')->where('tenant_id', $tenant->id)->where('direction', 'INBOUND')->count());
        $this->assertSame(1, DB::table('messages')->where('direction', 'INBOUND')->where('text_body', 'Hola, consulto por un lote')->count());
    }

    public function test_a_page_not_listed_by_meta_for_this_user_is_refused_before_any_effect(): void
    {
        [$tenant] = $this->admin();
        $this->meta();
        foreach (['999888777', '5555555555'] as $foreign) { // listed without MESSAGING task / never listed
            $this->postJson(self::BASE.'/connect', ['state' => $this->pages(), 'page_id' => $foreign])->assertStatus(422)->assertJsonPath('error.code', 'PAGE_NOT_ALLOWED');
        }
        $this->admin(RoleCode::TENANT_ADMIN, $tenant); // a second admin: the real throttle:6,1 is per user
        // A state without the callback step, or reused after a refusal, lists nothing.
        $this->postJson(self::BASE.'/connect', ['state' => $this->begin(), 'page_id' => self::PAGE])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_STATE');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'subscribed_apps'));
        $this->assertDatabaseMissing('channel_accounts', ['tenant_id' => $tenant->id, 'channel_type' => 'FACEBOOK_MESSENGER']);
    }

    public function test_a_page_of_another_tenant_is_409_and_never_reassigned(): void
    {
        [$owner] = $this->admin();
        $this->meta();
        $this->postJson(self::BASE.'/connect', ['state' => $this->pages(), 'page_id' => self::PAGE])->assertCreated();
        [$other] = $this->admin();
        $this->meta();
        $this->postJson(self::BASE.'/connect', ['state' => $this->pages(), 'page_id' => self::PAGE])->assertStatus(409)->assertJsonPath('error.code', 'PAGE_TAKEN');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'subscribed_apps'));
        $this->assertSame(1, DB::table('channel_accounts')->where('channel_type', 'FACEBOOK_MESSENGER')->where('provider_account_id', self::PAGE)->count());
        $this->assertDatabaseHas('channel_accounts', ['tenant_id' => $owner->id, 'provider_account_id' => self::PAGE]);
        $this->getJson(self::BASE.'/config')->assertOk()->assertJsonPath('data.connections', []);
        // Nor can the other tenant disconnect it.
        $id = DB::table('integration_connections')->where('tenant_id', $owner->id)->where('settings_json->page_id', self::PAGE)->value('public_id');
        $this->postJson(self::BASE.'/'.$id.'/disconnect')->assertNotFound();
        $this->assertDatabaseHas('integration_connections', ['tenant_id' => $owner->id, 'public_id' => $id, 'status' => 'ACTIVE']);
        $this->assertDatabaseMissing('channel_accounts', ['tenant_id' => $other->id, 'channel_type' => 'FACEBOOK_MESSENGER']);
    }

    public function test_a_page_active_in_another_tenant_blocks_even_with_a_same_tenant_row(): void
    {
        [$tenant] = $this->admin();
        $other = Tenant::factory()->create();
        foreach ([$tenant->id, $other->id] as $tenantId) { // legacy hand-loaded rows (EVP-37) in both tenants
            $integration = DB::table('integration_connections')->insertGetId(['tenant_id' => $tenantId, 'public_id' => fake()->uuid(), 'provider' => 'META', 'status' => 'ACTIVE', 'name' => 'Manual',
                'settings_json' => json_encode(['messenger_login' => true, 'page_id' => self::PAGE])]);
            DB::table('channel_accounts')->insert(['tenant_id' => $tenantId, 'public_id' => fake()->uuid(), 'integration_id' => $integration,
                'channel_type' => 'FACEBOOK_MESSENGER', 'provider_account_id' => self::PAGE, 'display_name' => 'Manual', 'status' => 'ACTIVE']);
        }
        $this->meta();
        $this->postJson(self::BASE.'/connect', ['state' => $this->pages(), 'page_id' => self::PAGE])->assertStatus(409)->assertJsonPath('error.code', 'PAGE_TAKEN');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'subscribed_apps'));
    }

    public function test_state_of_one_tenant_is_useless_in_another_and_whatsapp_cannot_disconnect_messenger(): void
    {
        [$tenant] = $this->admin();
        $this->meta();
        $state = $this->begin();
        $cookie = app('session')->getId();
        $this->admin(); // admin of another tenant, same browser cookie
        $this->withCookie(config('session.cookie'), $cookie);
        $this->postJson(self::BASE.'/pages', ['state' => $state, 'code' => 'code'])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_STATE');
        $this->postJson(self::BASE.'/connect', ['state' => $state, 'page_id' => self::PAGE])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_STATE');
        Http::assertNothingSent();

        [$owner] = $this->admin(RoleCode::TENANT_ADMIN, $tenant);
        $this->meta();
        $id = $this->postJson(self::BASE.'/connect', ['state' => $this->pages(), 'page_id' => self::PAGE])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/admin/integrations/whatsapp/'.$id.'/disconnect')->assertNotFound();
        $this->assertDatabaseHas('integration_connections', ['tenant_id' => $owner->id, 'public_id' => $id, 'status' => 'ACTIVE']);
        $this->assertDatabaseHas('channel_accounts', ['tenant_id' => $owner->id, 'provider_account_id' => self::PAGE, 'status' => 'ACTIVE']);
    }

    public function test_invalid_code_cancel_and_missing_permissions_store_nothing_and_do_not_echo_meta(): void
    {
        [$tenant] = $this->admin();
        $this->meta(['graph.facebook.com/v24.0/oauth/access_token*' => Http::response(['error' => ['message' => 'private-provider-details', 'code' => 100]], 400)]);
        $state = $this->begin();
        $response = $this->postJson(self::BASE.'/pages', ['state' => $state, 'code' => 'expired-code'])->assertStatus(502)->assertJsonPath('error.code', 'EXCHANGE_FAILED');
        $this->assertStringNotContainsString('private-provider-details', $response->getContent());
        $this->postJson(self::BASE.'/connect', ['state' => $state, 'page_id' => self::PAGE])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_STATE');
        $this->postJson(self::BASE.'/pages', ['state' => $state, 'code' => 'expired-code'])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_STATE');

        $this->admin(RoleCode::TENANT_ADMIN, $tenant); // a second admin: the real throttle:6,1 is per user
        $this->postJson(self::BASE.'/pages', ['state' => $this->begin(), 'error' => 'access_denied'])->assertStatus(422)->assertJsonPath('error.code', 'CANCELLED');

        $this->meta(['graph.facebook.com/v24.0/me/permissions*' => Http::response(['data' => [['permission' => 'pages_show_list', 'status' => 'granted'],
            ['permission' => 'pages_messaging', 'status' => 'declined']]])]);
        $this->postJson(self::BASE.'/pages', ['state' => $this->begin(), 'code' => 'code'])->assertStatus(422)->assertJsonPath('error.code', 'PERMISSIONS_REQUIRED');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'me/accounts'));
        $this->assertDatabaseMissing('integration_connections', ['tenant_id' => $tenant->id]);
    }

    public function test_state_is_bound_to_user_and_browser_session(): void
    {
        [$tenant] = $this->admin();
        $this->meta();
        $state = $this->begin();
        $other = $this->user($tenant, RoleCode::TENANT_ADMIN);
        $this->actingAs($other)->postJson(self::BASE.'/pages', ['state' => $state, 'code' => 'code'])->assertStatus(422);
        $this->admin(RoleCode::TENANT_ADMIN, $tenant);
        $fresh = $this->begin();
        $this->withCookie(config('session.cookie'), str_repeat('x', 40));
        $this->postJson(self::BASE.'/pages', ['state' => $fresh, 'code' => 'code'])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_STATE');
        Http::assertNothingSent();
    }

    public function test_disconnect_unsubscribes_erases_the_token_and_frees_the_page(): void
    {
        [$tenant] = $this->admin();
        $this->meta();
        $id = $this->postJson(self::BASE.'/connect', ['state' => $this->pages(), 'page_id' => self::PAGE])->assertCreated()->json('data.id');
        $this->postJson(self::BASE.'/'.$id.'/disconnect')->assertOk()->assertJsonPath('data.status', 'REVOKED');
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && $r->url() === 'https://graph.facebook.com/v24.0/'.self::PAGE.'/subscribed_apps'
            && $r->hasHeader('Authorization', 'Bearer '.self::PAGE_TOKEN));
        $row = DB::table('integration_connections')->where('tenant_id', $tenant->id)->where('public_id', $id)->first();
        $this->assertSame('REVOKED', $row->status);
        $this->assertNull($row->access_token_ciphertext);
        $channel = DB::table('channel_accounts')->where('tenant_id', $tenant->id)->where('integration_id', $row->id)->first();
        $this->assertSame(['DISCONNECTED', 'disconnected:'.$channel->id], [$channel->status, $channel->provider_account_id]);
        $this->assertSame(self::PAGE, json_decode($channel->metadata_json, true)['disconnected_page_id']);
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $tenant->id, 'action_code' => 'MESSENGER_DISCONNECTED', 'entity_id' => $row->id]);
        $this->getJson(self::BASE.'/config')->assertOk()->assertJsonPath('data.connections', []);
        // A DM to the disconnected Page no longer enters any tenant.
        $this->postWebhook($this->dm('mid.evp245.after'))->assertOk();
        $this->assertSame(0, DB::table('messages')->where('tenant_id', $tenant->id)->count());

        [$next] = $this->admin();
        $this->meta();
        $this->postJson(self::BASE.'/connect', ['state' => $this->pages(), 'page_id' => self::PAGE])->assertCreated();
        $this->assertDatabaseHas('channel_accounts', ['tenant_id' => $next->id, 'provider_account_id' => self::PAGE, 'status' => 'ACTIVE']);
    }

    public function test_non_admin_is_403_and_disabled_flag_is_503(): void
    {
        foreach ([RoleCode::SALES_MANAGER, RoleCode::READ_ONLY, RoleCode::SALES_ADVISOR] as $role) {
            $this->admin($role);
            $this->getJson(self::BASE.'/config')->assertForbidden();
            $this->postJson(self::BASE.'/authorize')->assertForbidden();
            $this->postJson(self::BASE.'/pages', ['state' => str_repeat('a', 64), 'code' => 'code'])->assertForbidden();
            $this->postJson(self::BASE.'/connect', ['state' => str_repeat('a', 64), 'page_id' => self::PAGE])->assertForbidden();
            $this->postJson(self::BASE.'/'.fake()->uuid().'/disconnect')->assertForbidden();
        }
        $this->admin();
        config(['services.meta.messenger_onboarding_enabled' => false]);
        $this->getJson(self::BASE.'/config')->assertOk()->assertJsonPath('data.enabled', false);
        $this->postJson(self::BASE.'/authorize')->assertStatus(503)->assertJsonPath('error.code', 'ONBOARDING_DISABLED');
        config(['services.meta.messenger_onboarding_enabled' => true, 'services.meta.messenger_redirect_uri' => 'https://attacker.example/integrations/messenger/callback']);
        $this->postJson(self::BASE.'/authorize')->assertStatus(503);
        config(['services.meta.messenger_redirect_uri' => self::REDIRECT, 'services.meta.messenger_login_config_id' => null]);
        $this->postJson(self::BASE.'/authorize')->assertStatus(503);
        Http::assertNothingSent();
    }
}
