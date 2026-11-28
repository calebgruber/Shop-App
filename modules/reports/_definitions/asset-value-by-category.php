<?php
defined('APP_ROOT') || exit;

return [
    'title'       => 'Asset value by category',
    'description' => 'Replacement value, count, mass and daily hire potential of the stock, per category.',
    'category'    => 'Assets',
    'permission'  => 'assets.view',
    'financial'   => true,
    'icon'        => 'pig-money',
    'filters'     => [
        ['type' => 'switch', 'name' => 'archived', 'label' => 'Include archived assets'],
    ],
    'run' => function (array $f): array {
        $rows = DB::all(
            "SELECT COALESCE(c.name, 'Uncategorised') AS category, COALESCE(c.color, '#868e96') AS category_color,
                    COUNT(a.id) AS assets, COUNT(DISTINCT t.id) AS types,
                    SUM(COALESCE(a.value, t.value)) AS value, SUM(COALESCE(a.day_rate, t.day_rate)) AS day_rate,
                    SUM(COALESCE(a.mass_kg, t.mass_kg)) AS mass
               FROM assets a JOIN asset_types t ON t.id = a.asset_type_id
          LEFT JOIN asset_categories c ON c.id = t.category_id
              WHERE a.deleted_at IS NULL" . ($f['archived'] ? '' : ' AND a.archived = 0') . "
           GROUP BY c.id, c.name, c.color, c.sort_order
           ORDER BY value DESC"
        );
        $total = array_sum(array_column($rows, 'value'));
        foreach ($rows as &$r) {
            $r['share'] = $total > 0 ? $r['value'] / $total * 100 : 0;
            $r['average'] = $r['assets'] ? $r['value'] / $r['assets'] : 0;
        }
        unset($r);
        return [
            'columns' => [
                'category' => ['label' => 'Category', 'type' => 'badge'],
                'types'    => ['label' => 'Types', 'type' => 'number'],
                'assets'   => ['label' => 'Assets', 'type' => 'number'],
                'value'    => ['label' => 'Value', 'type' => 'money'],
                'average'  => ['label' => 'Avg value', 'type' => 'money'],
                'day_rate' => ['label' => 'Daily hire potential', 'type' => 'money'],
                'mass'     => ['label' => 'Mass (kg)', 'type' => 'number', 'decimals' => 1],
                'share'    => ['label' => 'Share of value', 'type' => 'percent'],
            ],
            'rows'    => $rows,
            'totals'  => ['types' => array_sum(array_column($rows, 'types')), 'assets' => array_sum(array_column($rows, 'assets')), 'value' => $total, 'day_rate' => array_sum(array_column($rows, 'day_rate')), 'mass' => array_sum(array_column($rows, 'mass'))],
            'summary' => [
                ['label' => 'Assets', 'value' => array_sum(array_column($rows, 'assets')), 'icon' => 'packages', 'color' => module_color('assets')],
                ['label' => 'Total value', 'value' => money($total), 'icon' => 'pig-money', 'color' => '#0ca678'],
                ['label' => 'Daily hire potential', 'value' => money(array_sum(array_column($rows, 'day_rate'))), 'icon' => 'cash', 'color' => '#f59f00'],
            ],
            'chart'   => $total > 0 ? report_chart('pie', array_column($rows, 'category'), array_map(fn ($v) => round((float) $v, 2), array_column($rows, 'value')), ['colors' => array_column($rows, 'category_color')]) : null,
        ];
    },
];
