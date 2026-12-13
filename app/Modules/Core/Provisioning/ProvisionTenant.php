<?php

namespace App\Modules\Core\Provisioning;

use App\Modules\Core\Access\PermissionRegistry;
use App\Modules\Core\Tenancy\Tenancy;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Makes an approved company usable, and repairs it when run again: every step checks what is already done.
 * The address is created last, so a half-built company cannot be reached.
 */
class ProvisionTenant implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Below the queue's retry_after, so a slow run is not handed to a second worker. */
    public int $timeout = 80;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly string $tenantId) {}

    /** @return list<object> */
    public function middleware(): array
    {
        // A copy that arrives while this one runs waits, so a dead worker's run is picked up again.
        return [(new WithoutOverlapping($this->tenantId))->releaseAfter(110)->expireAfter(100)];
    }

    public function handle(Tenancy $tenancy): void
    {
        $tenant = $this->central()->table('tenants')->where('id', $this->tenantId)->first(['state', 'slug']);

        if ($tenant === null || ! in_array($tenant->state, Tenancy::SERVED_STATES, true)) {
            Log::warning('Not provisioning: the company does not exist or is not approved.', ['tenant' => $this->tenantId]);

            return;
        }

        $run = $this->startRun();

        try {
            $this->step($run, 'database', fn () => $this->createDatabase());
            $this->step($run, 'migrate', fn () => $tenancy->run($this->tenantId, fn () => $this->migrate()));
            $this->step($run, 'owner', fn () => $this->addOwner($tenancy));
            $this->step($run, 'address', fn () => $this->addAddress($tenant->slug));
        } catch (Throwable $e) {
            $this->finishRun($run, 'failed');

            throw $e;
        }

        $this->finishRun($run, 'succeeded');
    }

    private function createDatabase(): void
    {
        $tenants = $this->central()->table('tenants')->where('id', $this->tenantId);
        // Derived from the ID, never from anything a person typed.
        $name = $tenants->value('database_name') ?? 't_'.str_replace('-', '', $this->tenantId);

        if (preg_match('/^[a-z][a-z0-9_]{0,62}$/', $name) !== 1) {
            throw new RuntimeException('Unusable database name.');
        }

        $tenants->update(['database_name' => $name]);

        if ($this->central()->table('pg_database')->where('datname', $name)->doesntExist()) {
            $this->central()->statement("CREATE DATABASE {$name}");
        }
    }

    private function migrate(): void
    {
        $exit = Artisan::call('migrate', ['--database' => 'tenant', '--path' => config('tenancy.migrations'), '--realpath' => true, '--force' => true]);

        if ($exit !== 0) {
            throw new RuntimeException('Tenant migrations failed.');
        }

        app(PermissionRegistry::class)->sync();
    }

    private function addOwner(Tenancy $tenancy): void
    {
        $owners = $this->central()->table('memberships')
            ->join('accounts', 'accounts.id', '=', 'memberships.account_id')
            ->where('memberships.tenant_id', $this->tenantId)
            ->where('memberships.is_owner', true)
            ->where('memberships.status', '!=', 'removed')
            ->get(['accounts.id as account_id', 'accounts.name']);

        if ($owners->isEmpty()) {
            throw new RuntimeException('The company has no owner.');
        }

        $tenancy->run($this->tenantId, function () use ($owners): void {
            DB::table('core.users')->insertOrIgnore($owners->map(fn (object $owner): array => (array) $owner)->all());
        });
    }

    private function addAddress(string $slug): void
    {
        $host = strtolower($slug.'.'.config('tenancy.domain'));
        $domain = $this->central()->table('domains')->where('host', $host)->first();

        if ($domain !== null) {
            if ($domain->tenant_id !== $this->tenantId) {
                throw new RuntimeException("The address {$host} belongs to another company.");
            }

            return;
        }

        $this->central()->table('domains')->insert([
            'tenant_id' => $this->tenantId, 'host' => $host, 'kind' => 'subdomain', 'verified_at' => now(),
            'is_primary' => $this->central()->table('domains')->where('tenant_id', $this->tenantId)->where('is_primary', true)->doesntExist(),
        ]);
    }

    private function startRun(): string
    {
        // Only one copy runs at a time, so a run still marked running was abandoned.
        $abandoned = $this->central()->table('provisioning_runs')->where('tenant_id', $this->tenantId)->where('status', 'running');
        $this->central()->table('provisioning_steps')->whereIn('run_id', (clone $abandoned)->select('id'))->where('status', 'running')
            ->update(['status' => 'failed', 'error' => 'Interrupted.', 'finished_at' => now()]);
        $abandoned->update(['status' => 'failed', 'updated_at' => now()]);

        $attempt = (int) $this->central()->table('provisioning_runs')->where('tenant_id', $this->tenantId)->max('attempt');

        return (string) $this->central()->table('provisioning_runs')
            ->insertGetId(['tenant_id' => $this->tenantId, 'status' => 'running', 'attempt' => $attempt + 1]);
    }

    private function finishRun(string $run, string $status): void
    {
        $this->central()->table('provisioning_runs')->where('id', $run)->update(['status' => $status, 'updated_at' => now()]);
    }

    private function step(string $run, string $name, Closure $work): void
    {
        $steps = $this->central()->table('provisioning_steps');
        $id = $steps->insertGetId(['run_id' => $run, 'name' => $name, 'status' => 'running']);

        try {
            $work();
        } catch (Throwable $e) {
            $this->central()->table('provisioning_steps')->where('id', $id)->update([
                'status' => 'failed', 'error' => mb_substr($e::class.': '.$e->getMessage(), 0, 1000), 'finished_at' => now(),
            ]);

            throw $e;
        }

        $this->central()->table('provisioning_steps')->where('id', $id)->update(['status' => 'succeeded', 'finished_at' => now()]);
    }

    private function central(): Connection
    {
        return DB::connection('pgsql');
    }
}
