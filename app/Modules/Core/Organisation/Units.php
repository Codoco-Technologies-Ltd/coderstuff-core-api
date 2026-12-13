<?php

namespace App\Modules\Core\Organisation;

/** The kinds of unit, by the name a role assignment uses for one and the table that holds them. */
final class Units
{
    public const TABLES = ['company' => 'core.companies', 'branch' => 'core.branches', 'department' => 'core.departments'];
}
