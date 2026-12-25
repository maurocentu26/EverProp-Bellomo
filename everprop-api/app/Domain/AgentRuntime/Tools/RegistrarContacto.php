<?php

namespace App\Domain\AgentRuntime\Tools;

use App\Domain\Conversations\Services\ConversationControl;
use App\Domain\CRM\Services\CreateOrGetOpenLeadProcedure;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Captures visitor contact details (name, phone, email) to create or get an open lead
 * and associate the conversation with an advisor, without requiring a specific property.
 */
final class RegistrarContacto implements AgentTool
{
    public function __construct(
        private readonly CreateOrGetOpenLeadProcedure $leads,
        private readonly ContactDetails $contacts,
        private readonly ConversationControl $control,
    ) {}

    public function name(): string
    {
        return 'registrar_contacto';
    }

    public function description(): string
    {
        return 'Registra los datos de contacto del visitante (nombre, teléfono o email) para dar de alta el lead y que un asesor comercial pueda contactarlo. '
            .'Primero prepara un resumen corto; el sistema le pide al cliente que diga que sí y solo entonces registra la consulta. '
            .'En un pedido explícito de llamada, usá esta herramienta antes de buscar o derivar; tomá nombre y teléfono ya escritos por el visitante y pasalos en contact_name y contact_phone, nunca solo en notes. Pedí solo el dato faltante. '
            .'No pidas datos que el canal ya aporta; si no hay teléfono ni email, pedí uno y pasalo en contact_phone o contact_email (en Instagram o Messenger, salvo pedido de llamada, no lo pidas: derivá). No inventes datos de contacto.';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [],
            'properties' => ContactDetails::SCHEMA + [
                'notes' => ['type' => 'string', 'maxLength' => 1000],
            ],
        ];
    }

    public function mutating(): bool
    {
        return true;
    }

    public function execute(ToolContext $context, array $arguments, ToolExecutions $executions): array
    {
        $this->contacts->assertEvidence($context, $arguments);
        $this->contacts->assertReachable($context, $arguments);
        app(ContactConfirmation::class)->requireConfirmed($context, $this->name(), $arguments);
        $state = DB::table('conversations')->where('tenant_id', $context->tenantId)->where('id', $context->conversationId)->first(['control_epoch']);
        if ((int) $state->control_epoch !== $context->epoch) {
            throw new ToolError('STALE_CONTROL', 'La conversación ya no está a cargo del asistente.');
        }

        $lead = $this->leads->execute(
            $context->tenantId,
            $context->contactId,
            $context->channelType,
            'CHATBOT',
            'Consulta por asistente',
            'NORMAL',
            CarbonImmutable::now('UTC')
        );

        $key = $executions->key($context, $this->name(), $arguments);

        return $executions->once($context, $this->name(), $arguments, function () use ($context, $arguments, $lead, $key): array {
            $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.v');
            $this->contacts->fill($context, $arguments, $now);
            $this->contacts->nameless($context, $now);
            $this->contacts->annotateLead($context, (int) $lead['lead_id'], $arguments['notes'] ?? null, false, $now);
            $this->control->assignLead($context->tenantId, $context->conversationId, $lead);

            DB::table('chatbot_sessions')->where('tenant_id', $context->tenantId)->where('conversation_id', $context->conversationId)
                ->where('status', 'ACTIVE')->whereNull('lead_id')->update(['lead_id' => $lead['lead_id']]);

            DB::table('domain_outbox')->insert([
                'tenant_id' => $context->tenantId,
                'aggregate_type' => 'LEAD',
                'aggregate_id' => $lead['lead_id'],
                'event_type' => 'LEAD_CONTACT_CAPTURED',
                'idempotency_key' => 'agent-contact:'.$key,
                'payload_json' => json_encode([
                    'schema_version' => 1,
                    'lead_id' => $lead['lead_id'],
                    'conversation_id' => $context->conversationId,
                    'lead_created' => $lead['created'],
                    // Same label as registrar_interes: the visitor's words, never a commitment of the team.
                    'notes' => isset($arguments['notes']) ? '[Asistente, dicho por el visitante] '.$arguments['notes'] : null,
                ], JSON_THROW_ON_ERROR),
                'status' => 'PENDING',
                'available_at' => $now,
            ]);

            $leadPublicId = (string) DB::table('leads')->where('tenant_id', $context->tenantId)->where('id', $lead['lead_id'])->value('public_id');

            return ['lead_id' => $leadPublicId, 'status' => 'PERSISTED'];
        });
    }
}
