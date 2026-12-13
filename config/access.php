<?php

return [
    // Each module declares its permissions in its own permissions.php.
    'files' => glob(__DIR__.'/../app/Modules/*/permissions.php') ?: [],
];
