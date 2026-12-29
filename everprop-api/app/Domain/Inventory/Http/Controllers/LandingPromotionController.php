<?php

namespace App\Domain\Inventory\Http\Controllers;

use App\Domain\Inventory\Models\Project;
use App\Domain\Inventory\Policies\ProjectPolicy;
use App\Domain\Inventory\Services\InventoryAccess;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** EVP-360: the vertical videos and images of the landing's promotion pop-up. The list is small and ordered, so it is saved whole. */
final class LandingPromotionController extends InventoryController
{
    public const MAX_PROMOTIONS = 3; // Same limit as ck_landing_promotions_position.

    public function __construct(TenantContext $tenantContext, private readonly ProjectPolicy $policy,
        private readonly InventoryAccess $access)
    {
        parent::__construct($tenantContext);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeAction($this->policy->viewAny($user));

        return $this->listFor($user);
    }

    /** Replaces the whole list; the array order is the order in the pop-up. */
    public function update(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeAction($this->policy->viewAny($user));
        $items = $request->validate([
            'tenant_id' => ['prohibited'],
            'promotions' => ['present', 'array', 'list', 'max:'.self::MAX_PROMOTIONS],
            'promotions.*' => ['required', 'array:project_public_id,media_url,is_active'],
            'promotions.*.project_public_id' => ['required', 'uuid'],
            'promotions.*.media_url' => ['required', 'string', 'max:2048', 'distinct'],
            'promotions.*.is_active' => ['required', 'boolean'],
        ], ['promotions.max' => 'Podés tener hasta '.self::MAX_PROMOTIONS.' promociones.'])['promotions'];

        // Attempts: two people saving at once may deadlock on the replaced rows; the second try sees the first result.
        DB::transaction(function () use ($user, $items): void {
            $tenantId = $this->tenantContext->id();
            $current = DB::table('landing_promotions')->where('tenant_id', $tenantId)->lockForUpdate()->pluck('asset_id');
            $affected = Project::withTrashed()->where('tenant_id', $tenantId)->whereIn('id', DB::table('project_landing_assets')
                ->where('tenant_id', $tenantId)->whereIn('id', $current)->select('project_id'))->get();
            $chosen = Project::query()->where('tenant_id', $tenantId)
                ->whereIn('public_id', array_column($items, 'project_public_id'))->get()->keyBy('public_id');
            // Replacing the list also removes or reorders the others: every project involved needs publish.
            foreach ($affected->concat($chosen) as $project) {
                $this->authorizeAction($this->policy->publish($user, $project));
            }

            $rows = [];
            foreach ($items as $index => $item) {
                $project = $chosen->get($item['project_public_id']);
                $assetId = $project === null ? null : DB::table('project_landing_assets')->where('tenant_id', $tenantId)
                    ->where('project_id', $project->id)->where('url', $item['media_url'])
                    ->where(fn (Builder $type) => $type->where('mime_type', 'video/mp4')->orWhere('mime_type', 'like', 'image/%'))->value('id');
                if ($assetId === null) {
                    throw ValidationException::withMessages(["promotions.{$index}.media_url" => 'Seleccioná un video o una imagen aprobados de este proyecto.']);
                }
                $rows[] = ['tenant_id' => $tenantId, 'asset_id' => $assetId, 'position' => $index + 1,
                    'is_active' => (bool) $item['is_active'], 'updated_at' => now()];
            }
            DB::table('landing_promotions')->where('tenant_id', $tenantId)->delete();
            DB::table('landing_promotions')->insert($rows);
        }, 3);

        return $this->listFor($user);
    }

    /** Only active promotions of projects the landing shows: hiding a project also hides its promotion. */
    public function snapshot(): JsonResponse
    {
        $rows = $this->promotions()->where('r.is_active', true)->where('l.is_visible', true)
            ->whereNull('p.deleted_at')->get(['a.url', 'a.mime_type', 'l.slug']);

        return response()->json(['schema_version' => '1.0', 'data' => $rows->map(static fn ($row): array => [
            'project_slug' => $row->slug, self::mediaType($row->mime_type).'_url' => $row->url,
        ])])->header('Cache-Control', 'no-store');
    }

    private function listFor(User $user): JsonResponse
    {
        $rows = $this->promotions()
            ->whereIn('p.id', $this->access->scopeProjects(Project::withTrashed(), $user)->select('projects.id'))
            ->get(['a.url', 'a.mime_type', 'r.is_active', 'p.public_id', 'p.name', 'p.deleted_at', 'l.is_visible', 'l.content']);

        return response()->json(['data' => $rows->map(static fn ($row): array => [
            'project_public_id' => $row->public_id,
            'project_name' => ($row->content !== null ? json_decode($row->content, true, flags: JSON_THROW_ON_ERROR)['name'] ?? null : null) ?: $row->name,
            'project_visible' => (bool) $row->is_visible && $row->deleted_at === null,
            'media_url' => $row->url,
            'media_type' => self::mediaType($row->mime_type),
            'is_active' => (bool) $row->is_active,
        ])])->header('Cache-Control', 'private, no-store');
    }

    /** @return 'video'|'image' */
    private static function mediaType(string $mimeType): string
    {
        return $mimeType === 'video/mp4' ? 'video' : 'image';
    }

    private function promotions(): Builder
    {
        return DB::table('landing_promotions as r')
            ->join('project_landing_assets as a', fn ($join) => $join->on('a.id', '=', 'r.asset_id')->on('a.tenant_id', '=', 'r.tenant_id'))
            ->join('projects as p', fn ($join) => $join->on('p.id', '=', 'a.project_id')->on('p.tenant_id', '=', 'a.tenant_id'))
            ->leftJoin('project_landing as l', fn ($join) => $join->on('l.project_id', '=', 'p.id')->on('l.tenant_id', '=', 'p.tenant_id'))
            ->where('r.tenant_id', $this->tenantContext->id())->orderBy('r.position');
    }
}
