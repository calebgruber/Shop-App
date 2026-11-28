<?php
/**
 * Global search + barcode lookup. ?q=...  Add ?format=json for Tom Select
 * remote lookups (?type=assets|projects|clients|users).
 */
defined('APP_ROOT') || exit;

$q = str_in('q', 190, 'get');
$type = enum_in('type', ['all', 'assets', 'projects', 'clients', 'users', 'jobs'], 'all', 'get');
$like = DB::like($q);
$results = [];

if ($q !== '') {
    if ($type === 'all' && can('projects.view') && query('format') !== 'json') {
        $show = DB::value(
            'SELECT p.id FROM project_orders o JOIN projects p ON p.id=o.project_id WHERE o.barcode=? AND p.deleted_at IS NULL',
            [$q]
        );
        if ($show) {
            redirect('projects/shows/' . (int) $show, ['tab' => 'scan']);
        }
    }
    if (($type === 'all' || $type === 'assets') && can('assets.view')) {
        // exact barcode / tag hit jumps straight to the asset
        $hit = DB::value(
            'SELECT a.id FROM assets a LEFT JOIN asset_barcodes b ON b.asset_id = a.id
              WHERE a.deleted_at IS NULL AND (a.tag = :q1 OR b.value = :q2 OR a.serial = :q3) LIMIT 1',
            ['q1' => $q, 'q2' => $q, 'q3' => $q]
        );
        if ($hit && $type === 'all' && query('format') !== 'json') {
            redirect('assets/items/' . (int) $hit);
        }
        foreach (DB::all(
            'SELECT a.id, a.tag, t.name, c.color, c.icon FROM assets a JOIN asset_types t ON t.id = a.asset_type_id
               LEFT JOIN asset_categories c ON c.id = t.category_id
              WHERE a.deleted_at IS NULL AND (a.tag LIKE :q1 OR a.serial LIKE :q2 OR t.name LIKE :q3)
              ORDER BY a.tag LIMIT 25',
            ['q1' => $like, 'q2' => $like, 'q3' => $like]
        ) as $r) {
            $results['assets'][] = ['value' => (int) $r['id'], 'text' => $r['tag'] . ' – ' . $r['name'], 'sub' => $r['name'], 'color' => $r['color'], 'icon' => $r['icon'], 'url' => url('assets/items/' . (int) $r['id'])];
        }
    }
    if (($type === 'all' || $type === 'projects') && can('projects.view')) {
        foreach (DB::all(
            'SELECT p.id, p.name, p.start_at, s.color FROM projects p LEFT JOIN project_statuses s ON s.id = p.status_id
              LEFT JOIN project_orders o ON o.project_id=p.id
              WHERE p.deleted_at IS NULL AND (p.name LIKE :q1 OR o.barcode LIKE :q2) ORDER BY p.start_at DESC LIMIT 25',
            ['q1' => $like, 'q2' => $like]
        ) as $r) {
            $results['projects'][] = ['value' => (int) $r['id'], 'text' => $r['name'], 'sub' => fmt_date($r['start_at']), 'color' => $r['color'], 'icon' => 'calendar-event', 'url' => url('projects/shows/' . (int) $r['id'])];
        }
    }
    if (($type === 'all' || $type === 'clients') && can('projects.view')) {
        foreach (DB::all('SELECT id, name, email FROM clients WHERE name LIKE :q1 OR email LIKE :q2 ORDER BY name LIMIT 25', ['q1' => $like, 'q2' => $like]) as $r) {
            $results['clients'][] = ['value' => (int) $r['id'], 'text' => $r['name'], 'sub' => (string) $r['email'], 'icon' => 'building', 'url' => url('projects/clients/' . (int) $r['id'])];
        }
    }
    if (($type === 'all' || $type === 'users') && can('people.view')) {
        foreach (DB::all(
            "SELECT id, first_name, last_name, job_title, color FROM users
              WHERE deleted_at IS NULL AND (CONCAT(first_name, ' ', last_name) LIKE :q1 OR email LIKE :q2) ORDER BY first_name LIMIT 25",
            ['q1' => $like, 'q2' => $like]
        ) as $r) {
            $results['users'][] = ['value' => (int) $r['id'], 'text' => full_name($r), 'sub' => (string) $r['job_title'], 'color' => $r['color'], 'icon' => 'user', 'url' => url('people/directory/' . (int) $r['id'])];
        }
    }
    if (($type === 'all' || $type === 'jobs') && can('maintenance.view')) {
        foreach (DB::all('SELECT id, title FROM maintenance_jobs WHERE deleted_at IS NULL AND title LIKE :q ORDER BY id DESC LIMIT 25', ['q' => $like]) as $r) {
            $results['jobs'][] = ['value' => (int) $r['id'], 'text' => $r['title'], 'icon' => 'tool', 'url' => url('maintenance/jobs/' . (int) $r['id'])];
        }
    }
}

if (query('format') === 'json') {
    $flat = $type === 'all' ? array_merge(...array_values($results ?: [[]])) : ($results[$type] ?? []);
    json_response(['results' => $flat]);
}

page(['title' => 'Search', 'pretitle' => $q !== '' ? 'Results for “' . $q . '”' : 'Find anything']);
$labels = ['assets' => ['Assets', 'packages'], 'projects' => ['Projects', 'calendar-event'], 'clients' => ['Clients', 'building'], 'users' => ['People', 'users'], 'jobs' => ['Maintenance', 'tool']];
?>
<form method="get" action="<?= e(url('search')) ?>" class="card mb-3">
    <div class="card-body">
        <div class="input-group input-group-flat">
            <span class="input-group-text"><?= icon('search') ?></span>
            <input type="search" name="q" class="form-control" value="<?= e($q) ?>" placeholder="Search projects, assets, clients, people… or scan a barcode" autofocus>
            <button class="btn btn-primary" type="submit">Search</button>
        </div>
    </div>
</form>
<?php if ($q !== '' && !$results): ?>
    <div class="card"><div class="card-body"><?= empty_state('No results', 'Try a different search term.', 'search-off') ?></div></div>
<?php endif; ?>
<div class="row row-cards">
    <?php foreach ($results as $group => $items): ?>
        <div class="col-md-6">
            <div class="card">
                <div class="card-header"><h3 class="card-title"><?= icon($labels[$group][1], 'me-2') ?><?= e($labels[$group][0]) ?> <span class="badge bg-primary-lt ms-2"><?= count($items) ?></span></h3></div>
                <div class="list-group list-group-flush">
                    <?php foreach ($items as $it): ?>
                        <a href="<?= e($it['url']) ?>" class="list-group-item list-group-item-action d-flex align-items-center">
                            <?php if (!empty($it['color'])): ?><span class="me-2"><?= status_dot($it['color']) ?></span><?php endif; ?>
                            <span class="text-truncate"><?= e($it['text']) ?></span>
                            <?php if (!empty($it['sub'])): ?><span class="ms-auto small text-secondary"><?= e($it['sub']) ?></span><?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>
