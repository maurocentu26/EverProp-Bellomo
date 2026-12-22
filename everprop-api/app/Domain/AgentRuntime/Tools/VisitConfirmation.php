<?php

namespace App\Domain\AgentRuntime\Tools;

use App\Domain\AgentRuntime\Coordinator\OutputGuard;
use App\Domain\Inventory\Enums\ProjectStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The widget's visit draft is grounded in visitor messages before it can be shown for consent. */
final class VisitConfirmation
{
    private const WINDOW = 20;

    /**
     * @param  array<string, mixed>  $arguments
     * @param  list<array{start_utc: string, end_utc: string, timezone: string}>  $slots
     */
    public function summary(ToolContext $context, array $arguments, array $slots): string
    {
        $messages = DB::table('messages')->where('tenant_id', $context->tenantId)->where('conversation_id', $context->conversationId)
            ->where('channel_account_id', $context->channelAccountId)->where('sequence', '<=', $context->inputSequence)
            ->where('direction', 'INBOUND')->where('sender_type', 'CONTACT')->where('message_type', 'TEXT')
            ->orderByDesc('sequence')->limit(self::WINDOW)->get(['text_body', 'occurred_at']);

        $visitTurns = [];
        $intent = false;
        foreach ($messages as $message) {
            $visitTurns[] = $message;
            $text = strtolower(Str::ascii((string) $message->text_body));
            if (preg_match('/\b(?:no|cancel[ao])\b[^.!?\n]{0,45}\b(?:visit\w*|agend\w*|reserv\w*)\b/', $text)) {
                break;
            }
            if (preg_match('/\b(?:(?:quiero|queremos|quisiera|necesito|podemos|puedo|me gustaria|solicito)\b[^.!?\n]{0,60}\b(?:visit\w*|agendar|coordinar)|(?:agendame|anotame|coordiname)\b[^.!?\n]{0,30}\bvisita)\b/', $text)) {
                $intent = true;
                break;
            }
        }
        if (! $intent) {
            $this->clarify($context, '¿Querés solicitar una visita? Decime qué proyecto o propiedad querés visitar.');
        }
        $visitor = array_map(fn (object $message): string => (string) $message->text_body, $visitTurns);
        $destination = $this->destination($context, $arguments, $visitor);
        $lines = ['¿Querés que registre esta solicitud de visita?', 'Destino: '.$destination];
        foreach ($slots as $slot) {
            $start = CarbonImmutable::parse($slot['start_utc'])->setTimezone($slot['timezone']);
            $end = CarbonImmutable::parse($slot['end_utc'])->setTimezone($slot['timezone']);
            if (! array_any($visitTurns, fn (object $message): bool => $this->mentionsSlot($message, $start, $end))) {
                $this->clarify($context, '¿En qué fecha y a qué hora querés ir?');
            }
            $lines[] = 'Franja: '.$start->format('d/m/Y H:i').'–'.$end->format($end->isSameDay($start) ? 'H:i' : 'd/m/Y H:i').' (hora local)';
        }

        $email = $arguments['contact_email'] ?? null;
        $phone = $arguments['contact_phone'] ?? null;
        if (($email === null && $phone === null)
            || ($email !== null && ! array_any($visitor, fn (string $text): bool => $this->mentionsEmail($text, $email)))
            || ($phone !== null && ! array_any($visitor, fn (string $text): bool => $this->mentionsPhone($text, $phone)))) {
            $this->clarify($context, '¿Me pasás el teléfono o correo que querés dejar para la solicitud?');
        }
        $this->assertContactUnchanged($context, $arguments);
        if (isset($arguments['contact_name'])) {
            $name = $arguments['contact_name'];
            if (! preg_match('/\A[\p{L}\p{M} .’\x27-]+\z/u', $name)
                || ! array_any($visitor, fn (string $text): bool => $this->mentions($text, $name))) {
                $this->clarify($context, '¿A nombre de quién querés dejar la solicitud?');
            }
            $lines[] = 'Nombre: '.$name;
        }
        if ($phone !== null) {
            $lines[] = 'Teléfono: '.$phone;
        }
        if ($email !== null) {
            $lines[] = 'Correo: '.$email;
        }

        return implode("\n", $lines)."\n\nSi está bien, respondé «sí» para solicitarla. Un asesor revisará la franja.";
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  list<string>  $visitor
     */
    private function destination(ToolContext $context, array $arguments, array $visitor): string
    {
        if (isset($arguments['project_id'])) {
            $id = $arguments['project_id'];
            $project = app(WidgetProjectCards::class)->allowedIds($context->tenantId, [$id]) === [$id]
                ? DB::table('projects')->where('tenant_id', $context->tenantId)->where('public_id', $id)->value('name')
                : null;
            if (is_string($project) && preg_match('/\A[\p{L}\p{M}\p{N} .’\x27-]+\z/u', $project)
                && array_any($visitor, fn (string $text): bool => $this->mentions($text, $project))) {
                return $project;
            }
        } else {
            $label = $this->unitLabel($context, $arguments['property_id'], $visitor);
            if ($label !== null) {
                return $label;
            }
        }
        $this->clarify($context, '¿Qué proyecto o propiedad querés visitar? Escribime el nombre o el código de la unidad.');
    }

    /** @param list<string> $visitor */
    private function unitLabel(ToolContext $context, string $id, array $visitor): ?string
    {
        $inventory = app(PublicInventory::class);
        $property = $inventory->find($context->tenantId, $id, true);
        if ($property === null) {
            return null;
        }
        $code = (string) $property->code;
        $title = trim((string) $property->title);
        $message = implode("\n", $visitor);
        $codeNamed = $this->mentions($message, $code);
        $titleNamed = $this->mentions($message, $title);
        if (! $codeNamed && ! $titleNamed) {
            return null;
        }
        // A generic label is safe only when the visitor's current request identifies a single unit code.
        $guard = app(OutputGuard::class);
        preg_match_all('/\b(?:lote|unidad|depto|departamento|terreno)\s+(\d+)\b|\b([a-z0-9]+-[a-z0-9-]+)\b/iu', $message, $tokens, PREG_SET_ORDER);
        $candidates = array_unique(array_filter([...$guard->codeCandidates($message), $code, ...array_map(
            fn (array $token): string => $token[2] ?? $token[1], $tokens,
        )]));
        $codes = $inventory->query($context->tenantId, true)->whereIn('p.code', $candidates)->pluck('p.code')->all();
        if (array_any($codes, fn (string $candidate): bool => $candidate !== $code && $this->mentions($message, $candidate))) {
            return null;
        }
        if ($title !== '' && ! $this->mentions($title, $code)
            && preg_match('/\A[\p{L}\p{M}\p{N} .’\x27-]+\z/u', $title)
            && ! $guard->namesUnitCode($title, $codes, '') && $guard->check($title, [], []) === []
            && count($inventory->query($context->tenantId, true)->where('p.title', $title)->limit(2)->pluck('p.id')->all()) === 1) {
            return $title;
        }

        return $codeNamed ? 'la unidad que indicaste' : null;
    }

    private function mentions(string $text, string $name): bool
    {
        $name = trim(Str::ascii($name));

        return $name !== '' && preg_match('/(?<![a-z0-9])'.preg_quote($name, '/').'(?![a-z0-9])/i', Str::ascii($text)) === 1;
    }

    private function mentionsEmail(string $text, string $email): bool
    {
        preg_match_all('/[a-z0-9._%+\-]+@[a-z0-9.-]+\.[a-z]{2,}/i', $text, $matches);

        return in_array(strtolower($email), array_map('strtolower', $matches[0]), true);
    }

    /**
     * Called with the conversation locked. Serialize a visit write with inventory publication changes.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function assertDestinationVisible(ToolContext $context, array $arguments): void
    {
        $project = isset($arguments['project_id']);
        if ($project) {
            $projectId = DB::table('projects')->where('tenant_id', $context->tenantId)->where('public_id', $arguments['project_id'])
                ->whereNull('deleted_at')->whereIn('status', ProjectStatus::publicValues())->lockForUpdate()->value('id');
        } else {
            $unit = app(PublicInventory::class)->query($context->tenantId, true)->where('p.public_id', $arguments['property_id'])
                ->lockForUpdate()->first(['p.project_id']);
            if ($unit === null) {
                throw new ToolError('NOT_FOUND', 'La propiedad no está disponible.');
            }
            $projectId = $unit->project_id;
        }
        if (! $project && $projectId === null) {
            return;
        }
        $landing = DB::table('project_landing')->where('tenant_id', $context->tenantId)->where('project_id', $projectId)
            ->lockForUpdate()->first(['is_visible']);
        if (! ($landing->is_visible ?? false) || $projectId === null) {
            throw new ToolError('NOT_FOUND', 'El proyecto no está disponible.');
        }
    }

    private function mentionsPhone(string $text, string $phone): bool
    {
        $digits = preg_replace('/\D/', '', $phone);
        $text = Str::ascii($text);
        // Require a contact label, an explicitly international number, or a standalone phone answer.
        preg_match_all('/(?:\b(?:telefono|celular|cel|wsp|whatsapp)\b\s*(?:es\s+|al\s+|:\s*)*|(?=\+)|^\s*(?=\+?\(?\d[0-9 ().-]+\s*$))(\+?\(?\d(?:[ ().-]*\d){6,14})(?![0-9 ().-]*\d)/im', $text, $matches);

        return array_any($matches[1], fn (string $candidate): bool => preg_replace('/\D/', '', $candidate) === $digits
            && ! preg_match('/^\d{2,4}-\d{1,2}-\d{2,4}$/D', $candidate));
    }

    /** @param array<string, mixed> $arguments */
    public function assertContactUnchanged(ToolContext $context, array $arguments, bool $lock = false): void
    {
        $contact = DB::table('contacts')->where('tenant_id', $context->tenantId)->where('id', $context->contactId)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first(['email', 'phone_e164', 'profile_json', 'display_name']);
        $declared = json_decode((string) $contact?->profile_json, true)['declared_phone'] ?? null;
        $phone = $contact->phone_e164 ?? $declared;
        if ((isset($arguments['contact_email'], $contact->email) && strcasecmp($arguments['contact_email'], $contact->email) !== 0)
            || (isset($arguments['contact_phone'], $phone)
                && preg_replace('/\D/', '', $arguments['contact_phone']) !== preg_replace('/\D/', '', (string) $phone))
            || (isset($arguments['contact_name']) && ! in_array($contact?->display_name, [null, '', 'Visitante Web', 'Visitante del chat web', 'Contacto sin nombre'], true)
                && mb_strtolower(trim($arguments['contact_name'])) !== mb_strtolower(trim($contact->display_name)))) {
            $this->clarify($context, 'Ya hay otros datos de contacto registrados. ¿Querés usar el teléfono o correo que ya informaste, o seguir con un asesor?');
        }
    }

    private function mentionsSlot(object $message, CarbonImmutable $start, CarbonImmutable $end): bool
    {
        if ($start->second !== 0 || $end->second !== 0) {
            return false;
        }
        $text = strtolower(Str::ascii((string) $message->text_body));
        $at = CarbonImmutable::parse($message->occurred_at, 'UTC')->setTimezone($start->timezone);
        $date = [preg_quote($start->format('Y-m-d'), '/'), '0?'.$start->day.'\/0?'.$start->month.'(?:\/'.$start->year.')?(?![\/\d])'];
        $daysAhead = (int) $at->startOfDay()->diffInDays($start->startOfDay(), false);
        $relative = match ($daysAhead) {
            0 => '(?:hoy)',
            1 => '(?<!pasado )manana',
            2 => 'pasado manana',
            default => null,
        };
        if ($relative !== null) {
            $date[] = $relative;
        }
        if ($daysAhead >= 0 && $daysAhead < 7) {
            $date[] = strtolower(Str::ascii($start->locale('es')->isoFormat('dddd')));
        }
        // Use the tenant's 24-hour clock. A meridiem or an imprecise hour needs clarification.
        $time = '(?:[01]?\d|2[0-3])(?::[0-5]\d)?(?![\d:\/\w]|\s*(?:[ap]\.?\s*m\b|de la (?:tarde|noche)))';
        $clock = '(?<start>'.$time.')(?:\s*(?:a|hasta|[-–])\s*(?:las?\s+)?(?<end>'.$time.')|(?!\s*(?:a|hasta|[-–])\s*(?:las?\s+)?\d))';
        $specifiedDay = '\b(?:'.implode('|', $date).')(?:t|(?:,\s*|\s+)(?:(?:a las?|de)\s+)?)';
        // A second time can repeat the date or continue it with “o a las …”.
        preg_match_all('/(?:'.$specifiedDay.'|(?<=.)\G\s+o\s+(?:a las?\s+)?)'.$clock.'/u', $text, $times, PREG_SET_ORDER);
        foreach ($times as $time) {
            if ($this->isTime($time['start'], $start) && (isset($time['end'])
                ? $start->isSameDay($end) && $this->isTime($time['end'], $end)
                : $start->addHour()->equalTo($end))) {
                return true;
            }
        }

        return false;
    }

    private function isTime(string $written, CarbonImmutable $expected): bool
    {
        [$hour, $minute] = explode(':', $written) + [1 => '00'];

        return (int) $hour === $expected->hour && (int) $minute === $expected->minute;
    }

    private function clarify(ToolContext $context, string $question): never
    {
        $context->contactQuestion = $question;

        throw new ToolError('VALIDATION_ERROR', $question);
    }
}
