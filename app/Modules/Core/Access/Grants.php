<?php

namespace App\Modules\Core\Access;

use App\Modules\Core\Identity\SignedIn;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What a person holds right now, read on every request so that a change or an expiry counts at once.
 * One permission can be held several times: at different scopes, for different units, until different times.
 *
 * @phpstan-type Grant array{scope: string, units: list<string>, until: ?string}
 */
class Grants
{
    private const UNIT_SCOPES = ['department', 'branch', 'company', 'tenant'];

    public function __construct(private readonly PermissionRegistry $registry) {}

    /** @return array<string, list<Grant>> permission => how it is held */
    public function of(SignedIn $user): array
    {
        // Ownership is the membership flag, not a role assignment, so it cannot be taken away here.
        if ($user->isOwner) {
            return array_map(fn (): array => [['scope' => 'tenant', 'units' => [], 'until' => null]], $this->registry->all());
        }

        $held = [];
        $rows = DB::table('core.users')
            ->join('core.role_assignments', 'core.role_assignments.user_id', '=', 'core.users.id')
            ->join('core.role_permissions', 'core.role_permissions.role_id', '=', 'core.role_assignments.role_id')
            ->where('core.users.account_id', $user->accountId)->where('core.users.status', 'active')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->get(['permission', 'scope', 'units', 'expires_at']);

        foreach ($rows as $row) {
            /** @var object{permission: string, scope: string, units: string, expires_at: ?string} $row */
            /** @var list<string> $units */
            $units = json_decode($row->units, true);
            $held[$row->permission][] = ['scope' => $row->scope, 'units' => $units, 'until' => $row->expires_at];
        }

        return $held;
    }

    /** @param  list<Grant>  $held */
    public function companyWide(array $held): bool
    {
        return array_any($held, fn (array $grant): bool => $grant['scope'] === 'tenant' && $grant['units'] === []);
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
