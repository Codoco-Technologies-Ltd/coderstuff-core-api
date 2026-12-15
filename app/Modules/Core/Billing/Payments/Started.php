<?php

namespace App\Modules\Core\Billing\Payments;

/** Where to send the payer, and the gateway's own handle for this payment. */
final readonly class Started
{
    public function __construct(public string $url, public string $ref) {}
}
