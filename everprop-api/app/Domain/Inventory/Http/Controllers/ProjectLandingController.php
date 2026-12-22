<?php

namespace App\Domain\Inventory\Http\Controllers;

use App\Domain\Inventory\Models\Project;
use App\Domain\Inventory\Policies\ProjectPolicy;
use App\Domain\Inventory\Services\InventoryAccess;
use App\Domain\Inventory\Services\ProjectLanding;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ProjectLandingController extends InventoryController
{
    public function __construct(TenantContext $tenantContext, private readonly ProjectPolicy $policy,
        private readonly InventoryAccess $access, private readonly ProjectLanding $landing)
    {
        parent::__construct($tenantContext);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeAction($this->policy->viewAny($user));
        $projects = $this->access->scopeProjects(Project::query(), $user)->orderBy('name')->limit(1001)->get();
        abort_if($projects->count() > 1000, 503, 'El catálogo supera el límite del contrato 1.1.');

        $landingRows = DB::table('project_landing')
            ->where('tenant_id', $this->tenantContext->id())
            ->whereIn('project_id', $projects->pluck('id'))
            ->get()
            ->keyBy('project_id');

        return response()->json(['data' => $projects->map(function ($p) use ($user, $landingRows) {
            $landing = $landingRows->get($p->id);
            $content = $landing ? json_decode($landing->content, true) : null;

            return [
                'public_id' => $p->public_id,
                'name' => $content['name'] ?? $p->name,
                'can_edit' => $this->policy->update($user, $p),
                'can_publish' => $this->policy->publish($user, $p),
                'slug' => $landing->slug ?? '',
                'has_draft' => ($landing->draft_content ?? null) !== null,
                'published_version' => (int) ($landing->published_version ?? 0),
                'is_visible' => (bool) ($landing->is_visible ?? false),
                'sort_order' => (int) ($landing->sort_order ?? 0),
                'summary' => $content['summary'] ?? '',
                'description' => $content['description'] ?? ($p->description ?? ''),
                'category' => $content['category'] ?? match ($p->project_type->value) {
                    'BUILDING' => 'HUASI',
                    'LAND_DEVELOPMENT' => 'LAND_DEVELOPMENT',
                    default => 'COMMERCIAL',
                },
                'status_label' => ProjectLanding::resolveStatusLabel($content),
                'commercial_status' => $content['commercial_status'] ?? null,
                'status_detail' => $content['status_detail'] ?? null,
                'slogan' => $content['slogan'] ?? null,
                'is_featured' => (bool) ($content['is_featured'] ?? false),
                'featured_order' => (int) ($content['featured_order'] ?? 0),
                'location' => $content['location'] ?? [
                    'city' => $p->city,
                    'province' => $p->province,
                    'address' => $p->address,
                ],
                'cover' => $content['cover'] ?? null,
                'logo' => $content['logo'] ?? null,
                'gallery' => $content['gallery'] ?? [],
                'features' => $content['features'] ?? [],
                'videos' => $content['videos'] ?? [],
            ];
        })])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, string $project): JsonResponse
    {
        $model = $this->findProject($project);
        $this->authorizeAction($this->policy->view($this->user($request), $model));
        $row = $this->row($model);

        return response()->json(array_merge([
            'data' => $this->landing->configuration($model, $row), 'assets' => $this->landing->assets($model),
        ], $this->draftState($row)))->header('Cache-Control', 'private, no-store');
    }

    /** Legacy save: validates and publishes at once. It also records a version and drops the draft. */
    public function update(Request $request, string $project): JsonResponse
    {
        $model = $this->findProject($project);
        $user = $this->user($request);
        $this->authorizeAction($this->policy->update($user, $model));
        try {
            $data = DB::transaction(function () use ($model, $user, $request): array {
                $row = $this->lockRow($model);
                $data = $this->landing->validate($model, $request->all(), $row);
                if ($row === null || $data['is_visible'] || (bool) $row->is_visible) {
                    $this->authorizeAction($this->policy->publish($user, $model));
                }
                $this->persistPublished($model, $row, $data, $user);

                return $this->landing->configuration($model);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['slug' => 'Esta URL ya pertenece a otro proyecto.']);
        }

        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    public function saveDraft(Request $request, string $project): JsonResponse
    {
        $model = $this->findProject($project);
        $user = $this->user($request);
        $this->authorizeAction($this->policy->update($user, $model));
        $row = DB::transaction(function () use ($model, $user, $request): ?object {
            $row = $this->lockRow($model);
            $data = $this->landing->validate($model, $request->all(), $row);
            if ($row === null) {
                // A presentation row, even hidden, withdraws an unconfigured project from the public API
                // (Project::scopePubliclyVisible), so creating it needs publish, exactly as the first PUT does.
                $this->authorizeAction($this->policy->publish($user, $model));
                $content = $this->landing->configuration($model);
                unset($content['public_id'], $content['slug'], $content['is_visible'], $content['sort_order'], $content['updated_at']);
                DB::table('project_landing')->insert([
                    'tenant_id' => $model->tenant_id, 'project_id' => $model->id, 'is_visible' => false, 'sort_order' => 0,
                    'content' => json_encode($content, JSON_THROW_ON_ERROR), 'updated_at' => now(),
                ]);
            }
            DB::table('project_landing')->where('tenant_id', $model->tenant_id)->where('project_id', $model->id)->update([
                'draft_content' => json_encode($data, JSON_THROW_ON_ERROR), 'draft_updated_at' => now(), 'draft_updated_by' => $user->id,
            ]);

            return $this->row($model);
        });

        return response()->json($this->draftState($row))->header('Cache-Control', 'private, no-store');
    }

    public function discardDraft(Request $request, string $project): JsonResponse
    {
        $model = $this->findProject($project);
        $this->authorizeAction($this->policy->update($this->user($request), $model));
        $this->clearDraft($model);

        return response()->json($this->draftState($this->row($model)))->header('Cache-Control', 'private, no-store');
    }

    public function publish(Request $request, string $project): JsonResponse
    {
        $model = $this->findProject($project);
        $user = $this->user($request);
        $this->authorizeAction($this->policy->update($user, $model) && $this->policy->publish($user, $model));
        try {
            DB::transaction(function () use ($model, $user): void {
                $row = $this->lockRow($model);
                if ($row?->draft_content === null) {
                    throw ValidationException::withMessages(['draft' => 'No hay un borrador para publicar.']);
                }
                $draft = json_decode($row->draft_content, true, flags: JSON_THROW_ON_ERROR);
                $this->persistPublished($model, $row, $this->landing->validate($model, $draft, $row), $user);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['slug' => 'Esta URL ya pertenece a otro proyecto.']);
        }
        $row = $this->row($model);

        return response()->json(array_merge(['data' => $this->landing->configuration($model, $row)], $this->draftState($row)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function versions(Request $request, string $project): JsonResponse
    {
        $model = $this->findProject($project);
        $this->authorizeAction($this->policy->view($this->user($request), $model));
        $versions = DB::table('project_landing_versions as v')
            ->leftJoin('users as u', fn ($join) => $join->on('u.id', '=', 'v.published_by')->on('u.tenant_id', '=', 'v.tenant_id'))
            ->where('v.tenant_id', $model->tenant_id)->where('v.project_id', $model->id)
            ->orderByDesc('v.version_no')->limit(50)->get(['v.version_no', 'v.published_at', 'u.display_name']);

        return response()->json(['data' => $versions->map(static fn ($v): array => [
            'version_no' => (int) $v->version_no,
            'published_at' => CarbonImmutable::parse($v->published_at, 'UTC')->toISOString(),
            'published_by' => ['name' => $v->display_name],
        ])])->header('Cache-Control', 'private, no-store');
    }

    public function restoreVersion(Request $request, string $project, string $version): JsonResponse
    {
        $model = $this->findProject($project);
        $user = $this->user($request);
        $this->authorizeAction($this->policy->update($user, $model));
        $row = DB::transaction(function () use ($model, $user, $version): ?object {
            $row = $this->lockRow($model);
            $saved = DB::table('project_landing_versions')->where('tenant_id', $model->tenant_id)
                ->where('project_id', $model->id)->where('version_no', (int) $version)->first();
            if ($row === null || $saved === null) {
                abort(404);
            }
            // Copied as published; publishing validates it again (assets may have been removed since).
            $draft = array_merge(json_decode($saved->content, true, flags: JSON_THROW_ON_ERROR), [
                'slug' => $saved->slug, 'is_visible' => (bool) $saved->is_visible, 'sort_order' => (int) $saved->sort_order,
            ]);
            DB::table('project_landing')->where('id', $row->id)->update([
                'draft_content' => json_encode($draft, JSON_THROW_ON_ERROR), 'draft_updated_at' => now(), 'draft_updated_by' => $user->id,
            ]);

            return $this->row($model);
        });

        return response()->json($this->draftState($row))->header('Cache-Control', 'private, no-store');
    }

    public function previewToken(Request $request, string $project): JsonResponse
    {
        $model = $this->findProject($project);
        $this->authorizeAction($this->policy->view($this->user($request), $model));
        $row = $this->row($model);
        $draft = $row?->draft_content !== null ? json_decode($row->draft_content, true, flags: JSON_THROW_ON_ERROR) : [];
        $slug = ($draft['slug'] ?? null) ?: ($row->slug ?? null);
        if (! is_string($slug) || $slug === '') {
            throw ValidationException::withMessages(['slug' => 'Definí la URL del proyecto y guardá el borrador antes de abrir la vista previa.']);
        }
        $base = rtrim((string) config('services.landing.preview_url'), '/');
        abort_if($base === '', 503, 'La vista previa de la landing no está configurada.');
        $expires = CarbonImmutable::now()->addMinutes(10);
        // Read-only and opaque: only GET /public/landing/preview accepts it, for this tenant and project.
        $token = Crypt::encryptString(json_encode([
            'purpose' => 'landing-preview', 'tenant_id' => $model->tenant_id, 'project_id' => $model->id, 'exp' => $expires->timestamp,
        ], JSON_THROW_ON_ERROR));

        return response()->json(['data' => [
            'token' => $token, 'expires_at' => $expires->toISOString(), 'expires_in_seconds' => 600,
            'preview_url' => $base.'/api/preview?'.http_build_query(['token' => $token, 'slug' => $slug]),
        ]])->header('Cache-Control', 'private, no-store');
    }

    public function snapshot(): JsonResponse
    {
        return response()->json(['schema_version' => '1.1', 'data' => $this->catalog()])->header('Cache-Control', 'no-store');
    }

    /** The published catalog with the token's project replaced by its draft, included even when hidden. */
    public function preview(Request $request): JsonResponse
    {
        $headers = ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow'];
        $token = $request->header('X-Landing-Preview-Token');
        $claims = null;
        if (is_string($token) && $token !== '' && strlen($token) <= 4096) {
            try {
                $claims = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                $claims = null;
            }
        }
        if (! is_array($claims) || ($claims['purpose'] ?? null) !== 'landing-preview'
            || ! is_int($claims['exp'] ?? null) || $claims['exp'] < now()->timestamp
            || ($claims['tenant_id'] ?? null) !== $this->tenantContext->id() || ! is_int($claims['project_id'] ?? null)) {
            return response()->json(['message' => 'Vista previa no autorizada.'], 401, $headers);
        }

        return response()->json(['schema_version' => '1.1', 'data' => $this->catalog($claims['project_id'])], 200, $headers);
    }

    /** @return list<array<string, mixed>> */
    private function catalog(?int $previewProjectId = null): array
    {
        $rows = DB::table('project_landing as l')->join('projects as p', function ($join): void {
            $join->on('p.id', '=', 'l.project_id')->on('p.tenant_id', '=', 'l.tenant_id');
        })->where('l.tenant_id', $this->tenantContext->id())
            ->where(fn ($q) => $q->where('l.is_visible', true)->when($previewProjectId !== null, fn ($q) => $q->orWhere('l.project_id', $previewProjectId)))
            ->whereNull('p.deleted_at')->orderBy('l.sort_order')->orderBy('p.public_id')->limit(1001)
            ->get(['l.*', 'p.public_id']);
        abort_if($rows->count() > 1000, 503, 'El catálogo supera el límite del contrato 1.1.');
        $data = $rows->map(static function ($row) use ($previewProjectId): array {
            $draft = (int) $row->project_id === $previewProjectId && $row->draft_content !== null;
            $content = array_merge(ProjectLanding::NEW_FIELDS, json_decode($draft ? $row->draft_content : $row->content, true, flags: JSON_THROW_ON_ERROR));
            $content['status_label'] = ProjectLanding::resolveStatusLabel($content);
            $slug = $draft ? (($content['slug'] ?? null) ?: null) : $row->slug;
            $order = $draft ? $content['sort_order'] : $row->sort_order;
            unset($content['slug'], $content['is_visible'], $content['sort_order']);

            return array_merge($content, [
                'public_id' => $row->public_id, 'slug' => $slug, 'sort_order' => (int) $order,
                'updated_at' => CarbonImmutable::parse($draft ? $row->draft_updated_at : $row->updated_at, 'UTC')->toISOString(),
            ]);
        });

        // A draft may move its project: keep the snapshot order (sort_order, public_id).
        return $previewProjectId === null ? $data->values()->all()
            : $data->sortBy([['sort_order', 'asc'], ['public_id', 'asc']])->values()->all();
    }

    private function row(Project $model): ?object
    {
        return DB::table('project_landing')->where('tenant_id', $model->tenant_id)->where('project_id', $model->id)->first();
    }

    private function lockRow(Project $model): ?object
    {
        // Lock the parent too: the first save has no presentation row to lock yet.
        Project::query()->where('tenant_id', $model->tenant_id)->whereKey($model->id)->lockForUpdate()->firstOrFail();

        return DB::table('project_landing')->where('tenant_id', $model->tenant_id)->where('project_id', $model->id)->lockForUpdate()->first();
    }

    private function clearDraft(Project $model): void
    {
        DB::table('project_landing')->where('tenant_id', $model->tenant_id)->where('project_id', $model->id)
            ->update(['draft_content' => null, 'draft_updated_at' => null, 'draft_updated_by' => null]);
    }

    /** @param array<string, mixed> $data validated by ProjectLanding::validate */
    private function persistPublished(Project $model, ?object $row, array $data, User $user): void
    {
        $slug = $data['slug'] ?: null;
        $visible = $data['is_visible'];
        $order = $data['sort_order'];
        unset($data['slug'], $data['is_visible'], $data['sort_order']);
        $content = json_encode($data, JSON_THROW_ON_ERROR);
        $version = (int) ($row->published_version ?? 0) + 1;
        $now = now();
        DB::table('project_landing')->updateOrInsert(['tenant_id' => $model->tenant_id, 'project_id' => $model->id], [
            'slug' => $slug, 'is_visible' => $visible, 'sort_order' => $order, 'content' => $content, 'updated_at' => $now,
            'first_published_at' => $row->first_published_at ?? ($visible ? $now : null), 'published_version' => $version,
            'draft_content' => null, 'draft_updated_at' => null, 'draft_updated_by' => null,
        ]);
        DB::table('project_landing_versions')->insert([
            'tenant_id' => $model->tenant_id, 'project_id' => $model->id, 'version_no' => $version, 'slug' => $slug,
            'is_visible' => $visible, 'sort_order' => $order, 'content' => $content, 'published_by' => $user->id, 'published_at' => $now,
        ]);
    }

    /** @return array{draft: array<string, mixed>|null, meta: array<string, mixed>} */
    private function draftState(?object $row): array
    {
        $iso = static fn (?string $value): ?string => $value === null ? null : CarbonImmutable::parse($value, 'UTC')->toISOString();

        return [
            'draft' => $row?->draft_content !== null ? json_decode($row->draft_content, true, flags: JSON_THROW_ON_ERROR) : null,
            'meta' => [
                'has_draft' => $row?->draft_content !== null,
                'draft_updated_at' => $iso($row?->draft_updated_at),
                'published_version' => (int) ($row->published_version ?? 0),
                'first_published_at' => $iso($row?->first_published_at),
            ],
        ];
    }

    public function assets(Request $request, string $project): JsonResponse
    {
        $model = $this->findProject($project);
        $this->authorizeAction($this->policy->view($this->user($request), $model));

        return response()->json(['data' => $this->landing->assets($model)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function createUploadUrl(Request $request, string $project): JsonResponse
    {
        $model = $this->findProject($project);
        $user = $this->user($request);
        $this->authorizeAction($this->policy->update($user, $model));

        $maxBytes = $request->input('mime_type') === 'video/mp4'
            ? ProjectLanding::MAX_VIDEO_BYTES
            : ProjectLanding::MAX_ASSET_BYTES;

        $validated = $request->validate([
            'filename' => ['required', 'string', 'max:255'],
            'mime_type' => ['required', 'string', 'in:image/jpeg,image/png,image/webp,image/avif,application/pdf,video/mp4'],
            'file_size' => ['required', 'integer', 'min:1', "max:{$maxBytes}"],
        ]);

        $ticket = $this->landing->createUploadUrl(
            $model,
            $this->tenantContext->tenant()->public_id,
            $validated['filename'],
            $validated['mime_type'],
            (int) $validated['file_size']
        );

        return response()->json(['data' => $ticket], 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function confirmUpload(Request $request, string $project): JsonResponse
    {
        $model = $this->findProject($project);
        $user = $this->user($request);
        $this->authorizeAction($this->policy->update($user, $model));

        $validated = $request->validate([
            'upload_token' => ['required', 'string', 'max:8192'],
            'url' => ['required', 'string', 'max:2048'],
            'mime_type' => ['required', 'string', 'in:image/jpeg,image/png,image/webp,image/avif,application/pdf,video/mp4'],
            'title' => ['required', 'string', 'max:160', static function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && $value !== strip_tags($value)) {
                    $fail('Usá texto plano, sin HTML.');
                }
            }],
        ]);

        $asset = $this->landing->confirmAsset(
            $model,
            $validated['url'],
            $validated['mime_type'],
            $validated['title'],
            $validated['upload_token']
        );

        return response()->json(['data' => $asset], 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function deleteAsset(Request $request, string $project): JsonResponse
    {
        $model = $this->findProject($project);
        $user = $this->user($request);
        $this->authorizeAction($this->policy->update($user, $model));

        $validated = $request->validate([
            'url' => ['required', 'string', 'max:2048'],
        ]);

        $deleted = $this->landing->deleteAsset($model, $validated['url']);

        return response()->json(['deleted' => $deleted])
            ->header('Cache-Control', 'private, no-store');
    }
}
