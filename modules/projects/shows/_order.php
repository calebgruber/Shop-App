<?php
defined('APP_ROOT') || exit;

/** Code 128-B symbol widths, including the mandatory checksum and quiet zones. */
function projects_order_barcode_svg(string $value): string
{
    if (!preg_match('/^[ -~]{1,60}$/D',$value)) {
        throw new InvalidArgumentException('Show barcode must contain printable ASCII.');
    }
    $patterns = explode(' ', '212222 222122 222221 121223 121322 131222 122213 122312 132212 221213 221312 231212 112232 122132 122231 113222 123122 123221 223211 221132 221231 213212 223112 312131 311222 321122 321221 312212 322112 322211 212123 212321 232121 111323 131123 131321 112313 132113 132311 211313 231113 231311 112133 112331 132131 113123 113321 133121 313121 211331 231131 213113 213311 213131 311123 311321 331121 312113 312311 332111 314111 221411 431111 111224 111422 121124 121421 141122 141221 112214 112412 122114 122411 142112 142211 241211 221114 413111 241112 134111 111242 121142 121241 114212 124112 124211 411212 421112 421211 212141 214121 412121 111143 111341 131141 114113 114311 411113 411311 113141 114131 311141 411131 211412 211214 211232 2331112');
    $codes = [104];
    $checksum = 104;
    foreach (str_split($value) as $index => $character) {
        $code = ord($character)-32;
        $codes[] = $code;
        $checksum += $code * ($index+1);
    }
    $codes[] = $checksum % 103;
    $codes[] = 106;
    $x = 10;
    $bars = '';
    foreach ($codes as $code) {
        foreach (str_split($patterns[$code]) as $index => $width) {
            if ($index % 2 === 0) {
                $bars .= '<rect x="'.$x.'" y="0" width="'.$width.'" height="45" fill="black"/>';
            }
            $x += (int)$width;
        }
    }
    return '<svg xmlns="http://www.w3.org/2000/svg" role="img" aria-label="'.e('Show barcode '.$value).'" viewBox="0 0 '.($x+10).' 65" width="'.(($x+10)*2).'" height="100"><rect width="100%" height="100%" fill="white"/>'.$bars.'<text x="'.(($x+10)/2).'" y="60" text-anchor="middle" fill="black" font-size="10">'.e($value).'</text></svg>';
}

function projects_order_categories(): array
{
    $categories = array_column(DB::all('SELECT id,name,parent_id FROM asset_categories'), null, 'id');
    $paths = [];
    foreach ($categories as $id => $category) {
        $parts = [];
        $seen = [];
        $current = $id;
        while ($current && isset($categories[$current]) && !isset($seen[$current])) {
            $seen[$current] = true;
            array_unshift($parts,$categories[$current]['name']);
            $current = $categories[$current]['parent_id'];
        }
        $paths[$id] = implode(' - ',$parts);
    }
    return $paths;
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
    return DB::one('SELECT * FROM project_orders WHERE project_id = ?', [$pid]) ?: ['project_id'=>$pid,'version'=>0,'latest_revision_id'=>null,'barcode'=>'SHOW-' . $pid];
}

function projects_order_has_outstanding(int $pid): bool
{
    return (bool) DB::value('SELECT 1 FROM project_assets WHERE project_id=? AND prepared_quantity>returned_quantity LIMIT 1',[$pid]);
}

function projects_order_transaction(callable $fn): mixed
{
    DB::run('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    return DB::transaction($fn);
}

function projects_order_stock_hold(array $allocation,?string $start,?string $end): int
{
    $physical = max(0,(int)$allocation['prepared_quantity']-(int)$allocation['returned_quantity']);
    $overlaps = (!$end || !$allocation['start_at'] || $allocation['start_at']<=$end)
        && (!$start || !$allocation['end_at'] || $allocation['end_at']>=$start);
    $reserved = !$allocation['deleted_at'] && !$allocation['assets_released'] && $overlaps
        ? max(0,(int)$allocation['quantity']-(int)$allocation['returned_quantity']) : 0;
    return max($physical,$reserved);
}

/** Called only after locking this stock row in a READ COMMITTED transaction. */
function projects_order_occupied_stock(int $assetId,array $project): int
{
    $occupied = 0;
    foreach (DB::all(
        'SELECT pa.quantity,pa.prepared_quantity,pa.returned_quantity,p.start_at,p.end_at,p.deleted_at,COALESCE(s.assets_released,0) AS assets_released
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
        'SELECT pa.project_id,a.asset_type_id,pa.quantity,pa.prepared_quantity,pa.returned_quantity,p.start_at,p.end_at,p.deleted_at,COALESCE(s.assets_released,0) AS assets_released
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
    $categories = projects_order_categories();
    $components = projects_order_components();
    $linked = projects_order_linked_accessories();
    foreach ($rows as &$r) {
        $r['category_name'] = $categories[$r['category_id']] ?? null;
        $r['components'] = $components[$r['id']] ?? [];
        $r['linked_accessories'] = $linked[$r['id']] ?? [];
        $r['available'] = max(0, (int) $r['shop_total'] - (int)$r['blocked_stock'] - array_sum($reservations[$r['id']] ?? []));
        if (can('projects.finance')) {
            $r['default_rental_price'] = hire_price((float)$r['day_rate'],(float)$r['week_rate'],hire_days($project['start_at'],$project['end_at']));
        } else {
            unset($r['day_rate'], $r['week_rate'], $r['value']);
        }
    }
    return $rows;
}

function projects_order_snapshot(array $project): array
{
    $lines = DB::all(
        'SELECT l.*, t.name,t.description,t.tracking_mode,t.category_id,c.name AS category_name
         FROM project_order_lines l JOIN asset_types t ON t.id=l.asset_type_id LEFT JOIN asset_categories c ON c.id=t.category_id
         WHERE l.project_id=? ORDER BY c.name,t.name', [$project['id']]
    );
    $categories = projects_order_categories();
    $components = projects_order_components();
    $linked = projects_order_linked_accessories();
    foreach ($lines as &$line) {
        $line['category_name'] = $categories[$line['category_id']] ?? null;
        $line['components'] = $components[$line['asset_type_id']] ?? [];
        $line['linked_accessories'] = $linked[$line['asset_type_id']] ?? [];
    }
    return ['project' => array_intersect_key($project, array_flip(['id','name','start_at','end_at','client_name','location_name'])), 'lines' => $lines];
}

function projects_order_public_snapshot(array $snapshot): array
{
    if (!can('projects.finance')) {
        foreach ($snapshot['lines'] as &$line) {
            unset($line['rental_price']);
        }
    }
    return $snapshot;
}

function projects_order_record_revision(array $project, array $header): array
{
    $version = (int) $header['version'] + 1;
    $id = DB::insert('project_order_revisions', [
        'project_id' => $project['id'], 'revision_number' => $version,
        'snapshot_json' => json_encode(projects_order_snapshot($project), JSON_THROW_ON_ERROR),
        'created_by' => auth_id(),
    ]);
    DB::update('project_orders', ['version' => $version, 'latest_revision_id' => $id], ['project_id' => $project['id']]);
    audit('project.order_revision', 'project', (int) $project['id'], ['revision' => $version]);
    return ['version' => $version, 'revision_id' => $id];
}

/** A one-way lifecycle; counters never reset, including after a return. */
function projects_order_transition(array $line, string $operation, int $quantity): array
{
    if ($quantity < 1) {
        throw new InvalidArgumentException('Scan quantity must be at least one.');
    }
    $prepared = (int) $line['prepared_quantity'];
    $picked = (int) $line['picked_quantity'];
    $returned = (int) $line['returned_quantity'];
    if ($operation === 'prep') {
        $prepared += $quantity;
    } elseif ($operation === 'pick' && $picked + $quantity <= $prepared) {
        $picked += $quantity;
    } elseif ($operation === 'return' && $returned + $quantity <= $picked) {
        $returned += $quantity;
    } else {
        throw new InvalidArgumentException($operation === 'return' ? 'Cannot return more than was picked (or return an item twice).' : 'Prepare this quantity before picking; duplicate picks are not allowed.');
    }
    return ['quantity' => max((int) $line['quantity'], $prepared), 'prepared_quantity' => $prepared, 'picked_quantity' => $picked, 'returned_quantity' => $returned];
}

function projects_order_scan(array $project): array
{
    $pid = (int) $project['id'];
    $barcode = str_in('barcode', 190);
    $operation = enum_in('operation', ['prep','pick','return'], '');
    $quantity = projects_order_quantity(input('quantity', '1'));
    $key = str_in('request_key', 64);
    if (!$barcode || !$operation || !preg_match('/^[a-zA-Z0-9-]{16,64}$/D', $key)) {
        throw new InvalidArgumentException('Enter a barcode, operation and valid request key.');
    }
    $show = DB::one('SELECT o.project_id,p.name FROM project_orders o JOIN projects p ON p.id=o.project_id WHERE o.barcode=? AND p.deleted_at IS NULL', [$barcode]);
    if (!$show && preg_match('/^SHOW-([1-9]\d*)$/D', $barcode, $match)) {
        $show = DB::one(
            'SELECT p.id AS project_id,p.name FROM projects p WHERE p.id=? AND p.deleted_at IS NULL
             AND NOT EXISTS(SELECT 1 FROM project_orders o WHERE o.project_id=p.id)
             AND NOT EXISTS(SELECT 1 FROM asset_barcodes b WHERE b.value=?)
             AND NOT EXISTS(SELECT 1 FROM assets a WHERE a.tag=? OR a.serial=?)',
            [(int)$match[1],$barcode,$barcode,$barcode]
        );
    }
    if ($show) {
        return ['level' => 'success', 'message' => 'Selected show: ' . $show['name'], 'redirect_url' => url('projects/shows/' . $show['project_id'], ['tab' => 'scan'])];
    }
    return projects_order_transaction(function () use ($project, $pid, $barcode, $operation, $quantity, $key) {
        DB::one('SELECT id FROM projects WHERE id=? FOR UPDATE',[$pid]);
        $project = projects_load($pid);
        if (!$project) {
            throw new InvalidArgumentException('This show was deleted. Reload before continuing.');
        }
        if (!$project['uses_assets'] && $operation !== 'return') {
            throw new InvalidArgumentException('This project no longer uses assets.');
        }
        DB::one('SELECT project_id FROM project_orders WHERE project_id=? FOR UPDATE', [$pid]);
        $previous = DB::one('SELECT * FROM project_asset_operations WHERE project_id=? AND request_key=?', [$pid, $key]);
        if ($previous) {
            $receipt = json_decode($previous['receipt_json'], true);
            if (!can('projects.finance')) {
                unset($receipt['unit_cost']);
            }
            return ['level' => 'warning', 'message' => 'Already recorded; retry did not change stock.', 'receipt' => $receipt, 'operation_id'=>(int)$previous['id']];
        }
        $hits = DB::all('SELECT DISTINCT a.id FROM assets a LEFT JOIN asset_barcodes b ON b.asset_id=a.id WHERE a.deleted_at IS NULL AND (a.tag=? OR a.serial=? OR b.value=?)', [$barcode,$barcode,$barcode]);
        if (count($hits) !== 1) {
            throw new InvalidArgumentException(count($hits) ? 'Ambiguous lookup; use the unique asset tag or barcode.' : 'No item found. Use manual tag, serial or barcode lookup.');
        }
        $asset = DB::one('SELECT a.*,t.name,t.tracking_mode,t.category_id,COALESCE(a.day_rate,t.day_rate) AS eff_day_rate,COALESCE(a.week_rate,t.week_rate) AS eff_week_rate FROM assets a JOIN asset_types t ON t.id=a.asset_type_id WHERE a.id=? FOR UPDATE', [$hits[0]['id']]);
        $line = DB::one('SELECT * FROM project_assets WHERE project_id=? AND asset_id=? FOR UPDATE', [$pid,$asset['id']]);
        $orderLine = DB::one('SELECT * FROM project_order_lines WHERE project_id=? AND asset_type_id=?', [$pid,$asset['asset_type_id']]);
        if (!$line && ($operation !== 'prep' || !$orderLine)) {
            throw new InvalidArgumentException('Item is not allocated to this show. Add its product to the order, then prepare it.');
        }
        $line = $line ?: ['quantity'=>0,'prepared_quantity'=>0,'picked_quantity'=>0,'returned_quantity'=>0];
        $state = projects_order_transition($line, $operation, $quantity);
        if ($asset['tracking_mode'] === 'serial' && ($quantity !== 1 || $state['prepared_quantity'] > 1)) {
            throw new InvalidArgumentException('Serial items can be prepared, picked and returned only once.');
        }
        if ($operation !== 'return') {
            if ($project['assets_released']) {
                throw new InvalidArgumentException('This show has released its stock. Change its status before preparing or picking.');
            }
            if ($asset['archived']) {
                throw new InvalidArgumentException('Archived stock cannot be prepared or picked.');
            }
            foreach (asset_open_jobs((int) $asset['id']) as $job) {
                if ($job['block_assets']) {
                    throw new InvalidArgumentException('Stock blocked by maintenance: ' . $job['title']);
                }
            }
            if ($asset['tracking_mode'] !== 'untracked') {
                $other = projects_order_occupied_stock((int)$asset['id'],$project);
                if ($other + $state['quantity'] - $state['returned_quantity'] > (int) $asset['quantity']) {
                    throw new InvalidArgumentException('Insufficient physical stock; this item is allocated to an overlapping show.');
                }
            }
            if ($operation === 'prep' && $orderLine) {
                $prepared = (int) DB::value('SELECT COALESCE(SUM(pa.prepared_quantity),0) FROM project_assets pa JOIN assets a ON a.id=pa.asset_id WHERE pa.project_id=? AND a.asset_type_id=?', [$pid,$asset['asset_type_id']]);
                if ($prepared + $quantity > (int) $orderLine['required_quantity'] + (int) $orderLine['spare_quantity']) {
                    throw new InvalidArgumentException('Preparing this quantity would exceed the product order total.');
                }
            }
        }
        if (isset($line['id'])) {
            DB::update('project_assets', $state, ['id' => $line['id']]);
        } else {
            DB::insert('project_assets', ['project_id'=>$pid,'asset_id'=>$asset['id']] + $state);
        }
        $cost = $orderLine['rental_price'] ?? hire_price((float)$asset['eff_day_rate'],(float)$asset['eff_week_rate'],hire_days($project['start_at'],$project['end_at']),$line['custom_price'] ?? null,(float)($line['discount_pct'] ?? 0));
        $receipt = ['project_id'=>$pid,'show_name'=>$project['name'],'asset_id'=>(int)$asset['id'],'asset_type_id'=>(int)$asset['asset_type_id'],'tag'=>$asset['tag'],'product'=>$asset['name'],'category_name'=>projects_order_categories()[$asset['category_id']] ?? null,'unit_cost'=>$cost,'operation'=>$operation,'quantity'=>$quantity,'state'=>$state,'actor_id'=>auth_id(),'at'=>date('c')];
        $receipt['components'] = projects_order_components()[$asset['asset_type_id']] ?? [];
        $receipt['linked_accessories'] = array_values(array_filter(projects_order_linked_accessories()[$asset['asset_type_id']] ?? [],fn($link)=>(int)$link['source_asset_id']===(int)$asset['id']));
        $id = DB::insert('project_asset_operations', ['project_id'=>$pid,'asset_id'=>$asset['id'],'operation'=>$operation,'quantity'=>$quantity,'request_key'=>$key,'receipt_json'=>json_encode($receipt, JSON_THROW_ON_ERROR),'created_by'=>auth_id()]);
        audit('project.order_' . $operation, 'project', $pid, ['operation_id'=>$id,'tag'=>$asset['tag'],'quantity'=>$quantity]);
        if (!can('projects.finance')) {
            unset($receipt['unit_cost']);
        }
        return ['level'=>'success','message'=>ucfirst($operation) . ': ' . $asset['tag'] . ' × ' . $quantity, 'receipt'=>$receipt,'operation_id'=>$id];
    });
}
