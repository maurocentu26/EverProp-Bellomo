<?php

namespace App\Domain\Conversations\Http\Controllers;

use App\Domain\Conversations\Services\ConversationControl;
use App\Domain\Conversations\Services\InboundMessageService;
use App\Domain\Identity\Enums\Capability;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Per-tenant switch for the assistant and the copilot (EVP-L01): the tenant admin turns them on or off without a
 * redeploy. The platform switches (env) still win: a tenant switch can only narrow what the platform allows.
 */
final class AdminAiSettingsController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $this->admin($request);

        return response()->json(['data' => $this->state(app(TenantContext::class)->id())]);
    }

    /** EVP-207: returns the resolved tenant's active WEB_CHAT widget id only to its admins. */
    public function widget(Request $request): JsonResponse
    {
        $this->admin($request);
        $tenantId = app(TenantContext::class)->id();
        $channel = DB::table('channel_accounts')
            ->where('tenant_id', $tenantId)
            ->where('channel_type', 'WEB_CHAT')
            ->where('status', 'ACTIVE')
            ->orderBy('id')
            ->first(['public_id', 'display_name']);

        return response()->json([
            'data' => [
                'widget_id' => $channel !== null ? (string) $channel->public_id : null,
                'display_name' => $channel !== null ? (string) $channel->display_name : null,
                'ai_enabled' => InboundMessageService::aiEnabled($tenantId, 'WEB_CHAT'),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * With `channel` (EVP-242): that channel's own mode only. Without it (`mode`, or the legacy booleans): every
     * channel, as before EVP-242: it sets the tenant default and drops the channels' own modes, so one call is still
     * the tenant's kill switch (go-live rollback).
     */
    public function update(Request $request): JsonResponse
    {
        $user = $this->admin($request);
        $data = $request->validate([
            'mode' => ['required_with:channel', 'string', Rule::in(array_keys(InboundMessageService::MODE_SWITCHES))],
            'channel' => ['sometimes', 'required', Rule::in(InboundMessageService::AI_CHANNELS)],
            'ai_enabled' => ['sometimes', 'boolean', Rule::prohibitedIf($request->has('mode') || $request->has('channel'))],
            'copilot_enabled' => ['sometimes', 'boolean', Rule::prohibitedIf($request->has('mode') || $request->has('channel'))],
        ]);
        $channel = $data['channel'] ?? null;
        if ($channel === null && isset($data['mode'])) {
            [$ai, $copilot] = InboundMessageService::MODE_SWITCHES[$data['mode']];
            $data = ['ai_enabled' => $ai, 'copilot_enabled' => $copilot];
        }
        $tenantId = app(TenantContext::class)->id();

        $turnedOff = DB::transaction(function () use ($tenantId, $user, $data, $channel, $request): array {
            $raw = DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->value('settings_json');
            $settings = json_decode((string) $raw, true) ?: [];
            $current = is_array($settings['conversations'] ?? null) ? $settings['conversations'] : [];
            $next = $current;
            if ($channel !== null) {
                $next['channel_modes'] = is_array($current['channel_modes'] ?? null) ? $current['channel_modes'] : [];
                $next['channel_modes'][$channel] = $data['mode']; // stored even if equal to the default: it no longer follows it
            } else {
                $next['ai_enabled'] = (bool) ($data['ai_enabled'] ?? (($current['ai_enabled'] ?? false) === true));
                $next['copilot_enabled'] = (bool) ($data['copilot_enabled'] ?? (($current['copilot_enabled'] ?? false) === true));
                unset($next['channel_modes']);
            }
            $before = InboundMessageService::channelSwitches($current);
            $after = InboundMessageService::channelSwitches($next);
            $unchanged = $channel === null ? $after === $before && ! array_key_exists('channel_modes', $current) : $next === $current;
            if ($unchanged) {
                return []; // nothing changed: no write, no audit row
            }
            $settings['conversations'] = $next;
            DB::table('tenants')->where('id', $tenantId)->update(['settings_json' => json_encode($settings, JSON_THROW_ON_ERROR)]);
            $requestId = (string) $request->header('X-Request-Id');
            DB::table('audit_logs')->insert([
                'tenant_id' => $tenantId, 'actor_type' => 'USER', 'actor_user_id' => $user->id,
                'action_code' => 'CONVERSATIONS_AI_SETTINGS_UPDATED', 'entity_type' => 'TENANT', 'entity_id' => $tenantId,
                'request_id' => preg_match('/\A[A-Za-z0-9._:-]{1,191}\z/', $requestId) === 1 ? $requestId : null,
                'before_json' => json_encode($this->auditState($channel, $before, $current), JSON_THROW_ON_ERROR),
                'after_json' => json_encode($this->auditState($channel, $after, $next), JSON_THROW_ON_ERROR),
                'occurred_at' => now(),
            ]);

            // Channels whose assistant just went off.
            return array_values(array_filter(InboundMessageService::AI_CHANNELS, fn ($c) => $before[$c][0] && ! $after[$c][0]));
        });

        if ($turnedOff !== []) {
            $this->handOffBotConversations($tenantId, $turnedOff);
        }

        return response()->json(['data' => $this->state($tenantId)]);
    }

    /**
     * Turning the assistant off hands its recent conversations of those channels to humans right away (EVP-242:
     * only the channels switched off). The handoff raises the control epoch, so whatever a turn in flight still does
     * is discarded by the existing fence: its reply, a handoff notice the model wrote, mutating tools and bot sends
     * still queued (requestHuman cancels them). Older bot conversations go to a human with the visitor's next message.
     *
     * @param  list<string>  $channels  AI_CHANNELS entries
     */
    private function handOffBotConversations(int $tenantId, array $channels): void
    {
        DB::table('conversations as c')
            ->join('channel_accounts as ca', fn ($j) => $j->on('ca.id', '=', 'c.channel_account_id')->on('ca.tenant_id', '=', 'c.tenant_id'))
            ->where('c.tenant_id', $tenantId)->whereIn('c.control_state', ConversationControl::BOT_STATES)
            ->where('c.status', 'OPEN')->whereNull('c.closed_at')
            ->where('c.last_activity_at', '>=', now()->subHours((int) config('conversations.ai_off_sweep_hours', 72)))
            ->whereIn('ca.channel_type', $channels)
            // ponytail: one request handles the pilot's volume; thousands of open bot chats would need a queued job.
            ->orderBy('c.id')->pluck('c.id')
            ->each(fn ($id) => rescue(fn () => InboundMessageService::handOffOrphanedBotConversation($tenantId, (int) $id)));
    }

    /**
     * @param  array<string, array{0: bool, 1: bool}>  $switches
     * @param  array<string, mixed>  $stored  settings_json.conversations as stored
     * @return array<string, mixed>
     */
    private function auditState(?string $channel, array $switches, array $stored): array
    {
        return [
            'channel' => $channel, // null = every channel (tenant default)
            'ai_enabled' => $switches[$channel ?? '*'][0],
            'copilot_enabled' => $switches[$channel ?? '*'][1],
            'channels' => array_map(InboundMessageService::modeOf(...), array_diff_key($switches, ['*' => true])),
            'channel_modes' => $stored['channel_modes'] ?? null, // which channels no longer follow the default
        ];
    }

    /** @return array{mode: string, ai_enabled: bool, copilot_enabled: bool, channels: array<string, string>, ai_available: bool, copilot_available: bool} */
    private function state(int $tenantId): array
    {
        $settings = json_decode((string) DB::table('tenants')->where('id', $tenantId)->value('settings_json'), true) ?: [];
        $switches = InboundMessageService::channelSwitches($settings['conversations'] ?? null);

        return [
            // What the tenant chose, and whether the platform lets it take effect. mode/ai_enabled/copilot_enabled
            // are the default; channels is the effective mode of each channel (EVP-242).
            'mode' => InboundMessageService::modeOf($switches['*']),
            'ai_enabled' => $switches['*'][0],
            'copilot_enabled' => $switches['*'][1],
            'channels' => array_map(InboundMessageService::modeOf(...), array_diff_key($switches, ['*' => true])),
            'ai_available' => InboundMessageService::aiAvailable(),
            'copilot_available' => InboundMessageService::copilotAvailable(),
        ];
    }

    /** Existing RBAC (D05): the same capability that connects integrations (tenant admin of the resolved tenant). */
    private function admin(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(app(AuthorizationService::class)->allows($user, Capability::MANAGE_INTEGRATIONS), 403);

        return $user;
    }
}
