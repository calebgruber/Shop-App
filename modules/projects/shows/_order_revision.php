<?php
defined('APP_ROOT') || exit;

/** Quantity-only comparison metadata; never change the frozen snapshot or carry prices forward. */
function projects_order_revision_comparison(int $projectId, ?int $revisionNumber = null): ?array
{
    $previous = $revisionNumber === null
        ? DB::one('SELECT revision_number,snapshot_json FROM project_order_revisions WHERE project_id=? ORDER BY revision_number DESC LIMIT 1', [$projectId])
        : DB::one('SELECT revision_number,snapshot_json FROM project_order_revisions WHERE project_id=? AND revision_number<? ORDER BY revision_number DESC LIMIT 1', [$projectId, $revisionNumber]);
    if (!$previous) {
        return null;
    }
    $snapshot = json_decode($previous['snapshot_json'], true, 512, JSON_THROW_ON_ERROR);
    $fields = array_flip(['asset_type_id', 'name', 'description', 'category_name', 'category_id', 'product_code', 'required_quantity', 'spare_quantity', 'quantity']);
    return ['revision_number' => (int) $previous['revision_number'],
        'lines' => array_map(fn ($line) => array_intersect_key($line, $fields), $snapshot['lines'])];
}

/** Display rows include zero-count removals, but are never used as editable or financial order data. */
function projects_order_quantity_changes(array $lines, ?array $comparison): array
{
    $previous = array_column($comparison['lines'] ?? [], null, 'asset_type_id');
    $rows = [];
    foreach ($lines as $line) {
        $id = $line['asset_type_id'];
        $required = (int) ($line['required_quantity'] ?? 0);
        $spare = (int) ($line['spare_quantity'] ?? 0);
        $row = array_intersect_key($line, array_flip(['asset_type_id', 'name', 'description', 'category_name', 'category_id', 'product_code']));
        $row += ['required_quantity' => $required, 'spare_quantity' => $spare, 'quantity' => $required + $spare];
        if ($comparison !== null) {
            $row['required_delta'] = $required - (int) ($previous[$id]['required_quantity'] ?? 0);
            $row['spare_delta'] = $spare - (int) ($previous[$id]['spare_quantity'] ?? 0);
            $row['quantity_delta'] = $row['required_delta'] + $row['spare_delta'];
            if (!$required && !$spare && $row['quantity_delta'] < 0) {
                $row['removed'] = true;
            }
        }
        $rows[] = $row;
        unset($previous[$id]);
    }
    foreach ($previous as $line) {
        $required = (int) ($line['required_quantity'] ?? 0);
        $spare = (int) ($line['spare_quantity'] ?? 0);
        if ($required || $spare) {
            $rows[] = array_intersect_key($line, array_flip(['asset_type_id', 'name', 'description', 'category_name', 'category_id', 'product_code']))
                + ['required_quantity' => 0, 'spare_quantity' => 0, 'quantity' => 0,
                    'required_delta' => -$required, 'spare_delta' => -$spare, 'quantity_delta' => -$required - $spare, 'removed' => true];
        }
    }
    return $rows;
}

function projects_order_quantity_label(int $quantity, ?int $delta = null): string
{
    return (string) $quantity . ($delta ? ' (' . ($delta > 0 ? '+' : '') . $delta . ')' : '');
}

function projects_order_comparison_snapshot(array $snapshot, int $projectId, ?int $revisionNumber = null): array
{
    $snapshot['comparison'] = projects_order_revision_comparison($projectId, $revisionNumber);
    $snapshot['quantity_changes'] = projects_order_quantity_changes($snapshot['lines'], $snapshot['comparison']);
    return $snapshot;
}
