<?php

namespace App\Domain\AgentRuntime\Knowledge\Http;

use App\Domain\AgentRuntime\Knowledge\KnowledgeService;
use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Knowledge base for the assistant (S09). Only admins/managers write or approve: an approved
 * document is what the assistant may say to any visitor. Everyone in the tenant can read the list.
 */
final class AdminKnowledgeController extends Controller
{
    private const WRITE_ROLES = [RoleCode::TENANT_ADMIN, RoleCode::SALES_MANAGER];

    private const VIEW_ROLES = [RoleCode::TENANT_ADMIN, RoleCode::SALES_MANAGER, RoleCode::SALES_ADVISOR, RoleCode::BOT_OPERATOR, RoleCode::READ_ONLY];

    public function __construct(private readonly KnowledgeService $knowledge) {}

    private function tenantId(): int
    {
        return app(TenantContext::class)->id();
    }

    public function index(Request $request): JsonResponse
    {
        $this->user($request, self::VIEW_ROLES);
        $rows = DB::table('knowledge_documents as d')->where('d.tenant_id', $this->tenantId())
            ->leftJoin('projects as p', fn ($j) => $j->on('p.id', '=', 'd.project_id')->on('p.tenant_id', '=', 'd.tenant_id'))
            ->orderByDesc('d.updated_at')->limit(200)
            ->get(['d.public_id', 'd.title', 'd.audience', 'd.status', 'd.version', 'd.valid_until', 'd.approved_at', 'd.updated_at',
                'd.financing_general', 'p.public_id as project_id', 'p.name as project_name']);

        return response()->json(['data' => $rows->map(fn ($d) => [
            'id' => $d->public_id, 'title' => $d->title, 'audience' => $d->audience, 'status' => $d->status,
            'version' => (int) $d->version, 'valid_until' => $d->valid_until, 'approved_at' => $d->approved_at, 'updated_at' => $d->updated_at,
            'project' => $d->project_id === null ? null : ['id' => $d->project_id, 'name' => $d->project_name],
            'financing_general' => (bool) $d->financing_general,
        ])->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->user($request, self::WRITE_ROLES);
        $data = $request->validate([
            'title' => 'required|string|max:200',
            'body' => 'required|string|max:60000',
            'audience' => 'nullable|in:PUBLIC,INTERNAL',
            'valid_until' => 'nullable|date|after:now',
            'project_id' => 'nullable|uuid',
            'financing_general' => 'nullable|boolean',
        ]);
        $data['project_id'] = $this->projectId($data['project_id'] ?? null);
        // General financing terms belong to no project: never both.
        $data['financing_general'] = $data['project_id'] === null && (bool) ($data['financing_general'] ?? false);

        return response()->json(['data' => ['id' => $this->knowledge->create($this->tenantId(), (int) $user->id, $data), 'status' => 'DRAFT']], 201);
    }

    /**
     * EVP-261: a document's scope decides whether its financing terms may reach a visitor: a project (only while that
     * project allows it), general financing terms (financing_general: every allowed project), or neither. Same roles
     * as approving.
     */
    public function assignProject(Request $request, string $document): JsonResponse
    {
        $this->user($request, self::WRITE_ROLES);
        $input = $request->validate(['project_id' => 'present|nullable|uuid', 'financing_general' => 'nullable|boolean']);
        $projectId = $this->projectId($input['project_id']);
        $general = $projectId === null && (bool) ($input['financing_general'] ?? false);
        $doc = DB::table('knowledge_documents')->where('tenant_id', $this->tenantId())->where('public_id', $document)
            ->first(['id', 'status', 'project_id', 'financing_general']);
        abort_unless($doc !== null, 404);
        // A new scope for an approved document changes which financing terms may reach a visitor: it goes back to draft
        // and an admin or manager publishes it again, like any other change to what the assistant may say.
        $changed = $doc->project_id !== $projectId || (bool) $doc->financing_general !== $general;
        $status = $doc->status === 'APPROVED' && $changed ? 'DRAFT' : $doc->status;
        DB::table('knowledge_documents')->where('tenant_id', $this->tenantId())->where('id', $doc->id)
            ->update(['project_id' => $projectId, 'financing_general' => $general, 'status' => $status]);

        return response()->json(['data' => ['id' => $document, 'project_id' => $projectId === null ? null : $input['project_id'],
            'financing_general' => $general, 'status' => $status]]);
    }

    /** EVP-261: the tenant's projects and whether the assistant may inform their financing terms. */
    public function projects(Request $request): JsonResponse
    {
        // Writers only: the list carries every project of the tenant, outside an advisor's inventory scope.
        $this->user($request, self::WRITE_ROLES);
        $rows = DB::table('projects')->where('tenant_id', $this->tenantId())->whereNull('deleted_at')->orderBy('name')
            ->get(['public_id', 'name', 'assistant_financing_allowed']);

        return response()->json(['data' => $rows->map(fn ($p) => [
            'id' => $p->public_id, 'name' => $p->name, 'financing_allowed' => (bool) $p->assistant_financing_allowed,
        ])->all()]);
    }

    /** EVP-261: "El asistente puede informar condiciones de financiación" for one project. Off by default (EVP-200). */
    public function financing(Request $request, string $project): JsonResponse
    {
        $this->user($request, self::WRITE_ROLES);
        $allowed = (bool) $request->validate(['allowed' => 'required|boolean'])['allowed'];
        $id = DB::table('projects')->where('tenant_id', $this->tenantId())->where('public_id', $project)->whereNull('deleted_at')->value('id');
        abort_unless($id !== null, 404);
        DB::table('projects')->where('tenant_id', $this->tenantId())->where('id', $id)->update(['assistant_financing_allowed' => $allowed]);

        return response()->json(['data' => ['id' => $project, 'financing_allowed' => $allowed]]);
    }

    /** The internal id of a live project of THIS tenant; another tenant's or a deleted project is a 422, never a link. */
    private function projectId(?string $publicId): ?int
    {
        if ($publicId === null) {
            return null;
        }
        $id = DB::table('projects')->where('tenant_id', $this->tenantId())->where('public_id', $publicId)->whereNull('deleted_at')->value('id');
        if ($id === null) {
            throw ValidationException::withMessages(['project_id' => 'El proyecto no existe.']);
        }

        return (int) $id;
    }

    public function approve(Request $request, string $document): JsonResponse
    {
        $user = $this->user($request, self::WRITE_ROLES);
        abort_unless($this->knowledge->approve($this->tenantId(), $document, (int) $user->id), 404);

        return response()->json(['data' => ['id' => $document, 'status' => 'APPROVED']]);
    }

    public function revoke(Request $request, string $document): JsonResponse
    {
        $this->user($request, self::WRITE_ROLES);
        abort_unless($this->knowledge->revoke($this->tenantId(), $document), 404);

        return response()->json(['data' => ['id' => $document, 'status' => 'REVOKED']]);
    }

    /** @param list<RoleCode> $roles */
    private function user(Request $request, array $roles): User
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(in_array($user->role(), $roles, true), 403);

        return $user;
    }
}
