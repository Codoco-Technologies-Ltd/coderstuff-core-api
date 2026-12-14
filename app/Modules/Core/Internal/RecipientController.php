<?php

namespace App\Modules\Core\Internal;

use App\Modules\Core\Identity\Identity;
use App\Modules\Core\Tenancy\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PDOException;
use RuntimeException;

/**
 * What the notification service needs to tell people about something: who they are, how to reach them, and the
 * company. People who are no longer members are left out.
 */
class RecipientController
{
    /** @return array<string, mixed> */
    public function __invoke(Request $request, Tenancy $tenancy, Identity $identity): array
    {
        $input = $request->validate([
            'user_ids' => ['required', 'array', 'max:500'],
            'user_ids.*' => ['uuid'],
            'request_id' => ['nullable', 'uuid'],
        ]);
        $tenantId = (string) $request->attributes->get('tenant_id');

        try {
            $tenancy->initialize($tenantId);
        } catch (PDOException $e) {
            // A database that is down is not a company that is gone: the caller tries again.
            throw $e;
        } catch (RuntimeException) {
            // 410, not 404: a missing route must not read as "drop this event".
            abort(410);
        }

        try {
            return $this->read($identity, $tenantId, $input['user_ids'], $input['request_id'] ?? null);
        } finally {
            $tenancy->end();
        }
    }

    /**
     * @param  list<string>  $userIds
     * @return array<string, mixed>
     */
    private function read(Identity $identity, string $tenantId, array $userIds, ?string $requestId): array
    {
        $users = DB::table('core.users')->where('status', 'active')->whereIn('id', $userIds)
            ->get(['id', 'account_id', 'name', 'locale', 'timezone']);

        $members = $identity->members()->join('accounts', 'accounts.id', '=', 'memberships.account_id')
            ->whereIn('memberships.account_id', $users->pluck('account_id'))
            ->addSelect('memberships.login_email', 'memberships.login_phone', 'accounts.email', 'accounts.phone')
            ->get()->keyBy('account_id');

        $central = $identity->db();
        $company = $central->table('tenants')->where('id', $tenantId)->sole(['name', 'locale', 'timezone', 'database_name']);
        $host = $central->table('domains')->where('tenant_id', $tenantId)->whereNotNull('verified_at')
            ->orderByDesc('is_primary')->value('host');

        return [
            'database' => $company->database_name,
            'company' => [
                'name' => $company->name, 'locale' => $company->locale, 'timezone' => $company->timezone,
                'url' => is_string($host) ? str_replace('{host}', $host, (string) config('identity.link_base')) : null,
            ],
            'users' => $users->filter(fn (object $user): bool => $members->has($user->account_id))->map(function (object $user) use ($members): array {
                $member = $members[$user->account_id];

                return [
                    'id' => $user->id, 'name' => $user->name, 'locale' => $user->locale, 'timezone' => $user->timezone,
                    'email' => $member->login_email ?? $member->email, 'phone' => $member->login_phone ?? $member->phone,
                ];
            })->values()->all(),
            'request' => $requestId === null
                ? null
                : DB::table('core.approval_requests')->where('id', $requestId)->first(['title', 'status']),
        ];
    }
}
