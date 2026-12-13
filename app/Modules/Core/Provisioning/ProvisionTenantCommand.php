<?php

namespace App\Modules\Core\Provisioning;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProvisionTenantCommand extends Command
{
    protected $signature = 'tenant:provision {slug}';

    protected $description = 'Provision a company, or repair one that stopped part way';

    public function handle(): int
    {
        $tenantId = DB::table('tenants')->where('slug', $this->argument('slug'))->value('id');

        if ($tenantId === null) {
            $this->error('No such company.');

            return self::FAILURE;
        }

        $runs = DB::table('provisioning_runs')->where('tenant_id', $tenantId);
        $before = (clone $runs)->max('attempt');

        try {
            ProvisionTenant::dispatchSync($tenantId);
        } catch (Throwable $e) {
            $this->error($e->getMessage());
        }

        $run = $runs->orderByDesc('attempt')->first();

        if ($run === null || $run->attempt === $before) {
            $this->error('Nothing ran: the company is not approved, or is being provisioned now.');

            return self::FAILURE;
        }

        $this->table(['Step', 'Status', 'Error'], DB::table('provisioning_steps')->where('run_id', $run->id)->orderBy('id')
            ->get(['name', 'status', 'error'])->map(fn (object $step): array => (array) $step)->all());

        return $run->status === 'succeeded' ? self::SUCCESS : self::FAILURE;
    }
}
