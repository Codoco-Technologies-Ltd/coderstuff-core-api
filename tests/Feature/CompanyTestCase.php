<?php

namespace Tests\Feature;

use App\Modules\Core\Provisioning\ProvisionTenant;
use App\Modules\Core\Tenancy\Tenancy;
use Closure;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** A real company, acme, with its own database, and the people in it. */
abstract class CompanyTestCase extends TestCase
{
    use DatabaseMigrations;

    protected const PASSWORD = 'correct-horse-battery';

    protected string $acme;

    private int $people = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['tenancy.domain' => 'example.test', 'access.files' => [...config('access.files'), base_path('tests/Fixtures/permissions.php')]]);
        $this->withoutDefer();
        $this->acme = $this->company('acme');
    }

    protected function tearDown(): void
    {
        app(Tenancy::class)->end();

        foreach (DB::table('tenants')->pluck('database_name')->filter() as $name) {
            if (preg_match('/^t_[0-9a-f]{32}$/', $name) === 1) {
                DB::statement("DROP DATABASE IF EXISTS {$name} WITH (FORCE)");
            }
        }

        parent::tearDown();
    }

    protected function company(string $slug): string
    {
        $tenant = (string) DB::table('tenants')->insertGetId([
            'slug' => $slug, 'name' => $slug, 'state' => 'active',
            'country_code' => 'BD', 'currency_code' => 'BDT', 'timezone' => 'Asia/Dhaka', 'locale' => 'en',
            'plan_id' => DB::table('plans')->where('code', 'standard')->value('id'),
        ]);
        $account = $this->account("owner@{$slug}.test", $tenant, true);
        ProvisionTenant::dispatchSync($tenant);

        return $tenant;
    }

    protected function account(string $email, string $tenant, bool $owner = false): string
    {
        $account = (string) DB::table('accounts')->insertGetId([
            'name' => $email, 'email' => $email, 'email_verified_at' => now(), 'password_hash' => Hash::make(self::PASSWORD),
        ]);
        DB::table('memberships')->insert([
            'tenant_id' => $tenant, 'account_id' => $account, 'login_email' => $email, 'status' => 'active', 'is_owner' => $owner,
        ]);

        return $account;
    }

    /** @return array{user: string, email: string, token: string} a new member of acme, with a built-in role or none */
    protected function member(?string $role = null): array
    {
        $email = 'p'.(++$this->people).'@acme.test';
        $account = $this->account($email, $this->acme);
        $user = (string) $this->in(fn () => DB::table('core.users')->insertGetId(['account_id' => $account, 'name' => $email]));

        if ($role !== null) {
            $this->assign($user, $this->system($role));
        }

        return ['user' => $user, 'email' => $email, 'token' => $this->signIn($email)];
    }

    /** @return array{token: string} */
    protected function owner(): array
    {
        $token = $this->signIn('owner@acme.test');
        // Owners must have two-step sign-in; how it is set up is tested with sign-in.
        DB::table('mfa_factors')->insertOrIgnore([
            'account_id' => DB::table('accounts')->where('email', 'owner@acme.test')->value('id'), 'secret' => 'unused', 'confirmed_at' => now(),
        ]);

        return ['token' => $token];
    }

    protected function signIn(string $email): string
    {
        return (string) $this->postJson('https://acme.example.test/v1/auth/login', [
            'identifier' => $email, 'password' => self::PASSWORD, 'client' => 'mobile',
        ])->assertOk()->json('access_token');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    protected function as(string $token, string $method, string $path, array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->json($method, "https://acme.example.test/v1{$path}", $data, ['Authorization' => "Bearer {$token}"]);
    }

    protected function in(Closure $work, ?string $tenant = null): mixed
    {
        return app(Tenancy::class)->run($tenant ?? $this->acme, $work);
    }

    protected function system(string $key): string
    {
        return (string) $this->in(fn () => DB::table('core.roles')->where('key', $key)->value('id'));
    }

    protected function role(string $name): string
    {
        return (string) $this->in(fn () => DB::table('core.roles')->insertGetId(['name' => $name]));
    }

    /** @param  array{units?: list<string>, expires_at?: mixed, reason?: string}  $extra */
    protected function assign(string $user, string $role, array $extra = []): string
    {
        return (string) $this->in(fn () => DB::table('core.role_assignments')->insertGetId([
            'user_id' => $user, 'role_id' => $role, ...$extra, 'units' => json_encode($extra['units'] ?? []),
        ]));
    }
}
