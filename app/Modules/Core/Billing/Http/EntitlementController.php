<?php

namespace App\Modules\Core\Billing\Http;

use App\Modules\Core\Billing\Entitlements;
use Illuminate\Http\JsonResponse;

/** What this company may use, so screens can hide what its plan does not include. */
class EntitlementController
{
    public function __construct(private readonly Entitlements $entitlements) {}

    public function __invoke(): JsonResponse
    {
        return new JsonResponse($this->entitlements->current());
    }
}
