<?php

use App\Modules\Core\Identity\IdentityServiceProvider;
use App\Modules\Core\Tenancy\TenancyServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    TenancyServiceProvider::class,
    IdentityServiceProvider::class,
];
