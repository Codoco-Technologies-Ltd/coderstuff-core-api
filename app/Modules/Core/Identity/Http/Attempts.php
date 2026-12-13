<?php

namespace App\Modules\Core\Identity\Http;

use Illuminate\Support\Facades\RateLimiter;

/** Attempt limits per person or identifier, counted inside the current company. */
class Attempts
{
    /** Counts this try, and refuses once there have been too many. Counting first leaves no gap for parallel requests. */
    public static function take(string $key, int $limit = 5, int $seconds = 900): void
    {
        if (RateLimiter::hit($key, $seconds) > $limit) {
            abort(Problem::response(429, 'too_many_attempts', 'too_many')
                ->withHeaders(['Retry-After' => RateLimiter::availableIn($key)]));
        }
    }
}
