<?php

namespace App\Domain\CRM\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class LeadPortfolio
{
    /** @return array{min_follow_ups:int,window_business_days:int,protection_business_days:int} */
    public function settings(int $tenantId): array
    {
        $settings = json_decode((string) DB::table('tenants')->where('id', $tenantId)->value('settings_json'), true) ?: [];
        $stored = $settings['crm']['portfolio'] ?? [];

        return ['min_follow_ups' => (int) ($stored['min_follow_ups'] ?? 2), 'window_business_days' => (int) ($stored['window_business_days'] ?? 10), 'protection_business_days' => (int) ($stored['protection_business_days'] ?? 10)];
    }

    public function timezone(int $tenantId): string
    {
        return (string) DB::table('tenants')->where('id', $tenantId)->value('timezone');
    }

    // shortcut: holidays count as weekdays; a tenant holiday calendar is outside EVP-157.
    public function moveBusinessDays(CarbonImmutable $date, int $days): CarbonImmutable
    {
        $direction = $days < 0 ? -1 : 1;
        for ($remaining = abs($days); $remaining > 0;) {
            $date = $date->addDays($direction);
            if ($date->isWeekday()) {
                $remaining--;
            }
        }

        return $date;
    }

    public function businessDaysLeft(string $expiresAt, string $timezone): int
    {
        $expires = CarbonImmutable::parse($expiresAt, 'UTC');
        $now = CarbonImmutable::now('UTC');
        if ($expires->lessThanOrEqualTo($now)) {
            return 0;
        }
        $date = $now->setTimezone($timezone)->startOfDay();
        $end = $expires->setTimezone($timezone)->startOfDay();
        $days = 0;
        while ($date->lessThan($end)) {
            $date = $date->addDay();
            if ($date->isWeekday()) {
                $days++;
            }
        }

        return $days;
    }

    public function status(string $expiresAt, string $timezone): string
    {
        if (CarbonImmutable::parse($expiresAt, 'UTC')->lessThanOrEqualTo(CarbonImmutable::now('UTC'))) {
            return 'EXPIRED';
        }

        return $this->businessDaysLeft($expiresAt, $timezone) <= 3 ? 'EXPIRING' : 'ACTIVE';
    }

    public function query(int $tenantId): Builder
    {
        return DB::table('lead_portfolios as p')
            ->join('leads as l', fn ($j) => $j->on('l.id', '=', 'p.lead_id')->on('l.tenant_id', '=', 'p.tenant_id'))
            ->join('contacts as c', fn ($j) => $j->on('c.id', '=', 'l.contact_id')->on('c.tenant_id', '=', 'p.tenant_id'))
            ->join('users as u', fn ($j) => $j->on('u.id', '=', 'p.owner_user_id')->on('u.tenant_id', '=', 'p.tenant_id'))
            ->where('p.tenant_id', $tenantId)->whereNull('p.removed_at')->whereNull('l.deleted_at');
    }

    public function visible(Builder $query): Builder
    {
        return $query->where('p.expires_at', '>=', CarbonImmutable::now('UTC')->subDays(30));
    }

    /**
     * EVP-302: one row per lead and live project of interest, from active interests or linked units. The "Proyectos"
     * column, the filter and its options all read this, so a row never shows a project the filter would miss.
     */
    public function leadProjects(int $tenantId): Builder
    {
        $links = DB::table('lead_interests')->where('tenant_id', $tenantId)->whereNull('deleted_at')->where('status', '<>', 'DISCARDED')
            ->whereNotNull('project_id')->select(['lead_id', 'project_id'])
            ->union(DB::table('lead_properties as lp')
                ->join('properties as r', fn ($j) => $j->on('r.id', '=', 'lp.property_id')->on('r.tenant_id', '=', 'lp.tenant_id'))
                ->where('lp.tenant_id', $tenantId)->where('lp.status', '<>', 'DISCARDED')->whereNotNull('r.project_id')
                ->select(['lp.lead_id', 'r.project_id']));

        return DB::query()->fromSub($links, 'x')->join('projects as j', 'j.id', '=', 'x.project_id')
            ->where('j.tenant_id', $tenantId)->whereNull('j.deleted_at');
    }

    /** @return array{count:int,last:?string} */
    private function followUps(int $tenantId, int $leadId): array
    {
        $settings = $this->settings($tenantId);
        $start = CarbonImmutable::now($this->timezone($tenantId))->startOfDay();
        $remaining = $settings['window_business_days'];
        while (true) {
            if ($start->isWeekday()) {
                $remaining--;
            }
            if ($remaining === 0) {
                break;
            }
            $start = $start->subDay();
        }
        $all = DB::table('lead_follow_ups')->where('tenant_id', $tenantId)->where('lead_id', $leadId)->where('occurred_at', '<=', CarbonImmutable::now('UTC'));

        return ['count' => (clone $all)->where('occurred_at', '>=', $start->utc())->count(), 'last' => $all->max('occurred_at')];
    }

    /** @return array<string,mixed> */
    public function eligibility(int $tenantId, object $lead, User $actor): array
    {
        $settings = $this->settings($tenantId);
        $followUps = $this->followUps($tenantId, (int) $lead->id);
        $active = DB::table('lead_portfolios')->where('tenant_id', $tenantId)->where('lead_id', $lead->id)->whereNull('removed_at')->where('expires_at', '>', CarbonImmutable::now('UTC'))->exists();
        $stage = DB::table('pipeline_stages')->where('tenant_id', $tenantId)->where('id', $lead->stage_id)->value('category');
        $reason = match (true) {
            $active => 'ALREADY_IN_PORTFOLIO',
            in_array($stage, ['WON', 'LOST'], true) => 'LEAD_CLOSED',
            $lead->assigned_user_id === null => 'LEAD_UNASSIGNED',
            $actor->role()->value === 'SALES_ADVISOR' && (int) $lead->assigned_user_id !== (int) $actor->id => 'NOT_YOUR_LEAD',
            $followUps['count'] < $settings['min_follow_ups'] => 'NOT_ENOUGH_FOLLOW_UPS',
            default => null,
        };

        return ['eligible' => $reason === null, 'reason' => $reason, 'follow_ups_in_window' => $followUps['count'], 'required' => $settings['min_follow_ups'], 'window_business_days' => $settings['window_business_days'], 'missing' => max(0, $settings['min_follow_ups'] - $followUps['count'])];
    }

    /** @return array<string,mixed>|null */
    public function entry(int $tenantId, int $leadId): ?array
    {
        $row = $this->visible($this->query($tenantId))->where('p.lead_id', $leadId)->first(['p.*', 'l.public_id as lead_uuid', 'l.title', 'c.display_name', 'u.public_id as owner_uuid', 'u.display_name as owner_name']);
        if (! $row) {
            return null;
        }
        $followUps = $this->followUps($tenantId, $leadId);
        $projects = $this->leadProjects($tenantId)->where('x.lead_id', $leadId)->orderBy('j.name')->get(['j.public_id as id', 'j.name']);
        $timezone = $this->timezone($tenantId);

        return ['lead_id' => $row->lead_uuid, 'lead_name' => $row->display_name ?: $row->title,
            'holder' => ['id' => $row->owner_uuid, 'name' => $row->owner_name], 'status' => $this->status($row->expires_at, $timezone),
            'added_at' => CarbonImmutable::parse($row->added_at, 'UTC')->format('Y-m-d\TH:i:s.v\Z'), 'expires_at' => CarbonImmutable::parse($row->expires_at, 'UTC')->format('Y-m-d\TH:i:s.v\Z'),
            'business_days_left' => $this->businessDaysLeft($row->expires_at, $timezone), 'last_follow_up_at' => $row->last_follow_up_at ? CarbonImmutable::parse($row->last_follow_up_at, 'UTC')->format('Y-m-d\TH:i:s.v\Z') : null,
            'follow_ups_in_window' => $followUps['count'], 'projects' => $projects->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->all()];
    }

    /**
     * @param  list<int>  $leadIds
     * @return array<int,array<string,mixed>>
     */
    public function badges(int $tenantId, array $leadIds): array
    {
        if ($leadIds === []) {
            return [];
        }
        $timezone = $this->timezone($tenantId);
        $result = [];
        $rows = $this->visible($this->query($tenantId))->whereIn('p.lead_id', $leadIds)->get(['p.lead_id', 'p.expires_at', 'u.public_id', 'u.display_name']);
        foreach ($rows as $row) {
            $result[(int) $row->lead_id] = ['holder_id' => $row->public_id, 'holder_name' => $row->display_name, 'status' => $this->status($row->expires_at, $timezone), 'expires_at' => CarbonImmutable::parse($row->expires_at, 'UTC')->format('Y-m-d\TH:i:s.v\Z')];
        }

        return $result;
    }

    /**
     * Caller holds the lead lock.
     *
     * @return array{entry:array<string,mixed>|null,created:bool,eligibility:array<string,mixed>|null}
     */
    public function add(int $tenantId, object $lead, User $actor): array
    {
        $this->logExpired($tenantId, (int) $lead->id);
        $before = DB::table('lead_portfolios')->where('tenant_id', $tenantId)->where('lead_id', $lead->id)->lockForUpdate()->first();
        if ($before && ! $before->removed_at && CarbonImmutable::parse($before->expires_at, 'UTC')->isFuture() && (int) $before->owner_user_id === (int) $lead->assigned_user_id) {
            return ['entry' => $this->entry($tenantId, (int) $lead->id), 'created' => false, 'eligibility' => null];
        }
        $eligibility = $this->eligibility($tenantId, $lead, $actor);
        if (! $eligibility['eligible']) {
            return ['entry' => null, 'created' => false, 'eligibility' => $eligibility];
        }
        $last = $this->followUps($tenantId, (int) $lead->id)['last'];
        $expires = $this->expiry($tenantId, (string) $last);
        $values = ['owner_user_id' => $lead->assigned_user_id, 'added_at' => CarbonImmutable::now('UTC'), 'expires_at' => $expires->format('Y-m-d H:i:s.v'), 'last_follow_up_at' => $last,
            'removed_at' => null, 'expired_logged_at' => null, 'cycle' => ($before->cycle ?? 0) + 1, 'version' => ($before->version ?? 0) + 1, 'updated_at' => CarbonImmutable::now('UTC')];
        if ($before) {
            DB::table('lead_portfolios')->where('tenant_id', $tenantId)->where('id', $before->id)->update($values);
        } else {
            DB::table('lead_portfolios')->insert(['tenant_id' => $tenantId, 'lead_id' => $lead->id, 'created_at' => CarbonImmutable::now('UTC')] + $values);
        }
        $this->audit($tenantId, (int) $lead->id, 'ADDED', $actor->id, $before);

        return ['entry' => $this->entry($tenantId, (int) $lead->id), 'created' => true, 'eligibility' => null];
    }

    public function expiry(int $tenantId, string $followUpAt): CarbonImmutable
    {
        $local = CarbonImmutable::parse($followUpAt, 'UTC')->setTimezone($this->timezone($tenantId));

        return $this->moveBusinessDays($local, $this->settings($tenantId)['protection_business_days'])->endOfDay()->utc()->setMicroseconds(999000);
    }

    public function renew(int $tenantId, int $leadId, ?int $actor): void
    {
        $this->logExpired($tenantId, $leadId);
        $row = DB::table('lead_portfolios')->where('tenant_id', $tenantId)->where('lead_id', $leadId)->lockForUpdate()->first();
        if (! $row || $row->removed_at || CarbonImmutable::parse($row->expires_at, 'UTC')->lessThanOrEqualTo(CarbonImmutable::now('UTC'))) {
            return;
        }
        $last = $this->followUps($tenantId, $leadId)['last'];
        if (! $last || CarbonImmutable::parse($last, 'UTC')->lessThanOrEqualTo(CarbonImmutable::parse($row->last_follow_up_at, 'UTC'))) {
            return;
        }
        DB::table('lead_portfolios')->where('tenant_id', $tenantId)->where('id', $row->id)->update(['last_follow_up_at' => $last, 'expires_at' => $this->expiry($tenantId, $last)->format('Y-m-d H:i:s.v'), 'expired_logged_at' => null, 'version' => $row->version + 1, 'updated_at' => CarbonImmutable::now('UTC')]);
        $this->audit($tenantId, $leadId, 'RENEWED', $actor, $row);
    }

    public function remove(int $tenantId, int $leadId, ?int $actor, ?string $reason = null): void
    {
        $this->logExpired($tenantId, $leadId);
        $row = DB::table('lead_portfolios')->where('tenant_id', $tenantId)->where('lead_id', $leadId)->lockForUpdate()->first();
        if (! $row || $row->removed_at) {
            return;
        }
        DB::table('lead_portfolios')->where('tenant_id', $tenantId)->where('id', $row->id)->update(['removed_at' => CarbonImmutable::now('UTC'), 'version' => $row->version + 1, 'updated_at' => CarbonImmutable::now('UTC')]);
        $this->audit($tenantId, $leadId, 'REMOVED', $actor, $row, ['reason' => $reason]);
    }

    public function transfer(int $tenantId, int $leadId, ?int $newOwner, ?int $actor): void
    {
        $this->logExpired($tenantId, $leadId);
        $row = DB::table('lead_portfolios')->where('tenant_id', $tenantId)->where('lead_id', $leadId)->lockForUpdate()->first();
        if (! $row || $row->removed_at || (int) $row->owner_user_id === $newOwner) {
            return;
        }
        if ($newOwner === null) {
            $this->remove($tenantId, $leadId, $actor, 'LEAD_UNASSIGNED');

            return;
        }
        DB::table('lead_portfolios')->where('tenant_id', $tenantId)->where('id', $row->id)->update(['owner_user_id' => $newOwner, 'version' => $row->version + 1, 'updated_at' => CarbonImmutable::now('UTC')]);
        $this->audit($tenantId, $leadId, 'TRANSFERRED', $actor, $row);
    }

    public function won(int $tenantId, int $leadId, ?int $actor): void
    {
        $this->logExpired($tenantId, $leadId);
        $row = DB::table('lead_portfolios')->where('tenant_id', $tenantId)->where('lead_id', $leadId)->lockForUpdate()->first();
        if ($row && ! $row->removed_at && CarbonImmutable::parse($row->expires_at, 'UTC')->isFuture()) {
            $this->audit($tenantId, $leadId, 'WON', $actor, $row);
        }
    }

    public function logExpired(int $tenantId, int $leadId): void
    {
        DB::transaction(function () use ($tenantId, $leadId) {
            $row = DB::table('lead_portfolios')->where('tenant_id', $tenantId)->where('lead_id', $leadId)->lockForUpdate()->first();
            if (! $row || $row->removed_at || $row->expired_logged_at || CarbonImmutable::parse($row->expires_at, 'UTC')->isFuture()) {
                return;
            }
            DB::table('lead_portfolios')->where('tenant_id', $tenantId)->where('id', $row->id)->update(['expired_logged_at' => CarbonImmutable::now('UTC')]);
            $this->audit($tenantId, $leadId, 'EXPIRED', null, $row, ['processed_at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.v\Z')], $row->expires_at);
        });
    }

    /** @param array<string,mixed> $metadata */
    private function audit(int $tenantId, int $leadId, string $event, ?int $actor, ?object $before, array $metadata = [], ?string $occurredAt = null): void
    {
        $after = DB::table('lead_portfolios')->where('tenant_id', $tenantId)->where('lead_id', $leadId)->first();
        $snapshot = function (?object $row) use ($tenantId): ?array {
            if (! $row) {
                return null;
            }
            $user = DB::table('users')->where('tenant_id', $tenantId)->where('id', $row->owner_user_id)->first(['public_id', 'display_name']);

            return (array) $row + ['holder_public_id' => $user?->public_id, 'holder_name' => $user?->display_name];
        };
        DB::table('audit_logs')->insert(['tenant_id' => $tenantId, 'actor_type' => $actor ? 'USER' : 'SYSTEM', 'actor_user_id' => $actor,
            'action_code' => 'PORTFOLIO_'.$event, 'entity_type' => 'LEAD_PORTFOLIO', 'entity_id' => $after->id,
            'before_json' => json_encode($snapshot($before), JSON_THROW_ON_ERROR), 'after_json' => json_encode($snapshot($after), JSON_THROW_ON_ERROR),
            'metadata_json' => json_encode($metadata, JSON_THROW_ON_ERROR), 'occurred_at' => $occurredAt ?? CarbonImmutable::now('UTC')]);
    }
}
