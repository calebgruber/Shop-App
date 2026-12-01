<?php
/**
 * Additional dated items on a show (load-in, rehearsal, pickup, …).
 * Included by shows/view.php for POST actions and by the calendar feed.
 */
defined('APP_ROOT') || exit;

/** Validate the additional date form. Returns [data, errors]. */
function projects_date_form_data(): array
{
    $data = [
        'label'    => str_in('pd_label', 100),
        'start_at' => datetime_in('pd_start'),
        'end_at'   => datetime_in('pd_end'),
        'notes'    => str_in('pd_notes', 500) ?: null,
    ];
    $errors = [];
    if ($data['label'] === '') {
        $errors['pd_label'] = 'Please enter a label, e.g. Load-in.';
    }
    if (!$data['start_at']) {
        $errors['pd_start'] = 'Please enter a valid date (YYYY-MM-DD).';
    }
    $rawEnd = $_POST['pd_end'] ?? null;
    if (is_array($rawEnd) && is_string($rawEnd['date'] ?? null) && $rawEnd['date'] !== '' && !$data['end_at']) {
        $errors['pd_end'] = 'Please enter a valid date (YYYY-MM-DD).';
    }
    $hasTime = fn (string $key): bool => is_array($_POST[$key] ?? null) && is_string($_POST[$key]['time'] ?? null)
        && preg_match('/^\d{2}:\d{2}$/', $_POST[$key]['time']) === 1;
    if ($data['end_at'] && !$hasTime('pd_end')) {
        $data['end_at'] = substr($data['end_at'], 0, 10) . ' 23:59:00';
    }
    if ($data['start_at'] && !$data['end_at'] && !isset($errors['pd_end'])) {
        $data['end_at'] = $hasTime('pd_start') ? $data['start_at'] : substr($data['start_at'], 0, 10) . ' 23:59:00';
    }
    if ($data['start_at'] && $data['end_at'] && $data['end_at'] < $data['start_at']) {
        $errors['pd_end'] = 'The end must be on or after the start.';
    }
    return [$data, $errors];
}

/** Whether a stored date row spans whole days (no specific times). */
function projects_date_all_day(string $start, string $end): bool
{
    return substr($start, 11, 5) === '00:00' && substr($end, 11, 5) === '23:59';
}

/** Human label for an additional date's time span. */
function projects_date_span(string $start, string $end): string
{
    $startDay = substr($start, 0, 10);
    $endDay = substr($end, 0, 10);
    if (projects_date_all_day($start, $end)) {
        return $startDay === $endDay ? fmt_date($start) : fmt_date($start) . ' → ' . fmt_date($end);
    }
    $from = fmt_date($start) . ' ' . substr($start, 11, 5);
    if ($startDay === $endDay) {
        return $start === $end ? $from : $from . '–' . substr($end, 11, 5);
    }
    return $from . ' → ' . fmt_date($end) . ' ' . substr($end, 11, 5);
}

/** FullCalendar event for an additional date. */
function projects_date_event(array $row, string $color): array
{
    $allDay = projects_date_all_day($row['start_at'], $row['end_at']);
    return [
        'id'        => 'date-' . (int) $row['id'],
        'title'     => $row['project_name'] . ' — ' . $row['label'],
        'start'     => $allDay ? substr($row['start_at'], 0, 10) : str_replace(' ', 'T', $row['start_at']),
        'end'       => $allDay ? date('Y-m-d', strtotime(substr($row['end_at'], 0, 10) . ' +1 day')) : str_replace(' ', 'T', $row['end_at']),
        'allDay'    => $allDay,
        'color'     => $color,
        'textColor' => contrast_color($color),
        'classNames' => ['calendar-extra-date'],
        'url'       => url('projects/shows/' . (int) $row['project_id']),
        'extendedProps' => ['label' => $row['label'], 'notes' => $row['notes'], 'manager' => $row['manager_name'] ?? null],
    ];
}

/** POST handler (called from view.php). @param int $pid validated, non-deleted project id */
function projects_dates_handle(string $action, int $pid): never
{
    require_perm('projects.edit');
    $back = fn () => redirect('projects/shows/' . $pid, ['tab' => 'dates']);
    if ($action === 'date_add') {
        [$data, $errors] = projects_date_form_data();
        if ($errors) {
            fail_back($errors, 'projects/shows/' . $pid . '?tab=dates');
        }
        $id = DB::insert('project_dates', $data + ['project_id' => $pid]);
        audit('project.date_add', 'project', $pid, ['date_id' => (int) $id, 'label' => $data['label']]);
        flash('success', 'Date added.');
        $back();
    }
    $id = id_in('date_id');
    $row = $id ? DB::one('SELECT id, label FROM project_dates WHERE id = ? AND project_id = ?', [$id, $pid]) : null;
    if (!$row) {
        abort(404);
    }
    if ($action === 'date_update') {
        [$data, $errors] = projects_date_form_data();
        if ($errors) {
            fail_back($errors, 'projects/shows/' . $pid . '?tab=dates&edit=' . (int) $row['id']);
        }
        DB::run(
            'UPDATE project_dates SET label = ?, start_at = ?, end_at = ?, notes = ? WHERE id = ? AND project_id = ?',
            [$data['label'], $data['start_at'], $data['end_at'], $data['notes'], $row['id'], $pid]
        );
        audit('project.date_update', 'project', $pid, ['date_id' => (int) $row['id'], 'label' => $data['label']]);
        flash('success', 'Date updated.');
        $back();
    }
    DB::run('DELETE FROM project_dates WHERE id = ? AND project_id = ?', [$row['id'], $pid]);
    audit('project.date_delete', 'project', $pid, ['date_id' => (int) $row['id'], 'label' => $row['label']]);
    flash('success', 'Date removed.');
    $back();
}
