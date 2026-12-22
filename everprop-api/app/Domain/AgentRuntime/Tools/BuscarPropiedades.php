<?php

namespace App\Domain\AgentRuntime\Tools;

use Illuminate\Database\Query\Builder;

final class BuscarPropiedades implements AgentTool
{
    public const TRACE_FILTERS = [
        'operation', 'category', 'bedrooms', 'city', 'neighborhood',
        'project', 'location', 'query', 'project_id', 'unit_code',
    ];

    public function __construct(private readonly PublicInventory $inventory) {}

    public function name(): string
    {
        return 'buscar_propiedades';
    }

    public function description(): string
    {
        return 'Busca propiedades publicadas en el catálogo actual. Usala antes de mencionar cualquier propiedad. '
            .'Filtrá por neighborhood (barrio o zona específica, ej. "Los Arenales", "Chijra"), '
            .'location (búsqueda unificada por ciudad, barrio, dirección o nombre de proyecto/loteo), '
            .'project (nombre de proyecto, ej. "Huasi" o "Colinas"), '
            .'query (texto libre por proyecto, dirección de proyecto, título, ciudad o barrio), '
            .'city (solo ciudad), category, operation, bedrooms (cantidad exacta de dormitorios indicada por el visitante), project_id, unit_code (código exacto) o limit. '
            .'Sin unit_code, devuelve projects y zones. Los rangos en m² del proyecto corresponden a lotes. Para la superficie de una unidad identificada de otra categoría, usá consultar_propiedad. Respondé por proyecto sin mencionar códigos. '
            .'No devuelve precios ni disponibilidad: figurar en el catálogo no confirma que esté disponible.';
    }

    public function schema(): array
    {
        return [
            'type' => 'object', 'additionalProperties' => false, 'required' => [],
            'properties' => [
                'operation' => ['type' => 'string', 'enum' => ['SALE', 'RENT']],
                'category' => ['type' => 'string', 'enum' => ['LOT', 'GARAGE', 'LOCAL', 'TRADITIONAL', 'APARTMENT', 'HOUSE']],
                'bedrooms' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 65535],
                'city' => ['type' => 'string', 'maxLength' => 160, 'minLength' => 2],
                'neighborhood' => ['type' => 'string', 'maxLength' => 160, 'minLength' => 2],
                'project' => ['type' => 'string', 'maxLength' => 160, 'minLength' => 2],
                'location' => ['type' => 'string', 'maxLength' => 160, 'minLength' => 2],
                'query' => ['type' => 'string', 'maxLength' => 160, 'minLength' => 2],
                'project_id' => ['type' => 'string', 'format' => 'uuid'],
                'unit_code' => ['type' => 'string', 'maxLength' => 80, 'minLength' => 1],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => PublicInventory::PAGE_MAX],
            ],
        ];
    }

    public function mutating(): bool
    {
        return false;
    }

    public function execute(ToolContext $context, array $arguments, ToolExecutions $executions): array
    {
        $bedroomSearch = isset($arguments['bedrooms']);
        $query = $this->inventory->query($context->tenantId, $context->channelType === 'WEB_CHAT')
            ->when(isset($arguments['operation']), fn ($q) => $q->where('p.operation', $arguments['operation']))
            ->when(isset($arguments['category']), fn ($q) => $q->where('p.category', $arguments['category']))
            ->when($bedroomSearch, fn ($q) => $q->where('p.bedrooms', $arguments['bedrooms']))
            ->when(isset($arguments['city']), fn ($q) => $this->whereLikeAny($q, ['p.city'], $this->needles((string) $arguments['city'])))
            ->when(isset($arguments['neighborhood']), fn ($q) => $this->whereLikeAny($q, ['p.neighborhood', 'pr.address'], $this->needles((string) $arguments['neighborhood'])))
            ->when(isset($arguments['project']), fn ($q) => $this->whereLikeAny($q, ['pr.name'], $this->needles((string) $arguments['project'])))
            ->when(isset($arguments['location']), fn ($q) => $this->whereLikeAny($q, ['pr.name', 'pr.address', 'p.city', 'p.neighborhood'], $this->needles((string) $arguments['location'])))
            ->when(isset($arguments['query']), function ($q) use ($arguments): void {
                // EVP-200: never match against description or price/status fields (would act as a price/financing oracle).
                $this->whereLikeAny($q, ['pr.name', 'pr.address', 'p.title', 'p.city', 'p.neighborhood'], $this->needles((string) $arguments['query']));
            })
            ->when(isset($arguments['project_id']), fn ($q) => $q->where('pr.public_id', $arguments['project_id']))
            // EVP-200: no budget filter: which units fit an amount would reveal their prices.
            ->when(isset($arguments['unit_code']), fn ($q) => $q->where('p.code', trim($arguments['unit_code'])));

        $limit = $arguments['limit'] ?? 5;
        $rows = (clone $query)->orderByDesc('p.updated_at')->orderBy('p.id')->limit($limit + 1)->get($this->inventory->columns());
        $items = $rows->take($limit)->map(fn ($property) => $this->inventory->summary($property)
            + ($bedroomSearch ? ['bedrooms' => (int) $property->bedrooms] : []));

        $result = [
            'items' => $items->values()->all(),
            'more_results' => $rows->count() > $limit, // pagination only, never stock
        ];

        if (! isset($arguments['unit_code'])) {
            $result += $this->inventory->catalogueSummary($query);
        }

        return $result;
    }

    /** @return list<string> */
    private function needles(string $raw): array
    {
        $collapsed = (string) preg_replace('/\s+/u', ' ', trim($raw));
        if ($collapsed === '') {
            return [];
        }

        // Strip generic prefixes before NFKC so U+00BA ('º') is not folded into ASCII 'o' first.
        $candidates = [$collapsed];
        $stripped = trim((string) preg_replace('/^(?:barrio\s+|zona\s+|loteo\s+|b[°º]\.?\s*|b\.\s*)/iu', '', $collapsed));
        if ($stripped !== $collapsed) {
            $candidates[] = $stripped;
        }

        $needles = [];
        foreach ($candidates as $candidate) {
            $normalized = \Normalizer::normalize($candidate, \Normalizer::FORM_KC);
            $clean = (string) preg_replace('/\s+/u', ' ', trim($normalized === false ? $candidate : $normalized));
            if ($clean === '' || ($candidate !== $collapsed && mb_strlen($clean) < 2)) {
                continue;
            }
            $needles[] = '%'.addcslashes($clean, '%_\\').'%';
        }

        return array_values(array_unique($needles));
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $needles
     */
    private function whereLikeAny(Builder $q, array $columns, array $needles): void
    {
        if ($needles === []) {
            $q->whereRaw('1 = 0');

            return;
        }

        $q->where(function ($sub) use ($columns, $needles): void {
            $first = true;
            foreach ($needles as $needle) {
                foreach ($columns as $column) {
                    $first ? $sub->where($column, 'like', $needle) : $sub->orWhere($column, 'like', $needle);
                    $first = false;
                }
            }
        });
    }
}
