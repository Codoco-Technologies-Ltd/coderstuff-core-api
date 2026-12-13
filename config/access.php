<?php

return [
    // The policy engine. Checks fail, never pass, when it cannot be reached.
    'cerbos_url' => env('CERBOS_URL', 'http://cerbos:3592'),

    // Each module declares its permissions in its own permissions.php.
    'files' => glob(__DIR__.'/../app/Modules/*/permissions.php') ?: [],
];
