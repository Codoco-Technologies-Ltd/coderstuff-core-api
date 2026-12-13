<?php

namespace Tests\Feature\Access;

use App\Modules\Core\Provisioning\ProvisionTenant;
use App\Modules\Core\Tenancy\Tenancy;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class AccessTest extends TestCase
{
    use DatabaseMigrations;

    private const PASSWORD = 'correct-horse-battery';

    private const BRANCH_A = 'branch:0190a000-0000-7000-8000-00000000000a';

    private const BRANCH_B = 'branch:0190a000-0000-7000-8000-00000000000b';

    private string $acme;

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

    public function test_every_built_in_role_against_every_action(): void
    {
        $all = ['role.view', 'role.create', 'role.update', 'role.delete', 'assignment.view', 'assignment.create', 'assignment.delete', 'delegation.view', 'delegation.delete', 'audit.view'];
        $reads = ['role.view', 'assignment.view', 'delegation.view', 'audit.view'];
        $expected = [
            'owner' => $all, 'admin' => $all, 'auditor' => $reads,
            'hr' => [], 'payroll' => [], 'accountant' => [], 'manager' => [], 'employee' => [],
        ];
        $empty = $this->role('Empty');
        $target = $this->member()['user'];

        foreach ($expected as $key => $allowed) {
            $token = $key === 'owner' ? $this->owner()['token'] : $this->member($key)['token'];
            $spare = $this->role("Spare {$key}");
            $assignment = $this->assign($this->member()['user'], $empty);
            $requests = [
                'role.view' => ['GET', '/roles', []],
                'role.create' => ['POST', '/roles', ['name' => "New {$key}", 'permissions' => []]],
                'role.update' => ['PUT', "/roles/{$spare}", ['name' => "Renamed {$key}", 'permissions' => []]],
                'role.delete' => ['DELETE', "/roles/{$spare}", []],
                'assignment.view' => ['GET', '/assignments', []],
                'assignment.create' => ['POST', '/assignments', ['user_id' => $target, 'role_id' => $empty]],
                'assignment.delete' => ['DELETE', "/assignments/{$assignment}", []],
                'delegation.view' => ['GET', '/delegations?all=1', []],
                'audit.view' => ['GET', '/audit', []],
                'delegation.delete' => ['DELETE', '/delegations/'.$this->lent($this->member()['user'], $target), []],
            ];

            foreach ($requests as $action => [$method, $path, $data]) {
                $status = $this->as($token, $method, $path, $data)->status();
                in_array($action, $allowed, true)
                    ? $this->assertContains($status, [200, 201, 204], "{$key} should {$action}, got {$status}")
                    : $this->assertSame(403, $status, "{$key} should not {$action}, got {$status}");
            }

            $this->in(fn () => DB::table('core.role_assignments')->where('user_id', $target)->delete());
        }
    }

    public function test_the_built_in_roles_hold_what_the_modules_declare(): void
    {
        $held = fn (string $key): array => $this->in(fn () => DB::table('core.role_permissions')
            ->join('core.roles', 'core.roles.id', '=', 'role_id')->where('core.roles.key', $key)
            ->where('permission', 'like', 'hrm.%')->orderBy('permission')->pluck('scope', 'permission')->all());

        $this->assertSame(['hrm.employee.view' => 'tenant', 'hrm.employee.view_salary' => 'tenant'], $held('owner'));
        $this->assertSame([], $held('admin'));
        $this->assertSame(['hrm.employee.view' => 'reports'], $held('manager'));
        // The auditor sees and exports everything, and changes nothing.
        $this->assertSame(['hrm.employee.view' => 'tenant', 'hrm.employee.view_salary' => 'tenant'], $held('auditor'));
        $this->assertSame(0, $this->in(fn () => DB::table('core.role_permissions')
            ->join('core.roles', 'core.roles.id', '=', 'role_id')->where('core.roles.key', 'auditor')
            ->where('permission', '~', '\.(create|update|delete)$')->count()));
    }

    public function test_nobody_gives_what_they_do_not_hold(): void
    {
        $admin = $this->member('admin')['token'];
        $person = $this->member()['user'];
        $salary = ['name' => 'Salary reader', 'permissions' => [['permission' => 'hrm.employee.view_salary', 'scope' => 'tenant']]];

        $this->as($admin, 'POST', '/roles', $salary)->assertForbidden()->assertJsonPath('code', 'cannot_grant');
        $this->as($admin, 'POST', '/assignments', ['user_id' => $person, 'role_id' => $this->system('payroll')])->assertForbidden();
        $this->assertSame(0, $this->in(fn () => DB::table('core.role_assignments')->where('user_id', $person)->count()));

        $plain = $this->as($admin, 'POST', '/roles', ['name' => 'Plain', 'permissions' => []])->assertCreated()->json('id');
        $this->as($admin, 'PUT', "/roles/{$plain}", $salary)->assertForbidden();

        $owner = $this->owner()['token'];
        $this->as($owner, 'POST', '/roles', $salary)->assertCreated();
        $this->as($owner, 'POST', '/assignments', ['user_id' => $person, 'role_id' => $this->system('payroll')])->assertCreated();
    }

    public function test_someone_limited_to_a_branch_gives_only_within_it(): void
    {
        $actor = $this->member('admin');
        $this->assign($actor['user'], $this->system('hr'), ['units' => [self::BRANCH_A]]);
        $hr = $this->system('hr');
        $give = fn (array $units) => $this->as($actor['token'], 'POST', '/assignments', ['user_id' => $this->member()['user'], 'role_id' => $hr, 'units' => $units]);

        $give([self::BRANCH_A])->assertCreated();
        $give([self::BRANCH_B])->assertForbidden();
        $give([self::BRANCH_A, self::BRANCH_B])->assertForbidden();
        // Without named units it would be the other person's own branch, which may be any.
        $give([])->assertForbidden();
    }

    public function test_temporary_access_cannot_be_passed_on_for_longer_and_ends_at_once(): void
    {
        $actor = $this->member();
        $until = now()->addDay();
        $this->assign($actor['user'], $this->system('admin'), ['expires_at' => $until, 'reason' => 'Cover']);
        $person = $this->member()['user'];
        $empty = $this->role('Empty');
        $data = ['user_id' => $person, 'role_id' => $this->system('admin')];

        $this->as($actor['token'], 'POST', '/assignments', $data)->assertForbidden();
        $this->as($actor['token'], 'POST', '/assignments', [...$data, 'expires_at' => $until->copy()->addHour()->toIso8601String(), 'reason' => 'x'])->assertForbidden();
        $this->as($actor['token'], 'POST', '/assignments', [...$data, 'expires_at' => $until->copy()->subHour()->toIso8601String(), 'reason' => 'x'])->assertCreated();
        // A temporary grant says why.
        $this->as($actor['token'], 'POST', '/assignments', ['user_id' => $person, 'role_id' => $empty, 'expires_at' => $until->toIso8601String()])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');

        $this->travel(2)->days();
        $token = $this->signIn($actor['email']);
        $this->as($token, 'GET', '/roles')->assertForbidden();
    }

    public function test_a_suspended_person_holds_nothing(): void
    {
        $actor = $this->member('admin');
        $this->in(fn () => DB::table('core.users')->where('id', $actor['user'])->update(['status' => 'suspended']));

        $this->as($actor['token'], 'GET', '/roles')->assertForbidden();
    }

    public function test_built_in_roles_cannot_be_changed_and_roles_in_use_cannot_be_deleted(): void
    {
        $owner = $this->owner()['token'];
        $person = $this->member()['user'];

        $this->as($owner, 'PUT', '/roles/'.$this->system('manager'), ['name' => 'Boss', 'permissions' => []])->assertConflict();
        $this->as($owner, 'DELETE', '/roles/'.$this->system('manager'))->assertConflict();
        // Ownership is not handed over by assigning a role.
        $this->as($owner, 'POST', '/assignments', ['user_id' => $person, 'role_id' => $this->system('owner')])->assertForbidden();

        $role = $this->as($owner, 'POST', '/roles', ['name' => 'Clerk', 'permissions' => [['permission' => 'hrm.employee.view', 'scope' => 'branch']]])
            ->assertCreated()->json('id');
        $this->as($owner, 'POST', '/roles', ['name' => 'clerk', 'permissions' => []])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->as($owner, 'POST', '/assignments', ['user_id' => $person, 'role_id' => $role])->assertCreated();
        $this->as($owner, 'POST', '/assignments', ['user_id' => $person, 'role_id' => $role])->assertConflict();
        $this->as($owner, 'DELETE', "/roles/{$role}")->assertConflict()->assertJsonPath('code', 'role_in_use');

        $listed = $this->as($owner, 'GET', "/assignments?user_id={$person}")->assertOk()->json('data');
        $this->assertSame(['Clerk'], array_column($listed, 'role'));
        $this->assertContains('role.created', $this->in(fn () => DB::table('core.audit_log')->pluck('action')->all()));
        $this->assertContains('assignment.created', $this->in(fn () => DB::table('core.audit_log')->pluck('action')->all()));
    }

    public function test_bad_input_is_refused(): void
    {
        $owner = $this->owner()['token'];

        foreach ([['permission' => 'no.such.thing', 'scope' => 'tenant'], ['permission' => 'hrm.employee.view', 'scope' => 'planet']] as $grant) {
            $this->as($owner, 'POST', '/roles', ['name' => 'Bad', 'permissions' => [$grant]])->assertUnprocessable();
        }
        $this->as($owner, 'POST', '/assignments', ['user_id' => $this->acme, 'role_id' => $this->system('hr')])
            ->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->as($owner, 'POST', '/assignments', ['user_id' => $this->member()['user'], 'role_id' => $this->system('hr'), 'units' => ['planet:mars']])
            ->assertUnprocessable();
        $this->as($owner, 'DELETE', '/roles/not-a-uuid')->assertNotFound();
    }

    public function test_one_company_cannot_reach_another_roles(): void
    {
        $beta = $this->company('beta');
        $theirs = $this->in(fn () => DB::table('core.roles')->where('key', 'hr')->value('id'), $beta);
        $owner = $this->owner()['token'];

        $this->as($owner, 'DELETE', "/roles/{$theirs}")->assertNotFound();
        $this->as($owner, 'POST', '/assignments', ['user_id' => $this->member()['user'], 'role_id' => $theirs])
            ->assertUnprocessable()->assertJsonValidationErrors('role_id');
    }

    public function test_people_lend_what_they_hold_for_a_while(): void
    {
        $manager = $this->member('manager');
        $deputy = $this->member();
        $loan = fn (array $change = []): array => [
            'to_user_id' => $deputy['user'], 'permissions' => ['hrm.employee.view'], 'ends_at' => now()->addWeek()->toIso8601String(), 'reason' => 'Leave', ...$change,
        ];
        $refused = [
            'not held' => ['permissions' => ['core.role.view']],
            'not defined' => ['permissions' => ['no.such.thing']],
            'nothing' => ['permissions' => []],
            'to myself' => ['to_user_id' => $manager['user']],
            'too long' => ['ends_at' => now()->addDays(91)->toIso8601String()],
            'already over' => ['ends_at' => now()->subDay()->toIso8601String()],
            'no reason' => ['reason' => ''],
        ];

        foreach ($refused as $why => $change) {
            $status = $this->as($manager['token'], 'POST', '/delegations', $loan($change))->status();
            $this->assertContains($status, [403, 422], "{$why}: {$status}");
        }
        // Holding a sensitive permission is no right to lend it.
        $payroll = $this->member('payroll')['token'];
        $this->as($payroll, 'POST', '/delegations', $loan(['permissions' => ['hrm.employee.view_salary']]))->assertForbidden();

        $id = $this->as($manager['token'], 'POST', '/delegations', $loan())->assertCreated()->json('id');
        $this->assertCount(1, $this->as($deputy['token'], 'GET', '/delegations')->assertOk()->json('data'));
        $this->assertCount(0, $this->as($payroll, 'GET', '/delegations')->assertOk()->json('data'));
        $this->as($payroll, 'DELETE', "/delegations/{$id}")->assertForbidden();
        $this->as($manager['token'], 'DELETE', "/delegations/{$id}")->assertNoContent();
        $this->assertNotNull($this->in(fn () => DB::table('core.delegations')->where('id', $id)->value('revoked_at')));
        $this->assertContains('delegation.revoked', $this->in(fn () => DB::table('core.audit_log')->pluck('action')->all()));
    }

    public function test_the_audit_logs_cannot_be_changed_or_deleted(): void
    {
        $this->owner();
        $this->in(fn () => DB::table('core.audit_log')->insert(['actor_type' => 'system', 'action' => 'test.kept']));
        $attempts = [
            'update' => fn (string $table) => DB::table($table)->update(['action' => 'rewritten']),
            'delete' => fn (string $table) => DB::table($table)->delete(),
            'truncate' => fn (string $table) => DB::statement("TRUNCATE {$table}"),
            // Ordinary triggers are skipped in replication mode.
            'delete as a replica' => function (string $table): void {
                DB::statement('SET LOCAL session_replication_role = replica');
                DB::table($table)->delete();
            },
        ];
        $try = function (string $table) use ($attempts): void {
            $kept = DB::table($table)->count();
            $this->assertGreaterThan(0, $kept);

            foreach ($attempts as $how => $attempt) {
                try {
                    DB::transaction(fn () => $attempt($table));
                    $this->fail("{$table} allowed {$how}");
                } catch (QueryException $e) {
                    $this->assertStringContainsString('append-only', $e->getMessage(), "{$table} {$how}");
                }
            }

            $this->assertSame($kept, DB::table($table)->count());
        };

        $this->in(fn () => $try('core.audit_log'));
        $try('audit_log');
    }

    public function test_the_audit_log_is_read_newest_first_and_filtered(): void
    {
        $admin = $this->member('admin');
        $first = $this->as($admin['token'], 'POST', '/roles', ['name' => 'First', 'permissions' => []])->assertCreated()->json('id');
        $this->as($admin['token'], 'DELETE', "/roles/{$first}")->assertNoContent();
        $read = fn (string $query = '') => $this->as($admin['token'], 'GET', "/audit{$query}")->assertOk()->json('data');

        $newest = $read()[0];
        $this->assertSame('role.deleted', $newest['action']);
        $this->assertSame($first, $newest['target']);
        $this->assertSame($admin['email'], $newest['actor']['name']);
        $this->assertSame(['name' => 'First'], $newest['before']);
        $this->assertNull($newest['after']);
        $this->assertStringEndsWith('Z', $newest['at']);
        $this->assertNotEmpty($newest['ip']);

        $this->assertSame(['role.deleted', 'role.created'], array_column($read('?action=role'), 'action'));
        $this->assertSame(['role.created'], array_column($read('?action=role.created'), 'action'));
        $this->assertSame([], $read('?action=rol'));
        $this->assertCount(2, $read("?target={$first}"));
        $account = DB::table('accounts')->where('email', $admin['email'])->value('id');
        $this->assertCount(2, $read("?actor={$account}"));
        $this->assertSame([], $read('?actor=0190a000-0000-7000-8000-000000000001'));
        $this->assertSame([], $read('?from='.urlencode(now()->addHour()->toIso8601String())));
        $this->assertSame([], $read('?until='.urlencode(now()->subHour()->toIso8601String())));

        foreach (['log=everything', 'actor=me', 'action=role%25', 'from=soon'] as $bad) {
            $this->as($admin['token'], 'GET', "/audit?{$bad}")->assertUnprocessable();
        }
        $this->as($admin['token'], 'DELETE', '/audit')->assertStatus(405);
    }

    public function test_sign_ins_are_this_companys_only(): void
    {
        $admin = $this->member('admin');
        $beta = $this->company('beta');
        app(Tenancy::class)->end();
        DB::table('audit_log')->insert(['actor_type' => 'system', 'action' => 'test.elsewhere', 'tenant_id' => $beta]);

        $rows = $this->as($admin['token'], 'GET', '/audit?log=sign_ins')->assertOk()->json('data');

        $this->assertContains('session.started', array_column($rows, 'action'));
        $this->assertNotContains('test.elsewhere', array_column($rows, 'action'));
        $this->assertContains($admin['email'], array_column(array_column($rows, 'actor'), 'name'));
    }

    public function test_people_are_listed_searched_and_filtered(): void
    {
        $admin = $this->member('admin');
        $manager = $this->member('manager');
        $list = fn (string $query = '') => $this->as($admin['token'], 'GET', "/users{$query}")->assertOk()->json('data');
        $emails = fn (string $query = '') => array_column($list($query), 'sign_in');

        $this->assertContains('owner@acme.test', $emails());
        $this->assertSame([$manager['email']], $emails("?search={$manager['email']}"));
        $this->assertSame([], $emails('?search=%25'));
        $this->assertSame([$manager['email']], $emails('?role='.$this->system('manager')));
        $this->assertSame(['owner@acme.test'], $emails('?role='.$this->system('owner')));
        $this->assertSame(array_reverse($emails('?sort=name')), $emails('?sort=-name'));
        $row = $list("?search={$manager['email']}")[0];
        $this->assertSame([['id' => $this->system('manager'), 'name' => 'Manager']], $row['roles']);
        $this->assertFalse($row['is_owner']);

        $this->in(fn () => DB::table('core.users')->where('id', $manager['user'])->update(['status' => 'suspended']));
        $this->assertNotContains($manager['email'], $emails());
        $this->assertSame([$manager['email']], $emails('?status=suspended'));
        $this->assertContains($manager['email'], $emails('?status=all'));
        $this->assertSame('suspended', $this->as($admin['token'], 'GET', "/users/{$manager['user']}")->assertOk()->json('status'));
        $this->as($admin['token'], 'GET', '/users/0190a000-0000-7000-8000-000000000001')->assertNotFound();

        $nobody = $this->member()['token'];
        foreach (['/users', "/users/{$manager['user']}", "/access/explain?user_id={$manager['user']}&permission=core.role.view"] as $path) {
            $this->as($nobody, 'GET', $path)->assertForbidden();
        }
    }

    public function test_an_answer_says_why_someone_may_or_may_not(): void
    {
        $admin = $this->member('admin')['token'];
        $person = $this->member('manager');
        $explain = fn (string $permission, ?string $user = null) => $this->as($admin, 'GET', '/access/explain?user_id='.($user ?? $person['user'])."&permission={$permission}")->assertOk()->json();

        $no = $explain('core.assignment.create');
        $this->assertSame(['no', null, []], [$no['allowed'], $no['reason'], $no['ways']]);
        $this->assertSame(['Admin', 'Owner'], $no['roles']);

        $some = $explain('hrm.employee.view');
        $this->assertSame('some', $some['allowed']);
        $this->assertSame([['via' => 'role', 'name' => 'Manager', 'scope' => 'reports', 'units' => [], 'until' => null]], $some['ways']);

        $this->assign($person['user'], $this->system('admin'));
        $this->assertSame('yes', $explain('core.assignment.create')['allowed']);

        $lender = $this->member('hr');
        $borrower = $this->member();
        $this->lent($lender['user'], $borrower['user']);
        $this->in(fn () => DB::table('core.role_permissions')->updateOrInsert(['role_id' => $this->system('hr'), 'permission' => 'hrm.employee.view'], ['scope' => 'tenant']));
        $borrowed = $explain('hrm.employee.view', $borrower['user']);
        $this->assertSame(['some', 'delegation', $lender['email']], [$borrowed['allowed'], $borrowed['ways'][0]['via'], $borrowed['ways'][0]['name']]);

        $owner = $this->in(fn () => DB::table('core.users')->where('account_id', DB::connection('pgsql')->table('accounts')->where('email', 'owner@acme.test')->value('id'))->value('id'));
        $this->assertSame(['yes', 'owner'], [($answer = $explain('core.role.delete', $owner))['allowed'], $answer['ways'][0]['via']]);

        $this->in(fn () => DB::table('core.users')->where('id', $person['user'])->update(['status' => 'suspended']));
        $this->assertSame(['no', 'suspended'], [($answer = $explain('core.assignment.create'))['allowed'], $answer['reason']]);
        $this->as($admin, 'GET', "/access/explain?user_id={$person['user']}&permission=no.such.thing")->assertUnprocessable();
    }

    public function test_the_signed_in_person_learns_what_they_may_open(): void
    {
        $held = fn (string $token) => $this->as($token, 'GET', '/me/permissions')->assertOk()->json('data');

        $this->assertSame([], $held($this->member('manager')['token']));
        $this->assertContains('core.audit.view', $held($this->member('auditor')['token']));
        $this->assertNotContains('core.role.create', $held($this->member('auditor')['token']));
        $this->assertContains('core.role.create', $held($this->owner()['token']));
    }

    public function test_the_audit_log_names_what_it_points_at(): void
    {
        $admin = $this->member('admin')['token'];
        $person = $this->member();
        $role = $this->system('admin');
        $this->as($admin, 'POST', '/assignments', ['user_id' => $person['user'], 'role_id' => $role])->assertCreated();

        $names = $this->as($admin, 'GET', '/audit?action=assignment')->assertOk()->json('names');

        $this->assertSame($person['email'], $names[$person['user']]);
        $this->assertSame('Admin', $names[$role]);
        $listed = $this->as($admin, 'GET', "/assignments?user_id={$person['user']}")->assertOk()->json('data.0');
        $this->assertNotEmpty($listed['granted_by_name']);
    }

    private function lent(string $from, string $to): string
    {
        return (string) $this->in(fn () => DB::table('core.delegations')->insertGetId([
            'from_user_id' => $from, 'to_user_id' => $to, 'permissions' => '["hrm.employee.view"]',
            'starts_at' => now(), 'ends_at' => now()->addDay(), 'reason' => 'x',
        ]));
    }

    public function test_a_permission_that_no_longer_exists_leaves_every_role_on_deploy(): void
    {
        $owner = $this->owner()['token'];
        $this->as($owner, 'POST', '/roles', ['name' => 'Clerk', 'permissions' => [['permission' => 'hrm.employee.view', 'scope' => 'self']]])->assertCreated();
        config(['access.files' => array_slice(config('access.files'), 0, -1)]);

        // Twice: a second deploy changes nothing and does not fail.
        foreach ([1, 2] as $deploy) {
            $this->assertSame(0, Artisan::call('tenants:migrate'), "deploy {$deploy}");
        }

        $this->assertSame(0, $this->in(fn () => DB::table('core.role_permissions')->where('permission', 'like', 'hrm.%')->count()));
        $this->assertSame(8, $this->in(fn () => DB::table('core.roles')->where('is_system', true)->count()));
        $this->assertSame(1, $this->in(fn () => DB::table('core.roles')->where('name', 'Clerk')->count()));
    }

    private function company(string $slug): string
    {
        $tenant = (string) DB::table('tenants')->insertGetId([
            'slug' => $slug, 'name' => $slug, 'state' => 'active',
            'country_code' => 'BD', 'currency_code' => 'BDT', 'timezone' => 'Asia/Dhaka', 'locale' => 'en',
        ]);
        $account = $this->account("owner@{$slug}.test", $tenant, true);
        ProvisionTenant::dispatchSync($tenant);

        return $tenant;
    }

    private function account(string $email, string $tenant, bool $owner = false): string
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
    private function member(?string $role = null): array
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
    private function owner(): array
    {
        $token = $this->signIn('owner@acme.test');
        // Owners must have two-step sign-in; how it is set up is tested with sign-in.
        DB::table('mfa_factors')->insertOrIgnore([
            'account_id' => DB::table('accounts')->where('email', 'owner@acme.test')->value('id'), 'secret' => 'unused', 'confirmed_at' => now(),
        ]);

        return ['token' => $token];
    }

    private function signIn(string $email): string
    {
        return (string) $this->postJson('https://acme.example.test/v1/auth/login', [
            'identifier' => $email, 'password' => self::PASSWORD, 'client' => 'mobile',
        ])->assertOk()->json('access_token');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    private function as(string $token, string $method, string $path, array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->json($method, "https://acme.example.test/v1{$path}", $data, ['Authorization' => "Bearer {$token}"]);
    }

    private function in(Closure $work, ?string $tenant = null): mixed
    {
        return app(Tenancy::class)->run($tenant ?? $this->acme, $work);
    }

    private function system(string $key): string
    {
        return (string) $this->in(fn () => DB::table('core.roles')->where('key', $key)->value('id'));
    }

    private function role(string $name): string
    {
        return (string) $this->in(fn () => DB::table('core.roles')->insertGetId(['name' => $name]));
    }

    /** @param  array{units?: list<string>, expires_at?: mixed, reason?: string}  $extra */
    private function assign(string $user, string $role, array $extra = []): string
    {
        return (string) $this->in(fn () => DB::table('core.role_assignments')->insertGetId([
            'user_id' => $user, 'role_id' => $role, ...$extra, 'units' => json_encode($extra['units'] ?? []),
        ]));
    }
}
