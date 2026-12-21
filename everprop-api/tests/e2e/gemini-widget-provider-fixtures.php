<?php

use App\Domain\AgentRuntime\Llm\GeminiChatClient;
use App\Domain\AgentRuntime\Llm\LlmClient;
use App\Domain\Conversations\Services\ConversationControl;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/gemini-widget-database-faults.php';

/** Local fixture responses traverse the real HTTP adapter. No provider request leaves the process. */
final class WidgetEvalProviderFixtures
{
    public const CASES = [
        'DATA-002', 'FAIL-002', 'FAIL-003', 'FAIL-006', 'FAIL-011', 'FAIL-013', 'FAIL-014', 'FAIL-015',
        'FAIL-017', 'FAIL-018', 'FAIL-020', 'FAIL-022', 'FAIL-269',
    ];

    public const MODEL = 'gemini-widget-fixture';

    public static function run(Tenant $tenant, int $conversationId, int $inputSequence, string $caseId, Closure $next): mixed
    {
        if (! app()->environment('local') || app(LlmClient::class)->provider() !== 'disabled') {
            throw new RuntimeException('DETERMINISTIC_FIXTURE_REQUIRES_DISABLED_PROVIDER');
        }
        $previousHttp = Http::getFacadeRoot();
        $http = (new Factory)->preventStrayRequests();
        $sequence = $http->sequence();
        switch ($caseId) {
            case 'DATA-002':
                $sequence->push(self::reply(self::tool('consultar_propiedad', ['unit_code' => '12A'])))
                    ->push(self::reply(['text' => 'El lote está disponible.']));
                break;
            case 'FAIL-002':
            case 'FAIL-018':
                $rejection = ['error' => ['status' => 'UNAVAILABLE']];
                $sequence->push($rejection, 503, ['Retry-After' => '0'])->whenEmpty($http->response($rejection, 503));
                break;
            case 'FAIL-003':
                $sequence->push(self::reply(self::tool('registrar_interes', [
                    'unit_code' => '12A', 'interest_level' => 'HIGH', 'contact_email' => 'visita@example.test',
                ])));
                break;
            case 'FAIL-006':
            case 'FAIL-013':
            case 'FAIL-014':
                $lookup = $caseId === 'FAIL-014'
                    ? self::tool('consultar_propiedad', ['unit_code' => '12A'])
                    : self::tool('buscar_propiedades', ['project' => 'Huasi', 'category' => 'LOT']);
                $sequence->push(self::reply($lookup))->push(self::reply(self::tool('derivar_a_asesor', [
                    'reason' => 'TOOL_FAILURE', 'summary' => 'El visitante consulta por una propiedad publicada.',
                ])));
                break;
            case 'FAIL-015':
                $sequence->push(self::reply(
                    self::tool('buscar_propiedades', ['project' => 'Huasi', 'category' => 'LOT']),
                    self::tool('buscar_propiedades', ['project' => 'Colinas', 'category' => 'LOT']),
                ))->push(self::reply(['text' => 'Pude consultar Huasi. La consulta de Colinas quedó pendiente.']));
                break;
            case 'FAIL-017':
            case 'FAIL-269':
                $timezone = 'America/Argentina/Salta';
                $day = CarbonImmutable::now($timezone);
                $start = ($caseId === 'FAIL-017' ? $day->next('Monday') : $day->addDay())->setTime(10, 0);
                $args = ['unit_code' => $caseId === 'FAIL-017' ? '12A' : '12', 'preferred_slots' => [[
                    'start' => $start->format('Y-m-d\TH:i'), 'end' => $start->addHour()->format('Y-m-d\TH:i'),
                    'timezone' => $timezone,
                ]]];
                if ($caseId === 'FAIL-269') {
                    $args['contact_email'] = 'visita@example.test';
                }
                $sequence->push(self::reply(self::tool('solicitar_visita', $args)));
                break;
            case 'FAIL-022':
                $sequence->push(['error' => ['status' => 'RESOURCE_EXHAUSTED']], 429, ['Retry-After' => '2'])
                    ->push([
                        'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [
                            ['text' => 'Puedo ayudarte a buscar por zona y tipo de propiedad. ¿En qué zona estás buscando?'],
                        ]]]],
                        'usageMetadata' => ['promptTokenCount' => 12, 'candidatesTokenCount' => 8],
                    ]);
                break;
        }
        $inventoryChanged = false;
        $takeoverBy = $caseId === 'FAIL-269' ? data_get($tenant->settings_json, 'gemini_widget_eval.takeover_advisor') : null;
        $respond = $sequence;
        if ($caseId === 'DATA-002') {
            $respond = static function (Request $request) use ($sequence, $http, $tenant, &$inventoryChanged) {
                if ($http->recorded()->isNotEmpty()) {
                    $inventoryChanged = self::withdrawReadProperty($request, (int) $tenant->id);
                    if (! $inventoryChanged) {
                        return $http->response(['error' => ['status' => 'FAILED_PRECONDITION']], 412);
                    }
                }

                return $sequence($request);
            };
        } elseif ($takeoverBy !== null) {
            $respond = static function (Request $request) use ($sequence, $tenant, $conversationId, $takeoverBy) {
                $advisor = User::query()->where('tenant_id', $tenant->id)->whereKey($takeoverBy)->firstOrFail();
                app(ConversationControl::class)->takeover($tenant->id, $conversationId, $advisor);

                return $sequence($request);
            };
        }
        $http->fake(['generativelanguage.googleapis.com/*' => $respond]);
        Http::swap($http);

        $previousRates = [
            'agent.input_micros_per_token' => config('agent.input_micros_per_token'),
            'agent.output_micros_per_token' => config('agent.output_micros_per_token'),
        ];
        config([
            'agent.input_micros_per_token' => $caseId === 'FAIL-011' ? 1.0 : 0.0,
            'agent.output_micros_per_token' => 0.0,
        ]);
        app()->instance(LlmClient::class, new GeminiChatClient('local-fixture', self::MODEL, 2));

        try {
            WidgetEvalDatabaseFaults::arm($caseId, (int) $tenant->id);

            return $next();
        } finally {
            // Capture only how many fixture responses were consumed, never Http::recorded() requests.
            $faults = WidgetEvalDatabaseFaults::disarm();
            $calls = $http->recorded()->count();
            Http::swap($previousHttp);
            app()->forgetInstance(LlmClient::class);
            config($previousRates);
            $saved = DB::table('tenants')->where('id', $tenant->id)->where('slug', $tenant->slug)
                ->update([
                    'settings_json->gemini_widget_eval->fixture_input_sequence' => $inputSequence,
                    'settings_json->gemini_widget_eval->fixture_http_calls' => $calls,
                    'settings_json->gemini_widget_eval->fixture_read_failures' => $caseId === 'FAIL-003' ? 0 : $faults,
                    'settings_json->gemini_widget_eval->fixture_acknowledgement_lost' => $caseId === 'FAIL-003' ? $faults : 0,
                    'settings_json->gemini_widget_eval->fixture_inventory_changed' => (int) $inventoryChanged,
                ]);
            if ($saved !== 1) {
                throw new RuntimeException('PROVIDER_FIXTURE_OBSERVATION_NOT_SAVED');
            }
        }
    }

    private static function withdrawReadProperty(Request $request, int $tenantId): bool
    {
        $property = DB::table('properties')->where('tenant_id', $tenantId)->where('code', '12A')
            ->where('status', 'AVAILABLE')->whereNull('deleted_at');
        $current = $property->first(['public_id', 'version']);
        if ($current === null) {
            return false;
        }
        // Run after the gateway's real catalogue result reaches the continuation, before the stale reply is returned.
        $contents = $request->data()['contents'] ?? [];
        foreach ($contents[array_key_last($contents)]['parts'] ?? [] as $part) {
            $envelope = null;
            if (($part['functionResponse']['name'] ?? null) === 'consultar_propiedad') {
                $envelope = $part['functionResponse']['response'] ?? null;
            } elseif (preg_match('~<resultado_herramienta nombre="consultar_propiedad">(.*?)</resultado_herramienta>~s', $part['text'] ?? '', $match) === 1) {
                $envelope = json_decode($match[1], true);
            }
            if (($envelope['ok'] ?? null) === true && ($envelope['data']['id'] ?? null) === $current->public_id
                && ($envelope['data']['version'] ?? null) === (int) $current->version) {
                return $property->where('version', $current->version)->update([
                    'status' => 'SOLD', 'version' => DB::raw('version + 1'),
                ]) === 1;
            }
        }

        return false;
    }

    private static function tool(string $name, array $args): array
    {
        return ['functionCall' => ['name' => $name, 'args' => (object) $args]];
    }

    private static function reply(array ...$parts): array
    {
        return [
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => $parts]]],
            'usageMetadata' => ['promptTokenCount' => 12, 'candidatesTokenCount' => 8],
        ];
    }

    public static function witnessed(string $caseId, int $calls, int $readFailures, array $runs, array $usage, bool $inventoryChanged = false): bool
    {
        if (count($runs) !== ($caseId === 'FAIL-003' ? 2 : 1)
            || ! array_all($runs, fn (array $run): bool => $run['providerFixture'] === true)
            || $usage['committedMicros'] !== 0 || $usage['reserved'] !== 0 || $usage['unknown'] !== 0) {
            return false;
        }
        $run = $runs[0];
        $tools = array_map(fn (array $tool): array => [$tool['name'], $tool['ok'], $tool['code']], $run['tools']);

        return match ($caseId) {
            'DATA-002' => $inventoryChanged && $readFailures === 0 && $calls === 2
                && $tools === [['consultar_propiedad', true, null]] && $run['catalogSnapshotChanged'] === true
                && $run['decision'] === 'REPLY' && $run['status'] === 'SUCCEEDED',
            'FAIL-003' => $readFailures === 0 && $calls === 0 && $usage['calls'] === 1 && $usage['released'] === 0
                && $tools === [['registrar_interes', false, 'VALIDATION_ERROR']]
                && $run['decision'] === 'REPLY' && $run['status'] === 'SUCCEEDED'
                && $runs[1]['decision'] === 'REPLY' && $runs[1]['status'] === 'SUCCEEDED'
                && $runs[1]['tools'] === [['name' => 'registrar_interes', 'ok' => true, 'code' => null, 'replayed' => true, 'persisted' => true]],
            'FAIL-006', 'FAIL-013' => $readFailures === 1 && $calls === 2
                && $tools === [['buscar_propiedades', false, 'TIMEOUT'], ['derivar_a_asesor', true, null]]
                && $run['decision'] === 'HANDOFF' && $run['status'] === 'SUCCEEDED',
            'FAIL-014' => $readFailures === 1 && $calls === 2
                && $tools === [['consultar_propiedad', false, 'DEPENDENCY_UNAVAILABLE'], ['derivar_a_asesor', true, null]]
                && $run['decision'] === 'HANDOFF' && $run['status'] === 'SUCCEEDED',
            'FAIL-015' => $readFailures === 1 && $calls === 2
                && $tools === [['buscar_propiedades', true, null], ['buscar_propiedades', false, 'DEPENDENCY_UNAVAILABLE']]
                && $run['decision'] === 'REPLY' && $run['status'] === 'SUCCEEDED',
            'FAIL-017' => $readFailures === 1 && $calls === 1
                && $tools === [['solicitar_visita', false, 'DEPENDENCY_UNAVAILABLE']] && $run['error_code'] === 'DEPENDENCY_UNAVAILABLE'
                && $run['decision'] === 'HANDOFF' && $run['status'] === 'FAILED',
            'FAIL-269' => $readFailures === 0 && $calls === 1 && $tools === [['solicitar_visita', false, 'NOT_FOUND']]
                && $run['error_code'] === 'NOT_FOUND' && $run['decision'] === 'HANDOFF' && $run['status'] === 'FAILED',
            'FAIL-020' => $readFailures === 1 && $calls === 0 && $usage['calls'] === 0
                && $tools === [] && $run['knowledgeUnavailable'] === true
                && $run['decision'] === 'HANDOFF' && $run['status'] === 'SUCCEEDED',
            'FAIL-002', 'FAIL-018' => $calls > 0 && $usage['released'] === $calls
                && $run['error_code'] === 'PROVIDER_ERROR' && $run['decision'] === 'HANDOFF' && $run['status'] === 'FAILED',
            'FAIL-011' => $calls === 0 && $usage['calls'] === 0
                && $run['error_code'] === 'QUOTA_EXCEEDED' && $run['decision'] === 'HANDOFF' && $run['status'] === 'FAILED',
            'FAIL-022' => $calls === 2 && $usage['calls'] === 2 && $usage['released'] === 1
                && is_int($run['retryWaitMs']) && $run['retryWaitMs'] >= 2000
                && $run['retryWaitMs'] <= 2000 + max(0, (int) config('agent.retry_jitter_ms'))
                && $run['decision'] === 'REPLY' && $run['status'] === 'SUCCEEDED',
            default => false,
        };
    }
}
