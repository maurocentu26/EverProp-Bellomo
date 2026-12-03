<?php

namespace App\Domain\CRM\Http\Controllers;

use App\Domain\CRM\LeadAccessPolicy;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CommercialStatisticsController
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    public function __invoke(Request $request): JsonResponse
    {
        $tenantId = $this->tenantContext->id();
        abort_unless((new LeadAccessPolicy)->statistics($request->user(), $tenantId), 403);
        $allTime = $request->boolean('all_time');
        $input = $request->validate([
            'tenant_id' => ['prohibited'],
            'all_time' => ['nullable', 'boolean'],
            'from' => $allTime ? ['nullable', 'date_format:Y-m-d'] : ['required', 'date_format:Y-m-d'],
            'to' => $allTime ? ['nullable', 'date_format:Y-m-d'] : ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'advisor' => ['nullable', 'uuid'],
            'project_id' => ['nullable', 'uuid'],
            'stage' => ['nullable', 'string', 'max:40'],
        ]);

        $advisorId = null;
        if (! empty($input['advisor'])) {
            $advisorId = DB::table('users')->where('tenant_id', $tenantId)->where('public_id', $input['advisor'])->value('id');
            abort_if($advisorId === null, 404);
        }
        $projectId = null;
        if (! empty($input['project_id'])) {
            $projectId = DB::table('projects')->where('tenant_id', $tenantId)->whereNull('deleted_at')->where('public_id', $input['project_id'])->value('id');
            abort_if($projectId === null, 404);
        }
        $projects = DB::table('projects')->where('tenant_id', $tenantId)->whereNull('deleted_at')->orderBy('name')->get(['public_id', 'name']);
        $stages = DB::table('pipeline_stages')->where('tenant_id', $tenantId)->orderBy('position')->get(['id', 'code', 'name', 'category']);
        $stageId = null;
        if (! empty($input['stage'])) {
            $matchedStage = $stages->firstWhere('code', $input['stage']);
            abort_if($matchedStage === null, 404);
            $stageId = (int) $matchedStage->id;
        }

        $baseLeads = DB::table('leads as l')
            ->join('pipeline_stages as s', fn ($j) => $j->on('s.id', '=', 'l.stage_id')->on('s.tenant_id', '=', 'l.tenant_id'))
            ->where('l.tenant_id', $tenantId)
            ->whereNull('l.deleted_at')
            ->when($advisorId !== null, fn ($q) => $q->where('l.assigned_user_id', $advisorId))
            ->when($stageId !== null, fn ($q) => $q->where('l.stage_id', $stageId))
            ->when($projectId !== null, fn ($q) => $q->whereExists(
                DB::table('lead_properties as lp')
                    ->join('properties as p', fn ($j) => $j->on('p.id', '=', 'lp.property_id')->on('p.tenant_id', '=', 'lp.tenant_id'))
                    ->where('lp.tenant_id', $tenantId)
                    ->where('p.project_id', $projectId)
                    ->whereColumn('lp.lead_id', 'l.id')
                    ->selectRaw('1')
            ));

        if (! $allTime) {
            $fromDate = CarbonImmutable::parse((string) $input['from'], 'America/Argentina/Buenos_Aires')->startOfDay();
            $toDate = CarbonImmutable::parse((string) $input['to'], 'America/Argentina/Buenos_Aires')->addDay()->startOfDay();
            if ($fromDate->diffInDays($toDate) > 366) {
                throw ValidationException::withMessages(['to' => 'El período máximo es de 366 días.']);
            }
            $fromLabel = (string) $input['from'];
            $toLabel = (string) $input['to'];
            $seriesStart = $fromDate;
        } else {
            $today = CarbonImmutable::now('America/Argentina/Buenos_Aires')->startOfDay();
            $bounds = (clone $baseLeads)
                ->selectRaw('MIN(l.created_at) as min_created, MIN(l.won_at) as min_won, MAX(l.created_at) as max_created, MAX(l.won_at) as max_won')
                ->first();
            $minCandidates = $bounds === null ? [] : array_filter([$bounds->min_created ?? null, $bounds->min_won ?? null], fn ($v): bool => $v !== null);
            $maxCandidates = $bounds === null ? [] : array_filter([$bounds->max_created ?? null, $bounds->max_won ?? null], fn ($v): bool => $v !== null);
            $fromDate = null;
            foreach ($minCandidates as $raw) {
                $day = CarbonImmutable::parse((string) $raw, 'UTC')->setTimezone('America/Argentina/Buenos_Aires')->startOfDay();
                $fromDate = $fromDate === null || $day->lt($fromDate) ? $day : $fromDate;
            }
            $fromDate ??= $today;
            $lastDay = $today;
            foreach ($maxCandidates as $raw) {
                $day = CarbonImmutable::parse((string) $raw, 'UTC')->setTimezone('America/Argentina/Buenos_Aires')->startOfDay();
                if ($day->gt($lastDay)) {
                    $lastDay = $day;
                }
            }
            $toDate = $lastDay->addDay();
            $fromLabel = $fromDate->toDateString();
            $toLabel = $lastDay->toDateString();
            // ponytail: cap all-time daily series to 5 years; move to SQL monthly aggregation if history exceeds 5 years.
            $seriesStart = $fromDate->diffInDays($toDate) > 1826 ? $toDate->subDays(1826) : $fromDate;
        }

        $series = [];
        for ($day = $seriesStart; $day < $toDate; $day = $day->addDay()) {
            $series[$day->toDateString()] = ['date' => $day->toDateString(), 'leads' => 0, 'period_won' => 0];
        }
        $from = $fromDate->utc()->format('Y-m-d H:i:s');
        $to = $toDate->utc()->format('Y-m-d H:i:s');

        $users = DB::table('users')->where('tenant_id', $tenantId)->orderBy('display_name')->get(['id', 'public_id', 'display_name', 'deleted_at']);
        foreach ($users as $user) {
            if ($user->deleted_at !== null) {
                $user->display_name .= ' (dado de baja)';
            }
        }
        $empty = array_fill_keys(['leads', 'active', 'won', 'lost', 'attended', 'period_won', 'undated_won', 'simulated_leads'], 0);
        $rows = [];
        $rows[0] = ['id' => null, 'name' => 'Sin asignar'] + $empty;
        /** @var array<int, array{id: string|null, name: string, total_leads: int, active: int, active_contacted: int, won: int, lost: int}> $advisorCurrent */
        $advisorCurrent = [];
        $advisorCurrent[0] = ['id' => null, 'name' => 'Sin asignar', 'total_leads' => 0, 'active' => 0, 'active_contacted' => 0, 'won' => 0, 'lost' => 0];
        foreach ($users as $user) {
            $userId = (int) $user->id;
            $rows[$userId] = ['id' => $user->public_id, 'name' => $user->display_name] + $empty;
            $advisorCurrent[$userId] = ['id' => (string) $user->public_id, 'name' => (string) $user->display_name, 'total_leads' => 0, 'active' => 0, 'active_contacted' => 0, 'won' => 0, 'lost' => 0];
        }

        $followed = DB::table('lead_follow_ups')->where('tenant_id', $tenantId)->whereColumn('lead_id', 'l.id')->where('type', '<>', 'note');
        $leads = (clone $baseLeads)
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('l.created_at', '>=', $from)->where('l.created_at', '<', $to))
                ->orWhere(fn ($q) => $q->where('l.won_at', '>=', $from)->where('l.won_at', '<', $to))
                ->orWhere(fn ($q) => $q->where('s.code', 'WON')->whereNull('l.won_at')))
            ->select(['l.assigned_user_id', 'l.created_at', 'l.won_at', 'l.source_kind', 's.code'])
            ->selectRaw('EXISTS ('.$followed->selectRaw('1')->toSql().') as attended', $followed->getBindings());

        // Stream the cohort: no pagination truncation or full message/lead collections in memory.
        foreach ($leads->cursor() as $lead) {
            $key = isset($rows[$lead->assigned_user_id ?? 0]) ? ($lead->assigned_user_id ?? 0) : 0;
            if ($lead->created_at >= $from && $lead->created_at < $to) {
                $rows[$key]['leads']++;
                $rows[$key]['simulated_leads'] += $lead->source_kind === 'EVP52_SIMULATION_V1' ? 1 : 0;
                $date = CarbonImmutable::parse($lead->created_at, 'UTC')->setTimezone('America/Argentina/Buenos_Aires')->toDateString();
                if (isset($series[$date])) {
                    $series[$date]['leads']++;
                }
                $rows[$key][match ($lead->code) {
                    'WON' => 'won', 'LOST' => 'lost', default => 'active'
                }]++;
                $rows[$key]['attended'] += (int) $lead->attended;
            }
            if ($lead->code === 'WON') {
                $rows[$key]['undated_won'] += $lead->won_at === null ? 1 : 0;
                if ($lead->won_at !== null && $lead->won_at >= $from && $lead->won_at < $to) {
                    $date = CarbonImmutable::parse($lead->won_at, 'UTC')->setTimezone('America/Argentina/Buenos_Aires')->toDateString();
                    if (isset($series[$date])) {
                        $series[$date]['period_won']++;
                    }
                    $rows[$key]['period_won']++;
                }
            }
        }

        $followedCurrent = DB::table('lead_follow_ups')
            ->where('tenant_id', $tenantId)
            ->whereColumn('lead_id', 'l.id')
            ->where('type', '<>', 'note');
        $currentGroups = (clone $baseLeads)
            ->select(['l.assigned_user_id', 's.code as stage_code'])
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN EXISTS ('.$followedCurrent->selectRaw('1')->toSql().') THEN 1 ELSE 0 END) as attended_count', $followedCurrent->getBindings())
            ->groupBy(['l.assigned_user_id', 's.code'])
            ->get();

        /** @var array<string, array{code: string, name: string, category: string, count: int, contacted: int}> $stageCounts */
        $stageCounts = [];
        foreach ($stages as $stageRow) {
            $stageCounts[(string) $stageRow->code] = [
                'code' => (string) $stageRow->code,
                'name' => (string) $stageRow->name,
                'category' => (string) $stageRow->category,
                'count' => 0,
                'contacted' => 0,
            ];
        }
        $currentTotal = ['total_leads' => 0, 'active' => 0, 'active_contacted' => 0, 'won' => 0, 'lost' => 0];
        foreach ($currentGroups as $group) {
            $count = (int) $group->total;
            $contacted = (int) $group->attended_count;
            $code = (string) $group->stage_code;
            if (isset($stageCounts[$code])) {
                $stageCounts[$code]['count'] += $count;
                $stageCounts[$code]['contacted'] += $contacted;
            }
            $userKey = $group->assigned_user_id !== null && isset($advisorCurrent[(int) $group->assigned_user_id]) ? (int) $group->assigned_user_id : 0;
            $advisorCurrent[$userKey]['total_leads'] += $count;
            $currentTotal['total_leads'] += $count;
            if ($code === 'WON') {
                $advisorCurrent[$userKey]['won'] += $count;
                $currentTotal['won'] += $count;
            } elseif ($code === 'LOST') {
                $advisorCurrent[$userKey]['lost'] += $count;
                $currentTotal['lost'] += $count;
            } else {
                $advisorCurrent[$userKey]['active'] += $count;
                $advisorCurrent[$userKey]['active_contacted'] += $contacted;
                $currentTotal['active'] += $count;
                $currentTotal['active_contacted'] += $contacted;
            }
        }

        $total = $empty;
        $visible = [];
        foreach ($rows as $userKey => $row) {
            if ($row['leads'] + $row['period_won'] + $row['undated_won'] === 0) {
                continue;
            }
            foreach ($total as $field => $value) {
                $total[$field] += $row[$field];
            }
            $row['current_active'] = $advisorCurrent[$userKey]['active'];
            $visible[] = $this->metrics($row);
        }

        $currentByAdvisor = [];
        foreach ($advisorCurrent as $item) {
            if ($item['total_leads'] > 0) {
                $currentByAdvisor[] = $item;
            }
        }

        return response()->json(['data' => [
            'total' => $this->metrics($total),
            'advisors' => $visible,
            'series' => array_values($series),
            'has_simulated_data' => DB::table('leads')->where('tenant_id', $tenantId)->where('source_kind', 'EVP52_SIMULATION_V1')->exists(),
            'advisor_options' => $users->map(fn ($u) => ['id' => $u->public_id, 'name' => $u->display_name])->values(),
            'project_options' => $projects->map(fn ($p) => ['id' => $p->public_id, 'name' => $p->name])->values(),
            'stage_options' => $stages->map(fn ($s) => ['code' => $s->code, 'name' => $s->name, 'category' => $s->category])->values(),
            'current' => $currentTotal + [
                'by_stage' => array_values($stageCounts),
                'by_advisor' => $currentByAdvisor,
            ],
            'all_time' => $allTime,
            'from' => $fromLabel,
            'to' => $toLabel,
            'timezone' => 'America/Argentina/Buenos_Aires',
        ]]);
    }

    /** @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function metrics(array $row): array
    {
        $row['conversion'] = $row['leads'] ? round(100 * $row['won'] / $row['leads'], 2) : null;
        $row['close_rate'] = $row['won'] + $row['lost'] ? round(100 * $row['won'] / ($row['won'] + $row['lost']), 2) : null;

        return $row;
    }
}
