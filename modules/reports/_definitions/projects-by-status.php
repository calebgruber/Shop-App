<?php
defined('APP_ROOT') || exit;

return [
    'title'       => 'Projects by status',
    'description' => 'How many projects are in each status for a period, with a share chart.',
    'category'    => 'Projects',
    'icon'        => 'chart-donut',
    'filters'     => [
        ['type' => 'daterange', 'name' => 'period', 'label' => 'Running between', 'default' => fn () => report_this_year()],
        ['type' => 'select', 'name' => 'type', 'label' => 'Project type', 'options' => fn () => options_lookup('project_types')],
        ['type' => 'switch', 'name' => 'archived', 'label' => 'Include archived', 'default' => false],
    ],
    'run' => function (array $f): array {
        [$from, $to] = report_range_bounds($f['period']);
        $where = 'p.deleted_at IS NULL AND (p.start_at IS NULL OR p.start_at <= :to) AND (p.end_at IS NULL OR p.end_at >= :from)';
        $params = ['from' => $from, 'to' => $to];
        if ($f['type'] !== null) {
            $where .= ' AND p.type_id = :type';
            $params['type'] = (int) $f['type'];
        }
        if (!$f['archived']) {
            $where .= ' AND p.archived = 0';
        }
        $rows = DB::all(
            "SELECT COALESCE(s.name, 'No status') AS status, COALESCE(s.color, '#868e96') AS status_color,
                    COUNT(*) AS projects, SUM(p.start_at >= NOW()) AS upcoming, SUM(p.archived) AS archived,
                    MIN(p.start_at) AS first_start, MAX(p.end_at) AS last_end
               FROM projects p LEFT JOIN project_statuses s ON s.id = p.status_id
              WHERE $where
           GROUP BY s.id, s.name, s.color, s.sort_order
           ORDER BY COALESCE(s.sort_order, 9999), status",
            $params
        );
        $total = array_sum(array_column($rows, 'projects'));
        foreach ($rows as &$r) {
            $r['share'] = $total ? $r['projects'] / $total * 100 : 0;
        }
        unset($r);
        return [
            'columns' => [
                'status'      => ['label' => 'Status', 'type' => 'badge'],
                'projects'    => ['label' => 'Projects', 'type' => 'number'],
                'upcoming'    => ['label' => 'Not started yet', 'type' => 'number'],
                'archived'    => ['label' => 'Archived', 'type' => 'number'],
                'share'       => ['label' => 'Share', 'type' => 'percent'],
                'first_start' => ['label' => 'Earliest start', 'type' => 'date'],
                'last_end'    => ['label' => 'Latest end', 'type' => 'date'],
            ],
            'rows'    => $rows,
            'totals'  => ['projects' => $total, 'upcoming' => array_sum(array_column($rows, 'upcoming')), 'archived' => array_sum(array_column($rows, 'archived'))],
            'summary' => [
                ['label' => 'Projects', 'value' => $total, 'icon' => 'calendar-event', 'color' => module_color('projects')],
                ['label' => 'Statuses used', 'value' => count($rows), 'icon' => 'tags', 'color' => '#ae3ec9'],
            ],
            'chart'   => $rows ? report_chart('donut', array_column($rows, 'status'), array_column($rows, 'projects'), ['colors' => array_column($rows, 'status_color')]) : null,
        ];
    },
];
