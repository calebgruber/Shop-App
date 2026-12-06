<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_custom.php';
if (!can('reports.view') || !can('reports.templates')) {
    abort(403);
}
$id = !empty($GLOBALS['APP_ROUTE']['ids']) ? route_id() : (int_in('id', null, 'get') ?? 0);
$saved = $id ? custom_report_get($id) : null;
$datasets = array_filter(custom_report_datasets(), fn ($d) => can($d['permission']));
$datasetKey = $saved['definition']['dataset'] ?? str_in('dataset', 40, 'get');
if (!isset($datasets[$datasetKey])) {
    if ($saved || !$datasets) {
        abort(403);
    }
    $datasetKey = array_key_first($datasets);
}
$definition = $saved['definition'] ?? ['dataset' => $datasetKey, 'logic' => 'ALL', 'fields' => ['id'], 'conditions' => [], 'limit' => 500, 'template' => 'builtin:pull-sheet'];
$name = $saved['name'] ?? '';
$error = '';
if ($saved) {
    try {
        $query = custom_report_query($definition);
        if (count($query['columns']) !== count($definition['fields']) || !isset(custom_report_templates()[$definition['template']])) {
            throw new InvalidArgumentException('This report contains unavailable fields or a restricted template.');
        }
    } catch (InvalidArgumentException $ex) {
        page(['title' => 'Report unavailable for editing', 'menu' => 'custom', 'back' => url('reports/custom')]);
        echo '<div class="alert alert-warning">This saved report references restricted fields, conditions or a template. Restore the necessary permissions or enable financial values before editing. Its saved definition has not been changed.</div>';
        return;
    }
}
if (is_post()) {
    if (!csrf_valid()) {
        abort(419);
    }
    try {
        $name = str_in('name', 190);
        if ($name === '') {
            throw new InvalidArgumentException('Enter a report name.');
        }
        $conditions = input('conditions');
        if (!is_array($conditions) || count($conditions) > 12) {
            throw new InvalidArgumentException('Maximum 12 conditions.');
        }
        $conditions = array_values(array_filter($conditions, fn ($c) => !is_array($c) || ($c['field'] ?? '') !== ''));
        $definition = custom_report_definition(['dataset' => input('dataset'), 'logic' => input('logic'), 'fields' => input('fields'),
            'conditions' => $conditions, 'limit' => input('limit'), 'template' => input('template')]);
        $query = custom_report_query($definition);
        if (count($query['columns']) !== count($definition['fields']) || !isset(custom_report_templates()[$definition['template']])) {
            throw new InvalidArgumentException('Choose only currently permitted fields and templates.');
        }
        $savedId = DB::transaction(function () use ($id, $name, $definition) {
            $fields = ['name' => $name, 'definition_json' => json_encode($definition, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
            if ($id) {
                $current = DB::one('SELECT version FROM custom_reports WHERE id=? AND created_by=? FOR UPDATE', [$id, auth_id()]) ?? abort(404);
                if ((int) $current['version'] !== int_in('version')) {
                    throw new InvalidArgumentException('Someone changed this report. Reload before editing again.');
                }
                DB::update('custom_reports', $fields + ['version' => (int) $current['version'] + 1], ['id' => $id, 'created_by' => auth_id()]);
                $savedId = $id;
            } else {
                $savedId = DB::insert('custom_reports', $fields + ['created_by' => auth_id()]);
            }
            audit($id ? 'custom-report.update' : 'custom-report.create', 'custom_report', $savedId, ['name' => $name]);
            return $savedId;
        });
        flash('success', 'Report saved.');
        redirect('reports/custom/' . $savedId . '/run');
    } catch (InvalidArgumentException $ex) {
        // Never reflect raw rejected predicates or hidden field names into HTML.
        $error = $ex->getMessage();
        $definition = $saved['definition'] ?? ['dataset' => $datasetKey, 'logic' => 'ALL', 'fields' => ['id'], 'conditions' => [], 'limit' => 500, 'template' => 'builtin:pull-sheet'];
    }
}
$fields = custom_report_fields($datasets[$datasetKey]);
$templates = custom_report_templates();
page(['title' => $id ? 'Edit custom report' : 'New custom report', 'pretitle' => 'Reports', 'menu' => 'custom', 'back' => url('reports/custom')]);
?>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if (!$id): ?><form method="get" class="card card-body mb-3"><label class="form-label" for="report-dataset">Dataset</label><div class="d-flex gap-2"><select class="form-select" name="dataset" id="report-dataset"><?php foreach ($datasets as $key => $dataset): ?><option value="<?= e($key) ?>" <?= $datasetKey === $key ? 'selected' : '' ?>><?= e($dataset['label']) ?></option><?php endforeach; ?></select><button class="btn" type="submit">Choose dataset</button></div></form><?php endif; ?>
<form method="post" class="card card-body">
<?= csrf_field() ?><input type="hidden" name="version" value="<?= (int) ($saved['version'] ?? 1) ?>"><input type="hidden" name="dataset" value="<?= e($datasetKey) ?>">
<label class="form-label" for="report-name">Report name</label><input class="form-control mb-3" id="report-name" name="name" maxlength="190" value="<?= e($name) ?>" required>
<fieldset class="mb-3"><legend class="h3">Included fields · <?= e($datasets[$datasetKey]['label']) ?></legend>
<?php foreach ($fields as $key => $field): ?><label class="form-check form-check-inline"><input class="form-check-input" name="fields[]" type="checkbox" value="<?= e($key) ?>" <?= in_array($key, $definition['fields'], true) ? 'checked' : '' ?>><span class="form-check-label"><?= e($field['label']) ?></span></label><?php endforeach; ?>
<p class="text-secondary small mt-2">Fields appear in dataset order. Select at least one. Unavailable financial fields and predicates cannot be selected.</p></fieldset>
<label class="form-label" for="report-logic">Match conditions</label><select class="form-select mb-3" name="logic" id="report-logic"><?php foreach (['ALL', 'ANY'] as $logic): ?><option <?= $definition['logic'] === $logic ? 'selected' : '' ?>><?= $logic ?></option><?php endforeach; ?></select>
<p class="small text-secondary">Leave unused condition fields blank. Numbers use a decimal point; booleans use 0 or 1; dates use YYYY-MM-DD HH:MM:SS. Text matching treats % and _ literally.</p>
<div class="table-responsive"><table class="table"><thead><tr><th>Field</th><th>Operator</th><th>Value</th></tr></thead><tbody>
<?php for ($i = 0; $i < 12; $i++): $condition = $definition['conditions'][$i] ?? ['field' => '', 'operator' => 'eq', 'value' => '']; ?>
<tr><td><select class="form-select report-condition-field" name="conditions[<?= $i ?>][field]" aria-label="Condition <?= $i + 1 ?> field"><option value="">Unused</option><?php foreach ($fields as $key => $field): ?><option value="<?= e($key) ?>" <?= $condition['field'] === $key ? 'selected' : '' ?>><?= e($field['label']) ?></option><?php endforeach; ?></select></td>
<td><select class="form-select report-condition-operator" name="conditions[<?= $i ?>][operator]" aria-label="Condition <?= $i + 1 ?> operator"><?php foreach (custom_report_operators(isset($fields[$condition['field']]) ? $fields[$condition['field']]['type'] : 'text') as $op => $label): ?><option value="<?= e($op) ?>" <?= $condition['operator'] === $op ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></td>
<td><input class="form-control" name="conditions[<?= $i ?>][value]" maxlength="500" value="<?= e($condition['value']) ?>" aria-label="Condition <?= $i + 1 ?> value"></td></tr>
<?php endfor; ?></tbody></table></div>
<div class="row g-3 mb-3"><div class="col-md-4"><label class="form-label" for="report-limit">Row cap (1–2,000)</label><input class="form-control" id="report-limit" name="limit" type="number" min="1" max="2000" value="<?= (int) $definition['limit'] ?>" required></div>
<div class="col-md-8"><label class="form-label" for="report-template">Print / PDF template</label><select class="form-select" id="report-template" name="template"><?php foreach ($templates as $key => $label): ?><option value="<?= e($key) ?>" <?= $definition['template'] === (string) $key ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div></div>
<p class="text-secondary small">Document styles and block order are used with a generic selected-field table. The equipment block becomes the report table, totals count rows and show barcodes are skipped. Customize a copy in Templates to change headings, text, sizing and layout.</p>
<button class="btn btn-primary align-self-start" type="submit">Save report</button></form>
<script nonce="<?= e(csp_nonce()) ?>">
const reportOperators = <?= json_encode(array_map(fn ($field) => custom_report_operators($field['type']), $fields), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
document.querySelectorAll('.report-condition-field').forEach(field => field.addEventListener('change', () => {
    const select = field.closest('tr').querySelector('.report-condition-operator');
    const options = Object.entries(reportOperators[field.value] || reportOperators[Object.keys(reportOperators)[0]]);
    if (select.tomselect) {
        select.tomselect.clear(); select.tomselect.clearOptions();
        select.tomselect.addOptions(options.map(([value, text]) => ({value, text})));
        select.tomselect.setValue('eq'); select.tomselect.refreshOptions(false);
    } else {
        select.replaceChildren(...options.map(([value, label]) => {
            const option = document.createElement('option'); option.value = value; option.textContent = label; return option;
        }));
    }
}));
</script>
