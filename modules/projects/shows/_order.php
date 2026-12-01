<?php
defined('APP_ROOT') || exit;
require_once APP_ROOT . '/modules/assets/_lib.php';
require_once __DIR__ . '/_operation_sessions.php';
require_once __DIR__ . '/_order_revision.php';

/** Shared PDF417 show label renderer. */
function projects_order_barcode_svg(string $value): string
{
    require_once APP_ROOT . '/app/lib/ShowBarcode.php';
    return ShowBarcode::svg($value);
}

function projects_order_categories(): array
{
    return array_map(fn ($path) => implode(' - ', $path['names']), assets_category_path_map());
}

function projects_order_components(): array
{
    $out = [];
    foreach (DB::all('SELECT c.type_id,c.component_type_id AS asset_type_id,c.quantity,t.name FROM asset_type_components c JOIN asset_types t ON t.id=c.component_type_id ORDER BY t.name') as $component) {
        $out[$component['type_id']][] = ['asset_type_id'=>(int)$component['asset_type_id'],'name'=>$component['name'],'quantity'=>(int)$component['quantity']];
    }
    return $out;
}

function projects_order_linked_accessories(): array
{
    $out = [];
    foreach (DB::all(
        'SELECT a.id,a.tag,a.asset_type_id,t.name,b.id AS linked_id,b.tag AS linked_tag,b.asset_type_id AS linked_type,u.name AS linked_name
         FROM assets a JOIN assets b ON b.id=a.linked_asset_id JOIN asset_types t ON t.id=a.asset_type_id JOIN asset_types u ON u.id=b.asset_type_id
         WHERE a.deleted_at IS NULL AND b.deleted_at IS NULL'
    ) as $link) {
        $out[$link['asset_type_id']][] = ['source_asset_id'=>(int)$link['id'],'asset_id'=>(int)$link['linked_id'],'asset_type_id'=>(int)$link['linked_type'],'tag'=>$link['linked_tag'],'name'=>$link['linked_name']];
        $out[$link['linked_type']][] = ['source_asset_id'=>(int)$link['linked_id'],'asset_id'=>(int)$link['id'],'asset_type_id'=>(int)$link['asset_type_id'],'tag'=>$link['tag'],'name'=>$link['name']];
    }
    return $out;
}

function projects_order_packages(): array
{
    $packages = array_column(DB::all('SELECT id,name FROM asset_groups ORDER BY name'),null,'id');
    foreach ($packages as &$package) {
        $package['products'] = [];
    }
    foreach (DB::all(
        'SELECT group_id,asset_type_id,SUM(quantity) AS quantity FROM (
         SELECT group_id,asset_type_id,quantity FROM asset_group_products
         UNION ALL SELECT gi.group_id,a.asset_type_id,a.quantity FROM asset_group_items gi JOIN assets a ON a.id=gi.asset_id WHERE a.deleted_at IS NULL AND a.archived=0
         ) contents GROUP BY group_id,asset_type_id'
    ) as $line) {
        if (isset($packages[$line['group_id']])) {
            $packages[$line['group_id']]['products'][] = ['asset_type_id'=>(int)$line['asset_type_id'],'quantity'=>(int)$line['quantity']];
        }
    }
    return array_values($packages);
}

/** Expand recipes to minimum required/spare quantities; preserve explicit extra quantities. */
function projects_order_expand_lines(array $lines,array $components): array
{
    $byType = [];
    foreach ($lines as $line) {
        if (!is_array($line)) {
            throw new InvalidArgumentException('Invalid order line.');
        }
        $id = projects_order_quantity($line['asset_type_id'] ?? '');
        if (isset($byType[$id])) {
            throw new InvalidArgumentException('Product repeated.');
        }
        $line['required_quantity'] = projects_order_quantity($line['required_quantity'] ?? '0');
        $line['spare_quantity'] = projects_order_quantity($line['spare_quantity'] ?? '0');
        $byType[$id] = $line;
    }
    $visited = [];
    $indegree = [];
    $walk = function (int $id,array $path) use (&$walk,&$visited,&$indegree,$components): void {
        if (isset($path[$id]) || count($path)>32) {
            throw new InvalidArgumentException('Component recipe contains a cycle or is too deep.');
        }
        if (isset($visited[$id])) {
            return;
        }
        $visited[$id] = true;
        $indegree[$id] ??= 0;
        $path[$id] = true;
        foreach ($components[$id] ?? [] as $component) {
            $child = (int)$component['asset_type_id'];
            $indegree[$child] = ($indegree[$child] ?? 0)+1;
            $walk($child,$path);
        }
    };
    foreach (array_keys($byType) as $id) {
        $walk($id,[]);
    }
    $demand = [];
    $queue = array_keys(array_filter($indegree,fn($count)=>$count===0));
    $depth = [];
    foreach ($queue as $id) {
        $depth[$id] = 0;
    }
    for ($index=0;$index<count($queue);$index++) {
        $id = $queue[$index];
        $required = max((int)($byType[$id]['required_quantity'] ?? 0),$demand[$id]['required_quantity'] ?? 0);
        $spare = max((int)($byType[$id]['spare_quantity'] ?? 0),$demand[$id]['spare_quantity'] ?? 0);
        if ($required>100000 || $spare>100000 || ($depth[$id] ?? 0)>32) {
            throw new InvalidArgumentException('Expanded component quantity or recipe depth exceeds the limit.');
        }
        if ($required || $spare || isset($byType[$id])) {
            $byType[$id] ??= ['asset_type_id'=>$id,'notes'=>'Linked accessory'];
            $byType[$id]['required_quantity'] = $required;
            $byType[$id]['spare_quantity'] = $spare;
        }
        foreach ($components[$id] ?? [] as $component) {
            $child = (int)$component['asset_type_id'];
            $r = $required * (int)$component['quantity'];
            $s = $spare * (int)$component['quantity'];
            $demand[$child]['required_quantity'] = ($demand[$child]['required_quantity'] ?? 0)+$r;
            $demand[$child]['spare_quantity'] = ($demand[$child]['spare_quantity'] ?? 0)+$s;
            if ($demand[$child]['required_quantity']>100000 || $demand[$child]['spare_quantity']>100000) {
                throw new InvalidArgumentException('Expanded component quantity exceeds 100000.');
            }
            $depth[$child] = max($depth[$child] ?? 0,($depth[$id] ?? 0)+1);
            if (--$indegree[$child]===0) {
                $queue[] = $child;
            }
        }
    }
    return array_values($byType);
}

function projects_order_header(int $pid, bool $create = false): array
{
    $header = DB::one('SELECT * FROM project_orders WHERE project_id = ?', [$pid]);
    if ($header) {
        return $header;
    }
    $barcode = 'SHOW-' . $pid;
    if ($create) {
        for ($attempt=0;$attempt<10;$attempt++) {
            $collision = DB::value(
                'SELECT (EXISTS(SELECT 1 FROM project_orders WHERE barcode=?) OR EXISTS(SELECT 1 FROM asset_barcodes WHERE value=?) OR EXISTS(SELECT 1 FROM assets WHERE tag=? OR serial=?))',
                [$barcode,$barcode,$barcode,$barcode]
            );
            if (!$collision) {
                DB::run('INSERT IGNORE INTO project_orders (project_id, barcode) VALUES (?, ?)', [$pid,$barcode]);
                $header = DB::one('SELECT * FROM project_orders WHERE project_id=?',[$pid]);
                if ($header) {
                    return $header;
                }
            }
            $barcode = 'SHOW-' . $pid . '-' . bin2hex(random_bytes(8));
        }
        throw new RuntimeException('Could not generate a unique show barcode.');
    }
    return DB::one('SELECT * FROM project_orders WHERE project_id = ?', [$pid]) ?: ['project_id'=>$pid,'version'=>0,'created_at'=>null,'initial_revision_id'=>null,'latest_revision_id'=>null,'barcode'=>'SHOW-' . $pid];
}

function projects_order_has_outstanding(int $pid): bool
{
    return (bool) DB::value('SELECT 1 FROM project_assets WHERE project_id=? AND prepared_quantity>returned_quantity LIMIT 1',[$pid]);
}

/**
 * Soft-delete a show inside the caller's transaction. Stock still out (prepared but not
 * returned) is returned through the normal lifecycle and receipted; only administrators may
 * do this, everyone else must return the stock first. Lock order: project → order → assets.
 */
function projects_show_delete(int $pid, bool $admin): array
{
    DB::one('SELECT id FROM projects WHERE id=? FOR UPDATE', [$pid]);
    $project = DB::one('SELECT id,name FROM projects WHERE id=? AND deleted_at IS NULL', [$pid]);
    if (!$project) {
        throw new InvalidArgumentException('This show was already deleted.');
    }
    DB::one('SELECT project_id FROM project_orders WHERE project_id=? FOR UPDATE', [$pid]);
    $outstanding = DB::all('SELECT id,asset_id FROM project_assets WHERE project_id=? AND prepared_quantity>returned_quantity ORDER BY asset_id', [$pid]);
    if ($outstanding && !$admin) {
        throw new InvalidArgumentException('This show still has ' . count($outstanding) . ' stock item' . (count($outstanding) === 1 ? '' : 's')
            . ' out (prepared, picked or dispatched). Return the stock first, or ask an administrator to delete the show, which returns it automatically.');
    }
    $returned = [];
    $batch = bin2hex(random_bytes(6));
    foreach ($outstanding as $row) {
        $asset = DB::one('SELECT a.id,a.tag,a.asset_type_id,t.name,t.category_id FROM assets a JOIN asset_types t ON t.id=a.asset_type_id WHERE a.id=? FOR UPDATE', [$row['asset_id']]);
        $line = DB::one('SELECT * FROM project_assets WHERE id=? FOR UPDATE', [$row['id']]);
        $quantity = $line ? (int)$line['prepared_quantity'] - (int)$line['returned_quantity'] : 0;
        if (!$asset || $quantity < 1) {
            continue;
        }
        $state = projects_order_transition($line, 'return', $quantity);
        DB::update('project_assets', $state, ['id' => (int)$line['id']]);
        $receipt = ['project_id'=>$pid,'show_name'=>$project['name'],'asset_id'=>(int)$asset['id'],'asset_type_id'=>(int)$asset['asset_type_id'],
            'tag'=>$asset['tag'],'product'=>$asset['name'],'category_name'=>projects_order_categories()[$asset['category_id']] ?? null,
            'operation'=>'return','quantity'=>$quantity,'state'=>$state,'actor_id'=>auth_id(),'at'=>date('c'),'scanned_code'=>$asset['tag'],
            'reason'=>'show_deleted','allocations'=>[['asset_id'=>(int)$asset['id'],'tag'=>$asset['tag'],'quantity'=>$quantity,'state'=>$state]]];
        DB::insert('project_asset_operations', ['project_id'=>$pid,'asset_id'=>(int)$asset['id'],'operation'=>'return','quantity'=>$quantity,
            'request_key'=>'show-delete-' . $batch . '-' . (int)$line['id'],'receipt_json'=>json_encode($receipt, JSON_THROW_ON_ERROR),'created_by'=>auth_id()]);
        $returned[] = ['asset_id'=>(int)$asset['id'],'tag'=>$asset['tag'],'quantity'=>$quantity];
    }
    DB::update('projects', ['deleted_at' => date('Y-m-d H:i:s')], ['id' => $pid]);
    return ['name' => $project['name'], 'returned' => $returned];
}

function projects_order_transaction(callable $fn): mixed
{
    DB::run('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    return DB::transaction($fn);
}

function projects_order_stock_hold(array $allocation,?string $start,?string $end): int
{
    $released = (int)$allocation['returned_quantity'];
    $physical = max(0,(int)$allocation['prepared_quantity']-$released);
    $overlaps = (!$end || !$allocation['start_at'] || $allocation['start_at']<=$end)
        && (!$start || !$allocation['end_at'] || $allocation['end_at']>=$start);
    $reserved = !$allocation['deleted_at'] && !$allocation['assets_released'] && $overlaps
        ? max(0,(int)$allocation['quantity']-$released) : 0;
    return max($physical,$reserved);
}

/** Called only after locking this stock row in a READ COMMITTED transaction. */
function projects_order_occupied_stock(int $assetId,array $project): int
{
    $occupied = 0;
    foreach (DB::all(
        'SELECT pa.quantity,pa.prepared_quantity,pa.returned_quantity,pa.qc_quantity,p.start_at,p.end_at,p.deleted_at,COALESCE(s.assets_released,0) AS assets_released
         FROM project_assets pa JOIN projects p ON p.id=pa.project_id LEFT JOIN project_statuses s ON s.id=p.status_id WHERE pa.asset_id=? AND p.id<>?',
        [$assetId,$project['id']]
    ) as $allocation) {
        $occupied += projects_order_stock_hold($allocation,$project['start_at'],$project['end_at']);
    }
    return $occupied;
}

function projects_order_quantity(mixed $value): int
{
    if ((!is_string($value) && !is_int($value)) || !preg_match('/^\d{1,6}$/D', (string) $value) || (int) $value > 100000) {
        throw new InvalidArgumentException('Quantities must be whole numbers from 0 to 100000.');
    }
    return (int) $value;
}

/** Conservative availability: overlapping shows reserve the larger of planned or allocated stock. */
function projects_order_catalog(array $project): array
{
    $rows = DB::all(
        'SELECT t.*, c.name AS category_name,
                COALESCE((SELECT SUM(a.quantity) FROM assets a WHERE a.asset_type_id=t.id AND a.deleted_at IS NULL AND a.archived=0),0) AS shop_total,
                COALESCE((SELECT SUM(a.quantity) FROM assets a WHERE a.asset_type_id=t.id AND a.deleted_at IS NULL AND a.archived=0
                  AND EXISTS(SELECT 1 FROM maintenance_job_assets mja JOIN maintenance_jobs mj ON mj.id=mja.job_id LEFT JOIN maintenance_statuses ms ON ms.id=mj.status_id
                    WHERE mja.asset_id=a.id AND mj.deleted_at IS NULL AND mj.block_assets=1 AND COALESCE(ms.is_closed,0)=0)),0) AS blocked_stock
         FROM asset_types t LEFT JOIN asset_categories c ON c.id=t.category_id ORDER BY c.sort_order,c.name,t.name'
    );
    $reservations = [];
    $overlap = 'p.id<>? AND p.deleted_at IS NULL AND COALESCE(s.assets_released,0)=0
                AND (? IS NULL OR p.start_at IS NULL OR p.start_at<=?)
                AND (? IS NULL OR p.end_at IS NULL OR p.end_at>=?)';
    $params = [$project['id'], $project['end_at'], $project['end_at'], $project['start_at'], $project['start_at']];
    foreach (DB::all(
        'SELECT l.project_id,l.asset_type_id,l.required_quantity+l.spare_quantity AS quantity
         FROM project_order_lines l JOIN projects p ON p.id=l.project_id LEFT JOIN project_statuses s ON s.id=p.status_id WHERE ' . $overlap, $params
    ) as $r) {
        $reservations[$r['asset_type_id']][$r['project_id']] = (int) $r['quantity'];
    }
    $allocated = [];
    foreach (DB::all(
        'SELECT pa.project_id,a.asset_type_id,pa.quantity,pa.prepared_quantity,pa.returned_quantity,pa.qc_quantity,p.start_at,p.end_at,p.deleted_at,COALESCE(s.assets_released,0) AS assets_released
         FROM project_assets pa JOIN assets a ON a.id=pa.asset_id JOIN projects p ON p.id=pa.project_id
         LEFT JOIN project_statuses s ON s.id=p.status_id WHERE p.id<>? AND (
           pa.prepared_quantity>pa.returned_quantity OR
           (p.deleted_at IS NULL AND COALESCE(s.assets_released,0)=0
            AND (? IS NULL OR p.start_at IS NULL OR p.start_at<=?)
            AND (? IS NULL OR p.end_at IS NULL OR p.end_at>=?)))
         ', $params
    ) as $r) {
        $allocated[$r['asset_type_id']][$r['project_id']] = ($allocated[$r['asset_type_id']][$r['project_id']] ?? 0)
            + projects_order_stock_hold($r,$project['start_at'],$project['end_at']);
    }
    foreach ($allocated as $typeId => $shows) {
        foreach ($shows as $showId => $quantity) {
            $reservations[$typeId][$showId] = max($quantity,$reservations[$typeId][$showId] ?? 0);
        }
    }
    $paths = assets_category_path_map();
    $categories = array_map(fn ($path) => implode(' - ', $path['names']), $paths);
    $components = projects_order_components();
    $linked = projects_order_linked_accessories();
    foreach ($rows as &$r) {
        $r['product_code'] = assets_product_code($r, $paths);
        $r['category_name'] = $categories[$r['category_id']] ?? null;
        $r['components'] = $components[$r['id']] ?? [];
        $r['linked_accessories'] = $linked[$r['id']] ?? [];
        $r['available'] = max(0, (int) $r['shop_total'] - (int)$r['blocked_stock'] - array_sum($reservations[$r['id']] ?? []));
        if (can('projects.finance')) {
            $r['default_rental_price'] = hire_price((float)$r['day_rate'],(float)$r['week_rate'],hire_days($project['start_at'],$project['end_at']));
        }
    }
    return can('projects.finance') ? $rows : projects_order_redact_values($rows);
}

function projects_order_snapshot(array $project): array
{
    $lines = DB::all(
        'SELECT l.*, t.tag AS product_tag,t.name,t.description,t.tracking_mode,t.category_id,c.name AS category_name
         FROM project_order_lines l JOIN asset_types t ON t.id=l.asset_type_id LEFT JOIN asset_categories c ON c.id=t.category_id
         WHERE l.project_id=? ORDER BY c.name,t.name', [$project['id']]
    );
    $paths = assets_category_path_map();
    $categories = array_map(fn ($path) => implode(' - ', $path['names']), $paths);
    $components = projects_order_components();
    $linked = projects_order_linked_accessories();
    foreach ($lines as &$line) {
        $line['product_code'] = assets_product_code(['id' => $line['asset_type_id'], 'tag' => $line['product_tag'], 'name' => $line['name'], 'category_id' => $line['category_id']], $paths);
        unset($line['product_tag']);
        $line['category_name'] = $categories[$line['category_id']] ?? null;
        $line['components'] = $components[$line['asset_type_id']] ?? [];
        $line['linked_accessories'] = $linked[$line['asset_type_id']] ?? [];
    }
    $snapshotProject = array_intersect_key($project, array_flip(['id','name','start_at','end_at','contact_name','client_name','location_name']));
    return ['project'=>$snapshotProject, 'lines' => $lines];
}

function projects_order_public_snapshot(array $snapshot): array
{
    return can('projects.finance') ? $snapshot : projects_order_redact_values($snapshot);
}

/** Redact response copies only; persisted revisions and operation receipts remain immutable. */
function projects_order_redact_values(array $data): array
{
    foreach ($data as $key => $value) {
        if (is_string($key) && (
            preg_match('/(?:^|_)(?:prices?|costs?|rates?|values?|amounts?|currency|discount|tax|vat|finance|financial|invoice)(?:_|$)/i', $key)
            || preg_match('/^(?:total_(?:charges|hire|rental|sales|received|outstanding|subhire|staff)|(?:hire|rental|sales|received|outstanding|subhire|staff)_total)$/i', $key)
            || in_array(strtolower($key), ['subtotal','total','grand_total','line_total','order_total','hire','rental','rental_total','hire_total','sales','received','outstanding','subhire','staff'], true)
        )) {
            unset($data[$key]);
        } elseif (is_array($value)) {
            $data[$key] = projects_order_redact_values($value);
        }
    }
    return $data;
}

function projects_order_record_revision(array $project, array $header, bool $initial = false): array
{
    if ($initial === !empty($header['created_at'])) {
        throw new InvalidArgumentException($initial ? 'The initial order already exists.' : 'Create the initial order before creating a revision.');
    }
    $revisionNumber = (int)DB::value('SELECT COALESCE(MAX(revision_number),0)+1 FROM project_order_revisions WHERE project_id=?',[$project['id']]);
    $id = DB::insert('project_order_revisions', [
        'project_id' => $project['id'], 'revision_number' => $revisionNumber,
        'snapshot_json' => json_encode(projects_order_snapshot($project), JSON_THROW_ON_ERROR),
        'created_by' => auth_id(),
    ]);
    $update = ['latest_revision_id'=>$id];
    if ($initial) {
        $update += ['initial_revision_id'=>$id,'created_at'=>date('Y-m-d H:i:s')];
    }
    DB::update('project_orders', $update, ['project_id' => $project['id']]);
    audit($initial ? 'project.order_create' : 'project.order_revision', 'project', (int) $project['id'], ['revision' => $revisionNumber]);
    return ['version'=>(int)$header['version'],'revision_id'=>$id,'revision_number'=>$revisionNumber,'created'=>true];
}

/**
 * Validate and replace the current draft order lines (never a revision snapshot unless
 * $action is order_create/order_revision). Shared by the order editor and order import.
 */
function projects_order_save_lines(int $pid, string $action, mixed $version, mixed $raw, bool $includeComponents = false): array
{
    if (!in_array($action, ['order_save','order_create','order_revision'], true)) {
        throw new InvalidArgumentException('Unknown order action.');
    }
    return projects_order_transaction(function () use ($pid, $action, $version, $raw, $includeComponents) {
        DB::one('SELECT id FROM projects WHERE id=? FOR UPDATE',[$pid]);
        $project = projects_load($pid);
        if (!$project) {
            throw new InvalidArgumentException('This show was deleted. Reload before continuing.');
        }
        if (!$project['uses_assets']) {
            throw new InvalidArgumentException('This project no longer uses assets.');
        }
        $header = DB::one('SELECT * FROM project_orders WHERE project_id=? FOR UPDATE', [$pid]);
        $version = projects_order_quantity($version);
        if ((int)$header['version'] !== $version) {
            throw new RuntimeException('Another editor changed this order. Your edits are retained locally; reload latest before continuing.', 409);
        }
        if ($version === 0 && DB::value('SELECT 1 FROM project_assets WHERE project_id=? LIMIT 1', [$pid])) {
            throw new InvalidArgumentException(values_enabled()
                ? 'Saving an order would replace legacy allocation hire charges. Retain this show for finance and receipts and duplicate it to create a new product order. Legacy prices and receipts are not converted.'
                : 'Saving an order would replace legacy allocations. Retain this show for historical receipts and duplicate it to create a new product order.');
        }
        if (!is_string($raw) || strlen($raw) > 1000000) {
            throw new InvalidArgumentException('Order is too large.');
        }
        $lines = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if ($action === 'order_create' && !empty($header['created_at'])) {
            throw new InvalidArgumentException('The initial order already exists.');
        }
        if ($action === 'order_revision' && empty($header['created_at'])) {
            throw new InvalidArgumentException('Create the initial order before creating a revision.');
        }
        if (!is_array($lines) || count($lines) > 1000) {
            throw new InvalidArgumentException('Order must contain at most 1000 products.');
        }
        if ($includeComponents) {
            $lines = projects_order_expand_lines($lines,projects_order_components());
            if (count($lines)>1000) {
                throw new InvalidArgumentException('Expanded order must contain at most 1000 products.');
            }
        }
        $seen = [];
        $existing = array_column(DB::all('SELECT * FROM project_order_lines WHERE project_id=?', [$pid]), null, 'asset_type_id');
        $validated = [];
        foreach ($lines as $line) {
            if (!is_array($line)) {
                throw new InvalidArgumentException('Invalid order line.');
            }
            $typeId = projects_order_quantity($line['asset_type_id'] ?? '');
            $type = DB::one('SELECT id,day_rate,week_rate FROM asset_types WHERE id=?', [$typeId]);
            if (!$type || isset($seen[$typeId])) {
                throw new InvalidArgumentException($action === 'order_revision' && !$type
                    ? 'This snapshot contains a product that no longer exists. Its history is preserved, but it cannot be restored; track latest and add a replacement.'
                    : 'Product missing or repeated.');
            }
            $seen[$typeId] = true;
            $required = projects_order_quantity($line['required_quantity'] ?? '0');
            $spare = projects_order_quantity($line['spare_quantity'] ?? '0');
            $prepared = (int) DB::value('SELECT COALESCE(SUM(pa.prepared_quantity),0) FROM project_assets pa JOIN assets a ON a.id=pa.asset_id WHERE pa.project_id=? AND a.asset_type_id=?', [$pid,$typeId]);
            if ($required + $spare < $prepared) {
                throw new InvalidArgumentException('Order total cannot be reduced below the quantity already prepared.');
            }
            $price = $existing[$typeId]['rental_price'] ?? hire_price((float)$type['day_rate'], (float)$type['week_rate'], hire_days($project['start_at'],$project['end_at']));
            if (can('projects.finance') && isset($line['rental_price'])) {
                if (!is_scalar($line['rental_price']) || !is_numeric($line['rental_price']) || (float)$line['rental_price'] < 0 || (float)$line['rental_price'] > 9999999999.99) {
                    throw new InvalidArgumentException('Rental price must be a nonnegative amount.');
                }
                $price = round((float)$line['rental_price'],2);
            }
            $notes = $line['notes'] ?? '';
            if (!is_string($notes) || mb_strlen($notes) > 5000) {
                throw new InvalidArgumentException('Notes must be at most 5000 characters.');
            }
            $validated[] = ['project_id'=>$pid,'asset_type_id'=>$typeId,'required_quantity'=>$required,'spare_quantity'=>$spare,'rental_price'=>$price,'notes'=>$notes];
        }
        foreach ($existing as $typeId => $old) {
            if (!isset($seen[$typeId]) && DB::value('SELECT 1 FROM project_assets pa JOIN assets a ON a.id=pa.asset_id WHERE pa.project_id=? AND a.asset_type_id=? AND pa.prepared_quantity>0 LIMIT 1', [$pid,$typeId])) {
                throw new InvalidArgumentException('A prepared product cannot be removed from the order.');
            }
        }
        DB::delete('project_order_lines', ['project_id'=>$pid]);
        foreach ($validated as $line) {
            DB::insert('project_order_lines', $line);
        }
        $header['version'] = $version + 1;
        DB::update('project_orders',['version'=>$header['version']],['project_id'=>$pid]);
        if (in_array($action,['order_create','order_revision'],true)) {
            return projects_order_record_revision($project,$header,$action === 'order_create');
        }
        return ['version'=>$header['version'],'created'=>!empty($header['created_at'])];
    });
}

/**
 * A one-way lifecycle; counters never reset, including after a return.
 * Scans may arrive out of order: recording a later stage also marks the
 * same quantity as having passed every earlier stage (enabled or not).
 */
function projects_order_transition(array $line, string $operation, int $quantity, ?array $steps = null): array
{
    if ($quantity < 1) {
        throw new InvalidArgumentException('Scan quantity must be at least one.');
    }
    $steps ??= array_keys(projects_operation_labels());
    if (!in_array($operation,$steps,true)) {
        throw new InvalidArgumentException('This operation is disabled for this show.');
    }
    $state = [];
    foreach (array_keys(projects_operation_labels()) as $stage) {
        $state[projects_operation_field($stage)] = (int)($line[projects_operation_field($stage)] ?? 0);
    }
    $target = $state[projects_operation_field($operation)]+$quantity;
    foreach (array_keys(projects_operation_labels()) as $stage) {
        $field = projects_operation_field($stage);
        $state[$field] = max($state[$field],$target);
        if ($stage===$operation) break;
    }
    return ['quantity' => max((int)($line['quantity'] ?? 0), $state['prepared_quantity'])] + $state;
}

/** Legacy scans can only advance an existing allocation, never increase its reservation. */
function projects_order_legacy_transition(?array $line, string $operation, int $quantity, ?array $steps = null): array
{
    if (!$line) {
        throw new InvalidArgumentException('Create the initial order before processing unallocated stock.');
    }
    $state = projects_order_transition($line, $operation, $quantity,$steps);
    if ($state['prepared_quantity'] > (int)$line['quantity']) {
        throw new InvalidArgumentException('Legacy preparation cannot exceed the existing allocated quantity.');
    }
    return $state;
}

function projects_order_public_receipt(array $receipt): array
{
    return can('projects.finance') ? $receipt : projects_order_redact_values($receipt);
}

/** Quantity already held by an allocation that has not yet reached the requested stage. */
function projects_order_stage_capacity(?array $line, string $operation, ?array $steps = null): int
{
    $steps ??= array_keys(projects_operation_labels());
    if (!$line || !in_array($operation,$steps,true)) {
        return 0;
    }
    return max(0,(int)($line['prepared_quantity'] ?? 0)-(int)($line[projects_operation_field($operation)] ?? 0));
}

function projects_order_scan(array $project): array
{
    $pid = (int) $project['id'];
    $barcode = str_in('barcode', 190);
    $selected = input('asset_id', '');
    $assetId = null;
    if ($selected !== '') {
        if ((!is_string($selected) && !is_int($selected)) || !preg_match('/^[1-9]\d*$/D', (string)$selected)
            || filter_var($selected, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) === false) {
            throw new InvalidArgumentException('Select a valid stock item.');
        }
        $assetId = (int)$selected;
    }
    $operation = enum_in('operation', ['prep','pick','dispatch','return','qc'], '');
    $quantity = projects_order_quantity(input('quantity', '1'));
    $key = str_in('request_key', 64);
    if (($barcode !== '') === ($assetId !== null) || !$operation || !preg_match('/^[a-zA-Z0-9-]{16,64}$/D', $key)) {
        throw new InvalidArgumentException('Enter a barcode or select one stock item, an operation and a valid request key.');
    }
    return projects_order_transaction(function () use ($project, $pid, $barcode, $assetId, $operation, $quantity, $key) {
        assets_lock_identifiers();
        DB::one('SELECT id FROM projects WHERE id=? FOR UPDATE',[$pid]);
        $project = projects_load($pid);
        if (!$project) {
            throw new InvalidArgumentException('This show was deleted. Reload before continuing.');
        }
        $previous = DB::one('SELECT * FROM project_asset_operations WHERE project_id=? AND request_key=?', [$pid, $key]);
        if ($previous) {
            $receipt = json_decode($previous['receipt_json'], true);
            $sameCode = $assetId !== null ? (int)($receipt['selected_asset_id'] ?? 0) === $assetId
                : !isset($receipt['selected_asset_id']) && (isset($receipt['scanned_code']) ? $receipt['scanned_code'] === $barcode
                : (in_array($barcode,[$receipt['tag'] ?? '',DB::value('SELECT serial FROM assets WHERE id=?',[$previous['asset_id']])],true)
                    || DB::value('SELECT 1 FROM asset_barcodes WHERE asset_id=? AND value=?',[$previous['asset_id'],$barcode])));
            if ($previous['operation'] !== $operation || (int)$previous['quantity'] !== $quantity || !$sameCode) {
                throw new InvalidArgumentException('Request key was already used for a different operation.');
            }
            return ['level' => 'warning', 'message' => 'Already recorded; retry did not change stock.', 'receipt' => projects_order_public_receipt($receipt), 'operation_id'=>(int)$previous['id']];
        }
        $show = $assetId === null ? DB::one('SELECT o.project_id,p.name FROM project_orders o JOIN projects p ON p.id=o.project_id WHERE o.barcode=? AND p.deleted_at IS NULL', [$barcode]) : null;
        if ($assetId === null && !$show && preg_match('/^SHOW-([1-9]\d*)$/D', $barcode, $match)) {
            $show = DB::one(
                'SELECT p.id AS project_id,p.name FROM projects p WHERE p.id=? AND p.deleted_at IS NULL
                 AND NOT EXISTS(SELECT 1 FROM project_orders o WHERE o.project_id=p.id)
                 AND NOT EXISTS(SELECT 1 FROM asset_barcodes b WHERE b.value=?)
                 AND NOT EXISTS(SELECT 1 FROM assets a WHERE a.tag=? OR a.serial=?)',
                [(int)$match[1],$barcode,$barcode,$barcode]
            );
        }
        if ($show) {
            return ['level' => 'success', 'message' => 'Selected show: ' . $show['name'], 'redirect_url' => url('operations/'.$operation, ['show_id' => $show['project_id']])];
        }
        $steps = projects_operation_steps($pid);
        if (!in_array($operation,$steps,true)) {
            throw new InvalidArgumentException('This operation is disabled for this show.');
        }
        $preparesStock = $operation===$steps[0];
        if (!$project['uses_assets'] && !in_array($operation,['return','qc'],true)) {
            throw new InvalidArgumentException('This project no longer uses assets.');
        }
        $header = DB::one('SELECT * FROM project_orders WHERE project_id=? FOR UPDATE', [$pid]);
        $legacy = empty($header['created_at']) && (int)($header['version'] ?? 0) === 0;
        if (empty($header['created_at']) && !$legacy && !in_array($operation,['return','qc'],true)) {
            throw new InvalidArgumentException('Create the initial order before processing stock.');
        }
        $hits = $assetId !== null
            ? DB::all('SELECT a.id,a.asset_type_id,t.tracking_mode,0 AS serial_match FROM assets a JOIN asset_types t ON t.id=a.asset_type_id WHERE a.id=? AND a.deleted_at IS NULL', [$assetId])
            : DB::all('SELECT DISTINCT a.id,a.asset_type_id,t.tracking_mode,(a.serial=?) AS serial_match FROM assets a JOIN asset_types t ON t.id=a.asset_type_id LEFT JOIN asset_barcodes b ON b.asset_id=a.id WHERE a.deleted_at IS NULL AND (a.tag=? OR a.serial=? OR b.value=?) ORDER BY a.id', [$barcode,$barcode,$barcode,$barcode]);
        if (!$hits) {
            throw new InvalidArgumentException('No item found. Use manual tag, serial or barcode lookup.');
        }
        if (count($hits)>1 && (count(array_unique(array_column($hits,'asset_type_id')))!==1
            || in_array('serial',array_column($hits,'tracking_mode'),true)
            || array_filter($hits,fn($hit)=>(bool)$hit['serial_match']))) {
            throw new InvalidArgumentException('Ambiguous lookup; use a unique asset tag or barcode.');
        }
        if ($quantity < 1) {
            throw new InvalidArgumentException('Scan quantity must be at least one.');
        }
        $active = !in_array($operation,['return','qc'],true);
        if ($active && $project['assets_released']) {
            throw new InvalidArgumentException('This show has released its stock. Change its status before preparing or picking.');
        }
        $assets = [];
        foreach ($hits as $hit) {
            $asset = DB::one('SELECT a.*,t.name,t.tracking_mode,t.category_id,COALESCE(a.day_rate,t.day_rate) AS eff_day_rate,COALESCE(a.week_rate,t.week_rate) AS eff_week_rate FROM assets a JOIN asset_types t ON t.id=a.asset_type_id WHERE a.id=? FOR UPDATE', [$hit['id']]);
            if (!$asset || $asset['deleted_at']) {
                throw new InvalidArgumentException('Stock changed during lookup. Retry the scan.');
            }
            $assets[] = $asset;
        }
        $first = $assets[0];
        if ($assetId !== null) {
            $barcode = (string)$first['tag'];
        }
        $orderLine = DB::one('SELECT * FROM project_order_lines WHERE project_id=? AND asset_type_id=?', [$pid,$first['asset_type_id']]);
        $headroom = 0;
        if (!$legacy && $orderLine) {
            $prepared = (int) DB::value('SELECT COALESCE(SUM(pa.prepared_quantity),0) FROM project_assets pa JOIN assets a ON a.id=pa.asset_id WHERE pa.project_id=? AND a.asset_type_id=?', [$pid,$first['asset_type_id']]);
            $headroom = max(0,(int)$orderLine['required_quantity'] + (int)$orderLine['spare_quantity'] - $prepared);
            if ($preparesStock && $quantity > $headroom) {
                throw new InvalidArgumentException('Preparing this quantity would exceed the product order total.');
            }
        }
        // Out-of-order scans: stock already held moves straight to this stage; new stock may join
        // the show (marking earlier stages too) only within the order total and availability.
        $canGrow = $project['uses_assets'] && !$project['assets_released'];
        $remaining = $quantity;
        $allocations = [];
        foreach ($assets as $asset) {
            $line = DB::one('SELECT * FROM project_assets WHERE project_id=? AND asset_id=? FOR UPDATE', [$pid,$asset['id']]);
            if (!$line && (!$orderLine || $legacy)) {
                continue;
            }
            $existing = projects_order_stage_capacity($line,$operation,$steps);
            $growth = !$canGrow ? 0 : ($legacy ? max(0,(int)($line['quantity'] ?? 0)-(int)($line['prepared_quantity'] ?? 0)) : $headroom);
            $blocked = $asset['archived'] || array_filter(asset_open_jobs((int)$asset['id']),fn($job)=>$job['block_assets']);
            if ($blocked) {
                if ($active) continue;
                $growth = 0;
            }
            if ($asset['tracking_mode'] !== 'untracked') {
                $limit = (int)$asset['quantity'] - projects_order_occupied_stock((int)$asset['id'],$project) + (int)($line['returned_quantity'] ?? 0);
                if ($active && (int)($line['quantity'] ?? 0) > $limit) {
                    continue;
                }
                $growth = min($growth,max(0,$limit-(int)($line['prepared_quantity'] ?? 0)));
            }
            if ($asset['tracking_mode'] === 'serial') {
                $existing = min($existing,1);
                $growth = (int)($line['prepared_quantity'] ?? 0)>0 ? 0 : min($growth,1);
            }
            $take = min($remaining,$existing+$growth);
            if (!$take) {
                continue;
            }
            $before = $line ?: ['quantity'=>0,'prepared_quantity'=>0,'picked_quantity'=>0,'returned_quantity'=>0];
            $state = $legacy && $line
                ? projects_order_legacy_transition($line,$operation,$take,$steps)
                : projects_order_transition($before,$operation,$take,$steps);
            $headroom -= max(0,$take-$existing);
            $cost = (!$legacy ? ($orderLine['rental_price'] ?? null) : null) ?? hire_price((float)$asset['eff_day_rate'],(float)$asset['eff_week_rate'],hire_days($project['start_at'],$project['end_at']),$before['custom_price'] ?? null,(float)($before['discount_pct'] ?? 0));
            $allocations[] = ['asset_id'=>(int)$asset['id'],'tag'=>$asset['tag'],'quantity'=>$take,'state'=>$state,'unit_cost'=>$cost,'line_id'=>$line['id'] ?? null];
            $remaining -= $take;
            if (!$remaining) {
                break;
            }
        }
        if ($remaining) {
            throw new InvalidArgumentException('Insufficient eligible stock for this operation. Check availability, maintenance, allocation and lifecycle stage.');
        }
        foreach ($allocations as &$allocation) {
            if ($allocation['line_id']) {
                DB::update('project_assets', $allocation['state'], ['id'=>$allocation['line_id']]);
            } else {
                DB::insert('project_assets', ['project_id'=>$pid,'asset_id'=>$allocation['asset_id']] + $allocation['state']);
            }
            unset($allocation['line_id']);
        }
        unset($allocation);
        $allocation = $allocations[0];
        $receipt = ['project_id'=>$pid,'show_name'=>$project['name'],'asset_id'=>$allocation['asset_id'],'asset_type_id'=>(int)$first['asset_type_id'],'tag'=>$allocation['tag'],'product'=>$first['name'],'category_name'=>projects_order_categories()[$first['category_id']] ?? null,'unit_cost'=>$allocation['unit_cost'],'operation'=>$operation,'quantity'=>$quantity,'state'=>$allocation['state'],'actor_id'=>auth_id(),'at'=>date('c'),'scanned_code'=>$barcode,'allocations'=>$allocations];
        if ($assetId !== null) {
            $receipt['selected_asset_id'] = $assetId;
        }
        $receipt['contact_name'] = $project['contact_name'] ?? $project['client_name'] ?? null;
        $receipt['components'] = projects_order_components()[$first['asset_type_id']] ?? [];
        $receipt['linked_accessories'] = array_values(array_filter(projects_order_linked_accessories()[$first['asset_type_id']] ?? [],fn($link)=>in_array((int)$link['source_asset_id'],array_column($allocations,'asset_id'),true)));
        $id = DB::insert('project_asset_operations', ['project_id'=>$pid,'asset_id'=>$allocation['asset_id'],'operation'=>$operation,'quantity'=>$quantity,'request_key'=>$key,'receipt_json'=>json_encode($receipt, JSON_THROW_ON_ERROR),'created_by'=>auth_id()]);
        $statusChange = projects_operation_scan_status($pid,$operation);
        return ['level'=>'success','message'=>ucfirst($operation) . ': ' . $barcode . ' × ' . $quantity . ($statusChange ? ' · Show status changed to ' . $statusChange['to'] : ''), 'receipt'=>projects_order_public_receipt($receipt),'operation_id'=>$id,'status_change'=>$statusChange];
    });
}
