<?php
defined('APP_ROOT') || exit;

return [
    'title'       => 'Maintenance jobs summary',
    'description' => 'Open, overdue and closed jobs grouped by status or by assignee.',
    'category'    => 'Maintenance',
    'icon'        => 'tool',
    'filters'     => [
        ['type' => 'select', 'name' => 'group', 'label' => 'Group by', 'options' => ['status' => 'Status', 'assignee' => 'Assignee', 'priority' => 'Priority'], 'default' => 'status', 'empty' => null],
        ['type' => 'daterange', 'name' => 'created', 'label' => 'Reported between', 'hint' => 'Leave empty for all time'],
    ],
    'run' => function (array $f): array {
        [$from, $to] = report_range_bounds($f['created']);
        $group = $f['group'] ?? 'status';
        [$key, $label, $color] = match ($group) {
            'assignee' => ['u.id', "COALESCE(NULLIF(TRIM(CONCAT(u.first_name, ' ', u.last_name)), ''), 'Unassigned')", "COALESCE(u.color, '#868e96')"],
            'priority' => ['j.priority', "CONCAT('Priority ', j.priority)", "CASE WHEN j.priority <= 3 THEN '#d63939' WHEN j.priority <= 6 THEN '#f59f00' ELSE '#2fb344' END"],
            default    => ['s.id', "COALESCE(s.name, 'No status')", "COALESCE(s.color, '#868e96')"],
        };
        $rows = DB::all(
            "SELECT $label AS grp, MIN($color) AS grp_color,
                    SUM(COALESCE(s.is_closed, 0) = 0) AS open,
                    SUM(COALESCE(s.is_closed, 0) = 0 AND j.due_at IS NOT NULL AND j.due_at < NOW()) AS overdue,
                    SUM(COALESCE(s.is_closed, 0) = 1) AS closed,
                    SUM(j.block_assets = 1 AND COALESCE(s.is_closed, 0) = 0) AS blocking,
                    COUNT(*) AS total, MIN(CASE WHEN COALESCE(s.is_closed, 0) = 0 THEN j.due_at END) AS next_due
               FROM maintenance_jobs j
          LEFT JOIN maintenance_statuses s ON s.id = j.status_id
          LEFT JOIN users u ON u.id = j.assigned_to
              WHERE j.deleted_at IS NULL AND j.created_at BETWEEN :from AND :to
           GROUP BY $key, grp
           ORDER BY overdue DESC, open DESC, grp",
            ['from' => $from, 'to' => $to]
        );
        foreach ($rows as &$r) {
            $r['closed_pct'] = $r['total'] ? $r['closed'] / $r['total'] * 100 : 0;
        }
        unset($r);
        $sum = fn ($k) => array_sum(array_column($rows, $k));
        $groupLabel = ['status' => 'Status', 'assignee' => 'Assignee', 'priority' => 'Priority'][$group];
        return [
            'columns' => [
                'grp'        => ['label' => $groupLabel, 'type' => 'badge'],
                'open'       => ['label' => 'Open', 'type' => 'number'],
                'overdue'    => ['label' => 'Overdue', 'type' => 'number'],
                'blocking'   => ['label' => 'Blocking assets', 'type' => 'number'],
                'closed'     => ['label' => 'Closed', 'type' => 'number'],
                'total'      => ['label' => 'Total', 'type' => 'number'],
                'closed_pct' => ['label' => 'Closed %', 'type' => 'percent', 'color' => '#2fb344'],
                'next_due'   => ['label' => 'Next due', 'type' => 'datetime'],
            ],
            'rows'    => $rows,
            'totals'  => ['open' => $sum('open'), 'overdue' => $sum('overdue'), 'blocking' => $sum('blocking'), 'closed' => $sum('closed'), 'total' => $sum('total')],
            'summary' => [
                ['label' => 'Open jobs', 'value' => $sum('open'), 'icon' => 'tool', 'color' => module_color('maintenance')],
                ['label' => 'Overdue', 'value' => $sum('overdue'), 'icon' => 'alarm', 'color' => '#d63939'],
                ['label' => 'Closed', 'value' => $sum('closed'), 'icon' => 'circle-check', 'color' => '#2fb344'],
            ],
            'chart'   => $rows ? report_chart('bar', array_column($rows, 'grp'), [
                ['name' => 'Open', 'data' => array_map('intval', array_column($rows, 'open'))],
                ['name' => 'Overdue', 'data' => array_map('intval', array_column($rows, 'overdue'))],
                ['name' => 'Closed', 'data' => array_map('intval', array_column($rows, 'closed'))],
            ], ['colors' => ['#f76707', '#d63939', '#2fb344']]) : null,
        ];
    },
];
