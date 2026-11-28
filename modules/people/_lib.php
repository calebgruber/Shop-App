<?php
/**
 * Shared helpers for the People module (directory, training, wiki, positions).
 * Not routable (leading underscore).
 */
defined('APP_ROOT') || exit;

/** All positions keyed by id (cached). */
function people_positions(): array
{
    static $rows = null;
    if ($rows === null) {
        $rows = [];
        foreach (DB::all('SELECT * FROM positions ORDER BY sort_order, name') as $r) {
            $rows[(int) $r['id']] = $r;
        }
    }
    return $rows;
}

/** [user_id => [position rows]] for the given users (or everyone). */
function people_user_positions(?array $userIds = null): array
{
    $sql = 'SELECT up.user_id, p.* FROM user_positions up JOIN positions p ON p.id = up.position_id';
    $params = [];
    if ($userIds !== null) {
        if (!$userIds) {
            return [];
        }
        $sql .= ' WHERE up.user_id IN (' . implode(',', array_fill(0, count($userIds), '?')) . ')';
        $params = array_values($userIds);
    }
    $out = [];
    foreach (DB::all($sql . ' ORDER BY p.sort_order, p.name', $params) as $r) {
        $out[(int) $r['user_id']][] = $r;
    }
    return $out;
}

function people_position_badge(array $p): string
{
    return badge($p['name'], $p['color'] ?: '#d6336c');
}

/** Bigger avatar with optional link to the directory profile. */
function people_avatar_link(array $u, string $size = 'sm'): string
{
    return '<a href="' . e(url('people/directory/' . (int) $u['id'])) . '" class="text-reset">' . avatar($u, $size) . '</a>';
}

/** Training module row or 404 (hidden modules only for managers). */
function people_module(?int $id): array
{
    $m = $id ? DB::one('SELECT * FROM training_modules WHERE id = ?', [$id]) : null;
    if (!$m || (!$m['is_visible'] && !can('training.manage'))) {
        abort(404);
    }
    return $m;
}

/** Steps of a module in order. */
function people_steps(int $moduleId): array
{
    return DB::all('SELECT * FROM training_steps WHERE module_id = ? ORDER BY sort_order, id', [$moduleId]);
}

/** [module_id => ['steps' => n, 'done' => n]] for a user. */
function people_module_progress(int $userId): array
{
    $rows = DB::all(
        'SELECT m.id, COUNT(s.id) AS steps, COUNT(tp.step_id) AS done
           FROM training_modules m
           LEFT JOIN training_steps s ON s.module_id = m.id
           LEFT JOIN training_progress tp ON tp.step_id = s.id AND tp.user_id = ?
          GROUP BY m.id',
        [$userId]
    );
    $out = [];
    foreach ($rows as $r) {
        $out[(int) $r['id']] = ['steps' => (int) $r['steps'], 'done' => (int) $r['done']];
    }
    return $out;
}

function people_pct(int $done, int $total): int
{
    return $total > 0 ? (int) round($done * 100 / $total) : 0;
}

/** Tabler progress bar. */
function people_progress(int $pct, string $color = '#d6336c', string $class = 'progress-sm'): string
{
    return '<div class="progress ' . e($class) . '" title="' . $pct . '%"><div class="progress-bar" style="width:' . $pct . '%;background-color:' . hex_color($color) . '" role="progressbar" aria-valuenow="' . $pct . '" aria-valuemin="0" aria-valuemax="100"><span class="visually-hidden">' . $pct . '% complete</span></div></div>';
}

/** Make the f_* ids of form fields unique so the same field can appear in several modals. */
function people_uniq_ids(string $html, string $suffix): string
{
    return (string) preg_replace('/\b(id|for)="f_([^"]+)"/', '$1="f_$2_' . e($suffix) . '"', $html);
}

/** Icon tile in a colour, used for modules and wiki pages. */
function people_icon_tile(?string $icon, ?string $color, string $size = 'md'): string
{
    $c = hex_color($color, '#d6336c');
    return '<span class="avatar avatar-' . e($size) . ' rounded" style="background-color:' . $c . '22;color:' . $c . '">' . icon($icon ?: 'point') . '</span>';
}
