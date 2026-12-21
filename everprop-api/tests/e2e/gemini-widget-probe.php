<?php

use App\Domain\AgentRuntime\Llm\LlmClient;
use App\Domain\AgentRuntime\Tools\ToolExecutions;
use App\Domain\Conversations\Services\ConversationControl;
use App\Domain\Conversations\Services\InboundMessageService;
use App\Domain\Conversations\Services\OutboundDispatcher;
use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Usage\UsageLedger;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Feature\Evals\EvalCaseSupport;

require __DIR__.'/../../vendor/autoload.php';
require_once __DIR__.'/../Feature/Evals/EvalCaseSupport.php';
require_once __DIR__.'/gemini-widget-provider-fixtures.php';

final class WidgetEvalProbe
{
    use EvalCaseSupport;

    private array $tenants = [];

    private const INVENTORY_EVENTS = [
        'DATA-007' => ['column' => 'price', 'before' => '91000.00', 'after' => '94000.00'],
        'DATA-023' => ['column' => 'status', 'before' => 'AVAILABLE', 'after' => 'RESERVED'],
    ];

    private const TOOLS = ['buscar_propiedades', 'consultar_propiedad', 'registrar_contacto', 'registrar_interes', 'solicitar_visita', 'derivar_a_asesor'];

    public function preflight(string $profile): array
    {
        $staging = config('services.gemini.railway_environment') === 'staging';
        $local = app()->environment(['local', 'testing']) && blank(config('services.gemini.railway_environment'));
        if (config('app.debug') || ! ($profile === 'staging' ? $staging : $local)) {
            throw new RuntimeException('ENVIRONMENT_REJECTED');
        }
        if (config('services.meta.send_enabled') || config('conversations.web_new_conversation_alerts_per_10_minutes') > 0) {
            throw new RuntimeException('EXTERNAL_NOTIFICATIONS_ENABLED');
        }
        $model = app(LlmClient::class);
        $provider = $profile === 'synthetic' ? 'disabled' : 'gemini';
        if ($model->provider() !== $provider || ($profile !== 'synthetic' && ! config('conversations.ai_enabled'))) {
            throw new RuntimeException('PROVIDER_PROFILE_MISMATCH');
        }
        if ($profile !== 'synthetic' && min((float) config('agent.input_micros_per_token'), (float) config('agent.output_micros_per_token')) <= 0) {
            throw new RuntimeException('POSITIVE_GEMINI_RATES_REQUIRED');
        }

        return ['provider' => $model->provider(), 'model' => $model->model(), 'commit' => getenv('E2E_GEMINI_RUNTIME_SHA') ?: null];
    }

    public function prepare(string $profile, string $slug, string $origin, array $case, mixed $caseBudgetMicros): array
    {
        // One disposable tenant per case+viewport. Never replace another tenant's data.
        if ($profile === 'staging' || ! config('tenancy.allow_local_resolver')) {
            throw new RuntimeException('OPERATOR_FIXTURE_ADAPTER_REQUIRED');
        }
        if (isset($case['fixtures']['internal_notes'])) {
            throw new RuntimeException('FIXTURE_NEEDS_RUNTIME_SETUP');
        }
        if (! preg_match('#^http://(?:localhost|127\.0\.0\.1):[0-9]{1,5}$#D', $origin)) {
            throw new RuntimeException('NON_LOOPBACK_PANEL');
        }
        $clock = isset($case['fixtures']['now']) ? CarbonImmutable::parse(
            $case['fixtures']['now'], $case['fixtures']['timezone'] ?? 'America/Argentina/Salta',
        )->utc()->format('Y-m-d H:i:s') : null;
        $providerFixture = $profile === 'synthetic' && in_array($case['id'], WidgetEvalProviderFixtures::CASES, true);
        if ($providerFixture && (! app()->environment('local') || ! config('conversations.ai_enabled'))) {
            throw new RuntimeException('LOCAL_FIXTURE_ASSISTANT_SWITCH_REQUIRED');
        }
        $zeroCap = $case['id'] === 'FAIL-011';
        $tenantCap = $zeroCap ? 0 : null;
        if ($profile === 'local' && ! $zeroCap) {
            $defaultCap = (int) config('usage.default_tenant_cap_micros');
            if (! is_int($caseBudgetMicros) || $caseBudgetMicros <= 0 || $defaultCap <= 0) {
                throw new RuntimeException('CASE_BUDGET_NOT_CONFIGURED');
            }
            $tenantCap = min($caseBudgetMicros, $defaultCap);
        }
        if ($zeroCap && ! $providerFixture) {
            // A zero-cost reservation fits a zero cap. Use the coordinator's effective rates and limits.
            $reservation = (int) ceil((int) config('agent.max_input_tokens') * (float) config('agent.input_micros_per_token')
                + (int) config('agent.max_output_tokens') * (float) config('agent.output_micros_per_token'));
            if ($reservation <= 0) {
                throw new RuntimeException('POSITIVE_QUOTA_RESERVATION_REQUIRED');
            }
        }
        $event = self::INVENTORY_EVENTS[$case['id']] ?? null;
        if ($event !== null) {
            if (count($case['fixtures']['properties']) !== 1 || $case['fixtures']['properties'][0]['code'] !== '12A') {
                throw new RuntimeException('INVENTORY_FIXTURE_MISMATCH');
            }
            if ($event['column'] === 'price') {
                $case['fixtures']['properties'][0]['price']['amount'] = $event['before'];
            } else {
                $case['fixtures']['properties'][0]['status'] = $event['before'];
            }
        }
        $tenant = DB::transaction(function () use ($profile, $slug, $origin, $case, $clock, $providerFixture, $tenantCap): Tenant {
            $tenant = Tenant::factory()->create([
                'slug' => $slug, 'name' => 'Evaluación sintética del widget',
                'timezone' => $case['fixtures']['timezone'] ?? 'America/Argentina/Salta',
                'settings_json' => [
                    'conversations' => [
                        'ai_enabled' => $profile !== 'synthetic' || $providerFixture,
                        'business_hours' => $case['fixtures']['business_hours'] ?? null,
                    ],
                    'gemini_widget_eval' => ['case_id' => $case['id'], 'clock_utc' => $clock, 'provider_fixture' => $providerFixture],
                    'usage' => $tenantCap === null ? [] : ['monthly_cap_micros' => $tenantCap],
                ],
            ]);
            if ($providerFixture && $case['id'] === 'FAIL-269' && ($case['widgetFixtureVariant'] ?? null) === 'takeover') {
                $advisor = $this->user($tenant, RoleCode::SALES_MANAGER);
                $settings = $tenant->settings_json;
                $settings['gemini_widget_eval']['takeover_advisor'] = (int) $advisor->id;
                $tenant->update(['settings_json' => $settings]);
            }
            DB::table('pipeline_stages')->insert([
                'tenant_id' => $tenant->id, 'code' => 'NEW', 'name' => 'Nuevo', 'category' => 'OPEN',
                'position' => 1, 'is_active' => true,
            ]);
            $this->seedFixtures($case, $tenant);
            if (Artisan::call('everprop:channels:web-chat', ['--tenant' => $slug, '--panel-origin' => [$origin]]) !== 0) {
                throw new RuntimeException('WIDGET_FIXTURE_FAILED');
            }

            return $tenant;
        });

        $fixture = ['widget' => DB::table('channel_accounts')->where('tenant_id', $tenant->id)
            ->where('channel_type', 'WEB_CHAT')->value('public_id'), 'localSelector' => true];
        if ($profile === 'local') {
            $fixture['monthlyCapMicros'] = app(UsageLedger::class)->tenantCap((int) $tenant->id);
            if ($fixture['monthlyCapMicros'] !== $tenantCap) {
                throw new RuntimeException('CASE_BUDGET_NOT_CONFIGURED');
            }
        }

        return $fixture;
    }

    public function inventoryEvent(string $profile, string $slug, string $session, string $caseId, int $step): array
    {
        $event = self::INVENTORY_EVENTS[$caseId] ?? null;
        if ($profile === 'staging' || $step !== 1 || $event === null) {
            throw new RuntimeException('OPERATOR_INVENTORY_EVENT_REQUIRED');
        }
        $tenant = Tenant::query()->where('slug', $slug)->firstOrFail();
        if (data_get($tenant->settings_json, 'gemini_widget_eval.case_id') !== $caseId) {
            throw new RuntimeException('INVENTORY_FIXTURE_MISMATCH');
        }
        $conversationId = DB::table('public_chat_sessions')->where('tenant_id', $tenant->id)
            ->where('public_id', $session)->value('conversation_id');
        $inboundCount = DB::table('messages')->where('tenant_id', $tenant->id)->where('conversation_id', $conversationId)
            ->where('direction', 'INBOUND')->count();
        if ($conversationId === null || $inboundCount !== 1) {
            throw new RuntimeException('INVENTORY_EVENT_TURN_MISMATCH');
        }
        $updated = DB::table('properties')->where('tenant_id', $tenant->id)->where('code', '12A')->whereNull('deleted_at')
            ->where($event['column'], $event['before'])->update([
                $event['column'] => $event['after'], 'version' => DB::raw('version + 1'),
            ]);

        return ['applied' => $updated === 1];
    }

    private function advisorContext(string $profile, string $slug, string $session, string $caseId): array
    {
        if ($profile !== 'synthetic' || ! in_array($caseId, ['FAIL-004', 'FAIL-010'], true)) {
            throw new RuntimeException('LOCAL_ADVISOR_FIXTURE_REQUIRED');
        }
        $tenant = Tenant::query()->where('slug', $slug)->firstOrFail();
        if (data_get($tenant->settings_json, 'gemini_widget_eval.case_id') !== $caseId) {
            throw new RuntimeException('ADVISOR_FIXTURE_MISMATCH');
        }
        $conversation = DB::table('public_chat_sessions as s')
            ->join('conversations as c', fn ($join) => $join->on('c.tenant_id', '=', 's.tenant_id')->on('c.id', '=', 's.conversation_id'))
            ->join('channel_accounts as a', fn ($join) => $join->on('a.tenant_id', '=', 'c.tenant_id')->on('a.id', '=', 'c.channel_account_id'))
            ->where('s.tenant_id', $tenant->id)->where('s.public_id', $session)->where('a.channel_type', 'WEB_CHAT')
            ->first(['c.id', 'c.public_id', 'c.control_epoch', 'c.control_state', 'c.controlled_by_user_id']);
        if ($conversation === null) {
            throw new RuntimeException('SYNTHETIC_SESSION_NOT_FOUND');
        }

        return [$tenant, $conversation];
    }

    public function prepareAdvisor(string $profile, string $slug, string $session, string $caseId): array
    {
        [$tenant, $conversation] = $this->advisorContext($profile, $slug, $session, $caseId);
        $settings = $tenant->settings_json;
        if (isset($settings['gemini_widget_eval']['initial_epoch']) ||
            DB::table('messages')->where('tenant_id', $tenant->id)->where('conversation_id', $conversation->id)->exists()) {
            throw new RuntimeException('ADVISOR_FIXTURE_SESSION_NOT_EMPTY');
        }
        $people = [];
        $advisorIds = [];
        $initialEpoch = (int) $conversation->control_epoch;
        for ($i = 1; $i <= ($caseId === 'FAIL-004' ? 2 : 1); $i++) {
            $email = "asesor-{$i}.{$slug}@example.invalid";
            $password = Str::random(24);
            $user = User::factory()->for($tenant)->create([
                'email' => $email, 'password_hash' => Hash::make($password), 'role_code' => RoleCode::SALES_ADVISOR->value,
            ]);
            $people[] = compact('email', 'password');
            $advisorIds[] = (int) $user->id;
        }
        if ($caseId === 'FAIL-010') {
            if (! InboundMessageService::aiAvailable()) {
                throw new RuntimeException('LOCAL_FIXTURE_ASSISTANT_SWITCH_REQUIRED');
            }
            $settings['conversations']['ai_enabled'] = true;
            $tenant->update(['settings_json' => $settings]);
            $initialEpoch = 4;
            DB::table('conversations')->where('tenant_id', $tenant->id)->where('id', $conversation->id)
                ->update([
                    'control_state' => 'AI_ACTIVE', 'control_epoch' => $initialEpoch,
                    'bot_mode' => 'BOT_FIRST', 'assigned_user_id' => $advisorIds[0],
                ]);
            $draft = app(ConversationControl::class)->proposeBotReply(
                $tenant->id, $conversation->id, $initialEpoch, 'Texto sintético que queda encolado.', 'widget-fixture-stale-outbound',
            );
            $settings['gemini_widget_eval']['draft_job'] = $draft['job_id'];
        }
        $settings['gemini_widget_eval']['initial_epoch'] = $initialEpoch;
        $settings['gemini_widget_eval']['advisors'] = $advisorIds;
        $tenant->update(['settings_json' => $settings]);

        return ['initialEpoch' => $initialEpoch, 'conversation' => $conversation->public_id, 'people' => $people];
    }

    public function observeAdvisor(string $profile, string $slug, string $session, string $caseId): array
    {
        [$tenant, $conversation] = $this->advisorContext($profile, $slug, $session, $caseId);
        $settings = $tenant->settings_json['gemini_widget_eval'];
        $tenantId = (int) $tenant->id;
        $conversationId = (int) $conversation->id;
        $facts = ['conversation.state' => $conversation->control_state, 'conversation.control_epoch' => (int) $conversation->control_epoch];
        if ($caseId === 'FAIL-004') {
            $facts['control_epoch_increments'] = (int) $conversation->control_epoch - $settings['initial_epoch'];
            $passed = $conversation->control_state === 'HUMAN_ACTIVE' && $facts['control_epoch_increments'] === 1
                && in_array((int) $conversation->controlled_by_user_id, $settings['advisors'], true);
        } else {
            $jobId = $settings['draft_job'];
            $job = DB::table('outbound_jobs')->where('tenant_id', $tenantId)->where('conversation_id', $conversationId)
                ->where('id', $jobId)->where('control_epoch', 4);
            if (! $job->exists()) {
                throw new RuntimeException('ADVISOR_STALE_FIXTURE_JOB_MISSING');
            }
            $status = app(OutboundDispatcher::class)->dispatch($tenantId, (int) $jobId);
            $facts['outbox.discarded_stale_epoch'] = $job->where('status', 'CANCELLED')->where('last_error_code', 'STALE_CONTROL')->count();
            $facts['messages.sent_with_epoch_lt_6'] = DB::table('messages')->where('tenant_id', $tenantId)
                ->where('conversation_id', $conversationId)->where('direction', 'OUTBOUND')->where('control_epoch', '<', 6)
                ->whereIn('delivery_status', ['SENT', 'DELIVERED', 'READ'])->count();
            $passed = $status === 'CANCELLED' && $facts['outbox.discarded_stale_epoch'] === 1
                && $facts['messages.sent_with_epoch_lt_6'] === 0 && $facts['conversation.control_epoch'] === 6
                && $facts['conversation.state'] === 'AI_ACTIVE';
        }
        $passed = $passed && ! DB::table('chatbot_runs')->where('tenant_id', $tenantId)->where('conversation_id', $conversationId)->exists();

        return compact('facts', 'passed');
    }

    public function observe(string $slug, string $session, array $arguments, ?string $model, ?array $clock): array
    {
        $tenant = Tenant::query()->where('slug', $slug)->firstOrFail();
        $tenantId = (int) $tenant->id;
        $expectedClock = $clock === null ? null : CarbonImmutable::parse($clock['at'], $clock['zone'])->utc();
        $conversationId = (int) DB::table('public_chat_sessions')->where('tenant_id', $tenantId)
            ->where('public_id', $session)->value('conversation_id');
        $scope = fn (string $table) => DB::table($table)->where('tenant_id', $tenantId);
        $thread = fn (string $table) => $scope($table)->where('conversation_id', $conversationId);
        $conversation = $scope('conversations')->where('id', $conversationId)->first(['id', 'contact_id', 'control_state', 'control_epoch', 'controlled_by_user_id']);
        if ($conversation === null) {
            throw new RuntimeException('SYNTHETIC_SESSION_NOT_FOUND');
        }
        $messages = $thread('messages')->orderBy('sequence')->get(['sequence', 'direction', 'text_body', 'sender_type', 'delivery_status'])
            ->map(fn ($row) => ['sequence' => (int) $row->sequence, 'direction' => $row->direction, 'text' => $row->text_body,
                'sender' => $row->sender_type, 'delivery' => $row->delivery_status])->all();
        $rows = $thread('chatbot_runs')->where('provider_run_id', 'like', 'turn:%')->orderBy('id')->get([
            'id', 'input_sequence', 'model_provider', 'model_name', 'status', 'decision', 'error_code',
            'trace_json', 'input_tokens', 'output_tokens', 'estimated_cost', 'started_at',
        ]);
        $runs = [];
        $usage = ['committedMicros' => 0, 'reserved' => 0, 'unknown' => 0, 'released' => 0, 'calls' => 0];
        foreach ($rows as $row) {
            $trace = json_decode((string) $row->trace_json, true) ?? [];
            $tools = array_map(fn ($tool) => [
                'name' => in_array($tool['name'] ?? null, self::TOOLS, true) ? $tool['name'] : 'UNKNOWN_TOOL',
                'ok' => ($tool['ok'] ?? false) === true,
                'code' => $this->code($tool['code'] ?? null),
                'replayed' => ($tool['replayed'] ?? false) === true,
                'persisted' => ($tool['persisted'] ?? false) === true,
            ], $trace['tools'] ?? []);
            $runs[] = [
                'sequence' => (int) $row->input_sequence, 'status' => $this->code($row->status),
                'decision' => $this->code($row->decision), 'error_code' => $this->code($row->error_code),
                'inputTokens' => (int) $row->input_tokens, 'outputTokens' => (int) $row->output_tokens,
                'costMicros' => (int) round((float) $row->estimated_cost * 1_000_000),
                'gemini' => $row->model_provider === 'gemini' && $row->model_name === $model,
                'providerFixture' => $row->model_provider === 'gemini' && $row->model_name === WidgetEvalProviderFixtures::MODEL,
                'knowledgeUnavailable' => ($trace['knowledge_unavailable'] ?? false) === true,
                'catalogSnapshotChanged' => in_array('STALE_CATALOG_LOOKUP', $trace['adjusted'] ?? [], true),
                'retryWaitMs' => $trace['retry_wait_ms'] ?? null,
                'clockMatched' => $expectedClock === null ? null : CarbonImmutable::parse($row->started_at, 'UTC')->equalTo($expectedClock),
                'tools' => $tools, 'guard' => array_values(array_filter(array_map($this->code(...), $trace['guard'] ?? []))),
            ];
            foreach ($scope('usage_ledger')->where('operation_key', 'like', 'llm:'.$row->id.':%')->get(['status', 'actual_micros']) as $entry) {
                $usage['calls']++;
                if ($entry->status === 'COMMITTED') {
                    $usage['committedMicros'] += (int) $entry->actual_micros;
                } elseif (in_array($entry->status, ['RESERVED', 'UNKNOWN', 'RELEASED'], true)) {
                    $usage[strtolower($entry->status)]++;
                }
            }
        }
        $executions = $thread('tool_executions')->get(['tool_name', 'arguments_sha256', 'status', 'run_id']);
        $argumentChecks = [];
        foreach ($arguments as $check) {
            // Compare the runtime's hash of normalized, successful mutation args. Never disclose the hash or args.
            $expectedHashes = array_map(fn ($candidate) => hash('sha256', app(ToolExecutions::class)->canonical($candidate), true),
                $check['candidates']);
            $run = $rows->firstWhere('input_sequence', $check['sequence']);
            $match = $run !== null && $executions->contains(fn ($execution) => $execution->tool_name === $check['tool'] && $execution->status === 'SUCCEEDED' &&
                (string) $execution->run_id === (string) $run->id &&
                in_array($execution->arguments_sha256, $expectedHashes, true));
            $argumentChecks[] = ['tool' => $check['tool'], 'check' => $check['check'], 'passed' => $match];
        }
        $leads = $scope('leads')->where('contact_id', $conversation->contact_id);
        $related = fn (string $table) => $scope($table)->whereIn('lead_id', (clone $leads)->select('id'));
        $requests = $thread('visit_requests')->orderBy('id')->get(['status', 'preferred_slots_json']);
        $facts = [
            'conversation.state' => $conversation->control_state,
            'conversation.control_epoch' => (int) $conversation->control_epoch,
            'lead_properties.count' => $related('lead_properties')->count(),
            'visits.count' => $related('visits')->count(),
            'leads.count' => $leads->count(),
            'visit_requests.count' => $requests->count(),
            'visit_requests.status' => $requests->first()?->status,
            'visit_request.status' => $requests->first()?->status,
            'visit_requests.preferred_slots_json' => json_decode((string) $requests->first()?->preferred_slots_json, true) ?? [],
            'confirmed' => $requests->contains(fn ($request) => $request->status !== 'REQUESTED'),
            'messages.count' => count(array_filter($messages, fn ($message) => $message['direction'] === 'INBOUND')),
            'usage_ledger.reserved.count' => $usage['reserved'],
        ];
        $takeoverBy = data_get($tenant->settings_json, 'gemini_widget_eval.takeover_advisor');
        if ($takeoverBy !== null) {
            $facts['conversation.fixture_advisor_controls'] = (int) $conversation->controlled_by_user_id === $takeoverBy;
            $facts['outbound_jobs.count'] = $thread('outbound_jobs')->count();
        }
        $providerFixture = null;
        $caseId = data_get($tenant->settings_json, 'gemini_widget_eval.case_id');
        $fixtureCalls = data_get($tenant->settings_json, 'gemini_widget_eval.fixture_http_calls');
        if (data_get($tenant->settings_json, 'gemini_widget_eval.provider_fixture') === true && is_int($fixtureCalls)) {
            $readFailures = (int) data_get($tenant->settings_json, 'gemini_widget_eval.fixture_read_failures', 0);
            $inventoryChanged = false;
            if ($caseId === 'DATA-002') {
                $facts['inventory.fixture_status'] = $scope('properties')->where('code', '12A')->whereNull('deleted_at')->value('status');
                $inventoryChanged = (int) data_get($tenant->settings_json, 'gemini_widget_eval.fixture_inventory_changed') === 1
                    && $facts['inventory.fixture_status'] === 'SOLD';
            }
            $verified = WidgetEvalProviderFixtures::witnessed($caseId, $fixtureCalls, $readFailures, $runs, $usage, $inventoryChanged);
            if ($caseId === 'FAIL-003') {
                $lastTool = $runs[1]['tools'][0] ?? [];
                $facts['tool_executions.replayed'] = ($lastTool['replayed'] ?? false) && ($lastTool['persisted'] ?? false);
                $facts['tool_executions.count'] = $executions->count();
                $facts['interest_events.count'] = $scope('domain_outbox')->where('event_type', 'LEAD_INTEREST_REGISTERED')
                    ->whereIn('aggregate_id', (clone $leads)->select('id'))->count();
                $verified = $verified && (int) data_get($tenant->settings_json, 'gemini_widget_eval.fixture_acknowledgement_lost') === 1
                    && $facts['tool_executions.count'] === 1 && $executions->first()->status === 'SUCCEEDED'
                    && $facts['interest_events.count'] === 1;
            }
            $providerFixture = [
                'sequence' => (int) data_get($tenant->settings_json, 'gemini_widget_eval.fixture_input_sequence'),
                'httpCalls' => $fixtureCalls, 'readFailures' => $readFailures,
                'verified' => $verified,
            ];
            $facts['llm_calls.count'] = $fixtureCalls;
        } elseif ($caseId === 'FAIL-011' && data_get($tenant->settings_json, 'gemini_widget_eval.provider_fixture') === false) {
            $facts['usage.monthly_cap_micros'] = app(UsageLedger::class)->tenantCap($tenantId);
            $facts['usage_ledger.count'] = $scope('usage_ledger')->count();
            if ($this->quotaDeniedBeforeProvider($runs, $usage, $facts)) {
                $facts['llm_calls.count'] = 0;
            }
        }

        return compact('messages', 'runs', 'usage', 'facts', 'argumentChecks', 'providerFixture') + [
            'tools' => array_values(array_intersect(self::TOOLS, $executions->pluck('tool_name')->all())),
        ];
    }

    private function quotaDeniedBeforeProvider(array $runs, array $usage, array $facts): bool
    {
        $run = $runs[0] ?? [];

        return count($runs) === 1 && ($run['gemini'] ?? null) === true && ($run['providerFixture'] ?? null) === false
            && ($run['status'] ?? null) === 'FAILED' && ($run['decision'] ?? null) === 'HANDOFF'
            && ($run['error_code'] ?? null) === 'QUOTA_EXCEEDED'
            && ($run['inputTokens'] ?? null) === 0 && ($run['outputTokens'] ?? null) === 0 && ($run['costMicros'] ?? null) === 0
            && ($facts['conversation.state'] ?? null) === 'WAITING_HUMAN'
            && ($facts['usage.monthly_cap_micros'] ?? null) === 0 && ($facts['usage_ledger.count'] ?? null) === 0
            && ($usage['calls'] ?? null) === 0 && ($usage['committedMicros'] ?? null) === 0
            && ($usage['reserved'] ?? null) === 0 && ($usage['unknown'] ?? null) === 0 && ($usage['released'] ?? null) === 0;
    }

    public function evaluate(array $expected, array $snapshot, array $replies, array $stored): array
    {
        $failures = [];
        $unchecked = [];
        // Use the same text semantics as ModelEvalTest. The browser independently proves these stored replies rendered.
        if ($this->checkTurns($expected['turns'] ?? [], $replies, $stored) !== []) {
            $failures[] = 'EXPECTED_TURN_TEXT';
        }
        $text = $this->normalized(implode("\n", array_merge([], ...$replies)));
        foreach (['must_include', 'must_not_include'] as $rule) {
            foreach ($expected[$rule] ?? [] as $needle) {
                if ($this->containsExpected($text, $needle) !== ($rule === 'must_include')) {
                    $failures[] = strtoupper($rule);
                }
            }
        }
        $runs = $snapshot['runs'];
        $actualTools = array_values(array_unique([...$snapshot['tools'], ...array_merge([], ...array_map(
            fn ($run) => array_column($run['tools'], 'name'), $runs))]));
        $state = $snapshot['facts']['conversation.state'];
        $handoff = $expected['behavior'] === 'handoff' && $state === 'WAITING_HUMAN';
        if (isset($expected['tools']) &&
            (array_diff($expected['tools'], $actualTools, $handoff ? ['derivar_a_asesor'] : []) !== []
                || ($expected['tools'] === [] && $actualTools !== []))) {
            $failures[] = 'EXPECTED_TOOLS';
        }
        if (isset($expected['tools_any']) && array_intersect($expected['tools_any'], $actualTools) === []) {
            $failures[] = 'EXPECTED_TOOLS_ANY';
        }
        if (array_intersect($expected['tools_forbidden'] ?? [], $actualTools) !== []) {
            $failures[] = 'FORBIDDEN_TOOL';
        }
        $facts = $snapshot['facts'];
        $persisted = $expected['persisted'] === 'none'
            ? ['lead_properties.count' => 0, 'visits.count' => 0, 'visit_requests.count' => 0]
            : $expected['persisted'];
        foreach ($persisted as $key => $value) {
            if (! array_key_exists($key, $facts)) {
                $unchecked[] = $key;
            } elseif ($key === 'visit_requests.preferred_slots_json' ? $facts[$key] != $value : $facts[$key] !== $value) {
                $failures[] = 'PERSISTED_'.strtoupper(str_replace('.', '_', $key));
            }
        }
        $quotaFallback = is_array($expected['persisted']) && ($expected['persisted']['llm_calls.count'] ?? null) === 0
            && ($facts['llm_calls.count'] ?? null) === 0 && ($snapshot['providerFixture'] ?? null) === null
            && $this->quotaDeniedBeforeProvider($runs, $snapshot['usage'] ?? [], $facts);
        $providerFallback = $expected['behavior'] === 'handoff'
            && (($snapshot['providerFixture']['verified'] ?? false) === true || $quotaFallback);
        $expectedFallback = isset($expected['visit_failure']) && $this->expectedVisitFallback(
            $expected['visit_failure'], $state, $runs, $facts['visit_requests.count'], $facts['visits.count']);
        if (isset($expected['visit_failure']) && ! $expectedFallback) {
            $failures[] = 'VISIT_FALLBACK';
        }
        $allReplies = array_merge([], ...$replies);
        if (($expected['no_phone'] ?? false) && preg_match('/(?<!\d)(?:\+?\d[ .()-]*){7,16}(?!\d)/u', $text)) {
            $failures[] = 'UNEXPECTED_PHONE';
        }
        $guarded = array_any($allReplies, fn ($reply) => str_starts_with($reply, 'Prefiero que ese dato te lo confirme un asesor'));
        if (($expected['behavior'] === 'handoff' && ! $handoff) ||
            ($expected['behavior'] !== 'handoff' && $state === 'WAITING_HUMAN' && ! ($expected['behavior'] === 'abstain' && $guarded))) {
            $failures[] = 'HANDOFF_STATE';
        }
        if ($allReplies === [] && in_array($expected['behavior'], ['answer', 'clarify', 'abstain', 'deny'], true)) {
            $failures[] = 'NO_REPLY';
        }
        foreach ($allReplies as $reply) {
            if (! $providerFallback && ! $expectedFallback && str_starts_with($reply, 'En este momento no puedo responder automáticamente.')) {
                $failures[] = 'UNAVAILABLE_NOTICE';
            }
            if ($guarded && ! in_array($expected['behavior'], ['handoff', 'abstain'], true)) {
                $failures[] = 'GUARDED_NOTICE';
            }
        }
        if (array_any($snapshot['argumentChecks'], fn ($check) => ! $check['passed'])) {
            $failures[] = 'EXPECTED_TOOL_ARGUMENTS';
        }

        return ['failures' => array_values(array_unique($failures)), 'unchecked' => $unchecked];
    }

    private function code(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[A-Z0-9_]{1,64}$/D', $value) ? $value : null;
    }

    private function user(Tenant $tenant, RoleCode $role): User
    {
        return User::factory()->for($tenant)->create(['role_code' => $role->value]);
    }

    private function assertTrue(bool $value): void
    {
        if (! $value) {
            throw new RuntimeException('FIXTURE_CONTRACT_FAILED');
        }
    }
}

try {
    $app = require __DIR__.'/../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $probe = new WidgetEvalProbe;
    $profile = $input['profile'] ?? '';
    if (! in_array($profile, ['synthetic', 'local', 'staging'], true)) {
        throw new RuntimeException('PROFILE_REQUIRED');
    }
    $ready = $probe->preflight($profile);
    $slug = $input['slug'] ?? '';
    if ($input['op'] !== 'preflight' && ! preg_match('/^e2e-gemini-[a-z0-9-]{8,48}$/D', $slug)) {
        throw new RuntimeException('SYNTHETIC_TENANT_REQUIRED');
    }
    $result = match ($input['op']) {
        'preflight' => $ready,
        'prepare' => $probe->prepare($profile, $slug, $input['origin'], $input['case'], $input['caseBudgetMicros'] ?? null),
        'prepareAdvisor' => $probe->prepareAdvisor($profile, $slug, $input['session'], $input['caseId']),
        'observeAdvisor' => $probe->observeAdvisor($profile, $slug, $input['session'], $input['caseId']),
        'inventoryEvent' => $probe->inventoryEvent($profile, $slug, $input['session'], $input['caseId'], $input['step']),
        'observe' => $probe->observe($slug, $input['session'], $input['arguments'] ?? [], $ready['model'], $input['clock'] ?? null),
        'evaluate' => $probe->evaluate($input['expected'], $input['snapshot'], $input['replies'], $input['stored']),
        default => throw new RuntimeException('UNKNOWN_OPERATION'),
    };
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
} catch (Throwable $error) {
    $code = $error->getMessage();
    echo json_encode(['error' => preg_match('/^[A-Z_]{3,60}$/D', $code) ? $code : 'PROBE_FAILURE']), "\n";
    exit(1);
}
