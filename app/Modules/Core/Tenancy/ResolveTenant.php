<?php

namespace App\Modules\Core\Tenancy;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Chooses the company from the address the request was sent to, and from nothing else. */
class ResolveTenant
{
    /** A suspended company still answers, so its owner can pay and export. */
    private const SERVED_STATES = ['trial', 'active', 'past_due', 'grace', 'suspended'];

    public function __construct(private readonly Tenancy $tenancy) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->tenancy->end();

        // shortcut: one indexed query per request; cache it when measured, clearing on state and domain changes.
        $tenantId = DB::table('domains')
            ->join('tenants', 'tenants.id', '=', 'domains.tenant_id')
            ->where('domains.host', strtolower($request->getHost()))
            ->whereNotNull('domains.verified_at')
            ->whereNotNull('tenants.database_name')
            ->whereIn('tenants.state', self::SERVED_STATES)
            ->value('tenants.id');

        abort_if($tenantId === null, 404);

        $this->tenancy->initialize($tenantId);

        return $next($request);
    }

    /** Ends after the response is sent, so a streamed response still has its company. */
    public function terminate(): void
    {
        $this->tenancy->end();
    }
}
