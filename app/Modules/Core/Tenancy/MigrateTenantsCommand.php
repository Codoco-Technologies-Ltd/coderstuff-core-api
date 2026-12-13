<?php

namespace App\Modules\Core\Tenancy;

use App\Modules\Core\Access\PermissionRegistry;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * The deploy step for company databases, run after the central migrations. One company failing does not stop the rest,
 * and running it again only does what is left. `--isolated` keeps two deploys from running it at once.
 */
class MigrateTenantsCommand extends Command implements Isolatable
{
    protected $signature = 'tenants:migrate';

    protected $description = 'Migrate every company database and report the ones that failed';

    public function handle(Tenancy $tenancy): int
    {
        $rows = [];
        $failed = 0;

        // Provisioned ones only: the address is made last, and until then provisioning migrates the database itself.
        $tenants = DB::table('tenants')->whereIn('state', Tenancy::WORKABLE_STATES)
            ->whereExists(fn ($query) => $query->from('domains')->whereColumn('domains.tenant_id', 'tenants.id'))
            ->orderBy('slug')->get(['id', 'slug']);

        /** @var stdClass $tenant */
        foreach ($tenants as $tenant) {
            try {
                $done = $tenancy->run($tenant->id, fn (): int => $this->migrate());
                $rows[] = [$tenant->slug, $done === 0 ? 'up to date' : "migrated {$done}", ''];
            } catch (Throwable $e) {
                $failed++;
                // Without the statement and the DETAIL line, which can quote people's data.
                $error = (string) preg_replace(['/\s*(DETAIL:|\(Connection:).*/s', '/\s+/'], ['', ' '], $e->getMessage());
                Log::error('Company database migration failed.', ['tenant_id' => $tenant->id, 'error' => $error]);
                $rows[] = [$tenant->slug, 'FAILED', mb_strimwidth($error, 0, 160, '…')];
            }
        }

        $this->table(['Company', 'Result', 'Error'], $rows);

        if ($failed > 0) {
            $this->error("{$failed} of {$tenants->count()} companies failed. Fix the cause and run tenants:migrate again.");

            return self::FAILURE;
        }

        $this->info('All companies are up to date: '.$tenants->count().'.');

        return self::SUCCESS;
    }

    /** @return int how many migrations ran */
    private function migrate(): int
    {
        $applied = fn (): int => DB::connection('tenant')->table('migrations')->count();
        $before = $applied();

        // Silent, so the report is all that is printed.
        $exit = $this->callSilently('migrate', [
            '--database' => 'tenant', '--path' => config('tenancy.migrations'), '--realpath' => true, '--force' => true,
        ]);

        if ($exit !== 0) {
            throw new RuntimeException('Migrations failed.');
        }

        // Also when nothing migrated: permissions change without a migration.
        app(PermissionRegistry::class)->sync();

        return $applied() - $before;
    }
}
