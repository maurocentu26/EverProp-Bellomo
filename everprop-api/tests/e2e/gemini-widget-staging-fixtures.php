<?php

use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;

/** Stage fixtures can rotate a single reserved host mapping inside a disposable database. */
final class WidgetStagingFixtures
{
    public const SLOT = 'e2e-gemini-staging-slot';

    public const PANEL = 'https://staging.everprop.app';

    private const DATABASE = 'everprop_staging_e2e';

    private const LOCK = 'everprop-staging-e2e.fixture';

    private string $fingerprint;

    private function __construct(private readonly string $runId) {}

    public function fingerprint(): string
    {
        return $this->fingerprint;
    }

    public static function fromInput(mixed $runId): self
    {
        if (! is_string($runId) || ! preg_match('/\A[a-f0-9]{32}\z/D', $runId)) {
            throw new RuntimeException('STAGING_FIXTURE_RUN_REQUIRED');
        }

        $fixtures = new self($runId);
        $fixtures->fingerprint = self::verifyEnvironment();
        $fixtures->assertRunOwnsDatabase();

        return $fixtures;
    }

    public static function caseWorkerDigest(): string
    {
        return hash('sha256', hash_file('sha256', __FILE__)
            .hash_file('sha256', __DIR__.'/gemini-widget-case-worker.php')
            .hash_file('sha256', __DIR__.'/gemini-widget-database-faults.php')
            .hash_file('sha256', __DIR__.'/gemini-widget-provider-failures.php')
            .hash_file('sha256', __DIR__.'/gemini-widget-provider-fixtures.php'));
    }

    public static function verifyEnvironment(): string
    {
        $hosts = config('tenancy.hosts', []);
        $api = 'api-staging.everprop.app';
        $panel = 'staging.everprop.app';
        $panelHost = $hosts[$panel] ?? null;
        if (getenv('E2E_GEMINI_STAGING_FIXTURES') !== '1' || ! app()->environment('production')
            || config('services.gemini.railway_environment') !== 'staging' || config('app.debug')
            || config('tenancy.allow_local_resolver') || config('services.meta.send_enabled')
            || (int) config('conversations.web_new_conversation_alerts_per_10_minutes') !== 0
            || config('queue.default') !== 'database'
            || ! in_array(config('queue.connections.database.connection'), [null, DB::getDefaultConnection()], true)
            || ! str_starts_with((string) config('cache.prefix'), 'everprop_staging_e2e_')
            || ($hosts[$api] ?? null) !== self::SLOT || array_diff(array_keys($hosts), [$api, $panel]) !== []
            || (filled(config('tenancy.panel_signing_key')) ? $panelHost !== self::SLOT : ! in_array($panelHost, [null, self::SLOT], true))) {
            throw new RuntimeException('STAGING_FIXTURE_ENVIRONMENT_REJECTED');
        }

        if (DB::connection()->getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== self::DATABASE) {
            throw new RuntimeException('STAGING_FIXTURE_DATABASE_REJECTED');
        }
        $identity = DB::selectOne('SELECT DATABASE() AS database_name, CURRENT_USER() AS account, @@server_uuid AS server_id', [], false);
        if ($identity?->database_name !== self::DATABASE || str_starts_with(strtolower((string) $identity->account), 'root@')
            || DB::table('web_push_subscriptions')->exists()) {
            throw new RuntimeException('STAGING_FIXTURE_DATABASE_REJECTED');
        }

        return hash('sha256', implode('|', [
            $identity->database_name, $identity->server_id, (string) config('cache.prefix'),
        ]));
    }

    private function assertRunOwnsDatabase(): void
    {
        if (Tenant::query()->where(fn ($query) => $query
            ->whereNull('settings_json->gemini_widget_staging->run')
            ->orWhere('settings_json->gemini_widget_staging->run', '<>', $this->runId))->exists()) {
            throw new RuntimeException('STAGING_FIXTURE_DATABASE_ALREADY_OWNED');
        }
    }

    /** @param Closure(): Tenant $seed */
    public function prepare(string $slug, Closure $seed): Tenant
    {
        if ($slug === self::SLOT || (int) DB::selectOne('SELECT GET_LOCK(?, 0) AS acquired', [self::LOCK], false)?->acquired !== 1) {
            throw new RuntimeException('STAGING_FIXTURE_SLOT_UNAVAILABLE');
        }

        try {
            return DB::transaction(function () use ($slug, $seed): Tenant {
                $this->assertRunOwnsDatabase();
                if (Tenant::query()->where('slug', $slug)->exists()) {
                    throw new RuntimeException('STAGING_FIXTURE_ALREADY_PREPARED');
                }
                $previous = Tenant::query()->where('slug', self::SLOT)->lockForUpdate()->first();
                if ($previous !== null) {
                    $this->requireSettledPreviousFixture((int) $previous->id);
                    $original = data_get($previous->settings_json, 'gemini_widget_staging.slug');
                    if (! is_string($original) || ! preg_match('/\Ae2e-gemini-[a-z0-9-]{8,48}\z/D', $original) || $original === self::SLOT) {
                        throw new RuntimeException('STAGING_FIXTURE_SLOT_UNAVAILABLE');
                    }
                    $previous->update(['slug' => $original]);
                }

                $tenant = $seed();
                $this->mark($tenant, $slug);
                $tenant->update(['slug' => self::SLOT]);

                return $tenant;
            });
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?)', [self::LOCK], false);
        }
    }

    public function mark(Tenant $tenant, ?string $fixtureSlug = null): void
    {
        $settings = $tenant->settings_json ?? [];
        $settings['gemini_widget_staging'] = ['run' => $this->runId, 'slug' => $fixtureSlug];
        $tenant->update(['settings_json' => $settings]);
    }

    public function activeTenant(string $fixtureSlug): Tenant
    {
        $tenant = Tenant::query()->where('slug', self::SLOT)
            ->where('settings_json->gemini_widget_staging->run', $this->runId)
            ->where('settings_json->gemini_widget_staging->slug', $fixtureSlug)->first();
        if ($tenant === null) {
            throw new RuntimeException('STAGING_FIXTURE_NOT_ACTIVE');
        }

        return $tenant;
    }

    private function requireSettledPreviousFixture(int $tenantId): void
    {
        $unprocessed = DB::table('messages as m')->where('m.tenant_id', $tenantId)->where('m.direction', 'INBOUND')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('chatbot_runs as r')
                ->whereColumn('r.tenant_id', 'm.tenant_id')->whereColumn('r.conversation_id', 'm.conversation_id')
                ->whereColumn('r.input_sequence', 'm.sequence')->whereIn('r.status', ['SUCCEEDED', 'FAILED', 'CANCELLED'])
                ->where(fn ($q) => $q->whereNull('r.error_code')->orWhere('r.error_code', '<>', 'RUN_TIMEOUT')))->exists();
        if ($unprocessed || DB::table('usage_ledger')->where('tenant_id', $tenantId)->whereIn('status', ['RESERVED', 'UNKNOWN'])->exists()) {
            throw new RuntimeException('STAGING_PREVIOUS_FIXTURE_NOT_SETTLED');
        }
    }
}
