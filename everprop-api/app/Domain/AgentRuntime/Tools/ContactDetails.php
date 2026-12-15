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

    /** @param list<string> $messages Visitor messages, newest first; never advisor/profile text. */
    public static function requestsPhoneContact(array $messages): bool
    {
        foreach ($messages as $message) {
            foreach (array_reverse(preg_split('/[.!?;,\n]+|\b(?:y|pero|sino)\b/', strtolower(Str::ascii($message))) ?: []) as $text) {
                if (preg_match('/\bno\s+(?:quiero\s+que\s+)?(?:me\s+)?llam|\bno\s+(?:quiero\s+que\s+)?(?:me\s+)?(?:escrib|contact)[^.!?]{0,50}\b(?:whatsapp|telefono)\b|\b(?:prefiero|mejor)\b[^.!?]{0,60}\b(?:por|este)\s+chat\b/', $text)) {
                    return false;
                }
                if (preg_match('/\b(?:llamame|llamenme)\b|\bme\s+(?:(?:pueden|podrian|podes|podrias)\s+)?llam(?:e|en|ar|aran|arian|as|es)\b|\b(?:me\s+escrib(?:a|an|as)|escribime|escribanme|me\s+contact(?:e|en))\b[^.!?]{0,50}\b(?:whatsapp|telefono)\b/', $text)) {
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
            throw new ToolError('VALIDATION_ERROR', 'Falta un teléfono o email de contacto: pedíselo al visitante y volvé a intentar.');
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
            $phoneContext = preg_match('/\b(?:tel[eé]fono|cel(?:ular)?|contacto|whatsapp)\b[^.!?\n]{0,40}$/iu', $before) === 1;
            if (str_starts_with($number, '+') || str_starts_with($number, '(') || $phoneContext) {
                return '[contacto omitido]';
            }
            $after = substr($text, $offset + strlen($number));
            // A long amount or measurement is not a phone merely because it has many digits.
            if (preg_match('/(?:\b(?:ARS|USD|pesos|d[oó]lares|presupuesto|superficie)|\$)\s*$/iu', $before)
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
