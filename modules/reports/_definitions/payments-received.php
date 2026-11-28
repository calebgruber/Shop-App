<?php
defined('APP_ROOT') || exit;

return [
    'title'       => 'Payments received',
    'description' => 'Every payment received in a period, by project and client, with a daily chart.',
    'category'    => 'Finance',
    'icon'        => 'cash',
    'permission'  => 'projects.finance',
    'filters'     => [
        ['type' => 'daterange', 'name' => 'period', 'label' => 'Paid between', 'default' => fn () => report_this_month()],
        ['type' => 'select', 'name' => 'client', 'label' => 'Client', 'options' => fn () => DB::pairs('SELECT id, name FROM clients ORDER BY name')],
        ['type' => 'text', 'name' => 'q', 'label' => 'Description contains'],
    ],
    'run' => function (array $f): array {
        $params = ['from' => $f['period']['from'] ?? '1000-01-01', 'to' => $f['period']['to'] ?? '9999-12-31'];
        $where = "pp.type = 'received' AND p.deleted_at IS NULL AND pp.paid_on BETWEEN :from AND :to";
        if ($f['client'] !== null) {
            $where .= ' AND p.client_id = :client';
            $params['client'] = (int) $f['client'];
        }
        if ($f['q'] !== '') {
            $where .= ' AND (pp.description LIKE :q1 OR pp.comment LIKE :q2)';
            $params['q1'] = $params['q2'] = DB::like($f['q']);
        }
        $rows = DB::all(
            "SELECT pp.paid_on, pp.description, pp.comment, pp.quantity * pp.amount AS amount, p.id AS project_id, p.name AS project, c.name AS client,
                    CONCAT(u.first_name, ' ', u.last_name) AS recorded_by
               FROM project_payments pp
               JOIN projects p ON p.id = pp.project_id
          LEFT JOIN clients c ON c.id = p.client_id
          LEFT JOIN users u ON u.id = pp.created_by
              WHERE $where ORDER BY pp.paid_on, pp.id LIMIT 5000",
            $params
        );
        $byDay = [];
        foreach ($rows as &$r) {
            $r['project_url'] = url('projects/shows/' . $r['project_id']);
            $byDay[$r['paid_on']] = ($byDay[$r['paid_on']] ?? 0) + (float) $r['amount'];
        }
        unset($r);
        $total = array_sum(array_column($rows, 'amount'));
        return [
            'columns' => [
                'paid_on'     => ['label' => 'Paid on', 'type' => 'date'],
                'project'     => ['label' => 'Project', 'type' => 'link'],
                'client'      => ['label' => 'Client'],
                'description' => ['label' => 'Description'],
                'comment'     => ['label' => 'Comment'],
                'recorded_by' => ['label' => 'Recorded by'],
                'amount'      => ['label' => 'Amount', 'type' => 'money'],
            ],
            'rows'    => $rows,
            'totals'  => ['amount' => $total],
            'summary' => [
                ['label' => 'Payments', 'value' => count($rows), 'icon' => 'receipt', 'color' => '#4299e1'],
                ['label' => 'Total received', 'value' => money($total), 'icon' => 'cash', 'color' => '#0ca678'],
                ['label' => 'Average payment', 'value' => money($rows ? $total / count($rows) : 0), 'icon' => 'calculator', 'color' => '#ae3ec9'],
            ],
            'chart'   => $byDay ? report_chart('area', array_map(fn ($d) => fmt_date($d), array_keys($byDay)), [['name' => 'Received', 'data' => array_map(fn ($v) => round($v, 2), array_values($byDay))]], ['colors' => ['#0ca678'], 'dataLabels' => ['enabled' => false]]) : null,
        ];
    },
];
