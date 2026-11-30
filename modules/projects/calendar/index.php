<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';
require_once __DIR__ . '/../shows/_dates.php';

$status = int_in('status', null, 'get');
$type = int_in('type', null, 'get');
$manager = int_in('manager', null, 'get');
$cancelled = query('cancelled') === '1';
$filters = array_filter(['status' => $status, 'type' => $type, 'manager' => $manager, 'cancelled' => $cancelled ? 1 : null]);

page([
    'title'    => 'Calendar',
    'subtitle' => 'Projects and their additional dates, coloured by status',
    'libs'     => ['fullcalendar'],
    'actions'  => can('projects.create') ? btn('New project', url('projects/shows/new'), 'plus') : '',
]);

$monthStart = date('Y-m-01 00:00:00');
$monthEnd = date('Y-m-t 23:59:59');
$where = ['p.deleted_at IS NULL', 'p.archived = 0'];
$params = [];
if ($status) {
    $where[] = 'p.status_id = :st';
    $params['st'] = $status;
} elseif (!$cancelled) {
    $where[] = 'COALESCE(s.is_cancelled, 0) = 0';
}
if ($type) {
    $where[] = 'p.type_id = :ty';
    $params['ty'] = $type;
}
if ($manager) {
    $where[] = 'p.manager_id = :mg';
    $params['mg'] = $manager;
}
$managerSql = "TRIM(CONCAT(COALESCE(m.first_name, ''), ' ', COALESCE(m.last_name, '')))";
$month = DB::all(
    'SELECT p.id, p.name, p.start_at, p.end_at, s.name AS status_name, s.color AS status_color, ' . $managerSql . ' AS manager_name
       FROM projects p LEFT JOIN project_statuses s ON s.id = p.status_id LEFT JOIN users m ON m.id = p.manager_id
      WHERE ' . implode(' AND ', $where) . ' AND p.start_at <= :me AND COALESCE(p.end_at, p.start_at) >= :ms ORDER BY p.start_at LIMIT 100',
    $params + ['ms' => $monthStart, 'me' => $monthEnd]
);
$monthDates = DB::all(
    'SELECT d.id, d.project_id, d.label, d.start_at, d.end_at, p.name AS project_name, s.color AS status_color, ' . $managerSql . ' AS manager_name
       FROM project_dates d JOIN projects p ON p.id = d.project_id
  LEFT JOIN project_statuses s ON s.id = p.status_id LEFT JOIN users m ON m.id = p.manager_id
      WHERE ' . implode(' AND ', $where) . ' AND d.start_at <= :me AND d.end_at >= :ms ORDER BY d.start_at LIMIT 100',
    $params + ['ms' => $monthStart, 'me' => $monthEnd]
);
$legend = DB::all('SELECT name, color FROM project_statuses ORDER BY sort_order, name');
?>
<div class="card mb-3">
    <div class="card-body py-2">
        <form method="get" class="row g-2 align-items-center" data-no-loader>
            <div class="col-md-3"><?= projects_filter_select('status', projects_status_options(), $status, 'All statuses') ?></div>
            <div class="col-md-3"><?= projects_filter_select('type', options_lookup('project_types'), $type, 'All types') ?></div>
            <div class="col-md-3"><?= projects_filter_select('manager', options_users(), $manager, 'All managers') ?></div>
            <div class="col-md-3 d-flex align-items-center gap-2">
                <a href="<?= e(url_with(['cancelled' => $cancelled ? null : 1])) ?>" class="btn btn-sm <?= $cancelled ? 'btn-secondary' : '' ?>"><?= icon($cancelled ? 'eye' : 'eye-off') ?> Cancelled</a>
                <?php if ($filters): ?><a href="<?= e(url('projects/calendar')) ?>" class="btn btn-sm btn-ghost-secondary"><?= icon('x') ?> Clear</a><?php endif; ?>
            </div>
        </form>
    </div>
</div>
<div class="row row-cards">
    <div class="col-xl-9">
        <div class="card" id="project-calendar-panel">
            <div class="card-header">
                <h3 class="card-title">Project calendar</h3>
                <div class="card-actions"><button type="button" class="btn btn-outline-secondary btn-sm" id="calendar-fullscreen" aria-controls="project-calendar-panel" aria-pressed="false"><?= icon('arrows-maximize') ?><span>Full screen</span></button></div>
            </div>
            <div class="card-body">
                <div data-calendar data-events-url="<?= e(url('projects/calendar/feed', $filters)) ?>"></div>
            </div>
            <style>
            #project-calendar-panel .calendar-extra-date { border-style: dashed; font-style: italic; }
            #project-calendar-panel:fullscreen, #project-calendar-panel.calendar-fullscreen-fallback {
                width: 100%; height: 100%; margin: 0; border-radius: 0; background: var(--tblr-bg-surface, #fff);
                display: flex; flex-direction: column;
            }
            #project-calendar-panel.calendar-fullscreen-fallback { position: fixed; inset: 0; z-index: 1090; height: 100dvh; }
            body.development-site #project-calendar-panel.calendar-fullscreen-fallback { padding-top: 3rem; }
            #project-calendar-panel:fullscreen > .card-body, #project-calendar-panel.calendar-fullscreen-fallback > .card-body {
                flex: 1; min-height: 0; overflow: auto;
            }
            #project-calendar-panel:fullscreen > .card-header, #project-calendar-panel:fullscreen > .card-footer,
            #project-calendar-panel.calendar-fullscreen-fallback > .card-header, #project-calendar-panel.calendar-fullscreen-fallback > .card-footer { flex-shrink: 0; }
            </style>
            <script nonce="<?= e(csp_nonce()) ?>">
            (function () {
                var panel = document.getElementById('project-calendar-panel');
                var button = document.getElementById('calendar-fullscreen');
                var calendar = panel.querySelector('[data-calendar]');
                var previousOverflow = '';
                function active() { return document.fullscreenElement === panel || panel.classList.contains('calendar-fullscreen-fallback'); }
                function resize() {
                    var expanded = active();
                    button.setAttribute('aria-pressed', expanded ? 'true' : 'false');
                    button.querySelector('span').textContent = expanded ? 'Exit full screen' : 'Full screen';
                    button.querySelector('i').className = 'ti ti-arrows-' + (expanded ? 'minimize' : 'maximize');
                    if (!calendar._calendar) return;
                    var body = calendar.parentElement;
                    var style = getComputedStyle(body);
                    calendar._calendar.setOption('height', expanded ? Math.max(200, body.clientHeight - parseFloat(style.paddingTop) - parseFloat(style.paddingBottom)) : 'auto');
                    requestAnimationFrame(function () { calendar._calendar.updateSize(); });
                }
                function fallback(enabled) {
                    if (enabled) {
                        previousOverflow = document.body.style.overflow;
                        document.body.style.overflow = 'hidden';
                    } else {
                        document.body.style.overflow = previousOverflow;
                    }
                    panel.classList.toggle('calendar-fullscreen-fallback', enabled);
                    resize();
                }
                button.addEventListener('click', async function () {
                    if (panel.classList.contains('calendar-fullscreen-fallback')) { fallback(false); return; }
                    if (document.fullscreenElement === panel) { await document.exitFullscreen(); return; }
                    if (panel.requestFullscreen) {
                        try { await panel.requestFullscreen(); resize(); return; } catch (error) { /* Unavailable in embedded or restricted browsers. */ }
                    }
                    fallback(true);
                });
                var viewKey = 'projects.calendar.view';
                function enhance() {
                    var cal = calendar._calendar;
                    if (!cal || calendar._enhanced) return;
                    calendar._enhanced = true;
                    var FC = window.FullCalendar || {};
                    var version = String(FC.version || '0').split('.').map(Number);
                    var hasMultiMonth = !!FC.MultiMonth || version[0] > 6 || (version[0] === 6 && version[1] >= 1);
                    var threeMonth = hasMultiMonth
                        ? {type: 'multiMonth', duration: {months: 3}, multiMonthMaxColumns: 3, multiMonthMinWidth: 260, buttonText: '3 months'}
                        : {type: 'dayGrid', duration: {months: 3}, buttonText: '3 months'};
                    try {
                        cal.setOption('views', {threeMonth: threeMonth});
                    } catch (error) {
                        cal.setOption('views', {threeMonth: {type: 'dayGrid', duration: {months: 3}, buttonText: '3 months'}});
                    }
                    cal.setOption('headerToolbar', {left: 'prev,next today', center: 'title', right: 'dayGridMonth,threeMonth,timeGridWeek,listMonth'});
                    cal.setOption('eventDidMount', function (info) {
                        var notes = info.event.extendedProps && info.event.extendedProps.notes;
                        info.el.setAttribute('title', info.event.title + (notes ? '\n' + notes : ''));
                    });
                    cal.setOption('datesSet', function (info) {
                        try { localStorage.setItem(viewKey, info.view.type); } catch (error) { /* Storage may be disabled. */ }
                    });
                    var saved = null;
                    try { saved = localStorage.getItem(viewKey); } catch (error) { /* Storage may be disabled. */ }
                    if (saved && saved !== cal.view.type && ['dayGridMonth', 'threeMonth', 'timeGridWeek', 'listMonth'].indexOf(saved) !== -1) {
                        cal.changeView(saved);
                    }
                }
                // app.js creates the calendar on DOMContentLoaded; enhance it once that has run.
                document.addEventListener('DOMContentLoaded', function () { setTimeout(enhance, 0); });
                window.addEventListener('load', enhance);
                document.addEventListener('fullscreenchange', resize);
                window.addEventListener('resize', resize);
                document.addEventListener('keydown', function (event) {
                    if (event.key === 'Escape' && panel.classList.contains('calendar-fullscreen-fallback')) {
                        fallback(false);
                        button.focus();
                    }
                });
            })();
            </script>
            <div class="card-footer d-flex flex-wrap gap-3 small">
                <?php foreach ($legend as $l): ?><span class="d-inline-flex align-items-center"><?= status_dot($l['color']) ?><span class="ms-1"><?= e($l['name']) ?></span></span><?php endforeach; ?>
            </div>
        </div>
    </div>
    <div class="col-xl-3">
        <div class="card">
            <div class="card-header"><h3 class="card-title"><?= icon('calendar-month', 'me-2') ?><?= e(date('F Y')) ?></h3><div class="card-actions"><span class="badge bg-blue-lt"><?= count($month) ?></span></div></div>
            <?php if (!$month && !$monthDates): ?>
                <div class="card-body"><?= empty_state('Nothing this month', 'No projects match these filters.', 'calendar-off') ?></div>
            <?php else: ?>
                <div class="list-group list-group-flush overflow-auto" style="max-height:42rem">
                    <?php foreach ($month as $p): $now = strtotime($p['start_at']) <= time() && strtotime($p['end_at'] ?? $p['start_at']) >= time(); ?>
                        <a href="<?= e(url('projects/shows/' . $p['id'])) ?>" class="list-group-item list-group-item-action">
                            <div class="d-flex align-items-center">
                                <span class="me-2"><?= status_dot($p['status_color'], $now) ?></span>
                                <div class="flex-fill text-truncate">
                                    <div class="fw-medium text-truncate"><?= e($p['name']) ?></div>
                                    <div class="small text-secondary"><?= e(projects_date_range($p['start_at'], $p['end_at'])) ?> · <?= $p['manager_name'] !== '' ? e($p['manager_name']) : '<span class="fst-italic">No manager</span>' ?></div>
                                </div>
                            </div>
                        </a>
                    <?php endforeach; ?>
                    <?php if ($monthDates): ?>
                        <div class="list-group-header sticky-top">Additional dates</div>
                        <?php foreach ($monthDates as $d): ?>
                            <a href="<?= e(url('projects/shows/' . $d['project_id'])) ?>" class="list-group-item list-group-item-action">
                                <div class="d-flex align-items-center">
                                    <span class="me-2"><?= status_dot($d['status_color']) ?></span>
                                    <div class="flex-fill text-truncate">
                                        <div class="fw-medium text-truncate"><?= e($d['project_name'] . ' — ' . $d['label']) ?></div>
                                        <div class="small text-secondary"><?= e(projects_date_span($d['start_at'], $d['end_at'])) ?><?= $d['manager_name'] !== '' ? ' · ' . e($d['manager_name']) : '' ?></div>
                                    </div>
                                </div>
                            </a>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
