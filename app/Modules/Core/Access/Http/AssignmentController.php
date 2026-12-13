<?php

namespace App\Modules\Core\Access\Http;

use App\Modules\Core\Identity\Http\Problem;
use App\Modules\Core\Identity\SignedIn;
use App\Modules\Core\Organisation\Units;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Who holds which role. */
class AssignmentController
{
    use ChangesAccess;

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate(['user_id' => ['nullable', 'uuid']]);

        return new JsonResponse(DB::table('core.role_assignments as a')
            ->join('core.users as u', 'u.id', '=', 'a.user_id')
            ->join('core.roles as r', 'r.id', '=', 'a.role_id')
            ->leftJoin('core.users as g', 'g.id', '=', 'a.granted_by')
            ->when($input['user_id'] ?? null, fn ($query, string $user) => $query->where('a.user_id', $user))
            ->orderBy('u.name')->orderBy('a.id')
            ->select(['a.id', 'a.user_id', 'u.name as user', 'a.role_id', 'r.name as role', 'a.units', 'a.expires_at', 'a.reason', 'g.name as granted_by_name'])
            ->paginate(50)
            ->through(function (object $row): array {
                /** @var object{units: string, expires_at: ?string} $row */
                return [
                    ...(array) $row,
                    'units' => json_decode($row->units),
                    'expires_at' => $row->expires_at === null ? null : Carbon::parse($row->expires_at)->toIso8601ZuluString(),
                ];
            }));
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'user_id' => ['required', 'uuid'],
            'role_id' => ['required', 'uuid'],
            'units' => ['array', 'max:100'],
            'units.*' => ['required', 'distinct', 'regex:/^(branch|department|company):[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/'],
            'expires_at' => ['nullable', 'date', 'after:now'],
            // Temporary access always says why.
            'reason' => ['nullable', 'required_with:expires_at', 'string', 'max:500'],
        ]);
        /** @var list<string> $units */
        $units = array_values($input['units'] ?? []);
        $until = isset($input['expires_at']) ? Carbon::parse($input['expires_at'])->utc() : null;

        return DB::transaction(function () use ($input, $units, $until): JsonResponse {
            if (! DB::table('core.users')->where('id', $input['user_id'])->where('status', 'active')->exists()) {
                throw ValidationException::withMessages(['user_id' => __('identity.no_such_user')]);
            }

            // Locked, so that the role cannot gain permissions between the check and the insert.
            $role = DB::table('core.roles')->where('id', $input['role_id'])->lockForUpdate()->first(['key']);

            if ($role === null) {
                throw ValidationException::withMessages(['role_id' => __('identity.no_such_role')]);
            }

            // Ownership is transferred, never assigned.
            abort_if($role->key === 'owner', Problem::response(403, 'cannot_grant', 'cannot_grant'));
            /** @var list<object{permission: string, scope: string}> $permissions */
            $permissions = DB::table('core.role_permissions')->where('role_id', $input['role_id'])->get(['permission', 'scope'])->all();
            $this->requireHeld($permissions, $units, $until);
            $this->requireUnits($units);

            $same = DB::table('core.role_assignments')->where('user_id', $input['user_id'])->where('role_id', $input['role_id']);
            (clone $same)->where('expires_at', '<=', now())->delete();
            abort_if($same->exists(), Problem::response(409, 'already_assigned', 'already_assigned'));

            $row = [
                'user_id' => $input['user_id'], 'role_id' => $input['role_id'], 'units' => json_encode($units),
                'expires_at' => $until?->toIso8601String(), 'reason' => $input['reason'] ?? null,
            ];
            $id = (string) DB::table('core.role_assignments')->insertGetId([
                ...$row, 'granted_by' => DB::table('core.users')->where('account_id', SignedIn::current()->accountId)->value('id'),
            ]);
            $this->audit('assignment.created', $id, after: $row);

            return new JsonResponse(['id' => $id], 201);
        });
    }

    /** @param  list<string>  $units  each must exist, and stays while this is being written */
    private function requireUnits(array $units): void
    {
        foreach ($units as $unit) {
            [$kind, $id] = explode(':', $unit, 2);

            if (DB::table(Units::TABLES[$kind])->where('id', $id)->sharedLock()->value('id') === null) {
                throw ValidationException::withMessages(['units' => __('validation.exists', ['attribute' => 'units'])]);
            }
        }
    }

    public function destroy(string $assignment): Response
    {
        return DB::transaction(function () use ($assignment): Response {
            $found = $this->find('core.role_assignments', $assignment);
            DB::table('core.role_assignments')->where('id', $assignment)->delete();
            $this->audit('assignment.deleted', $assignment, (array) $found);

            return response()->noContent();
        });
    }
}
