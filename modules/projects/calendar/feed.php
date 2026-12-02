<?php
/**
 * FullCalendar JSON feed (shows plus their additional dates): /projects/calendar/feed?start=ISO&end=ISO[&status=&type=&manager=&cancelled=1]
 */
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';
require_once __DIR__ . '/../shows/_dates.php';
page(['layout' => false]);

$parse = function (string $key): ?string {
    $v = query($key);
    if (!is_string($v) || $v === '' || strlen($v) > 40) {
        return null;
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}([T ][\d:.]+)?(Z|[+-]\d{2}:?\d{2})?$/', $v) || !($d = date_create($v))) {
        return null;
    }
    $d->setTimezone(new DateTimeZone(date_default_timezone_get()));
    return $d->format('Y-m-d H:i:s');
};
$start = $parse('start') ?? date('Y-m-01 00:00:00');
$end = $parse('end') ?? date('Y-m-t 23:59:59', strtotime($start));
if (strtotime($end) - strtotime($start) > 400 * 86400) {
    json_response(['error' => 'Range too large'], 400);
}

$where = ['p.deleted_at IS NULL'];
$params = [];
if ($sid = int_in('status', null, 'get')) {
    $where[] = 'p.status_id = :status';
    $params['status'] = $sid;
} elseif (query('cancelled') !== '1') {
    $where[] = 'COALESCE(s.is_cancelled, 0) = 0';
}
if ($tid = int_in('type', null, 'get')) {
    $where[] = 'p.type_id = :type';
    $params['type'] = $tid;
}
if ($mid = int_in('manager', null, 'get')) {
    $where[] = 'p.manager_id = :manager';
    $params['manager'] = $mid;
}
if (query('archived') !== '1') {
    $where[] = 'p.archived = 0';
}

$filters = implode(' AND ', $where);
$rows = DB::all(
    'SELECT p.id, p.name, p.start_at, p.end_at, s.name AS status_name, s.color AS status_color, t.name AS type_name,
            TRIM(CONCAT(COALESCE(m.first_name, \'\'), \' \', COALESCE(m.last_name, \'\'))) AS manager_name, l.name AS location_name
       FROM projects p
  LEFT JOIN project_statuses s ON s.id = p.status_id
  LEFT JOIN project_types t ON t.id = p.type_id
  LEFT JOIN locations l ON l.id = p.location_id
  LEFT JOIN users m ON m.id = p.manager_id
      WHERE ' . $filters . ' AND p.start_at IS NOT NULL AND p.start_at < :end AND COALESCE(p.end_at, p.start_at) >= :start
   ORDER BY p.start_at LIMIT 1000',
    $params + ['start' => $start, 'end' => $end]
);
$dates = DB::all(
    'SELECT d.id, d.project_id, d.label, d.start_at, d.end_at, d.notes, p.name AS project_name, s.color AS status_color,
            TRIM(CONCAT(COALESCE(m.first_name, \'\'), \' \', COALESCE(m.last_name, \'\'))) AS manager_name
       FROM project_dates d
       JOIN projects p ON p.id = d.project_id
  LEFT JOIN project_statuses s ON s.id = p.status_id
  LEFT JOIN users m ON m.id = p.manager_id
      WHERE ' . $filters . ' AND d.start_at < :end AND d.end_at >= :start
   ORDER BY d.start_at LIMIT 1000',
    $params + ['start' => $start, 'end' => $end]
);

$events = [];
foreach ($rows as $r) {
    $color = hex_color($r['status_color'], '#066fd1');
    $events[] = [
        'id'          => (int) $r['id'],
        'title'       => $r['name'] . ($r['manager_name'] !== '' && $r['manager_name'] !== null ? ' – ' . $r['manager_name'] : ''),
        'start'       => str_replace(' ', 'T', $r['start_at']),
        'end'         => str_replace(' ', 'T', $r['end_at'] ?: $r['start_at']),
        'color'       => $color,
        'textColor'   => contrast_color($color),
        'url'         => url('projects/shows/' . $r['id']),
        'extendedProps' => [
            'status'   => $r['status_name'],
            'type'     => $r['type_name'],
            'location' => $r['location_name'],
            'manager'  => $r['manager_name'] ?: null,
        ],
    ];
}
foreach ($dates as $d) {
    $events[] = projects_date_event($d, hex_color($d['status_color'], '#066fd1'));
}
json_response($events);
