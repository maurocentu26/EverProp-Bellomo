<?php

namespace App\Providers;

use App\Domain\AgentRuntime\Llm\AnthropicMessagesClient;
use App\Domain\AgentRuntime\Llm\DisabledLlmClient;
use App\Domain\AgentRuntime\Llm\GeminiChatClient;
use App\Domain\AgentRuntime\Llm\LlmClient;
use App\Domain\AgentRuntime\Llm\OpenAiChatClient;
use App\Domain\Conversations\Transports\TransportRegistry;
use App\Domain\Identity\Http\Middleware\StartRevocableSession;
use App\Domain\Identity\Policies\UserPolicy;
use App\Domain\Inventory\Models\Project;
use App\Domain\Inventory\Models\Property;
use App\Domain\Inventory\Models\PropertyFeature;
use App\Domain\Inventory\Models\PropertyMedia;
use App\Domain\Inventory\Policies\ProjectPolicy;
use App\Domain\Inventory\Policies\PropertyFeaturePolicy;
use App\Domain\Inventory\Policies\PropertyMediaPolicy;
use App\Domain\Inventory\Policies\PropertyPolicy;
use App\Domain\Tenancy\Contracts\TenantResolver;
use App\Domain\Tenancy\Exceptions\TenantContextMissing;
use App\Domain\Tenancy\Resolvers\TrustedTenantResolver;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\SendWebPush;
use App\Models\User;
use GuzzleHttp\Client;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use LogicException;
use Minishlink\WebPush\WebPush;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(StartSession::class, StartRevocableSession::class);
        $this->app->singleton(TransportRegistry::class);
        // Explicit rates and budget are required; Gemini additionally permits an opted-in staging or production deployment.
        if (config('agent.llm_provider') === 'openai') {
            config(['agent.input_micros_per_token' => (float) config('services.openai.input_rate'),
                'agent.output_micros_per_token' => (float) config('services.openai.output_rate')]);
            $cap = max(0, (int) floor((float) config('services.openai.local_budget_usd') * 1_000_000));
            config(['usage.global_cap_micros' => min((int) config('usage.global_cap_micros'), $cap),
                'usage.default_tenant_cap_micros' => min((int) config('usage.default_tenant_cap_micros'), $cap),
                'conversations.copilot_monthly_usd' => min((float) config('conversations.copilot_monthly_usd'), $cap / 1_000_000)]);
        } elseif (config('agent.llm_provider') === 'gemini') {
            config(['agent.input_micros_per_token' => (float) config('services.gemini.input_rate'),
                'agent.output_micros_per_token' => (float) config('services.gemini.output_rate')]);
            $cap = max(0, (int) floor((float) config('services.gemini.local_budget_usd') * 1_000_000));
            config(['usage.global_cap_micros' => min((int) config('usage.global_cap_micros'), $cap),
                'usage.default_tenant_cap_micros' => min((int) config('usage.default_tenant_cap_micros'), $cap),
                'conversations.copilot_monthly_usd' => min((float) config('conversations.copilot_monthly_usd'), $cap / 1_000_000)]);
        }
        $this->app->bind(LlmClient::class, fn (): LlmClient => match (config('agent.llm_provider')) {
            'gemini' => (GeminiChatClient::environmentAllowed()
                && filled(config('services.gemini.key')) && filled(config('agent.llm_model'))
                && (float) config('services.gemini.input_rate') >= 0 && (float) config('services.gemini.output_rate') >= 0
                && (blank(config('services.gemini.railway_environment')) || ((float) config('services.gemini.input_rate') > 0 && (float) config('services.gemini.output_rate') > 0))
                && (float) config('services.gemini.local_budget_usd') > 0
                ? new GeminiChatClient((string) config('services.gemini.key'), (string) config('agent.llm_model'), (int) config('agent.timeout_seconds'))
                : new DisabledLlmClient),
            'openai' => (app()->environment('local') && ! config('conversations.ai_enabled')
                && filled(config('services.openai.key')) && filled(config('agent.llm_model'))
                && (float) config('services.openai.input_rate') > 0 && (float) config('services.openai.output_rate') > 0
                && (float) config('services.openai.local_budget_usd') > 0
                ? new OpenAiChatClient((string) config('services.openai.key'), (string) config('agent.llm_model'), (int) config('agent.timeout_seconds'))
                : new DisabledLlmClient),
            'anthropic' => (filled(config('services.anthropic.key')) && filled(config('agent.llm_model'))
                ? new AnthropicMessagesClient((string) config('services.anthropic.key'), (string) config('agent.llm_model'),
                    (string) config('services.anthropic.base_url'), (string) config('services.anthropic.version'), (int) config('agent.timeout_seconds'))
                : new DisabledLlmClient),
            default => new DisabledLlmClient,
        });
        $this->app->bind(WebPush::class, fn () => new WebPush(['VAPID' => ['subject' => config('webpush.subject'), 'publicKey' => config('webpush.public_key'), 'privateKey' => config('webpush.private_key')]], ['TTL' => 3600], new Client(['timeout' => 10, 'connect_timeout' => 5, 'allow_redirects' => false])));
        $this->app->bind(TenantResolver::class, TrustedTenantResolver::class);
        $this->app->scoped(
            TenantContext::class,
            static fn (): never => throw TenantContextMissing::forTenantOperation(),
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(NotificationSent::class, function ($event) {
            if ($event->channel === 'database' && $event->notifiable instanceof User && config('webpush.private_key')) {
                // The job waits for the commit, so the queue can only fail there: catch it there too.
                DB::afterCommit(function () use ($event): void {
                    try {
                        SendWebPush::dispatch((int) $event->notifiable->tenant_id, (int) $event->notifiable->id, $event->notification->id)->onConnection(config('webpush.connection'));
                    } catch (\Throwable $error) {
                        // The persisted CRM action must not fail when the delivery queue is unavailable.
                        report($error);
                    }
                });
            }
        });

        if ($this->app->environment('production') && config('tenancy.allow_local_resolver')) {
            throw new LogicException('The local tenant resolver cannot be enabled in production.');
        }

        if ($this->app->environment('production') && config('tenancy.hosts', []) === []) {
            throw new LogicException('At least one trusted tenant hostname is required in production.');
        }

        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(Project::class, ProjectPolicy::class);
        Gate::policy(Property::class, PropertyPolicy::class);
        Gate::policy(PropertyFeature::class, PropertyFeaturePolicy::class);
        Gate::policy(PropertyMedia::class, PropertyMediaPolicy::class);

        // Copilot drafts spend the tenant's model budget: own keys per tenant + advisor (not shared with other throttles).
        RateLimiter::for('copilot', static fn (Request $request): array => [
            Limit::perMinute((int) config('conversations.copilot_per_minute'))->by('copilot-min|'.$request->user()?->tenant_id.'|'.$request->user()?->id),
            Limit::perDay((int) config('conversations.copilot_per_day'))->by('copilot-day|'.$request->user()?->tenant_id.'|'.$request->user()?->id),
        ]);
        // Polling must not consume a mutation's quota; sessions share each operation's per-user ceiling.
        RateLimiter::for('assistant-test-sessions', static function (Request $request): Limit {
            $operation = $request->route()?->getActionMethod();
            $attempts = match ($operation) {
                'store', 'finish' => 30,
                'show' => 120,
                default => 60,
            };

            return Limit::perMinute($attempts)
                ->by(app(TrustedTenantResolver::class)->resolve($request)->id.'|'.$request->user()?->id.'|'.$operation)
                ->response(static function (Request $request, array $headers) {
                    $retry = max(1, (int) ($headers['Retry-After'] ?? 60));
                    $unit = $retry === 1 ? 'segundo' : 'segundos';

                    return response()->json(['message' => "Demasiadas solicitudes. Esperá {$retry} {$unit} y volvé a intentar."], 429, $headers);
                });
        });
        // Throttle runs before tenant middleware; use the trusted resolver here too.
        RateLimiter::for('password-recovery', static fn (Request $request): Limit => Limit::perMinute(5)
            ->by('password-recovery|'.app(TrustedTenantResolver::class)->resolve($request)->id.'|'.self::clientIp($request)));

        RateLimiter::for('login', static fn (Request $request): Limit => Limit::perMinute(
            (int) config('security.login_rate_limit_per_minute', 5),
        )->by('login|'.self::clientIp($request)));

        RateLimiter::for('public-leads', static fn (Request $request): Limit => Limit::perMinute(
            (int) config('security.public_lead_rate_limit_per_minute', 20),
        )->by('public-leads|'.self::clientIp($request)));

        // Keyed by IP (+ token when present): random bearer tokens cannot escape the per-IP budget.
        RateLimiter::for('public-chat', static fn (Request $request): Limit => Limit::perMinute(
            (int) config('conversations.web_rate_limit_per_minute', 20),
        )->by('public-chat|'.self::clientIp($request)));
        RateLimiter::for('public-chat-read', static fn (Request $request): Limit => Limit::perMinute(
            (int) config('conversations.web_read_rate_limit_per_minute', 120),
        )->by('public-chat-read|'.self::clientIp($request)));
        // Meta delivers from shared infrastructure in bursts; the signature is the real gate.
        RateLimiter::for('meta-webhooks', static fn (Request $request): Limit => Limit::perMinute(
            (int) config('conversations.meta_webhook_rate_limit_per_minute', 2000),
        )->by('meta-webhooks|'.$request->ip()));

        RateLimiter::for('webhooks', static fn (Request $request): Limit => Limit::perMinute(120)
            ->by('webhooks|'.$request->ip()));
    }

    /**
     * EVP-132: the panel (and the landing) call the API from their servers for many visitors, so request->ip() is
     * the same for all of them. They sign the visitor's IP with the panel key: HMAC-SHA256 of
     * "eversys-client-ip-v1\nip\ntimestamp", fresh within the panel TTL. Anything that does not verify falls back to
     * request->ip(), which TRUSTED_PROXIES=REMOTE_ADDR resolves to the real caller behind Railway's edge.
     */
    private static function clientIp(Request $request): string
    {
        $ip = (string) $request->headers->get('X-Eversys-Client-Ip');
        $timestamp = (string) $request->headers->get('X-Eversys-Client-Timestamp');
        $key = (string) config('tenancy.panel_signing_key', '');
        if ($key !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false && ctype_digit($timestamp)
            && abs(time() - (int) $timestamp) <= (int) config('tenancy.panel_signature_ttl', 60)
            && hash_equals(hash_hmac('sha256', "eversys-client-ip-v1\n".$ip."\n".$timestamp, $key), (string) $request->headers->get('X-Eversys-Client-Signature'))) {
            return $ip;
        }

        return (string) $request->ip();
    }
}
