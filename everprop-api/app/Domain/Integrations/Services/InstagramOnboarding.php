<?php

namespace App\Domain\Integrations\Services;

use App\Console\Commands\RefreshIntegrationTokens;
use App\Domain\Identity\Enums\Capability;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Integrations\Exceptions\OnboardingFailed;
use App\Domain\Integrations\Notifications\IntegrationRevoked;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use SensitiveParameter;

/** Instagram Login uses the panel's first-party session; only the server exchanges or stores credentials. */
final class InstagramOnboarding
{
    public function __construct(private readonly IntegrationTokens $tokens) {}

    public function enabled(Tenant $tenant): bool
    {
        $uri = $this->redirectUri($tenant);
        $host = parse_url($uri, PHP_URL_HOST);
        $selector = config('tenancy.hosts', [])[$host ?? ''] ?? null;
        $scheme = parse_url($uri, PHP_URL_SCHEME);

        return (bool) config('services.meta.instagram_onboarding_enabled')
            && (app()->environment(['local', 'testing']) || config('cache.default') === 'redis')
            && preg_match('/^\d{1,32}$/', (string) config('services.meta.instagram_app_id')) === 1
            && (string) config('services.meta.instagram_app_secret') !== ''
            && in_array($selector, [$tenant->slug, $tenant->public_id], true)
            && ($scheme === 'https' || (app()->environment(['local', 'testing']) && $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true)))
            && parse_url($uri, PHP_URL_PATH) === '/integrations/instagram/callback'
            && ! parse_url($uri, PHP_URL_QUERY) && ! parse_url($uri, PHP_URL_FRAGMENT)
            && ! parse_url($uri, PHP_URL_USER) && ! parse_url($uri, PHP_URL_PASS);
    }

    public function authorize(Tenant $tenant, User $user, string $sessionId): string
    {
        $this->requireEnabled($tenant);
        $redirect = $this->redirectUri($tenant);
        $state = bin2hex(random_bytes(32));
        Cache::put($this->stateKey($tenant->id, $user->id, $state), [
            'session' => hash('sha256', $sessionId), 'redirect' => $redirect,
        ], now()->addMinutes(10));

        return 'https://www.instagram.com/oauth/authorize?'.http_build_query([
            'client_id' => config('services.meta.instagram_app_id'), 'redirect_uri' => $redirect,
            'response_type' => 'code', 'scope' => 'instagram_business_basic,instagram_business_manage_messages', 'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array<string, mixed> */
    public function connect(Tenant $tenant, User $user, string $sessionId, #[SensitiveParameter] string $state, #[SensitiveParameter] ?string $code, bool $cancelled): array
    {
        $this->requireEnabled($tenant);
        $redirect = $this->redirectUri($tenant);
        $key = $this->stateKey($tenant->id, $user->id, $state);
        $consumed = Cache::lock($key.':consume', 10)->get(function () use ($key, $sessionId, $redirect): bool {
            $entry = Cache::get($key);
            if (! is_array($entry) || ! hash_equals((string) ($entry['session'] ?? ''), hash('sha256', $sessionId))
                || ($entry['redirect'] ?? null) !== $redirect) {
                return false;
            }
            Cache::forget($key);

            return true;
        });
        if ($consumed !== true) {
            throw new OnboardingFailed('INVALID_STATE', 'La conexión venció o pertenece a otra sesión. Volvé a iniciarla desde Ajustes.', 422);
        }
        if ($cancelled || $code === null) {
            throw new OnboardingFailed('CANCELLED', 'No se conectó Instagram. Podés volver a intentarlo desde Ajustes.', 422);
        }
        $exchange = Http::asForm()->timeout(10)->post('https://api.instagram.com/oauth/access_token', [
            'client_id' => config('services.meta.instagram_app_id'), 'client_secret' => config('services.meta.instagram_app_secret'),
            'grant_type' => 'authorization_code', 'redirect_uri' => $redirect, 'code' => $code,
        ]);
        $this->successful($exchange);
        $short = $exchange->json('data.0', $exchange->json());
        if (! is_array($short)) {
            throw new OnboardingFailed('TOKEN_FAILED', 'Meta no confirmó el acceso a Instagram. Volvé a conectar.', 502);
        }
        $permissions = $short['permissions'] ?? [];
        $permissions = is_string($permissions) ? explode(',', $permissions) : $permissions;
        if (! is_array($permissions) || count(array_filter($permissions, 'is_string')) !== count($permissions)
            || array_diff(['instagram_business_basic', 'instagram_business_manage_messages'], $permissions) !== []) {
            throw new OnboardingFailed('PERMISSIONS_REQUIRED', 'Instagram necesita acceso al perfil profesional y a los mensajes. Volvé a conectar y autorizá ambos permisos.', 422);
        }
        $shortToken = $this->token($short['access_token'] ?? null);
        $long = Http::timeout(10)->get('https://graph.instagram.com/access_token', [
            'grant_type' => 'ig_exchange_token', 'client_secret' => config('services.meta.instagram_app_secret'), 'access_token' => $shortToken,
        ]);
        $this->successful($long);
        $token = $this->token($long->json('access_token'));
        $expires = $this->expires($long);
        $identityResponse = Http::withToken($token)->timeout(10)->get($this->url('me'), ['fields' => 'id,user_id,username']);
        $this->successful($identityResponse);
        $identity = $identityResponse->json('data.0', $identityResponse->json());
        if (! is_array($identity)) {
            throw new OnboardingFailed('IDENTITY_FAILED', 'Meta no confirmó la identidad de la cuenta profesional. Volvé a conectar.', 502);
        }
        $accountId = (string) ($identity['user_id'] ?? '');
        $appScopedId = (string) ($identity['id'] ?? '');
        $username = $identity['username'] ?? null;
        // OAuth returns the app-scoped ID; webhooks and channel routing use the professional account ID.
        if (! preg_match('/^\d{1,32}$/', $accountId) || ! preg_match('/^\d{1,32}$/', $appScopedId)
            || $appScopedId !== (string) ($short['user_id'] ?? '')
            || ! is_string($username) || ! preg_match('/^[a-zA-Z0-9_.]{1,30}$/', $username)) {
            throw new OnboardingFailed('IDENTITY_FAILED', 'Meta no confirmó la identidad de la cuenta profesional. Volvé a conectar.', 502);
        }

        return $this->withAccountLock($accountId, function () use ($tenant, $user, $accountId, $appScopedId, $username, $token, $expires): array {
            // Global exclusivity check: the same Instagram account must never route messages to two tenants.
            $owner = DB::table('channel_accounts')->where('channel_type', 'INSTAGRAM_DM')->where('provider_account_id', $accountId)->first();
            if ($owner !== null && (int) $owner->tenant_id !== (int) $tenant->id) {
                throw new OnboardingFailed('ACCOUNT_TAKEN', 'Esta cuenta no está disponible para conectar. Contactá al administrador.', 409);
            }
            $subscribe = Http::withToken($token)->timeout(10)->post($this->url($accountId.'/subscribed_apps'), ['subscribed_fields' => 'messages,messaging_seen']);
            $this->successful($subscribe);
            if ($subscribe->json('success') !== true) {
                throw new OnboardingFailed('SUBSCRIPTION_FAILED', 'Meta no confirmó la recepción de mensajes. Volvé a conectar.', 502);
            }

            return DB::transaction(function () use ($tenant, $user, $owner, $accountId, $appScopedId, $username, $token, $expires): array {
                $this->activeActor($tenant->id, $user->id);
                $now = now();
                $integration = $owner === null ? null : DB::table('integration_connections')->where('tenant_id', $tenant->id)->where('id', $owner->integration_id)->lockForUpdate()->first();
                if ($owner !== null && ($integration === null || $integration->provider !== 'META'
                    || (json_decode((string) $integration->settings_json, true)['instagram_login'] ?? false) !== true)) {
                    throw new OnboardingFailed('CONNECTION_CONFLICT', 'La conexión existente necesita revisión del administrador.', 409);
                }
                $settings = $integration === null ? [] : json_decode((string) $integration->settings_json, true);
                $values = ['status' => 'ACTIVE', 'api_version' => config('services.meta.graph_version'), 'name' => 'Instagram '.$username,
                    'settings_json' => json_encode(array_merge($settings ?? [], ['instagram_login' => true, 'token_issued_at' => $now->toIso8601String()]), JSON_THROW_ON_ERROR)];
                if ($integration === null) {
                    $integrationId = (int) DB::table('integration_connections')->insertGetId($values + ['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'provider' => 'META']);
                    DB::table('channel_accounts')->insert(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'integration_id' => $integrationId,
                        'channel_type' => 'INSTAGRAM_DM', 'provider_account_id' => $accountId, 'display_name' => 'Instagram '.$username,
                        'metadata_json' => json_encode(['username' => $username, 'app_scoped_id' => $appScopedId], JSON_THROW_ON_ERROR), 'status' => 'ACTIVE']);
                } else {
                    $integrationId = (int) $integration->id;
                    DB::table('integration_connections')->where('tenant_id', $tenant->id)->where('id', $integrationId)->update($values);
                    $metadata = json_decode((string) $owner->metadata_json, true) ?? [];
                    DB::table('channel_accounts')->where('tenant_id', $tenant->id)->where('id', $owner->id)->update([
                        'status' => 'ACTIVE', 'display_name' => 'Instagram '.$username, 'metadata_json' => json_encode(array_merge($metadata, ['username' => $username, 'app_scoped_id' => $appScopedId]), JSON_THROW_ON_ERROR),
                    ]);
                }
                $this->tokens->store($tenant->id, $integrationId, $token, $expires);
                $this->audit($tenant->id, $user->id, $integrationId, 'INSTAGRAM_CONNECTED');

                return $this->connection($tenant->id, $integrationId);
            });
        });
    }

    /** @return array<string, mixed> */
    public function refresh(Tenant $tenant, User $user, string $publicId): array
    {
        $channel = DB::table('channel_accounts as ca')->join('integration_connections as ic', fn ($j) => $j->on('ic.id', '=', 'ca.integration_id')->on('ic.tenant_id', '=', 'ca.tenant_id'))
            ->where('ca.tenant_id', $tenant->id)->where('ic.public_id', $publicId)->where('ic.provider', 'META')->where('ca.channel_type', 'INSTAGRAM_DM')->first(['ca.provider_account_id', 'ic.id']);
        abort_if($channel === null, 404);

        return $this->renew($tenant->id, (int) $channel->id, (string) $channel->provider_account_id, $user->id);
    }

    /** EVP-128: the daily scheduler renews without an actor (audited as SYSTEM); same lock, checks and race guards. */
    public function refreshScheduled(int $tenantId, int $integrationId, string $accountId): void
    {
        $this->renew($tenantId, $integrationId, $accountId, null);
    }

    /** @return array<string, mixed> */
    private function renew(int $tenantId, int $integrationId, string $accountId, ?int $actorId): array
    {
        $channel = (object) ['id' => $integrationId];

        return $this->withAccountLock($accountId, function () use ($tenantId, $actorId, $channel): array {
            $row = DB::table('integration_connections')->where('tenant_id', $tenantId)->where('id', $channel->id)->first();
            $token = $this->tokens->forSending($tenantId, $channel->id);
            $settings = json_decode((string) $row->settings_json, true) ?? [];
            if ($token === null || $row->token_expires_at === null || empty($settings['token_issued_at']) || ($settings['instagram_login'] ?? false) !== true) {
                throw new OnboardingFailed('RECONNECT_REQUIRED', 'Volvé a conectar Instagram para renovar el acceso y confirmar su vigencia.', 422);
            }
            if (CarbonImmutable::parse($settings['token_issued_at'])->addDay()->isFuture()) {
                throw new OnboardingFailed('REFRESH_TOO_EARLY', 'Meta permite renovar el acceso después de las primeras 24 horas.', 422);
            }
            $response = Http::timeout(10)->get('https://graph.instagram.com/refresh_access_token', ['grant_type' => 'ig_refresh_token', 'access_token' => $token]);
            $this->successful($response);
            $newToken = $this->token($response->json('access_token'));
            $expires = $this->expires($response);

            return DB::transaction(function () use ($tenantId, $actorId, $channel, $token, $newToken, $expires, $settings): array {
                if ($actorId !== null) {
                    $this->activeActor($tenantId, $actorId);
                } else {
                    abort_unless(Tenant::query()->whereKey($tenantId)->where('status', 'ACTIVE')->lockForUpdate()->exists(), 403);
                }
                DB::table('integration_connections')->where('tenant_id', $tenantId)->where('id', $channel->id)->lockForUpdate()->first();
                if (! hash_equals($token, (string) $this->tokens->forSending($tenantId, $channel->id))) {
                    throw new OnboardingFailed('CONNECTION_CHANGED', 'La conexión cambió durante la renovación. Revisá su estado antes de continuar.', 409);
                }
                $this->tokens->store($tenantId, $channel->id, $newToken, $expires);
                $settings['token_issued_at'] = now()->toIso8601String();
                DB::table('integration_connections')->where('tenant_id', $tenantId)->where('id', $channel->id)->update(['settings_json' => json_encode($settings, JSON_THROW_ON_ERROR)]);
                $this->audit($tenantId, $actorId, $channel->id, 'INSTAGRAM_TOKEN_REFRESHED');

                return $this->connection($tenantId, $channel->id);
            });
        });
    }

    /**
     * EVP-356: Meta's deauthorize and data-deletion callbacks. The signed request only names the Instagram user;
     * the tenant always comes from our own channel mapping, never from the request. Both stop the channel and
     * erase its credential; deletion also drops the account's username and IDs. Conversations stay with the tenant.
     */
    public function forget(string $instagramUserId, CarbonImmutable $issuedAt, bool $erase, ?string $confirmation = null): int
    {
        $handled = 0;
        // Meta may send the professional account ID or the app-scoped one; a deletion also reaches channels already
        // disconnected by a deauthorization, which kept the account ID in metadata.
        $rows = DB::table('channel_accounts')->where('channel_type', 'INSTAGRAM_DM')
            ->where(fn ($q) => $q->where('provider_account_id', $instagramUserId)
                ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(metadata_json, '$.app_scoped_id')) = ?", [$instagramUserId])
                ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(metadata_json, '$.disconnected_account_id')) = ?", [$instagramUserId]))
            ->when(! $erase, fn ($q) => $q->where('provider_account_id', 'not like', 'disconnected:%'))
            ->get(['id', 'tenant_id', 'integration_id', 'provider_account_id', 'metadata_json']);
        foreach ($rows as $row) {
            // Lock on the real account ID (kept in metadata once disconnected), the same key a reconnection takes.
            $account = str_starts_with((string) $row->provider_account_id, 'disconnected:')
                ? (string) (json_decode((string) $row->metadata_json, true)['disconnected_account_id'] ?? $row->provider_account_id) : (string) $row->provider_account_id;
            // Waits a few seconds: Meta sends deauthorize and deletion almost together, and a connect may hold the lock.
            $this->withAccountLock($account, fn (): array => DB::transaction(function () use ($row, $issuedAt, $erase, $confirmation, &$handled): array {
                $tenantId = (int) $row->tenant_id;
                $channel = DB::table('channel_accounts')->where('tenant_id', $tenantId)->where('id', $row->id)
                    ->where('provider_account_id', $row->provider_account_id)->lockForUpdate()->first(['id', 'metadata_json']);
                $integration = DB::table('integration_connections')->where('tenant_id', $tenantId)->where('id', $row->integration_id)
                    ->lockForUpdate()->first(['id', 'public_id', 'status', 'provider', 'settings_json']);
                $settings = $integration === null ? [] : (json_decode((string) $integration->settings_json, true) ?? []);
                if ($channel === null || $integration === null || $integration->provider !== 'META' || ($settings['instagram_login'] ?? false) !== true) {
                    return []; // Changed meanwhile, or not an Instagram Login connection: never cut a shared integration.
                }
                $active = ! str_starts_with((string) $row->provider_account_id, 'disconnected:');
                if ($active && ! empty($settings['token_issued_at']) && CarbonImmutable::parse($settings['token_issued_at'])->greaterThan($issuedAt)) {
                    return []; // Reconnected after Meta issued this request: a late or replayed callback must not undo it.
                }
                DB::table('integration_connections')->where('tenant_id', $tenantId)->where('id', $integration->id)
                    ->update(['status' => 'REVOKED'] + IntegrationTokens::erased() + ($erase ? ['name' => 'Instagram (datos eliminados)'] : []));
                DB::table('channel_accounts')->where('tenant_id', $tenantId)->where('id', $channel->id)->update([
                    'metadata_json' => $erase ? null : json_encode(array_merge(json_decode((string) $channel->metadata_json, true) ?? [],
                        ['disconnected_account_id' => (string) $row->provider_account_id]), JSON_THROW_ON_ERROR),
                    'provider_account_id' => 'disconnected:'.$channel->id,
                    'status' => 'DISCONNECTED',
                ] + ($erase ? ['display_name' => 'Instagram (datos eliminados)'] : []));
                DB::table('audit_logs')->insert(['tenant_id' => $tenantId, 'actor_type' => 'INTEGRATION', 'action_code' => $erase ? 'INSTAGRAM_DATA_DELETED' : 'INSTAGRAM_DEAUTHORIZED',
                    'entity_type' => 'INTEGRATION_CONNECTION', 'entity_id' => $integration->id, 'occurred_at' => now(),
                    'metadata_json' => $confirmation === null ? null : json_encode(['confirmation_code' => $confirmation], JSON_THROW_ON_ERROR)]);
                if ($integration->status !== 'REVOKED') {
                    IntegrationRevoked::sendFor($tenantId, (string) $integration->public_id, channel: 'instagram');
                }
                $handled++;

                return [];
            }), 5);
        }

        return $handled;
    }

    /** @return list<array<string, mixed>> */
    public function connections(int $tenantId): array
    {
        return DB::table('channel_accounts as ca')->join('integration_connections as ic', fn ($j) => $j->on('ic.id', '=', 'ca.integration_id')->on('ic.tenant_id', '=', 'ca.tenant_id'))
            ->where('ca.tenant_id', $tenantId)->where('ca.channel_type', 'INSTAGRAM_DM')->where('ic.provider', 'META')->orderBy('ca.id')
            ->get(['ic.public_id', 'ic.status', 'ic.token_expires_at', 'ca.metadata_json', 'ca.display_name'])->map(function ($row): array {
                $expiry = $row->token_expires_at === null ? null : CarbonImmutable::parse($row->token_expires_at, 'UTC');

                return ['id' => $row->public_id, 'status' => $row->status,
                    'username' => json_decode((string) $row->metadata_json, true)['username'] ?? null,
                    'display_name' => $row->display_name, 'expires_at' => $expiry?->toIso8601String(),
                    // EXPIRING (EVP-128): the daily renewal did not get it past the alert threshold; still usable.
                    'token_status' => $row->status !== 'ACTIVE' ? 'REVOKED' : ($expiry === null ? 'UNKNOWN' : ($expiry->isPast() ? 'EXPIRED'
                        : ($expiry->lessThanOrEqualTo(CarbonImmutable::now()->addDays(RefreshIntegrationTokens::ALERT_DAYS)) ? 'EXPIRING' : 'VALID')))];
            })->values()->all();
    }

    /** @return array<string, mixed> */
    private function connection(int $tenantId, int $integrationId): array
    {
        $publicId = DB::table('integration_connections')->where('tenant_id', $tenantId)->where('id', $integrationId)->value('public_id');

        return array_values(array_filter($this->connections($tenantId), fn ($row) => $row['id'] === $publicId))[0];
    }

    private function redirectUri(Tenant $tenant): string
    {
        $overrides = config('services.meta.instagram_redirect_uris', []);
        if (! is_array($overrides)) {
            return '';
        }
        $uri = $overrides[$tenant->slug] ?? config('services.meta.instagram_redirect_uri');

        return is_string($uri) ? $uri : '';
    }

    private function requireEnabled(Tenant $tenant): void
    {
        if (! $this->enabled($tenant)) {
            throw new OnboardingFailed('ONBOARDING_DISABLED', 'La conexión con Instagram todavía no está habilitada en este entorno.', 503);
        }
    }

    private function activeActor(int $tenantId, int $userId): void
    {
        $tenant = Tenant::query()->whereKey($tenantId)->where('status', 'ACTIVE')->lockForUpdate()->first();
        $actor = User::query()->where('tenant_id', $tenantId)->whereKey($userId)->lockForUpdate()->first();
        abort_unless($tenant !== null && $actor !== null && app(AuthorizationService::class)->allows($actor, Capability::MANAGE_INTEGRATIONS), 403);
    }

    private function stateKey(int $tenantId, int $userId, #[SensitiveParameter] string $state): string
    {
        return 'ig:oauth:'.$tenantId.':'.$userId.':'.hash('sha256', $state);
    }

    private function successful(Response $response): void
    {
        if (! $response->successful()) {
            throw new OnboardingFailed('META_FAILED', 'Meta no pudo completar la conexión. Volvé a iniciarla desde Ajustes.', 502);
        }
    }

    private function url(string $path): string
    {
        return 'https://graph.instagram.com/'.config('services.meta.graph_version').'/'.$path;
    }

    private function token(#[SensitiveParameter] mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            throw new OnboardingFailed('TOKEN_FAILED', 'Meta no confirmó el acceso a Instagram. Volvé a conectar.', 502);
        }

        return $value;
    }

    private function expires(Response $response): CarbonImmutable
    {
        $seconds = $response->json('expires_in');
        if (! is_int($seconds) || $seconds <= 0 || $seconds > 5184000) {
            throw new OnboardingFailed('EXPIRY_FAILED', 'Meta no confirmó la vigencia del acceso. Volvé a conectar.', 502);
        }

        return CarbonImmutable::now()->addSeconds($seconds);
    }

    /** @param callable(): array<string, mixed> $operation
     * @return array<string, mixed> */
    private function withAccountLock(string $accountId, callable $operation, int $waitSeconds = 0): array
    {
        // Same global lock as connect-own: account ownership is exclusive across tenants and both entry points.
        $lock = 'ig-connect:'.substr(hash('sha256', DB::getDatabaseName().':'.$accountId), 0, 48);
        if ((int) DB::selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$lock, $waitSeconds])->acquired !== 1) {
            throw new OnboardingFailed('CONNECTION_BUSY', 'Hay otra conexión en curso. Volvé a intentarlo en unos segundos.', 409);
        }
        try {
            return $operation();
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [$lock]);
        }
    }

    private function audit(int $tenantId, ?int $userId, int $integrationId, string $action): void
    {
        DB::table('audit_logs')->insert(['tenant_id' => $tenantId, 'actor_type' => $userId === null ? 'SYSTEM' : 'USER', 'actor_user_id' => $userId,
            'action_code' => $action, 'entity_type' => 'INTEGRATION_CONNECTION', 'entity_id' => $integrationId, 'occurred_at' => now()]);
    }
}
