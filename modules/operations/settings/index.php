<?php
defined('APP_ROOT') || exit;
require_perm('operations.manage');
require_once APP_ROOT . '/modules/projects/_lib.php';
require_once APP_ROOT . '/modules/projects/shows/_order.php';
$labels = projects_operation_labels();
$pid = id_in('show_id', 'get');
$project = $pid ? projects_load($pid) : null;

$readSteps = function (): array {
    $steps = input('steps', []);
    if (!is_array($steps)) {
        throw new InvalidArgumentException('Invalid workflow.');
    }
    $steps[] = 'return';
    return projects_operation_validate_steps(array_values(array_unique(array_filter($steps, 'is_string'))));
};
$hasScans = fn (int $id): bool => (bool) DB::value('SELECT 1 FROM project_assets WHERE project_id=? AND (prepared_quantity>0 OR picked_quantity>0 OR dispatched_quantity>0 OR returned_quantity>0 OR qc_quantity>0) LIMIT 1', [$id]);

if (is_post()) {
    try {
        if (input('action') === 'default_steps') {
            $steps = $readSteps();
            setting_set('operations.default_steps', json_encode($steps, JSON_THROW_ON_ERROR));
            audit('settings.operations_default_steps', 'setting', null, ['steps' => $steps]);
            flash('success', 'Default steps saved. They apply to shows that do not have their own steps.');
            redirect('operations/settings');
        }
        if (input('action') === 'card_barcodes') {
            $enabled = input('card_barcodes') === '1';
            setting_set('operations.card_barcodes', $enabled ? '1' : '0');
            audit('settings.operations_card_barcodes', 'setting', null, ['enabled' => $enabled]);
            flash('success', $enabled ? 'Item barcodes are shown on operation cards.' : 'Item barcodes are hidden on operation cards.');
            redirect('operations/settings', $pid ? ['show_id' => $pid] : []);
        }
        if (input('action') === 'kds_view') {
            $enabled = input('kds_view') === '1';
            setting_set('operations.kds_view', $enabled ? '1' : '0');
            audit('settings.operations_kds_view', 'setting', null, ['enabled' => $enabled]);
            flash('success', $enabled ? 'The kitchen display (KDS) view is available on the fullscreen Pick screen.' : 'The kitchen display (KDS) view is hidden.');
            redirect('operations/settings', $pid ? ['show_id' => $pid] : []);
        }
        if (input('action') === 'show_steps') {
            $pid = id_in('show_id');
            if (!$pid) {
                throw new InvalidArgumentException('Choose a show.');
            }
            $steps = input('use_default') ? null : $readSteps();
            projects_order_transaction(function () use ($pid, $steps, $hasScans) {
                DB::one('SELECT id FROM projects WHERE id=? FOR UPDATE', [$pid]);
                if (!projects_load($pid)) {
                    throw new InvalidArgumentException('This show was deleted.');
                }
                if ($hasScans($pid)) {
                    throw new InvalidArgumentException('Steps cannot change after scanning starts. Use a new show for a different workflow.');
                }
                if ($steps === null) {
                    DB::run('DELETE FROM project_operation_workflows WHERE project_id=?', [$pid]);
                } else {
                    DB::run('INSERT INTO project_operation_workflows (project_id,steps_json) VALUES (?,?) ON DUPLICATE KEY UPDATE steps_json=VALUES(steps_json)', [$pid, json_encode($steps, JSON_THROW_ON_ERROR)]);
                }
                audit('project.operation_workflow', 'project', $pid, ['steps' => $steps ?? 'default']);
            });
            flash('success', 'Show steps saved.');
            redirect('operations/settings', ['show_id' => $pid]);
        }
    } catch (InvalidArgumentException | JsonException $error) {
        flash('danger', $error->getMessage());
        redirect('operations/settings', $pid ? ['show_id' => $pid] : []);
    }
    abort(400, 'Unknown action.');
}

$defaultSteps = projects_operation_default_steps();
$showSteps = $project ? projects_operation_steps($pid) : $defaultSteps;
$custom = $project && DB::value('SELECT 1 FROM project_operation_workflows WHERE project_id=?', [$pid]);
$started = $project && $hasScans($pid);
$stepBoxes = function (array $selected, bool $disabled = false) use ($labels): string {
    $html = '<div class="d-flex flex-wrap gap-3 mb-3">';
    foreach ($labels as $step => $label) {
        $html .= '<label class="form-check"><input class="form-check-input" type="checkbox" name="steps[]" value="' . e($step) . '"'
            . (in_array($step, $selected, true) ? ' checked' : '') . ($step === 'return' || $disabled ? ' disabled' : '') . '>'
            . '<span class="form-check-label">' . e($label) . ($step === 'return' ? ' (always on)' : '') . '</span></label>';
    }
    return $html . '</div>';
};
page(['title' => 'Operations settings', 'pretitle' => 'Operations']);
?>
<div class="row g-3">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h3 class="card-title">Default steps for every show</h3></div>
            <form method="post" class="card-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="default_steps">
                <p class="text-secondary">Used by any show that does not have its own steps. The usual set-up is <strong>Pick → Return → QC</strong>. Untick QC if you do not check gear after it comes back.</p>
                <?= $stepBoxes($defaultSteps) ?>
                <button class="btn btn-primary" type="submit">Save default steps</button>
            </form>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h3 class="card-title">Steps for one show</h3></div>
            <div class="card-body">
                <form method="get" action="<?= e(url('operations/settings')) ?>" class="row g-2 mb-3">
                    <div class="col"><label class="form-label" for="settingsShow">Show</label><select class="form-select" id="settingsShow" name="show_id" required><option value="">Choose show…</option>
                        <?php foreach (DB::all('SELECT id,name,start_at FROM projects WHERE deleted_at IS NULL ORDER BY start_at DESC,name LIMIT 1000') as $show): ?><option value="<?= (int)$show['id'] ?>" <?= (int)$show['id'] === $pid ? 'selected' : '' ?>><?= e($show['name'] . ' · ' . fmt_date($show['start_at'])) ?></option><?php endforeach; ?>
                    </select></div>
                    <div class="col-auto align-self-end"><button class="btn">Open</button></div>
                </form>
                <?php if ($project): ?>
                <form method="post">
                    <?= csrf_field() ?><input type="hidden" name="action" value="show_steps"><input type="hidden" name="show_id" value="<?= (int)$pid ?>">
                    <p class="text-secondary mb-2"><?= $custom ? 'This show has its own steps.' : 'This show uses the default steps.' ?>
                        <?= $started ? 'Scanning has started, so its steps can no longer change.' : 'Steps can change until the first scan.' ?></p>
                    <?= $stepBoxes($showSteps, $started) ?>
                    <?php if (!$started): ?>
                    <div class="d-flex gap-2">
                        <button class="btn btn-primary" type="submit">Save show steps</button>
                        <?php if ($custom): ?><button class="btn" type="submit" name="use_default" value="1">Use default steps</button><?php endif; ?>
                    </div>
                    <?php endif; ?>
                </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-12">
        <div class="card">
            <div class="card-header"><h3 class="card-title">Operation cards</h3></div>
            <form method="post" class="card-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="card_barcodes"><input type="hidden" name="card_barcodes" value="0">
                <label class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" name="card_barcodes" value="1"<?= projects_operation_card_barcodes_enabled() ? ' checked' : '' ?>><span class="form-check-label">Show item barcodes on operation cards</span></label>
                <p class="text-secondary small">Adds a small barcode of each product’s stock tag or SKU to the Pull / Pick / Dispatch / Return / QC cards using the organisation’s default barcode type. Dense barcodes may extend beyond the card; scroll horizontally or use the fullscreen single-product view. Values that cannot be encoded in that type are shown without a barcode. Screen size, symbol density and scanner settings can affect scanning; use the stock label or type the identifier if needed.</p>
                <button class="btn btn-primary" type="submit">Save</button>
            </form>
        </div>
    </div>
    <div class="col-12">
        <div class="card">
            <div class="card-header"><h3 class="card-title">Kitchen display (KDS) view</h3></div>
            <form method="post" class="card-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="kds_view"><input type="hidden" name="kds_view" value="0">
                <label class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" name="kds_view" value="1"<?= projects_operation_kds_enabled() ? ' checked' : '' ?>><span class="form-check-label">Offer a hidden KDS view on the fullscreen Pick screen</span></label>
                <p class="text-secondary small">For crew who have worked on a fast-food kitchen display. Each category becomes a ticket with a running timer; tickets bump off the rail when every line is picked and can be recalled. It is only a different way of showing the same pick: scanning, counts, receipts and stock are unchanged. Off by default so new students see the simpler One item and All cards views.</p>
                <button class="btn btn-primary" type="submit">Save</button>
            </form>
        </div>
    </div>
    <div class="col-12">
        <div class="card">
            <div class="card-header"><h3 class="card-title">How operations work</h3></div>
            <div class="card-body text-secondary">
                <ul class="mb-0">
                    <li>Each step has its own page in the Operations menu, so you always know which step you are scanning for.</li>
                    <li>Scan or search an item to count it. Items can be scanned in any order — scanning Return for something that was never picked marks it picked and returned.</li>
                    <li>You can finish and print a receipt at any time; the rest can be scanned later.</li>
                    <li>Return is always on because it releases the stock back to the shop.</li>
                    <?php if (can('projects.settings')): ?><li>Automatic show status changes after each step are set in <a href="<?= e(url('projects/settings', ['tab' => 'operations'])) ?>">Projects › Settings › Operations</a>.</li><?php endif; ?>
                </ul>
            </div>
        </div>
    </div>
</div>
