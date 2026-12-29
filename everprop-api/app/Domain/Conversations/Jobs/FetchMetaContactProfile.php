<?php

namespace App\Domain\Conversations\Jobs;

use App\Domain\AgentRuntime\Tools\ContactDetails;
use App\Domain\Integrations\Services\IntegrationTokens;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * EVP-359: Meta webhooks carry only the sender's page/account-scoped id, never a name. Once per contact, after the
 * person wrote to the channel (their consent for the User Profile API), this asks Meta for the profile name and fills
 * it in only while the contact still has no real name. Off the webhook path: the receipt is already processed and a
 * Meta failure leaves the contact as it was. The name is stored with its origin in profile_json.meta_profile.name, so
 * a name the visitor declares later replaces it (ContactDetails::fill) while an advisor's or the CRM's never is.
 */
final class FetchMetaContactProfile implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** One attempt: a missing profile is not worth retrying, and the claim already marks the contact as looked up. */
    public int $tries = 1;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $channelAccountId,
        public readonly string $identityType,
        public readonly string $senderId,
    ) {
        $this->onQueue((string) config('queue.lanes.webhooks'));
    }

    /** Cheap check from the webhook worker so a chatty contact does not enqueue a lookup per message. */
    public static function dispatchIfNeeded(int $tenantId, int $channelAccountId, string $identityType, string $senderId): void
    {
        $contact = self::contact($tenantId, $identityType, $senderId, false);
        if ($contact !== null && self::needsLookup($contact)) {
            self::dispatch($tenantId, $channelAccountId, $identityType, $senderId);
        }
    }

    public function handle(IntegrationTokens $tokens): void
    {
        $channelType = ['INSTAGRAM' => 'INSTAGRAM_DM', 'FACEBOOK' => 'FACEBOOK_MESSENGER'][$this->identityType] ?? null;
        $channel = $channelType === null ? null : DB::table('channel_accounts as ca')
            ->join('integration_connections as ic', fn ($j) => $j->on('ic.id', '=', 'ca.integration_id')->on('ic.tenant_id', '=', 'ca.tenant_id'))
            ->where('ca.tenant_id', $this->tenantId)->where('ca.id', $this->channelAccountId)
            ->where('ca.channel_type', $channelType)->where('ca.status', 'ACTIVE')->where('ic.provider', 'META')
            ->first(['ca.integration_id', 'ic.settings_json']);
        // The channel must still be this tenant's and active: one that moved or was disabled is never looked up nor marked.
        if ($channel === null || ! $this->claim()) {
            return;
        }
        $instagramLogin = ((json_decode((string) $channel->settings_json, true) ?: [])['instagram_login'] ?? false) === true;
        // Claimed even without a usable token, so a contact never enqueues an empty job per message.
        // ponytail: Instagram through Facebook Login (graph.facebook.com) has no profile lookup; no channel uses it today.
        $token = $channelType === 'INSTAGRAM_DM' && ! $instagramLogin ? null : $tokens->forSending($this->tenantId, (int) $channel->integration_id);
        if ($token === null) {
            return;
        }

        $version = config('services.meta.graph_version');
        [$url, $fields] = $instagramLogin
            ? [sprintf('https://graph.instagram.com/%s/%s', $version, rawurlencode($this->senderId)), 'name,username']
            : [sprintf('https://graph.facebook.com/%s/%s', $version, rawurlencode($this->senderId)), 'name,first_name,last_name'];
        try {
            $response = Http::withToken($token)->timeout((int) config('services.meta.send_timeout_seconds', 10))->get($url, ['fields' => $fields]);
        } catch (ConnectionException) {
            return;
        }
        if (! $response->successful()) {
            // Ids and Meta's error code only: never the token, the sender id or the profile.
            Log::info('meta.contact_profile.unavailable', [
                'tenant_id' => $this->tenantId, 'channel_type' => $channelType, 'status' => $response->status(),
                'code' => is_scalar($response->json('error.code')) ? (string) $response->json('error.code') : null,
            ]);

            return;
        }

        $name = self::clean($response->json('name'))
            ?? self::clean(trim(self::clean($response->json('first_name')).' '.self::clean($response->json('last_name'))));
        $username = is_string($response->json('username')) && preg_match('/\A[A-Za-z0-9._]{1,30}\z/', $response->json('username')) === 1
            ? $response->json('username') : null;
        $display = $name ?? ($username !== null ? '@'.$username : null);
        if ($display !== null) {
            $this->store($display, $name, $username);
        }
    }

    /** Marks the contact as looked up before calling Meta, so concurrent or later deliveries never ask again. */
    private function claim(): bool
    {
        return DB::transaction(function (): bool {
            $contact = self::contact($this->tenantId, $this->identityType, $this->senderId, true);
            if ($contact === null || ! self::needsLookup($contact)) {
                return false;
            }
            $profile = json_decode((string) $contact->profile_json, true) ?: [];
            $profile['meta_profile'] = ['checked_at' => CarbonImmutable::now('UTC')->toIso8601String()];
            DB::table('contacts')->where('tenant_id', $this->tenantId)->where('id', $contact->id)
                ->update(['profile_json' => json_encode($profile, JSON_THROW_ON_ERROR)]);

            return true;
        });
    }

    /** Only display_name: first/last name stay for what the visitor or an advisor says, so a declared name never mixes with Meta's. */
    private function store(string $display, ?string $name, ?string $username): void
    {
        DB::transaction(function () use ($display, $name, $username): void {
            $contact = self::contact($this->tenantId, $this->identityType, $this->senderId, true);
            // Someone may have set a real name while Meta answered (advisor, visitor, CRM): theirs wins.
            if ($contact === null || ! ContactDetails::isPlaceholderName($contact->display_name)) {
                return;
            }
            $profile = json_decode((string) $contact->profile_json, true) ?: [];
            $profile['meta_profile'] = ['checked_at' => $profile['meta_profile']['checked_at'] ?? CarbonImmutable::now('UTC')->toIso8601String(), 'name' => $display];
            DB::table('contacts')->where('tenant_id', $this->tenantId)->where('id', $contact->id)->update([
                'display_name' => $display,
                'profile_json' => json_encode($profile, JSON_THROW_ON_ERROR),
                'updated_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.v'),
            ]);
            $identity = array_filter([
                'display_name' => $contact->identity_display_name === null ? $name : null,
                'username' => $contact->identity_username === null ? $username : null,
            ], fn ($v) => $v !== null);
            if ($identity !== []) {
                DB::table('contact_identities')->where('tenant_id', $this->tenantId)->where('id', $contact->identity_id)->update($identity);
            }
        });
    }

    private static function needsLookup(object $contact): bool
    {
        $profile = json_decode((string) $contact->profile_json, true) ?: [];

        return ContactDetails::isPlaceholderName($contact->display_name) && ! isset($profile['meta_profile']['checked_at']);
    }

    /** The active contact behind this channel identity, always inside the tenant. */
    private static function contact(int $tenantId, string $identityType, string $senderId, bool $lock): ?object
    {
        return DB::table('contact_identities as ci')
            ->join('contacts as ct', fn ($j) => $j->on('ct.id', '=', 'ci.contact_id')->on('ct.tenant_id', '=', 'ci.tenant_id'))
            ->where('ci.tenant_id', $tenantId)->where('ci.channel_type', $identityType)
            ->where('ci.provider_scope_id', '')->where('ci.provider_user_id', trim($senderId))
            ->where('ct.lifecycle_status', 'ACTIVE')->whereNull('ct.deleted_at')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first(['ct.id', 'ct.display_name', 'ct.profile_json',
                'ci.id as identity_id', 'ci.display_name as identity_display_name', 'ci.username as identity_username']);
    }

    /**
     * Profile text is the person's own: no control or invisible format characters (bidi overrides, zero-width
     * spaces) that would make it look like another contact, one line, column-sized. A name carrying a phone-like
     * digit run is dropped, as EVP-352 does for declared names, so it never reaches push titles.
     */
    private static function clean(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim((string) preg_replace(['/[\p{Cc}\p{Cf}]+/u', '/\s+/u'], ['', ' '], $value));

        return $value === '' || preg_match('/\d(?:[\s.\-]?\d){5,}/', $value) === 1 ? null : mb_substr($value, 0, 120);
    }
}
