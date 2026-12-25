<?php

namespace App\Domain\AgentRuntime\Tools;

use App\Domain\Conversations\Services\ConversationControl;
use App\Domain\Conversations\Services\InboundMessageService;
use App\Domain\CRM\Services\CreateOrGetOpenLeadProcedure;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Hands the conversation to a human. The tool only records the decision on the context; the
 * coordinator applies it (ConversationControl::requestHuman) AFTER queueing the final text, so
 * the goodbye message and the handoff are atomic with respect to the epoch.
 */
final class DerivarAAsesor implements AgentTool
{
    /** EVP-247: QUALIFIED_LEAD = the visitor said what they want, how they would pay and that they want to move forward. */
    public const REASONS = ['USER_REQUEST', 'NO_EVIDENCE', 'TOOL_FAILURE', 'COMMERCIAL_EXCEPTION', 'QUALIFIED_LEAD'];

    public function __construct(
        private readonly ContactDetails $contacts,
        private readonly CreateOrGetOpenLeadProcedure $leads,
        private readonly ConversationControl $control,
    ) {}

    public function name(): string
    {
        return 'derivar_a_asesor';
    }

    public function description(): string
    {
        // EVP-247: the old "published discounts and conditions are told without handing off" contradicted EVP-200 (rule 2).
        return 'Pasa la conversación a un asesor humano. reason: QUALIFIED_LEAD si ya sabés qué busca el visitante, cómo pagaría '
            .'(contado o financiado) y qué quiere hacer (visitar, reservar, que lo llamen o avanzar); USER_REQUEST si pide una persona; '
            .'NO_EVIDENCE si no tenés datos verificados para responder; TOOL_FAILURE si una herramienta falla; COMMERCIAL_EXCEPTION si vuelve a insistir '
            .'con precio, disponibilidad, cotización, descuentos o condiciones de pago después de que le dijiste que eso lo ve un asesor (una primera '
            .'pregunta no se deriva). summary: lo que el asesor necesita saber, con las palabras '
            .'del visitante. Incluí contact_name, contact_phone y/o contact_email solo si el visitante los dio: no hacen falta para derivar. '
            .'Si pide una llamada o contacto por WhatsApp, primero usá registrar_contacto con los datos del visitante en contact_name/contact_phone para la confirmación del servidor; no los pongas solamente en summary. '
            .'No garantiza un asesor en línea.';
    }

    public function schema(): array
    {
        return [
            'type' => 'object', 'additionalProperties' => false, 'required' => ['reason', 'summary'],
            'properties' => [
                'reason' => ['type' => 'string', 'enum' => self::REASONS],
                'summary' => ['type' => 'string', 'maxLength' => 1500, 'minLength' => 3],
            ] + ContactDetails::SCHEMA,
        ];
    }

    public function mutating(): bool
    {
        return false; // applied by the coordinator under the epoch fence (requestHuman)
    }

    public function execute(ToolContext $context, array $arguments, ToolExecutions $executions): array
    {
        if (! InboundMessageService::aiEnabled($context->tenantId, $context->channelType)) {
            throw new ToolError('STALE_CONTROL', 'El asistente fue desactivado para esta organización.');
        }

        if (app(ContactConfirmation::class)->phoneRequested($context)) {
            // A callback registers the server-confirmed snapshot; a handoff must not bypass that consent.
            app(ContactConfirmation::class)->requirePhoneDetails($context, $arguments);

            return app(RegistrarContacto::class)->execute($context,
                array_intersect_key($arguments, ContactDetails::SCHEMA) + ['notes' => mb_substr($arguments['summary'], 0, 1000)], $executions);
        }

        // EVP-352: a handoff never stores a phone or email the visitor did not write.
        if (isset($arguments['contact_phone']) && ! $this->contacts->phoneBacked($context, $arguments['contact_phone'])) {
            unset($arguments['contact_phone']);
        }
        if (isset($arguments['contact_email']) && ! $this->contacts->emailBacked($context, $arguments['contact_email'])) {
            unset($arguments['contact_email']);
        }

        $now = CarbonImmutable::now('UTC');
        DB::transaction(function () use ($context, $arguments, $now): void {
            $conversation = DB::table('conversations')
                ->where('tenant_id', $context->tenantId)
                ->where('id', $context->conversationId)
                ->lockForUpdate()
                ->first(['control_state', 'control_epoch']);
            if ($conversation === null
                || ! in_array($conversation->control_state, ConversationControl::BOT_STATES, true)
                || (int) $conversation->control_epoch !== $context->epoch) {
                throw new ToolError('STALE_CONTROL', 'La conversación ya no está a cargo del asistente.');
            }

            if (isset($arguments['contact_name']) || isset($arguments['contact_phone']) || isset($arguments['contact_email'])) {
                $this->contacts->fill($context, $arguments, $now->format('Y-m-d H:i:s.v'));
            }
        }, 3);

        $this->assignAdvisorFromContactIfPossible($context, $now, $arguments);

        $context->handoff = ['reason' => $arguments['reason'], 'summary' => $arguments['summary']];

        return ['state' => 'WAITING_HUMAN', 'note' => 'Despedite brevemente: un asesor va a continuar la conversación.'];
    }

    /** @param array<string, mixed> $arguments */
    private function assignAdvisorFromContactIfPossible(ToolContext $context, CarbonImmutable $now, array $arguments): void
    {
        if (DB::connection()->transactionLevel() !== 0) {
            return;
        }

        $contact = DB::table('contacts')
            ->where('tenant_id', $context->tenantId)
            ->where('id', $context->contactId)
            ->first(['phone_e164', 'email', 'profile_json']);

        if ($contact === null) {
            return;
        }

        $profile = is_string($contact->profile_json ?? null) ? (json_decode($contact->profile_json, true) ?: []) : [];
        $hasDeclaredPhone = is_string($profile['declared_phone'] ?? null) && trim($profile['declared_phone']) !== '';
        // EVP-352: on Instagram, Messenger and WhatsApp the channel account itself reaches the visitor, so the lead exists
        // without a typed phone or email; the web chat has no way back without one.
        $hasReachableData = $contact->phone_e164 !== null || $contact->email !== null || $hasDeclaredPhone
            || in_array($context->channelType, ['INSTAGRAM_DM', 'FACEBOOK_MESSENGER', 'WHATSAPP'], true);

        if (! $hasReachableData) {
            return;
        }

        $hasOpenStage = DB::table('pipeline_stages')
            ->where('tenant_id', $context->tenantId)
            ->where('category', 'OPEN')
            ->where('is_active', 1)
            ->where('code', 'NEW')
            ->exists();

        if (! $hasOpenStage) {
            return;
        }

        $lead = $this->leads->execute(
            $context->tenantId,
            $context->contactId,
            $context->channelType,
            'CHATBOT',
            'Consulta derivada por asistente',
            'NORMAL',
            $now,
        );

        $this->control->assignLead($context->tenantId, $context->conversationId, $lead, notify: false, expectedEpoch: $context->epoch);
        $stamp = $now->format('Y-m-d H:i:s.v');
        DB::transaction(function () use ($context, $lead, $arguments, $stamp): void {
            // An advisor who took over meanwhile owns the lead: the discarded handoff writes nothing more.
            $epoch = DB::table('conversations')->where('tenant_id', $context->tenantId)->where('id', $context->conversationId)
                ->lockForUpdate()->value('control_epoch');
            if ((int) $epoch !== $context->epoch) {
                return;
            }
            $this->contacts->nameless($context, $stamp);
            $this->contacts->annotateLead($context, (int) $lead['lead_id'], $arguments['summary'], $arguments['reason'] === 'QUALIFIED_LEAD', $stamp);
        }, 3);

        DB::table('chatbot_sessions')
            ->where('tenant_id', $context->tenantId)
            ->where('conversation_id', $context->conversationId)
            ->where('status', 'ACTIVE')
            ->whereNull('lead_id')
            ->update(['lead_id' => $lead['lead_id'], 'last_activity_at' => $now->format('Y-m-d H:i:s.v')]);
    }
}
