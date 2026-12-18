<?php

namespace App\Console\Commands;

use App\Domain\CRM\Notifications\FollowUpNotification;
use App\Domain\CRM\Services\LeadPortfolio;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class SendPortfolioAlerts extends Command
{
    protected $signature = 'everprop:portfolio:alerts';

    protected $description = 'Notify the portfolio holder before and after protection expires';

    public function handle(LeadPortfolio $portfolio): int
    {
        $sent = 0;
        foreach (DB::table('tenants')->where('status', 'ACTIVE')->get(['id', 'timezone']) as $tenant) {
            DB::table('lead_portfolios')->where('tenant_id', $tenant->id)->whereNull('removed_at')
                ->orderBy('id')->chunkById(200, function ($entries) use ($tenant, $portfolio, &$sent): void {
                    foreach ($entries as $entry) {
                        $sent += DB::transaction(function () use ($tenant, $entry, $portfolio): int {
                            // Same lock order as portfolio mutations; never notify an obsolete owner or expiry.
                            $lead = DB::table('leads')->where('tenant_id', $tenant->id)->where('id', $entry->lead_id)
                                ->whereNull('deleted_at')->lockForUpdate()->first();
                            // Closing a lead ends follow-up reminders, without deleting its commission evidence.
                            if (! $lead || ! $lead->is_open) {
                                return 0;
                            }
                            // Custom closing stages may retain an old is_open flag; their category is authoritative.
                            if (! DB::table('pipeline_stages')->where('tenant_id', $tenant->id)->where('id', $lead->stage_id)
                                ->where('category', 'OPEN')->exists()) {
                                return 0;
                            }
                            $current = DB::table('lead_portfolios')->where('tenant_id', $tenant->id)->where('lead_id', $entry->lead_id)
                                ->whereNull('removed_at')->lockForUpdate()->first();
                            if (! $current || ! $current->owner_user_id) {
                                return 0;
                            }
                            $holder = User::query()->where('tenant_id', $tenant->id)->where('id', $current->owner_user_id)
                                ->where('status', 'ACTIVE')->whereNull('deleted_at')->first();
                            if (! $holder || (int) $lead->assigned_user_id !== (int) $holder->id) {
                                return 0;
                            }
                            $kind = $portfolio->status($current->expires_at, $tenant->timezone);
                            if ($kind === 'ACTIVE') {
                                return 0;
                            }
                            $claimed = DB::table('lead_portfolio_alerts')->insertOrIgnore([
                                'tenant_id' => $tenant->id, 'lead_id' => $lead->id, 'user_id' => $holder->id,
                                'cycle' => $current->cycle, 'expires_at' => $current->expires_at, 'kind' => $kind,
                            ]);
                            if ($claimed !== 1) {
                                return 0;
                            }
                            $name = DB::table('contacts')->where('tenant_id', $tenant->id)->where('id', $lead->contact_id)->value('display_name') ?: $lead->title;
                            $expired = $kind === 'EXPIRED';
                            $title = $expired ? 'Cartera caída' : 'Cartera por vencer';
                            $message = $expired ? "La protección de {$name} venció. Revisá su ficha para volver a agregarlo si cumple la condición."
                                : "La protección de {$name} vence en 3 días hábiles o menos. Registrá un seguimiento para renovarla.";
                            $holder->notify(new FollowUpNotification('PORTFOLIO_'.$kind, $title, $message,
                                $expired ? 'Venció una protección de tu cartera. Revisá el cliente en el panel.' : 'Una protección de tu cartera está por vencer. Revisá el cliente en el panel.',
                                '/admin/leads/'.$lead->public_id, $lead->public_id));

                            return 1;
                        });
                    }
                });
        }
        $this->info("Portfolio notifications sent: {$sent}.");

        return self::SUCCESS;
    }
}
