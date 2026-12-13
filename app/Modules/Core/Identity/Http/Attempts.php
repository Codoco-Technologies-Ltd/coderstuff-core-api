<?php

namespace App\Modules\Core\Identity\Http;

use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Cache;

/**
 * Attempt limits. The `attempts` store is not split per company, because one person's password and codes work at every
 * company they belong to. A key that should stay inside one company names it.
 */
class Attempts
{
    /** Counts this try; false once there have been too many. Counting first leaves no gap for parallel requests. */
    public static function allow(string $key, int $limit = 5, int $seconds = 900): bool
    {
        return self::limiter()->hit($key, $seconds) <= $limit;
    }

    /** The same, but refuses the request. */
    public static function take(string $key, int $limit = 5, int $seconds = 900): void
    {
        if (! self::allow($key, $limit, $seconds)) {
            abort(Problem::response(429, 'too_many_attempts', 'too_many')
                ->withHeaders(['Retry-After' => self::limiter()->availableIn($key)]));
        }
    }

    public static function clear(string $key): void
    {
        self::limiter()->clear($key);
    }

    private static function limiter(): RateLimiter
    {
        return new RateLimiter(Cache::store('attempts'));
    }
}
