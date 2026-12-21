<?php

namespace App\Domain\Inventory\Services;

use App\Domain\Inventory\Models\Project;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ProjectLanding
{
    public const COMMERCIAL_STATUSES = [
        'IN_WORKS' => 'En obra', 'ON_SALE' => 'En venta', 'OFF_PLAN' => 'Venta en pozo',
        'FOR_RENT' => 'En alquiler', 'FUTURE' => 'Proyecto futuro', 'SOLD_OUT' => 'Vendido completamente',
    ];

    public const SERVICES = [
        'ELECTRICITY', 'DRINKING_WATER', 'SEWER', 'NATURAL_GAS',
        'STREET_OPENING', 'CURB', 'GRAVEL_STREETS',
    ];

    public const NEW_FIELDS = [
        'slogan' => null, 'commercial_status' => null, 'status_detail' => null,
        'lot_size' => null, 'services' => [], 'key_fact' => null,
        'maps_url' => null, 'coordinates' => null, 'videos' => [],
    ];

    public const ASSET_PREFIX = 'https://pub-6e84e10f99f7480da92cffa0fbe4b8b3.r2.dev/assets/';

    public const ALLOWED_MIME_TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/avif' => 'avif',
        'application/pdf' => 'pdf',
        'video/mp4' => 'mp4',
    ];

    public const MAX_ASSET_BYTES = 15 * 1024 * 1024; // 15 MB

    public const MAX_VIDEO_BYTES = 100 * 1024 * 1024; // 100 MB

    public static function validAssetUrl(string $url): bool
    {
        if (! str_starts_with($url, self::ASSET_PREFIX) || preg_match('/[?#\\\\\s]/', $url)) {
            return false;
        }
        $path = substr($url, strlen(self::ASSET_PREFIX));
        $decoded = rawurldecode($path);

        return $path !== '' && ! preg_match('/%(?![a-fA-F0-9]{2})/', $path)
            && ! preg_match('/[\\\\\x00-\x1f]/', $decoded)
            && ! in_array('..', explode('/', $decoded), true)
            && implode('/', array_map('rawurlencode', explode('/', $decoded))) === $path;
    }

    public static function validMapsUrl(string $url): bool
    {
        $parts = parse_url($url);
        if ($parts === false || ($parts['scheme'] ?? null) !== 'https' || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] !== 443)) {
            return false;
        }
        $host = strtolower($parts['host'] ?? '');
        $path = $parts['path'] ?? '';

        return in_array($host, ['maps.app.goo.gl', 'maps.google.com'], true)
            || (in_array($host, ['goo.gl', 'google.com', 'www.google.com', 'google.com.ar', 'www.google.com.ar'], true)
                && ($path === '/maps' || str_starts_with($path, '/maps/')));
    }

    /** @param array<string, mixed>|null $content */
    public static function resolveStatusLabel(?array $content): ?string
    {
        $status = $content['commercial_status'] ?? null;
        if (is_string($status) && isset(self::COMMERCIAL_STATUSES[$status])) {
            $detail = $content['status_detail'] ?? null;

            return self::COMMERCIAL_STATUSES[$status]
                .(is_string($detail) && $detail !== '' ? ' · '.$detail : '');
        }
        $legacy = $content['status_label'] ?? null;

        return is_string($legacy) ? preg_replace('/^Pre-venta\b/u', 'En obra', $legacy) : null;
    }

    /** @return array<string, mixed> */
    public function configuration(Project $project, ?object $row = null): array
    {
        $row ??= DB::table('project_landing')->where('tenant_id', $project->tenant_id)->where('project_id', $project->id)->first();
        $data = $row ? json_decode($row->content, true, flags: JSON_THROW_ON_ERROR) : [
            'name' => $project->name, 'summary' => '', 'description' => $project->description ?? '',
            'category' => match ($project->project_type->value) {
                'BUILDING' => 'HUASI', 'LAND_DEVELOPMENT' => 'LAND_DEVELOPMENT', default => 'COMMERCIAL'
            },
            'location' => ['city' => $project->city, 'province' => $project->province, 'address' => $project->address],
            'status_label' => null, 'is_featured' => false, 'featured_order' => 0,
            'cover' => null, 'logo' => null, 'gallery' => [], 'features' => [], 'documents' => [],
        ];
        $merged = array_merge(self::NEW_FIELDS, ['chat_details' => null], $data);
        $merged['status_label'] = self::resolveStatusLabel($merged);

        return array_merge($merged, [
            'public_id' => $project->public_id, 'slug' => $row->slug ?? '',
            'is_visible' => (bool) ($row->is_visible ?? false), 'sort_order' => (int) ($row->sort_order ?? 0),
            'updated_at' => $row ? CarbonImmutable::parse($row->updated_at, 'UTC')->toISOString() : $project->updated_at?->toISOString(),
        ]);
    }

    /** @return array<int, object> */
    public function assets(Project $project): array
    {
        return DB::table('project_landing_assets')->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)->orderBy('id')->get(['url', 'mime_type', 'title'])->all();
    }

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function validate(Project $project, array $input, ?object $existing): array
    {
        $published = ($input['is_visible'] ?? false) === true;
        $text = $published ? 'required' : 'present';
        $asset = $this->assetRule($project);
        $plain = self::plainTextRule();
        $rules = array_merge([
            'tenant_id' => ['prohibited'], 'public_id' => ['prohibited'], 'updated_at' => ['prohibited'],
            'is_visible' => ['required', 'boolean', static function ($a, $v, $fail): void {
                if (! is_bool($v)) {
                    $fail('Usá un booleano JSON.');
                }
            }],
            'is_featured' => ['required', 'boolean', static function ($a, $v, $fail): void {
                if (! is_bool($v)) {
                    $fail('Usá un booleano JSON.');
                }
            }],
            'slug' => [$text, 'nullable', 'string', 'max:120', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('project_landing')->where('tenant_id', $project->tenant_id)->ignore($existing?->id)],
            'name' => [$text, 'nullable', 'string', 'max:160', $plain],
            'summary' => [$text, 'nullable', 'string', 'max:400', $plain],
            'description' => ['present', 'nullable', 'string', 'max:20000', $plain],
            'category' => [$text, 'nullable', Rule::in(['HUASI', 'LAND_DEVELOPMENT', 'COMMERCIAL'])],
            'location' => ['required', 'array:city,province,address'],
            'location.city' => [$text, 'nullable', 'string', 'max:160', $plain],
            'location.province' => [$text, 'nullable', 'string', 'max:160', $plain],
            'location.address' => ['present', 'nullable', 'string', 'max:300', $plain],
            'status_label' => ['present', 'nullable', 'string', 'max:100', $plain],
            'slogan' => ['sometimes', 'nullable', 'string', 'min:1', 'max:120', $plain],
            'commercial_status' => [$published ? 'required' : 'sometimes', 'nullable', Rule::in(array_keys(self::COMMERCIAL_STATUSES))],
            'status_detail' => ['sometimes', 'nullable', 'string', 'min:1', 'max:100', $plain],
            'lot_size' => ['sometimes', 'nullable', 'array:from_m2,to_m2', 'required_array_keys:from_m2,to_m2'],
            'lot_size.from_m2' => ['required_with:lot_size', 'integer', 'min:1'],
            'lot_size.to_m2' => ['nullable', 'integer', 'min:1'],
            'services' => ['sometimes', 'array', 'list'],
            'services.*' => ['required', Rule::in(self::SERVICES)],
            'key_fact' => ['sometimes', 'nullable', 'string', 'min:1', 'max:120', $plain],
            'maps_url' => ['sometimes', 'nullable', 'url', 'max:2048', static function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && ! self::validMapsUrl($value)) {
                    $fail('Usá un enlace HTTPS de Google Maps.');
                }
            }],
            'coordinates' => ['sometimes', 'nullable', 'array:lat,lng', 'required_array_keys:lat,lng'],
            'coordinates.lat' => ['required_with:coordinates', 'numeric', 'between:-90,90'],
            'coordinates.lng' => ['required_with:coordinates', 'numeric', 'between:-180,180'],
            'chat_details' => ['sometimes', 'nullable', 'array:covered_area_m2,delivery_month,nearby'],
            'chat_details.covered_area_m2' => ['bail', 'nullable', 'numeric', 'gt:0', static function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_finite((float) $value)) {
                    $fail('Ingresá una superficie válida.');
                }
            }],
            'chat_details.delivery_month' => ['nullable', 'string', 'regex:/\A[1-9][0-9]{3}-(?:0[1-9]|1[0-2])\z/'],
            'chat_details.nearby' => ['sometimes', 'array', 'list', 'max:8'],
            'chat_details.nearby.*' => ['required', 'array:name,category,lat,lng', 'required_array_keys:name,category,lat,lng'],
            'chat_details.nearby.*.name' => ['required', 'string', 'max:120', $plain],
            'chat_details.nearby.*.category' => ['required', Rule::in(['SCHOOL', 'HEALTHCARE', 'ACCESS'])],
            'chat_details.nearby.*.lat' => ['required', 'numeric', 'between:-90,90'],
            'chat_details.nearby.*.lng' => ['required', 'numeric', 'between:-180,180'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:4294967295'],
            'featured_order' => ['required', 'integer', 'min:0', 'max:4294967295'],
            'features' => ['present', 'array', 'list', 'max:100'], 'features.*' => ['required', 'string', 'max:300', $plain],
        ], $this->mediaRules($asset, $plain, 'present', true));
        $validator = Validator::make($input, $rules);
        $validator->after(static function ($validator) use ($input, $existing, $published): void {
            if (($input['is_visible'] ?? false) && ($input['is_featured'] ?? false) && empty($input['cover'])) {
                $validator->errors()->add('cover', 'Un destacado necesita portada.');
            }
            if ($existing?->first_published_at !== null && ($input['slug'] ?? null) !== $existing->slug) {
                $validator->errors()->add('slug', 'La URL no cambia después de la primera publicación.');
            }
            if ($published && ($input['category'] ?? null) === 'LAND_DEVELOPMENT' && ($input['commercial_status'] ?? null) !== 'FUTURE') {
                if (empty($input['lot_size'])) {
                    $validator->errors()->add('lot_size', 'Indicá las medidas del loteo.');
                }
                if (empty($input['services'])) {
                    $validator->errors()->add('services', 'Indicá al menos un servicio del loteo.');
                }
            }
            if (isset($input['services']) && is_array($input['services']) && count($input['services']) !== count(array_unique($input['services'], SORT_REGULAR))) {
                $validator->errors()->add('services', 'No repitas servicios.');
            }
            if (isset($input['lot_size']['from_m2'], $input['lot_size']['to_m2'])
                && is_numeric($input['lot_size']['from_m2']) && is_numeric($input['lot_size']['to_m2'])
                && $input['lot_size']['to_m2'] < $input['lot_size']['from_m2']) {
                $validator->errors()->add('lot_size.to_m2', 'El máximo debe ser igual o mayor al mínimo.');
            }
            $composed = self::resolveStatusLabel($input);
            if (is_string($input['commercial_status'] ?? null)
                && isset(self::COMMERCIAL_STATUSES[$input['commercial_status']])
                && $composed !== null && mb_strlen($composed, 'UTF-8') > 100) {
                $validator->errors()->add('status_detail', 'El estado completo no puede superar 100 caracteres.');
            }
        });
        $data = $validator->validate();
        $data = array_merge(self::NEW_FIELDS, $data);
        $data['videos'] = self::normalizeVideos($data['videos'] ?? []);
        if ($data['lot_size'] !== null) {
            $data['lot_size']['from_m2'] = (int) $data['lot_size']['from_m2'];
            $data['lot_size']['to_m2'] = isset($data['lot_size']['to_m2']) ? (int) $data['lot_size']['to_m2'] : null;
        }
        if ($data['coordinates'] !== null) {
            $data['coordinates']['lat'] = (float) $data['coordinates']['lat'];
            $data['coordinates']['lng'] = (float) $data['coordinates']['lng'];
        }
        if (! array_key_exists('chat_details', $data) && $existing !== null) {
            $content = json_decode($existing->content, true, flags: JSON_THROW_ON_ERROR);
            $data['chat_details'] = $content['chat_details'] ?? null;
        }
        if (isset($data['chat_details']['covered_area_m2'])) {
            $data['chat_details']['covered_area_m2'] = (float) $data['chat_details']['covered_area_m2'];
        }
        foreach ($data['chat_details']['nearby'] ?? [] as $index => $point) {
            $data['chat_details']['nearby'][$index]['lat'] = (float) $point['lat'];
            $data['chat_details']['nearby'][$index]['lng'] = (float) $point['lng'];
        }
        if ($data['commercial_status'] !== null) {
            $data['status_label'] = self::resolveStatusLabel($data);
        }
        $data['description'] ??= '';
        $data['is_visible'] = (bool) $data['is_visible'];
        $data['is_featured'] = $data['is_visible'] && (bool) $data['is_featured'];
        $data['sort_order'] = (int) $data['sort_order'];
        $data['featured_order'] = (int) $data['featured_order'];

        return $data;
    }

    /**
     * Valida una actualización exclusiva de multimedia sobre una presentación existente,
     * preservando intactos los textos y metadatos editoriales (incluidos registros v1.0).
     *
     * @param  array<string, mixed>  $patch
     * @return array<string, mixed>
     */
    public function validateMediaSync(Project $project, array $patch, object $existing): array
    {
        $existingContent = json_decode((string) $existing->content, true, flags: JSON_THROW_ON_ERROR);
        $asset = $this->assetRule($project);
        $plain = self::plainTextRule();
        $rules = $this->mediaRules($asset, $plain, 'sometimes', false);

        $validator = Validator::make($patch, $rules);
        $validator->after(static function ($validator) use ($patch, $existing, $existingContent): void {
            $nextCover = array_key_exists('cover', $patch) ? $patch['cover'] : ($existingContent['cover'] ?? null);
            if (((bool) $existing->is_visible) && ((bool) ($existingContent['is_featured'] ?? false)) && empty($nextCover)) {
                $validator->errors()->add('cover', 'Un destacado necesita portada.');
            }
        });

        $validatedPatch = $validator->validate();
        $merged = array_merge(self::NEW_FIELDS, $existingContent, $validatedPatch);
        $merged['videos'] = self::normalizeVideos($merged['videos'] ?? []);

        return $merged;
    }

    private function assetRule(Project $project): \Closure
    {
        $assetRows = $this->assets($project);

        return static function (string $attribute, mixed $value, \Closure $fail) use ($assetRows): void {
            $document = str_starts_with($attribute, 'documents.');
            $video = str_starts_with($attribute, 'videos.') && str_ends_with($attribute, '.url');
            $allowed = array_filter($assetRows, static fn ($row) => $row->url === $value
                && ($document
                    ? $row->mime_type === 'application/pdf'
                    : ($video
                        ? $row->mime_type === 'video/mp4'
                        : in_array($row->mime_type, ['image/jpeg', 'image/png', 'image/webp', 'image/avif'], true))));
            if (! is_string($value) || ! self::validAssetUrl($value) || $allowed === []) {
                $fail('Seleccioná un archivo público aprobado de este proyecto.');
            }
        };
    }

    private static function plainTextRule(): \Closure
    {
        return static function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_string($value) && $value !== strip_tags($value)) {
                $fail('Usá texto plano, sin HTML.');
            }
        };
    }

    /** @return array<string, mixed> */
    private function mediaRules(\Closure $asset, \Closure $plain, string $presence, bool $includeLogo): array
    {
        $rules = [
            'cover' => [$presence, 'nullable', 'array:url,alt,kind', 'required_array_keys:url,alt,kind'],
            'gallery' => [$presence, 'array', 'list', 'max:100'],
            'gallery.*' => ['required', 'array:url,alt,kind'],
            'documents' => [$presence, 'array', 'list', 'max:30'],
            'documents.*' => ['required', 'array:title,url'],
            'documents.*.title' => ['required', 'string', 'max:160', $plain],
            'documents.*.url' => ['required', 'string', 'max:2048', $asset],
            'videos' => $presence === 'present'
                ? ['sometimes', 'nullable', 'array', 'list', 'max:10']
                : ['sometimes', 'array', 'list', 'max:10'],
            'videos.*' => ['required', 'array:title,url,poster,duration_seconds'],
            'videos.*.title' => ['required', 'string', 'max:160', $plain],
            'videos.*.url' => ['required', 'string', 'max:2048', $asset],
            'videos.*.poster' => ['required', 'string', 'max:2048', $asset],
            'videos.*.duration_seconds' => ['required', 'integer', 'min:1', 'max:7200'],
        ];
        $prefixes = ['cover', 'gallery.*'];
        if ($includeLogo) {
            $rules['logo'] = [$presence, 'nullable', 'array:url,alt', 'required_array_keys:url,alt'];
            $prefixes[] = 'logo';
        }
        foreach ($prefixes as $prefix) {
            $rules[$prefix.'.url'] = ['required_with:'.$prefix, 'string', 'max:2048', $asset];
            $rules[$prefix.'.alt'] = ['required_with:'.$prefix, 'string', 'max:300', $plain];
            if ($prefix !== 'logo') {
                $rules[$prefix.'.kind'] = ['required_with:'.$prefix, Rule::in(['PHOTO', 'RENDER'])];
            }
        }

        return $rules;
    }

    /**
     * @param  array<int, array<string, mixed>>  $videos
     * @return list<array{title: string, url: string, poster: string, duration_seconds: int}>
     */
    private static function normalizeVideos(array $videos): array
    {
        return array_values(array_map(static fn (array $video): array => [
            'title' => (string) $video['title'],
            'url' => (string) $video['url'],
            'poster' => (string) $video['poster'],
            'duration_seconds' => (int) $video['duration_seconds'],
        ], $videos));
    }

    /** @return array{upload_url: string, public_url: string, upload_token: string, key: string, headers: array<string, mixed>, expires_in_seconds: int} */
    public function createUploadUrl(Project $project, string $tenantPublicId, string $filename, string $mimeType, int $fileSize): array
    {
        if (! isset(self::ALLOWED_MIME_TYPES[$mimeType])) {
            throw ValidationException::withMessages(['mime_type' => 'Tipo de archivo no permitido.']);
        }
        $maxBytes = $mimeType === 'video/mp4' ? self::MAX_VIDEO_BYTES : self::MAX_ASSET_BYTES;
        if ($fileSize < 1 || $fileSize > $maxBytes) {
            $limitLabel = $mimeType === 'video/mp4' ? '100 MB' : '15 MB';
            throw ValidationException::withMessages(['file_size' => "El tamaño del archivo debe ser entre 1 byte y {$limitLabel}."]);
        }

        $extension = self::ALLOWED_MIME_TYPES[$mimeType];
        $assetUuid = (string) Str::uuid();
        $key = sprintf('assets/tenants/%s/projects/%s/%s.%s', $tenantPublicId, $project->public_id, $assetUuid, $extension);
        // Sign only the pending key: a reusable PUT must never overwrite an approved public object.
        $pendingKey = 'pending/'.$key;

        $diskName = 'r2';

        try {
            $disk = Storage::disk($diskName);
            $expiration = CarbonImmutable::now()->addMinutes(15);
            // shortcut: the SDK does not sign Content-Length; confirm enforces size, pending objects need lifecycle cleanup.
            $options = ['ContentType' => $mimeType, 'ContentLength' => $fileSize];

            $signed = $disk->temporaryUploadUrl($pendingKey, $expiration, $options);
            $uploadUrl = $signed['url'];
            $headers = $signed['headers'] ?? ['Content-Type' => $mimeType];
        } catch (\Throwable) {
            abort(503, 'No se pudo preparar la carga a R2. Revisá la configuración del almacenamiento.');
        }

        $baseUrl = rtrim((string) config("filesystems.disks.{$diskName}.url", self::ASSET_PREFIX), '/');
        if (! str_ends_with($baseUrl, '/assets')) {
            $publicUrl = $baseUrl.'/'.$key;
        } else {
            $pathAfterAssets = (string) preg_replace('#^assets/#', '', $key);
            $publicUrl = $baseUrl.'/'.$pathAfterAssets;
        }
        abort_unless(self::validAssetUrl($publicUrl), 503, 'La URL pública de R2 no coincide con el almacenamiento aprobado.');

        return [
            'upload_token' => Crypt::encryptString(json_encode([
                'tenant_id' => $project->tenant_id, 'project_id' => $project->id,
                'url' => $publicUrl, 'key' => $key, 'pending_key' => $pendingKey, 'mime_type' => $mimeType,
                'file_size' => $fileSize, 'expires' => $expiration->timestamp,
            ], JSON_THROW_ON_ERROR)),
            'upload_url' => $uploadUrl,
            'public_url' => $publicUrl,
            'key' => $key,
            'headers' => $headers,
            'expires_in_seconds' => 900,
        ];
    }

    /** @return array{url: string, mime_type: string, title: string} */
    public function confirmAsset(Project $project, string $url, string $mimeType, string $title, string $uploadToken): array
    {
        try {
            $ticket = json_decode(Crypt::decryptString($uploadToken), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['upload_token' => 'El comprobante de carga no es válido.']);
        }
        if ($ticket['tenant_id'] !== $project->tenant_id || $ticket['project_id'] !== $project->id
            || $ticket['url'] !== $url || $ticket['mime_type'] !== $mimeType || $ticket['expires'] < now()->timestamp) {
            throw ValidationException::withMessages(['upload_token' => 'El comprobante venció o no pertenece a este archivo y proyecto.']);
        }
        if (! isset(self::ALLOWED_MIME_TYPES[$mimeType])) {
            throw ValidationException::withMessages(['mime_type' => 'Tipo de archivo no permitido.']);
        }
        if (! self::validAssetUrl($url)) {
            throw ValidationException::withMessages(['url' => 'La URL del archivo no es válida o no pertenece al storage aprobado de Cloudflare R2.']);
        }
        if (str_contains($url, '/assets/tenants/')) {
            $tenantPublicId = DB::table('tenants')->where('id', $project->tenant_id)->value('public_id');
            $expectedSubstr = sprintf('/assets/tenants/%s/projects/%s/', $tenantPublicId, $project->public_id);
            if (! str_contains($url, $expectedSubstr)) {
                throw ValidationException::withMessages(['url' => 'El archivo no pertenece a este proyecto.']);
            }
        }

        $existing = DB::table('project_landing_assets')->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)->where('url', $url)->first();
        if ($existing !== null) {
            return ['url' => $existing->url, 'mime_type' => $existing->mime_type, 'title' => $existing->title];
        }

        $disk = Storage::disk('r2');
        $maxBytes = $mimeType === 'video/mp4' ? self::MAX_VIDEO_BYTES : self::MAX_ASSET_BYTES;
        try {
            $size = $disk->size($ticket['pending_key']);
            if ($size !== $ticket['file_size'] || $size < 1 || $size > $maxBytes) {
                throw ValidationException::withMessages(['url' => 'El tamaño del archivo subido no coincide con la carga autorizada.']);
            }
            $stream = $disk->readStream($ticket['pending_key']);
            if (! is_resource($stream)) {
                abort(503, 'No se pudo verificar el archivo en R2.');
            }
            try {
                $bytes = stream_get_contents($stream, $maxBytes + 1);
            } finally {
                fclose($stream);
            }
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable) {
            abort(503, 'No se pudo verificar el archivo en R2. Reintentá la confirmación.');
        }
        if ($bytes === false || strlen($bytes) !== $size || (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== $mimeType) {
            throw ValidationException::withMessages(['mime_type' => 'El contenido del archivo no coincide con el tipo autorizado.']);
        }
        try {
            abort_unless($disk->put($ticket['key'], $bytes, ['ContentType' => $mimeType]), 503, 'No se pudo aprobar el archivo en R2.');
        } catch (\Throwable) {
            abort(503, 'No se pudo aprobar el archivo en R2. Reintentá la confirmación.');
        }

        DB::table('project_landing_assets')->updateOrInsert(
            [
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'url' => $url,
            ],
            [
                'mime_type' => $mimeType,
                'title' => $title,
            ]
        );

        try {
            $disk->delete($ticket['pending_key']);
        } catch (\Throwable) {
            // Lifecycle cleanup handles leftovers; cleanup failure must not invalidate an approved asset.
        }

        return [
            'url' => $url,
            'mime_type' => $mimeType,
            'title' => $title,
        ];
    }

    public function deleteAsset(Project $project, string $url): bool
    {
        $landing = DB::table('project_landing')
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->first();

        if ($landing !== null && is_string($landing->content) && str_contains($landing->content, $url)) {
            throw ValidationException::withMessages([
                'url' => 'No podés eliminar un archivo que está siendo utilizado en la landing del proyecto.',
            ]);
        }

        return (bool) DB::table('project_landing_assets')
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('url', $url)
            ->delete();
    }
}
