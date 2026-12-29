<?php

namespace App\Console\Commands;

use App\Domain\AgentRuntime\Llm\AnthropicMessagesClient;
use App\Domain\AgentRuntime\Llm\GeminiChatClient;
use App\Domain\AgentRuntime\Llm\LlmClient;
use App\Support\ProductionDependencies;
use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Minishlink\WebPush\VAPID;
use Throwable;

final class ProductionCheck extends Command
{
    protected $signature = 'everprop:production-check {--connections : Verify MySQL, Redis and release schema} {--webpush : Require Web Push credentials and an asynchronous queue}';

    protected $description = 'Validate production configuration without displaying secrets or modifying data';

    public function handle(): int
    {
        $key = (string) config('app.key');
        $key = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;
        $checks = [
            'APP_ENV=production' => app()->environment('production'),
            'APP_DEBUG=false' => ! config('app.debug'),
            'APP_KEY configured' => is_string($key) && Encrypter::supported($key, config('app.cipher')),
            'APP_URL uses HTTPS' => str_starts_with((string) config('app.url'), 'https://'),
            'MySQL connection' => config('database.default') === 'mysql',
            'Persistent sessions/cache and supported queue' => in_array(config('session.driver'), ['redis', 'database'], true) && in_array(config('cache.default'), ['redis', 'database'], true) && in_array(config('queue.default'), ['redis', 'database', 'sync'], true),
            'Secure HTTP-only encrypted sessions' => config('session.secure') && config('session.http_only') && config('session.encrypt'),
            'Trusted tenant hosts configured' => config('tenancy.hosts') !== [] && config('tenancy.trusted_hosts') !== [] && ! config('tenancy.allow_local_resolver'),
            // EVP-132: '*' trusts every hop, so the client's own X-Forwarded-For picks the rate-limit key. Use REMOTE_ADDR.
            'Trusted proxies not a wildcard' => array_intersect((array) config('trustedproxy.proxies'), ['*', '**']) === [],
            'Explicit frontend origins' => config('cors.allowed_origins') !== [] && ! in_array('*', config('cors.allowed_origins'), true),
        ];
        foreach (config('cors.allowed_origins', []) as $origin) {
            $checks['Frontend origins use HTTPS'] = ($checks['Frontend origins use HTTPS'] ?? true) && str_starts_with($origin, 'https://');
        }
        if ($this->option('webpush')) {
            try {
                VAPID::validate([
                    'subject' => config('webpush.subject'),
                    'publicKey' => config('webpush.public_key'),
                    'privateKey' => config('webpush.private_key'),
                ]);
                $subject = (string) config('webpush.subject');
                $checks['Web Push: valid VAPID configuration'] =
                    (str_starts_with($subject, 'https://') && filter_var($subject, FILTER_VALIDATE_URL) !== false)
                    || (str_starts_with($subject, 'mailto:') && filter_var(substr($subject, 7), FILTER_VALIDATE_EMAIL) !== false);
            } catch (Throwable) {
                $checks['Web Push: valid VAPID configuration'] = false;
            }
            $connection = config('webpush.connection');
            $driver = is_string($connection) ? config('queue.connections.'.$connection.'.driver') : null;
            $checks['Web Push: asynchronous queue'] = in_array($driver, ['database', 'redis', 'sqs', 'beanstalkd'], true);
            if ($this->option('connections') && $driver === 'database') {
                try {
                    DB::connection(config('queue.connections.'.$connection.'.connection'))
                        ->table(config('queue.connections.'.$connection.'.table', 'jobs'))->limit(1)->get(['id']);
                    $checks['Web Push: queue table accessible'] = true;
                } catch (Throwable) {
                    $checks['Web Push: queue table accessible'] = false;
                }
            }
            $this->line('MANUAL: verify the supervised worker and delivery on a physical phone; configuration alone does not prove delivery.');
        }
        if (config('conversations.ai_enabled')) {
            // The assistant needs a real worker (turn lock, delayed retries) and an approved provider.
            $checks['Assistant: asynchronous queue'] = in_array(config('queue.connections.'.config('queue.default').'.driver'), ['database', 'redis'], true);
            $lanes = array_filter(array_map('strval', (array) config('queue.lanes')));
            $checks['Assistant: separate webhooks, outbound and agent queues'] = count($lanes) === 3
                && count(array_unique($lanes)) === 3 && array_keys($lanes) === ['webhooks', 'outbound', 'agent'];
            // EVP-115: a whole turn (3 calls + the retry wait) fits the deadline, which fits the job timeout and the lock.
            $call = (int) config('agent.timeout_seconds') + 5;
            $checks['Assistant: turn deadline covers its calls and waits'] = (int) config('agent.burst_window_seconds') >= 0
                && (int) config('agent.burst_window_seconds') <= 10 && (int) config('agent.retry_base_wait_ms') >= 0
                && 3 * $call + (int) config('agent.retry_max_wait_seconds') <= (int) config('agent.turn_deadline_seconds')
                && (int) config('agent.turn_deadline_seconds') < (int) config('agent.turn_lock_seconds');
            $checks['Assistant: queue retry_after above turn lock'] = (int) config('queue.connections.'.config('queue.default').'.retry_after', 0) > (int) config('agent.turn_lock_seconds');
            // Resolve the runtime binding so Gemini retains its staging, credentials and budget guards.
            /** @var LlmClient $client */
            $client = app(LlmClient::class);
            $checks['Assistant: LLM provider configured'] = in_array($client::class,
                [AnthropicMessagesClient::class, GeminiChatClient::class], true);
        }
        if ($this->option('connections')) {
            try {
                ProductionDependencies::check();
                // Eversys Conversations (forward 2026-09-29.002/.003): the code must never serve without them.
                $checks['Schema: conversation runtime'] = Schema::hasColumns('conversations', ['control_state', 'control_epoch', 'next_sequence'])
                    && Schema::hasTable('public_chat_sessions') && Schema::hasTable('usage_ledger') && Schema::hasTable('outbox_consumptions');
                $checks['Schema: agent runtime'] = Schema::hasTable('knowledge_chunks') && Schema::hasTable('tool_executions')
                    && Schema::hasTable('visit_requests') && Schema::hasColumn('chatbot_runs', 'control_epoch');
                if (config('queue.connections.'.config('queue.default').'.driver') === 'database') {
                    $checks['Schema: database queue tables'] = Schema::hasTable('jobs') && Schema::hasTable('failed_jobs');
                }
                foreach (['payment_agreements', 'installments', 'installment_payments', 'user_inventory_settings'] as $table) {
                    $checks['Schema: '.$table] = Schema::hasTable($table);
                }
                $checks['Schema: password_hash'] = Schema::hasColumn('users', 'password_hash');
                foreach (['follow_up_id', 'guest_name', 'guest_phone', 'guest_email'] as $column) {
                    $checks['Schema: visits.'.$column] = Schema::hasColumn('visits', $column);
                }
                $checks['Schema: Web Push subscriptions'] = Schema::hasColumns('web_push_subscriptions', [
                    'tenant_id', 'user_id', 'endpoint_hash', 'subscription', 'out_of_hours',
                ]);
                $constraint = DB::selectOne("SELECT CHECK_CLAUSE AS clause_text FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'ck_users_role'");
                $checks['Schema: rotator role'] = str_contains($constraint->clause_text ?? '', 'ROTATOR');
                $checks['Schema: collection email sequence'] = Schema::hasColumns('collection_email_attempts', [
                    'kind', 'upcoming_installment_id', 'sequence_installment_id',
                ]);
                $checks['Schema: follow-up alerts and activity'] = Schema::hasColumns('users', ['last_active_at', 'last_nudged_at'])
                    && Schema::hasTable('lead_follow_up_alerts');
                $checks['Schema: project landing'] = Schema::hasTable('project_landing')
                    && Schema::hasTable('project_landing_assets')
                    && DB::table('schema_versions')->where('version', '2026-10-22.001')->exists();
                $checks['Schema: project intakes'] = Schema::hasTable('project_intakes')
                    && Schema::hasTable('project_intake_units');
                // EVP-124 (forward 2026-11-14.001) is data-only: its schema_versions row is the only trace that it ran.
                $checks['Schema: deleted leads closed'] = DB::table('schema_versions')->where('version', '2026-11-14.001')->exists();
                // EVP-178: the table alone does not prove the lead_properties backfill ran; its schema_versions row does.
                $checks['Schema: lead interests'] = Schema::hasColumns('lead_interests', ['participants_json', 'prototype_label', 'deleted_at'])
                    && DB::table('schema_versions')->where('version', '2026-11-21.001')->exists();
                $checks['Schema: residential property details'] = Schema::hasColumns('properties', [
                    'rooms', 'covered_area_m2', 'uncovered_area_m2', 'floor', 'orientation',
                    'disposition', 'parking_spaces', 'expenses', 'expenses_currency_code',
                ]) && DB::table('schema_versions')->where('version', '2026-11-25.001')->exists();
                $checks['Schema: assistant test sessions'] = Schema::hasTable('assistant_test_sessions')
                    && Schema::hasTable('assistant_test_message_reviews')
                    && DB::table('schema_versions')->where('version', '2026-11-26.001')->exists();
                $checks['Schema: assistant tester role'] = str_contains($constraint->clause_text ?? '', 'ASSISTANT_TESTER')
                    && DB::table('schema_versions')->where('version', '2026-11-26.002')->exists();
                $checks['Schema: portfolio notification receipts'] = Schema::hasTable('lead_portfolio_alerts')
                    && DB::table('schema_versions')->where('version', '2026-12-09.003')->exists();
                $checks['Schema: lead portfolios'] = Schema::hasColumns('lead_portfolios', ['owner_user_id', 'cycle', 'expires_at', 'removed_at', 'expired_logged_at'])
                    && DB::table('schema_versions')->where('version', '2026-12-09.001')->exists();
                // EVP-214 (forward 2026-11-26.003) is data-only: its schema_versions row is the only trace that it ran.
                $checks['Schema: Loteo San Pablo unified'] = DB::table('schema_versions')->where('version', '2026-11-26.003')->exists();
                // EVP-234 changes a procedure: its version row proves the new routing definition was applied.
                $checks['Schema: discarded lead round robin'] = DB::table('schema_versions')->where('version', '2026-12-09.002')->exists();
                $checks['Schema: project assistant financing'] = Schema::hasColumn('projects', 'assistant_financing_allowed') && Schema::hasColumn('knowledge_documents', 'financing_general')
                    && DB::table('schema_versions')->where('version', '2026-12-13.001')->exists();
                $checks['Schema: project visit requests'] = Schema::hasColumns('visit_requests', ['project_id', 'property_id'])
                    && Schema::hasColumn('visits', 'project_id')
                    && DB::table('schema_versions')->where('version', '2026-12-21.001')->exists();
                $checks['Schema: project landing drafts'] = Schema::hasColumns('project_landing', ['draft_content', 'draft_updated_at', 'draft_updated_by', 'published_version'])
                    && Schema::hasTable('project_landing_versions')
                    && DB::table('schema_versions')->where('version', '2026-12-22.001')->exists();
                $checks['Schema: landing promotions'] = Schema::hasColumns('landing_promotions', ['asset_id', 'position', 'is_active'])
                    && DB::table('schema_versions')->where('version', '2026-12-29.001')->exists();
            } catch (Throwable) {
                $checks['Database and Redis connections'] = false;
            }
        }
        foreach ($checks as $label => $passed) {
            $this->line(($passed ? 'OK ' : 'FAIL ').$label);
        }

        return in_array(false, $checks, true) ? self::FAILURE : self::SUCCESS;
    }
}
