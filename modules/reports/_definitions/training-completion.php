<?php
defined('APP_ROOT') || exit;

return [
    'title'       => 'Training completion',
    'description' => 'Steps completed and certification for each person and training module.',
    'category'    => 'People',
    'icon'        => 'school',
    'filters'     => [
        ['type' => 'select', 'name' => 'module', 'label' => 'Training module', 'options' => fn () => options_lookup('training_modules')],
        ['type' => 'select', 'name' => 'user', 'label' => 'Person', 'options' => fn () => options_users()],
        ['type' => 'switch', 'name' => 'not_started', 'label' => 'Include not started', 'default' => false],
    ],
    'run' => function (array $f): array {
        $params = [];
        $where = 'u.deleted_at IS NULL AND u.is_active = 1';
        if ($f['module'] !== null) {
            $where .= ' AND m.id = :mod';
            $params['mod'] = (int) $f['module'];
        }
        if ($f['user'] !== null) {
            $where .= ' AND u.id = :usr';
            $params['usr'] = (int) $f['user'];
        }
        $rows = DB::all(
            "SELECT u.id AS user_id, CONCAT(u.first_name, ' ', u.last_name) AS person, m.id AS module_id, m.name AS module, m.color AS module_color,
                    (SELECT COUNT(*) FROM training_steps ts WHERE ts.module_id = m.id) AS steps,
                    (SELECT COUNT(*) FROM training_progress tp JOIN training_steps ts ON ts.id = tp.step_id WHERE ts.module_id = m.id AND tp.user_id = u.id) AS done,
                    (SELECT MAX(tp.completed_at) FROM training_progress tp JOIN training_steps ts ON ts.id = tp.step_id WHERE ts.module_id = m.id AND tp.user_id = u.id) AS last_activity,
                    (SELECT MAX(tc.created_at) FROM training_certifications tc WHERE tc.module_id = m.id AND tc.user_id = u.id) AS certified_at
               FROM users u CROSS JOIN training_modules m
              WHERE $where
           ORDER BY m.sort_order, m.name, u.first_name, u.last_name
              LIMIT 5000",
            $params
        );
        $out = [];
        foreach ($rows as $r) {
            if (!$f['not_started'] && !$r['done'] && !$r['certified_at']) {
                continue;
            }
            $r['person_url'] = url('people/directory/' . $r['user_id']);
            $r['progress'] = $r['steps'] ? $r['done'] / $r['steps'] * 100 : 0;
            $r['state'] = $r['certified_at'] ? ['label' => 'Certified', 'color' => '#2fb344']
                : ($r['steps'] && $r['done'] >= $r['steps'] ? ['label' => 'Complete', 'color' => '#4299e1']
                : ($r['done'] ? ['label' => 'In progress', 'color' => '#f59f00'] : ['label' => 'Not started', 'color' => '#868e96']));
            $out[] = $r;
        }
        $count = fn ($s) => count(array_filter($out, fn ($r) => $r['state']['label'] === $s));
        return [
            'columns' => [
                'person'        => ['label' => 'Person', 'type' => 'link'],
                'module'        => ['label' => 'Module', 'type' => 'badge'],
                'done'          => ['label' => 'Steps done', 'type' => 'number'],
                'steps'         => ['label' => 'Steps', 'type' => 'number'],
                'progress'      => ['label' => 'Progress', 'type' => 'percent', 'color' => module_color('people')],
                'state'         => ['label' => 'State', 'type' => 'badge'],
                'last_activity' => ['label' => 'Last activity', 'type' => 'datetime'],
                'certified_at'  => ['label' => 'Certified', 'type' => 'date'],
            ],
            'rows'    => $out,
            'summary' => [
                ['label' => 'Certified', 'value' => $count('Certified'), 'icon' => 'certificate', 'color' => '#2fb344'],
                ['label' => 'Complete (awaiting sign-off)', 'value' => $count('Complete'), 'icon' => 'checks', 'color' => '#4299e1'],
                ['label' => 'In progress', 'value' => $count('In progress'), 'icon' => 'progress', 'color' => '#f59f00'],
            ],
            'chart'   => $out ? report_chart('donut', ['Certified', 'Complete', 'In progress', 'Not started'], [$count('Certified'), $count('Complete'), $count('In progress'), $count('Not started')], ['colors' => ['#2fb344', '#4299e1', '#f59f00', '#868e96']]) : null,
        ];
    },
];
