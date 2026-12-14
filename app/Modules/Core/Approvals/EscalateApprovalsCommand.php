<?php

namespace App\Modules\Core\Approvals;

use App\Modules\Core\Tenancy\Tenancy;
use Illuminate\Console\Command;
use Throwable;

/** Run every few minutes by the scheduler. One company failing does not stop the rest. */
class EscalateApprovalsCommand extends Command
{
    protected $signature = 'approvals:escalate';

    protected $description = 'Pass on approval requests nobody answered in time, in every company';

    public function handle(Tenancy $tenancy, Approvals $approvals): int
    {
        $failed = 0;

        foreach ($tenancy->provisioned() as $tenant) {
            try {
                $tenancy->run($tenant->id, fn (): int => $approvals->escalate());
            } catch (Throwable $e) {
                $failed++;
                report($e);
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
