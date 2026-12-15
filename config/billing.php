<?php

use App\Modules\Core\Billing\Payments\Bkash;
use App\Modules\Core\Billing\Payments\SslCommerz;

return [
    // The next period's invoice is issued this many days before the period ends.
    'invoice_lead_days' => 7,

    // How long a first or extra invoice may stay unpaid before it is overdue.
    'first_due_days' => 7,

    // Overdue, full access: this long. Then the plan's grace days. Then read-only (suspended).
    'past_due_days' => 3,
    'grace_days_default' => 7,

    // Suspended this long without payment: the company is cancelled.
    'suspended_days' => 30,

    // Where money can be taken. A gateway works once its keys are set (config/services.php).
    'gateways' => [
        'sslcommerz' => SslCommerz::class,
        'bkash' => Bkash::class,
    ],

    // Reminders to the owners, in days after the due date.
    'dunning_days' => [0, 3, 7, 14],
];
