<?php

namespace App\Modules\Core\Access\Http;

use App\Modules\Core\Access\Grants;
use App\Modules\Core\Access\PermissionRegistry;
use App\Modules\Core\Approvals\Approvals;
use App\Modules\Core\Identity\Http\Problem;
use App\Modules\Core\Identity\SignedIn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A person lends some of what they hold to another, for a while. */
class DelegationController
{
    use ChangesAccess;

    private const MAX_DAYS = 90;

    public function __construct(private readonly Grants $grants, private readonly PermissionRegistry $registry) {}

    /** Your own, given and received; `all=1` shows the company's, to those who may see them. */
    public function index(Request $request): JsonResponse
    {
        $all = $request->boolean('all');
        abort_if($all && ! $this->may('core.delegation.view'), Problem::response(403, 'forbidden', 'forbidden'));
        $me = $this->me();

        return new JsonResponse(DB::table('core.delegations as d')
            ->join('core.users as f', 'f.id', '=', 'd.from_user_id')
            ->join('core.users as t', 't.id', '=', 'd.to_user_id')
            ->when(! $all, fn ($query) => $query->where(fn ($mine) => $mine->where('d.from_user_id', $me)->orWhere('d.to_user_id', $me)))
            ->orderByDesc('d.created_at')->orderBy('d.id')
            ->select(['d.id', 'd.from_user_id', 'f.name as from', 'd.to_user_id', 't.name as to', 'd.permissions', 'd.starts_at', 'd.ends_at', 'd.reason', 'd.revoked_at'])
            ->paginate(50)
            ->through(function (object $row): array {
                /** @var object{permissions: string, starts_at: string, ends_at: string, revoked_at: ?string} $row */
                $time = fn (?string $value): ?string => $value === null ? null : Carbon::parse($value)->toIso8601ZuluString();

                return [
                    ...(array) $row,
                    'permissions' => json_decode($row->permissions),
                    'starts_at' => $time($row->starts_at), 'ends_at' => $time($row->ends_at), 'revoked_at' => $time($row->revoked_at),
                ];
            }));
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'to_user_id' => ['required', 'uuid'],
            'permissions' => ['required', 'array', 'max:100'],
            'permissions.*' => ['required', 'string', 'distinct'],
            'starts_at' => ['nullable', 'date', 'after_or_equal:-1 minute'],
            'ends_at' => ['required', 'date', 'after:now', 'after:starts_at'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        /** @var list<string> $permissions */
        $permissions = array_values($input['permissions']);
        $starts = isset($input['starts_at']) ? Carbon::parse($input['starts_at'])->utc() : now();
        $ends = Carbon::parse($input['ends_at'])->utc();

        if ($ends->greaterThan($starts->copy()->addDays(self::MAX_DAYS))) {
            throw ValidationException::withMessages(['ends_at' => __('identity.too_long', ['days' => self::MAX_DAYS])]);
        }

        return DB::transaction(function () use ($input, $permissions, $starts, $ends): JsonResponse {
            $me = $this->me();

            if ($input['to_user_id'] === $me || ! DB::table('core.users')->where('id', $input['to_user_id'])->where('status', 'active')->exists()) {
                throw ValidationException::withMessages(['to_user_id' => __('identity.no_such_user')]);
            }

            $user = SignedIn::current();
            $held = $this->grants->direct($user->accountId, $user->isOwner);
            $declared = $this->registry->all();

            // Answering approval requests comes from being asked, not from a permission, so anyone may lend it.
            foreach (array_diff($permissions, [Approvals::DELEGATION]) as $permission) {
                // Only what is held directly, about others, and may be lent at all.
                $lendable = isset($declared[$permission]) && Grants::lendable($permission, $declared[$permission])
                    && array_any($held[$permission] ?? [], fn (array $grant): bool => $grant['scope'] !== 'self');
                abort_unless($lendable, Problem::response(403, 'cannot_lend', 'cannot_lend'));
            }

            $row = [
                'from_user_id' => $me, 'to_user_id' => $input['to_user_id'], 'permissions' => json_encode($permissions),
                'starts_at' => $starts->toIso8601String(), 'ends_at' => $ends->toIso8601String(), 'reason' => $input['reason'],
            ];
            $id = (string) DB::table('core.delegations')->insertGetId($row);
            $this->audit('delegation.created', $id, after: $row);

            return new JsonResponse(['id' => $id], 201);
        });
    }

    /** Ended by whoever lent or borrowed it, or by an administrator. The record stays. */
    public function destroy(string $delegation): Response
    {
        return DB::transaction(function () use ($delegation): Response {
            /** @var object{from_user_id: string, to_user_id: string, revoked_at: ?string} $found */
            $found = $this->find('core.delegations', $delegation);
            $mine = in_array($this->me(), [$found->from_user_id, $found->to_user_id], true);
            abort_unless($mine || $this->may('core.delegation.delete'), Problem::response(403, 'forbidden', 'forbidden'));

            if ($found->revoked_at === null) {
                DB::table('core.delegations')->where('id', $delegation)->update(['revoked_at' => now()]);
                $this->audit('delegation.revoked', $delegation, (array) $found);
            }

            return response()->noContent();
        });
    }

    private function me(): string
    {
        $id = DB::table('core.users')->where('account_id', SignedIn::current()->accountId)->where('status', 'active')->value('id');
        abort_unless(is_string($id), Problem::response(403, 'forbidden', 'forbidden'));

        return $id;
    }

    private function may(string $permission): bool
    {
        return $this->grants->companyWide($this->grants->of(SignedIn::current())[$permission] ?? []);
    }
}
