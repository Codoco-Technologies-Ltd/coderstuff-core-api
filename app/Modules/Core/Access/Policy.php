<?php

namespace App\Modules\Core\Access;

use App\Modules\Core\Identity\SignedIn;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * May this person do this, to this record or to which records. Cerbos decides; the roles and scopes in the company's
 * database say how far the person reaches. Run inside the company. If Cerbos cannot answer, an exception is thrown.
 *
 * A record is its attributes: person_id, department_id, branch_id, company_id, and what its rules read, such as status.
 * A missing fact and a null one are the same, here and in the list filter.
 */
class Policy
{
    public function __construct(private readonly Grants $grants, private readonly Organisation $organisation) {}

    /** @param  array<string, mixed>  $record  for a new record, what is about to be created */
    public function allows(SignedIn $user, string $permission, array $record, string $id = 'new'): bool
    {
        return $this->allowed($user, $permission, [$id => $record]) !== [];
    }

    /**
     * Which of these records the person may do this to, asked in one go.
     *
     * @param  array<array<string, mixed>>  $records  id => record
     * @return list<string> the allowed ids
     */
    public function allowed(SignedIn $user, string $permission, array $records): array
    {
        [$kind, $action] = $this->split($permission);
        $principal = $records === [] ? null : $this->principal($user, $permission, $action);

        if ($principal === null) {
            return [];
        }

        $allowed = [];

        // Cerbos takes 50 resources in one request.
        foreach (array_chunk($records, 50, true) as $chunk) {
            $resources = [];

            foreach ($chunk as $id => $record) {
                $resources[] = ['actions' => [$action], 'resource' => [
                    'kind' => $kind, 'id' => (string) $id, 'attr' => (object) array_filter($record, fn (mixed $value): bool => $value !== null),
                ]];
            }

            /** @var list<array{resource: array{id: string}, actions: array<string, string>}> $results */
            $results = $this->ask('check/resources', ['principal' => $principal, 'resources' => $resources])['results'] ?? [];

            foreach ($results as $result) {
                if (($result['actions'][$action] ?? null) === 'EFFECT_ALLOW') {
                    $allowed[] = $result['resource']['id'];
                }
            }
        }

        return $allowed;
    }

    /**
     * An edit is checked as the record is and as it would become, so it cannot move a record out of reach.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function allowsChange(SignedIn $user, string $permission, string $id, array $before, array $after): bool
    {
        return $this->allows($user, $permission, $before, $id) && $this->allows($user, $permission, $after, $id);
    }

    /**
     * Narrows a list, export or report to the records a single check would allow.
     * Group your own OR conditions in a closure: an OR beside this filter would let rows past it.
     *
     * @param  array<string, string>  $columns  record attribute => column
     */
    public function filter(SignedIn $user, string $permission, Builder $query, array $columns): Builder
    {
        foreach ($query->wheres as $where) {
            if (str_starts_with((string) $where['boolean'], 'or')) {
                throw new RuntimeException('Group OR conditions before applying the permission filter.');
            }
        }

        [$kind, $action] = $this->split($permission);
        $principal = $this->principal($user, $permission, $action);

        if ($principal === null) {
            return $query->whereRaw('false');
        }

        $filter = $this->ask('plan/resources', ['action' => $action, 'principal' => $principal, 'resource' => ['kind' => $kind]])['filter'] ?? [];
        QueryPlan::apply($query, $filter, $columns);

        return $query;
    }

    /** @return array{string, string} "hrm.leave_request.approve" is the action "approve" on "hrm.leave_request" */
    private function split(string $permission): array
    {
        return [Str::beforeLast($permission, '.'), Str::afterLast($permission, '.')];
    }

    /** @return array<string, mixed>|null null for someone who is not an active user of this company */
    private function principal(SignedIn $user, string $permission, string $action): ?array
    {
        $userId = DB::table('core.users')->where('account_id', $user->accountId)->where('status', 'active')->value('id');

        if (! is_string($userId)) {
            return null;
        }

        $all = false;
        // The person and whoever they act for: nobody approves what is theirs, or their lender's.
        $own = [$userId];
        $reach = ['person_ids' => [], 'department_ids' => [], 'branch_ids' => [], 'company_ids' => []];

        foreach ($this->grants->of($user)[$permission] ?? [] as $grant) {
            $scope = $grant['scope'];
            // A lent permission reaches what it reaches for the lender.
            $holder = $grant['for'] ?? $userId;
            $own[] = $holder;

            // Named units stand in for the person's own at department level and wider, whichever level it is.
            if ($grant['units'] !== [] && in_array($scope, ['department', 'branch', 'company', 'tenant'], true)) {
                foreach ($grant['units'] as $unit) {
                    [$type, $id] = explode(':', $unit, 2);
                    $reach["{$type}_ids"][] = $id;
                }
            } elseif ($scope === 'tenant') {
                $all = true;
            } elseif ($scope === 'self') {
                $reach['person_ids'][] = $userId;
            } else {
                /** @var 'reports'|'team'|'department'|'branch'|'company' $scope */
                $reach = array_merge_recursive($reach, $this->organisation->reach($scope, $holder));
            }
        }

        return [
            'id' => $userId,
            'roles' => ['member'],
            'attr' => [
                'action' => $action,
                // Employee ids join these with HR.
                'own_ids' => array_values(array_unique($own)),
                'reach' => ['all' => $all, ...array_map(fn (array $ids): array => array_values(array_unique($ids)), $reach)],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function ask(string $endpoint, array $body): array
    {
        $answer = Http::connectTimeout(1)->timeout(3)
            ->post(config('access.cerbos_url')."/api/{$endpoint}", ['requestId' => (string) Str::uuid(), ...$body])
            ->throw()->json();

        return is_array($answer) ? $answer : throw new RuntimeException('The policy engine gave no answer.');
    }
}
