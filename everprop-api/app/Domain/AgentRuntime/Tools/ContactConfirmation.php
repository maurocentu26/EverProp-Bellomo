<?php

namespace App\Domain\AgentRuntime\Tools;

use App\Domain\AgentRuntime\Coordinator\OutputGuard;
use App\Domain\Conversations\Services\ConversationControl;
use App\Domain\Conversations\Services\InboundMessageService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Server-owned snapshots: neither tool arguments nor provider metadata can grant consent. */
final class ContactConfirmation
{
    private const KEY = 'contact_confirmation';

    public const PHRASE = 'Confirmo mis datos';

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

    /** At least one of these must appear: the word that actually says "yes". */
    private const AFFIRMATIVE = ['si', 'sip', 'dale', 'ok', 'okey', 'okay', 'oka', 'correcto', 'correctos', 'correcta',
        'correctas', 'exacto', 'exactos', 'exacta', 'perfecto', 'perfecta', 'confirmo', 'confirmado', 'confirmados',
        'afirmativo', 'claro', 'listo', 'joya', 'bien', 'de_acuerdo', 'por_supuesto', 'asi_es', 'obvio', 'genial', 'buenisimo', 'yes'];

    /** Allowed only next to an affirmative word. Any other word ("no", "pero", "va", "cambia", a name) means it is not a plain yes. */
    private const FILLER = ['esos', 'esas', 'eso', 'esto', 'estos', 'son', 'es', 'esta', 'estan', 'todo', 'todos', 'todas',
        'los', 'las', 'mis', 'datos', 'gracias', 'muchas', 'mil', 'muy', 'te_lo'];

    /** Function words only count inside these fixed phrases, so "qué va", "y si" or "si, de" stay out. */
    private const PHRASES = ['/\bde acuerdo\b/' => 'de_acuerdo', '/\bpor supuesto\b/' => 'por_supuesto', '/\basi es\b/' => 'asi_es',
        '/\bclaro que\b/' => 'claro', '/\bte lo\b/' => 'te_lo'];

    /**
     * EVP-103: a short, natural "yes" confirms the summary ("sí", "Sí, esos son", "dale", "ok 👍", "Confirmo mis datos").
     * Decided here, never by the model. Closed by default: digits, @, a question, any symbol or emoji other than
     * 👍 ✅ 👌, a negation, a correction or any word outside the lists means it is not a yes.
     */
    public static function isAffirmation(string $text): bool
    {
        // Full-width forms ("３８８", "＠", "？") become ASCII first, so they are rejected below like the plain ones.
        $text = (string) \Normalizer::normalize($text, \Normalizer::FORM_KC);
        $text = (string) preg_replace('/(👍|✅|👌)[\x{1F3FB}-\x{1F3FF}\x{FE0F}]*/u', ' ok ', $text);
        if (preg_match('/[^\p{L}\s.,!¡]/u', $text) === 1) {
            return false;
        }
        $text = trim((string) preg_replace('/[^a-z]+/', ' ', strtolower(Str::ascii($text))));
        // "siii", "sisi", "okkk": stretched or doubled, it is still the same yes.
        $text = (string) preg_replace(['/\bs+i+(s+i+)*\b/', '/\bo+k+\b/'], ['si', 'ok'], $text);
        $words = explode(' ', (string) preg_replace(array_keys(self::PHRASES), array_values(self::PHRASES), $text));
        $repeated = array_diff_key($words, array_unique($words));

        return $text !== '' && count($words) <= 8
            && array_diff($repeated, ['si', 'ok']) === []
            && array_intersect($words, self::AFFIRMATIVE) !== []
            && array_diff($words, self::AFFIRMATIVE, self::FILLER) === [];
    }

    /** @param array<string, mixed> $proposal */
    public static function matches(array $proposal, ?object $summary, ?object $firstInbound, int $epoch, int $inputSequence): bool
    {
        return isset($proposal['message_id'], $proposal['sequence']) && $summary !== null && $firstInbound !== null
            && $proposal['epoch'] === $epoch && (int) $summary->control_epoch === $epoch
            && (int) $summary->id === $proposal['message_id'] && (int) $summary->sequence === $proposal['sequence']
            && $summary->direction === 'OUTBOUND' && $summary->sender_type === 'BOT'
            && in_array($summary->delivery_status, ['SENT', 'DELIVERED', 'READ'], true)
            && (int) $firstInbound->sequence === $inputSequence && $inputSequence > $proposal['sequence']
            && $firstInbound->direction === 'INBOUND' && $firstInbound->sender_type === 'CONTACT'
            && $firstInbound->message_type === 'TEXT'
            && self::isAffirmation((string) $firstInbound->text_body);
    }

    /**
     * Runs before any lead procedure. The first attempt prepares a summary, never a lead.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function requireConfirmed(ToolContext $context, string $tool, array $arguments): void
    {
        $this->requirePhoneDetails($context, $arguments);
        foreach (['notes', 'contact_name'] as $field) {
            if (isset($arguments[$field])) {
                // EVP-113: citation marks and invisible characters are never shown in the summary nor stored in the
                // lead. The same clean text is stored, shown and, once confirmed, compared again (cleaning is idempotent).
                $arguments[$field] = app(OutputGuard::class)->citations((string) $arguments[$field])[0];
            }
        }
        ksort($arguments);
        $allowed = $this->locked($context, function (object $session, array &$state) use ($context, $tool, $arguments): bool {
            $pending = $state[self::KEY] ?? null;
            if (($pending['confirmed_sequence'] ?? null) === $context->inputSequence
                && $pending['epoch'] === $context->epoch && $pending['tool'] === $tool
                && $this->sameArguments($pending['arguments'], $arguments)) {
                return true;
            }
            // One immutable proposal per turn; a second model call cannot replace what will be shown.
            if (($pending['run_id'] ?? null) !== $context->runId) {
                $whatsappPhone = $context->channelType === 'WHATSAPP'
                    ? DB::table('contacts')->where('tenant_id', $context->tenantId)->where('id', $context->contactId)->value('phone_e164')
                    : null;
                $visible = [
                    'Nombre' => $arguments['contact_name'] ?? null,
                    'Teléfono' => $arguments['contact_phone'] ?? ($whatsappPhone !== null ? (string) $whatsappPhone : null),
                    'Correo' => $arguments['contact_email'] ?? null,
                ];
                $visible = array_filter($visible, fn (?string $value): bool => trim($value ?? '') !== '');
                // EVP-247: short and informal; the confirmation itself (a plain "yes" decided here) does not change.
                $summary = match (true) {
                    // The "yes" confirms every line below (request and property too), so the question names the request.
                    isset($visible['Teléfono'], $visible['Correo']) => '¿Anoto tu consulta así? Te contactamos a este número o mail.',
                    isset($visible['Teléfono']) => '¿Anoto tu consulta así? Te contactamos a este número.',
                    isset($visible['Correo']) => '¿Anoto tu consulta así? Te escribimos a este mail.',
                    default => '¿Anoto tu consulta así?',
                };
                $summary .= "\n\n";
                if (isset($arguments['property_id'])) {
                    // EVP-256: never the unit code (technical data, not for the lead): the project, else a title that does
                    // not carry the code ("Lote L-101" does), else a neutral phrase.
                    $property = DB::table('properties as p')
                        ->leftJoin('projects as pr', fn ($j) => $j->on('pr.id', '=', 'p.project_id')->on('pr.tenant_id', '=', 'p.tenant_id')->whereNull('pr.deleted_at'))
                        ->where('p.tenant_id', $context->tenantId)->where('p.public_id', $arguments['property_id'])
                        ->first(['p.code', 'p.title', 'pr.name as project']);
                    $title = trim((string) ($property->title ?? ''));
                    $code = trim((string) ($property->code ?? ''));
                    $visible['Propiedad'] = match (true) {
                        trim((string) ($property->project ?? '')) !== '' => trim((string) $property->project),
                        $title !== '' && ($code === '' || (! str_contains(mb_strtolower($title), mb_strtolower($code))
                            && ! app(OutputGuard::class)->namesUnitCode($title, [$code], ''))) => $title,
                        default => 'la propiedad que consultaste',
                    };
                    // EVP-247: interest_level (HIGH/MEDIUM/LOW) is the model's internal estimate, not something the visitor said.
                }
                if (trim($arguments['notes'] ?? '') !== '') {
                    $visible['Consulta'] = $arguments['notes'];
                }
                foreach ($visible as $label => $value) {
                    // Quote untrusted fields so embedded newlines cannot impersonate another label; stored names and titles
                    // also lose invisible characters and marks (EVP-113).
                    $summary .= $label.': '.json_encode(app(OutputGuard::class)->citations((string) $value)[0], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
                }
                $summary .= "\n".'Si está bien, respondé «sí» y lo anoto. Si hay que cambiar algo, decime qué.';
                $state[self::KEY] = ['run_id' => $context->runId, 'epoch' => $context->epoch, 'tool' => $tool,
                    'arguments' => $arguments, 'summary' => $summary];
            }

            return false;
        });
        if (! $allowed) {
            throw new ToolError('VALIDATION_ERROR', 'Los datos aún no tienen confirmación del cliente. Se mostrará el resumen para confirmar.');
        }
    }

    /** @param array<string, mixed> $arguments */
    public function requirePhoneDetails(ToolContext $context, array $arguments): void
    {
        if (! $this->phoneRequested($context)) {
            return;
        }
        $nameMissing = trim((string) ($arguments['contact_name'] ?? '')) === '';
        $phoneMissing = $context->channelType !== 'WHATSAPP' && trim((string) ($arguments['contact_phone'] ?? '')) === '';
        if ($nameMissing || $phoneMissing) {
            $context->contactQuestion = match (true) {
                $nameMissing && $phoneMissing => '¿Me pasás tu nombre y el teléfono al que querés que te llame un asesor?',
                $nameMissing => '¿Me pasás tu nombre para que te llame un asesor?',
                default => '¿A qué teléfono querés que te llame un asesor?',
            };
            throw new ToolError('VALIDATION_ERROR', $context->contactQuestion);
        }
    }

    /**
     * EVP-113: a summary split into the visitor's request (the "Consulta" value, JSON-quoted on its own line, so no
     * other field can impersonate it) and the rest, with that value removed.
     *
     * @return array{0: string, 1: string}
     */
    public static function request(string $summary): array
    {
        if (preg_match('/^Consulta: (".*")$/mu', $summary, $m) !== 1) {
            return [$summary, ''];
        }

        return [str_replace($m[0], 'Consulta:', $summary), (string) json_decode($m[1])];
    }

    /** @param array<string, mixed> $stored
     * @param  array<string, mixed>  $arguments
     */
    private function sameArguments(array $stored, array $arguments): bool
    {
        ksort($stored);

        return $stored === $arguments;
    }

    /** Returns only a newly prepared summary for this run, never an older or confirmed one. */
    public function summary(ToolContext $context): ?string
    {
        $session = $this->session($context)->first(['state_json']);
        $pending = (json_decode((string) $session?->state_json, true) ?: [])[self::KEY] ?? null;

        return ($pending['run_id'] ?? null) === $context->runId && ! isset($pending['message_id']) ? $pending['summary'] : null;
    }

    /**
     * EVP-192: the property the pending summary names. Its code and title are server data shown in the summary, so
     * they back the summary even when the property came from an earlier turn.
     */
    public function pendingPropertyId(ToolContext $context): ?string
    {
        $session = $this->session($context)->first(['state_json']);
        $pending = (json_decode((string) $session?->state_json, true) ?: [])[self::KEY] ?? null;
        $id = $pending['arguments']['property_id'] ?? null;

        return ($pending['run_id'] ?? null) === $context->runId && is_string($id) ? $id : null;
    }

    /** @param array<string, mixed> $reply */
    public function bind(ToolContext $context, string $text, array $reply): void
    {
        $this->locked($context, function (object $session, array &$state) use ($context, $text, $reply): void {
            $pending = $state[self::KEY] ?? null;
            if (($pending['run_id'] ?? null) === $context->runId && $pending['summary'] === $text && ! isset($pending['message_id'])) {
                $state[self::KEY] += ['message_id' => (int) $reply['message_id'], 'sequence' => (int) $reply['sequence']];
            }
        });
    }

    /**
     * Accepts only the next real customer message; corrections/nontext invalidate the old snapshot.
     *
     * @return array{tool: string, arguments: array<string, mixed>}|null
     */
    public function receive(ToolContext $context): ?array
    {
        return $this->locked($context, function (object $session, array &$state) use ($context): ?array {
            $pending = $state[self::KEY] ?? null;
            if ($pending === null) {
                return null;
            }
            $messages = fn () => DB::table('messages')->where('tenant_id', $context->tenantId)->where('conversation_id', $context->conversationId);
            $summary = isset($pending['message_id']) ? $messages()->where('id', $pending['message_id'])->first() : null;
            $first = isset($pending['sequence']) ? $messages()->where('sequence', '>', $pending['sequence'])
                ->where('direction', 'INBOUND')->orderBy('sequence')->first() : null;
            // A burst ("ok" then "pero cambiá el mail") is not a plain yes: anything the customer sent after it voids it.
            $followUp = $messages()->where('sequence', '>', $context->inputSequence)->where('direction', 'INBOUND')
                ->where('sender_type', 'CONTACT')->exists();
            if ($followUp || ! self::matches($pending, $summary, $first, $context->epoch, $context->inputSequence)) {
                unset($state[self::KEY]);

                return null;
            }
            $state[self::KEY]['confirmed_sequence'] = $context->inputSequence;

            return ['tool' => $pending['tool'], 'arguments' => $pending['arguments']];
        });
    }

    private function session(ToolContext $context): Builder
    {
        return DB::table('chatbot_sessions')->where('tenant_id', $context->tenantId)->where('conversation_id', $context->conversationId)
            ->where('id', DB::table('chatbot_runs')->where('tenant_id', $context->tenantId)->where('id', $context->runId)->value('session_id'))
            ->where('status', 'ACTIVE');
    }

    /** Conversation-first lock order matches ToolExecutions and ConversationControl. */
    private function locked(ToolContext $context, callable $callback): mixed
    {
        return DB::transaction(function () use ($context, $callback): mixed {
            $conversation = app(ConversationControl::class)->lock($context->tenantId, $context->conversationId);
            if ((int) $conversation->control_epoch !== $context->epoch || ! in_array($conversation->control_state, ConversationControl::BOT_STATES, true)) {
                throw new ToolError('STALE_CONTROL', 'La conversación ya no está a cargo del asistente.');
            }
            $session = $this->session($context)->lockForUpdate()->first(['id', 'state_json']);
            if ($session === null) {
                throw new ToolError('STALE_CONTROL', 'La sesión del asistente ya no está activa.');
            }
            $state = json_decode((string) $session->state_json, true) ?: [];
            $result = $callback($session, $state);
            DB::table('chatbot_sessions')->where('tenant_id', $context->tenantId)->where('id', $session->id)
                ->update(['state_json' => json_encode($state, JSON_THROW_ON_ERROR)]);

            return $result;
        }, 3);
    }
}
