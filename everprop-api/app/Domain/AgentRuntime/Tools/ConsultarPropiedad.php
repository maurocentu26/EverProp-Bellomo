<?php

namespace App\Domain\AgentRuntime\Tools;

final class ConsultarPropiedad implements AgentTool
{
    public function __construct(private readonly PublicInventory $inventory) {}

    public function name(): string
    {
        return 'consultar_propiedad';
    }

    public function description(): string
    {
        return 'Devuelve el detalle publicado de una propiedad, sin precio ni disponibilidad. Si no figura en el catálogo responde NOT_FOUND. '
            .'No es un paso previo de una solicitud de visita: si el visitante ya dio un código exacto y una franja completa, usá directamente solicitar_visita.'.PublicInventory::PROPERTY_REF_HINT;
    }

    public function schema(): array
    {
        return [
            'type' => 'object', 'additionalProperties' => false, 'required' => [],
            'properties' => PublicInventory::PROPERTY_REF,
        ];
    }

    public function mutating(): bool
    {
        return false;
    }

    public function execute(ToolContext $context, array $arguments, ToolExecutions $executions): array
    {
        $property = $this->inventory->find($context->tenantId, $arguments['property_id'], $context->channelType === 'WEB_CHAT')
            ?? throw new ToolError('NOT_FOUND', 'La propiedad no está disponible.');

        return $this->inventory->detail($property);
    }
}
