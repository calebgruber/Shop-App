<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/_lib.php';
require_once __DIR__ . '/_documents.php';

/** SQL expressions and identifiers are application-owned, never supplied by a report. */
function custom_report_datasets(): array
{
    $field = static fn ($sql, $label, $type = 'text', $finance = false) => compact('sql', 'label', 'type', 'finance');
    return [
        'products' => ['label' => 'Inventory products', 'permission' => 'assets.view', 'from' => 'asset_types t LEFT JOIN asset_categories c ON c.id=t.category_id', 'where' => '1=1', 'order' => 't.id', 'fields' => [
            'id' => $field('t.id', 'ID', 'number'), 'name' => $field('t.name', 'Product'),
            'category' => $field('c.name', 'Category'), 'tracking_mode' => $field('t.tracking_mode', 'Tracking mode'),
            'mass_kg' => $field('t.mass_kg', 'Mass (kg)', 'number'),
            'day_rate' => $field('t.day_rate', 'Day rate', 'money', true), 'week_rate' => $field('t.week_rate', 'Week rate', 'money', true),
            'value' => $field('t.value', 'Replacement value', 'money', true),
        ]],
        'assets' => ['label' => 'Inventory stock', 'permission' => 'assets.view', 'from' => 'assets a JOIN asset_types t ON t.id=a.asset_type_id LEFT JOIN asset_categories c ON c.id=t.category_id LEFT JOIN locations l ON l.id=a.storage_location_id', 'where' => 'a.deleted_at IS NULL', 'order' => 'a.id', 'fields' => [
            'id' => $field('a.id', 'ID', 'number'), 'tag' => $field('a.tag', 'Tag'), 'product' => $field('t.name', 'Product'),
            'category' => $field('c.name', 'Category'), 'serial' => $field('a.serial', 'Serial'), 'location' => $field('l.name', 'Storage location'),
            'quantity' => $field('a.quantity', 'Quantity', 'number'), 'archived' => $field('a.archived', 'Archived', 'boolean'),
            'value' => $field('COALESCE(a.value,t.value)', 'Replacement value', 'money', true),
            'day_rate' => $field('COALESCE(a.day_rate,t.day_rate)', 'Day rate', 'money', true),
            'week_rate' => $field('COALESCE(a.week_rate,t.week_rate)', 'Week rate', 'money', true),
        ]],
        'shows' => ['label' => 'Shows', 'permission' => 'projects.view', 'from' => 'projects p LEFT JOIN project_statuses s ON s.id=p.status_id LEFT JOIN locations l ON l.id=p.location_id', 'where' => 'p.deleted_at IS NULL', 'order' => 'p.id', 'fields' => [
            'id' => $field('p.id', 'ID', 'number'), 'name' => $field('p.name', 'Show'), 'contact' => $field('p.contact_name', ProductionContact::label()),
            'status' => $field('s.name', 'Status'), 'location' => $field('l.name', 'Location'),
            'start_at' => $field('p.start_at', 'Start', 'datetime'), 'end_at' => $field('p.end_at', 'End', 'datetime'),
            'archived' => $field('p.archived', 'Archived', 'boolean'),
        ]],
        'maintenance' => ['label' => 'Maintenance jobs', 'permission' => 'maintenance.view', 'from' => 'maintenance_jobs j LEFT JOIN maintenance_statuses s ON s.id=j.status_id', 'where' => 'j.deleted_at IS NULL', 'order' => 'j.id', 'fields' => [
            'id' => $field('j.id', 'ID', 'number'), 'title' => $field('j.title', 'Title'), 'status' => $field('s.name', 'Status'),
            'priority' => $field('j.priority', 'Priority', 'number'), 'due_at' => $field('j.due_at', 'Due', 'datetime'),
            'created_at' => $field('j.created_at', 'Created', 'datetime'), 'blocking' => $field('j.block_assets', 'Blocks assets', 'boolean'),
        ]],
    ];
}

function custom_report_finance(): bool
{
    return values_enabled() && can('projects.finance');
}

function custom_report_fields(array $dataset): array
{
    return array_filter($dataset['fields'], fn ($f) => !$f['finance'] || custom_report_finance());
}

function custom_report_operators(string $type): array
{
    $base = ['eq' => 'equals', 'ne' => 'does not equal', 'null' => 'is NULL / missing', 'not_null' => 'is not NULL'];
    return $base + match ($type) {
        'text' => ['contains' => 'contains', 'starts' => 'starts with'],
        'boolean' => [],
        default => ['gt' => 'greater / after', 'gte' => 'at least / on or after', 'lt' => 'less / before', 'lte' => 'at most / on or before'],
    };
}

/** Validate structure without altering saved definitions when permissions change. */
function custom_report_definition(mixed $raw): array
{
    $datasets = custom_report_datasets();
    if (!is_array($raw) || !is_string($raw['dataset'] ?? null) || !isset($datasets[$raw['dataset']])
        || !in_array($raw['logic'] ?? '', ['ALL', 'ANY'], true)
        || !is_array($raw['fields'] ?? null) || !array_is_list($raw['fields']) || count($raw['fields']) < 1 || count($raw['fields']) > 20
        || !is_array($raw['conditions'] ?? null) || !array_is_list($raw['conditions']) || count($raw['conditions']) > 12
        || !is_string($raw['template'] ?? null) || !preg_match('/^(builtin:[a-z-]+|[1-9][0-9]{0,9})$/D', $raw['template'])) {
        throw new InvalidArgumentException('Choose a dataset, fields, ALL/ANY logic and a document template (maximum 12 conditions).');
    }
    $dataset = $datasets[$raw['dataset']];
    $fields = [];
    foreach ($raw['fields'] as $key) {
        if (!is_string($key) || !isset($dataset['fields'][$key]) || in_array($key, $fields, true)) {
            throw new InvalidArgumentException('Unsupported or duplicate report field.');
        }
        $fields[] = $key;
    }
    $conditions = [];
    foreach ($raw['conditions'] as $condition) {
        if (!is_array($condition) || !is_string($condition['field'] ?? null) || !isset($dataset['fields'][$condition['field']])
            || !is_string($condition['operator'] ?? null)) {
            throw new InvalidArgumentException('Unsupported condition field.');
        }
        $type = $dataset['fields'][$condition['field']]['type'];
        $op = $condition['operator'];
        if (!isset(custom_report_operators($type)[$op])) {
            throw new InvalidArgumentException('Unsupported operator for this field type.');
        }
        $value = $condition['value'] ?? '';
        if (!is_scalar($value) || strlen((string) $value) > 500) {
            throw new InvalidArgumentException('Condition values must be simple text up to 500 bytes.');
        }
        $value = (string) $value;
        if (!in_array($op, ['null', 'not_null'], true)) {
            if (in_array($type, ['number', 'money'], true)) {
                if (!preg_match('/^-?[0-9]{1,12}(?:\.[0-9]{1,6})?$/D', $value)) {
                    throw new InvalidArgumentException('Enter a valid numeric condition.');
                }
            } elseif ($type === 'boolean' && !in_array($value, ['0', '1'], true)) {
                throw new InvalidArgumentException('Boolean conditions use 0 or 1.');
            } elseif ($type === 'datetime') {
                $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value);
                if (!$date || $date->format('Y-m-d H:i:s') !== $value) {
                    throw new InvalidArgumentException('Date/time conditions use YYYY-MM-DD HH:MM:SS.');
                }
            }
        } else {
            $value = '';
        }
        $conditions[] = ['field' => $condition['field'], 'operator' => $op, 'value' => $value];
    }
    $limit = document_number($raw['limit'] ?? 500, 1, 2000);
    return ['dataset' => $raw['dataset'], 'logic' => $raw['logic'], 'fields' => $fields, 'conditions' => $conditions, 'limit' => $limit, 'template' => $raw['template']];
}

/** Re-authorize at execution. Finance predicates are rejected, not silently removed. */
function custom_report_query(array $raw): array
{
    $definition = custom_report_definition($raw);
    $dataset = custom_report_datasets()[$definition['dataset']];
    if (!can('reports.view') || !can($dataset['permission'])) {
        throw new InvalidArgumentException('You do not have permission for this dataset.');
    }
    $available = custom_report_fields($dataset);
    $fields = array_values(array_filter($definition['fields'], fn ($key) => isset($available[$key])));
    if (!$fields) {
        throw new InvalidArgumentException('This report has no currently permitted fields.');
    }
    $params = [];
    $clauses = [];
    $operators = ['eq' => '=', 'ne' => '<>', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='];
    foreach ($definition['conditions'] as $condition) {
        if (!isset($available[$condition['field']])) {
            throw new InvalidArgumentException('This report uses a restricted condition. Restore permission before running it.');
        }
        $sql = $available[$condition['field']]['sql'];
        $op = $condition['operator'];
        if (in_array($op, ['null', 'not_null'], true)) {
            $clauses[] = "$sql IS " . ($op === 'not_null' ? 'NOT ' : '') . 'NULL';
        } elseif (isset($operators[$op])) {
            $clauses[] = "$sql {$operators[$op]} ?";
            $params[] = $condition['value'];
        } else {
            // Explicit escape character avoids dependence on MySQL backslash modes.
            $value = strtr($condition['value'], ['!' => '!!', '%' => '!%', '_' => '!_']);
            $clauses[] = "$sql LIKE ? ESCAPE '!'";
            $params[] = ($op === 'contains' ? '%' : '') . $value . '%';
        }
    }
    $select = array_map(fn ($key) => $available[$key]['sql'] . ' AS `' . $key . '`', $fields);
    $where = $clauses ? ' AND (' . implode($definition['logic'] === 'ALL' ? ' AND ' : ' OR ', $clauses) . ')' : '';
    $sql = 'SELECT ' . implode(',', $select) . ' FROM ' . $dataset['from'] . ' WHERE ' . $dataset['where'] . $where
        . ' ORDER BY ' . $dataset['order'] . ' LIMIT ' . ($definition['limit'] + 1);
    $columns = [];
    foreach ($fields as $key) {
        $columns[$key] = ['label' => $available[$key]['label'], 'type' => $available[$key]['type'] === 'boolean' ? 'number' : $available[$key]['type'], 'class' => ''];
    }
    return compact('sql', 'params', 'columns', 'definition');
}

function custom_report_get(int $id): array
{
    $row = DB::one('SELECT * FROM custom_reports WHERE id=? AND created_by=?', [$id, auth_id()]) ?? abort(404);
    $row['definition'] = custom_report_definition(json_decode($row['definition_json'], true));
    return $row;
}

function custom_report_run(array $raw): array
{
    $query = custom_report_query($raw);
    $rows = DB::all($query['sql'], $query['params']);
    $capped = count($rows) > $query['definition']['limit'];
    return ['columns' => $query['columns'], 'rows' => array_slice($rows, 0, $query['definition']['limit']),
        'totals' => null, 'summary' => [], 'chart' => null, 'note' => $capped ? 'Row cap reached. Narrow your conditions to see all matching records.' : ''];
}

function custom_report_document(array $result, string $name): array
{
    return ['mode' => 'report', 'show' => $name, 'business' => setting('business.name', 'RMS'), 'business_address' => setting('business.address', ''),
        'reference' => 'Generated ' . date('Y-m-d H:i:s'), 'columns' => $result['columns'], 'rows' => $result['rows'], 'note' => $result['note']];
}

function custom_report_templates(): array
{
    $templates = [];
    foreach (document_visible_kinds() as $kind => $label) {
        $templates['builtin:' . $kind] = $label;
    }
    foreach (DB::all('SELECT id,name,kind FROM document_templates ORDER BY name') as $template) {
        if (isset(document_visible_kinds()[$template['kind']])) {
            $templates[(string) $template['id']] = $template['name'];
        }
    }
    return $templates;
}
