<?php

namespace App\Modules\Core\Access;

/**
 * Who and what a data scope means for a person. There is no organisation chart yet, so these scopes reach nothing;
 * HR and company structure replace this.
 */
class Organisation
{
    /**
     * @param  'reports'|'team'|'department'|'branch'|'company'  $scope
     * @return array{person_ids?: list<string>, department_ids?: list<string>, branch_ids?: list<string>, company_ids?: list<string>}
     */
    public function reach(string $scope, string $userId): array
    {
        return [];
    }
}
