<?php

// module.resource.action => what it allows and which built-in roles start with it, at which scope.
// The owner holds every permission, and the auditor every view and export, without being listed.
$admin = ['admin' => 'tenant'];

return [
    'core.role.view' => ['description' => 'See roles and what they allow', 'roles' => $admin],
    'core.role.create' => ['description' => 'Add roles', 'roles' => $admin],
    'core.role.update' => ['description' => 'Change roles the company added', 'roles' => $admin],
    'core.role.delete' => ['description' => 'Remove roles the company added', 'roles' => $admin],
    'core.assignment.view' => ['description' => 'See who holds which role', 'roles' => $admin],
    'core.assignment.create' => ['description' => 'Give people roles', 'roles' => $admin],
    'core.assignment.delete' => ['description' => 'Take roles away', 'roles' => $admin],
    'core.audit.view' => ['description' => 'Read the audit log', 'roles' => $admin],
    // Anyone lends and ends their own; these cover everyone's.
    'core.delegation.view' => ['description' => 'See who is acting for whom', 'roles' => $admin],
    'core.delegation.delete' => ['description' => "End another person's delegation", 'roles' => $admin],
];
