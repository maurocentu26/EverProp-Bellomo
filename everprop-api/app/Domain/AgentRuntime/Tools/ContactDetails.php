<?php

namespace App\Domain\AgentRuntime\Tools;

use App\Domain\Conversations\Services\InboundMessageService;
use App\Domain\CRM\Support\PhoneNumber;
use Illuminate\Database\Query\Builder;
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

    /** Names the channel or the widget give a contact before the visitor says theirs. */
    public const PLACEHOLDER_NAMES = ['', 'Visitante Web', 'Visitante del chat web', 'Contacto sin nombre'];

    /** EVP-352: words the model used as a name in real runs ("Usuario", "cliente", "Yo") that never are one. */
    private const NOT_A_NAME = ['usuario', 'cliente', 'clienta', 'visitante', 'yo', 'nombre', 'del', 'de', 'el', 'la', 'sin',
        'anonimo', 'anonima', 'desconocido', 'interesado', 'interesada', 'contacto', 'persona', 'senor', 'senora', 'sr', 'sra', 'na', 'n', 'a'];

    /** Complete number tokens, the same shape mentionsPhone compares. */
    private const NUMBER = '/\+?(?:\([0-9]++\)|[0-9]++)(?:[\h.-]*+(?:\([0-9]++\)|[0-9]++))*+/u';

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

        return self::requestsPhoneContact($this->visitorMessages($context)->where('sequence', '>=', $first)
            ->whereIn('message_type', InboundMessageService::TEXT_TURN_TYPES)
            ->orderByDesc('sequence')->pluck('text_body')->map(fn ($text): string => (string) $text)->all());
    }

    /** @param array<string, mixed> $arguments */
    public function assertEvidence(ToolContext $context, array $arguments): void
    {
        $phone = isset($arguments['contact_phone']) && ! $this->phoneBacked($context, $arguments['contact_phone']) ? $arguments['contact_phone'] : null;
        $email = isset($arguments['contact_email']) && ! $this->emailBacked($context, $arguments['contact_email']) ? $arguments['contact_email'] : null;
        if ($phone === null && $email === null) {
            return;
        }

        $context->contactQuestion = match (true) {
            $phone !== null && $email !== null => '¿A qué teléfono o correo te podemos contactar?',
            $phone !== null => '¿A qué teléfono te podemos contactar?',
            default => '¿A qué correo te podemos escribir?',
        };
        throw new ToolError('VALIDATION_ERROR', $context->contactQuestion);
    }

    /**
     * EVP-352: runs before notes/summary are redacted. A phone or email the visitor wrote that the model left only in the
     * free text moves to its field; a name the visitor never wrote (or a placeholder such as "Usuario") is dropped.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    public function fromVisitor(ToolContext $context, array $arguments, array $properties): array
    {
        if (isset($arguments['contact_name']) && ! $this->nameBacked($context, (string) $arguments['contact_name'])) {
            unset($arguments['contact_name']);
        }
        $text = implode("\n", array_filter([$arguments['summary'] ?? null, $arguments['notes'] ?? null], 'is_string'));
        if (isset($properties['contact_phone']) && ! isset($arguments['contact_phone'])) {
            preg_match_all(self::NUMBER, $text, $numbers);
            $backed = [];
            foreach ($numbers[0] as $number) {
                $digits = strlen($this->digits($number));
                if ($digits >= 8 && $digits <= 15 && mb_strlen(trim($number)) <= 32 && $this->phoneBacked($context, $number)
                    && ($this->whatsAppPhone($context) === null || PhoneNumber::e164($number) !== $this->whatsAppPhone($context))) {
                    $backed[PhoneNumber::e164($number) ?? $this->digits($number)] = trim($number);
                    if (count($backed) > 1) {
                        break;
                    }
                }
            }
            // Two numbers the visitor wrote ("el de mi vecino… el mío…"): which one is theirs is not ours to guess.
            if (count($backed) === 1) {
                $arguments['contact_phone'] = reset($backed);
            }
        }
        if (isset($properties['contact_email']) && ! isset($arguments['contact_email'])
            && preg_match_all('/(?<![\p{L}\p{N}._%+\-])[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', $text, $emails)) {
            foreach ($emails[0] as $email) {
                if (mb_strlen($email) <= 254 && $this->emailBacked($context, $email)) {
                    $arguments['contact_email'] = $email;
                    break;
                }
            }
        }

        return $arguments;
    }

    public function phoneBacked(ToolContext $context, string $phone): bool
    {
        $digits = $this->digits($phone);
        if ($digits === '') {
            return false;
        }
        if ('+'.$digits === $this->whatsAppPhone($context)) {
            return true;
        }
        // "+54 9 388 555 0102" in the field and "388 555 0102" in the chat are the same number.
        $e164 = PhoneNumber::e164($phone);
        foreach ($this->visitorTexts($context) as $message) {
            if ($this->mentionsPhone($message, $digits, $e164)) {
                return true;
            }
        }

        return false;
    }

    public function emailBacked(ToolContext $context, string $email): bool
    {
        $pattern = '/(?<![\p{L}\p{N}\p{M}.!#$%&\'*+\/=?^_`{|}~@-])'.preg_quote(strtolower($email), '/').'(?![\p{L}\p{N}\p{M}_@-]|\.+[\p{L}\p{N}\p{M}_-])/u';
        foreach ($this->visitorTexts($context) as $message) {
            if (preg_match($pattern, strtolower($message)) === 1) {
                return true;
            }
        }

        return false;
    }

    /** EVP-352: every word of the name must be written by the visitor, and generic words are never a name. */
    private function nameBacked(ToolContext $context, string $name): bool
    {
        // A phone hidden in the name ("Ana 3885550177") would ride into display_name unredacted, maybe a third party's.
        // Amounts in a name ("Ana USD 20.000") are left to OutputGuard, which blocks the whole turn.
        if (preg_match('/\d(?:[\s.\-]?\d){5,}/', $name) === 1) {
            return false;
        }
        $words = preg_split('/[^a-z]+/', strtolower(Str::ascii($name)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === [] || array_diff($words, self::NOT_A_NAME) === []) {
            return false;
        }
        $said = [];
        foreach ($this->visitorTexts($context) as $message) {
            $said += array_flip(preg_split('/[^a-z]+/', strtolower(Str::ascii($message)), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        }

        return array_diff($words, array_keys($said)) === [];
    }

    public static function isPlaceholderName(?string $name): bool
    {
        $name = trim((string) $name);

        return in_array($name, self::PLACEHOLDER_NAMES, true) || str_starts_with($name, 'Sin nombre - ');
    }

    /**
     * EVP-352: a lead whose contact never said a name shows "Sin nombre - <canal>" instead of a blank or an invented one.
     * Must run inside the tool transaction or right after creating the lead.
     */
    public function nameless(ToolContext $context, string $now): void
    {
        $label = ['INSTAGRAM_DM' => 'IG', 'WHATSAPP' => 'WPP', 'FACEBOOK_MESSENGER' => 'Messenger', 'WEB_CHAT' => 'WEB'][$context->channelType] ?? null;
        $name = DB::table('contacts')->where('tenant_id', $context->tenantId)->where('id', $context->contactId)->value('display_name');
        if ($label !== null && in_array(trim((string) $name), self::PLACEHOLDER_NAMES, true)) {
            DB::table('contacts')->where('tenant_id', $context->tenantId)->where('id', $context->contactId)
                ->update(['display_name' => 'Sin nombre - '.$label, 'updated_at' => $now]);
        }
    }

    /**
     * EVP-352: what the visitor said reaches the lead (the panel shows leads.notes), labeled as their words. A qualified
     * handoff also marks the lead QUALIFIED and HIGH priority; what an advisor already set is never lowered.
     */
    public function annotateLead(ToolContext $context, int $leadId, ?string $said, bool $qualified, string $now): void
    {
        $lead = DB::table('leads')->where('tenant_id', $context->tenantId)->where('id', $leadId)->lockForUpdate()
            ->first(['notes', 'qualification', 'priority']);
        if ($lead === null) {
            return;
        }
        $changes = [];
        $said = trim((string) $said);
        $line = '[Asistente, dicho por el visitante] '.mb_substr($said, 0, 1500);
        if ($said !== '' && ! str_contains((string) $lead->notes, $line)) {
            $changes['notes'] = ltrim(trim((string) $lead->notes)."\n".$line);
        }
        if ($qualified && $lead->qualification === 'UNQUALIFIED') {
            $changes['qualification'] = 'QUALIFIED';
        }
        // Only the default priority rises: a LOW an advisor chose stays.
        if ($qualified && $lead->priority === 'NORMAL') {
            $changes['priority'] = 'HIGH';
        }
        if ($changes !== []) {
            DB::table('leads')->where('tenant_id', $context->tenantId)->where('id', $leadId)
                ->update($changes + ['version' => DB::raw('version + 1'), 'updated_at' => $now]);
        }
    }

    /** @return list<string> */
    private function visitorTexts(ToolContext $context): array
    {
        return $this->visitorMessages($context)->whereIn('message_type', InboundMessageService::TEXT_TURN_TYPES)
            ->whereNotNull('text_body')->orderByDesc('sequence')->pluck('text_body')->map(fn ($text): string => (string) $text)->all();
    }

    public function whatsAppPhone(ToolContext $context): ?string
    {
        if ($context->channelType !== 'WHATSAPP') {
            return null;
        }

        // The identity attached to an inbound message comes from the channel, independently of CRM phones.
        $sender = $this->visitorMessages($context)->join('contact_identities as ci', fn ($join) => $join
            ->on('ci.id', '=', 'messages.contact_identity_id')->on('ci.tenant_id', '=', 'messages.tenant_id'))
            ->where('ci.contact_id', $context->contactId)->where('ci.channel_type', 'WHATSAPP')
            ->orderByDesc('messages.sequence')->value('ci.provider_user_id');

        return is_string($sender) && preg_match('/\A[1-9][0-9]{7,14}\z/', $sender) === 1 ? '+'.$sender : null;
    }

    private function visitorMessages(ToolContext $context): Builder
    {
        return DB::table('messages')->where('messages.tenant_id', $context->tenantId)->where('messages.conversation_id', $context->conversationId)
            ->where('messages.channel_account_id', $context->channelAccountId)->where('messages.sequence', '<=', $context->inputSequence)
            ->where('messages.direction', 'INBOUND')->where('messages.sender_type', 'CONTACT');
    }

    private function mentionsPhone(string $message, string $digits, ?string $e164 = null): bool
    {
        // Compare complete number tokens. Comparing digits after stripping punctuation from the whole message
        // would accept a suffix of a longer number or concatenate numbers from separate parts of a message.
        preg_match_all(self::NUMBER, $message, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$number, $offset]) {
            $same = $digits === $this->digits($number) || ($e164 !== null && strlen($this->digits($number)) >= 8 && PhoneNumber::e164($number) === $e164);
            if (! $same || preg_match('/\A(?:\d{4}[.-]\d{1,2}[.-]\d{1,2}|\d{1,2}[.-]\d{1,2}[.-]\d{4})\z/', $number) === 1) {
                continue;
            }
            $before = substr($message, 0, $offset);
            $after = substr($message, $offset + strlen($number));
            if (preg_match('/[\p{L}\p{N}\p{M}@+$-]\z|\b(?:d\.?\h*n\.?\h*i\.?|documento|c[eé]dula)\h*(?:(?:es|nro\.?|n[uú]m(?:ero)?\.?|n[°º])\h*)?[:#=]?\h*\z/iu', $before) === 0
                && preg_match('/\A(?:[\p{L}\p{N}\p{M}@+]|-[\p{L}\p{N}\p{M}])/u', $after) === 0) {
                return true;
            }
        }

        return false;
    }

    private function digits(string $phone): string
    {
        return (string) preg_replace('/[^0-9]/', '', $phone);
    }

    /** @param array<string, mixed> $arguments */
    public function assertReachable(ToolContext $context, array $arguments): void
    {
        if (! isset($arguments['contact_phone']) && ! isset($arguments['contact_email']) && $this->whatsAppPhone($context) !== null) {
            return;
        }
        $contact = DB::table('contacts')->where('tenant_id', $context->tenantId)->where('id', $context->contactId)->first(['phone_e164', 'email', 'profile_json']);
        $declared = isset((json_decode((string) $contact?->profile_json, true) ?: [])['declared_phone']);
        if ($contact?->phone_e164 === null && $contact?->email === null && ! $declared && ! isset($arguments['contact_phone']) && ! isset($arguments['contact_email'])) {
            throw new ToolError('VALIDATION_ERROR', 'Falta un teléfono o email de contacto: pedíselo al visitante.', retryable: true, clarification: 'CONTACT');
        }
    }

    /**
     * EVP-352: the same rule as the panel (EVP-135/176): national numbers ("3885550103", "0388 15 412-3456") are
     * Argentine and become E.164, so the phone shows in the lead. Invalid or incomplete numbers stay declared_phone.
     */
    public function e164(string $raw): ?string
    {
        return PhoneNumber::e164($raw);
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
        // EVP-359: a name read from the Meta profile (an alias, an @username) gives way to the one the visitor says;
        // any other name (advisor, CRM, an earlier declaration) does not, since it no longer equals the Meta one.
        $metaName = $profile['meta_profile']['name'] ?? null;
        if (isset($arguments['contact_name']) && (self::isPlaceholderName($contact->display_name)
            || (is_string($metaName) && $metaName !== '' && $contact->display_name === $metaName))) {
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
