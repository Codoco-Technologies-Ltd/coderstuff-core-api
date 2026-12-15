<?php

namespace App\Modules\Core\Tenancy;

use App\Modules\Core\Approvals\EscalateApprovalsCommand;
use App\Modules\Core\Billing\RunBillingCommand;
use App\Modules\Core\Events\RelayEventsCommand;
use App\Modules\Core\Provisioning\CreateTenantCommand;
use App\Modules\Core\Provisioning\ProvisionTenantCommand;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class TenancyServiceProvider extends ServiceProvider
{
    /** @var list<?string> The company each running job interrupted; immediate jobs can nest. */
    private array $interrupted = [];

    public function register(): void
    {
        $this->app->singleton(Tenancy::class);
    }

    public function boot(): void
    {
        $this->commands([CreateTenantCommand::class, ProvisionTenantCommand::class, MigrateTenantsCommand::class, EscalateApprovalsCommand::class, RunBillingCommand::class, RelayEventsCommand::class]);

        // Laravel has restored the sender's context from the job by now: the framework listens first.
        Event::listen(function (JobProcessing $event): void {
            $tenancy = $this->app->make(Tenancy::class);
            $this->interrupted[] = $tenancy->id();
            $tenantId = Context::getHidden('tenant_id');

            $tenantId === null ? $tenancy->end() : $tenancy->initialize($tenantId);
        });

        // Fires after success and failure alike, and after the job's failed() method.
        Event::listen(function (JobAttempted $event): void {
            $tenancy = $this->app->make(Tenancy::class);
            $previous = array_pop($this->interrupted);

            $previous === null ? $tenancy->end() : $tenancy->initialize($previous);
        });
    }
}
