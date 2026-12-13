<?php

namespace App\Modules\Core\Access;

use App\Modules\Core\Identity\SignedIn;

/**
 * Sensitive fields. A module names its groups, and each group has the permissions `{resource}.view_{group}` and
 * `{resource}.update_{group}`. Run inside the company.
 *
 * Hiding a value in a response does not stop a list from being filtered or sorted by it: leave such fields out of
 * filters, sorting and exports for those who may not see them.
 *
 * Groups are written as group => field => what an outsider gets.
 *
 * @phpstan-type Groups array<string, array<string, 'hide'|'mask'>>
 */
class Fields
{
    /** What the rules of these permissions may read. Nothing else about a record is sent to the policy engine. */
    private const ATTRIBUTES = ['person_id', 'department_id', 'branch_id', 'company_id', 'status', 'prepared_by'];

    public function __construct(private readonly Policy $policy) {}

    /**
     * @param  Groups  $groups
     * @param  list<array<string, mixed>>  $records  each with its id
     * @return list<array<string, mixed>>
     */
    public function mask(SignedIn $user, string $resource, array $groups, array $records): array
    {
        $attributes = [];

        foreach ($records as $record) {
            $attributes[(string) $record['id']] = array_intersect_key($record, array_flip(self::ATTRIBUTES));
        }

        foreach ($groups as $group => $fields) {
            $visible = array_flip($this->policy->allowed($user, "{$resource}.view_{$group}", $attributes));

            foreach ($records as $i => $record) {
                if (isset($visible[(string) $record['id']])) {
                    continue;
                }

                foreach ($fields as $field => $how) {
                    if ($how === 'hide') {
                        unset($records[$i][$field]);
                    } elseif (isset($record[$field])) {
                        $value = (string) $record[$field];
                        // The last four tell two apart; a short value would be given away by them.
                        $records[$i][$field] = '••••'.(mb_strlen($value) > 4 ? mb_substr($value, -4) : '');
                    }
                }
            }
        }

        return $records;
    }

    /**
     * The fields among the changes that this person may not write to this record.
     *
     * @param  Groups  $groups
     * @param  array<string, mixed>  $record  as it is, or as it is about to be created
     * @param  array<string, mixed>  $changes
     * @return list<string>
     */
    public function locked(SignedIn $user, string $resource, array $groups, array $record, array $changes): array
    {
        $locked = [];

        foreach ($groups as $group => $fields) {
            $touched = array_keys(array_intersect_key($changes, $fields));

            if ($touched !== [] && ! $this->policy->allows($user, "{$resource}.update_{$group}", array_intersect_key($record, array_flip(self::ATTRIBUTES)))) {
                $locked = [...$locked, ...$touched];
            }
        }

        return $locked;
    }
}
