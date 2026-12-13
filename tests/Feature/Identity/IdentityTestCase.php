<?php

namespace Tests\Feature\Identity;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Sign-in only touches central tables, so the companies here point at databases that do not exist:
 * any query that wrongly goes to a company database fails loudly.
 */
abstract class IdentityTestCase extends TestCase
{
    use RefreshDatabase;

    protected const PASSWORD = 'correct-horse-battery';

    protected string $acme;

    protected string $other;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        // The breached-password service: nothing is on the list.
        Http::fake(['api.pwnedpasswords.com/*' => Http::response('')]);
        $this->withoutDefer();

        $this->acme = $this->company('acme');
        $this->other = $this->company('other');
    }

    protected function company(string $slug): string
    {
        $id = (string) DB::table('tenants')->insertGetId([
            'slug' => $slug, 'name' => ucfirst($slug), 'state' => 'active', 'database_name' => "t_unused_{$slug}",
            'country_code' => 'BD', 'currency_code' => 'BDT', 'timezone' => 'Asia/Dhaka', 'locale' => 'en',
        ]);
        DB::table('domains')->insert([
            'tenant_id' => $id, 'host' => "{$slug}.example.test", 'kind' => 'subdomain', 'verified_at' => now(), 'is_primary' => true,
        ]);

        return $id;
    }

    /**
     * @param  array<string, mixed>  $account
     * @param  array<string, mixed>  $membership
     * @return string the account ID
     */
    protected function person(string $tenant, array $account = [], array $membership = []): string
    {
        $email = $account['email'] ?? 'rina@x.test';
        $id = (string) DB::table('accounts')->insertGetId([
            'name' => 'Rina', 'email' => $email, 'email_verified_at' => now(),
            'password_hash' => Hash::make(self::PASSWORD), ...$account,
        ]);
        DB::table('memberships')->insert([
            'tenant_id' => $tenant, 'account_id' => $id, 'login_email' => $email, 'status' => 'active', ...$membership,
        ]);

        return $id;
    }

    protected function url(string $path, string $company = 'acme'): string
    {
        return "https://{$company}.example.test/v1{$path}";
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return TestResponse<Response>
     */
    protected function login(string $identifier = 'rina@x.test', array $extra = [], string $company = 'acme'): TestResponse
    {
        return $this->postJson($this->url('/auth/login', $company), [
            'identifier' => $identifier, 'password' => self::PASSWORD, 'client' => 'mobile', ...$extra,
        ]);
    }

    /** @return array{access: string, refresh: string} */
    protected function signIn(string $identifier = 'rina@x.test', string $company = 'acme'): array
    {
        $response = $this->login($identifier, company: $company)->assertOk();

        return ['access' => $response->json('access_token'), 'refresh' => $response->json('refresh_token')];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    protected function as(string $access, string $method, string $path, array $data = [], string $company = 'acme'): TestResponse
    {
        // Each request starts with no one signed in, as on a real server.
        $this->app['auth']->forgetGuards();

        return $this->json($method, $this->url($path, $company), $data, ['Authorization' => "Bearer {$access}"]);
    }

    /** @return TestResponse<Response> */
    protected function refresh(string $token, string $company = 'acme'): TestResponse
    {
        return $this->postJson($this->url('/auth/refresh', $company), ['refresh_token' => $token]);
    }

    protected function code(string $secret): string
    {
        return (new Google2FA)->oathTotp($secret, intdiv((int) now()->timestamp, 30));
    }

    /** @return array{secret: string, recovery: list<string>} */
    protected function enrol(string $access): array
    {
        $secret = $this->as($access, 'POST', '/me/mfa', ['password' => self::PASSWORD])->assertOk()->json('secret');
        $recovery = $this->as($access, 'POST', '/me/mfa/confirm', ['code' => $this->code($secret)])->assertOk()->json('recovery_codes');
        $this->travel(31)->seconds(); // The confirming code is spent.

        return ['secret' => $secret, 'recovery' => $recovery];
    }
}
