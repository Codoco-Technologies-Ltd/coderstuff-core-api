<?php

// Permissions of the test-only policies in policies/.
$permissions = array_fill_keys(
    ['hrm.leave_request.view', 'hrm.leave_request.create', 'hrm.leave_request.update', 'hrm.leave_request.approve', 'test.thing.view', 'test.thing.approve', 'test.thing.export', 'test.thing.delete', 'test.thing.update', 'test.thing.publish', 'test.thing.cancel'],
    ['description' => 'Test', 'roles' => []],
);
$sensitive = ['description' => 'Test', 'sensitive' => true, 'roles' => []];

return [...$permissions, 'test.thing.view_salary' => $sensitive, 'test.thing.update_salary' => $sensitive];
