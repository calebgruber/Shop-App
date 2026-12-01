<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

if (is_post()) {
    $ids = ids_in('ids');
    $action = enum_in('bulk_action', ['archive', 'unarchive', 'group', 'delete'], '');
    if ($action === 'delete' && !is_admin()) {
        abort(403, 'Only administrators can bulk delete stock.');
    }
    if (!$ids || !$action) {
        flash('warning', 'Select some assets and an action first.');
        back('assets/types');
    }
    $ids = array_map('intval', array_column(DB::all('SELECT id FROM assets WHERE deleted_at IS NULL AND id IN (' . implode(',', $ids) . ')'), 'id'));
    if ($action === 'group') {
        require_perm('assets.edit');
        $group = DB::one('SELECT * FROM asset_groups WHERE id = ?', [id_in('group_id') ?? 0]);
        if (!$group) {
            flash('danger', 'Choose a package to add the stock to.');
            back('assets/types');
        }
        $added = 0;
        foreach ($ids as $aid) {
            $added += DB::run('INSERT IGNORE INTO asset_group_items (group_id, asset_id) VALUES (?, ?)', [(int) $group['id'], $aid])->rowCount();
        }
        audit('asset_group.add_assets', 'asset_group', (int) $group['id'], ['assets' => $ids]);
        flash('success', $added . ' asset' . ($added === 1 ? '' : 's') . ' added to ' . $group['name'] . '.');
    } elseif ($action === 'delete') {
        $selected = count(ids_in('ids'));
        $deleted = 0;
        foreach ($ids as $aid) {
            $deleted += assets_change_stock_state($aid, 'delete') ? 1 : 0;
        }
        $skipped = $selected - $deleted;
        flash($skipped ? 'warning' : 'success', $deleted . ' stock record' . ($deleted === 1 ? '' : 's') . ' deleted'
            . ($skipped ? ', ' . $skipped . ' skipped (already deleted, or still prepared / picked on a show).' : '.'));
    } else {
        require_perm('assets.delete');
        $changed = 0;
        foreach ($ids as $aid) {
            $changed += assets_change_stock_state($aid, $action) ? 1 : 0;
        }
        flash($changed === count($ids) ? 'success' : 'warning', $changed . ' stock record(s) ' . $action . 'd. Prepared / picked stock must be returned before archiving.');
    }
    back('assets/types');
}

// Stock is listed under each product; the old stock list now forwards to the product catalogue.
$typeId = (int) query('type', 0);
if ($typeId > 0) {
    redirect('assets/types/' . $typeId, ['tab' => 'assets']);
}
$forward = array_filter([
    'q'        => trim((string) query('q', '')),
    'category' => (int) query('category', 0) ?: null,
], fn ($v) => $v !== '' && $v !== null);
redirect('assets/types', $forward);
