<?php

namespace App\Modules\Core\Access;

use App\Modules\Core\Identity\Identity;
use App\Modules\Core\Identity\SignedIn;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What a person holds right now, read on every request so that a change or an expiry counts at once.
 * One permission can be held several times: at different scopes, for different units, until different times. It can
 * also be lent by another person (`for` names them); what is lent is used, never given or lent onward.
 *
 * @phpstan-type Grant array{scope: string, units: list<string>, until: ?string, for: ?string}
 */
class Grants
{
    private const UNIT_SCOPES = ['department', 'branch', 'company', 'tenant'];

    public function __construct(private readonly PermissionRegistry $registry, private readonly Identity $identity) {}

    /**
     * Administration and anything sensitive is never lent.
     *
     * @param  array{sensitive?: bool}  $declared
     */
    public static function lendable(string $permission, array $declared): bool
    {
        return ! str_starts_with($permission, 'core.') && ! ($declared['sensitive'] ?? false);
    }

    /** @return array<string, list<Grant>> permission => how it is held, through roles and loans */
    public function of(SignedIn $user): array
    {
        return array_merge_recursive($this->direct($user->accountId, $user->isOwner), $this->lent($user->accountId));
    }

    /** @return array<string, list<Grant>> what the person holds in their own right */
    public function direct(string $accountId, bool $isOwner): array
    {
        // Ownership is the membership flag, not a role assignment, so it cannot be taken away here.
        if ($isOwner) {
            return array_map(fn (): array => [['scope' => 'tenant', 'units' => [], 'until' => null, 'for' => null]], $this->registry->all());
        }

        $held = [];
        $rows = DB::table('core.users')
            ->join('core.role_assignments', 'core.role_assignments.user_id', '=', 'core.users.id')
            ->join('core.role_permissions', 'core.role_permissions.role_id', '=', 'core.role_assignments.role_id')
            ->where('core.users.account_id', $accountId)->where('core.users.status', 'active')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->get(['permission', 'scope', 'units', 'expires_at']);

        foreach ($rows as $row) {
            /** @var object{permission: string, scope: string, units: string, expires_at: ?string} $row */
            /** @var list<string> $units */
            $units = json_decode($row->units, true);
            $held[$row->permission][] = ['scope' => $row->scope, 'units' => $units, 'until' => $row->expires_at, 'for' => null];
        }

        return $held;
    }

    /** @return array<string, list<Grant>> */
    private function lent(string $accountId): array
    {
        $loans = DB::table('core.delegations as d')
            ->join('core.users as me', 'me.id', '=', 'd.to_user_id')
            ->join('core.users as giver', 'giver.id', '=', 'd.from_user_id')
            ->where('me.account_id', $accountId)->where('me.status', 'active')->where('giver.status', 'active')
            ->whereNull('d.revoked_at')->where('d.starts_at', '<=', now())->where('d.ends_at', '>', now())
            ->get(['d.from_user_id', 'giver.account_id', 'd.permissions', 'd.ends_at']);

        if ($loans->isEmpty()) {
            return [];
        }

        $declared = $this->registry->all();
        $held = [];

        foreach ($loans as $loan) {
            /** @var object{from_user_id: string, account_id: string, permissions: string, ends_at: string} $loan */
            // Someone who has left, or whose company account is off, lends nothing.
            $member = $this->identity->member($loan->account_id);

            if ($member === null) {
                continue;
            }

            $theirs = $this->direct($loan->account_id, (bool) $member->is_owner);
            /** @var list<string> $permissions */
            $permissions = json_decode($loan->permissions, true);

            foreach ($permissions as $permission) {
                if (! isset($declared[$permission]) || ! self::lendable($permission, $declared[$permission])) {
                    continue;
                }

                foreach ($theirs[$permission] ?? [] as $grant) {
                    // `self` would be the lender's own records.
                    if ($grant['scope'] !== 'self') {
                        $held[$permission][] = [...$grant, 'until' => $loan->ends_at, 'for' => $loan->from_user_id];
                    }
                }
            }
        }

        return $held;
    }

    /** @param  list<Grant>  $held */
    public function companyWide(array $held): bool
    {
        return array_any($held, fn (array $grant): bool => $grant['for'] === null && $grant['scope'] === 'tenant' && $grant['units'] === []);
    }

    /**
     * Whether someone holding this may give it to another: no wider, and no longer, than they hold it.
     * Below company-wide only named units can be compared: "my branch" means a different branch for each person.
     *
     * @param  list<Grant>  $held
     * @param  list<string>  $units
     */
    public function covers(array $held, string $scope, array $units, ?Carbon $until): bool
    {
        return array_any($held, function (array $grant) use ($scope, $units, $until): bool {
            if ($grant['for'] !== null) {
                return false;
            }

            if ($grant['until'] !== null && ($until === null || $until->greaterThan(Carbon::parse($grant['until'])))) {
                return false;
            }

            if ($scope === 'self' || ($grant['scope'] === 'tenant' && $grant['units'] === [])) {
                return true;
            }

            return $grant['units'] !== [] && $units !== [] && array_diff($units, $grant['units']) === []
                && in_array($scope, self::UNIT_SCOPES, true) && in_array($grant['scope'], self::UNIT_SCOPES, true);
        });
    }
}
