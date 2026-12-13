<?php

namespace App\Modules\Core\Access\Http;

use App\Modules\Core\Access\PermissionRegistry;
use App\Modules\Core\Identity\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;

/** A company's roles. The built-in ones are read-only: copy one to change it. */
class RoleController
{
    use ChangesAccess;

    public function __construct(private readonly PermissionRegistry $registry) {}

    public function permissions(): JsonResponse
    {
        return new JsonResponse(['data' => DB::table('core.permissions')->orderBy('key')->get()]);
    }

    public function index(): JsonResponse
    {
        $permissions = DB::table('core.role_permissions')->orderBy('permission')->get()->groupBy('role_id');

        return new JsonResponse(['data' => DB::table('core.roles')->orderByDesc('is_system')->orderBy('name')
            ->get(['id', 'key', 'name', 'is_system'])->map(function (object $role) use ($permissions): array {
                /** @var object{id: string} $role */
                return [
                    ...(array) $role,
                    'permissions' => ($permissions[$role->id] ?? collect())
                        ->map(fn (stdClass $row): array => ['permission' => $row->permission, 'scope' => $row->scope])->values(),
                ];
            })]);
    }

    public function store(Request $request): JsonResponse
    {
        [$name, $permissions] = $this->input($request);

        return DB::transaction(function () use ($name, $permissions): JsonResponse {
            $this->requireFreeName($name);
            $this->requireHeld(array_map(fn (array $row): object => (object) $row, $permissions));
            $id = (string) DB::table('core.roles')->insertGetId(['name' => $name]);
            $this->write($id, $permissions);
            $this->audit('role.created', $id, after: compact('name', 'permissions'));

            return new JsonResponse(['id' => $id], 201);
        });
    }

    public function update(Request $request, string $role): Response
    {
        [$name, $permissions] = $this->input($request);

        return DB::transaction(function () use ($role, $name, $permissions): Response {
            $found = $this->custom($role);
            $this->requireFreeName($name, $role);
            $before = DB::table('core.role_permissions')->where('role_id', $role)->get(['permission', 'scope'])
                ->map(fn (stdClass $row): array => (array) $row)->all();
            // Only what is new or changed: keeping or removing needs no more than the right to edit roles.
            $added = array_filter($permissions, fn (array $row): bool => ! in_array($row, $before, false));
            $this->requireHeld(array_map(fn (array $row): object => (object) $row, $added));
            DB::table('core.roles')->where('id', $role)->update(['name' => $name, 'updated_at' => now()]);
            DB::table('core.role_permissions')->where('role_id', $role)->delete();
            $this->write($role, $permissions);
            $this->audit('role.updated', $role, ['name' => $found->name, 'permissions' => $before], compact('name', 'permissions'));

            return response()->noContent();
        });
    }

    public function destroy(string $role): Response
    {
        return DB::transaction(function () use ($role): Response {
            $found = $this->custom($role);
            DB::table('core.role_assignments')->where('role_id', $role)->where('expires_at', '<=', now())->delete();
            abort_if(DB::table('core.role_assignments')->where('role_id', $role)->exists(), Problem::response(409, 'role_in_use', 'role_in_use'));
            DB::table('core.roles')->where('id', $role)->delete();
            $this->audit('role.deleted', $role, ['name' => $found->name]);

            return response()->noContent();
        });
    }

    /** @return object{name: string} */
    private function custom(string $role): object
    {
        /** @var object{name: string, is_system: bool} $found */
        $found = $this->find('core.roles', $role);
        abort_if($found->is_system, Problem::response(409, 'system_role', 'system_role'));

        return $found;
    }

    /** @return array{string, list<array{permission: string, scope: string}>} */
    private function input(Request $request): array
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'permissions' => ['present', 'array', 'max:2000'],
            'permissions.*.permission' => ['required', 'distinct', Rule::in(array_keys($this->registry->all()))],
            'permissions.*.scope' => ['required', Rule::in(PermissionRegistry::SCOPES)],
        ]);
        /** @var list<array{permission: string, scope: string}> $permissions */
        $permissions = array_values(array_map(fn (array $row): array => ['permission' => $row['permission'], 'scope' => $row['scope']], $input['permissions']));

        return [$input['name'], $permissions];
    }

    private function requireFreeName(string $name, ?string $except = null): void
    {
        $taken = DB::table('core.roles')->whereRaw('lower(name) = lower(?)', [$name])
            ->when($except, fn ($query) => $query->where('id', '!=', $except))->exists();

        if ($taken) {
            throw ValidationException::withMessages(['name' => __('identity.name_taken')]);
        }
    }

    /** @param  list<array{permission: string, scope: string}>  $permissions */
    private function write(string $role, array $permissions): void
    {
        DB::table('core.role_permissions')->insert(array_map(fn (array $row): array => ['role_id' => $role, ...$row], $permissions));
    }
}
