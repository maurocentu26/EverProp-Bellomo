<?php

namespace App\Domain\AgentRuntime\Tools;

final class BuscarPropiedades implements AgentTool
{
    public function __construct(private readonly PublicInventory $inventory) {}

    public function name(): string
    {
        return 'buscar_propiedades';
    }

    public function description(): string
    {
        return 'Busca propiedades publicadas en el catálogo actual. Usala antes de mencionar cualquier propiedad. '
            .'Filtrá por project (nombre de proyecto, ej. "Huasi" o "Colinas"), query (texto libre por proyecto, título, ciudad o barrio), '
            .'city (solo ciudad), category, operation o unit_code (código exacto). '
            .'Sin unit_code, devuelve también un resumen agrupado en projects y zones para responder consultas generales por proyecto o zona sin listar códigos internos. '
            .'No devuelve precios ni disponibilidad: figurar en el catálogo no confirma que esté disponible.';
    }

    public function schema(): array
    {
        return [
            'type' => 'object', 'additionalProperties' => false, 'required' => [],
            'properties' => [
                'operation' => ['type' => 'string', 'enum' => ['SALE', 'RENT']],
                'category' => ['type' => 'string', 'enum' => ['LOT', 'GARAGE', 'LOCAL', 'TRADITIONAL', 'APARTMENT', 'HOUSE']],
                'city' => ['type' => 'string', 'maxLength' => 160, 'minLength' => 2],
                'project' => ['type' => 'string', 'maxLength' => 160, 'minLength' => 2],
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
        $query = $this->inventory->query($context->tenantId, $context->channelType === 'WEB_CHAT')
            ->when(isset($arguments['operation']), fn ($q) => $q->where('p.operation', $arguments['operation']))
            ->when(isset($arguments['category']), fn ($q) => $q->where('p.category', $arguments['category']))
            ->when(isset($arguments['city']), fn ($q) => $q->where('p.city', 'like', '%'.addcslashes(trim($arguments['city']), '%_\\').'%'))
            ->when(isset($arguments['project']), fn ($q) => $q->where('pr.name', 'like', '%'.addcslashes(trim($arguments['project']), '%_\\').'%'))
            ->when(isset($arguments['query']), function ($q) use ($arguments): void {
                $needle = '%'.addcslashes(trim($arguments['query']), '%_\\').'%';
                // EVP-200: never match against description or price/status fields (would act as a price/financing oracle).
                $q->where(fn ($sub) => $sub
                    ->where('pr.name', 'like', $needle)
                    ->orWhere('p.title', 'like', $needle)
                    ->orWhere('p.city', 'like', $needle)
                    ->orWhere('p.neighborhood', 'like', $needle));
            })
            ->when(isset($arguments['project_id']), fn ($q) => $q->where('pr.public_id', $arguments['project_id']))
            // EVP-200: no budget filter: which units fit an amount would reveal their prices.
            ->when(isset($arguments['unit_code']), fn ($q) => $q->where('p.code', trim($arguments['unit_code'])));

        $limit = $arguments['limit'] ?? 5;
        $rows = (clone $query)->orderByDesc('p.updated_at')->orderBy('p.id')->limit($limit + 1)->get($this->inventory->columns());

        $result = [
            'items' => $rows->take($limit)->map(fn ($p) => $this->inventory->summary($p))->values()->all(),
            'more_results' => $rows->count() > $limit, // pagination only, never stock
        ];

        if (! isset($arguments['unit_code'])) {
            $result += $this->inventory->catalogueSummary($query);
        }

        return $result;
    }
}
