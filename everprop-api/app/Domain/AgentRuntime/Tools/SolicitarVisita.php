<?php

namespace App\Domain\AgentRuntime\Tools;

use App\Domain\AgentRuntime\VisitRequests\VisitRequestAlerts;
use App\Domain\Conversations\Services\BusinessHours;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * S13. Records a visit REQUEST. It is never a confirmed visit: an advisor confirms it (and only
 * then a `visits` row exists). The model must say "un asesor te confirma", never "quedó agendada".
 */
final class SolicitarVisita implements AgentTool
{
    private const MIN_LEAD_MINUTES = 60;

    private const MAX_DAYS_AHEAD = 60;

    private const MAX_SLOT_HOURS = 4;

    /** Open requests per conversation in 24 h: stops a visitor (or an injected loop) from flooding advisors. */
    private const MAX_OPEN_PER_DAY = 3;

    public function __construct(private readonly PublicInventory $inventory, private readonly ContactDetails $contacts, private readonly BusinessHours $hours, private readonly VisitRequestAlerts $alerts) {}

    public function name(): string
    {
        return 'solicitar_visita';
    }

    public function description(): string
    {
        return 'Registra una SOLICITUD de visita con 1 a 3 franjas preferidas. No confirma la visita: un asesor la confirma después. '
            .'Cada franja lleva inicio y fin en hora LOCAL del tenant (YYYY-MM-DDTHH:MM, sin convertir a UTC), y su zona IANA informada por el servidor. '
            .'No agregues Z; un offset solo se acepta si coincide con esa hora local. La zona y el offset nunca pueden cambiar la hora que pidió el cliente. '
            .'Para visitar un proyecto usá project con el nombre exacto o project_id si conocés el identificador del catálogo. '
            .'Si el visitante ya eligió una unidad, usá property_id del catálogo o su unit_code exacto. Enviá un solo identificador. '
            .'Con el proyecto o el código exacto y el día y horario concretos, podés solicitar la visita directamente.';
    }

    public function schema(): array
    {
        $slot = [
            'type' => 'object', 'additionalProperties' => false, 'required' => ['start', 'end', 'timezone'],
            'properties' => [
                'start' => ['type' => 'string', 'maxLength' => 40, 'description' => 'Inicio en hora local del tenant, YYYY-MM-DDTHH:MM: la hora concreta que escribió el cliente, como «a las 10». «A la mañana», «a la tarde», «el finde» o un día sin hora no son una hora: no la completes ni invoques esta herramienta. Sin Z ni conversión a UTC.'],
                'end' => ['type' => 'string', 'maxLength' => 40, 'description' => 'Fin en hora local del tenant, YYYY-MM-DDTHH:MM. Si el cliente dio solo la hora a la que va, una hora después del inicio. Sin Z ni conversión a UTC.'],
                'timezone' => ['type' => 'string', 'format' => 'timezone', 'maxLength' => 64, 'description' => 'Zona IANA del tenant indicada por el servidor.'],
            ],
        ];

        return [
            'type' => 'object', 'additionalProperties' => false, 'required' => ['preferred_slots'],
            'properties' => PublicInventory::PROPERTY_REF + [
                'project_id' => ['type' => 'string', 'format' => 'uuid'],
                'project' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 200],
                'preferred_slots' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 3, 'items' => $slot],
                'note' => ['type' => 'string', 'maxLength' => 1000],
            ] + ContactDetails::SCHEMA,
        ];
    }

    public function mutating(): bool
    {
        return true;
    }

    public function execute(ToolContext $context, array $arguments, ToolExecutions $executions): array
    {
        $landingChannel = $context->channelType === 'WEB_CHAT';
        $propertyId = null;
        $projectId = null;
        if (isset($arguments['project_id'])) {
            $projectId = $this->inventory->projects($context->tenantId, $landingChannel)
                ->where('public_id', $arguments['project_id'])->value('id');
            if ($projectId === null) {
                throw new ToolError('NOT_FOUND', 'El proyecto no está disponible.');
            }
        } else {
            $propertyId = $this->inventory->idOrFail($context->tenantId, $arguments['property_id'], $landingChannel);
        }
        $timezone = $this->hours->settings($context->tenantId)['timezone'];
        $slots = array_map(fn (array $slot): array => $this->slot($slot, $timezone), $arguments['preferred_slots']);
        // Before the contact checks: a visitor who never gave an hour is handed off, not asked for a phone first.
        $this->assertTimeSaid($context, $arguments['preferred_slots']);
        $this->contacts->assertReachable($context, $arguments);
        $this->contacts->assertEvidence($context, $arguments);

        return $executions->once($context, $this->name(), $arguments, function () use ($context, $arguments, $propertyId, $projectId, $slots): array {
            $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.v');
            $open = DB::table('visit_requests')->where('tenant_id', $context->tenantId)->where('conversation_id', $context->conversationId)
                ->where('status', 'REQUESTED')->where('created_at', '>', CarbonImmutable::now('UTC')->subDay()->format('Y-m-d H:i:s.v'));
            $same = (clone $open)->where('property_id', $propertyId)->where('project_id', $projectId)->value('public_id');
            if ($same !== null) {
                return ['request_id' => (string) $same, 'status' => 'REQUESTED', 'confirmed' => false, 'already_requested' => true,
                    'next_step' => 'Ya hay una solicitud pendiente para esta visita. Un asesor la confirma.'];
            }
            if ($open->count() >= self::MAX_OPEN_PER_DAY) {
                throw new ToolError('VALIDATION_ERROR', 'Ya hay varias solicitudes pendientes; un asesor se va a comunicar.');
            }
            $this->contacts->fill($context, $arguments, $now);
            $publicId = (string) Str::uuid();
            $id = (int) DB::table('visit_requests')->insertGetId([
                'tenant_id' => $context->tenantId, 'public_id' => $publicId, 'conversation_id' => $context->conversationId,
                'contact_id' => $context->contactId, 'property_id' => $propertyId, 'project_id' => $projectId,
                'preferred_slots_json' => json_encode($slots, JSON_THROW_ON_ERROR),
                'note' => isset($arguments['note']) ? mb_substr($arguments['note'], 0, 1000) : null, 'status' => 'REQUESTED',
            ]);
            DB::table('domain_outbox')->insert([
                'tenant_id' => $context->tenantId, 'aggregate_type' => 'VISIT_REQUEST', 'aggregate_id' => $id,
                'event_type' => 'VISIT_REQUESTED', 'idempotency_key' => 'visit-request:'.$publicId,
                'payload_json' => json_encode(['schema_version' => 1, 'visit_request_id' => $id, 'property_id' => $propertyId,
                    'project_id' => $projectId, 'conversation_id' => $context->conversationId], JSON_THROW_ON_ERROR),
                'status' => 'PENDING', 'available_at' => $now,
            ]);
            $this->alerts->requested($context->tenantId, $id, $context->channelType);

            return ['request_id' => $publicId, 'status' => 'REQUESTED', 'confirmed' => false,
                'next_step' => 'Un asesor revisa disponibilidad y confirma por este medio.'];
        });
    }

    private const HOUR_WORDS = [1 => 'una', 2 => 'dos', 3 => 'tres', 4 => 'cuatro', 5 => 'cinco', 6 => 'seis', 7 => 'siete', 8 => 'ocho',
        9 => 'nueve', 10 => 'diez', 11 => 'once', 12 => 'doce'];

    /** Words before an hour ("a las 10", "tipo 5") and marks after it ("10:30", "10 hs", "5 de la tarde"). */
    private const BEFORE_HOUR = '\b(?:a\s+las?|tipo|eso\s+de\s+las|desde\s+las|entre\s+las|hasta\s+las|despues\s+de\s+las|antes\s+de\s+las)\s+';

    private const AFTER_HOUR = '(?::[0-5]\d|\s*(?:hs?|hrs?|horas?|am|pm)\b|\s+de\s+la\s+(?:manana|tarde|noche))';

    /**
     * A count is not a time: "a las 12 cuotas", "de 2 a 3 dormitorios", "entre 10 y 15 millones".
     * ponytail: a word list; add a noun here if a real conversation is misread.
     */
    private const NOT_A_COUNT = '(?!\s*(?:cuotas?|dormitorios?|habitacion|habitaciones|ambientes?|banos?|lotes?|unidades|meses|anos|mil|millones?|metros?|m2|mts|hectareas?|usd|dolares|pesos|por\s+ciento|%))';

    /**
     * EVP-353: real runs asked for "tomorrow 09:00" when the visitor only said "quiero ir a verlo". Every slot's start
     * hour must be written by the visitor in this conversation as a time of day ("a las 10", "10:30", "5 de la tarde",
     * "a la una", "al mediodía"); a bare number is not enough, so "L-101" or a phone number never count as "10" or "9".
     * The error goes back to the model, never to a fixed question: a qualified visitor is handed off, not asked again.
     * ponytail: matches the hour, not the day or the minutes; upgrade to a parsed date if visitors start being misread.
     *
     * @param  list<array{start: string, end: string, timezone: string}>  $slots
     */
    private function assertTimeSaid(ToolContext $context, array $slots): void
    {
        $said = strtolower(Str::ascii(implode("\n", DB::table('messages')->where('tenant_id', $context->tenantId)
            ->where('conversation_id', $context->conversationId)->where('channel_account_id', $context->channelAccountId)
            ->where('sequence', '<=', $context->inputSequence)->where('direction', 'INBOUND')->where('sender_type', 'CONTACT')
            ->whereNotNull('text_body')->pluck('text_body')->all())));
        foreach ($slots as $slot) {
            $hour = (int) substr($slot['start'], 11, 2);
            $alternatives = $hour === 12 ? ['\bmediodia\b'] : [];
            foreach (array_unique([$hour, $hour > 12 ? $hour - 12 : $hour]) as $h) {
                foreach (array_filter(['0?'.$h, self::HOUR_WORDS[$h] ?? null]) as $written) {
                    $alternatives[] = self::BEFORE_HOUR.'(?:'.$written.')\b'.self::NOT_A_COUNT;
                    $alternatives[] = '\b(?:'.$written.')'.self::AFTER_HOUR;
                    $alternatives[] = '\b(?:de|entre)\s+(?:'.$written.')\s+(?:a|y)\s+(?:las\s+)?(?:\d{1,2}|[a-z]+)\b'.self::NOT_A_COUNT; // "de 10 a 11"
                }
            }
            if (preg_match('/'.implode('|', $alternatives).'/', $said) !== 1) {
                throw new ToolError('VALIDATION_ERROR', 'El visitante no dijo esa hora: un asesor coordina el día y el horario.',
                    clarification: 'UNSAID_TIME');
            }
        }
    }

    /** @param array{start: string, end: string, timezone: string} $slot
     * @return array{start_utc: string, end_utc: string, timezone: string} */
    private function slot(array $slot, string $timezone): array
    {
        foreach (['start', 'end'] as $boundary) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)?$/D', $slot[$boundary]) !== 1) {
                throw new ToolError('VALIDATION_ERROR', 'La franja requiere fecha y hora local ISO explícitas, sin fracciones ni expresiones relativas.', retryable: true, clarification: 'SLOT');
            }
        }
        try {
            $start = CarbonImmutable::parse($slot['start'], $timezone);
            $end = CarbonImmutable::parse($slot['end'], $timezone);
        } catch (\Throwable) {
            throw new ToolError('VALIDATION_ERROR', 'Franja horaria inválida.', retryable: true, clarification: 'SLOT');
        }
        foreach ([[$start, $slot['start']], [$end, $slot['end']]] as [$at, $written]) {
            $local = preg_replace('/(?:Z|[+-]\d{2}:\d{2})$/D', '', $written) ?? '';
            $format = strlen($local) === 16 ? 'Y-m-d\TH:i' : 'Y-m-d\TH:i:s';
            // Reject conflicting instants; never discard a UTC offset and reinterpret it as local time.
            if ($at->setTimezone($timezone)->format($format) !== $local
                || $at->setTimezone($slot['timezone'])->format($format) !== $local) {
                throw new ToolError('VALIDATION_ERROR', 'Enviá la franja en la hora local y zona del tenant, sin convertirla a UTC.', retryable: true, clarification: 'SLOT');
            }
        }
        $now = CarbonImmutable::now('UTC');
        if ($start->lessThan($now->addMinutes(self::MIN_LEAD_MINUTES)) || $start->greaterThan($now->addDays(self::MAX_DAYS_AHEAD))) {
            throw new ToolError('VALIDATION_ERROR', 'La franja debe empezar al menos en una hora y dentro de los próximos '.self::MAX_DAYS_AHEAD.' días.', retryable: true, clarification: 'SLOT');
        }
        if (! $end->greaterThan($start) || $start->diffInMinutes($end) > self::MAX_SLOT_HOURS * 60) {
            throw new ToolError('VALIDATION_ERROR', 'La franja debe terminar después de empezar y durar como máximo '.self::MAX_SLOT_HOURS.' horas.', retryable: true, clarification: 'SLOT');
        }

        return ['start_utc' => $start->utc()->toIso8601String(), 'end_utc' => $end->utc()->toIso8601String(), 'timezone' => $timezone];
    }
}
