<?php

// Stands for a later module, so that the built-in roles differ from each other in tests.
return [
    'hrm.employee.view' => ['description' => 'See employees', 'roles' => ['hr' => 'tenant', 'manager' => 'reports', 'employee' => 'self']],
    'hrm.employee.view_salary' => ['description' => 'See salaries', 'sensitive' => true, 'roles' => ['payroll' => 'tenant']],
];
