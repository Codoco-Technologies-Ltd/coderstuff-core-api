<?php

namespace App\Modules\Core\Billing\Payments;

final readonly class Verified
{
    public function __construct(public string $receipt) {}
}
