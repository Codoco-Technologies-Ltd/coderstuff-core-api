<?php

namespace App\Modules\Core\Access;

use Illuminate\Support\Facades\DB;

/** The permissions the code declares, and their copy in each company's database. */
class PermissionRegistry
{
    public const SCOPES = ['self', 'reports', 'team', 'department', 'branch', 'company', 'tenant'];

    private const SYSTEM_ROLES = [
        'owner' => 'Owner', 'admin' => 'Admin', 'hr' => 'HR', 'payroll' => 'Payroll', 'accountant' => 'Accountant',
        'manager' => 'Manager', 'employee' => 'Employee', 'auditor' => 'Auditor',
    ];

    /** @return array<string, array{description: string, sensitive?: bool, roles: array<string, string>}> */
    public function all(): array
    {
        $permissions = [];

        /** @var list<string> $files */
        $files = config('access.files');

        foreach ($files as $file) {
            $permissions = [...$permissions, ...require $file];
        }

        return $permissions;
    }

    /** Run inside a company, after its migrations: what the code no longer declares leaves every role. */
    public function sync(): void
    {
        $permissions = $this->all();

        DB::transaction(function () use ($permissions): void {
            DB::table('core.permissions')->upsert(
                array_map(fn (string $key): array => [
                    'key' => $key, 'module' => explode('.', $key)[0], 'description' => $permissions[$key]['description'],
                    'sensitive' => $permissions[$key]['sensitive'] ?? false,
                ], array_keys($permissions)),
                ['key'], ['module', 'description', 'sensitive'],
            );
            DB::table('core.permissions')->whereNotIn('key', array_keys($permissions))->delete();

            foreach (self::SYSTEM_ROLES as $role => $name) {
                DB::table('core.roles')->upsert([['key' => $role, 'name' => $name, 'is_system' => true]], ['key'], ['name']);
                $id = DB::table('core.roles')->where('key', $role)->value('id');
                DB::table('core.role_permissions')->where('role_id', $id)->delete();
                $rows = [];

                foreach ($permissions as $key => $permission) {
                    $scope = match (true) {
                        $role === 'owner' => 'tenant',
                        $role === 'auditor' => preg_match('/\.(view\w*|export)$/', $key) === 1 ? 'tenant' : null,
                        default => $permission['roles'][$role] ?? null,
                    };

                    if ($scope !== null) {
                        $rows[] = ['role_id' => $id, 'permission' => $key, 'scope' => $scope];
                    }
                }

                DB::table('core.role_permissions')->insert($rows);
            }
        });
    }
}
