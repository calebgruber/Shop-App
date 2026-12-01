<?php
/**
 * The six colour-coded core modules shown in the top navigation.
 *
 * Every module maps to a folder in /modules/<key>/ and every menu entry maps to
 * /modules/<key>/<path>/index.php (see app/lib/Router.php). Labels, colours,
 * icons and the enabled flag can be overridden at runtime from
 * Admin › Settings › Appearance, so this file is just the defaults.
 *
 * Icons are Tabler Icons names (https://tabler.io/icons) without the "ti-" prefix.
 */
defined('APP_ROOT') || exit;

return [
    'projects' => [
        'label'      => 'Projects',
        'icon'       => 'calendar-event',
        'color'      => '#066fd1',
        'permission' => 'projects.view',
        'menu'       => [
            ['label' => 'Overview',  'path' => '',          'icon' => 'layout-dashboard'],
            ['label' => 'Shows',     'path' => 'shows',     'icon' => 'confetti'],
            ['label' => 'Calendar',  'path' => 'calendar',  'icon' => 'calendar'],
            ['label' => 'Locations', 'path' => 'locations', 'icon' => 'map-pin'],
            ['label' => 'Settings',  'path' => 'settings',  'icon' => 'adjustments', 'permission' => 'projects.settings'],
        ],
    ],
    'assets' => [
        'label'      => 'Assets',
        'icon'       => 'packages',
        'color'      => '#2fb344',
        'permission' => 'assets.view',
        'menu'       => [
            ['label' => 'Overview',  'path' => '',         'icon' => 'layout-dashboard'],
            ['label' => 'Products',  'path' => 'types',    'icon' => 'category'],
            ['label' => 'Stock',     'path' => 'items',    'icon' => 'box'],
            ['label' => 'Packages',  'path' => 'groups',   'icon' => 'stack-2'],
            ['label' => 'Availability', 'path' => 'availability', 'icon' => 'calendar-stats'],
            ['label' => 'Barcodes',  'path' => 'barcodes', 'icon' => 'barcode'],
            ['label' => 'Settings',  'path' => 'settings', 'icon' => 'adjustments', 'permission' => 'assets.settings'],
        ],
    ],
    'maintenance' => [
        'label'      => 'Maintenance',
        'icon'       => 'tool',
        'color'      => '#f76707',
        'permission' => 'maintenance.view',
        'menu'       => [
            ['label' => 'Overview', 'path' => '',         'icon' => 'layout-dashboard'],
            ['label' => 'Jobs',     'path' => 'jobs',     'icon' => 'clipboard-list'],
            ['label' => 'Settings', 'path' => 'settings', 'icon' => 'adjustments', 'permission' => 'maintenance.settings'],
        ],
    ],
    'operations' => [
        'label'      => 'Operations',
        'icon'       => 'barcode',
        'color'      => '#d6336c',
        'permission' => 'operations.view',
        'menu'       => [
            ['label'=>'Prepare','path'=>'prep','icon'=>'package'],
            ['label'=>'Pick','path'=>'pick','icon'=>'list-check'],
            ['label'=>'Dispatch','path'=>'dispatch','icon'=>'truck'],
            ['label'=>'Return','path'=>'return','icon'=>'package-import'],
            ['label'=>'QC','path'=>'qc','icon'=>'checklist'],
            ['label'=>'Settings','path'=>'settings','icon'=>'settings','permission'=>'operations.manage'],
        ],
    ],
    'people' => [
        'label'=>'People', 'icon'=>'users', 'color'=>'#d6336c',
        'permission'=>'people.view', 'hidden'=>true, 'menu'=>[],
    ],
    'reports' => [
        'label'      => 'Reports',
        'icon'       => 'chart-bar',
        'color'      => '#ae3ec9',
        'permission' => 'reports.view',
        'menu'       => [
            ['label' => 'Overview', 'path' => '',        'icon' => 'layout-dashboard'],
            ['label' => 'Library',  'path' => 'library', 'icon' => 'books'],
            ['label' => 'My reports', 'path' => 'custom', 'icon' => 'adjustments'],
            ['label' => 'Documents', 'path' => 'documents', 'icon' => 'file-text'],
            ['label' => 'Templates', 'path' => 'templates', 'icon' => 'layout', 'permission' => 'reports.templates'],
        ],
    ],
    'admin' => [
        'label'      => 'Admin',
        'icon'       => 'settings',
        'color'      => '#182433',
        'permission' => 'admin.access',
        'menu'       => [
            ['label' => 'Users',     'path' => 'users',    'icon' => 'users',          'permission' => 'admin.users'],
            ['label' => 'Roles',     'path' => 'roles',    'icon' => 'shield-lock',    'permission' => 'admin.roles'],
            ['label' => 'Settings',  'path' => 'settings', 'icon' => 'adjustments',    'permission' => 'admin.settings'],
            ['label' => 'Audit log', 'path' => 'audit',    'icon' => 'history',        'permission' => 'admin.audit'],
            ['label' => 'System',    'path' => 'system',   'icon' => 'server-cog',     'permission' => 'admin.settings'],
        ],
    ],
];
