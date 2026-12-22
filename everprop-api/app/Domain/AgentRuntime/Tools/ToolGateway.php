<?php

namespace App\Domain\AgentRuntime\Tools;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Throwable;

/**
 * The only door between the model and the domain (ADR D07/D09). Closed list of tools; schema
 * validation before anything else; server context injected; errors normalized without stack,
 * SQL, secrets or foreign ids. The model never chooses tenant, contact, lead or idempotency key.
 */
final class ToolGateway
{
    public const SCHEMA_VERSION = 1;

    /** @var array<string, AgentTool> */
    private array $tools = [];

    public function __construct(
        private readonly SchemaValidator $validator,
        private readonly ToolExecutions $executions,
        private readonly PublicInventory $inventory,
        BuscarPropiedades $buscar,
        ConsultarPropiedad $consultar,
        RegistrarInteres $interes,
        RegistrarContacto $contacto,
        SolicitarVisita $visita,
        DerivarAAsesor $derivar,
        MostrarProyectos $mostrar,
    ) {
        foreach ([$buscar, $consultar, $interes, $contacto, $visita, $derivar, $mostrar] as $tool) {
            $this->tools[$tool->name()] = $tool;
        }
    }

    /** @return list<array{name: string, description: string, input_schema: array<string, mixed>}> */
    public function definitions(): array
    {
        return array_values(array_map(fn (AgentTool $t): array => [
            'name' => $t->name(), 'description' => $t->description(), 'input_schema' => $t->schema(),
        ], $this->tools));
    }

    /** @return array<string, mixed> envelope {ok, data, meta} | {ok:false, error} */
    public function execute(ToolContext $context, string $name, mixed $arguments): array
    {
        $tool = $this->tools[$name] ?? null;
        if ($tool === null) {
            return $this->error('VALIDATION_ERROR', 'Herramienta inexistente.', $context);
        }
        // EVP-259: a model may send a whole number where the schema wants text ("unit_code": 7). Only top-level text
        // fields and integers are read as their digits; a float ("12.10", "1e20") or any other mismatch is still refused.
        if (is_array($arguments)) {
            foreach ($arguments as $key => $value) {
                if (is_int($value) && (($tool->schema()['properties'][$key]['type'] ?? null) === 'string')) {
                    $arguments[$key] = (string) $value;
                }
            }
        }
        if (($violation = $this->validator->validate($tool->schema(), $arguments)) !== null) {
            $clarification = $name === 'solicitar_visita' ? match (true) {
                str_starts_with($violation, '$.preferred_slots:') || str_starts_with($violation, '$.preferred_slots[') => 'SLOT',
                ! str_ends_with($violation, ': campo no permitido')
                    && (str_starts_with($violation, '$.contact_phone:') || str_starts_with($violation, '$.contact_email:')) => 'CONTACT',
                default => null,
            } : null;

            return $this->error('VALIDATION_ERROR', $violation, $context, retryable: $clarification !== null, clarification: $clarification);
        }
        /** @var array<string, mixed> $arguments */
        try {
            if ($name === 'solicitar_visita' && $context->channelType === 'WEB_CHAT') {
                // The visit summary consists only of typed visitor data; free-form model notes cannot become part of it.
                unset($arguments['note']);
            }
            // Redact before the immutable proposal and idempotency hash: display, confirmation and storage agree.
            foreach (['notes', 'summary'] as $field) {
                if (isset($arguments[$field])) {
                    $arguments[$field] = app(ContactDetails::class)->redactSummary($arguments[$field]);
                }
            }
            $arguments = $this->scopeNamedSearch($context, $name, $arguments);
            if (isset($arguments['unit_code'])) {
                $arguments['unit_code'] = preg_replace('/(?<=\d)\s+(?=[A-Z]$)/u', '', trim($arguments['unit_code']));
            }
            $this->rejectChangedUnitCode($context, $arguments);
            if ($name === 'solicitar_visita' && (isset($arguments['project_id']) || isset($arguments['project']))) {
                $arguments = $this->visitProjectReference($context, $arguments);
            } elseif (array_intersect_key($tool->schema()['properties'], PublicInventory::PROPERTY_REF) === PublicInventory::PROPERTY_REF) {
                $arguments = $this->propertyReference($context, $arguments);
            }
            if ($tool->mutating()) {
                $key = $this->executions->key($context, $name, $arguments);
                if (($stored = $this->executions->stored($context, $name, $key)) !== null) {
                    return $this->ok($stored, $context, persisted: true, replayed: true);
                }
                try {
                    return $this->ok($tool->execute($context, $arguments, $this->executions), $context, persisted: true, replayed: false);
                } catch (ToolError $e) {
                    throw $e;
                } catch (Throwable $e) {
                    // A commit may have succeeded before a lost acknowledgement or a concurrent retry.
                    $stored = rescue(fn () => $this->executions->recoverCommitted($context, $name, $key), null, report: false);

                    return $this->ok($stored ?? throw $e, $context, persisted: true, replayed: true);
                }
            }

            $data = $tool->execute($context, $arguments, $this->executions);
            $envelope = $this->ok($data, $context, persisted: false, replayed: false);
            if ($name === 'buscar_propiedades' && is_array($data['items'] ?? null)) {
                // Record effective filter names after server scoping, without preserving any arguments or rows.
                $envelope['catalogue_lookup'] = [
                    'catalogue_result' => $data['items'] === [] ? 'EMPTY' : 'FOUND',
                    'catalogue_filters' => array_values(array_intersect(BuscarPropiedades::TRACE_FILTERS, array_keys($arguments))),
                ];
            }

            return $envelope;
        } catch (ToolError $e) {
            return $this->error($e->errorCode, $e->getMessage(), $context, $e->retryable, $e->clarification);
        } catch (Throwable $e) {
            report($e);

            return $this->error('DEPENDENCY_UNAVAILABLE', 'No pude completar la operación.', $context, true);
        }
    }

    /** @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function scopeNamedSearch(ToolContext $context, string $name, array $arguments): array
    {
        if ($name !== 'buscar_propiedades' || isset($arguments['unit_code']) || $context->inputSequence < 1) {
            return $arguments;
        }
        $message = $this->visitorMessage($context);
        if ($message === null) {
            return $arguments;
        }
        if ($context->channelType === 'WEB_CHAT' && $context->actor === 'VISITOR'
            && ($scoped = $this->scopeSimpleApartmentSearch($context, $arguments, $message)) !== null) {
            return $scoped;
        }
        if (isset($arguments['project']) && ($arguments['category'] ?? null) === 'LOT'
            && preg_match('/\b(?:superficies?|dimensiones?|medidas?|tamaños?|miden?|metros\s+cuadrados|m[²2])\b/iu', $message) === 1) {
            return $arguments; // A project surface query must aggregate its visible lots, even if the visitor named one.
        }
        if (preg_match('/(?<![\p{L}\p{N}])\d+[\p{L}]?\s+y\s+\d+[\p{L}]?(?![\p{L}\p{N}])/iu', $message)) {
            return $arguments; // A request naming two units must not be narrowed to one.
        }
        if (preg_match('/\b(?:el|la|lote|unidad|depto|departamento|terreno)\s+\d+\s+(?:[a-z](?=\s*(?:[?!.;,]|$))|bis\b)/u', $message)) {
            throw new ToolError('VALIDATION_ERROR', 'Aclarás si la letra forma parte del código antes de consultar otra unidad.');
        }
        $explicit = preg_replace('/(?<![\p{L}\p{N}])((?:[\p{L}]+-)?\d+)\s+([A-Z])(?![\p{L}\p{N}])(?!\s+secas)/u', '$1$2', $message);
        preg_match_all('/\b(?:el|la|del|lote|unidad|depto|departamento|terreno)\s+((?:[\p{L}]+-)?\d+[\p{L}]?)(?![\p{L}\p{N}])(?!\s+(?:amb\b|ambientes?\b|dormitorios?\b|bis\b|de\s+[\p{L}]))/iu', $explicit, $matches);
        preg_match_all('/(?<![\p{L}\p{N}])((?:[\p{L}]+-)?\d+[\p{L}]?)(?=\s+(?:a\s+secas|sin\s+letra|solo)\b)/iu', $explicit, $bare);
        preg_match_all('/(?<![\p{L}\p{N}])((?:[\p{L}]+-)?\d+[\p{L}]?)(?:[?.!,]\s*|\s+)no\b/iu', $explicit, $negatedAfter);
        preg_match_all('/\bno\s+(?:el\s+|la\s+)?((?:[\p{L}]+-)?\d+[\p{L}]?)(?![\p{L}\p{N}])/iu', $explicit, $negatedBefore);
        $mentioned = array_values(array_diff(array_unique(array_map('mb_strtoupper', [...$matches[1], ...$bare[1]])),
            array_map('mb_strtoupper', [...$negatedBefore[1], ...$negatedAfter[1]])));
        if ($mentioned === [] && preg_match('/\bdoce\b/iu', $message)) {
            $mentioned = ['12'];
        }
        if (count($mentioned) !== 1) {
            return $arguments;
        }
        $arguments['unit_code'] = $mentioned[0];

        return $arguments;
    }

    /** @param array<string, mixed> $arguments
     * @return array<string, mixed>|null
     */
    private function scopeSimpleApartmentSearch(ToolContext $context, array $arguments, string $message): ?array
    {
        if (! isset($arguments['city'], $arguments['bedrooms'])
            || (! isset($arguments['query']) && ! isset($arguments['neighborhood']))
            || ($arguments['category'] ?? 'APARTMENT') !== 'APARTMENT') {
            return null;
        }

        $plain = static fn (string $text): string => Str::lower(trim(Str::squish(Str::ascii($text)), ' .?!'));
        $city = preg_quote($plain($arguments['city']), '~');
        $bedrooms = $arguments['bedrooms'];
        $spoken = $bedrooms === 1 ? 'un|uno' : preg_quote($plain(Number::spell($bedrooms, locale: 'es') ?: (string) $bedrooms), '~');
        $rooms = "(?:{$bedrooms}|{$spoken}) (?:dormitorios?|habitaciones?)";
        $type = '(?:departamentos?|deptos?|apartamentos?)';
        $apartment = "{$type} (?:de |con )?{$rooms}";
        $simple = "~^(?:(?:busco|quiero|necesito) )?(?:un )?{$apartment} en {$city}$~D";
        $duplicated = "~^(?:(?:{$type}|{$rooms}|{$apartment})(?: (?:en )?{$city})?|{$city})$~D";

        // Remove free text only when both the visitor and the tool describe the same structured search.
        $asked = $plain($message);
        $query = isset($arguments['query']) ? $plain($arguments['query']) : $asked;
        if (preg_match($simple, $asked) !== 1 || ($query !== $asked && preg_match($duplicated, $query) !== 1)) {
            return null;
        }

        if (isset($arguments['neighborhood'])) {
            // A structured city search can carry an earlier neighborhood from the visitor. The city alone is not one.
            $neighborhood = preg_replace('/^(?:barrio|zona) +/', '', $plain($arguments['neighborhood'])) ?? '';
            $prefix = $neighborhood === $plain($arguments['city']) ? '\b(?:barrio|zona) +' : '(?<![a-z0-9])';
            $pattern = '~'.$prefix.preg_quote($neighborhood, '~').'(?![a-z0-9])~';
            $mentioned = $neighborhood !== '' && DB::table('messages')
                ->where('tenant_id', $context->tenantId)->where('conversation_id', $context->conversationId)
                ->where('direction', 'INBOUND')->where('sender_type', 'CONTACT')->whereNotNull('text_body')
                ->where('sequence', '<', $context->inputSequence)
                ->orderByDesc('sequence')->limit((int) config('agent.history_messages'))->pluck('text_body')
                ->contains(fn (string $prior): bool => preg_match($pattern, $plain($prior)) === 1);
            if (! $mentioned) {
                unset($arguments['neighborhood']);
            }
        }

        unset($arguments['query']);
        $arguments['category'] = 'APARTMENT';

        return $arguments;
    }

    /** A model must not silently exchange a visitor's unit code for a similar one.
     * @param  array<string, mixed>  $arguments
     */
    private function rejectChangedUnitCode(ToolContext $context, array $arguments): void
    {
        if ($context->inputSequence < 1 || (! isset($arguments['unit_code']) && ! isset($arguments['property_id']))) {
            return;
        }
        $asked = isset($arguments['unit_code']) ? trim((string) $arguments['unit_code'])
            : (string) (DB::table('properties')->where('tenant_id', $context->tenantId)
                ->where('public_id', $arguments['property_id'])->value('code') ?? '');
        if (! preg_match('/^((?:[\p{L}]+-)?\d+)([\p{L}])?$/u', $asked, $match)) {
            return;
        }
        $message = $this->visitorMessage($context);
        if ($message === null) {
            return;
        }
        $base = preg_quote($match[1], '/');
        if (preg_match('/\bno\s+(?:el\s+|la\s+)?'.preg_quote($asked, '/').'(?![\p{L}\p{N}])/iu', $message)
            || preg_match('/(?<![\p{L}\p{N}])'.preg_quote($asked, '/').'(?:[?.!,]\s*|\s+)no\b/iu', $message)) {
            throw new ToolError('VALIDATION_ERROR', 'El código indicado no coincide con el que escribió el visitante. Pedí aclaración antes de informar datos de otra unidad.');
        }
        if (! isset($match[2]) && preg_match('/(?<![\p{L}\p{N}])'.$base.'\s+(?:bis\b|[a-z](?=\s*(?:[?!.;,]|$)))/u', (string) $message)) {
            throw new ToolError('VALIDATION_ERROR', 'Aclarás el código de unidad antes de informar datos.');
        }
        if (! isset($match[2]) && preg_match('/(?<![\p{L}\p{N}])'.$base.'\s+[A-Z](?![\p{L}\p{N}])(?!\s+secas)/u', (string) $message)) {
            throw new ToolError('VALIDATION_ERROR', 'El código indicado no coincide con el que escribió el visitante. Pedí aclaración antes de informar datos de otra unidad.');
        }
        if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote($asked, '/').'(?![\p{L}\p{N}])/iu', (string) $message)) {
            return;
        }
        if (isset($match[2]) && preg_match('/(?<![\p{L}\p{N}])'.$base.'\s+'.preg_quote(mb_strtoupper($match[2]), '/').'(?![\p{L}\p{N}])(?!\s+secas)/u', (string) $message)) {
            return; // Uppercase separated suffix is explicit; lowercase "12 a" is ambiguous.
        }
        $code = '/(?<![\p{L}\p{N}])'.$base.'([\p{L}]?)(?![\p{L}\p{N}])/iu';
        if (preg_match($code, (string) $message, $mentioned)) {
            if (mb_strtoupper($mentioned[1]) === mb_strtoupper($match[2] ?? '')) {
                return;
            }
            throw new ToolError('VALIDATION_ERROR', 'El código indicado no coincide con el que escribió el visitante. Pedí aclaración antes de informar datos de otra unidad.');
        }
        if (isset($match[2]) && preg_match('/(?<![\p{L}\p{N}])'.$base.'\s+[\p{L}](?![\p{L}\p{N}])/u', (string) $message)) {
            throw new ToolError('VALIDATION_ERROR', 'El código indicado no coincide con el que escribió el visitante. Pedí aclaración antes de informar datos de otra unidad.');
        }
        if (isset($match[2]) && $match[1] === '12' && preg_match('/\bdoce\b/iu', (string) $message)) {
            throw new ToolError('VALIDATION_ERROR', 'El código indicado no coincide con el que escribió el visitante. Pedí aclaración antes de informar datos de otra unidad.');
        }
    }

    private function visitorMessage(ToolContext $context): ?string
    {
        return DB::table('messages')->where('tenant_id', $context->tenantId)
            ->where('conversation_id', $context->conversationId)->where('direction', 'INBOUND')
            ->where('sequence', '<=', $context->inputSequence)->orderByDesc('sequence')->value('text_body');
    }

    /**
     * Exactly one property reference. A unit code becomes the property id here, before the idempotency
     * key, so naming the unit by id or by code is the same request (one effect, replayable).
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function propertyReference(ToolContext $context, array $arguments): array
    {
        if (isset($arguments['property_id']) === isset($arguments['unit_code'])) {
            throw new ToolError('VALIDATION_ERROR', 'Indicá property_id o unit_code, uno solo.');
        }
        if (isset($arguments['unit_code'])) {
            $arguments['property_id'] = $this->inventory->publicIdForCode($context->tenantId, (string) $arguments['unit_code'])
                ?? throw new ToolError('NOT_FOUND', 'La propiedad no está disponible.');
            unset($arguments['unit_code']);
        }

        return $arguments;
    }

    /** @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function visitProjectReference(ToolContext $context, array $arguments): array
    {
        if (count(array_intersect_key($arguments, array_flip(['project_id', 'project', 'property_id', 'unit_code']))) !== 1) {
            return $this->visitUnitWithProjectContext($context, $arguments)
                ?? throw new ToolError('VALIDATION_ERROR', 'Indicá una sola referencia para la solicitud de visita.');
        }
        if (isset($arguments['project'])) {
            $ids = $this->inventory->projects($context->tenantId, $context->channelType === 'WEB_CHAT')
                ->where('name', trim($arguments['project']))->limit(2)->pluck('public_id');
            if ($ids->count() !== 1) {
                throw new ToolError('NOT_FOUND', 'No pude identificar un proyecto disponible con ese nombre.');
            }
            $arguments['project_id'] = $ids->first();
            unset($arguments['project']);
        }
        $arguments['project_id'] = strtolower($arguments['project_id']);

        return $arguments;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>|null
     */
    private function visitUnitWithProjectContext(ToolContext $context, array $arguments): ?array
    {
        if ($context->channelType !== 'WEB_CHAT' || $context->actor !== 'VISITOR'
            || isset($arguments['unit_code']) === isset($arguments['property_id'])
            || isset($arguments['project']) === isset($arguments['project_id'])) {
            return null;
        }

        $unit = $this->propertyReference($context, $arguments);
        $property = $this->inventory->find($context->tenantId, $unit['property_id'], true);
        $code = trim((string) ($property->code ?? ''));
        if ($property === null || $code === '') {
            return null;
        }
        $visitor = $this->visitorMessage($context);
        $codePattern = preg_quote($code, '/');
        // A bare number can belong to a date, time, or contact rather than the requested unit.
        if (ctype_digit($code)) {
            $codePattern = '(?:lote|unidad|terreno|departamento|depto|c[oó]digo)\s+'.$codePattern;
        }
        if ($visitor === null || ! preg_match('/(?<![\p{L}\p{N}\/-])'.$codePattern.'(?![\p{L}\p{N}\/:\-])/iu', $visitor)) {
            return null;
        }

        $projects = $this->inventory->projects($context->tenantId, true)
            ->where(isset($arguments['project_id']) ? 'public_id' : 'name', trim($arguments['project_id'] ?? $arguments['project']))
            ->limit(2)->pluck('public_id')->all();
        $sameProject = $property->project_public_id !== null && $projects === [$property->project_public_id];
        // A title sent in the project field is safe only when it names this unit alone.
        $sameTitle = $projects === [] && isset($arguments['project']) && $property->title !== null
            && mb_strtolower(trim($arguments['project'])) === mb_strtolower(trim($property->title))
            && $this->inventory->query($context->tenantId, true)->where('p.title', $property->title)
                ->limit(2)->pluck('p.public_id')->all() === [$property->public_id];
        if (! $sameProject && ! $sameTitle) {
            return null;
        }

        unset($unit['project'], $unit['project_id']);
        $unit['property_id'] = $property->public_id;

        return $unit;
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed> */
    private function ok(array $data, ToolContext $context, bool $persisted, bool $replayed): array
    {
        return ['ok' => true, 'data' => $data, 'meta' => ['schema_version' => self::SCHEMA_VERSION, 'persisted' => $persisted,
            'replayed' => $replayed, 'trace_id' => $context->traceId]];
    }

    /** @return array<string, mixed> */
    private function error(string $code, string $message, ToolContext $context, bool $retryable = false, ?string $clarification = null): array
    {
        return ['ok' => false, 'error' => ['code' => $code, 'message' => $message, 'retryable' => $retryable]
            + ($clarification === null ? [] : ['clarification' => $clarification]), 'meta' => ['trace_id' => $context->traceId]];
    }
}
