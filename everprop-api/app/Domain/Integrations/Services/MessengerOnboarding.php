<?php

namespace App\Domain\Integrations\Services;

use App\Domain\Identity\Enums\Capability;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Integrations\Exceptions\OnboardingFailed;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * EVP-245: connect a Facebook Page to Messenger with Facebook Login for Business. Same shape as
 * InstagramOnboarding: the state is bound to tenant, user and browser session; only the server
 * exchanges the code (the app secret never reaches the browser). The admin then picks one of the
 * Pages Meta lists for that user (name and ID shown before confirming); its Page token is stored
 * encrypted, the app is subscribed to the Page's `messages` and a FACEBOOK_MESSENGER channel is created.
 */
final class MessengerOnboarding
{
    public const PERMISSIONS = ['pages_show_list', 'pages_messaging', 'pages_manage_metadata', 'business_management'];

    public function __construct(private readonly IntegrationTokens $tokens) {}

    public function enabled(Tenant $tenant): bool
    {
        $uri = $this->redirectUri($tenant);
        $host = parse_url($uri, PHP_URL_HOST);
        $selector = config('tenancy.hosts', [])[$host ?? ''] ?? null;
        $scheme = parse_url($uri, PHP_URL_SCHEME);

        return (bool) config('services.meta.messenger_onboarding_enabled')
            && (app()->environment(['local', 'testing']) || config('cache.default') === 'redis')
            && preg_match('/^\d{1,32}$/', (string) config('services.meta.app_id')) === 1
            && (string) config('services.meta.app_secret') !== ''
            && preg_match('/^\d{1,32}$/', (string) config('services.meta.messenger_login_config_id')) === 1
            && in_array($selector, [$tenant->slug, $tenant->public_id], true)
            && ($scheme === 'https' || (app()->environment(['local', 'testing']) && $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true)))
            && parse_url($uri, PHP_URL_PATH) === '/integrations/messenger/callback'
            && ! parse_url($uri, PHP_URL_QUERY) && ! parse_url($uri, PHP_URL_FRAGMENT)
            && ! parse_url($uri, PHP_URL_USER) && ! parse_url($uri, PHP_URL_PASS);
    }

    public function authorize(Tenant $tenant, User $user, string $sessionId): string
    {
        $this->requireEnabled($tenant);
        $redirect = $this->redirectUri($tenant);
        $state = bin2hex(random_bytes(32));
        Cache::put($this->key('state', $tenant->id, $user->id, $state), ['session' => hash('sha256', $sessionId), 'redirect' => $redirect], now()->addMinutes(10));

        // Facebook Login for Business: the permissions live in the login configuration (config_id), not in `scope`.
        return 'https://www.facebook.com/'.config('services.meta.graph_version').'/dialog/oauth?'.http_build_query([
            'client_id' => config('services.meta.app_id'), 'config_id' => config('services.meta.messenger_login_config_id'),
            'redirect_uri' => $redirect, 'response_type' => 'code', 'override_default_response_type' => 'true', 'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Step 1 (callback): consume the state, exchange the code and list the Pages this user can message for.
     * Their Page tokens wait encrypted in the cache, bound to the same state, until the admin picks one.
     *
     * @return array{pages: list<array{id: string, name: string}>}
     */
    public function pages(Tenant $tenant, User $user, string $sessionId, #[SensitiveParameter] string $state, #[SensitiveParameter] ?string $code, bool $cancelled): array
    {
        $this->requireEnabled($tenant);
        $redirect = $this->redirectUri($tenant);
        $this->consume($this->key('state', $tenant->id, $user->id, $state), $sessionId, fn (array $entry) => ($entry['redirect'] ?? null) === $redirect);
        if ($cancelled || $code === null) {
            throw new OnboardingFailed('CANCELLED', 'No se conectó la Página de Facebook. Podés volver a intentarlo desde Configuración.', 422);
        }
        $short = $this->accessToken($this->graph()->get($this->url('oauth/access_token'), [
            'client_id' => config('services.meta.app_id'), 'client_secret' => config('services.meta.app_secret'), 'redirect_uri' => $redirect, 'code' => $code,
        ]));
        // Page tokens obtained with a long-lived user token do not expire; with a short-lived one they last ~1 h.
        $userToken = $this->accessToken($this->graph()->get($this->url('oauth/access_token'), [
            'grant_type' => 'fb_exchange_token', 'client_id' => config('services.meta.app_id'), 'client_secret' => config('services.meta.app_secret'), 'fb_exchange_token' => $short,
        ]));
        $permissions = $this->graph($userToken)->get($this->url('me/permissions'));
        $this->successful($permissions);
        $granted = collect((array) $permissions->json('data', []))->filter(fn ($p) => is_array($p) && ($p['status'] ?? null) === 'granted')->pluck('permission')->all();
        if (array_diff(self::PERMISSIONS, $granted) !== []) {
            throw new OnboardingFailed('PERMISSIONS_REQUIRED', 'Messenger necesita acceso a la lista de Páginas, a sus mensajes y a su configuración. Volvé a conectar y autorizá todos los permisos.', 422);
        }
        $accounts = $this->graph($userToken)->get($this->url('me/accounts'), ['fields' => 'id,name,access_token,tasks', 'limit' => 100]);
        $this->successful($accounts);
        $pages = [];
        foreach ((array) $accounts->json('data', []) as $page) {
            $id = is_array($page) ? (string) ($page['id'] ?? '') : '';
            $name = is_array($page) && is_string($page['name'] ?? null) ? trim($page['name']) : '';
            $token = is_array($page) ? ($page['access_token'] ?? null) : null;
            // Only Pages on which this person can read and answer messages (Page task MESSAGING).
            if (preg_match('/^\d{1,32}$/', $id) === 1 && $name !== '' && is_string($token) && $token !== ''
                && in_array('MESSAGING', (array) ($page['tasks'] ?? []), true)) {
                $pages[$id] = ['name' => mb_substr($name, 0, 100), 'token' => $token];
            }
        }
        if ($pages === []) {
            throw new OnboardingFailed('NO_PAGES', 'Tu usuario de Facebook no administra ninguna Página con permiso para responder mensajes.', 422);
        }
        Cache::put($this->key('pages', $tenant->id, $user->id, $state), [
            'session' => hash('sha256', $sessionId), 'pages' => Crypt::encryptString(json_encode($pages, JSON_THROW_ON_ERROR)),
        ], now()->addMinutes(10));

        return ['pages' => array_map(fn ($id, $page) => ['id' => (string) $id, 'name' => $page['name']], array_keys($pages), $pages)];
    }

    /**
     * Step 2: connect the Page the admin confirmed. It must be one Meta listed in step 1 for this same
     * state, user and session: a Page ID typed by the browser is never trusted on its own.
     *
     * @return array<string, mixed>
     */
    public function connect(Tenant $tenant, User $user, string $sessionId, #[SensitiveParameter] string $state, string $pageId): array
    {
        $this->requireEnabled($tenant);
        $entry = $this->consume($this->key('pages', $tenant->id, $user->id, $state), $sessionId, fn () => true);
        $pages = json_decode(Crypt::decryptString((string) ($entry['pages'] ?? '')), true);
        $page = is_array($pages) ? ($pages[$pageId] ?? null) : null;
        if (! is_array($page)) {
            throw new OnboardingFailed('PAGE_NOT_ALLOWED', 'Esa Página no está entre las que autorizaste en Facebook. Volvé a iniciar la conexión.', 422);
        }
        $name = (string) $page['name'];
        $token = (string) $page['token'];

        return $this->withPageLock($pageId, function () use ($tenant, $user, $pageId, $name, $token): array {
            // Global exclusivity: one Page must never route messages to two tenants (disconnected rows are renamed).
            $page = DB::table('channel_accounts')->where('channel_type', 'FACEBOOK_MESSENGER')->where('provider_account_id', $pageId);
            $owner = (clone $page)->where('tenant_id', $tenant->id)->first();
            if ((clone $page)->where('tenant_id', '<>', $tenant->id)->exists()) {
                throw new OnboardingFailed('PAGE_TAKEN', 'Esta Página no está disponible para conectar. Contactá al administrador.', 409);
            }
            $subscribe = $this->graph($token)->post($this->url($pageId.'/subscribed_apps'), ['subscribed_fields' => 'messages']);
            if (! $subscribe->successful() || $subscribe->json('success') !== true) {
                Log::warning('messenger.onboarding.subscribe_failed', ['status' => $subscribe->status(), 'code' => $subscribe->json('error.code')]);
                throw new OnboardingFailed('SUBSCRIPTION_FAILED', 'Meta no confirmó la recepción de mensajes de esa Página. Volvé a conectar.', 502);
            }

            return DB::transaction(function () use ($tenant, $user, $owner, $pageId, $name, $token): array {
                $this->activeActor($tenant->id, $user->id);
                $integration = $owner === null ? null : DB::table('integration_connections')->where('tenant_id', $tenant->id)->where('id', $owner->integration_id)->lockForUpdate()->first();
                // A Page loaded by hand (EVP-37) may share its integration with other channels: never take it over here.
                if ($owner !== null && ($integration === null || $integration->provider !== 'META'
                    || (json_decode((string) $integration->settings_json, true)['messenger_login'] ?? false) !== true)) {
                    throw new OnboardingFailed('CONNECTION_CONFLICT', 'La conexión existente de esta Página necesita revisión del administrador.', 409);
                }
                $label = mb_substr('Messenger '.$name, 0, 120);
                $values = ['status' => 'ACTIVE', 'provider_app_id' => config('services.meta.app_id'), 'api_version' => config('services.meta.graph_version'), 'name' => $label,
                    'settings_json' => json_encode(['messenger_login' => true, 'page_id' => $pageId], JSON_THROW_ON_ERROR)];
                $metadata = json_encode(['page_name' => $name], JSON_THROW_ON_ERROR);
                if ($integration === null) {
                    $integrationId = (int) DB::table('integration_connections')->insertGetId($values + ['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'provider' => 'META']);
                    DB::table('channel_accounts')->insert(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'integration_id' => $integrationId,
                        'channel_type' => 'FACEBOOK_MESSENGER', 'provider_account_id' => $pageId, 'display_name' => $label, 'metadata_json' => $metadata, 'status' => 'ACTIVE']);
                } else {
                    $integrationId = (int) $integration->id;
                    DB::table('integration_connections')->where('tenant_id', $tenant->id)->where('id', $integrationId)->update($values);
                    DB::table('channel_accounts')->where('tenant_id', $tenant->id)->where('id', $owner->id)->update(['status' => 'ACTIVE', 'display_name' => $label, 'metadata_json' => $metadata]);
                }
                $this->tokens->store($tenant->id, $integrationId, $token);
                $this->audit($tenant->id, $user->id, $integrationId, 'MESSENGER_CONNECTED', $pageId);

                return $this->connection($tenant->id, $integrationId);
            });
        });
    }

    /**
     * Like WhatsApp W9a: locally it always happens (integration REVOKED, token erased, Page freed for a
     * later connection, original ID kept in metadata); Meta is asked best-effort to stop sending webhooks.
     */
    public function disconnect(Tenant $tenant, User $user, string $publicId): void
    {
        $pageId = $this->messengerIntegration($tenant->id, $publicId, false)?->page_id;
        if (! is_string($pageId)) {
            throw new OnboardingFailed('NOT_FOUND', 'No encontramos esa conexión de Messenger.', 404);
        }
        $token = $this->withPageLock($pageId, fn (): array => DB::transaction(function () use ($tenant, $user, $publicId, $pageId): array {
            $integration = $this->messengerIntegration($tenant->id, $publicId, true);
            if ($integration === null || $integration->page_id !== $pageId) {
                throw new OnboardingFailed('CONNECTION_CHANGED', 'La conexión cambió. Actualizá el estado y volvé a intentarlo.', 409);
            }
            $token = $this->tokens->stored($tenant->id, (int) $integration->id);
            DB::table('integration_connections')->where('tenant_id', $tenant->id)->where('id', $integration->id)->update(['status' => 'REVOKED'] + IntegrationTokens::erased());
            DB::table('channel_accounts')->where('tenant_id', $tenant->id)->where('integration_id', $integration->id)
                ->where('provider_account_id', 'not like', 'disconnected:%')->update([
                    'metadata_json' => DB::raw("JSON_SET(COALESCE(metadata_json, JSON_OBJECT()), '$.disconnected_page_id', provider_account_id)"),
                    'provider_account_id' => DB::raw("CONCAT('disconnected:', id)"),
                    'status' => 'DISCONNECTED',
                ]);
            $this->audit($tenant->id, $user->id, (int) $integration->id, 'MESSENGER_DISCONNECTED', $pageId);

            return ['token' => $token];
        }))['token'];

        if ($token !== null) {
            try {
                $response = $this->graph($token)->delete($this->url($pageId.'/subscribed_apps'));
                if (! $response->successful()) {
                    Log::warning('messenger.disconnect.unsubscribe_failed', ['status' => $response->status(), 'code' => $response->json('error.code')]);
                }
            } catch (ConnectionException) {
                Log::warning('messenger.disconnect.unsubscribe_failed', ['status' => 0, 'code' => 'connection']);
            }
        }
    }

    /** @return list<array{id: string, page_id: string, page_name: string|null, status: string}> */
    public function connections(int $tenantId): array
    {
        return DB::table('channel_accounts as ca')->join('integration_connections as ic', fn ($j) => $j->on('ic.id', '=', 'ca.integration_id')->on('ic.tenant_id', '=', 'ca.tenant_id'))
            ->where('ca.tenant_id', $tenantId)->where('ca.channel_type', 'FACEBOOK_MESSENGER')->where('ca.status', '<>', 'DISCONNECTED')
            ->where('ic.provider', 'META')->where('ic.settings_json->messenger_login', true)->orderBy('ca.id')
            ->get(['ic.public_id', 'ic.status', 'ca.provider_account_id', 'ca.metadata_json'])
            ->map(fn ($row) => ['id' => (string) $row->public_id, 'page_id' => (string) $row->provider_account_id,
                'page_name' => json_decode((string) $row->metadata_json, true)['page_name'] ?? null, 'status' => (string) $row->status])
            ->values()->all();
    }

    private function messengerIntegration(int $tenantId, string $publicId, bool $lock): ?object
    {
        $query = DB::table('integration_connections')->where('tenant_id', $tenantId)->where('public_id', $publicId)->where('provider', 'META');
        $row = ($lock ? $query->lockForUpdate() : $query)->first(['id', 'settings_json']);
        $settings = $row === null ? [] : (json_decode((string) $row->settings_json, true) ?: []);
        if ($row === null || ($settings['messenger_login'] ?? false) !== true || ! is_string($settings['page_id'] ?? null)) {
            return null;
        }

        return (object) ['id' => (int) $row->id, 'page_id' => $settings['page_id']];
    }

    /** @return array<string, mixed> */
    private function connection(int $tenantId, int $integrationId): array
    {
        $publicId = DB::table('integration_connections')->where('tenant_id', $tenantId)->where('id', $integrationId)->value('public_id');

        return array_values(array_filter($this->connections($tenantId), fn ($row) => $row['id'] === $publicId))[0];
    }

    /**
     * @param  callable(array<string, mixed>): bool  $valid
     * @return array<string, mixed>
     */
    private function consume(string $key, string $sessionId, callable $valid): array
    {
        $entry = Cache::lock($key.':consume', 10)->get(function () use ($key, $sessionId, $valid): ?array {
            $entry = Cache::get($key);
            if (! is_array($entry) || ! hash_equals((string) ($entry['session'] ?? ''), hash('sha256', $sessionId)) || ! $valid($entry)) {
                return null;
            }
            Cache::forget($key);

            return $entry;
        });
        if (! is_array($entry)) {
            throw new OnboardingFailed('INVALID_STATE', 'La conexión venció o pertenece a otra sesión. Volvé a iniciarla desde Configuración.', 422);
        }

        return $entry;
    }

    private function redirectUri(Tenant $tenant): string
    {
        $overrides = config('services.meta.messenger_redirect_uris', []);
        if (! is_array($overrides)) {
            return '';
        }
        $uri = $overrides[$tenant->slug] ?? config('services.meta.messenger_redirect_uri');

        return is_string($uri) ? $uri : '';
    }

    private function requireEnabled(Tenant $tenant): void
    {
        if (! $this->enabled($tenant)) {
            throw new OnboardingFailed('ONBOARDING_DISABLED', 'La conexión con Messenger todavía no está habilitada en este entorno.', 503);
        }
    }

    private function activeActor(int $tenantId, int $userId): void
    {
        $tenant = Tenant::query()->whereKey($tenantId)->where('status', 'ACTIVE')->lockForUpdate()->first();
        $actor = User::query()->where('tenant_id', $tenantId)->whereKey($userId)->lockForUpdate()->first();
        abort_unless($tenant !== null && $actor !== null && app(AuthorizationService::class)->allows($actor, Capability::MANAGE_INTEGRATIONS), 403);
    }

    private function key(string $kind, int $tenantId, int $userId, #[SensitiveParameter] string $state): string
    {
        return 'fb:oauth:'.$kind.':'.$tenantId.':'.$userId.':'.hash('sha256', $state);
    }

    private function accessToken(Response $response): string
    {
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            Log::warning('messenger.onboarding.exchange_failed', ['status' => $response->status(), 'code' => $response->json('error.code')]);
            throw new OnboardingFailed('EXCHANGE_FAILED', 'Meta no confirmó el acceso a Facebook. Volvé a iniciar la conexión.', 502);
        }

        return $token;
    }

    private function successful(Response $response): void
    {
        if (! $response->successful()) {
            Log::warning('messenger.onboarding.meta_failed', ['status' => $response->status(), 'code' => $response->json('error.code')]);
            throw new OnboardingFailed('META_FAILED', 'Meta no pudo completar la conexión. Volvé a iniciarla desde Configuración.', 502);
        }
    }

    private function graph(#[SensitiveParameter] ?string $token = null): PendingRequest
    {
        return $token === null ? Http::timeout(10) : Http::withToken($token)->timeout(10);
    }

    private function url(string $path): string
    {
        return 'https://graph.facebook.com/'.config('services.meta.graph_version').'/'.$path;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    private function withPageLock(string $pageId, callable $operation): mixed
    {
        $lock = 'fb-page:'.substr(hash('sha256', DB::getDatabaseName().':'.$pageId), 0, 48);
        if ((int) DB::selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lock])->acquired !== 1) {
            throw new OnboardingFailed('CONNECTION_BUSY', 'Hay otra operación sobre esta Página en curso. Volvé a intentarlo en unos segundos.', 409);
        }
        try {
            return $operation();
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [$lock]);
        }
    }

    private function audit(int $tenantId, int $userId, int $integrationId, string $action, string $pageId): void
    {
        DB::table('audit_logs')->insert(['tenant_id' => $tenantId, 'actor_type' => 'USER', 'actor_user_id' => $userId, 'action_code' => $action,
            'entity_type' => 'INTEGRATION_CONNECTION', 'entity_id' => $integrationId, 'occurred_at' => now(),
            'metadata_json' => json_encode(['page_id' => $pageId], JSON_THROW_ON_ERROR)]);
    }
}
