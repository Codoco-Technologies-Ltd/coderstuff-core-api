<?php

namespace Tests\Feature\Organisation;

use Illuminate\Support\Facades\DB;
use Tests\Feature\CompanyTestCase;

class OrganisationTest extends CompanyTestCase
{
    private const MISSING = '0190a000-0000-7000-8000-000000000001';

    public function test_every_built_in_role_against_the_company_structure(): void
    {
        $all = ['view', 'create', 'update', 'delete', 'settings'];
        $expected = [
            'owner' => $all, 'admin' => $all, 'hr' => ['view'], 'auditor' => ['view'],
            'payroll' => [], 'accountant' => [], 'manager' => [], 'employee' => [],
        ];
        $admin = $this->member('admin')['token'];
        $company = $this->add($admin, 'companies', $this->legal('Base'));

        foreach ($expected as $key => $allowed) {
            $token = $key === 'owner' ? $this->owner()['token'] : $this->member($key)['token'];
            $spare = $this->add($admin, 'companies', $this->legal("Spare {$key}"));
            $requests = [
                'view' => ['GET', '/companies', []],
                'create' => ['POST', '/companies', $this->legal("New {$key}")],
                'update' => ['PUT', "/companies/{$company}", $this->legal("Base {$key}")],
                'delete' => ['DELETE', "/companies/{$spare}", []],
                'settings' => ['PUT', '/settings', $this->preferences()],
            ];

            foreach ($requests as $action => [$method, $path, $body]) {
                $status = $this->as($token, $method, $path, $body)->status();
                $this->assertSame(in_array($action, $allowed, true), $status !== 403, "{$key} {$action}: {$status}");
                $this->assertContains($status, [200, 201, 204, 403], "{$key} {$action}");
            }

            // What the company is set to is needed to show anything at all.
            $this->as($token, 'GET', '/settings')->assertOk();
        }
    }

    public function test_companies_branches_and_departments_hang_together(): void
    {
        $token = $this->member('admin')['token'];
        $acme = $this->add($token, 'companies', $this->legal('Acme Ltd'));
        $other = $this->add($token, 'companies', $this->legal('Other Ltd'));
        $this->as($token, 'POST', '/companies', $this->legal('acme ltd'))->assertUnprocessable()->assertJsonValidationErrorFor('name');
        $this->as($token, 'POST', '/companies', ['currency_code' => 'XYZ'] + $this->legal('A'))->assertJsonValidationErrorFor('currency_code');
        $this->as($token, 'POST', '/companies', ['country_code' => 'XX'] + $this->legal('B'))->assertJsonValidationErrorFor('country_code');

        $branch = ['company_id' => $acme, 'name' => 'Sylhet', 'timezone' => 'Asia/Dhaka'];
        $this->as($token, 'POST', '/branches', ['timezone' => 'Mars/One'] + $branch)->assertJsonValidationErrorFor('timezone');
        $this->as($token, 'POST', '/branches', ['company_id' => self::MISSING] + $branch)->assertJsonValidationErrorFor('company_id');
        $sylhet = $this->add($token, 'branches', $branch);
        $this->as($token, 'POST', '/branches', $branch)->assertJsonValidationErrorFor('name');
        // The same name in another company is another place.
        $this->add($token, 'branches', ['company_id' => $other] + $branch);
        $listed = $this->as($token, 'GET', "/branches?company_id={$acme}")->assertOk()->json('data');
        $this->assertSame([$sylhet], array_column($listed, 'id'));

        $finance = $this->add($token, 'departments', ['company_id' => $acme, 'name' => 'Finance']);
        $accounts = $this->add($token, 'departments', ['company_id' => $acme, 'name' => 'Accounts', 'parent_id' => $finance]);
        $this->as($token, 'POST', '/departments', ['company_id' => $other, 'name' => 'Stray', 'parent_id' => $finance])->assertJsonValidationErrorFor('parent_id');
        $this->as($token, 'PUT', "/departments/{$finance}", ['name' => 'Finance', 'parent_id' => $accounts])->assertJsonValidationErrorFor('parent_id');
        $this->as($token, 'PUT', "/departments/{$finance}", ['name' => 'Finance', 'parent_id' => $finance])->assertJsonValidationErrorFor('parent_id');

        // A branch never moves to another company.
        $this->as($token, 'PUT', "/branches/{$sylhet}", ['company_id' => $other, 'name' => 'Sylhet', 'timezone' => 'UTC', 'is_active' => false])->assertNoContent();
        $now = $this->as($token, 'GET', "/branches?company_id={$acme}")->json('data.0');
        $this->assertSame([$sylhet, 'UTC', false], [$now['id'], $now['timezone'], $now['is_active']]);

        $this->as($token, 'DELETE', "/companies/{$acme}")->assertConflict()->assertJsonPath('code', 'in_use');
        $this->as($token, 'DELETE', "/departments/{$finance}")->assertConflict();
        $this->as($token, 'DELETE', "/departments/{$accounts}")->assertNoContent();
        $this->as($token, 'DELETE', "/departments/{$finance}")->assertNoContent();
        $this->as($token, 'DELETE', "/departments/{$finance}")->assertNotFound();
        $this->as($token, 'GET', '/teams')->assertNotFound();

        $actions = $this->in(fn () => DB::table('core.audit_log')->where('target', $accounts)->orderBy('id')->pluck('action')->all());
        $this->assertSame(['department.created', 'department.deleted'], $actions);
        $names = $this->as($token, 'GET', '/audit?action=branch.created')->json('names');
        $this->assertSame('Acme Ltd', $names[$acme]);
    }

    public function test_access_can_only_name_units_that_exist_and_holds_them_in_place(): void
    {
        $token = $this->member('admin')['token'];
        $company = $this->add($token, 'companies', $this->legal('Acme Ltd'));
        $branch = $this->add($token, 'branches', ['company_id' => $company, 'name' => 'Sylhet', 'timezone' => 'Asia/Dhaka']);
        $hr = $this->system('admin');
        $give = fn (string $unit) => $this->as($token, 'POST', '/assignments', ['user_id' => $this->member()['user'], 'role_id' => $hr, 'units' => [$unit]]);

        $give('branch:'.self::MISSING)->assertJsonValidationErrorFor('units');
        $give("department:{$branch}")->assertJsonValidationErrorFor('units');
        $given = $give("branch:{$branch}")->assertCreated()->json('id');

        $this->as($token, 'DELETE', "/branches/{$branch}")->assertConflict()->assertJsonPath('code', 'in_use');
        $this->as($token, 'DELETE', "/assignments/{$given}")->assertNoContent();
        $this->as($token, 'DELETE', "/branches/{$branch}")->assertNoContent();
    }

    public function test_settings_change_this_workspace_only(): void
    {
        $beta = $this->company('beta');
        $token = $this->member('admin')['token'];

        $this->as($token, 'GET', '/settings')->assertExactJson([
            'locale' => 'en', 'timezone' => 'Asia/Dhaka', 'currency_code' => 'BDT', 'week_start' => 7, 'fiscal_year_start_month' => 7,
        ]);
        foreach (['locale' => 'xx', 'timezone' => 'Here', 'currency_code' => 'XYZ', 'week_start' => 8, 'fiscal_year_start_month' => 13] as $field => $bad) {
            $this->as($token, 'PUT', '/settings', [$field => $bad] + $this->preferences())->assertJsonValidationErrorFor($field);
        }
        $this->as($token, 'PUT', '/settings', $this->preferences())->assertNoContent();

        $this->as($token, 'GET', '/settings')->assertExactJson($this->preferences());
        $this->as($token, 'GET', '/me')->assertJsonPath('company.locale', 'bn');
        $this->assertSame('en', DB::table('tenants')->where('id', $beta)->value('locale'));
        $this->assertSame(1, $this->in(fn () => DB::table('core.audit_log')->where('action', 'settings.updated')->count()));
    }

    /** @return array<string, string> */
    private function legal(string $name): array
    {
        return ['name' => $name, 'country_code' => 'BD', 'currency_code' => 'BDT'];
    }

    /** @return array<string, int|string> */
    private function preferences(): array
    {
        return ['locale' => 'bn', 'timezone' => 'Europe/London', 'currency_code' => 'GBP', 'week_start' => 1, 'fiscal_year_start_month' => 4];
    }

    /** @param  array<string, mixed>  $data */
    private function add(string $token, string $kind, array $data): string
    {
        return (string) $this->as($token, 'POST', "/{$kind}", $data)->assertCreated()->json('id');
    }
}
