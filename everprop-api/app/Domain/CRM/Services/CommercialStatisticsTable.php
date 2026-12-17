<?php

namespace App\Domain\CRM\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * @phpstan-type Labels array<int, array{id: string|null, name: string}>
 * @phpstan-type Counts array<int, array<string, int>>
 * @phpstan-type Matrix array{rows: list<array{id: string|null, name: string, values: list<int|null>, total: int}>, totals: list<int|null>, total: int}
 */
final class CommercialStatisticsTable
{
    private const TIMEZONE = 'America/Argentina/Buenos_Aires';

    private const WITHOUT_PROJECT = 0;

    private const MULTIPLE_PROJECTS = -1;

    private readonly CarbonImmutable $from;

    /** @var array<string, array{from: CarbonImmutable, to: CarbonImmutable}> */
    private array $months = [];

    public function __construct(
        private readonly int $tenantId,
        CarbonImmutable $from,
        private readonly CarbonImmutable $to,
        private readonly ?int $advisorId,
        private readonly bool $unassigned,
    ) {
        $this->from = $from->max($to->subDay()->startOfMonth()->subMonths(11));
        for ($month = $this->from->startOfMonth(); $month < $to; $month = $month->addMonth()) {
            $this->months[$month->format('Y-m')] = ['from' => $month->max($this->from), 'to' => $month->addMonth()->min($to)];
        }
    }

    /**
     * @param  Labels  $advisors
     * @return array<string, mixed>
     */
    public function build(Builder $attributedLeads, Builder $assignedLeads, array $advisors, bool $visitsRequireLead): array
    {
        $interestsAvailable = Schema::hasTable('lead_interests');
        $portfolioAvailable = Schema::hasTable('lead_portfolios');
        $projects = [self::WITHOUT_PROJECT => ['id' => null, 'name' => 'Sin proyecto'], self::MULTIPLE_PROJECTS => ['id' => 'multiple', 'name' => 'Varios proyectos']];
        foreach (DB::table('projects')->where('tenant_id', $this->tenantId)->orderBy('name')->get(['id', 'public_id', 'name', 'deleted_at']) as $project) {
            $projects[(int) $project->id] = ['id' => (string) $project->public_id, 'name' => (string) $project->name.($project->deleted_at !== null ? ' (dado de baja)' : '')];
        }

        $from = $this->from->utc()->format('Y-m-d H:i:s.v');
        $to = $this->to->utc()->format('Y-m-d H:i:s.v');
        $newLeads = (clone $assignedLeads)->where('l.created_at', '>=', $from)->where('l.created_at', '<', $to)
            ->select(['l.id', 'l.assigned_user_id', 'l.created_at', 'l.source_channel']);
        $interests = DB::table('lead_interests as li')
            ->where('li.tenant_id', $this->tenantId)->whereColumn('li.lead_id', 'l.id')->whereNull('li.deleted_at')
            ->where('li.status', '<>', 'DISCARDED')
            ->selectRaw('CASE WHEN COUNT(DISTINCT li.project_id) > 1 THEN -1 ELSE MIN(li.project_id) END');
        if ($interestsAvailable) {
            $newLeads->selectSub((clone $interests)
                ->join('projects as ip', fn ($join) => $join->on('ip.tenant_id', '=', 'li.tenant_id')->on('ip.id', '=', 'li.project_id'))
                ->whereNull('ip.deleted_at'), 'interest_project');
        }

        $newByAdvisor = $newByProject = [];
        $whatsapp = $this->whatsappAvailability();
        foreach ($newLeads->cursor() as $lead) {
            $month = $this->month($lead->created_at);
            $advisor = (int) ($lead->assigned_user_id ?? 0);
            $project = (int) ($lead->interest_project ?? self::WITHOUT_PROJECT);
            $newByAdvisor[$advisor][$month] = ($newByAdvisor[$advisor][$month] ?? 0) + 1;
            $newByProject[$project][$month] = ($newByProject[$project][$month] ?? 0) + 1;
            if ($lead->source_channel === 'WHATSAPP') {
                $whatsapp[$month] = ($whatsapp[$month] ?? 0) + 1;
            }
        }

        $linkedProjects = DB::table('lead_properties as lp')
            ->join('properties as p', fn ($join) => $join->on('p.tenant_id', '=', 'lp.tenant_id')->on('p.id', '=', 'lp.property_id'))
            ->where('lp.tenant_id', $this->tenantId)->whereColumn('lp.lead_id', 'l.id')->where('lp.status', '<>', 'DISCARDED')
            ->selectRaw('CASE WHEN COUNT(DISTINCT p.project_id) > 1 THEN -1 ELSE MIN(p.project_id) END');
        $won = (clone $attributedLeads)->where('s.category', 'WON')->where('l.won_at', '>=', $from)->where('l.won_at', '<', $to)
            ->select(['l.assigned_user_id', 'l.won_at'])
            ->selectSub($linkedProjects, 'linked_project')
            ->selectSub((clone $linkedProjects)->where('lp.status', 'CONVERTED'), 'sold_project');
        if ($interestsAvailable) {
            $won->selectSub($interests, 'interest_project');
        }
        if ($portfolioAvailable) {
            $snapshot = DB::table('audit_logs as a')
                ->join('lead_portfolios as wp', fn ($join) => $join->on('wp.tenant_id', '=', 'a.tenant_id')->on('wp.id', '=', 'a.entity_id'))
                ->where('a.tenant_id', $this->tenantId)->where('a.entity_type', 'LEAD_PORTFOLIO')->where('a.action_code', 'PORTFOLIO_WON')
                ->whereColumn('wp.lead_id', 'l.id')->whereColumn('a.occurred_at', '>=', 'l.won_at')
                ->orderBy('a.occurred_at')->orderBy('a.id')
                ->selectRaw("CAST(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(a.after_json, '$.owner_user_id')), 'null') AS UNSIGNED)")
                ->limit(1);
            $won->selectSub($snapshot, 'holder_at_won');
        }

        $operationsByAdvisor = $operationsByProject = [];
        foreach ($won->cursor() as $operation) {
            $owner = (int) ($operation->holder_at_won ?? 0);
            if (! isset($advisors[$owner]) || $owner === 0) {
                $owner = (int) ($operation->assigned_user_id ?? 0);
            }
            if (! $this->includesAdvisor($owner)) {
                continue;
            }
            $month = $this->month($operation->won_at);
            $linked = (int) ($operation->linked_project ?? self::WITHOUT_PROJECT);
            $interest = (int) ($operation->interest_project ?? self::WITHOUT_PROJECT);
            $hasDistinctProjects = $linked !== self::WITHOUT_PROJECT && $interest !== self::WITHOUT_PROJECT && $linked !== $interest;
            $project = (int) ($operation->sold_project ?? ($hasDistinctProjects ? self::MULTIPLE_PROJECTS : ($linked ?: $interest)));
            $operationsByAdvisor[$owner][$month] = ($operationsByAdvisor[$owner][$month] ?? 0) + 1;
            $operationsByProject[$project][$month] = ($operationsByProject[$project][$month] ?? 0) + 1;
        }

        $interviews = array_fill_keys(array_keys($this->months), 0);
        $visits = DB::table('visits as v')->where('v.tenant_id', $this->tenantId)
            ->where('v.scheduled_at', '>=', $from)->where('v.scheduled_at', '<', $to)
            ->whereNull('v.cancelled_at')->where('v.status', '<>', 'CANCELLED')
            ->when($this->advisorId !== null, fn (Builder $query) => $query->where('v.assigned_user_id', $this->advisorId))
            ->when($this->unassigned, fn (Builder $query) => $query->whereNull('v.assigned_user_id'))
            ->where(fn (Builder $query) => $query->whereIn('v.lead_id', (clone $attributedLeads)->select('l.id'))
                ->when(! $visitsRequireLead, fn (Builder $query) => $query->orWhereNull('v.lead_id')));
        foreach ($visits->select('v.scheduled_at')->cursor() as $visit) {
            $interviews[$this->month($visit->scheduled_at)]++;
        }

        return [
            'from' => $this->from->toDateString(),
            'to' => $this->to->subDay()->toDateString(),
            'months' => array_keys($this->months),
            'portfolio_available' => $portfolioAvailable,
            'operations_by_project' => $this->matrix($operationsByProject, $projects),
            'operations_by_advisor' => $this->matrix($operationsByAdvisor, $advisors),
            'new_leads_by_advisor' => $this->matrix($newByAdvisor, $advisors),
            'new_leads_by_project' => $this->matrix($newByProject, $projects, $interestsAvailable),
            'portfolio_by_advisor' => $this->matrix($portfolioAvailable ? $this->protectedPortfolio($attributedLeads, $advisors) : [], $advisors, $portfolioAvailable),
            'interviews' => array_values($interviews),
            'whatsapp' => array_values($whatsapp),
        ];
    }

    /**
     * @param  Labels  $advisors
     * @return Counts
     */
    private function protectedPortfolio(Builder $leads, array $advisors): array
    {
        $entries = (clone $leads)
            ->join('lead_portfolios as lp', fn ($join) => $join->on('lp.tenant_id', '=', 'l.tenant_id')->on('lp.lead_id', '=', 'l.id'))
            ->leftJoin('audit_logs as a', fn ($join) => $join->on('a.tenant_id', '=', 'lp.tenant_id')->on('a.entity_id', '=', 'lp.id')
                ->where('a.entity_type', 'LEAD_PORTFOLIO')->whereIn('a.action_code', ['PORTFOLIO_ADDED', 'PORTFOLIO_TRANSFERRED']))
            // created_at is immutable when a later protection cycle overwrites added_at.
            ->where('lp.created_at', '<', $this->to->utc()->format('Y-m-d H:i:s.v'))
            ->orderBy('lp.id')->orderBy('a.occurred_at')->orderBy('a.id')
            ->select(['lp.id', 'lp.added_at', 'lp.expires_at', 'lp.removed_at', 'lp.owner_user_id', 'a.before_json', 'a.occurred_at'])
            ->cursor();

        $counts = [];
        $latest = $previousBoundary = null;
        $owners = [];
        foreach ($entries as $entry) {
            if ($latest !== null && $latest->id !== $entry->id) {
                $this->collectPortfolio($counts, $owners, $latest, $previousBoundary, $advisors);
                $owners = [];
                $previousBoundary = null;
            }
            $latest = $entry;
            if ($entry->occurred_at !== null) {
                $boundary = CarbonImmutable::parse($entry->occurred_at, 'UTC');
                $prior = json_decode((string) $entry->before_json);
                if (is_object($prior)) {
                    $this->recordOverlap($owners, $prior, $previousBoundary, $boundary);
                }
                $previousBoundary = $boundary;
            }
        }
        if ($latest !== null) {
            $this->collectPortfolio($counts, $owners, $latest, $previousBoundary, $advisors);
        }

        return $counts;
    }

    /**
     * @param  Counts  $counts
     * @param  array<string, int>  $owners
     * @param  Labels  $advisors
     */
    private function collectPortfolio(array &$counts, array $owners, object $entry, ?CarbonImmutable $since, array $advisors): void
    {
        $this->recordOverlap($owners, $entry, $since, CarbonImmutable::now('UTC'));
        foreach ($owners as $month => $owner) {
            $owner = isset($advisors[$owner]) ? $owner : 0;
            if ($this->includesAdvisor($owner)) {
                $counts[$owner][$month] = ($counts[$owner][$month] ?? 0) + 1;
            }
        }
    }

    /** @param array<string, int> $owners */
    private function recordOverlap(array &$owners, object $entry, ?CarbonImmutable $since, CarbonImmutable $until): void
    {
        if (! isset($entry->added_at, $entry->expires_at)) {
            return;
        }
        $from = CarbonImmutable::parse((string) $entry->added_at, 'UTC');
        if ($since !== null) {
            $from = $from->max($since);
        }
        $to = CarbonImmutable::parse((string) $entry->expires_at, 'UTC')->min($until);
        if ($entry->removed_at ?? null) {
            $to = $to->min(CarbonImmutable::parse((string) $entry->removed_at, 'UTC'));
        }
        if ($from >= $to) {
            return;
        }
        foreach ($this->months as $month => $window) {
            if ($from < $window['to'] && $to > $window['from']) {
                // Credit a lead once per month, to its last holder with actual protection in that window.
                $owners[$month] = (int) ($entry->owner_user_id ?? 0);
            }
        }
    }

    /** @return array<string, int|null> */
    private function whatsappAvailability(): array
    {
        $account = DB::table('channel_accounts')->where('tenant_id', $this->tenantId)->where('channel_type', 'WHATSAPP')->min('created_at');
        $lead = DB::table('leads')->where('tenant_id', $this->tenantId)->where('source_channel', 'WHATSAPP')->min('created_at');
        $observed = array_filter([$account, $lead], fn ($value) => $value !== null);
        $first = $observed === [] ? null : CarbonImmutable::parse((string) min($observed), 'UTC');

        $values = [];
        foreach ($this->months as $month => $window) {
            $values[$month] = $first !== null && $first < $window['to'] ? 0 : null;
        }

        return $values;
    }

    private function month(string $timestamp): string
    {
        return CarbonImmutable::parse($timestamp, 'UTC')->setTimezone(self::TIMEZONE)->format('Y-m');
    }

    private function includesAdvisor(int $advisor): bool
    {
        return $this->unassigned ? $advisor === 0 : $this->advisorId === null || $this->advisorId === $advisor;
    }

    /**
     * @param  Counts  $counts
     * @param  Labels  $labels
     * @return Matrix
     */
    private function matrix(array $counts, array $labels, bool $available = true): array
    {
        $totals = array_fill_keys(array_keys($this->months), $available ? 0 : null);
        $rows = [];
        if ($available) {
            foreach ($labels as $id => $label) {
                if (! isset($counts[$id])) {
                    continue;
                }
                $values = [];
                foreach ($totals as $month => $initial) {
                    $count = $counts[$id][$month] ?? 0;
                    $values[] = $count;
                    $totals[$month] = $initial + $count;
                }
                $rows[] = $label + ['values' => $values, 'total' => array_sum($values)];
            }
        }

        return ['rows' => $rows, 'totals' => array_values($totals), 'total' => array_sum($totals)];
    }
}
