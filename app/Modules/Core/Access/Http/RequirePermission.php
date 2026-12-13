<?php

namespace App\Modules\Core\Access\Http;

use App\Modules\Core\Access\Grants;
use App\Modules\Core\Identity\Http\Problem;
use App\Modules\Core\Identity\SignedIn;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** For company-wide administration. Checks on single records and lists go through the policy engine (T019). */
class RequirePermission
{
    public function __construct(private readonly Grants $grants) {}

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $held = $this->grants->of(SignedIn::current())[$permission] ?? [];

        return $this->grants->companyWide($held) ? $next($request) : Problem::response(403, 'forbidden', 'forbidden');
    }
}
