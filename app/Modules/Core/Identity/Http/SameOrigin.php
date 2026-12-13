<?php

namespace App\Modules\Core\Identity\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a browser page from any other address. Company addresses are the same site, so SameSite cookies alone do
 * not stop one company's page calling another's. Apps send no Origin.
 */
class SameOrigin
{
    public function handle(Request $request, Closure $next): Response
    {
        $origin = $request->headers->get('Origin');

        return $origin !== null && parse_url($origin, PHP_URL_HOST) !== $request->getHost()
            ? Problem::response(403, 'bad_origin', 'refused')
            : $next($request);
    }
}
