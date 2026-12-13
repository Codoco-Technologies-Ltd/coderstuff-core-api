<?php

namespace Tests\Feature\Central;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ConstraintsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_company_cannot_hold_two_members_with_the_same_identifier(): void
    {
        $tenant = $this->tenant('acme');
        $this->member($tenant, $this->account(), ['login_email' => 'a@x.test', 'employee_code' => 'E1']);

        $this->assertRejected(fn () => $this->member($tenant, $this->account(), ['login_email' => 'A@X.test']));
        $this->assertRejected(fn () => $this->member($tenant, $this->account(), ['employee_code' => 'e1']));

        // Another company may use the same employee ID.
        $this->member($this->tenant('other'), $this->account(), ['employee_code' => 'E1']);
    }

    public function test_an_employee_code_cannot_look_like_a_phone_or_email(): void
    {
        $tenant = $this->tenant('acme');

        foreach (['01712345678', '+8801712345678', 'a@x.test', ' 01712345678'] as $code) {
            $this->assertRejected(fn () => $this->member($tenant, $this->account(), ['employee_code' => $code]));
        }
    }

    public function test_only_a_verified_address_is_claimed(): void
    {
        $this->account(['email' => 'a@x.test']);
        $this->account(['email' => 'a@x.test']);
        $this->account(['email' => 'a@x.test', 'email_verified_at' => now()]);

        $this->assertRejected(fn () => $this->account(['email' => 'A@x.test', 'email_verified_at' => now()]));
    }

    public function test_a_verified_account_cannot_be_managed_by_a_company(): void
    {
        $tenant = $this->tenant('acme');
        $managed = $this->account(['managed_by_tenant_id' => $tenant, 'email' => 'a@x.test']);

        $this->assertRejected(fn () => DB::table('accounts')->where('id', $managed)->update(['email_verified_at' => now()]));
    }

    public function test_a_managed_account_cannot_join_another_company(): void
    {
        $home = $this->tenant('home');
        $managed = $this->account(['managed_by_tenant_id' => $home]);
        $this->member($home, $managed);

        $this->assertRejected(fn () => $this->member($this->tenant('other'), $managed));
    }

    public function test_no_company_can_claim_an_existing_account(): void
    {
        $tenant = $this->tenant('acme');
        $account = $this->account(['email' => 'a@x.test']);

        $this->assertRejected(fn () => DB::table('accounts')->where('id', $account)->update(['managed_by_tenant_id' => $tenant]));
    }

    public function test_state_history_cannot_be_changed(): void
    {
        DB::table('tenant_state_changes')->insert([
            'tenant_id' => $this->tenant('acme'), 'to_state' => 'requested', 'actor_type' => 'system',
        ]);

        $this->assertRejected(fn () => DB::table('tenant_state_changes')->update(['reason' => 'x']));
        $this->assertRejected(fn () => DB::table('tenant_state_changes')->delete());
    }

    public function test_tenants_and_domains_are_checked(): void
    {
        $tenant = $this->tenant('acme');
        $domain = ['tenant_id' => $tenant, 'host' => 'acme.example.test', 'kind' => 'subdomain', 'is_primary' => true];
        DB::table('domains')->insert($domain);

        $this->assertRejected(fn () => $this->tenant('Bad Slug'));
        $this->assertRejected(fn () => $this->tenant('acme'));
        $this->assertRejected(fn () => DB::table('domains')->insert(['host' => 'second.example.test'] + $domain));
    }

    private function tenant(string $slug): string
    {
        return (string) DB::table('tenants')->insertGetId([
            'slug' => $slug, 'name' => $slug, 'country_code' => 'BD', 'currency_code' => 'BDT',
            'timezone' => 'Asia/Dhaka', 'locale' => 'en',
        ]);
    }

    /** @param array<string, mixed> $values */
    private function account(array $values = []): string
    {
        return (string) DB::table('accounts')->insertGetId(['name' => 'N', ...$values]);
    }

    /** @param array<string, mixed> $values */
    private function member(string $tenant, string $account, array $values = []): void
    {
        DB::table('memberships')->insert(['tenant_id' => $tenant, 'account_id' => $account, ...$values]);
    }

    /** A nested transaction keeps the test usable after the database refuses a statement. */
    private function assertRejected(\Closure $statement): void
    {
        DB::beginTransaction();

        try {
            $statement();
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        } finally {
            DB::rollBack();
        }

        $this->fail('The database accepted an invalid statement.');
    }
}
