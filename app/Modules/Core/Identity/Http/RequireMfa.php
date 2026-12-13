<?php

namespace App\Modules\Core\Identity\Http;

use App\Modules\Core\Identity\Mfa;
use App\Modules\Core\Identity\SignedIn;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Owners without two-step sign-in may only set it up. */
class RequireMfa
{
    public function __construct(private readonly Mfa $mfa) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = SignedIn::current();

        return $user->isOwner && ! $this->mfa->enabled($user->accountId)
            ? Problem::response(403, 'mfa_setup_required', 'mfa_required')
            : $next($request);
    }
}
