<?php

namespace App\Domain\CRM\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class CommercialStatisticsClosings
{
    /** @param list<int>|null $projectIds Null means no project filter. */
    public function __construct(
        private readonly int $tenantId,
        private readonly ?int $advisorId,
        private readonly bool $unassigned,
        private readonly ?array $projectIds,
        private readonly bool $withoutProject,
    ) {}

    public function query(Builder $stageLeads, Builder $projectLeads): Builder
    {
        $converted = DB::table('lead_properties as cp')
            ->join('properties as unit', fn ($join) => $join->on('unit.tenant_id', '=', 'cp.tenant_id')->on('unit.id', '=', 'cp.property_id'))
            ->where('cp.tenant_id', $this->tenantId)
            ->whereColumn('cp.lead_id', 'l.id')
            ->where('cp.status', 'CONVERTED');
        $matchingUnits = clone $converted;
        $won = (clone $stageLeads)->where('s.category', 'WON')->whereNotNull('l.won_at')
            ->select(['l.id', 'l.assigned_user_id', 'l.won_at']);
        $projectIds = $this->projectIds;
        if ($projectIds !== null) {
            $matchingUnits->where(function (Builder $matches) use ($projectIds): void {
                $matches->whereIn('unit.project_id', $projectIds);
                if ($this->withoutProject) {
                    $matches->orWhereNull('unit.project_id');
                }
            });
            $won->where(fn (Builder $matches) => $matches
                ->whereExists((clone $matchingUnits)->selectRaw('1'))
                ->orWhere(fn (Builder $fallback) => $fallback->whereNotExists((clone $converted)->selectRaw('1'))
                    ->whereIn('l.id', (clone $projectLeads)->select('l.id'))));
        }
        // NULL means no matching unit and 0 means a converted unit without a project.
        // Prefer a matching named project when the closing also includes a unit without one.
        $won->selectSub($matchingUnits->selectRaw('CASE WHEN COUNT(*) = 0 THEN NULL WHEN COUNT(DISTINCT unit.project_id) > 1 THEN -1 ELSE COALESCE(MIN(unit.project_id), 0) END'), 'sold_project');

        $portfolioAvailable = Schema::hasTable('lead_portfolios');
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

        $closingAdvisor = $portfolioAvailable ? 'COALESCE(holder.id, l.assigned_user_id)' : 'l.assigned_user_id';

        return DB::query()->fromSub($won, 'l')->select(['l.id', 'l.won_at', 'l.sold_project'])
            ->when($portfolioAvailable, fn (Builder $query) => $query->leftJoin('users as holder',
                fn ($join) => $join->on('holder.id', '=', 'l.holder_at_won')->where('holder.tenant_id', $this->tenantId)))
            ->selectRaw($closingAdvisor.' as advisor_id')
            ->when($this->advisorId !== null, fn (Builder $query) => $query->whereRaw($closingAdvisor.' = ?', [$this->advisorId]))
            ->when($this->unassigned, fn (Builder $query) => $query->whereRaw($closingAdvisor.' IS NULL'));
    }
}
