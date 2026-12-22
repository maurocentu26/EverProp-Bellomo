<?php

namespace App\Domain\AgentRuntime\Tools;

/** Only selects published project identifiers for the web widget. */
final class MostrarProyectos implements AgentTool
{
    public function __construct(private readonly WidgetProjectCards $cards) {}

    public function name(): string
    {
        return 'mostrar_proyectos';
    }

    public function description(): string
    {
        return 'En el chat web, muestra fichas de uno o dos proyectos que se corresponden con la consulta. Seleccioná solo los IDs del catálogo incluido en este turno. El servidor agrega las medidas, las imágenes y las acciones que corresponden.';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['project_ids'],
            'properties' => [
                'project_ids' => ['type' => 'array', 'minItems' => 1, 'maxItems' => WidgetProjectCards::MAX_PROJECTS,
                    'items' => ['type' => 'string', 'format' => 'uuid']],
            ],
        ];
    }

    public function mutating(): bool
    {
        return false;
    }

    public function execute(ToolContext $context, array $arguments, ToolExecutions $executions): array
    {
        if ($context->channelType !== 'WEB_CHAT' || $context->actor !== 'VISITOR') {
            throw new ToolError('FORBIDDEN', 'Las fichas se muestran en el chat web del visitante.');
        }
        $ids = $this->cards->allowedIds($context->tenantId, $arguments['project_ids']);
        if ($ids === []) {
            throw new ToolError('NOT_FOUND', 'No encontré proyectos publicados para mostrar. Pedí el nombre del proyecto.');
        }

        $context->richProjectIds = array_slice(array_values(array_unique([...$context->richProjectIds, ...$ids])), 0, WidgetProjectCards::MAX_PROJECTS);

        return ['project_ids' => $context->richProjectIds];
    }
}
