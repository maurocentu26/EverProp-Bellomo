<?php

namespace App\Console\Commands;

use App\Domain\AgentRuntime\VisitRequests\VisitRequestAlerts;
use App\Domain\Conversations\Services\BusinessHours;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reminds the team of visits nobody confirmed. Only while the tenant is open: devices stay silent out of hours
 * (SendWebPush), so a request made at night rings here at opening time.
 */
final class RemindVisitRequests extends Command
{
    protected $signature = 'everprop:visit-requests:remind';

    protected $description = 'Remind advisors and managers of visit requests still waiting for confirmation';

    public function handle(VisitRequestAlerts $alerts, BusinessHours $hours): int
    {
        $sent = 0;
        foreach (DB::table('tenants')->where('status', 'ACTIVE')->pluck('id') as $tenantId) {
            if ($hours->isOpen((int) $tenantId)) {
                $sent += (int) rescue(fn () => $alerts->remind((int) $tenantId), 0); // one tenant never stops the rest
            }
        }
        $this->info("Visit request reminders sent: {$sent}.");

        return self::SUCCESS;
    }
}
