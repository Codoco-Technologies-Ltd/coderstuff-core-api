<?php

namespace App\Modules\Core\Internal;

use Closure;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Lets another of our services in: a short-lived Ed25519 token it signed itself, checked with the public key held
 * here. The company it works on is a claim of that token, so it cannot be changed by the request.
 */
class ServiceToken
{
    private const MAX_SECONDS = 120;

    public function handle(Request $request, Closure $next, string $service): Response
    {
        $key = (string) config("services.internal.{$service}.public_key");

        try {
            abort_if($key === '', 401);
            // The library's clock is static and sign-in sets it, so it is set here too.
            JWT::$timestamp = now()->getTimestamp();
            $claims = JWT::decode((string) $request->bearerToken(), new Key($key, 'EdDSA'));
        } catch (Throwable) {
            abort(401);
        }

        $valid = ($claims->iss ?? null) === $service && ($claims->aud ?? null) === 'core-api'
            && is_string($claims->tid ?? null) && Str::isUuid($claims->tid)
            // Both are required: without them a token would never run out.
            && is_int($claims->iat ?? null) && is_int($claims->exp ?? null) && $claims->exp - $claims->iat <= self::MAX_SECONDS;
        abort_unless($valid, 401);

        $request->attributes->set('tenant_id', $claims->tid);

        return $next($request);
    }
}
