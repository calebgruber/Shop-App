<?php
/**
 * POST sub-actions for a single project (included by shows/view.php).
 * Every branch checks its permission, validates, audits and redirects.
 *
 * @var array $project
 * @var int   $pid
 */
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

$action = (string) input('action', '');
$backTab = input('tab') === 'assets' ? 'order' : enum_in('tab', ['overview', 'order', 'finance', 'notes', 'files', 'log'], 'overview');
$back = function (string $tab = '') use ($pid, $backTab): never {
    $tab = $tab ?: $backTab;
    $tab = $tab === 'assets' ? 'order' : $tab;
    redirect('projects/shows/' . $pid, $tab === 'overview' ? [] : ['tab' => $tab]);
};
$defaultAssignment = fn () => DB::value('SELECT id FROM assignment_statuses ORDER BY sort_order, id LIMIT 1') ?: null;

$receiptedAssets = function () use ($pid): array {
    $ids = [];
    foreach (DB::all('SELECT asset_id,receipt_json FROM project_asset_operations WHERE project_id=?', [$pid]) as $operation) {
        $ids[(int) $operation['asset_id']] = true;
        $receipt = json_decode($operation['receipt_json'], true);
        foreach (is_array($receipt['allocations'] ?? null) ? $receipt['allocations'] : [] as $allocation) {
            if (is_array($allocation) && (int) ($allocation['asset_id'] ?? 0) > 0) {
                $ids[(int) $allocation['asset_id']] = true;
            }
        }
    }
    return $ids;
};

$resolveLegacyAssetTags = static function (array $ids, array $tags, array &$warnings): array {
    foreach (array_slice(array_unique($tags), 0, 200) as $tag) {
        $hits = DB::all(
            'SELECT DISTINCT a.id FROM assets a LEFT JOIN asset_barcodes b ON b.asset_id = a.id
              WHERE a.deleted_at IS NULL AND (a.tag = :t1 OR b.value = :t2) LIMIT 2',
            ['t1' => $tag, 't2' => $tag]
        );
        if (count($hits) === 1) {
            $ids[] = (int) $hits[0]['id'];
        } elseif ($hits) {
            $warnings[] = 'Tag/barcode “' . $tag . '” matches multiple assets; use Operations instead.';
        } else {
            $warnings[] = 'No asset found with tag/barcode “' . $tag . '”.';
        }
    }
    $ids = array_values(array_unique($ids));
    sort($ids, SORT_NUMERIC);
    return $ids;
};

/** Load a child row and make sure it belongs to this project. */
$owned = function (string $table, string $key) use ($pid): array {
    DB::assertIdent($table);
    $id = id_in($key);
    $row = $id ? DB::one('SELECT * FROM `' . $table . '` WHERE id = ? AND project_id = ?', [$id, $pid]) : null;
    return $row ?? abort(404);
};

if ($action === 'assets_add') {
    require_perm('projects.assets');
    flash('warning', 'Add products to the order, then prepare stock through Operations.');
    $back('order');
}

switch ($action) {
    /* ---------------------------------------------------------------- project */
    case 'status':
        require_perm('projects.edit');
        $sid = id_in('status_id');
        $status = $sid ? DB::one('SELECT id,name,assets_released FROM project_statuses WHERE id=?', [$sid]) : null;
        if (!$status) {
            fail_back(['status_id' => 'Please choose a status.']);
        }
        $changedStatus = DB::transaction(function () use ($pid,$status) {
            DB::one('SELECT id FROM projects WHERE id=? FOR UPDATE',[$pid]);
            if ($status['assets_released'] && projects_order_has_outstanding($pid)) {
                return false;
            }
            DB::update('projects', ['status_id' => $status['id']], ['id' => $pid]);
            return true;
        });
        if (!$changedStatus) {
            flash('warning','Complete pick, dispatch and return for all prepared stock before releasing this show.');
            $back();
        }
        audit('project.status', 'project', $pid, ['from' => $project['status_name'], 'to' => $status['name']]);
        flash('success', 'Status changed to ' . $status['name'] . '.');
        $back();

    case 'archive':
    case 'unarchive':
        require_perm('projects.delete');
        DB::update('projects', ['archived' => $action === 'archive' ? 1 : 0], ['id' => $pid]);
        audit('project.' . $action, 'project', $pid);
        flash('success', $action === 'archive' ? 'Project archived.' : 'Project restored.');
        $back();

    case 'delete':
        require_perm('projects.delete');
        $deleted = DB::transaction(function () use ($pid) {
            DB::one('SELECT id FROM projects WHERE id=? FOR UPDATE',[$pid]);
            if (projects_order_has_outstanding($pid)) {
                return false;
            }
            DB::update('projects', ['deleted_at' => date('Y-m-d H:i:s')], ['id' => $pid]);
            return true;
        });
        if (!$deleted) {
            flash('warning','Complete pick, dispatch and return for all prepared stock before deleting this show.');
            $back();
        }
        audit('project.delete', 'project', $pid, ['name' => $project['name']]);
        flash('success', 'Project deleted.');
        redirect('projects/shows');

    case 'duplicate':
        require_perm('projects.create');
        $newId = DB::transaction(function () use ($pid) {
            assets_lock_identifiers();
            $src = DB::one('SELECT * FROM projects WHERE id = ?', [$pid]);
            $copy = array_intersect_key($src, array_flip([
                'parent_id', 'client_id', 'contact_name', 'location_id', 'manager_id', 'type_id', 'description',
                'start_at', 'end_at', 'deliver_at', 'return_at', 'invoice_notes', 'delivery_notes',
            ]));
            $copy['name'] = mb_substr('Copy of ' . $src['name'], 0, 190);
            $copy['status_id'] = DB::value('SELECT id FROM project_statuses ORDER BY sort_order, id LIMIT 1') ?: null;
            $copy['created_by'] = auth_id();
            $newId = DB::insert('projects', $copy);
            projects_order_header($newId,true);
            $orderLines = DB::all('SELECT * FROM project_order_lines WHERE project_id=?',[$pid]);
            if ($orderLines) {
                $header = projects_order_header($newId,true);
                foreach ($orderLines as $line) {
                    $line['project_id'] = $newId;
                    DB::insert('project_order_lines',$line);
                }
            }
            return $newId;
        });
        audit('project.duplicate', 'project', $pid, ['new_id' => $newId]);
        audit('project.create', 'project', (int) $newId, ['duplicated_from' => $pid]);
        flash('success', 'Project duplicated – you are now editing the copy.');
        redirect('projects/shows/' . $newId);

    /* ----------------------------------------------------------------- assets */
    case 'assets_add':
        require_perm('projects.assets');
        $ids = ids_in('asset_ids');
        $warnings = [];
        $tags = preg_split('/[\s,;]+/', text_in('tags', 5000), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (!$ids && !$tags) {
            flash('warning', 'Choose at least one asset or enter a tag.');
            $back('assets');
        }
        $as = $defaultAssignment();
        $added = [];
        projects_order_transaction(function () use ($ids,$tags,$pid,$project,$as,$resolveLegacyAssetTags,&$added,&$warnings) {
        assets_lock_identifiers();
        $ids = $resolveLegacyAssetTags($ids, $tags, $warnings);
        if (!$ids) {
            return;
        }
        DB::one('SELECT id FROM projects WHERE id=? FOR UPDATE',[$pid]);
        projects_order_header($pid,true);
        DB::one('SELECT project_id FROM project_orders WHERE project_id=? FOR UPDATE',[$pid]);
        foreach ($ids as $aid) {
            $asset = DB::one('SELECT a.id,a.tag,a.archived,a.quantity,t.tracking_mode FROM assets a JOIN asset_types t ON t.id=a.asset_type_id WHERE a.id=? AND a.deleted_at IS NULL FOR UPDATE', [$aid]);
            if (!$asset) {
                continue;
            }
            if (DB::value('SELECT 1 FROM project_assets WHERE project_id = ? AND asset_id = ?', [$pid, $aid])) {
                $warnings[] = $asset['tag'] . ' is already on this project.';
                continue;
            }
            $blocked = false;
            foreach (asset_open_jobs($aid) as $job) {
                if ($job['block_assets']) {
                    $blocked = true;
                    $warnings[] = $asset['tag'] . ' was NOT added – blocked by maintenance job “' . $job['title'] . '”.';
                } elseif ($job['flag_assets']) {
                    $warnings[] = $asset['tag'] . ' is flagged by maintenance job “' . $job['title'] . '”.';
                }
            }
            if ($blocked) {
                continue;
            }
            foreach (asset_clashes($aid, $project['start_at'], $project['end_at'], $pid) as $c) {
                $warnings[] = $asset['tag'] . ' clashes with “' . $c['name'] . '” (' . projects_date_range($c['start_at'], $c['end_at']) . ').';
            }
            if ($asset['archived']) {
                $warnings[] = $asset['tag'] . ' was not added: stock is archived.';
                continue;
            }
            if ($asset['tracking_mode'] !== 'untracked') {
                $occupied = projects_order_occupied_stock($aid,$project);
                if ($occupied + 1 > (int)$asset['quantity']) {
                    $warnings[] = $asset['tag'] . ' was not added: insufficient stock for overlapping shows.';
                    continue;
                }
            }
            DB::insert('project_assets', ['project_id' => $pid, 'asset_id' => $aid, 'assignment_status_id' => $as]);
            $added[] = $asset['tag'];
        }
        });
        if ($added) {
            audit('project.asset_add', 'project', $pid, ['tags' => $added]);
            flash('success', 'Added ' . count($added) . ' asset' . (count($added) === 1 ? '' : 's') . '.');
        }
        if ($warnings) {
            flash('warning', implode(' ', array_slice($warnings, 0, 15)) . (count($warnings) > 15 ? ' …and ' . (count($warnings) - 15) . ' more.' : ''));
        }
        $back('assets');

    case 'asset_status':
        require_perm('projects.assets');
        $line = $owned('project_assets', 'line_id');
        $sid = id_in('assignment_status_id');
        if ($sid && !DB::value('SELECT 1 FROM assignment_statuses WHERE id = ?', [$sid])) {
            abort(400);
        }
        $changed = DB::transaction(function () use ($pid,$line,$sid,$receiptedAssets) {
            DB::one('SELECT id FROM projects WHERE id=? FOR UPDATE',[$pid]);
            $current = DB::one('SELECT * FROM project_assets WHERE id=? AND project_id=? FOR UPDATE',[$line['id'],$pid]);
            if (!$current || (int)$current['prepared_quantity'] || (int)$current['picked_quantity'] || (int)$current['dispatched_quantity'] || (int)$current['returned_quantity'] || (int)$current['qc_quantity']
                || isset($receiptedAssets()[(int) $current['asset_id']])) {
                return false;
            }
            DB::update('project_assets', ['assignment_status_id' => $sid], ['id' => $line['id']]);
            return true;
        });
        if (!$changed) {
            flash('warning', 'Scanned allocations cannot be edited here.');
            $back('order');
        }
        audit('project.asset_status', 'project', $pid, ['line' => (int) $line['id'], 'status' => $sid ? DB::value('SELECT name FROM assignment_statuses WHERE id = ?', [$sid]) : null]);
        flash('success', 'Assignment status updated.');
        $back('assets');

    case 'asset_update':
        require_perm('projects.assets');
        $line = $owned('project_assets', 'line_id');
        $showPrices = $project['uses_finance'] && can('projects.finance');
        $custom = $showPrices ? dec_in('custom_price', null) : $line['custom_price'];
        $discount = $showPrices ? dec_in('discount_pct', 0.0) : (float)$line['discount_pct'];
        $errors = [];
        if ($custom !== null && $custom < 0) {
            $errors['custom_price'] = 'Price cannot be negative.';
        }
        if ($discount === null || $discount < 0 || $discount > 100) {
            $errors['discount_pct'] = 'Discount must be between 0 and 100%.';
        }
        if ($errors) {
            fail_back($errors);
        }
        $comment = str_in('comment', 255) ?: null;
        $changed = DB::transaction(function () use ($pid,$line,$custom,$discount,$comment,$showPrices,$receiptedAssets) {
            DB::one('SELECT id FROM projects WHERE id=? FOR UPDATE',[$pid]);
            $current = DB::one('SELECT * FROM project_assets WHERE id=? AND project_id=? FOR UPDATE',[$line['id'],$pid]);
            if (!$current || (int)$current['prepared_quantity'] || (int)$current['picked_quantity'] || (int)$current['dispatched_quantity'] || (int)$current['returned_quantity'] || (int)$current['qc_quantity']
                || isset($receiptedAssets()[(int) $current['asset_id']])) {
                return false;
            }
            DB::update('project_assets', [
                'custom_price' => $showPrices ? $custom : $current['custom_price'],
                'discount_pct' => $showPrices ? $discount : $current['discount_pct'],
                'comment' => $comment,
            ], ['id' => $line['id']]);
            return true;
        });
        if (!$changed) {
            flash('warning', 'Scanned allocations cannot be edited here.');
            $back('order');
        }
        audit('project.asset_update', 'project', $pid, ['line' => (int) $line['id'], 'custom_price' => $custom, 'discount' => $discount]);
        flash('success', 'Asset line updated.');
        $back('assets');

    case 'asset_remove':
        require_perm('projects.assets');
        $line = $owned('project_assets', 'line_id');
        $removed = DB::transaction(function () use ($pid,$line,$receiptedAssets) {
            assets_lock_identifiers();
            DB::one('SELECT id FROM projects WHERE id=? FOR UPDATE',[$pid]);
            projects_order_header($pid,true);
            DB::one('SELECT project_id FROM project_orders WHERE project_id=? FOR UPDATE',[$pid]);
            $current = DB::one('SELECT * FROM project_assets WHERE id=? AND project_id=? FOR UPDATE',[$line['id'],$pid]);
            if (!$current || (int)$current['prepared_quantity'] || (int)$current['picked_quantity'] || (int)$current['dispatched_quantity'] || (int)$current['returned_quantity'] || (int)$current['qc_quantity']
                || isset($receiptedAssets()[(int) $current['asset_id']])) {
                flash('warning','Scanned allocations cannot be removed: their counters and immutable receipts must be retained.');
                return false;
            }
            DB::delete('project_assets', ['id' => $line['id']]);
            return true;
        });
        if (!$removed) {
            $back('assets');
        }
        audit('project.asset_remove', 'project', $pid, ['tags' => [DB::value('SELECT tag FROM assets WHERE id = ?', [$line['asset_id']])]]);
        flash('success', 'Asset removed from the project.');
        $back('assets');

    case 'assets_bulk':
        require_perm('projects.assets');
        $lineIds = ids_in('line_ids');
        if (!$lineIds) {
            flash('warning', 'Select one or more assets first.');
            $back('assets');
        }
        $in = implode(',', array_fill(0, count($lineIds), '?'));
        $valid = array_map('intval', array_column(DB::all("SELECT id FROM project_assets WHERE project_id = ? AND id IN ($in)", array_merge([$pid], $lineIds)), 'id'));
        if (!$valid) {
            abort(404);
        }
        $in = implode(',', array_fill(0, count($valid), '?'));
        if (input('bulk') === 'remove') {
            DB::transaction(function () use ($pid,$in,$valid,$receiptedAssets) {
                assets_lock_identifiers();
                DB::one('SELECT id FROM projects WHERE id=? FOR UPDATE',[$pid]);
                projects_order_header($pid,true);
                DB::one('SELECT project_id FROM project_orders WHERE project_id=? FOR UPDATE',[$pid]);
                $protected = $receiptedAssets();
                $eligible = array_values(array_filter(DB::all("SELECT id,asset_id FROM project_assets WHERE project_id=? AND id IN ($in)", array_merge([$pid],$valid)),
                    fn ($line) => !isset($protected[(int) $line['asset_id']])));
                if (!$eligible) {
                    return;
                }
                $ids = array_column($eligible, 'id');
                $in = implode(',', array_fill(0, count($ids), '?'));
                DB::run("DELETE pa FROM project_assets pa WHERE pa.project_id=? AND pa.id IN ($in)
                         AND pa.prepared_quantity=0 AND pa.picked_quantity=0 AND pa.dispatched_quantity=0 AND pa.returned_quantity=0 AND pa.qc_quantity=0
                         AND NOT EXISTS (SELECT 1 FROM project_asset_operations o WHERE o.project_id=pa.project_id AND o.asset_id=pa.asset_id)", array_merge([$pid],$ids));
            });
            audit('project.asset_remove', 'project', $pid, ['lines' => count($valid)]);
            flash('success', 'Removed unscanned selected allocations. Scanned allocations and their receipts are retained.');
        } else {
            $sid = id_in('assignment_status_id');
            if ($sid && !DB::value('SELECT 1 FROM assignment_statuses WHERE id = ?', [$sid])) {
                abort(400);
            }
            DB::transaction(function () use ($pid,$sid,$in,$valid,$receiptedAssets) {
                DB::one('SELECT id FROM projects WHERE id=? FOR UPDATE',[$pid]);
                $protected = $receiptedAssets();
                $eligible = array_values(array_filter(DB::all("SELECT id,asset_id FROM project_assets WHERE project_id=? AND id IN ($in)", array_merge([$pid],$valid)),
                    fn ($line) => !isset($protected[(int) $line['asset_id']])));
                if (!$eligible) {
                    return;
                }
                $ids = array_column($eligible, 'id');
                $in = implode(',', array_fill(0, count($ids), '?'));
                DB::run("UPDATE project_assets pa SET assignment_status_id = ? WHERE pa.project_id=? AND pa.id IN ($in)
                         AND pa.prepared_quantity=0 AND pa.picked_quantity=0 AND pa.dispatched_quantity=0 AND pa.returned_quantity=0 AND pa.qc_quantity=0
                         AND NOT EXISTS (SELECT 1 FROM project_asset_operations o WHERE o.project_id=pa.project_id AND o.asset_id=pa.asset_id)", array_merge([$sid,$pid],$ids));
            });
            audit('project.asset_bulk', 'project', $pid, ['lines' => count($valid), 'status' => $sid ? DB::value('SELECT name FROM assignment_statuses WHERE id = ?', [$sid]) : null]);
            flash('success', 'Updated eligible legacy allocations; scanned allocations were retained unchanged.');
        }
        $back('assets');

    /* ---------------------------------------------------------------- finance */
    case 'payment_add':
        require_perm('projects.finance');
        $data = [
            'project_id'  => $pid,
            'type'        => enum_in('type', array_keys(projects_payment_types()), ''),
            'description' => str_in('description', 255),
            'supplier'    => str_in('supplier', 190) ?: null,
            'quantity'    => max(1, min(100000, (int) int_in('quantity', 1))),
            'amount'      => dec_in('amount', null),
            'paid_on'     => date_in('paid_on'),
            'comment'     => str_in('comment', 255) ?: null,
            'created_by'  => auth_id(),
        ];
        $errors = [];
        if ($data['type'] === '') {
            $errors['type'] = 'Choose a type.';
        }
        if ($data['description'] === '') {
            $errors['description'] = 'Enter a description.';
        }
        if ($data['amount'] === null || $data['amount'] < 0) {
            $errors['amount'] = 'Enter an amount of 0 or more.';
        }
        if ($errors) {
            fail_back($errors);
        }
        $data['amount'] = round((float) $data['amount'], 2);
        DB::insert('project_payments', $data);
        audit('project.payment_add', 'project', $pid, ['type' => $data['type'], 'amount' => $data['amount'] * $data['quantity'], 'description' => $data['description']]);
        flash('success', 'Recorded.');
        $back('finance');

    case 'payment_delete':
        require_perm('projects.finance');
        $pay = $owned('project_payments', 'payment_id');
        DB::delete('project_payments', ['id' => $pay['id']]);
        audit('project.payment_delete', 'project', $pid, ['type' => $pay['type'], 'description' => $pay['description']]);
        flash('success', 'Deleted.');
        $back('finance');

    /* ------------------------------------------------------------------ notes */
    case 'note_add':
        require_perm('projects.edit');
        $title = str_in('title', 190);
        $body = text_in('body', 20000);
        if ($title === '' && $body === '') {
            fail_back(['title' => 'Write a title or a note.']);
        }
        if ($title === '') {
            $title = truncate(strtok($body, "\n") ?: 'Note', 80);
        }
        DB::insert('project_notes', ['project_id' => $pid, 'user_id' => auth_id(), 'title' => $title, 'body' => $body ?: null]);
        audit('project.note_add', 'project', $pid, ['title' => $title]);
        flash('success', 'Note added.');
        $back('notes');

    case 'note_delete':
        $note = $owned('project_notes', 'note_id');
        if (!can('projects.edit') && (int) $note['user_id'] !== auth_id()) {
            abort(403);
        }
        DB::delete('project_notes', ['id' => $note['id']]);
        audit('project.note_delete', 'project', $pid, ['title' => $note['title']]);
        flash('success', 'Note deleted.');
        $back('notes');
}

abort(400, 'Unknown action.');
