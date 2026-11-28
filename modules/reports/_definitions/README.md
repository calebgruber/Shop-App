# Report definitions

Each `*.php` file in this folder is one report. The file name is the slug (`[a-z0-9][a-z0-9-]{1,60}`),
and the report runs at `/reports/run?r=<slug>`. Because the folder starts with `_`, nothing here can be
routed directly. A definition that throws or fails validation is skipped, and the reason is written to the PHP error log.

```php
<?php
defined('APP_ROOT') || exit;

return [
    'title'       => 'My report',                 // required
    'description' => 'One line shown on the card',
    'category'    => 'Projects',                  // Projects | Finance | Assets | Maintenance | People | anything else
    'icon'        => 'chart-bar',                 // Tabler icon (defaults to the category icon)
    'color'       => '#ae3ec9',                   // defaults to the category colour
    'permission'  => 'reports.view',              // extra permission needed to see and run it
    'filters'     => [
        ['type' => 'daterange',   'name' => 'period', 'label' => 'Period', 'default' => fn () => report_this_month()],
        ['type' => 'date',        'name' => 'on',     'label' => 'On', 'default' => date('Y-m-d')],
        ['type' => 'select',      'name' => 'client', 'label' => 'Client', 'options' => fn () => DB::pairs('SELECT id, name FROM clients')],
        ['type' => 'multiselect', 'name' => 'status', 'label' => 'Statuses', 'options' => fn () => options_lookup('project_statuses')],
        ['type' => 'text',        'name' => 'q',      'label' => 'Search'],
        ['type' => 'switch',      'name' => 'all',    'label' => 'Include archived', 'default' => false],
    ],
    'run' => function (array $f): array {
        // $f holds sanitised values:
        //   date        => ?'Y-m-d'
        //   daterange   => ['from' => ?'Y-m-d', 'to' => ?'Y-m-d']  (use report_range_bounds())
        //   select      => ?string, always one of the option keys
        //   multiselect => string[], always option keys (use report_in() to build IN lists)
        //   text        => string (at most 100 characters)
        //   switch      => bool
        return [
            'columns' => [
                'name'   => ['label' => 'Name', 'type' => 'link'],   // href in $row['name_url'], internal "/..." URLs only
                'status' => ['label' => 'Status', 'type' => 'badge'], // colour in $row['status_color'] or the value ['label'=>..,'color'=>..]
                'amount' => ['label' => 'Amount', 'type' => 'money'],
                // other types: text, date, datetime, number (opt. 'decimals'), percent (opt. 'color')
            ],
            'rows'    => [/* list of assoc arrays */],
            'totals'  => ['amount' => 123.45],                       // optional footer row
            'summary' => [['label' => 'Total', 'value' => '£1', 'icon' => 'coin', 'color' => '#0ca678']], // optional gradient stat cards
            'chart'   => report_chart('bar', $labels, [['name' => 'Amount', 'data' => $values]]), // optional ApexCharts options
            'note'    => 'Optional footnote',
        ];
    },
];
```

Filter names must match `[a-z][a-z0-9_]*` and cannot be one of `r, export, sort, dir, page, action`.
Options can be `value => label` or `value => ['label' => .., 'color' => ..]`. Both `options` and `default` may be closures.
Named PDO parameters cannot repeat inside one query, so use `:from1`, `:from2` and so on when you need a value twice.
CSV export, sorting, printing, favourites and recent runs are handled by the framework.
