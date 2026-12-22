<?php

use App\Domain\AgentRuntime\Llm\LlmClient;
use App\Domain\Tenancy\Models\Tenant;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;

require_once __DIR__.'/gemini-widget-database-faults.php';

final class WidgetEvalProviderFailures
{
    public const CASES = ['FAIL-002', 'FAIL-018', 'FAIL-022'];

    public static function run(Tenant $tenant, int $conversationId, int $sequence, string $caseId, Closure $next): mixed
    {
        WidgetEvalDatabaseFaults::requireIsolatedGemini($tenant);
        $original = Http::getFacadeRoot();
        if (! in_array($caseId, self::CASES, true) || ! $original instanceof Factory) {
            throw new RuntimeException('GEMINI_TRANSPORT_FIXTURE_UNAVAILABLE');
        }

        $status = $caseId === 'FAIL-022' ? 429 : 503;
        $body = json_encode(['error' => ['status' => $status === 429 ? 'RESOURCE_EXHAUSTED' : 'UNAVAILABLE']], JSON_THROW_ON_ERROR);
        $headers = ['Content-Type' => 'application/json', 'Retry-After' => $status === 429 ? '2' : '0'];
        $injected = 0;
        $forwarded = 0;
        $retryStarted = null;
        $retryDelayMs = null;
        $path = '/v1beta/models/'.app(LlmClient::class)->model().':generateContent';

        $http = clone $original;
        $http->globalMiddleware(static function (callable $send) use ($path, $status, $headers, $body, &$injected, &$forwarded, &$retryStarted, &$retryDelayMs): Closure {
            return static function (RequestInterface $request, array $options) use ($send, $path, $status, $headers, $body, &$injected, &$forwarded, &$retryStarted, &$retryDelayMs): PromiseInterface {
                $uri = $request->getUri();
                if ($request->getMethod() !== 'POST' || $uri->getScheme() !== 'https'
                    || $uri->getHost() !== 'generativelanguage.googleapis.com' || $uri->getPath() !== $path) {
                    return $send($request, $options);
                }
                if ($status === 503 || $injected === 0) {
                    $injected++;
                    $retryStarted = hrtime(true);

                    return Create::promiseFor(new Response($status, $headers, $body));
                }

                $forwarded++;
                $retryDelayMs ??= intdiv(hrtime(true) - $retryStarted, 1_000_000);

                return $send($request, $options);
            };
        });

        Http::swap($http);
        try {
            return $next();
        } finally {
            Http::swap($original);
            if ($injected > 0) {
                $observation = ['conversation' => $conversationId, 'sequence' => $sequence, 'status' => $status,
                    'injected' => $injected, 'forwarded' => $forwarded, 'retryDelayMs' => $retryDelayMs];
                $saved = DB::table('tenants')->where('id', $tenant->id)->where('slug', $tenant->slug)
                    ->update(['settings_json->gemini_widget_eval->provider_failure' => $observation]);
                if ($saved !== 1) {
                    throw new RuntimeException('PROVIDER_FAILURE_OBSERVATION_NOT_SAVED');
                }
            }
        }
    }
}
