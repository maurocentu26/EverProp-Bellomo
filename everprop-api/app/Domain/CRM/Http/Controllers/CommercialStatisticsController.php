<?php

namespace App\Domain\CRM\Http\Controllers;

use App\Domain\CRM\LeadAccessPolicy;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class CommercialStatisticsController
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    public function __invoke(Request $request): JsonResponse
    {
        $tenantId = $this->tenantContext->id();
        abort_unless((new LeadAccessPolicy)->statistics($request->user(), $tenantId), 403);
        $input = $request->validate([
            'tenant_id' => ['prohibited'], 'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'], 'advisor' => ['nullable', 'uuid'], 'project_id' => ['nullable', 'uuid'],
        ]);
        $from = CarbonImmutable::parse($input['from'], 'America/Argentina/Buenos_Aires')->startOfDay();
        $to = CarbonImmutable::parse($input['to'], 'America/Argentina/Buenos_Aires')->addDay()->startOfDay();
        if ($from->diffInDays($to) > 366) {
            throw ValidationException::withMessages(['to' => 'El período máximo es de 366 días.']);
        }
        $series = [];
        for ($day = $from; $day < $to; $day = $day->addDay()) {
            $series[$day->toDateString()] = ['date' => $day->toDateString(), 'leads' => 0, 'period_won' => 0];
        }
        $from = $from->utc()->format('Y-m-d H:i:s');
        $to = $to->utc()->format('Y-m-d H:i:s');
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
        $portfolioAvailable = Schema::hasColumn('leads', 'in_portfolio');
        $interestsAvailable = $projectId !== null && Schema::hasTable('lead_interests');
        $users = DB::table('users')->where('tenant_id', $tenantId)->orderBy('display_name')->get(['id', 'public_id', 'display_name', 'deleted_at']);
        foreach ($users as $user) {
            if ($user->deleted_at !== null) {
                $user->display_name .= ' (dado de baja)';
            }
        }
        $empty = array_fill_keys(['leads', 'active', 'won', 'lost', 'in_portfolio', 'attended', 'period_won', 'undated_won', 'conversations', 'answered', 'resolved', 'response_seconds', 'resolution_seconds', 'simulated_leads'], 0);
        $rows = [];
        $rows[0] = ['id' => null, 'name' => 'Sin asignar'] + $empty;
        foreach ($users as $user) {
            $rows[$user->id] = ['id' => $user->public_id, 'name' => $user->display_name] + $empty;
        }
        $followed = DB::table('lead_follow_ups')->where('tenant_id', $tenantId)->whereColumn('lead_id', 'l.id')->where('type', '<>', 'note');
        $projectLeads = DB::table('lead_properties as lp')->join('properties as p', fn ($j) => $j->on('p.id', '=', 'lp.property_id')->on('p.tenant_id', '=', 'lp.tenant_id'))
            ->where('lp.tenant_id', $tenantId)->where('p.project_id', $projectId);
        $projectInterests = DB::table('lead_interests as li')->where('li.tenant_id', $tenantId)->where('li.project_id', $projectId)->whereNull('li.deleted_at');
        $leads = DB::table('leads as l')->join('pipeline_stages as s', fn ($j) => $j->on('s.id', '=', 'l.stage_id')->on('s.tenant_id', '=', 'l.tenant_id'))
            ->where('l.tenant_id', $tenantId)->whereNull('l.deleted_at')
            ->when($advisorId, fn ($q) => $q->where('l.assigned_user_id', $advisorId))
            ->when($projectId, fn ($q) => $q->where(fn ($q) => $q
                ->whereExists((clone $projectLeads)->whereColumn('lp.lead_id', 'l.id')->selectRaw('1'))
                ->when($interestsAvailable, fn ($q) => $q->orWhereExists((clone $projectInterests)->whereColumn('li.lead_id', 'l.id')->selectRaw('1')))))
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
                $series[$date]['leads']++;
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
                    $series[$date]['period_won']++;
                }
                $rows[$key]['period_won'] += $lead->won_at !== null && $lead->won_at >= $from && $lead->won_at < $to ? 1 : 0;
            }
        }
        $responses = DB::table('messages')->where('tenant_id', $tenantId)->where('direction', 'OUTBOUND')->where('sender_type', 'USER')
            ->whereIn('delivery_status', ['SENT', 'DELIVERED', 'READ'])->whereRaw('COALESCE(sent_at, delivered_at, read_at, occurred_at) >= c.first_inbound_at')
            ->selectRaw('MIN(COALESCE(sent_at, delivered_at, read_at, occurred_at))');
        $conversations = DB::table('conversations as c')->where('c.tenant_id', $tenantId)
            ->where('c.first_inbound_at', '>=', $from)->where('c.first_inbound_at', '<', $to)
            ->when($advisorId, fn ($q) => $q->where('c.assigned_user_id', $advisorId))
            ->when($projectId, fn ($q) => $q->whereExists(DB::table('leads as cl')->where('cl.tenant_id', $tenantId)
                ->whereNull('cl.deleted_at')->whereColumn('cl.contact_id', 'c.contact_id')
                ->where(fn ($q) => $q->whereExists((clone $projectLeads)->whereColumn('lp.lead_id', 'cl.id')->selectRaw('1'))
                    ->when($interestsAvailable, fn ($q) => $q->orWhereExists((clone $projectInterests)->whereColumn('li.lead_id', 'cl.id')->selectRaw('1'))))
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
        $total = $empty;
        $visible = [];
        foreach ($rows as $row) {
            if ($row['leads'] + $row['period_won'] + $row['undated_won'] + $row['conversations'] === 0) {
                continue;
            }
            foreach ($total as $field => $value) {
                $total[$field] += $row[$field];
            }
            $visible[] = $this->metrics($row, $portfolioAvailable);
        }

        return response()->json(['data' => ['total' => $this->metrics($total, $portfolioAvailable), 'advisors' => $visible, 'series' => array_values($series),
            'has_simulated_data' => DB::table('leads')->where('tenant_id', $tenantId)->where('source_kind', 'EVP52_SIMULATION_V1')->exists(),
            'advisor_options' => $users->map(fn ($u) => ['id' => $u->public_id, 'name' => $u->display_name]),
            'project_options' => $projects->map(fn ($p) => ['id' => $p->public_id, 'name' => $p->name]),
            'from' => $input['from'], 'to' => $input['to'], 'timezone' => 'America/Argentina/Buenos_Aires']]);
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
