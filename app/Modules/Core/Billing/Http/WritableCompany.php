<?php

namespace App\Modules\Core\Billing\Http;

use App\Modules\Core\Identity\Http\Problem;
use App\Modules\Core\Tenancy\Tenancy;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** A suspended company can be read and exported but not changed. Paying goes through routes outside this group. */
class WritableCompany
{
    public function __construct(private readonly Tenancy $tenancy) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }

        $state = DB::connection('pgsql')->table('tenants')->where('id', $this->tenancy->id())->value('state');

        return $state === 'suspended' ? Problem::response(403, 'suspended', 'suspended') : $next($request);
    }
}
