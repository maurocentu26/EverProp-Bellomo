<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Minishlink\WebPush\VAPID;
use Tests\TestCase;

final class ProductionEnvironmentTest extends TestCase
{
    public function test_simulation_routes_are_not_exposed(): void
    {
        foreach (['/setup-simulation-database', '/api/setup-simulation-database', '/api/v1/setup-simulation-database'] as $path) {
            $this->getJson($path)->assertNotFound();
        }
    }

    public function test_production_check_rejects_local_and_accepts_secure_configuration(): void
    {
        $this->artisan('everprop:production-check')->assertFailed();
        $this->app->detectEnvironment(fn () => 'production');
        config([
            'app.debug' => false, 'app.key' => 'base64:'.base64_encode(str_repeat('x', 32)),
            'app.url' => 'https://api.example.com', 'database.default' => 'mysql',
            'session.driver' => 'redis', 'cache.default' => 'redis', 'queue.default' => 'redis',
            'session.secure' => true, 'session.http_only' => true, 'session.encrypt' => true,
            'tenancy.hosts' => ['api.example.com' => 'bellomo'], 'tenancy.trusted_hosts' => ['api.example.com'],
            'tenancy.allow_local_resolver' => false, 'cors.allowed_origins' => ['https://app.example.com'],
        ]);
        $this->artisan('everprop:production-check --connections')
            ->expectsOutputToContain('OK Schema: project landing')
            ->expectsOutputToContain('OK Schema: project intakes')
            ->expectsOutputToContain('OK Schema: deleted leads closed')
            ->expectsOutputToContain('OK Schema: lead portfolios')
            ->assertSuccessful();
        DB::beginTransaction();
        try {
            DB::table('schema_versions')->where('version', '2026-10-22.001')->delete();
            $this->artisan('everprop:production-check --connections')
                ->expectsOutputToContain('FAIL Schema: project landing')->assertFailed();
        } finally {
            DB::rollBack();
        }
        DB::beginTransaction();
        try {
            DB::table('schema_versions')->where('version', '2026-12-09.001')->delete();
            $this->artisan('everprop:production-check --connections')
                ->expectsOutputToContain('FAIL Schema: lead portfolios')->assertFailed();
        } finally {
            DB::rollBack();
        }
        config(['webpush.public_key' => null, 'webpush.private_key' => null, 'webpush.subject' => null]);
        $this->artisan('everprop:production-check --webpush')->assertFailed();
        $keys = VAPID::createVapidKeys();
        config(['webpush.public_key' => $keys['publicKey'], 'webpush.private_key' => $keys['privateKey'],
            'webpush.subject' => 'mailto:qa@example.invalid', 'webpush.connection' => 'database']);
        $this->artisan('everprop:production-check --webpush')->assertSuccessful();
        config(['webpush.connection' => 'sync']);
        $this->artisan('everprop:production-check --webpush')->assertFailed();
        config(['webpush.connection' => 'database', 'webpush.subject' => 'invalid-subject']);
        $this->artisan('everprop:production-check --webpush')->assertFailed();
        config(['session.driver' => 'database', 'cache.default' => 'database', 'queue.default' => 'sync']);
        $this->artisan('everprop:production-check')->assertSuccessful();
        config(['session.driver' => 'file']);
        $this->artisan('everprop:production-check')->assertFailed();
        config(['session.driver' => 'database']);
        config(['app.key' => 'REPLACE_WITH_EXISTING_PRODUCTION_KEY']);
        $this->artisan('everprop:production-check')->assertFailed();
    }
}
