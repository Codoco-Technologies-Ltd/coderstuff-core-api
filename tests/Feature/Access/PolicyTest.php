<?php

namespace Tests\Feature\Access;

use App\Modules\Core\Access\Fields;
use App\Modules\Core\Access\Grants;
use App\Modules\Core\Access\Organisation;
use App\Modules\Core\Access\Policy;
use App\Modules\Core\Access\QueryPlan;
use App\Modules\Core\Identity\SignedIn;
use App\Modules\Core\Provisioning\ProvisionTenant;
use App\Modules\Core\Tenancy\Tenancy;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/** Needs the Cerbos that tests/services.sh starts. */
class PolicyTest extends TestCase
{
    use DatabaseMigrations;

    private const REPORT = '0190a000-0000-7000-8000-000000000001';

    private const TEAMMATE = '0190a000-0000-7000-8000-000000000002';

    private const OTHER = '0190a000-0000-7000-8000-000000000003';

    private const DEPARTMENT = '0190a000-0000-7000-8000-0000000000d1';

    private const BRANCH = '0190a000-0000-7000-8000-0000000000b1';

    private const BRANCH_2 = '0190a000-0000-7000-8000-0000000000b2';

    private const COMPANY = '0190a000-0000-7000-8000-0000000000c1';

    private const PAY = ['salary' => ['salary' => 'hide', 'bank_account' => 'mask']];

    private const COLUMNS = [
        'person_id' => 'person_id', 'department_id' => 'department_id', 'branch_id' => 'branch_id',
        'company_id' => 'company_id', 'status' => 'status', 'amount' => 'amount', 'locked' => 'locked', 'prepared_by' => 'prepared_by',
    ];

    private const THINGS = [
        'test.thing.view', 'test.thing.approve', 'test.thing.export', 'test.thing.delete', 'test.thing.update',
        'test.thing.publish', 'test.thing.cancel',
    ];

    private SignedIn $me;

    private string $myId;

    private Policy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'tenancy.domain' => 'example.test',
            'access.files' => [...config('access.files'), base_path('tests/Fixtures/policy-permissions.php')],
        ]);
        // Stands for the organisation chart that HR will provide.
        $this->app->instance(Organisation::class, new class extends Organisation
        {
            public function reach(string $scope, string $userId): array
            {
                return match ($scope) {
                    'reports' => ['person_ids' => [PolicyTest::id('REPORT')]],
                    'team' => ['person_ids' => [PolicyTest::id('TEAMMATE')]],
                    'department' => ['department_ids' => [PolicyTest::id('DEPARTMENT')]],
                    'branch' => ['branch_ids' => [PolicyTest::id('BRANCH')]],
                    'company' => ['company_ids' => [PolicyTest::id('COMPANY')]],
                };
            }
        });

        $tenant = (string) DB::table('tenants')->insertGetId([
            'slug' => 'acme', 'name' => 'Acme', 'state' => 'active',
            'country_code' => 'BD', 'currency_code' => 'BDT', 'timezone' => 'Asia/Dhaka', 'locale' => 'en',
        ]);
        $owner = (string) DB::table('accounts')->insertGetId(['name' => 'Owner', 'email' => 'o@acme.test']);
        DB::table('memberships')->insert(['tenant_id' => $tenant, 'account_id' => $owner, 'login_email' => 'o@acme.test', 'is_owner' => true]);
        ProvisionTenant::dispatchSync($tenant);
        app(Tenancy::class)->initialize($tenant);

        $account = (string) Str::uuid();
        $this->myId = (string) DB::table('core.users')->insertGetId(['account_id' => $account, 'name' => 'Me']);
        $this->me = new SignedIn($account, (string) Str::uuid(), false);
        $this->policy = app(Policy::class);
        $this->records();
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

    public static function id(string $constant): string
    {
        return (string) constant(self::class."::{$constant}");
    }

    public function test_a_list_holds_exactly_the_records_a_single_check_allows(): void
    {
        $leave = fn (string $scope): array => [
            'hrm.leave_request.view' => $scope, 'hrm.leave_request.approve' => $scope, 'hrm.leave_request.update' => $scope,
            ...array_fill_keys(self::THINGS, $scope),
        ];
        $scenarios = [
            'nothing' => [],
            ...array_combine(
                ['self', 'reports', 'team', 'department', 'branch', 'company', 'tenant'],
                array_map(fn (string $scope): array => [[$leave($scope), []]], ['self', 'reports', 'team', 'department', 'branch', 'company', 'tenant']),
            ),
            'named units' => [[$leave('company'), ['branch:'.self::BRANCH_2]]],
            'two roles' => [[$leave('self'), []], [$leave('branch'), []]],
        ];
        $seen = [];

        foreach ($scenarios as $name => $roles) {
            $this->hold($roles);
            $seen[$name] = $this->assertListsAgree($this->me, $name);
        }

        $owner = DB::table('core.users')->where('name', 'Owner')->value('account_id');
        $seen['owner'] = $this->assertListsAgree(new SignedIn($owner, (string) Str::uuid(), true), 'owner');

        // Lent by someone else, who holds it through a role of their own.
        $this->hold([]);
        $giver = $this->giver(['hrm.leave_request.view' => 'branch', 'hrm.leave_request.approve' => 'tenant', 'test.thing.view' => 'reports']);
        $this->lend($giver, ['hrm.leave_request.view', 'hrm.leave_request.approve', 'test.thing.view']);
        $seen['lent'] = $this->assertListsAgree($this->me, 'lent');
        $this->assertGreaterThan(0, $seen['lent']['hrm.leave_request.approve']);

        $this->assertSame(0, array_sum($seen['nothing']));
        // Not merely agreeing on nothing.
        foreach (['self', 'reports', 'team', 'department', 'branch', 'company', 'tenant', 'named units', 'two roles', 'owner'] as $name) {
            $this->assertGreaterThan(0, $seen[$name]['hrm.leave_request.view'], $name);
        }
        $this->assertGreaterThan($seen['self']['hrm.leave_request.view'], $seen['two roles']['hrm.leave_request.view']);
        foreach (self::THINGS as $permission) {
            $this->assertGreaterThan(0, $seen['owner'][$permission], $permission);
        }
    }

    public function test_the_filter_never_widens_the_query_it_is_added_to(): void
    {
        $this->hold([[['hrm.leave_request.view' => 'self'], []], [['hrm.leave_request.view' => 'branch'], []]]);

        $rows = $this->policy->filter($this->me, 'hrm.leave_request.view', DB::table('core.test_records')->where('status', 'approved'), self::COLUMNS)->get();

        $this->assertNotEmpty($rows);
        $this->assertSame(['approved'], $rows->pluck('status')->unique()->values()->all());

        // An OR beside the filter would let rows past it.
        $this->expectException(RuntimeException::class);
        $this->policy->filter($this->me, 'hrm.leave_request.view', DB::table('core.test_records')->where('status', 'approved')->orWhere('status', 'pending'), self::COLUMNS);
    }

    public function test_an_update_is_checked_as_the_record_is_and_as_it_would_become(): void
    {
        $this->hold([[['hrm.leave_request.update' => 'self'], []]]);
        $mine = ['person_id' => $this->myId, 'status' => 'pending'];
        $may = fn (array $after): bool => $this->policy->allowsChange($this->me, 'hrm.leave_request.update', (string) Str::uuid(), $mine, $after);

        $this->assertTrue($may($mine));
        $this->assertFalse($may([...$mine, 'status' => 'approved']));
        $this->assertFalse($may([...$mine, 'person_id' => self::OTHER]));
    }

    public function test_named_units_reach_the_same_whatever_the_level(): void
    {
        $listed = function (string $scope): array {
            $this->hold([[['hrm.leave_request.view' => $scope], ['branch:'.self::BRANCH_2]]]);

            return $this->policy->filter($this->me, 'hrm.leave_request.view', DB::table('core.test_records'), self::COLUMNS)
                ->orderBy('id')->pluck('id')->all();
        };
        $narrowest = $listed('department');

        $this->assertNotEmpty($narrowest);
        foreach (['branch', 'company', 'tenant'] as $scope) {
            $this->assertSame($narrowest, $listed($scope), $scope);
        }
    }

    public function test_a_suspended_person_is_refused(): void
    {
        $this->hold([[['hrm.leave_request.view' => 'tenant'], []]]);
        DB::table('core.users')->where('id', $this->myId)->update(['status' => 'suspended']);

        $this->assertFalse($this->policy->allows($this->me, 'hrm.leave_request.view', ['person_id' => $this->myId]));
        $this->assertSame(0, $this->policy->filter($this->me, 'hrm.leave_request.view', DB::table('core.test_records'), self::COLUMNS)->count());
    }

    public function test_without_the_policy_engine_nothing_is_answered(): void
    {
        $this->hold([[['hrm.leave_request.view' => 'tenant'], []]]);
        config(['access.cerbos_url' => 'http://127.0.0.1:1']);

        $this->expectException(ConnectionException::class);
        $this->policy->allows($this->me, 'hrm.leave_request.view', ['person_id' => $this->myId]);
    }

    public function test_a_filter_it_cannot_translate_fails_the_request(): void
    {
        $plan = fn (string $operator, string $attribute): array => ['kind' => 'KIND_CONDITIONAL', 'condition' => ['expression' => [
            'operator' => $operator, 'operands' => [['variable' => "request.resource.attr.{$attribute}"], ['value' => 'x']],
        ]]];

        foreach ([$plan('startsWith', 'status'), $plan('eq', 'secret'), ['kind' => 'KIND_UNSPECIFIED']] as $filter) {
            try {
                QueryPlan::apply(DB::table('core.test_records'), $filter, self::COLUMNS);
                $this->fail('Applied a filter it does not understand.');
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_nobody_approves_their_own_request_or_their_own_entry(): void
    {
        $this->hold([[['hrm.leave_request.approve' => 'tenant'], []]]);
        $request = ['person_id' => self::OTHER, 'prepared_by' => self::OTHER, 'status' => 'pending'];
        $may = fn (array $record): bool => $this->policy->allows($this->me, 'hrm.leave_request.approve', $record);

        $this->assertTrue($may($request));
        $this->assertFalse($may([...$request, 'person_id' => $this->myId]));
        $this->assertFalse($may([...$request, 'prepared_by' => $this->myId]));
    }

    public function test_lent_permissions_work_only_as_lent(): void
    {
        $giver = $this->giver(['hrm.leave_request.approve' => 'reports', 'hrm.leave_request.view' => 'self', 'test.thing.view_salary' => 'tenant', 'core.role.view' => 'tenant']);
        $request = ['person_id' => self::REPORT, 'prepared_by' => self::REPORT, 'status' => 'pending'];
        $approve = fn (array $record = []): bool => $this->policy->allows($this->me, 'hrm.leave_request.approve', [...$request, ...$record]);
        $this->assertFalse($approve());

        $loan = $this->lend($giver, ['hrm.leave_request.approve', 'hrm.leave_request.view', 'test.thing.view_salary', 'core.role.view']);
        $this->assertTrue($approve());
        // Not the lender's own request or entry, their own records, anything sensitive, or anything to administer.
        $this->assertFalse($approve(['person_id' => $giver['user']]));
        $this->assertFalse($approve(['prepared_by' => $giver['user']]));
        $this->assertFalse($this->policy->allows($this->me, 'hrm.leave_request.view', ['person_id' => $giver['user']]));
        $this->assertFalse($this->policy->allows($this->me, 'test.thing.view_salary', ['person_id' => self::REPORT]));
        $grants = app(Grants::class);
        $held = $grants->of($this->me);
        $this->assertArrayNotHasKey('core.role.view', $held);
        // Nor can it be given or lent onward.
        $this->assertFalse($grants->companyWide($held['hrm.leave_request.approve']));
        $this->assertFalse($grants->covers($held['hrm.leave_request.approve'], 'self', [], now()));
        $this->assertSame([], $grants->direct($this->me->accountId, false));

        foreach ([['ends_at' => now()->subMinute()], ['starts_at' => now()->addHour()], ['revoked_at' => now()]] as $change) {
            DB::table('core.delegations')->where('id', $loan)->update($change);
            $this->assertFalse($approve(), (string) array_key_first($change));
            DB::table('core.delegations')->where('id', $loan)->update(['starts_at' => now()->subHour(), 'ends_at' => now()->addDay(), 'revoked_at' => null]);
        }

        $this->assertTrue($approve());
        DB::connection('pgsql')->table('memberships')->where('account_id', $giver['account'])->update(['status' => 'suspended']);
        $this->assertFalse($approve());
    }

    public function test_fields_are_hidden_or_masked_record_by_record(): void
    {
        $this->hold([[['test.thing.view_salary' => 'self'], []]]);
        $mine = ['id' => (string) Str::uuid(), 'person_id' => $this->myId, 'name' => 'Me', 'salary' => 900, 'bank_account' => '1234567890'];
        $theirs = ['id' => (string) Str::uuid(), 'person_id' => self::OTHER, 'name' => 'Them', 'salary' => 800, 'bank_account' => '0987654321'];

        [$first, $second] = app(Fields::class)->mask($this->me, 'test.thing', self::PAY, [$mine, $theirs]);

        $this->assertSame($mine, $first);
        $this->assertArrayNotHasKey('salary', $second);
        $this->assertSame('••••4321', $second['bank_account']);
        $this->assertSame('Them', $second['name']);
        $this->assertSame(['bank_account' => '••••'], array_intersect_key(
            app(Fields::class)->mask($this->me, 'test.thing', self::PAY, [[...$theirs, 'bank_account' => '12']])[0], ['bank_account' => true],
        ));
    }

    public function test_hidden_fields_cannot_be_written_either(): void
    {
        $this->hold([[['test.thing.update_salary' => 'self'], []]]);
        $locked = fn (string $person, array $changes): array => app(Fields::class)->locked($this->me, 'test.thing', self::PAY, ['person_id' => $person], $changes);

        $this->assertSame([], $locked($this->myId, ['salary' => 1000, 'name' => 'New']));
        $this->assertSame(['salary'], $locked(self::OTHER, ['salary' => 1000, 'name' => 'New']));
        $this->assertSame([], $locked(self::OTHER, ['name' => 'New']));
    }

    /**
     * @param  array<string, string>  $permissions
     * @return array{user: string, account: string} another member of the company, holding these through a role
     */
    private function giver(array $permissions): array
    {
        $tenant = app(Tenancy::class)->id();
        $account = (string) DB::connection('pgsql')->table('accounts')->insertGetId(['name' => 'Giver', 'email' => Str::random(8).'@acme.test']);
        DB::connection('pgsql')->table('memberships')->insert(['tenant_id' => $tenant, 'account_id' => $account, 'login_email' => Str::random(8).'@acme.test', 'status' => 'active']);
        $user = (string) DB::table('core.users')->insertGetId(['account_id' => $account, 'name' => 'Giver']);
        $role = (string) DB::table('core.roles')->insertGetId(['name' => (string) Str::uuid()]);

        foreach ($permissions as $permission => $scope) {
            DB::table('core.role_permissions')->insert(['role_id' => $role, 'permission' => $permission, 'scope' => $scope]);
        }

        DB::table('core.role_assignments')->insert(['user_id' => $user, 'role_id' => $role]);

        return ['user' => $user, 'account' => $account];
    }

    /**
     * @param  array{user: string, account: string}  $giver
     * @param  list<string>  $permissions
     */
    private function lend(array $giver, array $permissions): string
    {
        return (string) DB::table('core.delegations')->insertGetId([
            'from_user_id' => $giver['user'], 'to_user_id' => $this->myId, 'permissions' => json_encode($permissions),
            'starts_at' => now()->subHour(), 'ends_at' => now()->addDay(), 'reason' => 'Leave',
        ]);
    }

    /**
     * @return array<string, int> permission => how many records it reaches
     */
    private function assertListsAgree(SignedIn $user, string $who): array
    {
        $counts = [];
        $records = DB::table('core.test_records')->orderBy('id')->get()->map(fn (object $row): array => (array) $row);

        foreach (['hrm.leave_request.view', 'hrm.leave_request.approve', 'hrm.leave_request.update', ...self::THINGS] as $permission) {
            $checked = $records->filter(function (array $record) use ($user, $permission): bool {
                $id = $record['id'];
                unset($record['id']);

                return $this->policy->allows($user, $permission, $record, $id);
            })->pluck('id')->values()->all();
            $listed = $this->policy->filter($user, $permission, DB::table('core.test_records'), self::COLUMNS)
                ->orderBy('id')->pluck('id')->all();

            $this->assertSame($checked, $listed, "{$who}: {$permission}");
            $counts[$permission] = count($listed);
        }

        return $counts;
    }

    /** @param  list<array{array<string, string>, list<string>}>  $roles  permissions with scopes, and named units */
    private function hold(array $roles): void
    {
        DB::table('core.role_assignments')->where('user_id', $this->myId)->delete();

        foreach ($roles as [$permissions, $units]) {
            $role = (string) DB::table('core.roles')->insertGetId(['name' => (string) Str::uuid()]);

            foreach ($permissions as $permission => $scope) {
                DB::table('core.role_permissions')->insert(['role_id' => $role, 'permission' => $permission, 'scope' => $scope]);
            }

            DB::table('core.role_assignments')->insert(['user_id' => $this->myId, 'role_id' => $role, 'units' => json_encode($units)]);
        }
    }

    /** Every mix of who, where and what state, missing values included. */
    private function records(): void
    {
        DB::statement('CREATE TABLE core.test_records (id uuid PRIMARY KEY DEFAULT uuidv7(), person_id uuid, department_id uuid,
            branch_id uuid, company_id uuid, status text, amount int, locked boolean, prepared_by uuid)');
        $pick = fn (array $values, int $i) => $values[$i % count($values)];
        $rows = [];
        $i = 0;

        foreach ([$this->myId, self::REPORT, self::TEAMMATE, self::OTHER, null] as $person) {
            foreach ([self::BRANCH, self::BRANCH_2, null] as $branch) {
                foreach (['pending', 'approved', 'draft', null] as $status) {
                    $rows[] = [
                        'person_id' => $person, 'branch_id' => $branch, 'status' => $status,
                        'department_id' => $pick([self::DEPARTMENT, self::OTHER, null], $i),
                        'company_id' => $pick([self::COMPANY, self::OTHER, null], intdiv($i, 3)),
                        'amount' => $pick([5, 50, 500, null], intdiv($i, 2)),
                        'locked' => $pick([true, false, null], intdiv($i, 5)),
                        'prepared_by' => $pick([self::OTHER, self::OTHER, $this->myId, null], intdiv($i, 7)),
                    ];
                    $i++;
                }
            }
        }

        DB::table('core.test_records')->insert($rows);
    }
}
