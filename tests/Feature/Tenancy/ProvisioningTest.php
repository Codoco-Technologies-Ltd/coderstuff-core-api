<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Core\Provisioning\ProvisionTenant;
use App\Modules\Core\Tenancy\Tenancy;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ProvisioningTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        config(['tenancy.domain' => 'example.test']);
    }

    protected function tearDown(): void
    {
        app(Tenancy::class)->end();

        // Only databases this test created: generated names belonging to this test's companies.
        foreach (DB::table('tenants')->pluck('database_name')->filter() as $name) {
            if (preg_match('/^t_[0-9a-f]{32}$/', $name) === 1) {
                DB::statement("DROP DATABASE IF EXISTS {$name} WITH (FORCE)");
            }
        }

        parent::tearDown();
    }

    public function test_a_company_gets_its_database_owner_and_address(): void
    {
        $tenant = $this->tenant('acme');
        Route::middleware('tenant')->get('/_test/owner', fn () => ['name' => DB::table('core.users')->value('name')]);

        ProvisionTenant::dispatchSync($tenant);

        $this->assertReady($tenant);
        $this->get('http://acme.example.test/_test/owner')->assertOk()->assertExactJson(['name' => 'Owner of acme']);
        $this->assertSame(
            ['database', 'migrate', 'owner', 'address'],
            DB::table('provisioning_steps')->orderBy('id')->pluck('name')->all(),
        );
    }

    /** @return array<string, array{string}> */
    public static function steps(): array
    {
        return ['database' => ['database'], 'migrate' => ['migrate'], 'owner' => ['owner'], 'address' => ['address']];
    }

    #[DataProvider('steps')]
    public function test_interrupted_at_any_step_it_finishes_on_retry(string $step): void
    {
        $tenant = $this->tenant('acme');
        $this->failOnceAfterDoing($step);

        try {
            ProvisionTenant::dispatchSync($tenant);
            $this->fail('The step did not fail.');
        } catch (RuntimeException $e) {
            $this->assertSame('power cut', $e->getMessage());
        }
        $this->assertSame('failed', DB::table('provisioning_runs')->value('status'));
        $this->assertSame($step, DB::table('provisioning_steps')->where('status', 'failed')->value('name'));
        $this->assertNull(app(Tenancy::class)->id());

        ProvisionTenant::dispatchSync($tenant);

        $this->assertReady($tenant);
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $tenant = $this->tenant('acme');

        ProvisionTenant::dispatchSync($tenant);
        $database = DB::table('tenants')->where('id', $tenant)->value('database_name');
        ProvisionTenant::dispatchSync($tenant);

        $this->assertReady($tenant);
        $this->assertSame($database, DB::table('tenants')->where('id', $tenant)->value('database_name'));
    }

    public function test_a_run_left_behind_by_a_dead_worker_does_not_block(): void
    {
        $tenant = $this->tenant('acme');
        DB::table('provisioning_runs')->insert(['tenant_id' => $tenant, 'status' => 'running']);

        ProvisionTenant::dispatchSync($tenant);

        $this->assertReady($tenant);
        $this->assertSame(1, DB::table('provisioning_runs')->where('status', 'failed')->count());
    }

    public function test_a_company_that_is_not_approved_gets_nothing(): void
    {
        foreach (['requested', 'on_review', 'rejected', 'cancelled', 'deleted'] as $i => $state) {
            $tenant = $this->tenant("c{$i}", $state);
            ProvisionTenant::dispatchSync($tenant);
        }

        $this->assertSame(0, DB::table('provisioning_runs')->count());
        $this->assertSame(0, DB::table('tenants')->whereNotNull('database_name')->count());
    }

    public function test_without_an_owner_the_company_gets_no_address(): void
    {
        $tenant = $this->tenant('acme', owner: false);

        try {
            ProvisionTenant::dispatchSync($tenant);
            $this->fail('Provisioned without an owner.');
        } catch (RuntimeException) {
            $this->assertSame(0, DB::table('domains')->count());
        }
    }

    public function test_the_command_creates_a_company_and_refuses_a_bad_address(): void
    {
        foreach (['www', 'api', 'Bad Slug'] as $slug) {
            $this->assertSame(1, Artisan::call('tenant:create', ['slug' => $slug, 'name' => 'N', 'email' => 'o@x.test']));
        }
        $this->assertSame(0, DB::table('tenants')->count());

        $this->assertSame(0, Artisan::call('tenant:create', ['slug' => 'acme', 'name' => 'Acme', 'email' => 'o@x.test']));
        $this->assertSame(1, Artisan::call('tenant:create', ['slug' => 'acme', 'name' => 'Again', 'email' => 'o@x.test']));
        $this->assertSame(0, Artisan::call('tenant:provision', ['slug' => 'acme']));

        $tenant = DB::table('tenants')->value('id');
        $this->assertReady($tenant);
        $this->assertSame(1, DB::table('accounts')->count());
        $this->assertSame('trial', DB::table('tenant_state_changes')->value('to_state'));

        // An earlier success must not be reported when nothing runs now.
        DB::table('tenants')->where('id', $tenant)->update(['state' => 'deleted']);
        $this->assertSame(1, Artisan::call('tenant:provision', ['slug' => 'acme']));
    }

    private function assertReady(string $tenant): void
    {
        $this->assertSame('succeeded', DB::table('provisioning_runs')->orderByDesc('attempt')->value('status'));
        $this->assertSame(1, DB::table('domains')->where('tenant_id', $tenant)->whereNotNull('verified_at')->count());
        app(Tenancy::class)->run($tenant, function (): void {
            $this->assertSame(1, DB::table('core.users')->count());
        });
    }

    /** The step's work is done, then the process "dies" before it can be recorded. */
    private function failOnceAfterDoing(string $step): void
    {
        $failed = false;
        $die = function () use (&$failed): void {
            if (! $failed) {
                $failed = true;
                throw new RuntimeException('power cut');
            }
        };

        if ($step === 'migrate') {
            Event::listen(MigrationsEnded::class, $die);

            return;
        }

        $sql = ['database' => 'CREATE DATABASE t_', 'owner' => 'insert into "core"."users"', 'address' => 'insert into "domains"'][$step];
        DB::listen(function (QueryExecuted $query) use ($sql, $die): void {
            if (str_starts_with($query->sql, $sql)) {
                $die();
            }
        });
    }

    private function tenant(string $slug, string $state = 'trial', bool $owner = true): string
    {
        $tenant = (string) DB::table('tenants')->insertGetId([
            'slug' => $slug, 'name' => $slug, 'state' => $state,
            'country_code' => 'BD', 'currency_code' => 'BDT', 'timezone' => 'Asia/Dhaka', 'locale' => 'en',
        ]);

        if ($owner) {
            $account = DB::table('accounts')->insertGetId(['name' => "Owner of {$slug}", 'email' => "{$slug}@x.test"]);
            DB::table('memberships')->insert([
                'tenant_id' => $tenant, 'account_id' => $account, 'login_email' => "{$slug}@x.test", 'is_owner' => true,
            ]);
        }

        return $tenant;
    }
}
