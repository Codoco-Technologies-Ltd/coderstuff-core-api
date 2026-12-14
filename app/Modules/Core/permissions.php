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
    // HR places people in these, so reads them.
    'core.organisation.view' => ['description' => 'See companies, branches and departments', 'roles' => $admin + ['hr' => 'tenant']],
    'core.organisation.create' => ['description' => 'Add companies, branches and departments', 'roles' => $admin],
    'core.organisation.update' => ['description' => 'Change companies, branches and departments', 'roles' => $admin],
    'core.organisation.delete' => ['description' => 'Remove companies, branches and departments', 'roles' => $admin],
    'core.form.create' => ['description' => 'Add forms and custom fields', 'roles' => $admin],
    'core.form.update' => ['description' => 'Change forms and custom fields', 'roles' => $admin],
    'core.form.delete' => ['description' => 'Remove forms and custom fields', 'roles' => $admin],
    'core.submission.view' => ['description' => 'Read filled-in forms and their files', 'roles' => $admin + ['hr' => 'tenant']],
    'core.pipeline.view' => ['description' => 'See approval pipelines and test where a request goes', 'roles' => $admin + ['hr' => 'tenant']],
    'core.pipeline.create' => ['description' => 'Add approval pipelines', 'roles' => $admin],
    'core.pipeline.update' => ['description' => 'Change approval pipelines', 'roles' => $admin],
    'core.pipeline.delete' => ['description' => 'Remove approval pipelines', 'roles' => $admin],
    'core.approval.view' => ['description' => "See everyone's approval requests", 'roles' => $admin],
    'core.approval.cancel' => ['description' => "Cancel another person's approval request", 'roles' => $admin],
    'core.settings.update' => ['description' => 'Change language, time zone, currency and calendar settings', 'roles' => $admin],
    // Anyone lends and ends their own; these cover everyone's.
    'core.delegation.view' => ['description' => 'See who is acting for whom', 'roles' => $admin],
    'core.delegation.delete' => ['description' => "End another person's delegation", 'roles' => $admin],
];
