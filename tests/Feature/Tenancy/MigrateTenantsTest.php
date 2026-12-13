<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Core\Provisioning\ProvisionTenant;
use App\Modules\Core\Tenancy\Tenancy;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class MigrateTenantsTest extends TestCase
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

    public function test_one_failing_company_is_reported_and_the_others_are_still_migrated(): void
    {
        [$acme, $beta, $core] = [$this->company('acme'), $this->company('beta'), $this->company('core')];
        // Something in beta's database stands in the way of the next migration.
        $this->in($beta, fn () => DB::statement('CREATE TABLE core.marker (other int)'));
        $this->addPendingMigration();
        $logged = [];
        Event::listen(function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->context['error'] ?? '';
        });

        $this->assertSame(1, Artisan::call('tenants:migrate'));
        $report = Artisan::output();

        $this->assertMatchesRegularExpression('/acme\s*\|\s*migrated 1/', $report);
        $this->assertMatchesRegularExpression('/beta\s*\|\s*FAILED\s*\|.*marker/', $report);
        $this->assertMatchesRegularExpression('/core\s*\|\s*migrated 1/', $report);
        $this->assertStringContainsString('1 of 3 companies failed', $report);
        // Database errors quote rows and values, which do not belong in deploy output or logs.
        $this->assertStringContainsString('marker', implode($logged));
        $this->assertStringNotContainsString('CREATE TABLE', implode($logged));
        $this->assertNull(app(Tenancy::class)->id());
        $this->assertTrue($this->in($acme, fn () => $this->hasMarker()));
        $this->assertTrue($this->in($core, fn () => $this->hasMarker()));

        // Once the cause is gone, running it again finishes only what is left.
        $this->in($beta, fn () => DB::statement('DROP TABLE core.marker'));

        $this->assertSame(0, Artisan::call('tenants:migrate'));
        $report = Artisan::output();
        $this->assertMatchesRegularExpression('/acme\s*\|\s*up to date/', $report);
        $this->assertMatchesRegularExpression('/beta\s*\|\s*migrated 1/', $report);
    }

    public function test_only_provisioned_companies_that_still_have_data_are_touched(): void
    {
        $this->company('acme');
        $cancelled = $this->company('gone');
        $deleted = $this->company('old');
        DB::table('tenants')->where('id', $cancelled)->update(['state' => 'cancelled']);
        DB::table('tenants')->where('id', $deleted)->update(['state' => 'deleted']);
        // Approved, but provisioning has not finished: it migrates the database itself.
        $this->tenant('half');
        DB::table('tenants')->where('slug', 'half')->update(['database_name' => 't_not_created_yet']);
        $this->addPendingMigration();

        $this->assertSame(0, Artisan::call('tenants:migrate'));
        $report = Artisan::output();

        $this->assertStringContainsString('acme', $report);
        $this->assertStringContainsString('gone', $report);
        $this->assertStringNotContainsString('old', $report);
        $this->assertStringNotContainsString('half', $report);
    }

    private function addPendingMigration(): void
    {
        config(['tenancy.migrations' => [...config('tenancy.migrations'), base_path('tests/Fixtures/tenant-migrations')]]);
    }

    private function hasMarker(): bool
    {
        return DB::selectOne("select to_regclass('core.marker') is not null as found")->found;
    }

    private function in(string $tenant, \Closure $work): mixed
    {
        return app(Tenancy::class)->run($tenant, $work);
    }

    private function company(string $slug): string
    {
        $tenant = $this->tenant($slug);
        ProvisionTenant::dispatchSync($tenant);

        return $tenant;
    }

    private function tenant(string $slug): string
    {
        $tenant = (string) DB::table('tenants')->insertGetId([
            'slug' => $slug, 'name' => $slug, 'state' => 'trial',
            'country_code' => 'BD', 'currency_code' => 'BDT', 'timezone' => 'Asia/Dhaka', 'locale' => 'en',
        ]);
        $account = DB::table('accounts')->insertGetId(['name' => "Owner of {$slug}", 'email' => "{$slug}@x.test"]);
        DB::table('memberships')->insert([
            'tenant_id' => $tenant, 'account_id' => $account, 'login_email' => "{$slug}@x.test", 'is_owner' => true,
        ]);

        return $tenant;
    }
}
