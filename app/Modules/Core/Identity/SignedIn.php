<?php

namespace App\Modules\Core\Identity;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Auth;

/** Who is making this request, at this company. */
class SignedIn extends GenericUser
{
    public function __construct(
        public readonly string $accountId,
        public readonly string $sessionId,
        public readonly bool $isOwner,
    ) {
        parent::__construct(['id' => $accountId]);
    }

    /** Only for routes behind `auth:token`; anywhere else this refuses. */
    public static function current(): self
    {
        $user = Auth::guard('token')->user();

        return $user instanceof self ? $user : throw new AuthenticationException;
    }
}
