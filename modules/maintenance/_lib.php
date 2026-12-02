<?php
defined('APP_ROOT') || exit;

/** Priority 1 = highest … 10 = lowest. */
function maint_priority_color(int $p): string
{
    return match (true) {
        $p <= 2 => '#d63939',
        $p <= 4 => '#f76707',
        $p <= 6 => '#f59f00',
        $p <= 8 => '#066fd1',
        default => '#868e96',
    };
}

function maint_priority_label(int $p): string
{
    return match (true) {
        $p <= 2 => 'Critical',
        $p <= 4 => 'High',
        $p <= 6 => 'Normal',
        $p <= 8 => 'Low',
        default => 'Minimal',
    };
}

function maint_priority_badge(int $p, bool $long = false): string
{
    $c = maint_priority_color($p);
    return '<span class="badge" style="background-color:' . $c . ';color:' . contrast_color($c) . '" title="Priority ' . $p . ' – ' . e(maint_priority_label($p)) . '">'
        . 'P' . $p . ($long ? ' · ' . e(maint_priority_label($p)) : '') . '</span>';
}

function maint_status_badge(?string $name, ?string $color): string
{
    return badge($name ?? 'No status', $color);
}

/** All statuses keyed by id (ordered). */
function maint_statuses(): array
{
    static $rows = null;
    if ($rows === null) {
        $rows = [];
        foreach (DB::all('SELECT * FROM maintenance_statuses ORDER BY sort_order, name') as $r) {
            $rows[(int) $r['id']] = $r;
        }
    }
    return $rows;
}

function maint_status_options(): array
{
    $out = [];
    foreach (maint_statuses() as $id => $s) {
        $out[$id] = ['label' => $s['name'], 'color' => $s['color'], 'sub' => $s['is_closed'] ? 'Closes the job' : null];
    }
    return $out;
}

function maint_default_status_id(): ?int
{
    foreach (maint_statuses() as $id => $s) {
        if (!$s['is_closed']) {
            return $id;
        }
    }
    return array_key_first(maint_statuses());
}

/** Load a (non-deleted) job with status + people, or 404. */
function maint_job(int $id): array
{
    return DB::one(
        'SELECT j.*, s.name AS status_name, s.color AS status_color, COALESCE(s.is_closed, 0) AS is_closed,
                a.first_name AS a_first, a.last_name AS a_last, a.color AS a_color, a.job_title AS a_title,
                c.first_name AS c_first, c.last_name AS c_last, c.color AS c_color
           FROM maintenance_jobs j
      LEFT JOIN maintenance_statuses s ON s.id = j.status_id
      LEFT JOIN users a ON a.id = j.assigned_to
      LEFT JOIN users c ON c.id = j.created_by
          WHERE j.id = ? AND j.deleted_at IS NULL',
        [$id]
    ) ?? abort(404);
}

/** Assets linked to a job: id, tag, type name, category colour/icon. */
function maint_job_assets(int $jobId): array
{
    return DB::all(
        'SELECT a.id, a.tag, a.serial, t.name AS type_name, c.color, c.icon
           FROM maintenance_job_assets ja
           JOIN assets a ON a.id = ja.asset_id
           JOIN asset_types t ON t.id = a.asset_type_id
      LEFT JOIN asset_categories c ON c.id = t.category_id
          WHERE ja.job_id = ? ORDER BY a.tag',
        [$jobId]
    );
}

/** [id => label] options for preselected assets in a remote Tom Select. */
function maint_asset_options(array $ids): array
{
    $ids = array_values(array_filter(array_map('intval', $ids), fn ($i) => $i > 0));
    if (!$ids) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $out = [];
    foreach (DB::all(
        "SELECT a.id, a.tag, t.name, c.color, c.icon FROM assets a JOIN asset_types t ON t.id = a.asset_type_id
           LEFT JOIN asset_categories c ON c.id = t.category_id WHERE a.deleted_at IS NULL AND a.id IN ($ph) ORDER BY a.tag",
        $ids
    ) as $r) {
        $out[(int) $r['id']] = ['label' => $r['tag'] . ' – ' . $r['name'], 'color' => $r['color'], 'icon' => $r['icon'], 'sub' => $r['name']];
    }
    return $out;
}

/** Replace the asset links of a job (call inside DB::transaction); only existing, non-deleted assets are kept. */
function maint_sync_assets(int $jobId, array $assetIds): array
{
    $valid = array_keys(maint_asset_options($assetIds));
    DB::run('DELETE FROM maintenance_job_assets WHERE job_id = ?', [$jobId]);
    foreach ($valid as $aid) {
        DB::insert('maintenance_job_assets', ['job_id' => $jobId, 'asset_id' => $aid]);
    }
    return $valid;
}

/** Due-date chip: red when overdue on an open job. */
function maint_due_html(?string $due, bool $closed): string
{
    if (!$due) {
        return '<span class="text-secondary">—</span>';
    }
    $overdue = !$closed && strtotime($due) < time();
    return '<span class="' . ($overdue ? 'text-danger fw-bold' : 'text-secondary') . '" title="' . e(fmt_date($due, true)) . '">'
        . ($overdue ? icon('alarm', 'me-1') : '') . e(fmt_date($due)) . '</span>';
}

/** Make form helper ids unique when the same field appears in several modals. */
function maint_uniq_ids(string $html, string $suffix): string
{
    return (string) preg_replace('/\b(id|for)="f_([^"]+)"/', '$1="f_$2_' . e($suffix) . '"', $html);
}
