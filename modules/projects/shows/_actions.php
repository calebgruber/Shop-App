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
$backTab = enum_in('tab', ['overview', 'assets', 'crew', 'vacancies', 'finance', 'notes', 'files', 'log'], 'overview');
$back = function (string $tab = '') use ($pid, $backTab): never {
    $tab = $tab ?: $backTab;
    redirect('projects/shows/' . $pid, $tab === 'overview' ? [] : ['tab' => $tab]);
};
$defaultAssignment = fn () => DB::value('SELECT id FROM assignment_statuses ORDER BY sort_order, id LIMIT 1') ?: null;

/** Load a child row and make sure it belongs to this project. */
$owned = function (string $table, string $key) use ($pid): array {
    DB::assertIdent($table);
    $id = id_in($key);
    $row = $id ? DB::one('SELECT * FROM `' . $table . '` WHERE id = ? AND project_id = ?', [$id, $pid]) : null;
    return $row ?? abort(404);
};

switch ($action) {
    /* ---------------------------------------------------------------- project */
    case 'status':
        require_perm('projects.edit');
        $sid = id_in('status_id');
        $status = $sid ? DB::one('SELECT id, name FROM project_statuses WHERE id = ?', [$sid]) : null;
        if (!$status) {
            fail_back(['status_id' => 'Please choose a status.']);
        }
        DB::update('projects', ['status_id' => $status['id']], ['id' => $pid]);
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
        DB::update('projects', ['deleted_at' => date('Y-m-d H:i:s')], ['id' => $pid]);
        audit('project.delete', 'project', $pid, ['name' => $project['name']]);
        flash('success', 'Project deleted.');
        redirect('projects/shows');

    case 'duplicate':
        require_perm('projects.create');
        $newId = DB::transaction(function () use ($pid, $defaultAssignment) {
            $src = DB::one('SELECT * FROM projects WHERE id = ?', [$pid]);
            $copy = array_intersect_key($src, array_flip([
                'parent_id', 'client_id', 'location_id', 'manager_id', 'type_id', 'description',
                'start_at', 'end_at', 'deliver_at', 'return_at', 'invoice_notes', 'delivery_notes',
            ]));
            $copy['name'] = mb_substr('Copy of ' . $src['name'], 0, 190);
            $copy['status_id'] = DB::value('SELECT id FROM project_statuses ORDER BY sort_order, id LIMIT 1') ?: null;
            $copy['created_by'] = auth_id();
            $newId = DB::insert('projects', $copy);
            $as = $defaultAssignment();
            foreach (DB::all('SELECT * FROM project_assets WHERE project_id = ?', [$pid]) as $l) {
                DB::insert('project_assets', [
                    'project_id' => $newId, 'asset_id' => $l['asset_id'], 'assignment_status_id' => $as,
                    'custom_price' => $l['custom_price'], 'discount_pct' => $l['discount_pct'], 'comment' => $l['comment'],
                ]);
            }
            foreach (DB::all('SELECT * FROM project_crew WHERE project_id = ? ORDER BY sort_order, id', [$pid]) as $c) {
                DB::insert('project_crew', [
                    'project_id' => $newId, 'user_id' => $c['user_id'], 'external_name' => $c['external_name'],
                    'role_name' => $c['role_name'], 'comment' => $c['comment'], 'sort_order' => $c['sort_order'],
                ]);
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
        foreach (array_slice(array_unique($tags), 0, 200) as $tag) {
            $hit = DB::value(
                'SELECT a.id FROM assets a LEFT JOIN asset_barcodes b ON b.asset_id = a.id
                  WHERE a.deleted_at IS NULL AND (a.tag = :t1 OR b.value = :t2) LIMIT 1',
                ['t1' => $tag, 't2' => $tag]
            );
            if ($hit) {
                $ids[] = (int) $hit;
            } else {
                $warnings[] = 'No asset found with tag/barcode “' . $tag . '”.';
            }
        }
        $ids = array_values(array_unique($ids));
        if (!$ids) {
            if ($warnings) {
                flash('warning', implode(' ', $warnings));
            } else {
                flash('warning', 'Choose at least one asset or enter a tag.');
            }
            $back('assets');
        }
        $as = $defaultAssignment();
        $added = [];
        foreach ($ids as $aid) {
            $asset = DB::one('SELECT a.id, a.tag, a.archived FROM assets a WHERE a.id = ? AND a.deleted_at IS NULL', [$aid]);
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
                $warnings[] = $asset['tag'] . ' is archived.';
            }
            DB::insert('project_assets', ['project_id' => $pid, 'asset_id' => $aid, 'assignment_status_id' => $as]);
            $added[] = $asset['tag'];
        }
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
        DB::update('project_assets', ['assignment_status_id' => $sid], ['id' => $line['id']]);
        audit('project.asset_status', 'project', $pid, ['line' => (int) $line['id'], 'status' => $sid ? DB::value('SELECT name FROM assignment_statuses WHERE id = ?', [$sid]) : null]);
        flash('success', 'Assignment status updated.');
        $back('assets');

    case 'asset_update':
        require_perm('projects.assets');
        $line = $owned('project_assets', 'line_id');
        $custom = dec_in('custom_price', null);
        $discount = dec_in('discount_pct', 0.0);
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
        DB::update('project_assets', [
            'custom_price' => $custom,
            'discount_pct' => $discount,
            'comment'      => str_in('comment', 255) ?: null,
        ], ['id' => $line['id']]);
        audit('project.asset_update', 'project', $pid, ['line' => (int) $line['id'], 'custom_price' => $custom, 'discount' => $discount]);
        flash('success', 'Asset line updated.');
        $back('assets');

    case 'asset_remove':
        require_perm('projects.assets');
        $line = $owned('project_assets', 'line_id');
        DB::delete('project_assets', ['id' => $line['id']]);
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
            DB::run("DELETE FROM project_assets WHERE id IN ($in)", $valid);
            audit('project.asset_remove', 'project', $pid, ['lines' => count($valid)]);
            flash('success', 'Removed ' . count($valid) . ' asset(s).');
        } else {
            $sid = id_in('assignment_status_id');
            if ($sid && !DB::value('SELECT 1 FROM assignment_statuses WHERE id = ?', [$sid])) {
                abort(400);
            }
            DB::run("UPDATE project_assets SET assignment_status_id = ? WHERE id IN ($in)", array_merge([$sid], $valid));
            audit('project.asset_bulk', 'project', $pid, ['lines' => count($valid), 'status' => $sid ? DB::value('SELECT name FROM assignment_statuses WHERE id = ?', [$sid]) : null]);
            flash('success', 'Updated ' . count($valid) . ' asset(s).');
        }
        $back('assets');

    /* ------------------------------------------------------------------- crew */
    case 'crew_add':
        require_perm('projects.crew');
        $uid = id_in('user_id');
        $ext = str_in('external_name', 190);
        $role = str_in('role_name', 120);
        $errors = [];
        if (!$uid && $ext === '') {
            $errors['user_id'] = 'Choose a team member or enter an external name.';
        }
        if ($uid && !DB::value('SELECT 1 FROM users WHERE id = ? AND deleted_at IS NULL', [$uid])) {
            $errors['user_id'] = 'Unknown user.';
        }
        if ($role === '') {
            $errors['role_name'] = 'Enter a role, e.g. Lighting Operator.';
        }
        if ($errors) {
            fail_back($errors);
        }
        $order = (int) DB::value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM project_crew WHERE project_id = ?', [$pid]);
        DB::insert('project_crew', [
            'project_id' => $pid, 'user_id' => $uid, 'external_name' => $uid ? null : $ext,
            'role_name' => $role, 'comment' => str_in('comment', 255) ?: null, 'sort_order' => $order,
        ]);
        $who = $uid ? full_name(DB::one('SELECT first_name, last_name FROM users WHERE id = ?', [$uid])) : $ext;
        audit('project.crew_add', 'project', $pid, ['name' => $who, 'role' => $role]);
        flash('success', $who . ' added as ' . $role . '.');
        $back('crew');

    case 'crew_remove':
        require_perm('projects.crew');
        $crew = $owned('project_crew', 'crew_id');
        DB::delete('project_crew', ['id' => $crew['id']]);
        audit('project.crew_remove', 'project', $pid, ['role' => $crew['role_name']]);
        flash('success', 'Crew member removed.');
        $back('crew');

    /* -------------------------------------------------------------- vacancies */
    case 'vacancy_save':
        require_perm('projects.crew');
        $vid = id_in('vacancy_id');
        $vac = $vid ? $owned('crew_vacancies', 'vacancy_id') : null;
        $data = [
            'role_name'   => str_in('role_name', 120),
            'description' => text_in('description', 5000) ?: null,
            'slots'       => max(1, min(100, (int) int_in('slots', 1))),
            'deadline'    => datetime_in('deadline'),
            'is_open'     => bool_in('is_open'),
        ];
        if ($data['role_name'] === '') {
            fail_back(['role_name' => 'Enter the role you are recruiting for.']);
        }
        if ($vac) {
            DB::update('crew_vacancies', $data, ['id' => $vac['id']]);
        } else {
            $data['project_id'] = $pid;
            $data['sort_order'] = (int) DB::value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM crew_vacancies WHERE project_id = ?', [$pid]);
            DB::insert('crew_vacancies', $data);
        }
        audit('project.vacancy_save', 'project', $pid, ['role' => $data['role_name'], 'slots' => $data['slots']]);
        flash('success', 'Vacancy saved.');
        $back('vacancies');

    case 'vacancy_toggle':
        require_perm('projects.crew');
        $vac = $owned('crew_vacancies', 'vacancy_id');
        $open = $vac['is_open'] ? 0 : 1;
        DB::update('crew_vacancies', ['is_open' => $open], ['id' => $vac['id']]);
        audit($open ? 'project.vacancy_open' : 'project.vacancy_close', 'project', $pid, ['role' => $vac['role_name']]);
        flash('success', $open ? 'Vacancy re-opened.' : 'Vacancy closed.');
        $back('vacancies');

    case 'vacancy_delete':
        require_perm('projects.crew');
        $vac = $owned('crew_vacancies', 'vacancy_id');
        DB::delete('crew_vacancies', ['id' => $vac['id']]);
        audit('project.vacancy_delete', 'project', $pid, ['role' => $vac['role_name']]);
        flash('success', 'Vacancy deleted.');
        $back('vacancies');

    case 'app_accept':
    case 'app_decline':
        require_perm('projects.crew');
        $appId = id_in('application_id');
        $app = $appId ? DB::one(
            'SELECT ca.*, v.role_name, v.slots, v.id AS vid, u.first_name, u.last_name FROM crew_applications ca
               JOIN crew_vacancies v ON v.id = ca.vacancy_id JOIN users u ON u.id = ca.user_id
              WHERE ca.id = ? AND v.project_id = ?',
            [$appId, $pid]
        ) : null;
        if (!$app) {
            abort(404);
        }
        if ($action === 'app_decline') {
            if ($app['status'] === 'accepted') {
                flash('warning', 'That application was already accepted – remove the person from the crew tab instead.');
                $back('vacancies');
            }
            DB::update('crew_applications', ['status' => 'declined'], ['id' => $app['id']]);
            audit('project.app_decline', 'project', $pid, ['name' => full_name($app), 'role' => $app['role_name']]);
            flash('success', 'Application declined.');
            $back('vacancies');
        }
        DB::transaction(function () use ($app, $pid) {
            DB::update('crew_applications', ['status' => 'accepted'], ['id' => $app['id']]);
            if (!DB::value('SELECT 1 FROM project_crew WHERE project_id = ? AND user_id = ? AND role_name = ?', [$pid, $app['user_id'], $app['role_name']])) {
                DB::insert('project_crew', [
                    'project_id' => $pid, 'user_id' => $app['user_id'], 'role_name' => $app['role_name'], 'comment' => 'Via vacancy',
                    'sort_order' => (int) DB::value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM project_crew WHERE project_id = ?', [$pid]),
                ]);
            }
        });
        audit('project.app_accept', 'project', $pid, ['name' => full_name($app), 'role' => $app['role_name']]);
        $accepted = (int) DB::value("SELECT COUNT(*) FROM crew_applications WHERE vacancy_id = ? AND status = 'accepted'", [$app['vid']]);
        if ($accepted >= (int) $app['slots']) {
            DB::update('crew_vacancies', ['is_open' => 0], ['id' => $app['vid']]);
            flash('info', 'All slots are filled so the vacancy was closed.');
        }
        flash('success', full_name($app) . ' accepted and added to the crew.');
        $back('vacancies');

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
