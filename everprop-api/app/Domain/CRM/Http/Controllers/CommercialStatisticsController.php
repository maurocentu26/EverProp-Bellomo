<?php

namespace App\Domain\CRM\Http\Controllers;

use App\Domain\CRM\LeadAccessPolicy;
use App\Domain\CRM\Services\CommercialStatisticsTable;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class CommercialStatisticsController
{
    /**
     * EVP-304: origins offered by the filter, in display order, with the leads.source_channel values each one covers.
     * The assistant stores the channel type (INSTAGRAM_DM) and the panel a short code (INSTAGRAM): same origin.
     */
    private const SOURCES = [
        'WHATSAPP' => ['WhatsApp', 'Redes sociales', ['WHATSAPP']],
        'INSTAGRAM' => ['Instagram', 'Redes sociales', ['INSTAGRAM', 'INSTAGRAM_DM', 'INSTAGRAM_COMMENT']],
        'FACEBOOK_MESSENGER' => ['Messenger', 'Redes sociales', ['FACEBOOK_MESSENGER']],
        'FACEBOOK' => ['Facebook', 'Redes sociales', ['FACEBOOK', 'FACEBOOK_COMMENT']],
        'WEB_FORM' => ['Formulario web', 'Web', ['WEB_FORM']],
        'WEB_CHAT' => ['Chat web', 'Web', ['WEB_CHAT']],
        'WEB_TRACKING' => ['Seguimiento web', 'Web', ['WEB_TRACKING']],
        'PORTAL' => ['Portales', null, ['PORTAL']],
        'REFERRAL' => ['Referidos', null, ['REFERRAL']],
        'WALK_IN' => ['Presencial', null, ['WALK_IN']],
        'MANUAL' => ['Carga manual', null, ['MANUAL']],
        self::OTHER_SOURCE => ['Otro', null, []],
    ];

    /** Any value outside the catalog, NULL included. */
    private const OTHER_SOURCE = 'OTHER';

    public function __construct(private readonly TenantContext $tenantContext) {}

    public function __invoke(Request $request): JsonResponse
    {
        $tenantId = $this->tenantContext->id();
        abort_unless((new LeadAccessPolicy)->statistics($request->user(), $tenantId), 403);
        $allTime = $request->boolean('all_time');
        $advisorOnlyUnassigned = $request->input('advisor') === 'unassigned';
        $input = $request->validate([
            'tenant_id' => ['prohibited'],
            'all_time' => ['nullable', 'boolean'],
            'include_table' => ['nullable', 'boolean'],
            'from' => $allTime ? ['nullable', 'date_format:Y-m-d'] : ['required', 'date_format:Y-m-d'],
            'to' => $allTime ? ['nullable', 'date_format:Y-m-d'] : ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'advisor' => ['nullable', Rule::when($advisorOnlyUnassigned, ['in:unassigned'], ['uuid'])],
            'project_id' => ['nullable', 'uuid'],
            'project_ids' => ['sometimes', 'array', 'list', 'max:50'],
            'project_ids.*' => ['required', 'uuid'],
            'without_project' => ['nullable', 'boolean'],
            'stage' => ['nullable', 'string', 'max:40'],
            'source_channels' => ['sometimes', 'array', 'list', 'max:'.count(self::SOURCES)],
            'source_channels.*' => ['required', 'string', Rule::in(array_keys(self::SOURCES))],
        ]);

        $advisorId = null;
        if (! $advisorOnlyUnassigned && ! empty($input['advisor'])) {
            $resolvedAdvisor = DB::table('users')->where('tenant_id', $tenantId)->where('public_id', $input['advisor'])->value('id');
            abort_if($resolvedAdvisor === null, 404);
            $advisorId = (int) $resolvedAdvisor;
        }
        $projectUuids = $input['project_ids'] ?? [];
        if (! empty($input['project_id'])) {
            $projectUuids[] = $input['project_id'];
        }
        $projectUuids = array_unique(array_map('strtolower', $projectUuids));
        if (count($projectUuids) > 50) {
            throw ValidationException::withMessages(['project_ids' => 'Se pueden seleccionar hasta 50 proyectos.']);
        }
        $projects = DB::table('projects')->where('tenant_id', $tenantId)->whereNull('deleted_at')->orderBy('name')->get(['id', 'public_id', 'name']);
        $projectIds = $projects->filter(fn ($project) => in_array(strtolower($project->public_id), $projectUuids, true))->pluck('id')->all();
        abort_if(count($projectIds) !== count($projectUuids), 404);
        $withoutProject = $request->boolean('without_project');
        $projectFilter = $projectIds !== [] || $withoutProject;
        $stages = DB::table('pipeline_stages')->where('tenant_id', $tenantId)->orderBy('position')->get(['id', 'code', 'name', 'category']);
        $stageId = null;
        if (! empty($input['stage'])) {
            $matchedStage = $stages->firstWhere('code', $input['stage']);
            abort_if($matchedStage === null, 404);
            $stageId = (int) $matchedStage->id;
        }
        $sources = $input['source_channels'] ?? [];
        $filterSources = fn (Builder $query, string $alias): Builder => $query->where(function (Builder $matches) use ($sources, $alias): void {
            $matches->whereIn($alias.'.source_channel', array_merge(...array_map(fn (string $source): array => self::SOURCES[$source][2], $sources)));
            if (in_array(self::OTHER_SOURCE, $sources, true)) {
                $matches->orWhereNotIn($alias.'.source_channel', array_merge(...array_column(self::SOURCES, 2)))->orWhereNull($alias.'.source_channel');
            }
        });
        $portfolioAvailable = Schema::hasColumn('leads', 'in_portfolio');
        $projectProperties = DB::table('lead_properties as lp')
            ->join('properties as p', fn ($j) => $j->on('p.id', '=', 'lp.property_id')->on('p.tenant_id', '=', 'lp.tenant_id'))
            ->join('projects as pp', fn ($j) => $j->on('pp.id', '=', 'p.project_id')->on('pp.tenant_id', '=', 'p.tenant_id'))
            ->where('lp.tenant_id', $tenantId)->where('lp.status', '<>', 'DISCARDED')->whereNull('pp.deleted_at')->selectRaw('1');
        $projectInterests = $projectFilter && Schema::hasTable('lead_interests')
            ? DB::table('lead_interests as li')
                ->join('projects as ip', fn ($j) => $j->on('ip.id', '=', 'li.project_id')->on('ip.tenant_id', '=', 'li.tenant_id'))
                ->where('li.tenant_id', $tenantId)->where('li.status', '<>', 'DISCARDED')
                ->whereNull('li.deleted_at')->whereNull('ip.deleted_at')->selectRaw('1')
            : null;
        $filterProjects = function (Builder $query, string $alias) use ($projectIds, $withoutProject, $projectProperties, $projectInterests): Builder {
            $properties = (clone $projectProperties)->whereColumn('lp.lead_id', $alias.'.id');
            $interests = $projectInterests === null ? null : (clone $projectInterests)->whereColumn('li.lead_id', $alias.'.id');

            return $query->where(function (Builder $matches) use ($projectIds, $withoutProject, $properties, $interests): void {
                if ($projectIds !== []) {
                    $matches->whereExists((clone $properties)->whereIn('p.project_id', $projectIds));
                    if ($interests !== null) {
                        $matches->orWhereExists((clone $interests)->whereIn('li.project_id', $projectIds));
                    }
                }
                if ($withoutProject) {
                    $matches->orWhere(function (Builder $unlinked) use ($properties, $interests): void {
                        $unlinked->whereNotExists($properties);
                        if ($interests !== null) {
                            $unlinked->whereNotExists($interests);
                        }
                    });
                }
            });
        };

        $attributedLeads = DB::table('leads as l')
            ->join('pipeline_stages as s', fn ($j) => $j->on('s.id', '=', 'l.stage_id')->on('s.tenant_id', '=', 'l.tenant_id'))
            ->where('l.tenant_id', $tenantId)
            ->whereNull('l.deleted_at')
            ->when($stageId !== null, fn ($q) => $q->where('l.stage_id', $stageId))
            ->when($projectFilter, fn ($q) => $filterProjects($q, 'l'))
            ->when($sources !== [], fn ($q) => $filterSources($q, 'l'));

        $baseLeads = (clone $attributedLeads)
            ->when($advisorId !== null, fn ($q) => $q->where('l.assigned_user_id', $advisorId))
            ->when($advisorOnlyUnassigned, fn ($q) => $q->whereNull('l.assigned_user_id'));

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
        $empty = array_fill_keys(['leads', 'active', 'won', 'lost', 'in_portfolio', 'attended', 'period_won', 'undated_won', 'conversations', 'answered', 'resolved', 'response_seconds', 'resolution_seconds', 'simulated_leads'], 0);
        $rows = [];
        $advisorLabels = [0 => ['id' => null, 'name' => 'Sin asignar']];
        $rows[0] = $advisorLabels[0] + $empty;
        /** @var array<int, array{id: string|null, name: string, total_leads: int, active: int, active_contacted: int, won: int, lost: int}> $advisorCurrent */
        $advisorCurrent = [];
        $advisorCurrent[0] = ['id' => null, 'name' => 'Sin asignar', 'total_leads' => 0, 'active' => 0, 'active_contacted' => 0, 'won' => 0, 'lost' => 0];
        foreach ($users as $user) {
            $userId = (int) $user->id;
            $advisorLabels[$userId] = ['id' => (string) $user->public_id, 'name' => (string) $user->display_name];
            $rows[$userId] = $advisorLabels[$userId] + $empty;
            $advisorCurrent[$userId] = ['id' => (string) $user->public_id, 'name' => (string) $user->display_name, 'total_leads' => 0, 'active' => 0, 'active_contacted' => 0, 'won' => 0, 'lost' => 0];
        }

        $followed = DB::table('lead_follow_ups')->where('tenant_id', $tenantId)->whereColumn('lead_id', 'l.id')->where('type', '<>', 'note');
        $leads = (clone $baseLeads)
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('l.created_at', '>=', $from)->where('l.created_at', '<', $to))
                ->orWhere(fn ($q) => $q->where('l.won_at', '>=', $from)->where('l.won_at', '<', $to))
                ->orWhere(fn ($q) => $q->where('s.code', 'WON')->whereNull('l.won_at')))
            ->select(['l.assigned_user_id', 'l.created_at', 'l.won_at', 'l.source_kind', 's.code'])
            ->when($portfolioAvailable, fn ($q) => $q->addSelect('l.in_portfolio'))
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
                $rows[$key]['in_portfolio'] += $portfolioAvailable && (bool) $lead->in_portfolio ? 1 : 0;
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

        // Conversations are not leads: project, stage and origin apply through a lead of the same contact (same lead for all),
        // the advisor through the conversation's own assignee, and all_time drops the window like it does for leads.
        $responses = DB::table('messages')->where('tenant_id', $tenantId)->where('direction', 'OUTBOUND')->where('sender_type', 'USER')
            ->whereIn('delivery_status', ['SENT', 'DELIVERED', 'READ'])->whereRaw('COALESCE(sent_at, delivered_at, read_at, occurred_at) >= c.first_inbound_at')
            ->selectRaw('MIN(COALESCE(sent_at, delivered_at, read_at, occurred_at))');
        $conversations = DB::table('conversations as c')->where('c.tenant_id', $tenantId)
            ->when(! $allTime, fn ($q) => $q->where('c.first_inbound_at', '>=', $from)->where('c.first_inbound_at', '<', $to))
            ->when($advisorId !== null, fn ($q) => $q->where('c.assigned_user_id', $advisorId))
            ->when($advisorOnlyUnassigned, fn ($q) => $q->whereNull('c.assigned_user_id'))
            ->when($projectFilter || $stageId !== null || $sources !== [], fn ($q) => $q->whereExists(DB::table('leads as cl')->where('cl.tenant_id', $tenantId)
                ->whereNull('cl.deleted_at')->whereColumn('cl.contact_id', 'c.contact_id')
                ->when($stageId !== null, fn ($q) => $q->where('cl.stage_id', $stageId))
                ->when($projectFilter, fn ($q) => $filterProjects($q, 'cl'))
                ->when($sources !== [], fn ($q) => $filterSources($q, 'cl'))
                ->selectRaw('1')))
            ->select(['c.assigned_user_id', 'c.first_inbound_at', 'c.closed_at', 'c.status'])
            ->selectSub($responses->whereColumn('conversation_id', 'c.id'), 'first_response');
        foreach ($conversations->cursor() as $conversation) {
            $key = isset($rows[$conversation->assigned_user_id ?? 0]) ? ($conversation->assigned_user_id ?? 0) : 0;
            $rows[$key]['conversations']++;
            if ($conversation->first_response !== null) {
                $rows[$key]['answered']++;
                $rows[$key]['response_seconds'] += CarbonImmutable::parse($conversation->first_inbound_at)->diffInSeconds(CarbonImmutable::parse($conversation->first_response));
            }
            if ($conversation->status === 'RESOLVED' && $conversation->closed_at !== null && $conversation->closed_at >= $conversation->first_inbound_at) {
                $rows[$key]['resolved']++;
                $rows[$key]['resolution_seconds'] += CarbonImmutable::parse($conversation->first_inbound_at)->diffInSeconds(CarbonImmutable::parse($conversation->closed_at));
            }
        }

        $followedCurrent = DB::table('lead_follow_ups')
            ->where('tenant_id', $tenantId)
            ->whereColumn('lead_id', 'l.id')
            ->where('type', '<>', 'note');
        $currentGroups = (clone $baseLeads)
            ->select(['l.assigned_user_id', 's.code as stage_code', 's.category as stage_category'])
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN EXISTS ('.$followedCurrent->selectRaw('1')->toSql().') THEN 1 ELSE 0 END) as attended_count', $followedCurrent->getBindings())
            ->groupBy(['l.assigned_user_id', 's.code', 's.category'])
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
            if ($group->stage_category === 'WON') {
                $advisorCurrent[$userKey]['won'] += $count;
                $currentTotal['won'] += $count;
            } elseif ($group->stage_category === 'LOST') {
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
            if ($row['leads'] + $row['period_won'] + $row['undated_won'] + $row['conversations'] === 0) {
                continue;
            }
            foreach ($total as $field => $value) {
                $total[$field] += $row[$field];
            }
            $row['current_active'] = $advisorCurrent[$userKey]['active'];
            $visible[] = $this->metrics($row, $portfolioAvailable);
        }

        $currentByAdvisor = [];
        foreach ($advisorCurrent as $item) {
            if ($item['total_leads'] > 0) {
                $currentByAdvisor[] = $item;
            }
        }

        $data = [
            'total' => $this->metrics($total, $portfolioAvailable),
            'advisors' => $visible,
            'series' => array_values($series),
            'has_simulated_data' => DB::table('leads')->where('tenant_id', $tenantId)->where('source_kind', 'EVP52_SIMULATION_V1')->exists(),
            'advisor_options' => $users->map(fn ($u) => ['id' => $u->public_id, 'name' => $u->display_name])->values(),
            'project_options' => $projects->map(fn ($p) => ['id' => $p->public_id, 'name' => $p->name])->values(),
            'stage_options' => $stages->map(fn ($s) => ['code' => $s->code, 'name' => $s->name, 'category' => $s->category])->values(),
            'source_options' => $this->sourceOptions($tenantId),
            'current' => $currentTotal + [
                'by_stage' => array_values($stageCounts),
                'by_advisor' => $currentByAdvisor,
            ],
            'all_time' => $allTime,
            'from' => $fromLabel,
            'to' => $toLabel,
            'timezone' => 'America/Argentina/Buenos_Aires',
        ];
        if ($request->boolean('include_table')) {
            $tableFrom = $allTime ? $toDate->subDay()->startOfMonth()->subMonths(11) : $fromDate;
            $data['table'] = (new CommercialStatisticsTable($tenantId, $tableFrom, $toDate, $advisorId, $advisorOnlyUnassigned))
                ->build($attributedLeads, $baseLeads, $advisorLabels, $stageId !== null || $projectFilter || $sources !== []);
        }

        return response()->json(['data' => $data]);
    }

    /**
     * Origins that have leads in the tenant, whatever the other filters are.
     *
     * @return list<array{code: string, name: string, group: string|null}>
     */
    private function sourceOptions(int $tenantId): array
    {
        $used = DB::table('leads')->where('tenant_id', $tenantId)->whereNull('deleted_at')->distinct()->pluck('source_channel')
            ->map(fn (?string $channel): string => strtoupper((string) $channel))->all();
        $options = [];
        foreach (self::SOURCES as $code => [$name, $group, $channels]) {
            $matches = $code === self::OTHER_SOURCE ? array_diff($used, array_merge(...array_column(self::SOURCES, 2))) : array_intersect($used, $channels);
            if ($matches !== []) {
                $options[] = ['code' => $code, 'name' => $name, 'group' => $group];
            }
        }

        return $options;
    }

    /** @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function metrics(array $row, bool $portfolioAvailable): array
    {
        if (! $portfolioAvailable) {
            $row['in_portfolio'] = null;
        }
        $row['conversion'] = $row['leads'] ? round(100 * $row['won'] / $row['leads'], 2) : null;
        $row['close_rate'] = $row['won'] + $row['lost'] ? round(100 * $row['won'] / ($row['won'] + $row['lost']), 2) : null;
        $row['response_minutes'] = $row['answered'] ? round($row['response_seconds'] / $row['answered'] / 60, 2) : null;
        $row['resolution_minutes'] = $row['resolved'] ? round($row['resolution_seconds'] / $row['resolved'] / 60, 2) : null;
        unset($row['response_seconds'], $row['resolution_seconds']);

        return $row;
    }
}
