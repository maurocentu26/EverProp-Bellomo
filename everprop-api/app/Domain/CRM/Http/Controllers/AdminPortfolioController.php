<?php

namespace App\Domain\CRM\Http\Controllers;

use App\Domain\CRM\LeadAccessPolicy;
use App\Domain\CRM\Services\LeadPortfolio;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class AdminPortfolioController extends Controller
{
    public function __construct(private readonly TenantContext $context, private readonly LeadPortfolio $portfolio) {}

    private function actor(Request $request, bool $write = false): User
    {
        $user = $request->user();
        $allowed = ['TENANT_ADMIN', 'SALES_MANAGER', 'SALES_ADVISOR', 'READ_ONLY'];
        if (! $user instanceof User || ! (new LeadAccessPolicy)->viewAny($user, $this->context->id()) || ! in_array($user->role()->value, $allowed, true) || ($write && $user->role()->value === 'READ_ONLY')) {
            abort(response()->json(['error' => ['code' => 'FORBIDDEN', 'message' => 'No tenés permiso para esta acción.']], 403));
        }

        return $user;
    }

    private function lead(Request $request, string $uuid, bool $write = false, bool $lock = false): object
    {
        $actor = $this->actor($request, $write);
        $query = DB::table('leads')->where('tenant_id', $this->context->id())->where('public_id', $uuid)->whereNull('deleted_at');
        if ($lock) {
            $query->lockForUpdate();
        }
        $lead = $query->first();
        if (! $lead) {
            abort(404);
        }
        if (! (new LeadAccessPolicy)->view($actor, $this->context->id(), $lead)) {
            abort(response()->json(['error' => ['code' => 'FORBIDDEN', 'message' => 'Este cliente pertenece a otro asesor.']], 403));
        }

        return $lead;
    }

    public function show(Request $request, string $lead): JsonResponse
    {
        $row = $this->lead($request, $lead);
        $tenant = $this->context->id();
        $this->portfolio->logExpired($tenant, (int) $row->id);
        $entry = $this->portfolio->entry($tenant, (int) $row->id);
        $eligibility = $this->portfolio->eligibility($tenant, $row, $request->user());
        $writable = $request->user()->role()->value !== 'READ_ONLY';

        return response()->json(['data' => ['entry' => $entry, 'eligibility' => $eligibility, 'can_add' => $writable && $eligibility['eligible'], 'can_remove' => $writable && $entry !== null && $entry['status'] !== 'EXPIRED']]);
    }

    public function store(Request $request, string $lead): JsonResponse
    {
        $request->validate(['tenant_id' => 'prohibited']);
        $key = $request->header('Idempotency-Key');
        if ($key !== null && preg_match('/\A[A-Za-z0-9._:-]{8,128}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => 'Clave de reintento inválida.']);
        }

        return DB::transaction(function () use ($request, $lead, $key) {
            $row = $this->lead($request, $lead, true, true);
            $tenant = $this->context->id();
            $cacheKey = $key === null ? null : 'portfolio-add:'.$tenant.':'.$request->user()->id.':'.$row->id.':'.hash('sha256', $key);
            if ($cacheKey && ($cached = Cache::get($cacheKey))) {
                return response()->json(['data' => $cached]);
            }
            $result = $this->portfolio->add($tenant, $row, $request->user());
            if ($result['eligibility']) {
                $missing = $result['eligibility']['missing'];
                $days = $result['eligibility']['window_business_days'];
                $message = $result['eligibility']['reason'] === 'NOT_ENOUGH_FOLLOW_UPS' ? ($missing === 1 ? "Falta 1 seguimiento en los últimos {$days} días hábiles." : "Faltan {$missing} seguimientos en los últimos {$days} días hábiles.") : 'Este lead no cumple las condiciones para agregarlo a cartera.';

                return response()->json(['error' => ['code' => 'NOT_ELIGIBLE', 'message' => $message, 'eligibility' => $result['eligibility']]], 422);
            }
            // shortcut: replay cache lasts ten minutes like lead creation; this is not a financial ledger.
            if ($cacheKey) {
                DB::afterCommit(fn () => Cache::put($cacheKey, $result['entry'], now()->addMinutes(10)));
            }

            return response()->json(['data' => $result['entry']], $result['created'] ? 201 : 200);
        });
    }

    public function destroy(Request $request, string $lead): Response
    {
        $this->actor($request, true);
        $data = $request->validate(['reason' => 'nullable|string|max:500', 'tenant_id' => 'prohibited']);
        DB::transaction(function () use ($request, $lead, $data) {
            $row = $this->lead($request, $lead, true, true);
            $this->portfolio->remove($this->context->id(), (int) $row->id, $request->user()->id, $data['reason'] ?? null);
        });

        return response()->noContent();
    }

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $data = $request->validate(['tenant_id' => 'prohibited', 'status' => 'nullable|string', 'page' => 'nullable|integer|min:1',
            'project_id' => 'sometimes|array|max:50', 'project_id.*' => 'required|uuid', 'without_project' => 'nullable|boolean']);
        $statuses = isset($data['status']) ? explode(',', $data['status']) : ['ACTIVE', 'EXPIRING'];
        if (array_diff($statuses, ['ACTIVE', 'EXPIRING', 'EXPIRED'])) {
            throw ValidationException::withMessages(['status' => 'Usá ACTIVE, EXPIRING o EXPIRED.']);
        }
        $tenant = $this->context->id();
        $query = $this->portfolio->visible($this->portfolio->query($tenant));
        $role = $actor->role()->value;
        if ($role === 'SALES_ADVISOR') {
            $query->where('p.owner_user_id', $actor->id);
        }
        // Options cover the whole portfolio this user may see, so choosing a filter never hides the others.
        $projects = $this->portfolio->leadProjects($tenant)->whereIn('x.lead_id', (clone $query)->select('p.lead_id'))
            ->distinct()->orderBy('j.name')->get(['j.public_id as id', 'j.name']);
        if (in_array($role, ['TENANT_ADMIN', 'SALES_MANAGER'], true) && $request->filled('advisor')) {
            $request->validate(['advisor' => 'uuid']);
            $query->where('u.public_id', $request->query('advisor'));
        }
        // OR between projects, AND with the advisor. An unknown or foreign project matches nothing.
        $projectIds = $data['project_id'] ?? [];
        $withoutProject = $request->boolean('without_project');
        if ($projectIds !== [] || $withoutProject) {
            $query->where(function ($q) use ($tenant, $projectIds, $withoutProject) {
                $q->whereIn('p.lead_id', $this->portfolio->leadProjects($tenant)->whereIn('j.public_id', $projectIds)->select('x.lead_id'));
                if ($withoutProject) {
                    $q->orWhereNotIn('p.lead_id', $this->portfolio->leadProjects($tenant)->select('x.lead_id'));
                }
            });
        }
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.v');
        $timezone = $this->portfolio->timezone($tenant);
        $cutoff = $this->portfolio->moveBusinessDays(CarbonImmutable::now($timezone), 3)->endOfDay()->utc()->format('Y-m-d H:i:s.v');
        $counts = fn ($q) => $q->selectRaw('SUM(p.expires_at > ?) AS active, SUM(p.expires_at > ? AND p.expires_at <= ?) AS expiring, SUM(p.expires_at <= ?) AS expired', [$cutoff, $now, $cutoff, $now]);
        $summary = $counts(clone $query)->first();
        $totals = ['active' => (int) $summary->active, 'expiring' => (int) $summary->expiring, 'expired' => (int) $summary->expired];
        $byAdvisor = null;
        if (in_array($role, ['TENANT_ADMIN', 'SALES_MANAGER'], true)) {
            $byAdvisor = $counts(clone $query)->addSelect(['u.public_id as id', 'u.display_name as name'])->groupBy('u.public_id', 'u.display_name')->orderBy('u.display_name')->get()
                ->map(fn ($row) => ['id' => $row->id, 'name' => $row->name, 'active' => (int) $row->active, 'expiring' => (int) $row->expiring, 'expired' => (int) $row->expired])->all();
        }
        $query->where(function ($q) use ($statuses, $now, $cutoff) {
            foreach ($statuses as $status) {
                $q->orWhere(function ($part) use ($status, $now, $cutoff) {
                    if ($status === 'EXPIRED') {
                        $part->where('p.expires_at', '<=', $now);
                    } elseif ($status === 'ACTIVE') {
                        $part->where('p.expires_at', '>', $cutoff);
                    } else {
                        $part->where('p.expires_at', '>', $now)->where('p.expires_at', '<=', $cutoff);
                    }
                });
            }
        });
        $page = $query->orderBy('p.expires_at')->orderBy('p.id')->simplePaginate(50, ['p.lead_id']);
        $entries = [];
        foreach ($page->items() as $row) {
            $this->portfolio->logExpired($tenant, (int) $row->lead_id);
            $entries[] = $this->portfolio->entry($tenant, (int) $row->lead_id);
        }

        return response()->json(['data' => $entries, 'meta' => ['next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null, 'totals' => $totals, 'by_advisor' => $byAdvisor, 'projects' => $projects]]);
    }

    public function settings(Request $request): JsonResponse
    {
        $this->actor($request);

        return response()->json(['data' => $this->portfolio->settings($this->context->id())]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $actor = $this->actor($request, true);
        if (! in_array($actor->role()->value, ['TENANT_ADMIN', 'SALES_MANAGER'], true)) {
            abort(response()->json(['error' => ['code' => 'FORBIDDEN', 'message' => 'Solo Administración o Gerencia puede modificar la regla.']], 403));
        }
        $data = $request->validate(['min_follow_ups' => 'required|integer|between:1,10', 'window_business_days' => 'required|integer|between:1,60', 'protection_business_days' => 'required|integer|between:1,60', 'tenant_id' => 'prohibited']);
        $data = array_map('intval', $data);
        $tenant = $this->context->id();
        DB::transaction(function () use ($actor, $data, $tenant) {
            $raw = DB::table('tenants')->where('id', $tenant)->lockForUpdate()->value('settings_json');
            $settings = json_decode((string) $raw, true) ?: [];
            $before = $this->portfolio->settings($tenant);
            if ($before === $data) {
                return;
            }
            $settings['crm']['portfolio'] = $data;
            DB::table('tenants')->where('id', $tenant)->update(['settings_json' => json_encode($settings, JSON_THROW_ON_ERROR)]);
            DB::table('audit_logs')->insert(['tenant_id' => $tenant, 'actor_type' => 'USER', 'actor_user_id' => $actor->id, 'action_code' => 'PORTFOLIO_SETTINGS_UPDATED', 'entity_type' => 'TENANT', 'entity_id' => $tenant, 'before_json' => json_encode($before, JSON_THROW_ON_ERROR), 'after_json' => json_encode($data, JSON_THROW_ON_ERROR), 'occurred_at' => CarbonImmutable::now('UTC')]);
        });

        return response()->json(['data' => $data]);
    }
}
