<?php

namespace Tests\Feature\Conversations;

use App\Domain\AgentRuntime\Tools\ContactDetails;
use App\Domain\AgentRuntime\Tools\ToolContext;
use App\Domain\Conversations\Jobs\FetchMetaContactProfile;
use App\Domain\Integrations\Services\IntegrationTokens;
use App\Domain\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** EVP-359: Instagram and Messenger contacts take their name from the Meta profile, once, without overwriting a real one. */
final class MetaContactProfileTest extends TestCase
{
    use ConversationTestSupport, DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'conversations.ai_enabled' => false,
            'services.meta.app_secret' => self::APP_SECRET,
            'services.meta.instagram_app_secret' => 'instagram-secret',
            'services.meta.send_enabled' => false,
        ]);
        Notification::fake();
        Http::preventStrayRequests();
    }

    public function test_messenger_and_instagram_contacts_get_the_meta_profile_name_once(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['name' => "Jua\u{200B}na\u{202E} Pérez\n", 'first_name' => 'Juana', 'last_name' => 'Pérez', 'id' => 'PSID-1']),
            'graph.instagram.com/*' => Http::response(['name' => null, 'username' => 'juana.ok', 'id' => 'IGSID-1']),
        ]);
        ['tenant' => $tenant, 'page' => $page, 'account' => $account] = $this->connectedTenant();

        $this->postWebhook($this->payload('page', $page, 'PSID-1', 'mid.fb.1'))->assertOk();
        $this->postWebhook($this->payload('page', $page, 'PSID-1', 'mid.fb.2'))->assertOk();
        $this->postInstagram($this->payload('instagram', $account, 'IGSID-1', 'mid.ig.1'))->assertOk();

        $fb = $this->contact($tenant->id, 'FACEBOOK', 'PSID-1');
        $this->assertSame('Juana Pérez', $fb->display_name); // zero-width space, bidi override and newline dropped
        $this->assertSame([null, null], [$fb->first_name, $fb->last_name]); // left for what the visitor or an advisor says
        $this->assertSame('Juana Pérez', json_decode($fb->profile_json, true)['meta_profile']['name']);
        $this->assertSame('Juana Pérez', $fb->identity_display_name);

        $ig = $this->contact($tenant->id, 'INSTAGRAM', 'IGSID-1');
        $this->assertSame('@juana.ok', $ig->display_name);
        $this->assertSame('juana.ok', $ig->identity_username);
        $this->assertNull($ig->identity_display_name);

        Http::assertSentCount(2); // one lookup per contact, none for the second Messenger message
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://graph.facebook.com/'.config('services.meta.graph_version').'/PSID-1?')
            && $r['fields'] === 'name,first_name,last_name' && $r->hasHeader('Authorization', 'Bearer page-token'));
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://graph.instagram.com/'.config('services.meta.graph_version').'/IGSID-1?')
            && $r['fields'] === 'name,username' && $r->hasHeader('Authorization', 'Bearer ig-token'));
    }

    public function test_an_error_or_empty_profile_keeps_the_placeholder_processes_the_message_and_never_asks_again(): void
    {
        Http::fake([
            'graph.facebook.com/*/PSID-ERR*' => Http::response(['error' => ['code' => 2018218, 'message' => 'No profile available for this user.']], 400),
            'graph.facebook.com/*/PSID-PHONE*' => Http::response(['name' => 'Ana 388 555-0177']),
            'graph.facebook.com/*' => Http::response([]),
        ]);
        ['tenant' => $tenant, 'page' => $page] = $this->connectedTenant();

        $this->postWebhook($this->payload('page', $page, 'PSID-ERR', 'mid.err.1'))->assertOk();
        $this->postWebhook($this->payload('page', $page, 'PSID-EMPTY', 'mid.empty.1'))->assertOk();
        $this->postWebhook($this->payload('page', $page, 'PSID-PHONE', 'mid.phone.1'))->assertOk();
        $this->postWebhook($this->payload('page', $page, 'PSID-ERR', 'mid.err.2'))->assertOk();

        foreach (['PSID-ERR', 'PSID-EMPTY', 'PSID-PHONE'] as $sender) {
            $contact = $this->contact($tenant->id, 'FACEBOOK', $sender);
            $this->assertNull($contact->display_name);
            $this->assertArrayHasKey('checked_at', json_decode($contact->profile_json, true)['meta_profile']);
        }
        $this->assertSame(4, DB::table('messages')->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, DB::table('webhook_receipts')->where('tenant_id', $tenant->id)->where('processing_status', '!=', 'PROCESSED')->count());
        Http::assertSentCount(3);
    }

    public function test_a_real_name_is_never_overwritten_not_even_one_set_while_meta_answers(): void
    {
        ['tenant' => $tenant, 'page' => $page] = $this->connectedTenant();
        $this->existingContact($tenant->id, 'FACEBOOK', 'PSID-CRM', 'Marcos del CRM');
        Http::fake(['graph.facebook.com/*' => function () use ($tenant) {
            // An advisor names the contact while the profile request is in flight.
            $id = DB::table('contact_identities')->where('tenant_id', $tenant->id)->where('provider_user_id', 'PSID-RACE')->value('contact_id');
            DB::table('contacts')->where('tenant_id', $tenant->id)->where('id', $id)->update(['display_name' => 'Nombre del asesor']);

            return Http::response(['name' => 'Alias de Meta']);
        }]);

        $this->postWebhook($this->payload('page', $page, 'PSID-CRM', 'mid.crm'))->assertOk();
        $this->postWebhook($this->payload('page', $page, 'PSID-RACE', 'mid.race'))->assertOk();

        $this->assertSame('Marcos del CRM', $this->contact($tenant->id, 'FACEBOOK', 'PSID-CRM')->display_name);
        $this->assertSame('Nombre del asesor', $this->contact($tenant->id, 'FACEBOOK', 'PSID-RACE')->display_name);
        Http::assertSentCount(1); // the CRM contact is never looked up
    }

    public function test_each_tenant_uses_its_own_token_and_contact_even_for_the_same_sender_id(): void
    {
        // Meta answers by token: tenant A's page sees "Ana", tenant B's page sees "Beatriz".
        Http::fake(['graph.facebook.com/*' => fn (Request $r) => Http::response(['name' => $r->hasHeader('Authorization', 'Bearer page-token-a') ? 'Ana' : 'Beatriz'])]);
        ['tenant' => $a, 'page' => $pageA] = $this->connectedTenant('-a');
        ['tenant' => $b, 'page' => $pageB] = $this->connectedTenant('-b');

        $this->postWebhook($this->payload('page', $pageA, 'PSID-SHARED', 'mid.a'))->assertOk();
        $this->postWebhook($this->payload('page', $pageB, 'PSID-SHARED', 'mid.b'))->assertOk();

        $this->assertSame('Ana', $this->contact($a->id, 'FACEBOOK', 'PSID-SHARED')->display_name);
        $this->assertSame('Beatriz', $this->contact($b->id, 'FACEBOOK', 'PSID-SHARED')->display_name);
        Http::assertSentCount(2);
    }

    public function test_a_moved_channel_or_an_inactive_contact_is_never_looked_up_nor_written(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['name' => 'No debe llegar'])]);
        ['tenant' => $a] = $this->connectedTenant('-a');
        ['tenant' => $b, 'page' => $pageB] = $this->connectedTenant('-b');
        $bChannel = (int) DB::table('channel_accounts')->where('tenant_id', $b->id)->where('provider_account_id', $pageB)->value('id');
        $mine = $this->existingContact($a->id, 'FACEBOOK', 'PSID-MINE', null);
        $merged = $this->existingContact($a->id, 'FACEBOOK', 'PSID-MERGED', null);
        DB::table('contacts')->where('id', $merged)->update(['lifecycle_status' => 'MERGED']);
        $aChannel = (int) DB::table('channel_accounts')->where('tenant_id', $a->id)->where('channel_type', 'FACEBOOK_MESSENGER')->value('id');

        // A job with tenant A and a channel that now belongs to tenant B, or one that was disabled.
        (new FetchMetaContactProfile($a->id, $bChannel, 'FACEBOOK', 'PSID-MINE'))->handle(app(IntegrationTokens::class));
        DB::table('channel_accounts')->where('id', $aChannel)->update(['status' => 'DISCONNECTED']);
        (new FetchMetaContactProfile($a->id, $aChannel, 'FACEBOOK', 'PSID-MINE'))->handle(app(IntegrationTokens::class));
        DB::table('channel_accounts')->where('id', $aChannel)->update(['status' => 'ACTIVE']);
        (new FetchMetaContactProfile($a->id, $aChannel, 'FACEBOOK', 'PSID-MERGED'))->handle(app(IntegrationTokens::class));

        foreach ([$mine, $merged] as $id) {
            $row = DB::table('contacts')->where('id', $id)->first(['display_name', 'profile_json']);
            $this->assertNull($row->display_name);
            $this->assertNull($row->profile_json);
        }
        Http::assertNothingSent();
    }

    public function test_a_declared_name_replaces_the_meta_name_but_not_an_advisor_name(): void
    {
        ['tenant' => $tenant] = $this->connectedTenant();
        $meta = $this->existingContact($tenant->id, 'INSTAGRAM', 'IGSID-A', '@juancho', ['meta_profile' => ['name' => '@juancho']]);
        $advisor = $this->existingContact($tenant->id, 'INSTAGRAM', 'IGSID-B', 'Juan (asesor)', ['meta_profile' => ['name' => '@juancho']]);
        $fill = fn (int $contactId) => DB::transaction(fn () => app(ContactDetails::class)->fill(
            new ToolContext($tenant->id, 0, $contactId, 0, 'INSTAGRAM_DM', 0, 1, 1, 'trace'), ['contact_name' => 'Juan Pérez'], now()->toDateTimeString()));

        $fill($meta);
        $fill($advisor);

        $this->assertSame('Juan Pérez', DB::table('contacts')->where('id', $meta)->value('display_name'));
        $this->assertSame('Juan (asesor)', DB::table('contacts')->where('id', $advisor)->value('display_name'));
    }

    /** @return array{tenant: Tenant, page: string, account: string} */
    private function connectedTenant(string $tokenSuffix = ''): array
    {
        ['tenant' => $tenant, 'integration' => $fb] = $this->tenantWithIntegration();
        ['integration' => $ig] = $this->tenantWithIntegration();
        DB::table('integration_connections')->where('id', $ig)->update(['tenant_id' => $tenant->id, 'settings_json' => json_encode(['instagram_login' => true])]);
        app(IntegrationTokens::class)->store($tenant->id, $fb, 'page-token'.$tokenSuffix);
        app(IntegrationTokens::class)->store($tenant->id, $ig, 'ig-token'.$tokenSuffix);
        $page = 'FB-PAGE-'.$tenant->id;
        $account = (string) (900000 + $tenant->id);
        $this->channel($tenant->id, $fb, 'FACEBOOK_MESSENGER', $page);
        $this->channel($tenant->id, $ig, 'INSTAGRAM_DM', $account);

        return ['tenant' => $tenant, 'page' => $page, 'account' => $account];
    }

    private function channel(int $tenantId, int $integrationId, string $type, string $accountId): int
    {
        return (int) DB::table('channel_accounts')->insertGetId([
            'tenant_id' => $tenantId, 'integration_id' => $integrationId, 'public_id' => (string) Str::uuid(),
            'channel_type' => $type, 'provider_account_id' => $accountId, 'display_name' => $type, 'status' => 'ACTIVE',
        ]);
    }

    /** @param array<string, mixed>|null $profile */
    private function existingContact(int $tenantId, string $identityType, string $providerId, ?string $name, ?array $profile = null): int
    {
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.v');
        $id = (int) DB::table('contacts')->insertGetId([
            'tenant_id' => $tenantId, 'public_id' => (string) Str::uuid(), 'display_name' => $name, 'lifecycle_status' => 'ACTIVE',
            'profile_json' => $profile === null ? null : json_encode($profile), 'first_seen_at' => $now, 'last_seen_at' => $now,
        ]);
        DB::table('contact_identities')->insert([
            'tenant_id' => $tenantId, 'contact_id' => $id, 'channel_type' => $identityType, 'provider_scope_id' => '',
            'provider_user_id' => $providerId, 'is_primary' => 1, 'first_seen_at' => $now, 'last_seen_at' => $now,
        ]);

        return $id;
    }

    private function contact(int $tenantId, string $identityType, string $providerId): object
    {
        return DB::table('contact_identities as ci')->join('contacts as ct', 'ct.id', '=', 'ci.contact_id')
            ->where('ci.tenant_id', $tenantId)->where('ci.channel_type', $identityType)->where('ci.provider_user_id', $providerId)
            ->first(['ct.display_name', 'ct.first_name', 'ct.last_name', 'ct.profile_json', 'ci.display_name as identity_display_name', 'ci.username as identity_username']);
    }

    private function payload(string $object, string $accountId, string $senderId, string $mid): string
    {
        return json_encode(['object' => $object, 'entry' => [['id' => $accountId, 'time' => now()->getTimestampMs(), 'messaging' => [[
            'sender' => ['id' => $senderId], 'recipient' => ['id' => $accountId], 'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => $mid, 'text' => 'Hola'],
        ]]]]], JSON_THROW_ON_ERROR);
    }

    /** @return TestResponse<Response> */
    private function postInstagram(string $raw): TestResponse
    {
        return $this->call('POST', '/api/v1/webhooks/meta/instagram', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, 'instagram-secret'),
        ], $raw);
    }
}
