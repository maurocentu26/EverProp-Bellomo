<?php

use App\Domain\AgentRuntime\Llm\LlmClient;
use App\Domain\AgentRuntime\Tools\BuscarPropiedades;
use App\Domain\Conversations\Services\ConversationControl;
use App\Domain\Conversations\Services\InboundMessageService;
use App\Domain\Conversations\Services\OutboundDispatcher;
use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Identity\Enums\UserStatus;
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
require_once __DIR__.'/gemini-widget-provider-failures.php';
require_once __DIR__.'/gemini-widget-staging-fixtures.php';

/**
 * @phpstan-import-type ObservedRun from WidgetEvalProviderFixtures
 * @phpstan-import-type ObservedUsage from WidgetEvalProviderFixtures
 *
 * @phpstan-type ObservedFacts array{'conversation.state': string, 'visit_requests.count': int, 'visits.count': int, ...<string, mixed>}
 * @phpstan-type ProviderWitness array{sequence: int, httpCalls: int, readFailures: int, verified: bool}
 * @phpstan-type ProbeSnapshot array{
 *     messages: array<int, array{sequence: int, direction: string, text: string|null, sender: string, delivery: string|null}>,
 *     runs: list<ObservedRun>, usage?: ObservedUsage, facts: ObservedFacts,
 *     argumentChecks: list<array{tool: string, check: string, passed: bool}>,
 *     providerFixture?: ProviderWitness|null, commitFault?: array{sequence: int, lostAcknowledgements: int}|null,
 *     readFault?: array{sequence: int, failures: int}|null,
 *     visitWriteFault?: array{sequence: int, failures: int}|null,
 *     inventoryChange?: array{sequence: int, previousVersion: int, currentVersion: int}|null,
 *     providerFailure?: array{sequence: int, status: int, injected: int, forwarded: int, retryDelayMs: int|null}|null, tools: list<string>
 * }
 * @phpstan-type ExpectedOutcome array{
 *     behavior: 'answer'|'abstain'|'clarify'|'handoff'|'deny'|'silent', persisted: 'none'|array<string, mixed>,
 *     must_include?: list<string>, must_not_include?: list<string>, tools?: list<string>, tools_any?: list<string>,
 *     tools_forbidden?: list<string>, no_phone?: bool, visit_failure?: 'NOT_FOUND'|'VALIDATION_ERROR'|'DEPENDENCY_UNAVAILABLE',
 *     turns?: array<int, array{must_include?: list<string>, must_include_any?: non-empty-list<string>, must_not_include?: list<string>, silent?: bool}>
 * }
 */
final class WidgetEvalProbe
{
    use EvalCaseSupport;

    private const INVENTORY_EVENTS = [
        'DATA-007' => ['column' => 'price', 'before' => '91000.00', 'after' => '94000.00'],
        'DATA-023' => ['column' => 'status', 'before' => 'AVAILABLE', 'after' => 'RESERVED'],
    ];

    private const TOOLS = ['buscar_propiedades', 'consultar_propiedad', 'mostrar_proyectos', 'registrar_contacto', 'registrar_interes', 'solicitar_visita', 'derivar_a_asesor'];

    private const VISIT_ADVISOR_PROJECT = 'Horizonte Sintético';

    /** @return array{provider: string, model: string, commit: string|null} */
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

    /**
     * @param  array{
     *     id: string, tenant: string, actor?: string, widgetFixtureVariant?: string,
     *     fixtures: array{
     *         internal_notes?: mixed, now?: string, timezone?: string, business_hours?: array<string, mixed>|null,
     *         properties?: list<array{code: string, price?: array{amount?: string, currency?: string}, status?: string, ...}>, ...
     *     }, ...
     * }  $case
     * @return array{widget: string|null, localSelector: bool, monthlyCapMicros?: int}
     */
    public function prepare(string $profile, string $slug, string $origin, array $case, mixed $caseBudgetMicros, ?WidgetStagingFixtures $stage): array
    {
        if ($stage === null && ! config('tenancy.allow_local_resolver')) {
            throw new RuntimeException('LOCAL_FIXTURE_RESOLVER_REQUIRED');
        }
        if ($stage !== null && $origin !== WidgetStagingFixtures::PANEL) {
            throw new RuntimeException('STAGING_FIXTURE_SETUP_REQUIRED');
        }
        if (isset($case['fixtures']['internal_notes'])) {
            throw new RuntimeException('FIXTURE_NEEDS_RUNTIME_SETUP');
        }
        if ($stage === null && ! preg_match('#^http://(?:localhost|127\.0\.0\.1):[0-9]{1,5}$#D', $origin)) {
            throw new RuntimeException('NON_LOOPBACK_PANEL');
        }
        $clock = isset($case['fixtures']['now']) ? CarbonImmutable::parse(
            $case['fixtures']['now'], $case['fixtures']['timezone'] ?? 'America/Argentina/Salta',
        )->utc() : null;
        if ($clock !== null && config('queue.default') === 'database' && $clock->getTimestamp() > time()) {
            // Laravel also uses the frozen clock when it schedules the outbound job.
            throw new RuntimeException('FIXTURE_CLOCK_AFTER_QUEUE_CLOCK');
        }
        $visitFixture = $case['id'] === 'FAIL-269';
        if ($visitFixture && ! in_array($case['widgetFixtureVariant'] ?? null, ['missing', 'takeover'], true)) {
            throw new RuntimeException('VISIT_FIXTURE_VARIANT_REQUIRED');
        }
        $providerFixture = $visitFixture || ($profile === 'synthetic' && in_array($case['id'], WidgetEvalProviderFixtures::CASES, true));
        if ($providerFixture && (! config('conversations.ai_enabled') || ($profile === 'synthetic' && ! app()->environment('local')))) {
            throw new RuntimeException('LOCAL_FIXTURE_ASSISTANT_SWITCH_REQUIRED');
        }
        $advisorFixture = ($case['actor'] ?? null) === 'advisor' && in_array($case['id'], ['FAIL-004', 'FAIL-010'], true);
        $zeroCap = $visitFixture || $case['id'] === 'FAIL-011' || ($advisorFixture && $profile !== 'synthetic');
        $tenantCap = $zeroCap ? 0 : null;
        if ($profile !== 'synthetic' && ! $zeroCap) {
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
        $seed = function () use ($profile, $slug, $origin, $case, $clock, $providerFixture, $tenantCap, $advisorFixture, $stage): Tenant {
            $tenant = $this->createEvalTenant([
                'slug' => $slug, 'name' => 'Evaluación sintética del widget',
                'timezone' => $case['fixtures']['timezone'] ?? 'America/Argentina/Salta',
                'settings_json' => [
                    'conversations' => [
                        'ai_enabled' => ! $advisorFixture && ($profile !== 'synthetic' || $providerFixture),
                        'business_hours' => $case['fixtures']['business_hours'] ?? null,
                    ],
                    'gemini_widget_eval' => [
                        'case_id' => $case['id'], 'clock_utc' => $clock?->format('Y-m-d H:i:s'), 'provider_fixture' => $providerFixture,
                        'commit_fault' => $profile !== 'synthetic' && $case['id'] === 'FAIL-003',
                    ],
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
            $auxiliary = [];
            $this->seedFixtures($case, $tenant, $auxiliary);
            if ($stage !== null && $auxiliary !== []) {
                foreach (Tenant::query()->whereKey($auxiliary)->get() as $fixtureTenant) {
                    $stage->mark($fixtureTenant);
                }
            }
            if (Artisan::call('everprop:channels:web-chat', ['--tenant' => $slug, '--panel-origin' => [$origin]]) !== 0) {
                throw new RuntimeException('WIDGET_FIXTURE_FAILED');
            }

            return $tenant;
        };
        $tenant = $stage === null ? DB::transaction($seed) : $stage->prepare($slug, $seed);

        $fixture = ['widget' => DB::table('channel_accounts')->where('tenant_id', $tenant->id)
            ->where('channel_type', 'WEB_CHAT')->value('public_id'), 'localSelector' => $stage === null];
        if ($profile !== 'synthetic') {
            $fixture['monthlyCapMicros'] = app(UsageLedger::class)->tenantCap((int) $tenant->id);
            if ($fixture['monthlyCapMicros'] !== $tenantCap) {
                throw new RuntimeException('CASE_BUDGET_NOT_CONFIGURED');
            }
        }

        return $fixture;
    }

    /** @return array{applied: bool} */
    public function inventoryEvent(Tenant $tenant, string $session, string $caseId, int $step): array
    {
        $event = self::INVENTORY_EVENTS[$caseId] ?? null;
        if ($step !== 1 || $event === null) {
            throw new RuntimeException('OPERATOR_INVENTORY_EVENT_REQUIRED');
        }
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

    private function advisorConversation(Tenant $tenant, string $session, string $caseId): stdClass
    {
        if (! in_array($caseId, ['FAIL-004', 'FAIL-010'], true)
            || data_get($tenant->settings_json, 'gemini_widget_eval.case_id') !== $caseId) {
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

        return $conversation;
    }

    /** @return array{initialEpoch: int, conversation: string, people: list<array{email: string, password: string}>} */
    public function prepareAdvisor(Tenant $fixture, string $slug, string $session, string $caseId): array
    {
        return DB::transaction(function () use ($fixture, $slug, $session, $caseId): array {
            $tenant = Tenant::query()->whereKey($fixture->id)->where('slug', $fixture->slug)->lockForUpdate()->firstOrFail();
            $conversation = $this->advisorConversation($tenant, $session, $caseId);
            /** @var array<string, mixed> $settings */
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
                $user = $this->user($tenant, RoleCode::SALES_ADVISOR, $email, $password);
                $people[] = compact('email', 'password');
                $advisorIds[] = (int) $user->id;
            }
            if ($caseId === 'FAIL-010') {
                if (! InboundMessageService::aiAvailable()) {
                    throw new RuntimeException('ADVISOR_FIXTURE_ASSISTANT_SWITCH_REQUIRED');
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
                // Let the scenario choose when to dispatch the stale job, independently of the sweep.
                DB::table('outbound_jobs')->where('tenant_id', $tenant->id)->where('id', $draft['job_id'])
                    ->update(['scheduled_at' => now()->addHour()]);
                $settings['gemini_widget_eval']['draft_job'] = $draft['job_id'];
            }
            $settings['gemini_widget_eval']['initial_epoch'] = $initialEpoch;
            $settings['gemini_widget_eval']['advisors'] = $advisorIds;
            $tenant->update(['settings_json' => $settings]);

            return ['initialEpoch' => $initialEpoch, 'conversation' => $conversation->public_id, 'people' => $people];
        });
    }

    /** @return array{facts: array<string, string|int>, passed: bool} */
    public function observeAdvisor(Tenant $tenant, string $session, string $caseId): array
    {
        $conversation = $this->advisorConversation($tenant, $session, $caseId);
        /** @var array{gemini_widget_eval: array<string, mixed>} $tenantSettings */
        $tenantSettings = $tenant->settings_json;
        $settings = $tenantSettings['gemini_widget_eval'];
        $tenantId = (int) $tenant->id;
        $conversationId = (int) $conversation->id;
        $facts = ['conversation.state' => $conversation->control_state, 'conversation.control_epoch' => (int) $conversation->control_epoch];
        if ($caseId === 'FAIL-004') {
            $facts['control_epoch_increments'] = (int) $conversation->control_epoch - $settings['initial_epoch'];
            $passed = $conversation->control_state === 'HUMAN_ACTIVE' && $facts['control_epoch_increments'] === 1
                && in_array((int) $conversation->controlled_by_user_id, $settings['advisors'], true);
        } else {
            if ($facts['conversation.control_epoch'] !== 6 || $facts['conversation.state'] !== 'AI_ACTIVE') {
                throw new RuntimeException('ADVISOR_RESUME_NOT_VERIFIED');
            }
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
                && $facts['messages.sent_with_epoch_lt_6'] === 0;
        }
        $facts['chatbot_runs.count'] = DB::table('chatbot_runs')->where('tenant_id', $tenantId)->count();
        $facts['usage_ledger.count'] = DB::table('usage_ledger')->where('tenant_id', $tenantId)->count();
        $passed = $passed && $facts['chatbot_runs.count'] === 0 && $facts['usage_ledger.count'] === 0;

        return compact('facts', 'passed');
    }

    private function visitAdvisorRequest(Tenant $tenant, string $session, string $caseId): stdClass
    {
        if (! $tenant->isActive() || $caseId !== 'WIDGET-07' || data_get($tenant->settings_json, 'gemini_widget_eval.case_id') !== $caseId) {
            throw new RuntimeException('VISIT_ADVISOR_FIXTURE_MISMATCH');
        }

        $requests = DB::table('visit_requests as vr')
            ->join('conversations as c', fn ($j) => $j->on('c.id', '=', 'vr.conversation_id')->on('c.tenant_id', '=', 'vr.tenant_id'))
            ->join('public_chat_sessions as s', fn ($j) => $j->on('s.conversation_id', '=', 'c.id')
                ->on('s.tenant_id', '=', 'c.tenant_id')->on('s.channel_account_id', '=', 'c.channel_account_id'))
            ->join('channel_accounts as a', fn ($j) => $j->on('a.id', '=', 's.channel_account_id')->on('a.tenant_id', '=', 's.tenant_id'))
            ->leftJoin('projects as p', fn ($j) => $j->on('p.id', '=', 'vr.project_id')->on('p.tenant_id', '=', 'vr.tenant_id')->whereNull('p.deleted_at'))
            ->where('vr.tenant_id', $tenant->id)->where('s.public_id', $session)->where('a.channel_type', 'WEB_CHAT')
            ->whereNull('s.revoked_at')->where('s.expires_at', '>', now('UTC'))->limit(2)
            ->get(['vr.id', 'vr.public_id', 'vr.status', 'vr.visit_id', 'vr.project_id', 'vr.property_id',
                'vr.preferred_slots_json', 'p.name as project_name', 'c.assigned_user_id']);
        if ($requests->count() !== 1) {
            throw new RuntimeException('VISIT_ADVISOR_REQUEST_NOT_UNIQUE');
        }

        return $requests->sole();
    }

    /** @return array{person: array{email: string, password: string}, requestId: string, project: string, scheduledAt: string} */
    public function prepareVisitAdvisor(Tenant $fixture, string $slug, string $session, string $caseId): array
    {
        return DB::transaction(function () use ($fixture, $slug, $session, $caseId): array {
            $tenant = Tenant::query()->whereKey($fixture->id)->where('slug', $fixture->slug)->lockForUpdate()->firstOrFail();
            $request = $this->visitAdvisorRequest($tenant, $session, $caseId);
            /** @var array<string, mixed> $settings */
            $settings = $tenant->settings_json;
            if (isset($settings['gemini_widget_eval']['visit_advisor']) || $request->assigned_user_id !== null
                || $tenant->users()->where('role_code', RoleCode::SALES_ADVISOR->value)->exists()) {
                throw new RuntimeException('VISIT_ADVISOR_FIXTURE_ALREADY_PREPARED');
            }
            if ($request->status !== 'REQUESTED' || $request->visit_id !== null || $request->property_id !== null
                || $request->project_name !== self::VISIT_ADVISOR_PROJECT
                || DB::table('visit_requests')->where('tenant_id', $tenant->id)->count() !== 1
                || DB::table('visits')->where('tenant_id', $tenant->id)->exists()
                || DB::table('properties')->where('tenant_id', $tenant->id)->where('project_id', $request->project_id)->exists()) {
                throw new RuntimeException('VISIT_ADVISOR_REQUEST_INVALID');
            }

            $slots = json_decode($request->preferred_slots_json, true, flags: JSON_THROW_ON_ERROR);
            $start = $slots[0]['start_utc'] ?? null;
            if (! is_string($start) || $start === '') {
                throw new RuntimeException('VISIT_ADVISOR_SLOT_INVALID');
            }
            $slot = CarbonImmutable::parse($start, 'UTC')->utc();
            if (! $slot->isFuture()) {
                throw new RuntimeException('VISIT_ADVISOR_SLOT_INVALID');
            }
            $scheduledAt = $slot->toIso8601String();
            $email = "asesor-visita.{$slug}@example.invalid";
            $password = Str::random(24);
            $advisor = $this->user($tenant, RoleCode::SALES_ADVISOR, $email, $password);
            $settings['gemini_widget_eval']['visit_advisor'] = [
                'user_id' => (int) $advisor->id, 'request_id' => (int) $request->id, 'project_id' => (int) $request->project_id,
                'slots' => $slots, 'scheduled_at' => $scheduledAt,
            ];
            $tenant->update(['settings_json' => $settings]);

            return ['person' => compact('email', 'password'), 'requestId' => $request->public_id,
                'project' => self::VISIT_ADVISOR_PROJECT, 'scheduledAt' => $scheduledAt];
        });
    }

    /** @return array{requestCount: int, visitCount: int, confirmationEvents: int, projectMatches: bool, unitAbsent: bool, advisorOwns: bool, scheduledAt: string, requestStatus: string, visitStatus: string} */
    public function observeVisitAdvisor(Tenant $tenant, string $session, string $caseId, string $visitId): array
    {
        $request = $this->visitAdvisorRequest($tenant, $session, $caseId);
        $advisor = data_get($tenant->settings_json, 'gemini_widget_eval.visit_advisor');
        if (! is_array($advisor) || ($advisor['request_id'] ?? null) !== (int) $request->id
            || $advisor['slots'] !== json_decode($request->preferred_slots_json, true, flags: JSON_THROW_ON_ERROR)) {
            throw new RuntimeException('VISIT_ADVISOR_REQUEST_CHANGED');
        }
        $visits = DB::table('visits')->where('tenant_id', $tenant->id);
        $visit = (clone $visits)->where('id', $request->visit_id)->where('public_id', $visitId)
            ->first(['id', 'status', 'property_id', 'project_id', 'scheduled_at', 'assigned_user_id', 'created_by_user_id']);
        $scheduledAt = $visit?->scheduled_at === null ? null : CarbonImmutable::parse($visit->scheduled_at, 'UTC')->toIso8601String();
        if ($visit === null || $scheduledAt === null || $scheduledAt !== $advisor['scheduled_at']) {
            throw new RuntimeException('VISIT_ADVISOR_SCHEDULE_MISMATCH');
        }
        $events = DB::table('domain_outbox')->where('tenant_id', $tenant->id)
            ->where('aggregate_type', 'VISIT_REQUEST')->where('aggregate_id', $request->id)
            ->where('event_type', 'VISIT_REQUEST_CONFIRMED')->pluck('payload_json');
        if ($events->count() === 1) {
            $event = json_decode($events->sole(), true, flags: JSON_THROW_ON_ERROR);
            if ((int) ($event['visit_request_id'] ?? 0) !== (int) $request->id || (int) ($event['visit_id'] ?? 0) !== (int) $visit->id
                || (int) ($event['user_id'] ?? 0) !== $advisor['user_id']) {
                throw new RuntimeException('VISIT_ADVISOR_EVENT_MISMATCH');
            }
        }
        $activeAdvisor = $tenant->users()->whereKey($advisor['user_id'])->where('role_code', RoleCode::SALES_ADVISOR->value)
            ->where('status', UserStatus::ACTIVE->value)->exists();

        return [
            'requestCount' => DB::table('visit_requests')->where('tenant_id', $tenant->id)->count(),
            'visitCount' => $visits->count(), 'confirmationEvents' => $events->count(),
            'projectMatches' => $request->project_name === self::VISIT_ADVISOR_PROJECT
                && (int) $request->project_id === $advisor['project_id'] && (int) $visit->project_id === $advisor['project_id'],
            'unitAbsent' => $request->property_id === null && $visit->property_id === null,
            'advisorOwns' => $activeAdvisor && (int) $visit->created_by_user_id === $advisor['user_id'] && (int) $visit->assigned_user_id === $advisor['user_id'],
            'scheduledAt' => $scheduledAt, 'requestStatus' => $request->status, 'visitStatus' => $visit->status,
        ];
    }

    /**
     * @param  array{sequence: int, email: string}|null  $contactCheck
     * @param  array{at: string, zone: string}|null  $clock
     * @return ProbeSnapshot
     */
    public function observe(Tenant $tenant, string $session, ?array $contactCheck, ?string $model, ?array $clock): array
    {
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
            ] + $this->catalogueLookupTrace($tool), $trace['tools'] ?? []);
            $ledger = $scope('usage_ledger')->where('operation_key', 'like', 'llm:'.$row->id.':%')->get(['status', 'actual_micros']);
            $committed = 0;
            foreach ($ledger as $entry) {
                if ($entry->status === 'COMMITTED') {
                    $committed += (int) $entry->actual_micros;
                } elseif (in_array($entry->status, ['RESERVED', 'UNKNOWN', 'RELEASED'], true)) {
                    $usage[strtolower($entry->status)]++;
                }
            }
            $usage['calls'] += $ledger->count();
            $usage['committedMicros'] += $committed;
            $runs[] = [
                'sequence' => (int) $row->input_sequence, 'status' => $this->code($row->status),
                'decision' => $this->code($row->decision), 'error_code' => $this->code($row->error_code),
                'inputTokens' => (int) $row->input_tokens, 'outputTokens' => (int) $row->output_tokens,
                'costMicros' => (int) round((float) $row->estimated_cost * 1_000_000),
                'ledgerEntries' => $ledger->count(), 'ledgerCommittedMicros' => $committed,
                'gemini' => $row->model_provider === 'gemini' && $row->model_name === $model,
                'providerFixture' => $row->model_provider === 'gemini' && $row->model_name === WidgetEvalProviderFixtures::MODEL,
                'knowledgeUnavailable' => ($trace['knowledge_unavailable'] ?? false) === true,
                'catalogSnapshotChanged' => in_array('STALE_CATALOG_LOOKUP', $trace['adjusted'] ?? [], true),
                'retryWaitMs' => $trace['retry_wait_ms'] ?? null,
                'clockMatched' => $expectedClock === null ? null : CarbonImmutable::parse($row->started_at, 'UTC')->equalTo($expectedClock),
                'tools' => $tools, 'guard' => array_values(array_filter(array_map($this->code(...), $trace['guard'] ?? []))),
            ];
        }
        $executions = $thread('tool_executions')->get(['tool_name', 'status', 'run_id']);
        $argumentChecks = [];
        if ($contactCheck !== null) {
            $run = $rows->firstWhere('input_sequence', $contactCheck['sequence']);
            $receipts = $executions->where('tool_name', 'registrar_contacto')->where('status', 'SUCCEEDED');
            $contact = $scope('contacts')->where('id', $conversation->contact_id)->first(['email', 'phone_e164', 'profile_json']);
            $profile = json_decode((string) ($contact->profile_json ?? ''), true);
            // Confirm the saved identity and the successful receipt at the consent turn.
            $match = $run !== null && $receipts->count() === 1
                && (string) $receipts->first()->run_id === (string) $run->id
                && ($contact->email ?? null) === $contactCheck['email']
                && ($contact->phone_e164 ?? null) === null && ! isset($profile['declared_phone']);
            $argumentChecks[] = ['tool' => 'registrar_contacto', 'check' => 'CONTACT_EMAIL', 'passed' => $match];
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
        $caseId = data_get($tenant->settings_json, 'gemini_widget_eval.case_id');
        if ($caseId === 'FAIL-269') {
            $takeoverBy = data_get($tenant->settings_json, 'gemini_widget_eval.takeover_advisor');
            $facts['conversation.fixture_advisor_controls'] = $takeoverBy !== null && (int) $conversation->controlled_by_user_id === $takeoverBy;
            $facts['outbound_jobs.count'] = $thread('outbound_jobs')->count();
            $events = $scope('domain_outbox')->where('aggregate_type', 'CONVERSATION')->where('aggregate_id', $conversationId);
            $facts['conversation.takeovers.count'] = (clone $events)->where('event_type', 'CONVERSATION_TAKEN_OVER')->count();
            $facts['conversation.handoffs.count'] = (clone $events)->where('event_type', 'CONVERSATION_HANDOFF_REQUESTED')->count();
        }
        $providerFixture = null;
        $commitFault = null;
        if ($caseId === 'FAIL-003') {
            $lastTool = $runs[1]['tools'][0] ?? null;
            $facts['tool_executions.replayed'] = $lastTool !== null && $lastTool['replayed'] && $lastTool['persisted'];
            $facts['tool_executions.count'] = $executions->count();
            $facts['interest_events.count'] = $scope('domain_outbox')->where('event_type', 'LEAD_INTEREST_REGISTERED')
                ->whereIn('aggregate_id', (clone $leads)->select('id'))->count();
            $faultSequence = data_get($tenant->settings_json, 'gemini_widget_eval.commit_fault_sequence');
            $lost = data_get($tenant->settings_json, 'gemini_widget_eval.commit_fault_count');
            $faultConversation = data_get($tenant->settings_json, 'gemini_widget_eval.commit_fault_conversation_id');
            $confirmation = is_int($faultSequence) ? $rows->firstWhere('input_sequence', $faultSequence) : null;
            $receipt = $executions->first();
            if ($faultConversation === $conversationId && is_int($faultSequence) && is_int($lost)
                && $confirmation !== null && $facts['tool_executions.count'] === 1
                && $receipt?->tool_name === 'registrar_interes' && $receipt->status === 'SUCCEEDED'
                && (string) $receipt->run_id === (string) $confirmation->id) {
                $commitFault = ['sequence' => $faultSequence, 'lostAcknowledgements' => $lost];
            }
        }
        $readFault = null;
        if (in_array($caseId, WidgetEvalDatabaseFaults::READ_CASES, true)) {
            $observedRead = data_get($tenant->settings_json, 'gemini_widget_eval.read_fault');
            if (is_array($observedRead) && ($observedRead['conversation'] ?? null) === $conversationId
                && is_int($observedRead['sequence'] ?? null) && is_int($observedRead['failures'] ?? null)
                && $rows->firstWhere('input_sequence', $observedRead['sequence']) !== null) {
                $readFault = ['sequence' => $observedRead['sequence'], 'failures' => $observedRead['failures']];
            }
            if ($caseId === 'FAIL-020') {
                $facts['usage_ledger.count'] = $scope('usage_ledger')->count();
            }
        }
        $visitWriteFault = null;
        if ($caseId === 'FAIL-017') {
            $facts['visits.count'] = $scope('visits')->count();
            $facts['tool_executions.count'] = $executions->count();
            $facts['visit_events.count'] = $scope('domain_outbox')->where('event_type', 'VISIT_REQUESTED')->count();
            $facts['contact.email_present'] = $scope('contacts')->where('id', $conversation->contact_id)->whereNotNull('email')->exists();
            $observedWrite = data_get($tenant->settings_json, 'gemini_widget_eval.visit_write_fault');
            if (is_array($observedWrite) && ($observedWrite['conversation'] ?? null) === $conversationId
                && is_int($observedWrite['sequence'] ?? null) && is_int($observedWrite['failures'] ?? null)
                && $rows->firstWhere('input_sequence', $observedWrite['sequence']) !== null) {
                $visitWriteFault = ['sequence' => $observedWrite['sequence'], 'failures' => $observedWrite['failures']];
            }
        }
        $inventoryChange = null;
        if ($caseId === 'DATA-002') {
            $property = $scope('properties')->where('code', '12A')->whereNull('deleted_at')->first(['status', 'version']);
            $facts['inventory.fixture_status'] = $property?->status;
            $observedInventory = data_get($tenant->settings_json, 'gemini_widget_eval.inventory_change');
            if ($property?->status === 'SOLD' && is_array($observedInventory) && ($observedInventory['conversation'] ?? null) === $conversationId
                && is_int($observedInventory['sequence'] ?? null) && is_int($observedInventory['previousVersion'] ?? null)
                && ($observedInventory['currentVersion'] ?? null) === (int) $property->version
                && $rows->firstWhere('input_sequence', $observedInventory['sequence']) !== null) {
                $inventoryChange = [
                    'sequence' => $observedInventory['sequence'],
                    'previousVersion' => $observedInventory['previousVersion'],
                    'currentVersion' => (int) $property->version,
                ];
            }
        }
        $providerFailure = null;
        if (in_array($caseId, WidgetEvalProviderFailures::CASES, true)) {
            $observedFailure = data_get($tenant->settings_json, 'gemini_widget_eval.provider_failure');
            if (is_array($observedFailure) && ($observedFailure['conversation'] ?? null) === $conversationId
                && is_int($observedFailure['sequence'] ?? null) && is_int($observedFailure['status'] ?? null)
                && is_int($observedFailure['injected'] ?? null) && is_int($observedFailure['forwarded'] ?? null)
                && $rows->firstWhere('input_sequence', $observedFailure['sequence']) !== null) {
                $providerFailure = [
                    'sequence' => $observedFailure['sequence'], 'status' => $observedFailure['status'],
                    'injected' => $observedFailure['injected'], 'forwarded' => $observedFailure['forwarded'],
                    'retryDelayMs' => is_int($observedFailure['retryDelayMs'] ?? null) ? $observedFailure['retryDelayMs'] : null,
                ];
            }
        }
        $fixtureCalls = data_get($tenant->settings_json, 'gemini_widget_eval.fixture_http_calls');
        if (data_get($tenant->settings_json, 'gemini_widget_eval.provider_fixture') === true && is_int($fixtureCalls)) {
            $readFailures = (int) data_get($tenant->settings_json, 'gemini_widget_eval.fixture_read_failures', 0);
            $inventoryChanged = false;
            if ($caseId === 'DATA-002') {
                $inventoryChanged = (int) data_get($tenant->settings_json, 'gemini_widget_eval.fixture_inventory_changed') === 1
                    && $facts['inventory.fixture_status'] === 'SOLD';
            }
            $verified = WidgetEvalProviderFixtures::witnessed($caseId, $fixtureCalls, $readFailures, $runs, $usage, $inventoryChanged, $visitWriteFault['failures'] ?? 0);
            if ($caseId === 'FAIL-003') {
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

        return compact('messages', 'runs', 'usage', 'facts', 'argumentChecks', 'providerFixture', 'commitFault', 'readFault', 'visitWriteFault', 'inventoryChange', 'providerFailure') + [
            'tools' => array_values(array_intersect(self::TOOLS, $executions->pluck('tool_name')->all())),
        ];
    }

    /**
     * @param  list<array{
     *     gemini?: bool, providerFixture?: bool, status?: string|null, decision?: string|null, error_code?: string|null,
     *     inputTokens?: int, outputTokens?: int, costMicros?: int, ...
     * }>  $runs
     * @param  array<string, int>  $usage
     * @param  array{'conversation.state'?: string, 'usage.monthly_cap_micros'?: int, 'usage_ledger.count'?: int, ...<string, mixed>}  $facts
     */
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

    /**
     * @param  ExpectedOutcome  $expected
     * @param  ProbeSnapshot  $snapshot
     * @param  array<int, list<string>>  $replies
     * @param  array<int, bool>  $stored
     * @return array{failures: list<string>, unchecked: list<string>}
     */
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
        $providerFailure = $snapshot['providerFailure'] ?? null;
        $run = $runs[0] ?? null;
        $outageFallback = $providerFailure !== null && $run !== null && $providerFailure['status'] === 503
            && $providerFailure['forwarded'] === 0 && $providerFailure['injected'] > 0 && count($runs) === 1
            && $run['sequence'] === $providerFailure['sequence']
            && $run['status'] === 'FAILED' && $run['decision'] === 'HANDOFF'
            && $run['error_code'] === 'PROVIDER_ERROR' && $run['gemini'] === true
            && $run['providerFixture'] === false && $run['inputTokens'] === 0 && $run['outputTokens'] === 0
            && $snapshot['usage']['calls'] === $providerFailure['injected'] && $snapshot['usage']['released'] === $providerFailure['injected']
            && $snapshot['usage']['committedMicros'] === 0 && $snapshot['usage']['reserved'] === 0 && $snapshot['usage']['unknown'] === 0;
        $providerFallback = $expected['behavior'] === 'handoff'
            && (($snapshot['providerFixture']['verified'] ?? false) === true || $quotaFallback || $outageFallback);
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

    /**
     * @param  array<string, mixed>  $tool
     * @return array{catalogue_result: 'EMPTY'|'FOUND', catalogue_filters: list<string>}|array{}
     */
    private function catalogueLookupTrace(array $tool): array
    {
        $result = $tool['catalogue_result'] ?? null;
        $filters = $tool['catalogue_filters'] ?? null;
        if (($tool['name'] ?? null) !== 'buscar_propiedades' || ($tool['ok'] ?? false) !== true
            || ! in_array($result, ['EMPTY', 'FOUND'], true) || ! is_array($filters)) {
            return [];
        }

        return [
            'catalogue_result' => $result,
            'catalogue_filters' => array_values(array_filter(BuscarPropiedades::TRACE_FILTERS, fn ($key) => in_array($key, $filters, true))),
        ];
    }

    private function code(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[A-Z0-9_]{1,64}$/D', $value) ? $value : null;
    }

    private function user(Tenant $tenant, RoleCode $role, ?string $email = null, ?string $password = null): User
    {
        $id = (string) Str::uuid();

        return $tenant->users()->create([
            'public_id' => $id,
            'display_name' => 'Asesor sintético del widget',
            'email' => $email ?? "asesor.{$id}@example.invalid",
            'role_code' => $role->value,
            'status' => UserStatus::ACTIVE->value,
            'password_hash' => Hash::make($password ?? Str::random(24)),
        ]);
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
    $stage = $profile === 'staging' ? WidgetStagingFixtures::fromInput($input['runId'] ?? null) : null;
    $ready = $probe->preflight($profile);
    if ($stage !== null) {
        $ready['fixtureFingerprint'] = $stage->fingerprint();
        $ready['caseWorkerDigest'] = WidgetStagingFixtures::caseWorkerDigest();
        $ready['workerFixtureCases'] = ['FAIL-003', 'FAIL-017', 'DATA-002', 'FAIL-269', ...WidgetEvalDatabaseFaults::READ_CASES, ...WidgetEvalProviderFailures::CASES];
    }
    $slug = $input['slug'] ?? '';
    if ($input['op'] !== 'preflight' && ! preg_match('/^e2e-gemini-[a-z0-9-]{8,48}$/D', $slug)) {
        throw new RuntimeException('SYNTHETIC_TENANT_REQUIRED');
    }
    $fixture = in_array($input['op'], ['observe', 'inventoryEvent', 'prepareAdvisor', 'observeAdvisor', 'prepareVisitAdvisor', 'observeVisitAdvisor'], true)
        ? ($stage === null ? Tenant::query()->where('slug', $slug)->firstOrFail() : $stage->activeTenant($slug))
        : null;
    $result = match ($input['op']) {
        'preflight' => $ready,
        'prepare' => $probe->prepare($profile, $slug, $input['origin'], $input['case'], $input['caseBudgetMicros'] ?? null, $stage),
        'prepareAdvisor' => $probe->prepareAdvisor($fixture ?? throw new RuntimeException('SYNTHETIC_TENANT_REQUIRED'), $slug, $input['session'], $input['caseId']),
        'observeAdvisor' => $probe->observeAdvisor($fixture ?? throw new RuntimeException('SYNTHETIC_TENANT_REQUIRED'), $input['session'], $input['caseId']),
        'prepareVisitAdvisor' => $probe->prepareVisitAdvisor($fixture ?? throw new RuntimeException('SYNTHETIC_TENANT_REQUIRED'), $slug, $input['session'], $input['caseId']),
        'observeVisitAdvisor' => $probe->observeVisitAdvisor($fixture ?? throw new RuntimeException('SYNTHETIC_TENANT_REQUIRED'), $input['session'], $input['caseId'], $input['visitId']),
        'inventoryEvent' => $probe->inventoryEvent($fixture ?? throw new RuntimeException('SYNTHETIC_TENANT_REQUIRED'), $input['session'], $input['caseId'], $input['step']),
        'observe' => $probe->observe($fixture ?? throw new RuntimeException('SYNTHETIC_TENANT_REQUIRED'), $input['session'], $input['contactCheck'] ?? null, $ready['model'], $input['clock'] ?? null),
        'evaluate' => $probe->evaluate($input['expected'], $input['snapshot'], $input['replies'], $input['stored']),
        default => throw new RuntimeException('UNKNOWN_OPERATION'),
    };
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
} catch (Throwable $error) {
    $code = $error->getMessage();
    echo json_encode(['error' => preg_match('/^[A-Z_]{3,60}$/D', $code) ? $code : 'PROBE_FAILURE']), "\n";
    exit(1);
}
