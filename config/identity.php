<?php

return [
    // Ed25519 secret key, base64. Make one with `php artisan identity:key`. Services verify with the public half.
    'signing_key' => env('JWT_SIGNING_KEY'),

    // Scheme and port of company addresses, for the links sent by email.
    'link_base' => env('TENANT_LINK_BASE', 'http://{host}:8088'),

    // Addresses of the load balancer, comma separated, so limits and logs see the real caller. Empty trusts none.
    'trusted_proxies' => env('TRUSTED_PROXIES'),
];
