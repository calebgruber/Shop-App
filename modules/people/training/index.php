<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

$isManager = can('training.manage');
$manage = $isManager && query('manage') === '1';
$me = (int) auth_id();

$modules = DB::all(
    'SELECT m.*,
            (SELECT COUNT(*) FROM training_steps s WHERE s.module_id = m.id) AS step_count,
            (SELECT COUNT(*) FROM training_certifications c WHERE c.module_id = m.id) AS cert_count
       FROM training_modules m' . ($isManager ? '' : ' WHERE m.is_visible = 1') . '
      ORDER BY m.sort_order, m.name'
);
$progress = people_module_progress($me);
$myCerts = array_flip(array_map('intval', array_column(DB::all('SELECT module_id FROM training_certifications WHERE user_id = ?', [$me]), 'module_id')));

$totalSteps = $doneSteps = 0;
foreach ($modules as $m) {
    if ($m['is_visible']) {
        $totalSteps += $progress[$m['id']]['steps'] ?? 0;
        $doneSteps += $progress[$m['id']]['done'] ?? 0;
    }
}

$actions = '';
if ($isManager) {
    $actions = '<div class="btn-list">'
        . ($manage
            ? btn('Card view', url('people/training'), 'layout-grid', 'btn-outline-secondary')
            : btn('Manage', url('people/training', ['manage' => 1]), 'settings', 'btn-outline-secondary'))
        . btn('New module', url('people/training/new'), 'plus')
        . '</div>';
}
page([
    'title'    => 'Training',
    'subtitle' => count($modules) . ' modules',
    'menu'     => 'training',
    'actions'  => $actions,
]);
?>
<div class="row row-cards mb-3">
    <div class="col-sm-6 col-lg-3"><?= stat_card('Modules', count(array_filter($modules, fn ($m) => $m['is_visible'])), 'school', '#d6336c') ?></div>
    <div class="col-sm-6 col-lg-3"><?= stat_card('My certifications', count($myCerts), 'certificate', '#2fb344') ?></div>
    <div class="col-sm-6 col-lg-3"><?= stat_card('Steps completed', $doneSteps . ' / ' . $totalSteps, 'list-check', '#4263eb') ?></div>
    <div class="col-sm-6 col-lg-3"><?= stat_card('Overall progress', people_pct($doneSteps, $totalSteps) . '%', 'chart-donut', '#f76707') ?></div>
</div>

<?php if (!$modules): ?>
    <div class="card"><div class="card-body">
        <?= empty_state('No training yet', 'Training modules will appear here once they are published.', 'school', $isManager ? btn('Create a module', url('people/training/new'), 'plus') : '') ?>
    </div></div>
<?php elseif ($manage): ?>
    <div class="card">
        <div class="card-header">
            <h3 class="card-title"><?= icon('settings', 'me-2') ?>Manage modules</h3>
            <div class="card-actions text-secondary small"><?= icon('grip-vertical') ?> Drag to reorder</div>
        </div>
        <div class="table-responsive">
            <table class="table table-vcenter card-table">
                <thead><tr><th class="w-1"></th><th>Module</th><th>Steps</th><th>Certified</th><th>Visibility</th><th class="w-1"></th></tr></thead>
                <tbody data-sortable data-sort-url="<?= e(url('sort')) ?>" data-sort-table="training_modules">
                <?php foreach ($modules as $m): ?>
                    <tr data-id="<?= (int) $m['id'] ?>">
                        <td><span class="sortable-handle cursor-move text-secondary"><?= icon('grip-vertical') ?></span></td>
                        <td>
                            <a href="<?= e(url('people/training/' . $m['id'])) ?>" class="d-flex align-items-center text-reset">
                                <?= people_icon_tile($m['icon'], $m['color'], 'sm') ?>
                                <span class="ms-2 fw-bold"><?= e($m['name']) ?></span>
                            </a>
                        </td>
                        <td><span class="badge bg-blue-lt"><?= (int) $m['step_count'] ?></span></td>
                        <td><span class="badge bg-green-lt"><?= (int) $m['cert_count'] ?></span></td>
                        <td><?= $m['is_visible'] ? '<span class="badge bg-green-lt">' . icon('eye', 'me-1') . 'Visible</span>' : '<span class="badge bg-secondary-lt">' . icon('eye-off', 'me-1') . 'Hidden</span>' ?></td>
                        <td>
                            <div class="btn-list flex-nowrap">
                                <a href="<?= e(url('people/training/' . $m['id'], ['tab' => 'steps'])) ?>" class="btn btn-sm" title="Steps"><?= icon('list-numbers') ?> Steps</a>
                                <a href="<?= e(url('people/training/' . $m['id'] . '/edit')) ?>" class="btn btn-sm btn-icon" title="Edit"><?= icon('edit') ?></a>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php else: ?>
    <div class="row row-cards">
        <?php foreach ($modules as $m):
            $pr = $progress[$m['id']] ?? ['steps' => 0, 'done' => 0];
            $pct = people_pct($pr['done'], $pr['steps']);
            $certified = isset($myCerts[$m['id']]);
            $c = hex_color($m['color'], '#d6336c'); ?>
            <div class="col-md-6 col-xl-4">
                <a href="<?= e(url('people/training/' . $m['id'])) ?>" class="card card-link card-link-pop h-100 text-reset text-decoration-none">
                    <div class="card-status-start" style="background-color:<?= $c ?>"></div>
                    <?php if ($certified): ?>
                        <div class="ribbon bg-green"><?= icon('rosette-discount-check') ?></div>
                    <?php endif; ?>
                    <div class="card-body">
                        <div class="d-flex align-items-center mb-3">
                            <?= people_icon_tile($m['icon'], $m['color'], 'lg') ?>
                            <div class="ms-3">
                                <h3 class="card-title mb-1"><?= e($m['name']) ?></h3>
                                <div class="text-secondary small">
                                    <?= icon('list-numbers', 'me-1') ?><?= (int) $m['step_count'] ?> <?= (int) $m['step_count'] === 1 ? 'step' : 'steps' ?>
                                    <?php if (!$m['is_visible']): ?><span class="badge bg-secondary-lt ms-1"><?= icon('eye-off', 'me-1') ?>Hidden</span><?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <?php if ($m['description']): ?>
                            <p class="text-secondary"><?= e(truncate($m['description'], 140)) ?></p>
                        <?php endif; ?>
                    </div>
                    <div class="card-footer">
                        <div class="d-flex justify-content-between small mb-1">
                            <span><?= $certified ? '<span class="badge bg-green">' . icon('certificate', 'me-1') . 'Certified</span>' : ($pct === 100 ? '<span class="badge bg-azure-lt">Awaiting sign-off</span>' : ($pr['done'] ? 'In progress' : 'Not started')) ?></span>
                            <span class="text-secondary"><?= (int) $pr['done'] ?>/<?= (int) $pr['steps'] ?> · <?= $pct ?>%</span>
                        </div>
                        <?= people_progress($pct, $m['color']) ?>
                    </div>
                </a>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
