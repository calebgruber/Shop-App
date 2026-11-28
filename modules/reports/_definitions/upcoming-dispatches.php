<?php
defined('APP_ROOT') || exit;

return [
    'title'       => 'Upcoming dispatches',
    'description' => 'Projects due to be delivered, with asset counts and return dates.',
    'category'    => 'Projects',
    'icon'        => 'truck-delivery',
    'filters'     => [
        ['type' => 'daterange', 'name' => 'period', 'label' => 'Delivery between', 'default' => fn () => ['from' => date('Y-m-d'), 'to' => date('Y-m-d', strtotime('+14 days'))]],
        ['type' => 'select', 'name' => 'manager', 'label' => 'Project manager', 'options' => fn () => options_users(false)],
        ['type' => 'switch', 'name' => 'cancelled', 'label' => 'Include cancelled'],
    ],
    'run' => function (array $f): array {
        [$from, $to] = report_range_bounds($f['period']);
        $params = ['from' => $from, 'to' => $to];
        $where = 'p.deleted_at IS NULL AND p.deliver_at BETWEEN :from AND :to';
        if ($f['manager'] !== null) {
            $where .= ' AND p.manager_id = :mgr';
            $params['mgr'] = (int) $f['manager'];
        }
        if (!$f['cancelled']) {
            $where .= ' AND COALESCE(s.is_cancelled, 0) = 0';
        }
        $rows = DB::all(
            "SELECT p.id, p.name AS project, p.deliver_at, p.return_at, p.start_at, c.name AS client, l.name AS location,
                    s.name AS status, s.color AS status_color, CONCAT(u.first_name, ' ', u.last_name) AS manager,
                    (SELECT COUNT(*) FROM project_assets pa WHERE pa.project_id = p.id) AS assets,
                    (SELECT COALESCE(SUM(COALESCE(a.mass_kg, t.mass_kg)), 0) FROM project_assets pa JOIN assets a ON a.id = pa.asset_id
                       JOIN asset_types t ON t.id = a.asset_type_id WHERE pa.project_id = p.id) AS mass
               FROM projects p
          LEFT JOIN clients c ON c.id = p.client_id
          LEFT JOIN locations l ON l.id = p.location_id
          LEFT JOIN project_statuses s ON s.id = p.status_id
          LEFT JOIN users u ON u.id = p.manager_id
              WHERE $where ORDER BY p.deliver_at LIMIT 1000",
            $params
        );
        foreach ($rows as &$r) {
            $r['project_url'] = url('projects/shows/' . $r['id']);
        }
        unset($r);
        $soon = count(array_filter($rows, fn ($r) => strtotime($r['deliver_at']) < strtotime('+3 days')));
        return [
            'columns' => [
                'deliver_at' => ['label' => 'Deliver', 'type' => 'datetime'],
                'project'    => ['label' => 'Project', 'type' => 'link'],
                'client'     => ['label' => 'Client'],
                'location'   => ['label' => 'Location'],
                'status'     => ['label' => 'Status', 'type' => 'badge'],
                'manager'    => ['label' => 'Manager'],
                'assets'     => ['label' => 'Assets', 'type' => 'number'],
                'mass'       => ['label' => 'Mass (kg)', 'type' => 'number', 'decimals' => 1],
                'return_at'  => ['label' => 'Return', 'type' => 'datetime'],
            ],
            'rows'    => $rows,
            'totals'  => ['assets' => array_sum(array_column($rows, 'assets')), 'mass' => array_sum(array_column($rows, 'mass'))],
            'summary' => [
                ['label' => 'Dispatches', 'value' => count($rows), 'icon' => 'truck-delivery', 'color' => module_color('projects')],
                ['label' => 'Within 3 days', 'value' => $soon, 'icon' => 'clock-exclamation', 'color' => '#f76707'],
                ['label' => 'Assets going out', 'value' => array_sum(array_column($rows, 'assets')), 'icon' => 'packages', 'color' => module_color('assets')],
            ],
        ];
    },
];
