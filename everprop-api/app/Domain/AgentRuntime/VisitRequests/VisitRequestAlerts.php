<?php

namespace App\Domain\AgentRuntime\VisitRequests;

use App\Console\Commands\PruneDomainOutbox;
use App\Domain\CRM\Notifications\FollowUpNotification;
use App\Domain\Identity\Enums\RoleCode;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Ramsey\Uuid\Uuid;

/**
 * Tells the sales team that a client asked for a visit: bell plus web push when it is requested, and one reminder
 * (managers included) if nobody resolved it. The text names the place and time, never the client: it can reach a
 * lock screen. Sessions of «Probar asistente» never alert anyone.
 */
final class VisitRequestAlerts
{
    private const URL = '/admin/solicitudes-visita';

    private const REMIND_AFTER_MINUTES = 60;

    /** A visit that starts within the hour cannot wait that long. */
    private const REMIND_SOON_AFTER_MINUTES = 15;

    private const MAX_REMINDERS_PER_RUN = 30;

    private const SUPERVISORS = ['TENANT_ADMIN', 'SALES_MANAGER'];

    /** Call it in the transaction that records the request; a failed alert never undoes it and the reminder covers it. */
    public function requested(int $tenantId, int $requestId, string $channelType): void
    {
        DB::afterCommit(function () use ($tenantId, $requestId, $channelType): void {
            rescue(function () use ($tenantId, $requestId, $channelType): void {
                if ($this->pending($tenantId)->where('vr.id', $requestId)->doesntExist()) {
                    return; // a test session must not spend the cap below
                }
                $send = fn () => retry([100, 400], fn () => $this->send($tenantId, $requestId, reminder: false));
                // Anonymous web sessions are cheap to open: same cap per tenant as new conversations.
                $channelType === 'WEB_CHAT'
                    ? RateLimiter::attempt('visit-alert:'.$tenantId, (int) config('conversations.web_new_conversation_alerts_per_10_minutes'), $send, 600)
                    : $send();
            });
        });
    }

    /** One reminder per request still waiting after an hour, or sooner if the visit is about to start. */
    public function remind(int $tenantId): int
    {
        $now = CarbonImmutable::now('UTC');
        // As far back as the claims are kept: past that it would be sent again.
        $days = max(PruneDomainOutbox::MIN_RETENTION_DAYS, (int) config('conversations.outbox_retention_days'));
        $waiting = $this->pending($tenantId)
            ->whereBetween('vr.created_at', [$now->subDays($days), $now->subMinutes(self::REMIND_SOON_AFTER_MINUTES)])
            ->orderBy('vr.id')->get();
        $reminded = DB::table('domain_outbox')->where('tenant_id', $tenantId)
            ->whereIn('idempotency_key', $waiting->map(fn (object $request) => $this->reminderKey($request->public_id)))->pluck('idempotency_key')->all();
        $sent = 0;
        foreach ($waiting as $request) {
            if (in_array($this->reminderKey($request->public_id), $reminded, true)) {
                continue;
            }
            $next = $this->nextSlot($request);
            $due = $next !== null && ($now->subMinutes(self::REMIND_AFTER_MINUTES)->greaterThanOrEqualTo(CarbonImmutable::parse($request->created_at, 'UTC'))
                || $now->addHour()->greaterThanOrEqualTo($next['start_utc']));
            if ($due && rescue(fn () => $this->send($tenantId, (int) $request->id, reminder: true), false) && ++$sent >= self::MAX_REMINDERS_PER_RUN) {
                break; // a flood waits for the next run
            }
        }

        return $sent;
    }

    /** Somebody answered it: the others stop seeing it as pending. */
    public function resolved(int $tenantId, string $requestPublicId): void
    {
        $ids = User::query()->where('tenant_id', $tenantId)->pluck('id')
            ->flatMap(fn ($userId) => [$this->notificationId(false, $requestPublicId, (int) $userId), $this->notificationId(true, $requestPublicId, (int) $userId)]);
        rescue(fn () => DB::table('notifications')->whereIn('id', $ids)->whereNull('read_at')->update(['read_at' => now()]));
    }

    /**
     * The request stays locked while its alerts are stored, so answering it waits and then clears all of them. The
     * reminder's claim commits with its alerts: a failure leaves nothing behind and the next run tries again.
     */
    private function send(int $tenantId, int $requestId, bool $reminder): bool
    {
        return DB::transaction(function () use ($tenantId, $requestId, $reminder): bool {
            DB::table('visit_requests')->where('tenant_id', $tenantId)->where('id', $requestId)->lockForUpdate()->value('id');
            $request = $this->pending($tenantId)->where('vr.id', $requestId)->first();
            $users = $request === null ? collect() : $this->recipients($tenantId, $request, $reminder);
            if ($users->isEmpty() || ($reminder && ! $this->claimReminder($tenantId, $request))) {
                return false;
            }
            $place = $this->describe($request);
            foreach ($users as $user) {
                $notification = $reminder
                    ? new FollowUpNotification('VISIT_REQUEST_REMINDER', 'Una visita sigue sin confirmar', $place.' Todavía nadie la confirmó.',
                        'Un cliente espera que confirmes su visita.', self::URL)
                    : new FollowUpNotification('VISIT_REQUESTED', 'Nueva solicitud de visita', $place,
                        'Un cliente pidió una visita. Confirmala o proponé otro horario.', self::URL);
                $notification->id = $this->notificationId($reminder, $request->public_id, (int) $user->id);
                try {
                    $user->notify($notification);
                } catch (UniqueConstraintViolationException) {
                    // already told about this request
                }
            }

            return true;
        });
    }

    private function claimReminder(int $tenantId, object $request): bool
    {
        return DB::table('domain_outbox')->insertOrIgnore([
            'tenant_id' => $tenantId, 'aggregate_type' => 'VISIT_REQUEST', 'aggregate_id' => $request->id,
            'event_type' => 'VISIT_REQUEST_REMINDED', 'idempotency_key' => $this->reminderKey($request->public_id),
            'payload_json' => json_encode(['schema_version' => 1, 'visit_request_id' => (int) $request->id], JSON_THROW_ON_ERROR),
            'status' => 'PENDING', 'available_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.v'),
        ]) === 1;
    }

    private function reminderKey(string $requestPublicId): string
    {
        return 'visit-request-reminded:'.$requestPublicId;
    }

    private function notificationId(bool $reminder, string $requestPublicId, int $userId): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_OID, 'visit-request:'.($reminder ? 'reminder' : 'new').":{$requestPublicId}:{$userId}")->toString();
    }

    private function pending(int $tenantId): Builder
    {
        return DB::table('visit_requests as vr')
            ->join('conversations as c', fn ($j) => $j->on('c.id', '=', 'vr.conversation_id')->on('c.tenant_id', '=', 'vr.tenant_id'))
            ->leftJoin('properties as p', fn ($j) => $j->on('p.id', '=', 'vr.property_id')->on('p.tenant_id', '=', 'vr.tenant_id'))
            ->leftJoin('projects as pr', fn ($j) => $j->on('pr.id', '=', 'vr.project_id')->on('pr.tenant_id', '=', 'vr.tenant_id'))
            ->where('vr.tenant_id', $tenantId)->where('vr.status', 'REQUESTED')
            ->whereNotExists(fn ($q) => $q->from('assistant_test_sessions as s')->whereColumn('s.tenant_id', 'vr.tenant_id')->whereColumn('s.conversation_id', 'vr.conversation_id'))
            ->select(['vr.id', 'vr.public_id', 'vr.created_at', 'vr.conversation_id', 'vr.preferred_slots_json', 'c.assigned_user_id', 'p.title as property_title', 'pr.name as project_name']);
    }

    /**
     * Who can answer it, mirroring AdminVisitRequestController (visible and confirm): the conversation's advisor, or
     * the whole sales team if nobody has it, minus advisors who would be refused because the lead is someone else's.
     * If that leaves nobody, the supervisors.
     *
     * @return Collection<int, User>
     */
    private function recipients(int $tenantId, object $request, bool $supervisors): Collection
    {
        $leadId = DB::table('chatbot_sessions')->where('tenant_id', $tenantId)->where('conversation_id', $request->conversation_id)
            ->whereNotNull('lead_id')->orderByDesc('id')->value('lead_id');
        $leadOwner = $leadId === null ? null : DB::table('leads')->where('tenant_id', $tenantId)->where('id', $leadId)->whereNull('deleted_at')->value('assigned_user_id');
        [$managers, $advisors] = User::query()->where('tenant_id', $tenantId)->where('status', 'ACTIVE')->whereNull('deleted_at')
            ->whereIn('role_code', [RoleCode::SALES_ADVISOR->value, ...self::SUPERVISORS])->get()
            ->partition(fn (User $user) => in_array($user->role()->value, self::SUPERVISORS, true));
        $team = $managers->concat($leadOwner === null ? $advisors : $advisors->where('id', (int) $leadOwner));
        if ($request->assigned_user_id === null) {
            return $team;
        }
        $owner = $team->where('id', (int) $request->assigned_user_id);

        return $owner->isEmpty() || $supervisors ? $owner->concat($managers)->unique('id') : $owner;
    }

    /** @return array{start_utc: string, end_utc: string, timezone: string}|null The first preferred time that has not passed. */
    private function nextSlot(object $request): ?array
    {
        /** @var list<array{start_utc: string, end_utc: string, timezone: string}> $slots */
        $slots = json_decode((string) $request->preferred_slots_json, true, flags: JSON_THROW_ON_ERROR);

        return collect($slots)->sortBy('start_utc')->first(fn (array $slot) => CarbonImmutable::parse($slot['end_utc'])->isFuture());
    }

    private function describe(object $request): string
    {
        $place = $request->project_name ?? $request->property_title ?? 'una propiedad';
        $slot = $this->nextSlot($request);

        return "Pidieron visitar {$place}".($slot === null ? '.' : CarbonImmutable::parse($slot['start_utc'])->setTimezone($slot['timezone'])
            ->locale('es')->isoFormat(' [el] dddd D/M [a las] HH:mm').'.');
    }
}
