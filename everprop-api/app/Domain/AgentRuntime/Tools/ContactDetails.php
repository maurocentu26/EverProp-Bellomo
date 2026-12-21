<?php

namespace App\Domain\AgentRuntime\Tools;

use App\Domain\Conversations\Services\InboundMessageService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Contact data the visitor declares in chat. It only fills EMPTY fields of the conversation's own
 * contact and is flagged in profile_json.unverified_fields; it never overwrites CRM data and is
 * never used to look up or merge other contacts (that would let a visitor attach to someone else).
 */
final class ContactDetails
{
    public const SCHEMA = [
        'contact_name' => ['type' => 'string', 'maxLength' => 120, 'minLength' => 2],
        'contact_phone' => ['type' => 'string', 'maxLength' => 32, 'format' => 'phone'],
        'contact_email' => ['type' => 'string', 'maxLength' => 254, 'format' => 'email'],
    ];

    private const CAN = '(?:pueden?|podrian?|podes|podrias|puedes)';

    private const PHONE = '(?:whatsapp|wh?atsap|g?wasapp?|guasap|wsp|wpp|telefono|celular)';

    /**
     * ponytail: bounded Spanish lexical requests; new phrasings need a regression before extending this detector.
     *
     * @param  list<string>  $messages  Visitor messages, newest first; never advisor/profile text.
     */
    public static function requestsPhoneContact(array $messages): bool
    {
        $refuses = '/\b(?:no|ni|tampoco|nunca)\s+(?:(?:quiero|necesito|quisiera|hace\s+falta|es\s+necesario|que|me|nadie|ningun|un|asesor|gusta|esten|'.self::CAN.')\s+){0,6}llam(?!aron\b|aste\b|o\b)'
            .'|\bno\s+(?:quiero|necesito|quisiera|acepto)\s+(?:una?\s+|recibir\s+|mas\s+){0,2}llamad[ao]s?\b'
            .'|(?<!no )\b(?:dejen?|deja|basta|paren|eviten?|evita|sin)\s+(?:de\s+|que\s+)?(?:me\s+)?llam'
            .'|\bno\s+(?:quiero\s+que\s+)?(?:me\s+)?(?:escrib|contact|mand(?!aron))[^.!?]{0,50}\b'.self::PHONE.'\b'
            .'|\bno\s+(?:tengo|uso|(?:te\s+|les\s+)?(?:quiero|voy\s+a|puedo)\s+(?:dar|pasar)(?:te|les)?)\s+(?:mi\s+|un\s+|el\s+)?(?:numero|'.self::PHONE.')\b'
            .'|^(?!.*llam).*\b(?:persona|asesor|alguien)\b.{0,30}\bpor\s+(?:aca|aqui|este\s+chat)\b'
            .'|\b(?:prefiero|mejor|sigamos|seguimos)\b[^.!?]{0,60}\b(?:(?:por|este)\s+chat|por\s+(?:aca|aqui))\b/';
        $asks = '/\bllam(?:ame|arme|eme|enme)\b|\bme\s+(?:'.self::CAN.'\s+)?llam(?:e|en|ar|aran|arian|as|es)\b'
            .'|\bme\s+llaman?\s+(?:una?|alguien|algun|ustedes|al|cuando|manana)\b|\bme\s+llaman\s*$|\bllamen\s+al?\s+(?:mi\s+|este\s+)?(?:\+?\s*\d|numero|'.self::PHONE.')'
            .'|\b(?:quiero|quisiera|queremos|necesito|prefiero|espero|solicito|me\s+gustaria|me\s+(?:'.self::CAN.'\s+)?(?:peg|hac|hag|d)(?:a|as|an|es|e|en|ar|er)|(?:peg|hac|hag|d)(?:ame|eme|anme|enme))\s+(?:recibir\s+)?(?:una?|su|tu)\s+llamad(?:a|o|ita)\b|\bespero\s+(?:la|el)\s+llamad[ao]\b'
            .'|\b(?:me\s+(?:'.self::CAN.'\s+)?(?:escrib(?:a|an|as|en|is|ir)|contact(?:e|en|es|ar|an|as))|escrib(?:ime|anme|ame|irme)|contact(?:ame|eme|enme|arme)|comuni(?:cate|quense|quese)\s+conmigo)\b(?:[^.!?]{0,50}\b(?:por|al?|via|mi|este)\s+(?:(?:mi|este|el|numero|de)\s+){0,3}'.self::PHONE.'\b|\s+al\s+\+?\s*\d)'
            .'|\b(?:me\s+(?:'.self::CAN.'\s+)?mand(?:a|e|en|es|an|as|ar)|mand(?:ame|eme|enme|arme))\s+(?:un\s+)?(?:mensaje\s+(?:por|al?|de)\s+(?:mi\s+)?)?'.self::PHONE.'\b/';
        foreach ($messages as $message) {
            $message = strtolower(Str::ascii($message));
            // "No me llama la atención" is about a property, and "¿no me pueden llamar?" is a polite request.
            $message = (string) preg_replace('/\bme\s+llam\w+\s+(?:\w+\s+)?la\s+atencion\b/', ' ', $message);
            $message = (string) preg_replace('/(^|[?.!,;])\s*no\s+(me\s+'.self::CAN.'\s+llamar\b[^.!?]*\?)/', '$1 $2', $message);
            foreach (array_reverse(preg_split('/[.!?;,\n]+|\b(?:y|pero|sino)\b/', $message) ?: []) as $text) {
                if (preg_match($refuses, $text)) {
                    return false;
                }
                if (preg_match($asks, $text)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function phoneRequested(ToolContext $context): bool
    {
        $registered = DB::table('tool_executions as e')->join('chatbot_runs as r', fn ($j) => $j->on('r.id', '=', 'e.run_id')->on('r.tenant_id', '=', 'e.tenant_id'))
            ->where('e.tenant_id', $context->tenantId)->where('e.conversation_id', $context->conversationId)->where('e.status', 'SUCCEEDED')
            ->where('r.conversation_id', $context->conversationId)->whereIn('e.tool_name', ['registrar_contacto', 'registrar_interes'])
            ->where('r.id', '<', $context->runId)->max('r.input_sequence');
        // A persisted, confirmed registration consumes the request; later ordinary handoffs stay unchanged.
        // Include messages whose agent job was superseded: the request exists before any model run.
        $first = (int) $registered + 1;

        return self::requestsPhoneContact(DB::table('messages')->where('tenant_id', $context->tenantId)->where('conversation_id', $context->conversationId)
            ->whereBetween('sequence', [$first, $context->inputSequence])
            ->where('direction', 'INBOUND')->where('sender_type', 'CONTACT')->whereIn('message_type', InboundMessageService::TEXT_TURN_TYPES)
            ->orderByDesc('sequence')->pluck('text_body')->map(fn ($text): string => (string) $text)->all());
    }

    /** @param array<string, mixed> $arguments */
    public function assertReachable(ToolContext $context, array $arguments): void
    {
        $contact = DB::table('contacts')->where('tenant_id', $context->tenantId)->where('id', $context->contactId)->first(['phone_e164', 'email', 'profile_json']);
        $declared = isset((json_decode((string) $contact?->profile_json, true) ?: [])['declared_phone']);
        if ($contact?->phone_e164 === null && $contact?->email === null && ! $declared && ! isset($arguments['contact_phone']) && ! isset($arguments['contact_email'])) {
            throw new ToolError('VALIDATION_ERROR', 'Falta un teléfono o email de contacto: pedíselo al visitante.', retryable: true, clarification: 'CONTACT');
        }
    }

    /** Only unambiguous international numbers (+CC... or 54...) become E.164. */
    public function e164(string $raw): ?string
    {
        $digits = (string) preg_replace('/\D/', '', $raw);
        $international = str_starts_with(trim($raw), '+') || str_starts_with($digits, '54');
        if (! $international || str_starts_with($digits, '0') || strlen($digits) < 10 || strlen($digits) > 15) {
            return null;
        }

        return '+'.$digits;
    }

    /** Free-text notes never carry contact coordinates; the visitor's own data has dedicated fields. */
    public function redactSummary(string $text): string
    {
        $text = (string) \Normalizer::normalize($text, \Normalizer::FORM_KC);
        $text = (string) preg_replace('/\p{Cf}/u', '', $text);
        $text = (string) preg_replace('/(?<![\p{L}\p{N}._%+\-])[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', '[contacto omitido]', $text);

        return (string) preg_replace_callback('/(?<![\p{L}\p{N}])(?:\d{4}[-\/.]\d{2}[-\/.]\d{2}|\d{2}[-\/.]\d{2}[-\/.]\d{4}|(?:\+|\()?[\p{N}](?:[\s().\/-]*[\p{N}]){6,})(?![\p{L}\p{N}])/u', static function (array $match) use ($text): string {
            [$number, $offset] = $match[0];
            if (preg_match('/^(?:\d{4}[-\/.]\d{2}[-\/.]\d{2}|\d{2}[-\/.]\d{2}[-\/.]\d{4})$/', $number)) {
                return $number;
            }
            $before = substr($text, 0, $offset);
            // "Presupuesto de hasta 85.000.000": the nearest label names an amount, even after an earlier "contacto".
            if (preg_match('/^(?:\d{1,3}(?:\.\d{3})+|\d{5,9})$/', $number) && preg_match('/(?:\b(?:ARS|USD|pesos|d[oó]lares|presupuesto|superficie)|\$)(?:\s*:|\s+(?:es|de|hasta|unos|entre|m[aá]ximo|total|aproximado))*\s*$/iu', $before)) {
                return $number;
            }
            $phoneContext = preg_match('/\b(?:tel[eé]fono|cel(?:ular)?|contacto|whatsapp|dni|documento)\b[^.!?\n]{0,40}$/iu', $before) === 1;
            if (str_starts_with($number, '+') || str_starts_with($number, '(') || $phoneContext) {
                return '[contacto omitido]';
            }
            $after = substr($text, $offset + strlen($number));
            // A long amount or measurement is not a phone merely because it has many digits.
            // Whole thousands ("45.000.000 al contado") are an amount unless something nearby points to a person or a phone.
            $personal = preg_match('/\b(?:d\.?\s?n\.?\s?i|doc|c[eé]dula|cui[tl]|tel|fijo|n[uú]mero|nro|llam|espos|marido|mujer|herman|hij|padre|madre|vecin|titular|firma)/iu', mb_substr($before, -60).' '.mb_substr($after, 0, 20)) === 1;
            if (preg_match('/(?:\b(?:ARS|USD|pesos|d[oó]lares|presupuesto|superficie)|\$)\s*$/iu', $before)
                || (! $personal && preg_match('/^[1-9]\d{0,2}(?:\.\d{3})+\.000$/', $number))
                || preg_match('/^\s*(?:de\s+)?(?:ARS|USD|pesos|d[oó]lares|presupuesto|m2|metros|hect[aá]reas)\b/iu', $after)) {
                return $number;
            }

            // shortcut: redact long unlabeled numbers; use typed fields if further numeric note kinds are needed.
            return '[contacto omitido]';
        }, $text, flags: PREG_OFFSET_CAPTURE);
    }

    /**
     * Must run inside the tool transaction.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function fill(ToolContext $context, array $arguments, string $now): void
    {
        $contact = DB::table('contacts')->where('tenant_id', $context->tenantId)->where('id', $context->contactId)->lockForUpdate()
            ->first(['display_name', 'phone_e164', 'email', 'profile_json']);
        $changes = [];
        $profile = json_decode((string) $contact->profile_json, true) ?: [];
        if (isset($arguments['contact_phone']) && $contact->phone_e164 === null) {
            $e164 = $this->e164($arguments['contact_phone']);
            if ($e164 !== null) {
                $changes['phone_e164'] = $e164;
            } elseif (! isset($profile['declared_phone'])) {
                // Local formats ("0388 15 ...") are ambiguous: kept verbatim for the advisor, never as E.164.
                $profile['declared_phone'] = mb_substr(trim($arguments['contact_phone']), 0, 32);
                $changes['declared_phone'] = true;
            }
        }
        if (isset($arguments['contact_email']) && $contact->email === null) {
            $changes['email'] = mb_strtolower(trim($arguments['contact_email']));
        }
        if (isset($arguments['contact_name']) && in_array($contact->display_name, [null, '', 'Visitante Web', 'Visitante del chat web', 'Contacto sin nombre'], true)) {
            $changes['display_name'] = trim($arguments['contact_name']);
        }
        if ($changes === []) {
            return;
        }
        unset($changes['declared_phone']);
        $profile['unverified_fields'] = array_values(array_unique(array_merge($profile['unverified_fields'] ?? [], array_keys($changes + (isset($profile['declared_phone']) ? ['declared_phone' => true] : [])))));
        $changes['profile_json'] = json_encode($profile, JSON_THROW_ON_ERROR);
        $changes['updated_at'] = $now;
        DB::table('contacts')->where('tenant_id', $context->tenantId)->where('id', $context->contactId)->update($changes);
    }
}
