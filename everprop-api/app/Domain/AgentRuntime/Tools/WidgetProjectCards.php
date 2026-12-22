<?php

namespace App\Domain\AgentRuntime\Tools;

use App\Domain\AgentRuntime\Coordinator\OutputGuard;
use App\Domain\AgentRuntime\Knowledge\KnowledgeSafety;
use App\Domain\Inventory\Enums\ProjectStatus;
use App\Domain\Inventory\Services\ProjectLanding;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Live, project-only public inventory for the web widget. Conversation metadata stores IDs only. */
final class WidgetProjectCards
{
    private const SLUG = '[a-z0-9]+(?:-[a-z0-9]+)*';

    public const MAX_PROJECTS = 2;

    public function __construct(private readonly PublicInventory $inventory, private readonly OutputGuard $guard) {}

    private function query(int $tenantId): Builder
    {
        return DB::table('projects as p')
            ->join('project_landing as l', fn ($join) => $join->on('l.project_id', '=', 'p.id')->on('l.tenant_id', '=', 'p.tenant_id'))
            ->where('p.tenant_id', $tenantId)->whereNull('p.deleted_at')
            ->whereIn('p.status', ProjectStatus::publicValues())->where('l.is_visible', true)->whereNotNull('l.slug');
    }

    /** @return list<array{id: string, name: string}> */
    public function options(int $tenantId): array
    {
        $rows = $this->query($tenantId)->orderBy('l.sort_order')->orderBy('p.public_id')->limit(25)
            ->get(['p.public_id', 'p.name', 'l.slug']);

        return array_values($this->references($tenantId, $rows));
    }

    /** @return array{id: string, name: string}|null */
    public function uniqueNamedProject(int $tenantId, string $name): ?array
    {
        $rows = $this->query($tenantId)->where('p.name', $name)->limit(2)->get(['p.public_id', 'p.name', 'l.slug']);

        return $rows->count() === 1 ? ($this->references($tenantId, $rows)[$rows->first()->public_id] ?? null) : null;
    }

    /**
     * @param  list<string>  $requested
     * @return list<string>
     */
    public function allowedIds(int $tenantId, array $requested): array
    {
        $requested = $this->ids($requested);
        $rows = $this->query($tenantId)->whereIn('p.public_id', $requested)->get(['p.public_id', 'p.name', 'l.slug']);

        return array_values(array_intersect($requested, array_keys($this->references($tenantId, $rows))));
    }

    /** Resolve untrusted page hints without retaining the URL or the unit identifier. */
    public function pageProject(int $tenantId, ?string $path, ?string $property): ?string
    {
        if ($path === null && $property === null) {
            return null;
        }
        $query = $this->query($tenantId);
        if ($path !== null) {
            if (preg_match('#\A/proyectos/('.self::SLUG.')/?\z#', $path, $match) !== 1) {
                return null;
            }
            $query->where('l.slug', $match[1]);
        }
        if ($property !== null) {
            if (! Str::isUuid($property)) {
                return null;
            }
            $project = $this->inventory->query($tenantId, true)->where('p.public_id', $property)->value('p.project_id');
            if ($project === null) {
                return null;
            }
            $query->where('p.id', $project);
        }

        return $query->value('p.public_id');
    }

    /** @return array{id: string, name: string}|null */
    public function currentPage(ToolContext $context): ?array
    {
        $metadata = DB::table('messages')->where('tenant_id', $context->tenantId)->where('conversation_id', $context->conversationId)
            ->where('channel_account_id', $context->channelAccountId)->where('sequence', $context->inputSequence)
            ->where('direction', 'INBOUND')->where('sender_type', 'CONTACT')->value('metadata_json');
        $id = (json_decode((string) $metadata, true) ?: [])['current_project_id'] ?? null;
        if (! is_string($id) || ! Str::isUuid($id)) {
            return null;
        }

        $rows = $this->query($context->tenantId)->where('p.public_id', $id)->get(['p.public_id', 'p.name', 'l.slug']);

        return $this->references($context->tenantId, $rows)[$id] ?? null;
    }

    /**
     * The caller selects messages visible to the current session. Hydrate their references in
     * scoped batches and omit projects unpublished since the reply was sent.
     *
     * @param  iterable<object>  $messages
     * @return array<int, list<array<string, mixed>>>
     */
    public function forMessages(int $tenantId, iterable $messages): array
    {
        $bySequence = [];
        foreach ($messages as $message) {
            if ($message->direction === 'OUTBOUND' && $message->sender_type === 'BOT') {
                $ids = $this->ids((json_decode((string) $message->metadata_json, true) ?: [])['rich_project_ids'] ?? null);
                if ($ids !== []) {
                    $bySequence[(int) $message->sequence] = $ids;
                }
            }
        }
        if ($bySequence === []) {
            return [];
        }

        $projects = $this->query($tenantId)->whereIn('p.public_id', array_unique(array_merge(...array_values($bySequence))))
            ->get(['p.id', 'p.public_id', 'p.name', 'p.city', 'p.province', 'p.status', 'l.slug', 'l.content']);
        $contents = [];
        $texts = $projects->pluck('name')->all();
        foreach ($projects as $row) {
            $decoded = json_decode($row->content, true);
            $content = $contents[$row->id] = is_array($decoded) ? $decoded : [];
            array_push($texts, $row->city, $row->province, $content['slogan'] ?? null, $content['description'] ?? null,
                ...array_values(array_slice((array) ($content['features'] ?? []), 0, 6)));
            foreach ($this->imageEntries($content) as $image) {
                if (is_array($image)) {
                    $texts[] = $image['alt'] ?? null;
                }
            }
            foreach ($this->nearbyEntries($content) as $point) {
                $texts[] = $point['name'] ?? null;
            }
        }
        $codes = $this->unitCodes($tenantId, $texts);
        $references = $this->references($tenantId, $projects, $codes);
        $assets = DB::table('project_landing_assets')->where('tenant_id', $tenantId)->whereIn('project_id', $projects->pluck('id'))
            ->get(['project_id', 'url', 'mime_type'])->groupBy('project_id');
        $cards = [];
        foreach ($projects as $row) {
            $ref = $references[$row->public_id] ?? null;
            if ($ref !== null) {
                $cards[$ref['id']] = $this->card($row, $ref, $contents[$row->id],
                    $assets->get($row->id, collect())->pluck('mime_type', 'url')->all(), $codes);
            }
        }

        return array_map(static fn (array $ids): array => array_values(array_filter(
            array_map(static fn (string $id): ?array => $cards[$id] ?? null, $ids),
        )), $bySequence);
    }

    /**
     * @param  array{id: string, name: string}  $ref
     * @param  array<string, mixed>  $content
     * @param  array<string, string>  $assets
     * @param  list<string>  $codes
     * @return array<string, mixed>
     */
    private function card(object $row, array $ref, array $content, array $assets, array $codes): array
    {
        $images = [];
        foreach ($this->imageEntries($content) as $image) {
            $url = is_array($image) ? ($image['url'] ?? null) : null;
            if ($this->approvedAsset($url, $assets, ['image/avif', 'image/jpeg', 'image/png', 'image/webp'])) {
                $images[$url] = ['url' => $url, 'alt' => $this->publicText($image['alt'] ?? null, 120, $codes) ?? $ref['name']];
            }
            if (count($images) === 6) {
                break;
            }
        }
        $plans = null;
        foreach ((array) ($content['documents'] ?? []) as $document) {
            $url = is_array($document) ? ($document['url'] ?? null) : null;
            if ($this->approvedAsset($url, $assets, ['application/pdf'])
                && is_string($document['title'] ?? null) && preg_match('/\bplanos?\b/iu', $document['title']) === 1) {
                $plans = $url;
                break;
            }
        }
        $from = $content['lot_size']['from_m2'] ?? null;
        $to = $content['lot_size']['to_m2'] ?? null;
        $size = is_int($from) && $from > 0 && ($to === null || (is_int($to) && $to >= $from))
            ? ['from' => $from, 'to' => $to] : null;
        $covered = $content['chat_details']['covered_area_m2'] ?? null;
        $delivery = $content['chat_details']['delivery_month'] ?? null;
        $mapsUrl = $content['maps_url'] ?? null;
        $map = config('conversations.web_map_provider') === 'openstreetmap'
            ? $this->coordinates($content['coordinates'] ?? null) : null;
        $nearby = [];
        foreach ($this->nearbyEntries($content) as $point) {
            $pointCoordinates = $this->coordinates($point);
            $name = $this->publicText($point['name'] ?? null, 120, $codes, allowLabelNumbers: true);
            $category = $point['category'] ?? null;
            if ($pointCoordinates !== null && $name !== null && in_array($category, ['SCHOOL', 'HEALTHCARE', 'ACCESS'], true)) {
                $nearby[] = $pointCoordinates + ['name' => $name, 'category' => $category];
            }
        }

        return $ref + [
            'path' => '/proyectos/'.$row->slug,
            'slogan' => $this->publicText($content['slogan'] ?? null, 120, $codes),
            'description' => $this->publicText($content['description'] ?? null, 400, $codes),
            'city' => $this->publicText($row->city, 120, $codes),
            'province' => $this->publicText($row->province, 120, $codes),
            'area_m2' => $size,
            'covered_area_m2' => is_numeric($covered) && is_finite((float) $covered) && (float) $covered > 0 ? (float) $covered : null,
            'delivery_month' => is_string($delivery) && preg_match('/\A[1-9]\d{3}-(?:0[1-9]|1[0-2])\z/', $delivery) === 1 ? $delivery : null,
            'location' => [
                'map' => $map,
                'link' => is_string($mapsUrl) && ProjectLanding::validMapsUrl($mapsUrl) ? $mapsUrl : null,
                'nearby' => $nearby,
            ],
            'construction' => match ($row->status) {
                ProjectStatus::UNDER_CONSTRUCTION->value => 'En obra',
                ProjectStatus::COMPLETED->value => 'Obra terminada',
                default => null,
            },
            'amenities' => array_values(array_filter(array_map(
                fn (mixed $feature): ?string => $this->publicText($feature, 120, $codes),
                array_slice((array) ($content['features'] ?? []), 0, 6),
            ))),
            'images' => array_values($images),
            'plans_url' => $plans,
        ];
    }

    /**
     * @param  array<string, mixed>  $content
     * @return array<int|string, mixed>
     */
    private function imageEntries(array $content): array
    {
        return [$content['cover'] ?? null, ...(array) ($content['gallery'] ?? [])];
    }

    /**
     * @param  array<string, mixed>  $content
     * @return list<array<string, mixed>>
     */
    private function nearbyEntries(array $content): array
    {
        $nearby = $content['chat_details']['nearby'] ?? null;

        return is_array($nearby) ? array_values(array_filter(array_slice($nearby, 0, 8), is_array(...))) : [];
    }

    /** @return array{lat: float, lng: float}|null */
    private function coordinates(mixed $input): ?array
    {
        if (! is_array($input) || ! is_numeric($input['lat'] ?? null) || ! is_numeric($input['lng'] ?? null)) {
            return null;
        }
        $lat = (float) $input['lat'];
        $lng = (float) $input['lng'];

        return is_finite($lat) && is_finite($lng) && abs($lat) <= 85.051129 && abs($lng) <= 180
            ? ['lat' => $lat, 'lng' => $lng] : null;
    }

    /**
     * @param  Collection<int, \stdClass>  $rows
     * @param  list<string>|null  $codes
     * @return array<string, array{id: string, name: string}>
     */
    private function references(int $tenantId, Collection $rows, ?array $codes = null): array
    {
        $codes ??= $this->unitCodes($tenantId, $rows->pluck('name')->all());
        $references = [];
        foreach ($rows as $row) {
            $name = $this->publicText($row->name, 160, $codes, allowLabelNumbers: true);
            if ($name !== null && preg_match('#\A'.self::SLUG.'\z#', $row->slug) === 1) {
                $id = (string) $row->public_id;
                $references[$id] = ['id' => $id, 'name' => $name];
            }
        }

        return $references;
    }

    /**
     * @param  array<int, mixed>  $texts
     * @return list<string>
     */
    private function unitCodes(int $tenantId, array $texts): array
    {
        $candidates = [];
        foreach ($texts as $text) {
            if (is_string($text)) {
                foreach ($this->guard->codeCandidates($text) as $code) {
                    $candidates[$code] = $code;
                }
            }
        }

        $codes = [];
        foreach (array_chunk($candidates, 1000) as $batch) {
            foreach (DB::table('properties')->where('tenant_id', $tenantId)->whereIn('code', $batch)->pluck('code') as $code) {
                $codes[] = (string) $code;
            }
        }

        return $codes;
    }

    /** @param list<string> $codes */
    private function publicText(mixed $value, int $max, array $codes, bool $allowLabelNumbers = false): ?string
    {
        if (! is_string($value) || trim($value) === '' || $value !== strip_tags($value)
            || KnowledgeSafety::hasInstructions($value) || $this->guard->namesUnitCode($value, $codes, '')) {
            return null;
        }

        $facts = [];
        if ($allowLabelNumbers) {
            // A published name can contain numbers. Separate them so they cannot back a phone number.
            if (preg_match_all('/(?<![\p{L}\p{N}])\d{1,7}(?![\p{L}\p{N}])/u', $value, $numbers) > 0) {
                $facts[] = ['description' => implode(', ', $numbers[0]), 'summary_only' => true];
            }
        }
        $violations = $this->guard->check($value, [], [], facts: $facts);
        if ($allowLabelNumbers) {
            $violations = array_diff($violations, ['UNSUPPORTED_UNIT']);
        }

        return $violations === [] ? Str::limit(trim($value), $max) : null;
    }

    /**
     * @param  array<string, string>  $assets
     * @param  list<string>  $types
     *
     * @phpstan-assert-if-true string $url
     */
    private function approvedAsset(mixed $url, array $assets, array $types): bool
    {
        return is_string($url) && ProjectLanding::validAssetUrl($url) && in_array($assets[$url] ?? null, $types, true);
    }

    /** @return list<string> */
    private function ids(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_unique(array_map('strtolower', array_filter(
            array_slice($value, 0, self::MAX_PROJECTS), static fn (mixed $id): bool => is_string($id) && Str::isUuid($id),
        ))));
    }
}
