<?php
defined('APP_ROOT') || exit;
require_once APP_ROOT . '/modules/reports/_documents.php';
$physicalTemplateKey = can('reports.view') ? (str_in('template', 80, 'get') ?: 'builtin:pull-sheet') : 'builtin:pull-sheet';
$physicalTemplate = document_template($physicalTemplateKey);
$physicalDefinition = document_definition($physicalTemplate['definition']);
$physicalStyles = $physicalDefinition['styles'];
$physicalSizing = [];
foreach ($physicalDefinition['blocks'] as $block) {
    $physicalSizing[$block['type']] ??= $block;
}
$physicalBlockStyle = static fn (string $type): string => document_block_style($physicalSizing[$type] ?? ['type' => $type], $physicalStyles);
$physicalFont = static fn (string $type): float => (float)(($physicalSizing[$type]['sizing']['text_size'] ?? 0) ?: $physicalStyles['size']);
$physicalLines = project_asset_lines($project);
$physicalGroups = [];
$physicalMass = 0.0;
$physicalCategories = [];
foreach (DB::all('SELECT id,name,parent_id FROM asset_categories') as $physicalCategory) {
    $physicalCategories[(int)$physicalCategory['id']] = $physicalCategory;
}
foreach ($physicalLines as $line) {
    $physicalGroups[document_main_category($physicalCategories, (int)($line['category_id'] ?? 0))][] = $line;
    $physicalMass += (float)$line['eff_mass_kg'] * (int)$line['quantity'];
}
uksort($physicalGroups, 'strnatcasecmp');
page([
    'title'=>'Physical pick list – '.$project['name'],
    'back'=>url('projects/shows/'.$pid,['tab'=>'order']),
    'menu'=>'shows',
]);
?>
<style><?= file_get_contents(APP_ROOT . '/modules/reports/documents.css') ?></style>
<div class="card">
    <div class="card-body document-paper document-<?= e($physicalStyles['layout']) ?>" style="font-family:<?= e($physicalStyles['font']) ?>;font-size:<?= (int)$physicalStyles['size'] ?>pt;text-align:<?= e($physicalStyles['align']) ?>;--doc-accent:<?= e($physicalStyles['accent']) ?>">
        <div class="d-print-none mb-3"><button class="btn btn-primary" type="button" data-print>Print pick list</button></div>
        <?php if (can('reports.view')): ?>
        <form method="get" action="<?= e(url('projects/shows/'.$pid)) ?>" class="d-print-none mb-3"><input type="hidden" name="pick_list" value="1"><label class="form-label" for="physical-template">Paperwork style template (physical allocations are unchanged)</label><select class="form-select" id="physical-template" name="template"><option value="builtin:pull-sheet" <?= $physicalTemplateKey === 'builtin:pull-sheet' ? 'selected' : '' ?>>Compact built-in</option><?php foreach (DB::all('SELECT id,name FROM document_templates ORDER BY name') as $styleTemplate): ?><option value="<?= (int)$styleTemplate['id'] ?>" <?= $physicalTemplateKey === (string)$styleTemplate['id'] ? 'selected' : '' ?>><?= e($styleTemplate['name']) ?></option><?php endforeach; ?></select><button class="btn mt-2" type="submit">Apply style</button><?php if (can('reports.templates')): ?> <a class="btn mt-2" href="<?= e(url('reports/templates/edit', ['template' => $physicalTemplateKey])) ?>">Edit style template</a><?php endif; ?></form>
        <?php endif; ?>
        <div class="document-content-block" style="<?= e($physicalBlockStyle('heading')) ?>">
        <?php if ($physicalStyles['layout'] === 'reference'): ?>
        <table class="document-business-header"><tr>
            <td style="<?= e(document_cell_style($physicalStyles, 'heading', $physicalFont('heading'))) ?>"><strong><?= e(setting('business.name', 'RMS')) ?></strong><br><?= nl2br_e(setting('business.address', '')) ?></td>
            <td style="text-align:center;<?= e(document_cell_style($physicalStyles, 'heading', $physicalFont('heading'))) ?>"><strong><?= e($project['name']) ?></strong></td>
            <td style="text-align:right;<?= e(document_cell_style($physicalStyles, 'heading', $physicalFont('heading'))) ?>"><h1>Physical pick list</h1><?= count($physicalLines) ?> items · <?= e(number_format($physicalMass,1)) ?> kg</td>
        </tr></table>
        <?php else: ?><h2>Physical pick list – <?= e($project['name']) ?></h2><?php endif; ?>
        </div>
        <div class="document-content-block" style="<?= e($physicalBlockStyle('details')) ?>"><p><?= e(projects_date_range($project['start_at'],$project['end_at'],true)) ?>
            <?= $project['location_name'] ? ' · '.e($project['location_name']) : '' ?>
            <?= $project['client_name'] ? ' · '.e($project['client_name']) : '' ?>
            · <?= count($physicalLines) ?> items · <?= e(number_format($physicalMass,1)) ?> kg
            <?php if ($project['deliver_at']): ?><br>Deliver: <?= e(fmt_date($project['deliver_at'],true)) ?><?php endif; ?>
            <?php if ($project['return_at']): ?> · Return: <?= e(fmt_date($project['return_at'],true)) ?><?php endif; ?>
        </p></div>
        <p class="d-print-none text-secondary">This list shows physical allocations, not the order revision or unprepared product demand.</p>
        <div class="document-content-block" style="<?= e($physicalBlockStyle('items')) ?>"><table style="table-layout:fixed;border-collapse:<?= $physicalStyles['cell_spacing'] ? 'separate' : 'collapse' ?>;border-spacing:<?= (int)$physicalStyles['cell_spacing'] ?>px">
            <colgroup><?php foreach ([5, 5, 15, 35, 15, 25] as $width): ?><col style="width:<?= $width ?>%"><?php endforeach; ?></colgroup>
            <?php $physicalHeader = static function () use ($physicalStyles, $physicalFont): void { ?><tr class="document-column-header"><?php foreach (['Out', 'In', 'Tag', 'Item', 'Serial', 'Comment'] as $i => $label): ?><th class="<?= $i < 2 ? 'document-center' : 'document-text-col' ?>" style="width:<?= [5, 5, 15, 35, 15, 25][$i] ?>%;<?= e(document_cell_style($physicalStyles, 'table_header', $physicalFont('items') * .9)) ?>background:<?= e($physicalStyles['table_header_background']) ?>;color:<?= e($physicalStyles['table_header_color']) ?>"><?= e($label) ?></th><?php endforeach; ?></tr><?php }; ?>
            <?php if ($physicalStyles['layout'] === 'legacy'): ?><thead><?php $physicalHeader(); ?></thead><?php endif; ?>
            <tbody>
            <?php $physicalRowIndex = 0; ?>
            <?php foreach ($physicalGroups as $category=>$rows): ?>
                <tr class="document-category"><th colspan="6" style="<?= e(document_cell_style($physicalStyles, 'category', $physicalFont('items') * .9)) ?>background:<?= e($physicalStyles['category_background']) ?>;color:<?= e($physicalStyles['category_color']) ?>"><?= e($category) ?> (<?= count($rows) ?>)</th></tr>
                <?php if ($physicalStyles['layout'] === 'reference') $physicalHeader(); ?>
                <?php foreach ($rows as $line): ?>
                    <?php $physicalBackground = $physicalStyles['alternate_rows'] && $physicalRowIndex++ % 2 ? $physicalStyles['alternate_background'] : $physicalStyles['row_background']; ?>
                    <tr class="document-item"><?php foreach (['☐', '☐', $line['tag'], $line['type_name'] . ' × ' . (int)$line['quantity'], $line['serial'], $line['comment']] as $i => $value): ?><td class="<?= $i < 2 ? 'document-center' : 'document-text-col' ?>" style="<?= e(document_cell_style($physicalStyles, 'item', $physicalFont('items') * .9)) ?>background:<?= e($physicalBackground) ?>"><?= e($value) ?></td><?php endforeach; ?></tr>
                <?php endforeach; ?>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if (!$physicalLines): ?><p>No physical allocations.</p><?php endif; ?>
        <?php if ($project['delivery_notes']): ?><div class="document-content-block" style="<?= e($physicalBlockStyle('text')) ?>"><p><strong>Delivery notes:</strong> <?= nl2br_e($project['delivery_notes']) ?></p></div><?php endif; ?>
        <div class="document-content-block" style="<?= e($physicalBlockStyle('signature')) ?>"><p>Picked by: ____________________ &nbsp; Checked by: ____________________</p></div>
    </div>
</div>
