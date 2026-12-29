<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Minishlink\WebPush\VAPID;
use Tests\TestCase;

final class ProductionEnvironmentTest extends TestCase
{
    public function test_discarded_lead_routing_forward_is_required_for_connections_check(): void
    {
        $this->artisan('everprop:production-check --connections')
            ->expectsOutputToContain('OK Schema: discarded lead round robin');
        DB::beginTransaction();
        try {
            DB::table('schema_versions')->where('version', '2026-12-09.002')->delete();
            $this->artisan('everprop:production-check --connections')
                ->expectsOutputToContain('FAIL Schema: discarded lead round robin')->assertFailed();
        } finally {
            DB::rollBack();
        }
    }

    public function test_portfolio_alert_receipts_forward_is_required_for_connections_check(): void
    {
        $this->artisan('everprop:production-check --connections')
            ->expectsOutputToContain('OK Schema: portfolio notification receipts');
        DB::beginTransaction();
        try {
            DB::table('schema_versions')->where('version', '2026-12-09.003')->delete();
            $this->artisan('everprop:production-check --connections')
                ->expectsOutputToContain('FAIL Schema: portfolio notification receipts')->assertFailed();
        } finally {
            DB::rollBack();
        }
    }

    public function test_project_assistant_financing_forward_is_required_for_connections_check(): void
    {
        $this->artisan('everprop:production-check --connections')
            ->expectsOutputToContain('OK Schema: project assistant financing');
        DB::beginTransaction();
        try {
            DB::table('schema_versions')->where('version', '2026-12-13.001')->delete();
            $this->artisan('everprop:production-check --connections')
                ->expectsOutputToContain('FAIL Schema: project assistant financing')->assertFailed();
        } finally {
            DB::rollBack();
        }
    }

    public function test_project_visits_forward_is_required_for_connections_check(): void
    {
        $this->artisan('everprop:production-check --connections')
            ->expectsOutputToContain('OK Schema: project visit requests');
        DB::beginTransaction();
        try {
            DB::table('schema_versions')->where('version', '2026-12-21.001')->delete();
            $this->artisan('everprop:production-check --connections')
                ->expectsOutputToContain('FAIL Schema: project visit requests')->assertFailed();
        } finally {
            DB::rollBack();
        }
    }

    public function test_project_landing_drafts_forward_is_required_for_connections_check(): void
    {
        $this->artisan('everprop:production-check --connections')
            ->expectsOutputToContain('OK Schema: project landing drafts');
        DB::beginTransaction();
        try {
            DB::table('schema_versions')->where('version', '2026-12-22.001')->delete();
            $this->artisan('everprop:production-check --connections')
                ->expectsOutputToContain('FAIL Schema: project landing drafts')->assertFailed();
        } finally {
            DB::rollBack();
        }
    }

    public function test_landing_promotions_forward_is_required_for_connections_check(): void
    {
        $this->artisan('everprop:production-check --connections')
            ->expectsOutputToContain('OK Schema: landing promotions');
        DB::beginTransaction();
        try {
            DB::table('schema_versions')->where('version', '2026-12-29.001')->delete();
            $this->artisan('everprop:production-check --connections')
                ->expectsOutputToContain('FAIL Schema: landing promotions')->assertFailed();
        } finally {
            DB::rollBack();
        }
    }

    public function test_simulation_routes_are_not_exposed(): void
    {
        foreach (['/setup-simulation-database', '/api/setup-simulation-database', '/api/v1/setup-simulation-database'] as $path) {
            $this->getJson($path)->assertNotFound();
        }
    }

    public function test_automatic_gemini_startup_requires_the_existing_staging_provider_gate(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config([
            'app.debug' => false, 'app.key' => 'base64:'.base64_encode(str_repeat('x', 32)),
            'app.url' => 'https://api.example.com', 'database.default' => 'mysql',
            'session.driver' => 'redis', 'cache.default' => 'redis', 'queue.default' => 'redis',
            'queue.connections.redis.retry_after' => 240,
            'session.secure' => true, 'session.http_only' => true, 'session.encrypt' => true,
            'tenancy.hosts' => ['api.example.com' => 'test'], 'tenancy.trusted_hosts' => ['api.example.com'],
            'tenancy.allow_local_resolver' => false, 'cors.allowed_origins' => ['https://app.example.com'],
            'conversations.ai_enabled' => true, 'agent.llm_provider' => 'gemini', 'agent.llm_model' => 'synthetic-model',
            'services.gemini.key' => 'synthetic-key', 'services.gemini.railway_environment' => 'staging',
            'services.gemini.staging_enabled' => true, 'services.gemini.input_rate' => 0.25,
            'services.gemini.output_rate' => 1.5, 'services.gemini.local_budget_usd' => 10,
        ]);
        $this->artisan('everprop:production-check')->expectsOutputToContain('OK Assistant: LLM provider configured')->assertSuccessful();
        foreach (['services.gemini.railway_environment' => 'production', 'services.gemini.staging_enabled' => false,
            'services.gemini.key' => '', 'services.gemini.input_rate' => 0, 'services.gemini.output_rate' => 0,
            'services.gemini.local_budget_usd' => 0, 'agent.llm_model' => ''] as $key => $invalid) {
            $before = config($key);
            config([$key => $invalid]);
            $this->artisan('everprop:production-check')->expectsOutputToContain('FAIL Assistant: LLM provider configured')->assertFailed();
            config([$key => $before]);
        }
        config(['agent.llm_provider' => 'anthropic', 'services.anthropic.key' => 'synthetic-key']);
        $this->artisan('everprop:production-check')->assertSuccessful();

        // EVP-115: AI turns, sends and webhooks need their own queues, and a turn's lock must expire before the job is retried.
        config(['queue.lanes.agent' => 'outbound']);
        $this->artisan('everprop:production-check')->expectsOutputToContain('FAIL Assistant: separate webhooks, outbound and agent queues')->assertFailed();
        config(['queue.lanes.agent' => 'agent', 'queue.connections.redis.retry_after' => 180]);
        $this->artisan('everprop:production-check')->expectsOutputToContain('FAIL Assistant: queue retry_after above turn lock')->assertFailed();
        config(['queue.connections.redis.retry_after' => 240, 'agent.timeout_seconds' => 60]); // 3 x 65 s no longer fit the 120 s deadline
        $this->artisan('everprop:production-check')->expectsOutputToContain('FAIL Assistant: turn deadline covers its calls and waits')->assertFailed();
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
            ->expectsOutputToContain('OK Schema: collection email sequence')
            ->expectsOutputToContain('OK Schema: follow-up alerts and activity')
            ->expectsOutputToContain('OK Schema: project landing')
            ->expectsOutputToContain('OK Schema: project intakes')
            ->expectsOutputToContain('OK Schema: deleted leads closed')
            ->expectsOutputToContain('OK Schema: lead interests')
            ->expectsOutputToContain('OK Schema: residential property details')
            ->expectsOutputToContain('OK Schema: assistant test sessions')
            ->expectsOutputToContain('OK Schema: assistant tester role')
            ->expectsOutputToContain('OK Schema: portfolio notification receipts')
            ->expectsOutputToContain('OK Schema: lead portfolios')
            ->expectsOutputToContain('OK Schema: Loteo San Pablo unified')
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
        DB::beginTransaction();
        try {
            DB::table('schema_versions')->where('version', '2026-11-26.003')->delete();
            $this->artisan('everprop:production-check --connections')
                ->expectsOutputToContain('FAIL Schema: Loteo San Pablo unified')->assertFailed();
        } finally {
            DB::rollBack();
        }
        DB::beginTransaction();
        try {
            DB::table('schema_versions')->where('version', '2026-11-26.002')->delete();
            $this->artisan('everprop:production-check --connections')
                ->expectsOutputToContain('FAIL Schema: assistant tester role')->assertFailed();
        } finally {
            DB::rollBack();
        }
        DB::beginTransaction();
        try {
            DB::table('schema_versions')->where('version', '2026-11-26.001')->delete();
            $this->artisan('everprop:production-check --connections')
                ->expectsOutputToContain('FAIL Schema: assistant test sessions')->assertFailed();
        } finally {
            DB::rollBack();
        }
        DB::beginTransaction();
        try {
            DB::table('schema_versions')->where('version', '2026-11-25.001')->delete();
            $this->artisan('everprop:production-check --connections')
                ->expectsOutputToContain('FAIL Schema: residential property details')->assertFailed();
        } finally {
            DB::rollBack();
        }
        // EVP-178: without its schema_versions row the forward (and its backfill) is not considered applied.
        DB::beginTransaction();
        try {
            DB::table('schema_versions')->where('version', '2026-11-21.001')->delete();
            $this->artisan('everprop:production-check --connections')
                ->expectsOutputToContain('FAIL Schema: lead interests')->assertFailed();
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
