<?php
defined('APP_ROOT') || exit;

return [
    'title'       => 'Asset utilisation',
    'description' => 'Asset-days spent on projects per asset type, as a share of days available.',
    'category'    => 'Assets',
    'icon'        => 'chart-arrows-vertical',
    'filters'     => [
        ['type' => 'daterange', 'name' => 'period', 'label' => 'Period', 'default' => fn () => report_this_month()],
        ['type' => 'select', 'name' => 'category', 'label' => 'Category', 'options' => fn () => options_lookup('asset_categories')],
        ['type' => 'switch', 'name' => 'unused', 'label' => 'Include unused types', 'default' => false],
    ],
    'run' => function (array $f): array {
        $fromD = $f['period']['from'] ?? date('Y-m-01');
        $toD = $f['period']['to'] ?? date('Y-m-t');
        $days = max(1, (int) ((strtotime($toD) - strtotime($fromD)) / 86400) + 1);
        $params = ['f1' => $fromD . ' 00:00:00', 't1' => $toD . ' 23:59:59', 'f2' => $fromD . ' 00:00:00', 't2' => $toD . ' 23:59:59'];
        $where = '1 = 1';
        if ($f['category'] !== null) {
            $where .= ' AND t.category_id = :cat';
            $params['cat'] = (int) $f['category'];
        }
        $rows = DB::all(
            "SELECT t.id, t.name AS type, c.name AS category, c.color AS category_color,
                    (SELECT COUNT(*) FROM assets a WHERE a.asset_type_id = t.id AND a.deleted_at IS NULL AND a.archived = 0) AS assets,
                    COALESCE(u.asset_days, 0) AS asset_days, COALESCE(u.projects, 0) AS projects
               FROM asset_types t
          LEFT JOIN asset_categories c ON c.id = t.category_id
          LEFT JOIN (
                    SELECT a.asset_type_id,
                           SUM(DATEDIFF(LEAST(p.end_at, :t1), GREATEST(p.start_at, :f1)) + 1) AS asset_days,
                           COUNT(DISTINCT p.id) AS projects
                      FROM project_assets pa
                      JOIN assets a ON a.id = pa.asset_id
                      JOIN projects p ON p.id = pa.project_id
                 LEFT JOIN project_statuses s ON s.id = p.status_id
                     WHERE p.deleted_at IS NULL AND COALESCE(s.is_cancelled, 0) = 0
                       AND p.start_at <= :t2 AND p.end_at >= :f2 AND p.start_at IS NOT NULL AND p.end_at IS NOT NULL
                  GROUP BY a.asset_type_id
                    ) u ON u.asset_type_id = t.id
              WHERE $where
           ORDER BY c.sort_order, c.name, t.name",
            $params
        );
        $out = [];
        foreach ($rows as $r) {
            if (!$f['unused'] && (int) $r['asset_days'] === 0) {
                continue;
            }
            $available = max(1, (int) $r['assets']) * $days;
            $out[] = $r + [
                'type_url'    => url('assets/types/' . $r['id']),
                'available'   => (int) $r['assets'] * $days,
                'utilisation' => min(100, $r['asset_days'] / $available * 100),
            ];
        }
        $totDays = array_sum(array_column($out, 'asset_days'));
        $totAvail = array_sum(array_column($out, 'available'));
        $top = $out;
        usort($top, fn ($a, $b) => $b['utilisation'] <=> $a['utilisation']);
        $top = array_slice($top, 0, 12);
        return [
            'columns' => [
                'type'        => ['label' => 'Asset type', 'type' => 'link'],
                'category'    => ['label' => 'Category', 'type' => 'badge'],
                'assets'      => ['label' => 'Assets', 'type' => 'number'],
                'projects'    => ['label' => 'Projects', 'type' => 'number'],
                'asset_days'  => ['label' => 'Asset-days used', 'type' => 'number'],
                'available'   => ['label' => 'Asset-days available', 'type' => 'number'],
                'utilisation' => ['label' => 'Utilisation', 'type' => 'percent', 'color' => module_color('assets')],
            ],
            'rows'    => $out,
            'totals'  => ['assets' => array_sum(array_column($out, 'assets')), 'asset_days' => $totDays, 'available' => $totAvail, 'utilisation' => $totAvail ? $totDays / $totAvail * 100 : 0],
            'summary' => [
                ['label' => 'Days in period', 'value' => $days, 'icon' => 'calendar', 'color' => '#4299e1'],
                ['label' => 'Asset-days used', 'value' => number_format($totDays), 'icon' => 'packages', 'color' => module_color('assets')],
                ['label' => 'Overall utilisation', 'value' => ($totAvail ? round($totDays / $totAvail * 100, 1) : 0) . '%', 'icon' => 'gauge', 'color' => '#ae3ec9'],
            ],
            'chart'   => $top ? report_chart('bar', array_column($top, 'type'), [['name' => 'Utilisation %', 'data' => array_map(fn ($r) => round($r['utilisation'], 1), $top)]], ['colors' => [module_color('assets')], 'yaxis' => ['max' => 100]]) : null,
            'note'    => 'Cancelled projects are excluded. Each project day an asset is booked counts as one asset-day.',
        ];
    },
];
