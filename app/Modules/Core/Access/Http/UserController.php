<?php

namespace App\Modules\Core\Access\Http;

use App\Modules\Core\Access\Grants;
use App\Modules\Core\Access\PermissionRegistry;
use App\Modules\Core\Identity\Identity;
use App\Modules\Core\Identity\SignedIn;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use stdClass;

/** The people of a company, what they hold, and why they may or may not do something. All of it only reads. */
class UserController
{
    public function __construct(
        private readonly Identity $identity,
        private readonly Grants $grants,
        private readonly PermissionRegistry $registry,
    ) {}

    /** What the signed-in person may open company-wide, so that menus show only that. Every request is still checked. */
    public function mine(): JsonResponse
    {
        $held = $this->grants->of(SignedIn::current());

        return new JsonResponse(['data' => array_keys(array_filter($held, $this->grants->companyWide(...)))]);
    }

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', 'uuid'],
            'status' => ['nullable', 'in:active,suspended,removed,all'],
            'sort' => ['nullable', 'in:name,-name'],
        ]);
        $status = $input['status'] ?? 'active';
        $query = DB::table('core.users as u')->when($status !== 'all', fn (Builder $q) => $q->where('u.status', $status));

        if (isset($input['search'])) {
            // The text is searched for as it is, not as a pattern.
            $like = '%'.addcslashes((string) $input['search'], '%_\\').'%';
            // What people sign in with is kept centrally, so those matches are found first.
            $accounts = $this->members()->where(fn (Builder $q) => $q->where('login_email', 'ilike', $like)
                ->orWhere('login_phone', 'ilike', $like)->orWhere('employee_code', 'ilike', $like))->pluck('account_id');
            $query->where(fn (Builder $q) => $q->where('u.name', 'ilike', $like)->orWhereIn('u.account_id', $accounts));
        }

        if (isset($input['role'])) {
            // Ownership is a mark on the membership, not an assignment.
            if (DB::table('core.roles')->where('id', $input['role'])->value('key') === 'owner') {
                $query->whereIn('u.account_id', $this->members()->where('is_owner', true)->pluck('account_id'));
            } else {
                $query->whereExists(fn (Builder $q) => $this->current($q->from('core.role_assignments as a'))
                    ->whereColumn('a.user_id', 'u.id')->where('a.role_id', $input['role']));
            }
        }

        $page = $query->orderBy('u.name', ($input['sort'] ?? 'name') === '-name' ? 'desc' : 'asc')
            ->orderBy('u.id', ($input['sort'] ?? 'name') === '-name' ? 'desc' : 'asc')
            ->paginate(50, ['u.id', 'u.account_id', 'u.name', 'u.status']);
        $people = $this->describe($page->getCollection());

        return new JsonResponse($page->setCollection($people));
    }

    public function show(string $user): JsonResponse
    {
        return new JsonResponse($this->describe(collect([$this->person($user)]))->first());
    }

    public function explain(Request $request): JsonResponse
    {
        $declared = $this->registry->all();
        $input = $request->validate([
            'user_id' => ['required', 'uuid'],
            'permission' => ['required', Rule::in(array_keys($declared))],
        ]);
        $permission = (string) $input['permission'];
        $person = $this->person((string) $input['user_id']);
        $member = $this->members()->where('account_id', $person->account_id)->where('status', 'active')->first(['is_owner']);

        $answer = fn (string $allowed, ?string $reason, array $ways): JsonResponse => new JsonResponse([
            'allowed' => $allowed,
            'reason' => $reason,
            'ways' => $ways,
            // Who else could give it: the roles that include it.
            'roles' => DB::table('core.roles as r')->join('core.role_permissions as p', 'p.role_id', '=', 'r.id')
                ->where('p.permission', $permission)->orderBy('r.name')->pluck('r.name'),
        ]);

        if ($person->status !== 'active' || $member === null) {
            return $answer('no', $person->status === 'removed' ? 'removed' : 'suspended', []);
        }

        if ($member->is_owner) {
            return $answer('yes', null, [['via' => 'owner', 'name' => null, 'scope' => 'tenant', 'units' => [], 'until' => null]]);
        }

        $time = fn (?string $value): ?string => $value === null ? null : Carbon::parse($value)->toIso8601ZuluString();
        $ways = $this->current(DB::table('core.role_assignments as a'))
            ->join('core.roles as r', 'r.id', '=', 'a.role_id')
            ->join('core.role_permissions as p', 'p.role_id', '=', 'a.role_id')
            ->where('a.user_id', $person->id)->where('p.permission', $permission)->orderBy('r.name')
            ->get(['r.name', 'p.scope', 'a.units', 'a.expires_at'])
            ->map(function (object $row) use ($time): array {
                /** @var object{name: string, scope: string, units: string, expires_at: ?string} $row */
                return ['via' => 'role', 'name' => $row->name, 'scope' => $row->scope, 'units' => json_decode($row->units, true), 'until' => $time($row->expires_at)];
            })->all();
        // A role held company-wide is what company-wide administration asks for.
        $wide = array_any($ways, fn (array $way): bool => $way['scope'] === 'tenant' && $way['units'] === []);

        $held = $this->grants->of(new SignedIn($person->account_id, '', false))[$permission] ?? [];

        foreach ($held as $grant) {
            if ($grant['for'] !== null) {
                $ways[] = [
                    'via' => 'delegation', 'name' => DB::table('core.users')->where('id', $grant['for'])->value('name'),
                    'scope' => $grant['scope'], 'units' => $grant['units'], 'until' => $time($grant['until']),
                ];
            }
        }

        if ($wide) {
            return $answer('yes', null, $ways);
        }

        // Administration only counts when held company-wide; records can be reached in part.
        if (str_starts_with($permission, 'core.')) {
            return $answer('no', $ways === [] ? null : 'needs_company_wide', $ways);
        }

        return $answer($ways === [] ? 'no' : 'some', null, $ways);
    }

    private function members(): Builder
    {
        return $this->identity->db()->table('memberships')->where('tenant_id', $this->identity->tenantId());
    }

    /** Assignments that have not run out. */
    private function current(Builder $assignments): Builder
    {
        return $assignments->where(fn (Builder $q) => $q->whereNull('a.expires_at')->orWhere('a.expires_at', '>', now()));
    }

    /** @return object{id: string, account_id: string, name: string, status: string} */
    private function person(string $id): object
    {
        /** @var object{id: string, account_id: string, name: string, status: string}|null $found */
        $found = Str::isUuid($id) ? DB::table('core.users')->where('id', $id)->first(['id', 'account_id', 'name', 'status']) : null;
        abort_if($found === null, 404);

        return $found;
    }

    /**
     * @param  Collection<int, mixed>  $users  rows of core.users
     * @return Collection<int, mixed>
     */
    private function describe(Collection $users): Collection
    {
        $members = $this->members()->whereIn('account_id', $users->pluck('account_id'))
            ->get(['account_id', 'login_email', 'login_phone', 'employee_code', 'is_owner'])->keyBy('account_id');
        $roles = $this->current(DB::table('core.role_assignments as a'))->join('core.roles as r', 'r.id', '=', 'a.role_id')
            ->whereIn('a.user_id', $users->pluck('id'))->orderBy('r.name')->get(['a.user_id', 'r.id', 'r.name'])->groupBy('user_id');

        return $users->map(function (object $user) use ($members, $roles): array {
            /** @var object{id: string, account_id: string, name: string, status: string} $user */
            $member = $members->get($user->account_id);

            return [
                ...(array) $user,
                'sign_in' => $member->login_email ?? $member->login_phone ?? $member->employee_code ?? null,
                'is_owner' => (bool) ($member->is_owner ?? false),
                'roles' => ($roles->get($user->id) ?? collect())->map(fn (stdClass $role): array => ['id' => $role->id, 'name' => $role->name])->values(),
            ];
        });
    }
}
