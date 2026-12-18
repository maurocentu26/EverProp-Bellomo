<?php

namespace App\Domain\Conversations\Http\Controllers;

use App\Domain\AgentRuntime\Coordinator\AgentCoordinator;
use App\Domain\AgentRuntime\Coordinator\CopilotFailure;
use App\Domain\Conversations\Jobs\DispatchOutboundJob;
use App\Domain\Conversations\Services\BusinessHours;
use App\Domain\Conversations\Services\ChannelPolicy;
use App\Domain\Conversations\Services\ConversationAttachments;
use App\Domain\Conversations\Services\ConversationControl;
use App\Domain\Conversations\Services\InboundMessageService;
use App\Domain\Conversations\Services\MetaWebhookProcessor;
use App\Domain\Conversations\Services\OutboundDispatcher;
use App\Domain\Conversations\Services\WhatsAppMediaFetcher;
use App\Domain\Conversations\Services\WhatsAppTemplates;
use App\Domain\CRM\LeadAccessPolicy;
use App\Domain\CRM\Services\CreateOrGetOpenLeadProcedure;
use App\Domain\CRM\Services\LeadAssignments;
use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Shared inbox API (S04 backend) and handoff actions (S07).
 * Visibility: TENANT_ADMIN / SALES_MANAGER / READ_ONLY see every conversation of the tenant;
 * SALES_ADVISOR sees conversations assigned to them plus unassigned ones waiting for a human.
 */
final class AdminConversationController extends Controller
{
    private const VIEW_ROLES = [RoleCode::TENANT_ADMIN, RoleCode::SALES_MANAGER, RoleCode::SALES_ADVISOR, RoleCode::READ_ONLY, RoleCode::ASSISTANT_TESTER];

    /** EVP-125: social channels whose unanswered DMs are "possible leads" (they never create a lead on their own). */
    private const SOCIAL_CHANNELS = ['INSTAGRAM_DM', 'FACEBOOK_MESSENGER', 'WHATSAPP'];

    public function __construct(private readonly ConversationControl $control) {}

    // Resolved per call: controllers are cached on the route, the tenant context is per request.
    private function tenantId(): int
    {
        return app(TenantContext::class)->id();
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->viewer($request);
        $filters = $request->validate([
            'state' => 'nullable|in:AI_ACTIVE,WAITING_TOOL,WAITING_HUMAN,TRANSITION_PENDING,HUMAN_ACTIVE,CLOSED',
            'mine' => 'nullable|boolean', 'unread' => 'nullable|boolean', 'q' => 'nullable|string|min:2|max:100',
            'possible_leads' => 'nullable|boolean',
        ]);
        $possibleLeads = $request->boolean('possible_leads');
        $page = $this->visible($user)
            ->when($possibleLeads, fn ($q) => $this->possibleLeads($q))
            ->when($filters['state'] ?? null, fn ($q, $s) => $q->where('c.control_state', $s))
            ->when(trim($filters['q'] ?? ''), fn ($q, $term) => $this->search($q, $term))
            ->when($request->boolean('mine'), fn ($q) => $q->where('c.assigned_user_id', $user->id))
            ->when($request->boolean('unread'), fn ($q) => $q->where('c.unread_count', '>', 0))
            ->leftJoin('contacts as ct', fn ($j) => $j->on('ct.id', '=', 'c.contact_id')->on('ct.tenant_id', '=', 'c.tenant_id'))
            ->join('channel_accounts as ca', fn ($j) => $j->on('ca.id', '=', 'c.channel_account_id')->on('ca.tenant_id', '=', 'c.tenant_id'))
            ->leftJoin('users as u', fn ($j) => $j->on('u.id', '=', 'c.assigned_user_id')->on('u.tenant_id', '=', 'c.tenant_id'))
            // EVP-15: the "waiting" queue goes oldest wait first, so what arrived overnight is on top in the morning.
            ->when(($filters['state'] ?? null) === 'WAITING_HUMAN' || $possibleLeads, fn ($q) => $q->orderByRaw('waiting_since IS NULL')->orderBy('waiting_since'))
            ->orderByDesc('c.last_activity_at')->orderByDesc('c.id')
            ->select(['c.public_id', 'c.control_state', 'c.control_epoch', 'c.unread_count', 'c.last_activity_at', 'c.status',
                'ca.channel_type', 'ct.display_name', 'ct.phone_e164', 'ct.email', 'ct.profile_json',
                'u.public_id as assigned_user_id', 'u.display_name as assigned_user_name'])
            // Last message preview: one row per conversation through uq_messages_sequence.
            ->selectSub($this->lastMessage('LEFT(m.text_body, 140)'), 'preview_text')
            ->selectSub($this->lastMessage('m.sender_type'), 'preview_sender')
            ->selectSub($this->lastMessage('m.message_type'), 'preview_type')
            ->selectSub($this->lastMessage("JSON_UNQUOTE(JSON_EXTRACT(m.metadata_json, '$.event_kind'))"), 'preview_event_kind')
            ->selectSub($this->waitingSince(), 'waiting_since')
            ->simplePaginate(50);
        $hours = app(BusinessHours::class);

        return response()->json([
            'meta' => ['next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null],
            'data' => collect($page->items())->map(fn ($c) => [
                'id' => $c->public_id, 'state' => $c->control_state, 'epoch' => (int) $c->control_epoch,
                'channel' => $c->channel_type, 'contact_name' => $this->resolveContactName($c), 'unread' => (int) $c->unread_count,
                'assigned_user' => $c->assigned_user_id ? ['id' => $c->assigned_user_id, 'name' => $c->assigned_user_name] : null,
                'last_activity_at' => CarbonImmutable::parse($c->last_activity_at, 'UTC')->toISOString(),
                'last_message' => $c->preview_sender === null ? null : ['text' => $c->preview_text, 'sender' => $c->preview_sender, 'type' => $c->preview_type,
                    'event_kind' => MetaWebhookProcessor::presentEventKind($c->preview_event_kind)],
            ] + $this->waiting($c, $hours, $possibleLeads))->all(),
        ]);
    }

    /** EVP-125: count for the panel badge, with the same visibility as the inbox. */
    public function possibleLeadsCount(Request $request): JsonResponse
    {
        return response()->json(['data' => ['count' => $this->possibleLeads($this->visible($this->viewer($request)))->count()]]);
    }

    /**
     * EVP-125: Instagram, Messenger or WhatsApp conversations, not closed, whose contact has no open lead and whose
     * last client message no person answered yet (bot replies don't count, like waitingSince).
     */
    private function possibleLeads(Builder $query): Builder
    {
        return $query->where('c.control_state', '<>', 'CLOSED')
            ->whereExists(fn ($ca) => $ca->from('channel_accounts as pca')->whereColumn('pca.tenant_id', 'c.tenant_id')
                ->whereColumn('pca.id', 'c.channel_account_id')->whereIn('pca.channel_type', self::SOCIAL_CHANNELS))
            ->whereNotExists(fn ($l) => $l->from('leads as pl')->whereColumn('pl.tenant_id', 'c.tenant_id')
                ->whereColumn('pl.contact_id', 'c.contact_id')->where('pl.is_open', 1)->whereNull('pl.deleted_at'))
            ->whereExists(fn ($m) => $m->from('messages as pm')->whereColumn('pm.tenant_id', 'c.tenant_id')->whereColumn('pm.conversation_id', 'c.id')
                ->where('pm.direction', 'INBOUND')
                ->whereRaw("pm.sequence > COALESCE((SELECT MAX(ph.sequence) FROM messages ph WHERE ph.tenant_id = c.tenant_id AND ph.conversation_id = c.id AND ph.direction = 'OUTBOUND' AND ph.sender_type = 'USER'), 0)"));
    }

    private function resolveContactName(object $row): ?string
    {
        $name = trim((string) ($row->display_name ?? ''));
        if (! in_array($name, ['', 'Visitante Web', 'Visitante del chat web', 'Contacto sin nombre'], true)) {
            return $name;
        }
        $phone = trim((string) ($row->phone_e164 ?? ''));
        if ($phone !== '') {
            return $phone;
        }
        $profile = is_string($row->profile_json ?? null) ? (json_decode($row->profile_json, true) ?: []) : [];
        $declaredPhone = is_string($profile['declared_phone'] ?? null) ? trim($profile['declared_phone']) : '';
        if ($declaredPhone !== '') {
            return $declaredPhone;
        }
        $email = trim((string) ($row->email ?? ''));

        return $email !== '' ? $email : ($name !== '' ? $name : null);
    }

    /**
     * Inbox search (S04): contact name, email or phone, or any text in the thread, including team notes
     * (whoever lists the conversation can already read them). Case and accent insensitive (utf8mb4_0900_ai_ci).
     * Phone matching only runs when the term looks like a phone, so "lote 2024" does not match numbers. Searching
     * by phone or email can confirm those of contacts the user already lists; accepted (advisors reply to them).
     * ponytail: LIKE '%term%' scans the tenant's messages; fine for the pilot, move to a FULLTEXT index on
     * messages (forward script) once a tenant has hundreds of thousands of messages.
     */
    private function search(Builder $query, string $term): Builder
    {
        $like = '%'.addcslashes($term, '%_\\').'%';
        $digits = preg_match('/^[\d\s()+.\-]+$/', $term) === 1 ? (preg_replace('/\D+/', '', $term) ?? '') : '';

        return $query->where(fn ($w) => $w
            ->whereExists(fn ($ct) => $ct->from('contacts as sc')->whereColumn('sc.tenant_id', 'c.tenant_id')->whereColumn('sc.id', 'c.contact_id')
                ->where(fn ($f) => $f->where('sc.display_name', 'like', $like)->orWhere('sc.email', 'like', $like)
                    ->when(strlen($digits) >= 4, fn ($p) => $p->orWhere('sc.phone_e164', 'like', '%'.$digits.'%'))))
            ->orWhereExists(fn ($m) => $m->from('messages as sm')->whereColumn('sm.tenant_id', 'c.tenant_id')->whereColumn('sm.conversation_id', 'c.id')
                ->where('sm.text_body', 'like', $like)));
    }

    /**
     * EVP-15: start of the current wait = the visitor's first message no person has answered yet (after the last
     * message a user sent). Bot replies don't count: an assistant handoff still waits for a person.
     */
    private function waitingSince(): Builder
    {
        return DB::table('messages as w')->selectRaw('MIN(w.occurred_at)')
            ->whereColumn('w.tenant_id', 'c.tenant_id')->whereColumn('w.conversation_id', 'c.id')->where('w.direction', 'INBOUND')
            // A reopened episode starts at its own sequence, not at an unanswered message from years ago.
            ->whereRaw("w.sequence >= COALESCE((SELECT MAX(CAST(JSON_UNQUOTE(JSON_EXTRACT(r.after_json, '$.sequence')) AS UNSIGNED)) FROM audit_logs r WHERE r.tenant_id = c.tenant_id AND r.entity_type = 'CONVERSATION' AND r.entity_id = c.id AND r.action_code = 'CONVERSATION_REOPENED'), 0)")
            ->whereRaw("w.sequence > COALESCE((SELECT MAX(h.sequence) FROM messages h WHERE h.tenant_id = c.tenant_id AND h.conversation_id = c.id AND h.direction = 'OUTBOUND' AND h.sender_type = 'USER'), 0)");
    }

    /** @return array{waiting_since: ?string, out_of_hours: bool} */
    private function waiting(object $c, BusinessHours $hours, bool $anyState = false): array
    {
        // EVP-125: a possible lead shows its wait even while the assistant is answering it.
        if ((! $anyState && $c->control_state !== 'WAITING_HUMAN') || $c->waiting_since === null) {
            return ['waiting_since' => null, 'out_of_hours' => false];
        }
        $since = CarbonImmutable::parse($c->waiting_since, 'UTC');

        // Tenant from the request context: one settings read per page (BusinessHours memoizes per tenant).
        return ['waiting_since' => $since->toISOString(), 'out_of_hours' => ! $hours->isOpen($this->tenantId(), $since)];
    }

    /**
     * EVP-15: what the assistant gathered before its last handoff ("REASON: summary", model-written and shown to the
     * team only as plain text). Null when the assistant never handed this conversation off.
     *
     * @return array{reason: string, summary: string, at: string}|null
     */
    private function lastHandoff(int $tenantId, int $conversationId): ?array
    {
        $session = DB::table('chatbot_sessions')->where('tenant_id', $tenantId)->where('conversation_id', $conversationId)
            ->where('status', 'HANDED_OFF')->whereNotNull('handoff_reason')->orderByDesc('ended_at')->orderByDesc('id')->first(['handoff_reason', 'ended_at']);
        if ($session === null || $session->ended_at === null) {
            return null;
        }
        [$reason, $summary] = array_pad(explode(': ', (string) $session->handoff_reason, 2), 2, '');
        if (preg_match('/\A[A-Z_]{2,40}\z/', $reason) !== 1) {
            [$reason, $summary] = ['OTHER', (string) $session->handoff_reason];
        }

        return ['reason' => $reason, 'summary' => $summary, 'at' => CarbonImmutable::parse($session->ended_at, 'UTC')->toISOString()];
    }

    private function lastMessage(string $column): Builder
    {
        return DB::table('messages as m')->selectRaw($column)
            ->whereColumn('m.tenant_id', 'c.tenant_id')->whereColumn('m.conversation_id', 'c.id')
            ->whereIn('m.direction', ['INBOUND', 'OUTBOUND'])->orderByDesc('m.sequence')->limit(1);
    }

    public function messages(Request $request, string $conversation): JsonResponse
    {
        $user = $this->viewer($request);
        $row = $this->find($user, $conversation);
        $after = max(0, (int) $request->query('after', 0));
        $messages = DB::table('messages')->where('tenant_id', $row->tenant_id)->where('conversation_id', $row->id)
            ->where('sequence', '>', $after)->orderBy('sequence')->limit(200)
            ->get(['sequence', 'direction', 'sender_type', 'message_type', 'text_body', 'delivery_status', 'occurred_at', 'created_at', 'metadata_json', 'media_json']);
        $noteAuthor = fn ($m): ?int => $m->direction === 'INTERNAL' ? (json_decode((string) $m->metadata_json, true)['author_user_id'] ?? null) : null;
        $authors = DB::table('users')->where('tenant_id', $row->tenant_id)->whereIn('id', $messages->map($noteAuthor)->filter()->unique()->all())->pluck('display_name', 'id');
        if ($user->role() !== RoleCode::READ_ONLY && (int) $row->assigned_user_id === (int) $user->id) {
            DB::table('conversations')->where('tenant_id', $row->tenant_id)->where('id', $row->id)->update(['unread_count' => 0]);
        }
        // Meta's 24 h service window (Plan W2), so the advisor knows before writing. null = the channel has none.
        $channelType = (string) InboundMessageService::channelTypeOf((int) $row->tenant_id, (int) $row->channel_account_id);
        $hasWindow = in_array($channelType, ['WHATSAPP', 'INSTAGRAM_DM', 'FACEBOOK_MESSENGER'], true);

        return response()->json([
            'conversation' => ['id' => $row->public_id, 'state' => $row->control_state, 'epoch' => (int) $row->control_epoch,
                // EVP-242: the switches of this conversation's channel.
                'ai_enabled' => InboundMessageService::aiEnabled((int) $row->tenant_id, $channelType),
                'handoff' => $this->lastHandoff((int) $row->tenant_id, (int) $row->id),
                'copilot_enabled' => InboundMessageService::copilotEnabled((int) $row->tenant_id, $channelType),
                'reply_window' => $hasWindow ? ['closes_at' => app(ChannelPolicy::class)
                    ->windowClosesAt((int) $row->tenant_id, (int) $row->id, (int) $row->channel_account_id)?->toISOString()] : null],
            'data' => $messages->map(fn ($m) => [
                'sequence' => (int) $m->sequence, 'direction' => $m->direction, 'sender' => $m->sender_type,
                'text' => $m->text_body, 'status' => $m->delivery_status,
                'type' => $m->message_type,
                'event_kind' => MetaWebhookProcessor::presentEventKind(json_decode((string) $m->metadata_json, true)['event_kind'] ?? null),
                'at' => CarbonImmutable::parse($m->occurred_at, 'UTC')->toISOString(),
                // EVP-142: pages stay in `sequence` order (the cursor); the thread is drawn by `order_at`, then `sequence`.
                'order_at' => InboundMessageService::chronologicalAt($m)->toISOString(),
                'media' => ConversationAttachments::present($m->media_json, "/api/v1/admin/conversations/{$row->public_id}/media/{$m->sequence}"),
            ] + ($m->direction === 'INTERNAL' ? ['author' => $authors[$noteAuthor($m)] ?? null] : []))->all(),
        ]);
    }

    public function takeover(Request $request, string $conversation): JsonResponse
    {
        $user = $this->writer($request);
        $row = $this->find($user, $conversation);
        $result = $this->control->takeover((int) $row->tenant_id, (int) $row->id, $user);

        // "confirmed" is only true once no bot send can still be in flight (ADR D11).
        return response()->json(['data' => $result + ['confirmed' => $result['state'] === 'HUMAN_ACTIVE']]);
    }

    public function resume(Request $request, string $conversation): JsonResponse
    {
        $user = $this->writer($request);
        $row = $this->find($user, $conversation);
        $this->assertControls($user, $row);
        $data = $request->validate(['reason' => 'required|string|max:500']);

        return response()->json(['data' => $this->control->resume((int) $row->tenant_id, (int) $row->id, $user, $data['reason'])]);
    }

    public function reply(Request $request, string $conversation): JsonResponse
    {
        $user = $this->writer($request);
        $row = $this->find($user, $conversation);
        $data = $request->validate(['text' => 'required|string|max:4096', 'idempotency_key' => 'required|string|min:16|max:120',
            'suggestion_id' => 'nullable|uuid']);
        $result = $this->control->humanReply((int) $row->tenant_id, (int) $row->id, $user, $data['text'], $data['idempotency_key']);
        if (! $result['replayed']) {
            DispatchOutboundJob::dispatch((int) $row->tenant_id, $result['job_id']);
        }
        if (isset($data['suggestion_id'])) {
            $this->recordCopilotAcceptance($row, $data['suggestion_id'], $data['text'], $result['sequence']);
        }

        return response()->json(['data' => ['sequence' => $result['sequence'], 'replayed' => $result['replayed']]], $result['replayed'] ? 200 : 202);
    }

    /** Copilot draft for the advisor in control: nothing is sent; the advisor edits it and replies as usual. */
    public function suggest(Request $request, string $conversation): JsonResponse
    {
        $user = $this->writer($request);
        $row = $this->find($user, $conversation);
        // Any role: only whoever can answer may spend the tenant's budget on a draft.
        if ($row->control_state !== 'HUMAN_ACTIVE' || (int) $row->controlled_by_user_id !== (int) $user->id) {
            return response()->json(['error' => ['code' => 'NOT_IN_CONTROL', 'message' => 'Tomá el control de la conversación para pedir una sugerencia.']], 409);
        }
        try {
            return response()->json(['data' => app(AgentCoordinator::class)->suggest((int) $row->tenant_id, (int) $row->id)]);
        } catch (CopilotFailure $e) {
            $action = ['registrar_contacto' => 'registrar el contacto', 'registrar_interes' => 'registrar el interés', 'solicitar_visita' => 'pedir la visita', 'derivar_a_asesor' => 'derivar la conversación'][$e->action ?? ''] ?? 'hacer esa acción';
            [$status, $message] = match ($e->errorCode) {
                'ACTION_NEEDED' => [422, "La IA sugiere {$action}: hacelo vos con «Lead y visita» y respondé al cliente."],
                'TOO_MANY_DRAFTS' => [429, 'Ya pediste varias sugerencias para este mensaje. Escribí la respuesta vos.'],
                'COPILOT_DISABLED' => [409, 'El copiloto está apagado.'],
                'NOT_IN_CONTROL' => [409, 'Tomá el control de la conversación para pedir una sugerencia.'],
                'NOTHING_TO_ANSWER' => [422, 'El cliente todavía no escribió nada para responder.'],
                'UNSAFE_DRAFT' => [422, 'No pude sugerir una respuesta con datos verificados. Escribila vos.'],
                'QUOTA_EXCEEDED' => [429, 'Se alcanzó el tope de gasto de la IA. Escribí la respuesta vos.'],
                default => [503, 'La IA no está disponible ahora. Escribí la respuesta vos.'],
            };

            return response()->json(['error' => ['code' => $e->errorCode, 'message' => $message] + ($e->action ? ['action' => $e->action] : [])], $status);
        }
    }

    /**
     * Copilot acceptance, judged by the server (sent text vs the stored draft): the measure for letting the
     * assistant answer on its own, so it never trusts a flag from the client. Only valid drafts of this
     * conversation, once.
     */
    private function recordCopilotAcceptance(object $row, string $suggestionId, string $text, int $sequence): void
    {
        $runs = fn () => DB::table('chatbot_runs')->where('tenant_id', $row->tenant_id)->where('conversation_id', $row->id)
            ->where('provider_run_id', 'suggest:'.$suggestionId)->where('status', 'SUCCEEDED')->where('decision', 'REPLY')->whereNull('output_message_id');
        $draftHash = json_decode((string) $runs()->value('trace_json'), true)['draft_sha256'] ?? null;
        if ($draftHash === null) {
            return;
        }
        $outcome = hash_equals($draftHash, hash('sha256', trim($text))) ? 'SENT_AS_IS' : 'SENT_EDITED';
        $messageId = DB::table('messages')->where('tenant_id', $row->tenant_id)->where('conversation_id', $row->id)->where('sequence', $sequence)->value('id');
        $runs()->update(['output_message_id' => $messageId, 'trace_json' => DB::raw("JSON_SET(trace_json, '$.advisor', '".$outcome."')")]);
    }

    /**
     * The conversation's open lead, created if missing with the same idempotent procedure the assistant uses
     * (one open lead per contact, no duplicates). The advisor qualifies it and books the visit from the lead page.
     * Advisors: only from a conversation of theirs; an unassigned lead becomes theirs, and one held by another
     * advisor is never taken (they are told who should follow it instead of getting a page they cannot open).
     */
    public function lead(Request $request, string $conversation): JsonResponse
    {
        $user = $this->writer($request);
        $row = $this->find($user, $conversation);
        $advisor = $user->role() === RoleCode::SALES_ADVISOR;
        if ($advisor && (int) $row->assigned_user_id !== (int) $user->id && (int) $row->controlled_by_user_id !== (int) $user->id) {
            return response()->json(['error' => ['code' => 'NOT_IN_CONTROL', 'message' => 'Tomá la conversación primero.']], 409);
        }
        $channel = (string) DB::table('channel_accounts')->where('tenant_id', $row->tenant_id)->where('id', $row->channel_account_id)->value('channel_type');
        $contactId = (int) DB::table('conversations')->where('tenant_id', $row->tenant_id)->where('id', $row->id)->value('contact_id');
        try {
            $lead = app(CreateOrGetOpenLeadProcedure::class)->execute((int) $row->tenant_id, $contactId, $channel, 'CONVERSATION',
                'Consulta por conversación', 'NORMAL', CarbonImmutable::now('UTC'));
        } catch (QueryException $e) {
            // The procedure refuses inactive or merged contacts with SIGNAL 45000.
            abort_unless($e->getCode() === '45000', 500);

            return response()->json(['error' => ['code' => 'CONTACT_UNAVAILABLE', 'message' => 'Este contacto no está activo: revisalo en Leads.']], 409);
        }
        $leads = fn () => DB::table('leads')->where('tenant_id', $row->tenant_id)->where('id', $lead['lead_id']);
        if ($advisor && $lead['assigned_user_id'] === null) {
            DB::transaction(function () use ($leads, $row, $lead, $user): void {
                if ($leads()->lockForUpdate()->value('assigned_user_id') === null) {
                    app(LeadAssignments::class)->change((int) $row->tenant_id, (int) $lead['lead_id'], null, (int) $user->id, (int) $user->id);
                }
            });
        }
        $lead = (array) $leads()->first(['public_id', 'assigned_user_id']) + $lead; // the current owner wins
        if ($advisor && (int) $lead['assigned_user_id'] !== (int) $user->id) {
            return response()->json(['error' => ['code' => 'LEAD_OF_ANOTHER_ADVISOR',
                'message' => 'El lead de este cliente lo sigue otro asesor. Avisale a tu gerente.']], 409);
        }

        return response()->json(['data' => ['lead_id' => (string) $lead['public_id'], 'created' => $lead['created']]], $lead['created'] ? 201 : 200);
    }

    /**
     * Photo or PDF from the advisor in control (Fase 4), with an optional caption. Web chat only for now:
     * WhatsApp needs Meta's media upload, which cannot be exercised while sending to Meta is off.
     */
    public function attach(Request $request, string $conversation, ConversationAttachments $attachments): JsonResponse
    {
        $user = $this->writer($request);
        $row = $this->find($user, $conversation);
        $data = $request->validate(['file' => 'required|file|max:'.(ConversationAttachments::MAX_BYTES / 1024),
            'caption' => 'nullable|string|max:1024', 'idempotency_key' => 'required|string|min:16|max:120']);
        // Checked again under lock by humanReply; here so nothing is stored for a send that cannot happen.
        if ($row->control_state !== 'HUMAN_ACTIVE' || (int) $row->controlled_by_user_id !== (int) $user->id) {
            return response()->json(['error' => ['code' => 'NOT_IN_CONTROL', 'message' => 'Tomá el control de la conversación antes de responder.']], 409);
        }
        if (! in_array(DB::table('channel_accounts')->where('tenant_id', $row->tenant_id)->where('id', $row->channel_account_id)->value('channel_type'), ['WEB_CHAT', 'WHATSAPP'], true)) {
            return response()->json(['error' => ['code' => 'MEDIA_NOT_SUPPORTED_ON_CHANNEL', 'message' => 'Este canal no acepta archivos.']], 409);
        }
        // Storage quota per tenant and day (D14 spirit: no single tenant or advisor can fill the disk).
        $quotaKey = 'attachments:'.$row->tenant_id.':'.now()->toDateString();
        if ((int) Cache::get($quotaKey, 0) + (int) $data['file']->getSize() > (int) config('conversations.attachments_daily_mb') * 1024 * 1024) {
            return response()->json(['error' => ['code' => 'ATTACHMENT_QUOTA', 'message' => 'Se alcanzó el límite diario de archivos. Probá mañana o mandá un link.']], 429);
        }
        $media = $attachments->store((int) $row->tenant_id, (int) $row->id, $data['file'])
            ?? abort(response()->json(['error' => ['code' => 'MEDIA_NOT_ALLOWED', 'message' => 'Solo fotos JPG, PNG o WebP y PDF de hasta 10 MB.']], 422));
        try {
            $result = $this->control->humanReply((int) $row->tenant_id, (int) $row->id, $user, trim((string) ($data['caption'] ?? '')), $data['idempotency_key'], $media);
        } catch (\Throwable $e) {
            $attachments->discardIfUnused((int) $row->tenant_id, $media); // never an orphan file

            throw $e;
        }
        if (! $result['replayed']) {
            Cache::add($quotaKey, 0, now()->addDay());
            Cache::increment($quotaKey, $media['size']);
        }
        if (! $result['replayed']) {
            DispatchOutboundJob::dispatch((int) $row->tenant_id, $result['job_id']);
        }

        return response()->json(['data' => ['sequence' => $result['sequence'], 'replayed' => $result['replayed']]], $result['replayed'] ? 200 : 202);
    }

    /** Approved templates of the conversation's WhatsApp number (synced from Meta when stale). */
    public function templates(Request $request, string $conversation, WhatsAppTemplates $templates): JsonResponse
    {
        $row = $this->find($this->viewer($request), $conversation);

        return response()->json(['data' => $templates->forChannel((int) $row->tenant_id, (int) $row->channel_account_id)]);
    }

    /** Send an approved template (writes again after the 24 h window), with its body variables. */
    public function sendTemplate(Request $request, string $conversation, WhatsAppTemplates $templates): JsonResponse
    {
        $user = $this->writer($request);
        $row = $this->find($user, $conversation);
        $data = $request->validate(['name' => 'required|string|max:512', 'language' => 'required|string|max:15',
            'params' => 'present|array|max:10', 'params.*' => 'required|string|min:1|max:200', 'idempotency_key' => 'required|string|min:16|max:120']);
        $template = collect($templates->forChannel((int) $row->tenant_id, (int) $row->channel_account_id))
            ->first(fn (array $t): bool => $t['name'] === $data['name'] && $t['language'] === $data['language']);
        if ($template === null || count($data['params']) !== $template['params']) {
            return response()->json(['error' => ['code' => 'TEMPLATE_NOT_APPROVED', 'message' => 'Esa plantilla no está aprobada o le faltan datos.']], 422);
        }
        // Variables are plain text for the client: no line breaks or tabs (Meta rejects them in parameters).
        $params = array_map(fn (string $p): string => trim((string) preg_replace('/\s+/u', ' ', $p)), array_values($data['params']));
        $result = $this->control->humanTemplate((int) $row->tenant_id, (int) $row->id, $user, $template, $params, $data['idempotency_key']);
        if (! $result['replayed']) {
            DispatchOutboundJob::dispatch((int) $row->tenant_id, $result['job_id']);
        }

        return response()->json(['data' => ['sequence' => $result['sequence'], 'replayed' => $result['replayed']]], $result['replayed'] ? 200 : 202);
    }

    /**
     * EVP-91: the lead's WhatsApp thread on the tenant's number, or what is needed to start one. Read only:
     * opening «Mensajes» never sends. `reason` explains why a chat cannot be started.
     */
    public function leadWhatsapp(Request $request, string $lead, WhatsAppTemplates $templates): JsonResponse
    {
        $user = $this->viewer($request);
        [$row, $channel, $waId] = $this->leadTarget($user, $lead);
        $conversation = null;
        if ($channel !== null && $waId !== null) {
            $thread = DB::table('conversations')->where('tenant_id', $row->tenant_id)->where('channel_account_id', $channel['id'])
                ->where('provider_thread_id', 'wa:'.$waId)->first(['public_id']);
            if ($thread !== null) {
                $visible = $this->visible($user)->where('c.public_id', $thread->public_id)->exists();
                $conversation = ['id' => $visible ? (string) $thread->public_id : null, 'visible' => $visible];
            }
        }
        $offered = $conversation === null && $channel !== null && $waId !== null ? $templates->forChannel((int) $row->tenant_id, (int) $channel['id']) : [];
        $reason = match (true) {
            $waId === null => 'NO_PHONE',
            $channel === null => 'NO_CHANNEL',
            $conversation !== null && ! $conversation['visible'] => 'CONVERSATION_OF_ANOTHER_ADVISOR',
            $conversation === null && $offered === [] => 'NO_TEMPLATES',
            default => null,
        };

        return response()->json(['data' => ['conversation_id' => $conversation['id'] ?? null, 'phone' => $waId === null ? null : '+'.$waId,
            'templates' => $offered, 'reason' => $reason]]);
    }

    /** EVP-91: starts the lead's WhatsApp chat with an approved template, after the advisor confirms it. */
    public function startLeadWhatsapp(Request $request, string $lead, WhatsAppTemplates $templates): JsonResponse
    {
        $user = $this->writer($request);
        $data = $request->validate(['name' => 'required|string|max:512', 'language' => 'required|string|max:15',
            'params' => 'present|array|max:10', 'params.*' => 'required|string|min:1|max:200', 'idempotency_key' => 'required|string|min:16|max:120']);
        [$row, $channel, $waId] = $this->leadTarget($user, $lead);
        if ($waId === null || $channel === null) {
            return response()->json(['error' => ['code' => $waId === null ? 'NO_PHONE' : 'NO_CHANNEL',
                'message' => $waId === null ? 'El lead no tiene un teléfono válido para WhatsApp.' : 'No hay un número de WhatsApp Business conectado.']], 422);
        }
        $template = collect($templates->forChannel((int) $row->tenant_id, (int) $channel['id']))
            ->first(fn (array $t): bool => $t['name'] === $data['name'] && $t['language'] === $data['language']);
        if ($template === null || count($data['params']) !== $template['params']) {
            return response()->json(['error' => ['code' => 'TEMPLATE_NOT_APPROVED', 'message' => 'Esa plantilla no está aprobada o le faltan datos.']], 422);
        }
        $params = array_map(fn (string $p): string => trim((string) preg_replace('/\s+/u', ' ', $p)), array_values($data['params']));
        $result = $this->control->startWithTemplate((int) $row->tenant_id, $channel, (int) $row->contact_id, $waId, $user, $template, $params, $data['idempotency_key']);
        if (! $result['replayed']) {
            DispatchOutboundJob::dispatch((int) $row->tenant_id, $result['job_id']);
        }

        return response()->json(['data' => ['conversation_id' => $result['conversation_public_id'], 'replayed' => $result['replayed']]], $result['replayed'] ? 200 : 201);
    }

    /**
     * The lead (with the same visibility as Leads), the tenant's ACTIVE WhatsApp number and the contact's wa_id.
     *
     * @return array{0: object, 1: array<string, mixed>|null, 2: string|null}
     */
    private function leadTarget(User $user, string $leadPublicId): array
    {
        $row = DB::table('leads')->join('contacts', 'contacts.id', '=', 'leads.contact_id')
            ->where('leads.tenant_id', $this->tenantId())->where('leads.public_id', $leadPublicId)->whereNull('leads.deleted_at')
            ->first(['leads.tenant_id', 'leads.assigned_user_id', 'leads.contact_id', 'contacts.phone_e164']);
        abort_unless($row !== null && (new LeadAccessPolicy)->view($user, $this->tenantId(), $row), 404);
        // shortcut: first ACTIVE WhatsApp number of the tenant; add a picker when a tenant connects several.
        $channel = DB::table('channel_accounts')->where('tenant_id', $row->tenant_id)->where('channel_type', 'WHATSAPP')
            ->where('status', 'ACTIVE')->orderBy('id')->first();

        return [$row, $channel === null ? null : (array) $channel, self::waId($row->phone_e164)];
    }

    /**
     * WhatsApp id of a stored phone: digits only; Argentine numbers get the mobile 9 that Meta's wa_id carries
     * (inbound wa_id is 549..., so the thread matches the one a reply would create). Null when not plausible.
     */
    public static function waId(?string $phone): ?string
    {
        $digits = (string) preg_replace('/\D+/', '', (string) $phone);
        if (str_starts_with($digits, '54') && ! str_starts_with($digits, '549')) {
            $digits = '549'.substr($digits, 2);
        }

        return preg_match('/\A[1-9][0-9]{9,14}\z/', $digits) === 1 ? $digits : null;
    }

    /** The file of a message, for whoever can see the conversation. */
    public function media(Request $request, string $conversation, int $sequence, ConversationAttachments $attachments): StreamedResponse
    {
        $row = $this->find($this->viewer($request), $conversation);
        $message = DB::table('messages')->where('tenant_id', $row->tenant_id)->where('conversation_id', $row->id)
            ->where('sequence', $sequence)->whereIn('direction', ['INBOUND', 'OUTBOUND'])->first(['id', 'direction', 'media_json']);
        abort_if($message?->media_json === null, 404);
        $media = (array) json_decode((string) $message->media_json, true);
        if (! isset($media['path']) && $message->direction === 'INBOUND' && isset($media['provider_media_id'])) {
            $media = app(WhatsAppMediaFetcher::class)->fetch((int) $row->tenant_id, (int) $row->id, (int) $row->channel_account_id, (int) $message->id, $media)
                ?? abort(404);
        }

        return $attachments->stream((int) $row->tenant_id, (int) $row->id, $media);
    }

    /** Internal note for the team: never sent to the customer nor shown to the assistant. */
    public function note(Request $request, string $conversation): JsonResponse
    {
        $user = $this->writer($request);
        $row = $this->find($user, $conversation);
        $data = $request->validate(['text' => 'required|string|max:4096', 'idempotency_key' => 'required|string|min:16|max:120']);
        $result = $this->control->addNote((int) $row->tenant_id, (int) $row->id, $user, $data['text'], $data['idempotency_key']);

        return response()->json(['data' => $result], $result['replayed'] ? 200 : 201);
    }

    public function close(Request $request, string $conversation): JsonResponse
    {
        $user = $this->writer($request);
        $row = $this->find($user, $conversation);
        $this->assertControls($user, $row);
        $this->control->close((int) $row->tenant_id, (int) $row->id, $user);

        return response()->json(['data' => ['state' => 'CLOSED']]);
    }

    public function reopen(Request $request, string $conversation): JsonResponse
    {
        $user = $this->writer($request);
        $row = $this->find($user, $conversation);
        $data = $request->validate(['expected_epoch' => 'required|integer|min:1']);

        return response()->json(['data' => $this->control->reopen((int) $row->tenant_id, (int) $row->id, $user, (int) $data['expected_epoch'])]);
    }

    /** Manual, audited UNKNOWN_FINAL: frees a pending takeover without resending. */
    public function resolveUnknown(Request $request, string $conversation): JsonResponse
    {
        $user = $this->writer($request);
        $row = $this->find($user, $conversation);
        $this->assertControls($user, $row);
        $jobs = DB::table('outbound_jobs')->where('tenant_id', $row->tenant_id)->where('conversation_id', $row->id)
            ->where('status', 'UNKNOWN')->pluck('id');
        foreach ($jobs as $jobId) {
            app(OutboundDispatcher::class)->resolveUnknown((int) $row->tenant_id, (int) $jobId, (int) $user->id);
        }

        return response()->json(['data' => ['resolved' => $jobs->count(), 'warning' => 'Un mensaje anterior podría llegar tarde al cliente.']]);
    }

    /**
     * EVP-24: what the assistant did on each turn (question, sources, tools, reply, guard, cost). Tenant admin only.
     * Ids and codes only, plus texts the tenant already sees in the inbox; provider error messages never leave the run.
     */
    public function trace(Request $request, string $conversation): JsonResponse
    {
        $user = $this->viewer($request);
        abort_unless($user->role() === RoleCode::TENANT_ADMIN, 403);
        $row = $this->find($user, $conversation);
        $tenantId = (int) $row->tenant_id;
        $runs = DB::table('chatbot_runs')->where('tenant_id', $tenantId)->where('conversation_id', $row->id)
            ->orderByDesc('id')->limit(20)->get();
        $texts = DB::table('messages')->where('tenant_id', $tenantId)->where('conversation_id', $row->id)
            ->whereIn('id', $runs->pluck('input_message_id')->merge($runs->pluck('output_message_id'))->filter()->all())
            ->get(['id', 'sequence', 'text_body'])->keyBy('id');
        $tools = DB::table('tool_executions')->where('tenant_id', $tenantId)->whereIn('run_id', $runs->pluck('id')->all())
            ->orderBy('id')->get(['run_id', 'tool_name', 'status'])->groupBy('run_id');
        $traces = $runs->mapWithKeys(fn ($r) => [$r->id => json_decode((string) $r->trace_json, true) ?: []]);
        // source_id = document public_id#ordinal (KnowledgeService); resolved inside this tenant only.
        $sourceIds = collect(array_merge(...$traces->map(fn ($t) => array_values((array) ($t['sources'] ?? [])))->values()->all()))->unique()->values();
        $chunks = $sourceIds->isEmpty() ? collect() : DB::table('knowledge_chunks as c')
            ->join('knowledge_documents as d', fn ($j) => $j->on('d.id', '=', 'c.document_id')->on('d.tenant_id', '=', 'c.tenant_id')
                ->on('d.version', '=', 'c.document_version'))
            // Same visibility as retrieval: a revoked document shows as "ya no disponible", never its body.
            ->where('c.tenant_id', $tenantId)->where('d.status', 'APPROVED')->whereNull('d.revoked_at')->whereIn('d.public_id', $sourceIds->map(fn ($s) => strtok((string) $s, '#'))->unique()->all())
            ->get(['d.public_id', 'd.title', 'c.ordinal', 'c.heading', 'c.body'])->keyBy(fn ($c) => $c->public_id.'#'.$c->ordinal);
        $message = fn ($id) => $id !== null && isset($texts[$id]) ? ['sequence' => (int) $texts[$id]->sequence, 'text' => $texts[$id]->text_body] : null;

        return response()->json(['data' => $runs->map(fn ($r) => [
            'mode' => ($traces[$r->id]['mode'] ?? null) === 'COPILOT' ? 'COPILOT' : 'AUTO',
            'decision' => $r->decision, 'status' => $r->status, 'error_code' => $r->error_code,
            'question' => $message($r->input_message_id), 'reply' => $message($r->output_message_id),
            'sources' => array_map(fn ($s) => isset($chunks[$s]) ? ['id' => $s, 'document' => $chunks[$s]->title,
                'heading' => $chunks[$s]->heading, 'excerpt' => mb_substr((string) $chunks[$s]->body, 0, 600)] : ['id' => $s, 'document' => null],
                array_values($traces[$r->id]['sources'] ?? [])),
            'tools' => array_map(fn ($t) => ['name' => $t['name'] ?? null, 'ok' => (bool) ($t['ok'] ?? false), 'code' => $t['code'] ?? null,
                'replayed' => (bool) ($t['replayed'] ?? false), 'reason' => is_string($t['reason'] ?? null) ? $t['reason'] : null],
                array_values($traces[$r->id]['tools'] ?? [])),
            'executions' => ($tools[$r->id] ?? collect())->map(fn ($t) => ['name' => $t->tool_name, 'status' => $t->status])->values()->all(),
            // Codes only: anything that is not a CODE_LIKE string never leaves the server.
            'guard' => array_values(array_filter((array) ($traces[$r->id]['guard'] ?? []), fn ($g) => is_string($g) && preg_match('/^[A-Z0-9_]{1,64}$/', $g) === 1)),
            'model' => ['provider' => $r->model_provider, 'name' => $r->model_name, 'prompt_version' => $r->prompt_version],
            'usage' => ['calls' => (int) ($traces[$r->id]['calls'] ?? 0), 'input_tokens' => $r->input_tokens, 'output_tokens' => $r->output_tokens,
                'cost' => $r->estimated_cost, 'currency' => $r->currency_code, 'latency_ms' => $r->latency_ms],
            'started_at' => CarbonImmutable::parse($r->started_at, 'UTC')->toISOString(),
        ])->all()]);
    }

    private function viewer(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isActive() && (int) $user->tenant_id === $this->tenantId()
            && in_array($user->role(), self::VIEW_ROLES, true), 403);

        return $user;
    }

    /** Advisors may only resume/close/resolve conversations they control (or assigned external-manual ones); managers any. */
    private function assertControls(User $user, object $row): void
    {
        if ($user->role() !== RoleCode::SALES_ADVISOR) {
            return;
        }
        $externalManualOwner = in_array($row->control_state, ['HUMAN_ACTIVE', 'TRANSITION_PENDING'], true)
            && $row->controlled_by_user_id === null
            && (int) $row->assigned_user_id === (int) $user->id;
        abort_if(! $externalManualOwner && (int) $row->controlled_by_user_id !== (int) $user->id, 403);
    }

    private function writer(Request $request): User
    {
        $user = $this->viewer($request);
        abort_if(in_array($user->role(), [RoleCode::READ_ONLY, RoleCode::ASSISTANT_TESTER], true), 403);

        return $user;
    }

    private function visible(User $user): Builder
    {
        return DB::table('conversations as c')->where('c.tenant_id', $this->tenantId())
            ->when($user->role() === RoleCode::SALES_ADVISOR, fn ($q) => $q->where(fn ($w) => $w
                ->where('c.assigned_user_id', $user->id)
                ->orWhere(fn ($p) => $p->whereNull('c.assigned_user_id')->where('c.control_state', 'WAITING_HUMAN'))))
            // EVP-212: the client's QA account reads only the conversations of the test sessions it created.
            ->when($user->role() === RoleCode::ASSISTANT_TESTER, fn ($q) => $q->whereExists(fn ($s) => $s->from('assistant_test_sessions as ats')
                ->whereColumn('ats.tenant_id', 'c.tenant_id')->whereColumn('ats.conversation_id', 'c.id')
                ->where('ats.created_by_user_id', $user->id)));
    }

    private function find(User $user, string $publicId): object
    {
        $row = $this->visible($user)->where('c.public_id', $publicId)
            ->first(['c.id', 'c.tenant_id', 'c.public_id', 'c.control_state', 'c.control_epoch', 'c.assigned_user_id', 'c.controlled_by_user_id', 'c.channel_account_id']);
        abort_unless($row !== null, 404);

        return $row;
    }
}
