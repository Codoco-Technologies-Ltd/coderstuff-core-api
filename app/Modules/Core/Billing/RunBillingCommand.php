<?php

namespace App\Modules\Core\Billing;

use Illuminate\Console\Command;

/** Run hourly by the scheduler: renewals, state changes and reminders for every company. */
class RunBillingCommand extends Command
{
    protected $signature = 'billing:run';

    protected $description = 'Issue renewal invoices, move overdue companies along and send reminders';

    public function handle(Billing $billing): int
    {
        return $billing->run() === 0 ? self::SUCCESS : self::FAILURE;
    }
}
