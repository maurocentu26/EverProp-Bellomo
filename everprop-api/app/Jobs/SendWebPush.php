<?php

namespace App\Jobs;

use App\Domain\Conversations\Services\BusinessHours;
use App\Domain\Identity\Policies\WebPushPolicy;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

final class SendWebPush implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public int $tenantId, public int $userId, public string $notificationId)
    {
        $this->afterCommit();
    }

    public function handle(): void
    {
        if (! config('webpush.private_key') || ! config('webpush.subject')) {
            return;
        }
        $user = User::where('tenant_id', $this->tenantId)->where('id', $this->userId)->where('status', 'ACTIVE')->first();
        if (! $user || ! (new WebPushPolicy)->manage($user, $this->tenantId)) {
            return;
        }
        $tenant = Tenant::find($this->tenantId);
        if (! $tenant) {
            return;
        }
        $context = TenantContext::forTenant($tenant);
        $notification = $user->notifications()->where('id', $this->notificationId)->first();
        if (! $notification || $notification->read_at) {
            return;
        }
        $sender = app(WebPush::class);
        $rows = DB::table('web_push_subscriptions')->where('tenant_id', $context->id())->where('user_id', $user->id)
            // EVP-L02: outside business hours only devices that chose to keep receiving; the bell still has it.
            ->when(! app(BusinessHours::class)->isOpen($context->id()), fn ($q) => $q->where('out_of_hours', 1))->get();
        foreach ($rows as $row) {
            $subscription = Subscription::create(json_decode(Crypt::decryptString($row->subscription), true));
            // Lock-screen payload deliberately excludes client names and contact details.
            $payload = json_encode($this->payload($tenant->name, $notification->id, (array) $notification->data));
            $report = $sender->sendOneNotification($subscription, $payload);
            if ($report->isSubscriptionExpired()) {
                DB::table('web_push_subscriptions')->where('tenant_id', $context->id())->where('user_id', $user->id)->where('id', $row->id)->delete();
            } elseif (! $report->isSuccess()) {
                throw new \RuntimeException('El proveedor push no confirmó la entrega.');
            }
        }
    }

    /**
     * Conversation alerts open that chat and share a tag per conversation, so a device shows one
     * pending alert per client instead of a pile. Only same-origin /admin paths are honored.
     *
     * @param  array<string, mixed>  $data
     * @return array{title: string, body: string, tag: string, url: string}
     */
    public function payload(string $title, string $notificationId, array $data): array
    {
        if (($data['event_type'] ?? null) === 'CONVERSATION_NEEDS_ATTENTION' && is_string($data['conversation_id'] ?? null)
            && preg_match('/^[0-9a-f-]{36}$/i', $data['conversation_id']) === 1) {
            return ['title' => $title, 'body' => 'Un cliente espera respuesta. Abrí la conversación para atenderlo.',
                'tag' => 'conversation-'.$data['conversation_id'], 'url' => '/admin/conversaciones?c='.$data['conversation_id']];
        }

        // EVP-50: follow-up alerts, nudges and visit requests (EVP-342) carry their own name-free push text and a same-origin /admin link.
        if (is_string($data['push_body'] ?? null) && is_string($data['event_type'] ?? null)
            && (str_starts_with($data['event_type'], 'FOLLOW_UP_') || str_starts_with($data['event_type'], 'PORTFOLIO_')
                || str_starts_with($data['event_type'], 'VISIT_') || $data['event_type'] === 'REENGAGE')) {
            $url = is_string($data['action_url'] ?? null) && preg_match('#^/admin/[A-Za-z0-9/_?=&-]*$#', $data['action_url']) === 1
                ? $data['action_url'] : '/admin/notifications';
            $title = $data['event_type'] === 'REENGAGE' && is_string($data['title'] ?? null) ? $data['title'] : $title;

            return ['title' => $title, 'body' => $data['push_body'],
                'tag' => is_string($data['lead_id'] ?? null) ? 'follow-up-'.$data['lead_id'] : strtolower($data['event_type']), 'url' => $url];
        }

        // EVP-53: installment alerts open Cobranzas filtered; one pending alert per stage on the device.
        if (in_array($data['event_type'] ?? null, ['installment_due_today', 'installment_overdue'], true)) {
            $overdue = $data['event_type'] === 'installment_overdue';

            return ['title' => $title, 'body' => $overdue ? 'Una cuota quedó en mora. Revisala en Cobranzas.' : 'Hoy vence una cuota. Revisala en Cobranzas.',
                'tag' => $overdue ? 'collections-overdue' : 'collections-due-today', 'url' => $overdue ? '/admin/cobranzas?status=overdue' : '/admin/cobranzas?status=dueToday'];
        }

        // EVP-128: generic body; the title only says which channel and when (no client data).
        if (($data['event_type'] ?? null) === 'INTEGRATION_TOKEN_EXPIRING') {
            $url = in_array($data['action_url'] ?? null, ['/admin/settings#instagram', '/admin/settings#whatsapp'], true) ? $data['action_url'] : '/admin/settings';

            return ['title' => is_string($data['title'] ?? null) ? $data['title'] : $title, 'body' => 'Volvé a conectar el canal en Configuración para seguir respondiendo mensajes.',
                'tag' => 'integration-token-expiring', 'url' => $url];
        }

        if (($data['event_type'] ?? null) === 'INTEGRATION_REVOKED') {
            return ['title' => $title, 'body' => 'WhatsApp se desconectó. Volvé a conectarlo en Configuración.', 'tag' => 'integration-revoked', 'url' => '/admin/settings#whatsapp'];
        }

        return ['title' => $title, 'body' => 'Tenés una nueva notificación comercial. Abrí el panel para verla.', 'tag' => $notificationId, 'url' => '/admin/notifications'];
    }
}
