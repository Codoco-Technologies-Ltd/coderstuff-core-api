<?php

namespace App\Modules\Core\Identity;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Command;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class IdentityServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // The `token` guard: `auth:token` on a route that also has `tenant`.
        config(['auth.guards.token' => ['driver' => 'token-session'], 'hashing.driver' => 'argon2id']);
        Auth::viaRequest('token-session', fn (Request $request) => $this->app->make(Sessions::class)->user($request->bearerToken()));

        // Per caller address, on top of the per-person limits in the controllers.
        // A whole office can share one address and arrive at once, so these are generous.
        RateLimiter::for('sign-in', fn (Request $request) => Limit::perMinute(60)->by((string) $request->ip()));
        // Refresh tokens cannot be guessed; this only bounds abuse.
        RateLimiter::for('refresh', fn (Request $request) => Limit::perMinute(600)->by((string) $request->ip()));

        // Only the caller's address and scheme are taken from the proxy: never the host, which chooses the company.
        if ($proxies = config('identity.trusted_proxies')) {
            TrustProxies::at(explode(',', (string) $proxies));
            TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
        }

        Artisan::command('identity:key', function (): void {
            /** @var Command $this */
            $this->line('JWT_SIGNING_KEY='.base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));
        })->purpose('Print a new signing key for access tokens');
    }
}
