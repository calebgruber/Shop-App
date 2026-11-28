<?php
/**
 * Every permission key the application checks, grouped by module. Roles are
 * granted a subset of these from Admin › Roles. "*" grants everything.
 * Add new keys here and they automatically appear in the role editor.
 */
defined('APP_ROOT') || exit;

return [
    'projects' => [
        'projects.view'     => 'View projects, calendar and vacancies',
        'projects.create'   => 'Create projects',
        'projects.edit'     => 'Edit projects (details, status, notes)',
        'projects.delete'   => 'Delete / archive projects',
        'projects.assets'   => 'Add and remove assets on projects',
        'projects.crew'     => 'Manage crew and vacancies',
        'projects.finance'  => 'View finance and record payments',
        'projects.settings' => 'Manage project types and statuses',
        'clients.manage'    => 'Create and edit clients',
        'locations.manage'  => 'Create and edit locations',
    ],
    'assets' => [
        'assets.view'     => 'View assets and catalogue',
        'assets.create'   => 'Create asset types and assets',
        'assets.edit'     => 'Edit asset types and assets',
        'assets.delete'   => 'Delete / archive assets',
        'assets.settings' => 'Manage categories, manufacturers and assignment statuses',
    ],
    'maintenance' => [
        'maintenance.view'     => 'View maintenance jobs',
        'maintenance.create'   => 'Report new maintenance jobs',
        'maintenance.edit'     => 'Edit jobs, change status and assignee',
        'maintenance.delete'   => 'Delete maintenance jobs',
        'maintenance.settings' => 'Manage maintenance statuses',
    ],
    'people' => [
        'people.view'     => 'View the people directory',
        'training.manage' => 'Manage training modules, certifications and positions',
        'cms.view'        => 'Read wiki pages',
        'cms.edit'        => 'Create and edit wiki pages',
    ],
    'reports' => [
        'reports.view'   => 'Run reports',
        'reports.export' => 'Export reports to CSV',
    ],
    'admin' => [
        'admin.access'   => 'Access the Admin module',
        'admin.users'    => 'Manage users',
        'admin.roles'    => 'Manage roles and permissions',
        'admin.settings' => 'Manage business settings and appearance',
        'admin.audit'    => 'View the audit log',
    ],
];
