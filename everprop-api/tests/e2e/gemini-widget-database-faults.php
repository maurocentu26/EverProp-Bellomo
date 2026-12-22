<?php

use App\Domain\AgentRuntime\Llm\LlmClient;
use App\Domain\AgentRuntime\Tools\ToolError;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;

/** The worker reports the fixture outcome, without logging exception stacks or query context. */
final class WidgetEvalReadUnavailable extends QueryException implements ShouldntReport {}

final class WidgetEvalVisitWriteUnavailable extends QueryException implements ShouldntReport {}

final class WidgetEvalAcknowledgementLost extends RuntimeException implements ShouldntReport {}

/** Scope each simulated database fault to one operation in the active disposable fixture turn. */
final class WidgetEvalDatabaseFaults
{
    public const READ_CASES = ['FAIL-006', 'FAIL-013', 'FAIL-014', 'FAIL-015', 'FAIL-020'];

    private static ?Connection $connection = null;

    /** @var array{case: string, tenant: int, conversation: int}|null */
    private static ?array $active = null;

    private static int $observed = 0;

    public static function arm(string $caseId, int $tenantId, int $conversationId): void
    {
        self::$active = null;
        self::$observed = 0;
        if (! in_array($caseId, ['FAIL-003', 'FAIL-017', ...self::READ_CASES], true)) {
            return;
        }
        self::$active = ['case' => $caseId, 'tenant' => $tenantId, 'conversation' => $conversationId];
        $connection = DB::connection();
        if ($connection !== self::$connection) {
            $connection->beforeExecuting(self::inject(...));
            self::$connection = $connection;
        }
    }

    public static function observeCommitRecovery(Tenant $tenant, int $conversationId, int $sequence, Closure $next): mixed
    {
        self::requireIsolatedGemini($tenant);

        if (! self::isConfirmationTurn($tenant, $conversationId, $sequence)) {
            return $next();
        }

        self::arm('FAIL-003', (int) $tenant->id, $conversationId);

        try {
            return $next();
        } finally {
            $lost = self::disarm();
            if ($lost > 0) {
                $saved = DB::table('tenants')->where('id', $tenant->id)->where('slug', $tenant->slug)
                    ->update([
                        'settings_json->gemini_widget_eval->commit_fault_conversation_id' => $conversationId,
                        'settings_json->gemini_widget_eval->commit_fault_sequence' => $sequence,
                        'settings_json->gemini_widget_eval->commit_fault_count' => $lost,
                    ]);
                if ($saved !== 1) {
                    throw new RuntimeException('COMMIT_FAULT_OBSERVATION_NOT_SAVED');
                }
            }
        }
    }

    public static function observeReadFailure(Tenant $tenant, int $conversationId, int $sequence, string $caseId, Closure $next): mixed
    {
        self::requireIsolatedGemini($tenant);

        return self::observeFault($tenant, $conversationId, $sequence, $caseId, 'read_fault', $next);
    }

    public static function observeVisitWriteFailure(Tenant $tenant, int $conversationId, int $sequence, Closure $next): mixed
    {
        $localFixture = app()->environment('local') && ! filled(config('services.gemini.railway_environment'))
            && app(LlmClient::class)->model() === WidgetEvalProviderFixtures::MODEL;
        if (! $localFixture) {
            self::requireIsolatedGemini($tenant);
        }
        if (! self::isConfirmationTurn($tenant, $conversationId, $sequence)) {
            self::arm('', (int) $tenant->id, $conversationId);

            return $next();
        }

        return self::observeFault($tenant, $conversationId, $sequence, 'FAIL-017', 'visit_write_fault', $next);
    }

    private static function isConfirmationTurn(Tenant $tenant, int $conversationId, int $sequence): bool
    {
        $inputs = DB::table('messages')->where('tenant_id', $tenant->id)->where('conversation_id', $conversationId)
            ->where('direction', 'INBOUND')->where('sequence', '<=', $sequence)->orderBy('sequence')->limit(3)->pluck('sequence');

        return $inputs->count() === 2 && (int) $inputs->last() === $sequence;
    }

    private static function observeFault(Tenant $tenant, int $conversationId, int $sequence, string $caseId, string $field, Closure $next): mixed
    {
        self::arm($caseId, (int) $tenant->id, $conversationId);

        try {
            return $next();
        } finally {
            $failures = self::disarm();
            $previous = data_get($tenant->settings_json, 'gemini_widget_eval.'.$field);
            // A repeated job can observe zero after the original turn already injected the fault.
            if (($previous['conversation'] ?? null) !== $conversationId || ($previous['sequence'] ?? null) !== $sequence
                || ($previous['failures'] ?? -1) < $failures) {
                $observation = ['conversation' => $conversationId, 'sequence' => $sequence, 'failures' => $failures];
                $saved = DB::table('tenants')->where('id', $tenant->id)->where('slug', $tenant->slug)
                    ->update(['settings_json->gemini_widget_eval->'.$field => $observation]);
                if ($saved !== 1) {
                    throw new RuntimeException(strtoupper($field).'_OBSERVATION_NOT_SAVED');
                }
            }
        }
    }

    public static function observeInventoryWithdrawal(Tenant $tenant, int $conversationId, int $sequence, Closure $next): mixed
    {
        self::requireIsolatedGemini($tenant);
        $original = Http::getFacadeRoot();
        if (! $original instanceof Factory) {
            throw new RuntimeException('GEMINI_TRANSPORT_NOT_AVAILABLE');
        }

        $changed = null;
        $http = clone $original;
        $path = '/v1beta/models/'.app(LlmClient::class)->model().':generateContent';
        $http->globalRequestMiddleware(static function (RequestInterface $request) use ($tenant, $path, &$changed): RequestInterface {
            $uri = $request->getUri();
            $body = $request->getBody();
            if ($changed === null && $request->getMethod() === 'POST' && $uri->getScheme() === 'https'
                && $uri->getHost() === 'generativelanguage.googleapis.com' && $uri->getPath() === $path && $body->isSeekable()) {
                $position = $body->tell();
                try {
                    $changed = self::withdrawReadProperty(new Request($request), (int) $tenant->id);
                } finally {
                    $body->seek($position);
                }
            }

            return $request;
        });

        Http::swap($http);
        try {
            return $next();
        } finally {
            Http::swap($original);
            if ($changed !== null) {
                $observation = ['conversation' => $conversationId, 'sequence' => $sequence] + $changed;
                $saved = DB::table('tenants')->where('id', $tenant->id)->where('slug', $tenant->slug)
                    ->update(['settings_json->gemini_widget_eval->inventory_change' => $observation]);
                if ($saved !== 1) {
                    throw new RuntimeException('INVENTORY_CHANGE_OBSERVATION_NOT_SAVED');
                }
            }
        }
    }

    /** @return array{previousVersion: int, currentVersion: int}|null */
    public static function withdrawReadProperty(Request $request, int $tenantId): ?array
    {
        $property = DB::table('properties')->where('tenant_id', $tenantId)->where('code', '12A')
            ->where('status', 'AVAILABLE')->whereNull('deleted_at');
        $current = $property->first(['public_id', 'version']);
        if ($current === null) {
            return null;
        }
        // The continuation holds the exact catalogue revision before the change.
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
                $previousVersion = (int) $current->version;
                $updated = $property->where('version', $previousVersion)->update([
                    'status' => 'SOLD', 'version' => DB::raw('version + 1'),
                ]);

                return $updated === 1 ? ['previousVersion' => $previousVersion, 'currentVersion' => $previousVersion + 1] : null;
            }
        }

        return null;
    }

    public static function requireIsolatedGemini(Tenant $tenant): void
    {
        $llm = app(LlmClient::class);
        if ($llm->provider() !== 'gemini' || $llm->model() === 'gemini-widget-fixture') {
            throw new RuntimeException('GEMINI_REQUIRED_FOR_DATABASE_FIXTURE');
        }
        $environment = config('services.gemini.railway_environment');
        if ($environment === 'staging' && class_exists(WidgetStagingFixtures::class, false)) {
            $run = data_get($tenant->settings_json, 'gemini_widget_staging.run');
            $slug = data_get($tenant->settings_json, 'gemini_widget_staging.slug');
            if (! is_string($slug) || ! WidgetStagingFixtures::fromInput($run)->activeTenant($slug)->is($tenant)) {
                throw new RuntimeException('STAGING_FIXTURE_NOT_ACTIVE');
            }
        } elseif (! app()->environment('local') || filled($environment)) {
            throw new RuntimeException('ISOLATED_GEMINI_REQUIRED_FOR_DATABASE_FIXTURE');
        }
    }

    public static function disarm(): int
    {
        self::$active = null;

        return self::$observed;
    }

    /** @param array<int|string, mixed> $bindings */
    private static function inject(string $sql, array $bindings, Connection $connection): void
    {
        $case = self::$active;
        if ($case === null || self::$observed !== 0 || ($bindings[0] ?? null) !== $case['tenant']) {
            return;
        }
        $id = $case['case'];
        $sqlLower = strtolower($sql);
        if ($id === 'FAIL-003' && str_starts_with($sqlLower, 'insert into `tool_executions`')
            && ($bindings[1] ?? null) === $case['conversation'] && ($bindings[3] ?? null) === 'registrar_interes') {
            $connection->afterCommit(static function () use ($case): void {
                if (self::$active === $case) {
                    self::$observed++;
                    throw new WidgetEvalAcknowledgementLost('Synthetic lost acknowledgement after interest commit.');
                }
            });
        }
        if ($id === 'FAIL-017') {
            if ($connection->transactionLevel() > 0 && str_starts_with($sqlLower, 'insert into `domain_outbox`')
                && ($bindings[1] ?? null) === 'VISIT_REQUEST' && ($bindings[3] ?? null) === 'VISIT_REQUESTED') {
                $payload = json_decode((string) ($bindings[5] ?? ''), true);
                if (($payload['conversation_id'] ?? null) === $case['conversation']
                    && ($payload['visit_request_id'] ?? null) === ($bindings[2] ?? null) && ($bindings[2] ?? 0) > 0) {
                    self::$observed++;
                    throw new WidgetEvalVisitWriteUnavailable('mysql', $sql, $bindings, new PDOException('Escritura de visita de fixture indisponible.'));
                }
            }

            return;
        }
        if ($id === 'FAIL-003' || ! str_starts_with($sqlLower, 'select ')) {
            return;
        }
        $read = $id === 'FAIL-020' ? 'from `knowledge_chunks` as `c`' : 'from `properties` as `p`';
        if (! str_contains($sqlLower, $read) ||
            ($id === 'FAIL-015' && ! in_array('%Colinas%', $bindings, true))) {
            return;
        }

        self::$observed++;
        if ($id === 'FAIL-006') {
            // Test-only delay at the dependency boundary. The runtime does not configure an SQL timeout here.
            usleep(3_100_000);
        }
        if (in_array($id, ['FAIL-006', 'FAIL-013'], true)) {
            throw new ToolError('TIMEOUT', 'La consulta sintética de catálogo agotó su espera.');
        }
        throw new WidgetEvalReadUnavailable('mysql', $sql, $bindings, new PDOException('Lectura de fixture indisponible.'));
    }
}
