<?php
defined('APP_ROOT') || exit;

return [
    'title'       => 'Crew hours & assignments',
    'description' => 'Crew roles, projects and scheduled hours per person in a period.',
    'category'    => 'People',
    'icon'        => 'users-group',
    'filters'     => [
        ['type' => 'daterange', 'name' => 'period', 'label' => 'Projects running', 'default' => fn () => report_this_month()],
        ['type' => 'multiselect', 'name' => 'users', 'label' => 'People', 'options' => fn () => options_users(false)],
        ['type' => 'switch', 'name' => 'external', 'label' => 'Include external crew', 'default' => true],
    ],
    'run' => function (array $f): array {
        [$from, $to] = report_range_bounds($f['period']);
        $params = ['f1' => $from, 't1' => $to, 'f2' => $from, 't2' => $to];
        $where = 'p.deleted_at IS NULL AND COALESCE(s.is_cancelled, 0) = 0 AND p.start_at IS NOT NULL AND p.end_at IS NOT NULL AND p.start_at <= :t2 AND p.end_at >= :f2';
        if ($f['users']) {
            $where .= ' AND pc.user_id IN (' . report_in('u', $f['users'], $params) . ')';
        }
        if (!$f['external']) {
            $where .= ' AND pc.user_id IS NOT NULL';
        }
        $rows = DB::all(
            "SELECT pc.user_id, COALESCE(NULLIF(TRIM(CONCAT(u.first_name, ' ', u.last_name)), ''), CONCAT(pc.external_name, ' (external)')) AS person,
                    MIN(u.job_title) AS job_title, COUNT(*) AS assignments, COUNT(DISTINCT p.id) AS projects,
                    GROUP_CONCAT(DISTINCT pc.role_name ORDER BY pc.role_name SEPARATOR ', ') AS roles,
                    SUM(TIMESTAMPDIFF(MINUTE, GREATEST(p.start_at, :f1), LEAST(p.end_at, :t1))) / 60 AS hours,
                    MIN(p.start_at) AS first_start, MAX(p.end_at) AS last_end
               FROM project_crew pc
               JOIN projects p ON p.id = pc.project_id
          LEFT JOIN project_statuses s ON s.id = p.status_id
          LEFT JOIN users u ON u.id = pc.user_id
              WHERE $where
           GROUP BY pc.user_id, person
           ORDER BY hours DESC",
            $params
        );
        foreach ($rows as &$r) {
            if ($r['user_id']) {
                $r['person_url'] = url('people/directory/' . $r['user_id']);
            }
            $r['hours'] = round((float) $r['hours'], 1);
        }
        unset($r);
        $top = array_slice($rows, 0, 15);
        return [
            'columns' => [
                'person'      => ['label' => 'Person', 'type' => 'link'],
                'job_title'   => ['label' => 'Job title'],
                'roles'       => ['label' => 'Roles'],
                'projects'    => ['label' => 'Projects', 'type' => 'number'],
                'assignments' => ['label' => 'Assignments', 'type' => 'number'],
                'hours'       => ['label' => 'Scheduled hours', 'type' => 'number', 'decimals' => 1],
                'first_start' => ['label' => 'First call', 'type' => 'datetime'],
                'last_end'    => ['label' => 'Last finish', 'type' => 'datetime'],
            ],
            'rows'    => $rows,
            'totals'  => ['assignments' => array_sum(array_column($rows, 'assignments')), 'hours' => array_sum(array_column($rows, 'hours'))],
            'summary' => [
                ['label' => 'People', 'value' => count($rows), 'icon' => 'users', 'color' => module_color('people')],
                ['label' => 'Assignments', 'value' => array_sum(array_column($rows, 'assignments')), 'icon' => 'id-badge-2', 'color' => '#4263eb'],
                ['label' => 'Scheduled hours', 'value' => number_format(array_sum(array_column($rows, 'hours')), 1), 'icon' => 'clock', 'color' => '#f59f00'],
            ],
            'chart'   => $top ? report_chart('bar', array_column($top, 'person'), [['name' => 'Hours', 'data' => array_column($top, 'hours')]], ['colors' => [module_color('people')], 'plotOptions' => ['bar' => ['horizontal' => true]]]) : null,
            'note'    => 'Hours are the project start-to-end span clipped to the period; crew rows have no individual call times.',
        ];
    },
];
