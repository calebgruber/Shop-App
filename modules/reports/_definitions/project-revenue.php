<?php
defined('APP_ROOT') || exit;

return [
    'title'       => 'Project revenue',
    'description' => 'Hire, sales and costs against payments received for each project in a period.',
    'category'    => 'Finance',
    'icon'        => 'report-money',
    'permission'  => 'projects.finance',
    'filters'     => [
        ['type' => 'daterange', 'name' => 'period', 'label' => 'Projects starting', 'default' => fn () => report_this_month()],
        ['type' => 'select', 'name' => 'client', 'label' => 'Client', 'options' => fn () => DB::pairs('SELECT id, name FROM clients ORDER BY name')],
        ['type' => 'multiselect', 'name' => 'status', 'label' => 'Statuses', 'options' => fn () => options_lookup('project_statuses')],
        ['type' => 'switch', 'name' => 'outstanding', 'label' => 'Only with balance outstanding'],
    ],
    'run' => function (array $f): array {
        [$from, $to] = report_range_bounds($f['period']);
        $params = ['from' => $from, 'to' => $to];
        $where = 'p.deleted_at IS NULL AND p.start_at BETWEEN :from AND :to';
        if ($f['client'] !== null) {
            $where .= ' AND p.client_id = :client';
            $params['client'] = (int) $f['client'];
        }
        if ($f['status']) {
            $where .= ' AND p.status_id IN (' . report_in('st', $f['status'], $params) . ')';
        }
        $projects = DB::all(
            "SELECT p.id, p.name, p.start_at, p.end_at, c.name AS client, s.name AS status, s.color AS status_color
               FROM projects p LEFT JOIN clients c ON c.id = p.client_id LEFT JOIN project_statuses s ON s.id = p.status_id
              WHERE $where ORDER BY p.start_at, p.name LIMIT 2000",
            $params
        );
        $rows = [];
        $tot = ['hire' => 0, 'sales' => 0, 'costs' => 0, 'total' => 0, 'received' => 0, 'outstanding' => 0];
        foreach ($projects as $p) {
            $fin = project_finance($p);
            if ($f['outstanding'] && $fin['outstanding'] <= 0) {
                continue;
            }
            $row = [
                'project' => $p['name'], 'project_url' => url('projects/shows/' . $p['id']),
                'client' => $p['client'], 'status' => $p['status'], 'status_color' => $p['status_color'],
                'start_at' => $p['start_at'], 'hire' => $fin['hire'], 'sales' => $fin['sales'],
                'costs' => $fin['subhire'] + $fin['staff'], 'total' => $fin['total'],
                'received' => $fin['received'], 'outstanding' => $fin['outstanding'],
            ];
            foreach ($tot as $k => $_) {
                $tot[$k] += $row[$k];
            }
            $rows[] = $row;
        }
        $top = $rows;
        usort($top, fn ($a, $b) => $b['total'] <=> $a['total']);
        $top = array_slice($top, 0, 10);
        return [
            'columns' => [
                'project'     => ['label' => 'Project', 'type' => 'link'],
                'client'      => ['label' => 'Client'],
                'status'      => ['label' => 'Status', 'type' => 'badge'],
                'start_at'    => ['label' => 'Start', 'type' => 'date'],
                'hire'        => ['label' => 'Hire', 'type' => 'money'],
                'sales'       => ['label' => 'Sales', 'type' => 'money'],
                'costs'       => ['label' => 'Sub-hire + staff', 'type' => 'money'],
                'total'       => ['label' => 'Total', 'type' => 'money'],
                'received'    => ['label' => 'Received', 'type' => 'money'],
                'outstanding' => ['label' => 'Outstanding', 'type' => 'money'],
            ],
            'rows'    => $rows,
            'totals'  => $tot,
            'summary' => [
                ['label' => 'Projects', 'value' => count($rows), 'icon' => 'calendar-event', 'color' => module_color('projects')],
                ['label' => 'Total value', 'value' => money($tot['total']), 'icon' => 'coin', 'color' => '#0ca678'],
                ['label' => 'Received', 'value' => money($tot['received']), 'icon' => 'cash', 'color' => '#2fb344'],
                ['label' => 'Outstanding', 'value' => money($tot['outstanding']), 'icon' => 'alert-triangle', 'color' => '#d63939'],
            ],
            'chart'   => $top ? report_chart('bar', array_column($top, 'project'), [
                ['name' => 'Total', 'data' => array_column($top, 'total')],
                ['name' => 'Received', 'data' => array_column($top, 'received')],
            ], ['colors' => ['#0ca678', '#066fd1'], 'plotOptions' => ['bar' => ['horizontal' => true]], 'dataLabels' => ['enabled' => false]]) : null,
            'note'    => 'Totals include hire, sales, sub-hire and staff charges, as on each project\'s finance tab.',
        ];
    },
];
