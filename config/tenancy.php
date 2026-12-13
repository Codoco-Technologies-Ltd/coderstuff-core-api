<?php

return [
    // A company's address is {slug}.{domain}.
    'domain' => env('TENANT_DOMAIN', 'localhost'),

    // Folders of the migrations every company's database gets.
    'migrations' => [database_path('migrations/tenant')],
];
