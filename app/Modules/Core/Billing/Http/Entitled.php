<?php

namespace App\Modules\Core\Billing\Http;

use App\Modules\Core\Billing\Entitlements;
use App\Modules\Core\Identity\Http\Problem;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Step 2 of a request: the company's plan includes the feature. Use as `Entitled::class.':forms'`. */
class Entitled
{
    public function __construct(private readonly Entitlements $entitlements) {}

    public function handle(Request $request, Closure $next, string $feature): Response
    {
        return $this->entitlements->allows($feature) ? $next($request) : Problem::response(403, 'not_entitled', 'not_entitled');
    }
}
