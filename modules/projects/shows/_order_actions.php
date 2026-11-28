<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/_order.php';
require_perm(input('action') === 'order_scan' ? 'operations.manage' : 'projects.assets');
if (!csrf_valid()) {
    json_response(['error'=>'Your session token expired. Reload before saving.'], 419);
}
if (!$project['uses_assets'] && !(input('action') === 'order_scan' && in_array(input('operation'),['return','qc'],true))) {
    json_response(['error'=>'This project does not use assets.'], 400);
}
try {
    DB::transaction(function () use ($pid) {
        assets_lock_identifiers();
        projects_order_header($pid, true);
    });
    if (input('action') === 'order_scan') {
        json_response(projects_order_scan($project));
    }
    $result = projects_order_transaction(function () use ($project, $pid) {
        DB::one('SELECT id FROM projects WHERE id=? FOR UPDATE',[$pid]);
        $project = projects_load($pid);
        if (!$project) {
            throw new InvalidArgumentException('This show was deleted. Reload before continuing.');
        }
        if (!$project['uses_assets']) {
            throw new InvalidArgumentException('This project no longer uses assets.');
        }
        $header = DB::one('SELECT * FROM project_orders WHERE project_id=? FOR UPDATE', [$pid]);
        $version = projects_order_quantity(input('version', '0'));
        if ((int)$header['version'] !== $version) {
            throw new RuntimeException('Another editor changed this order. Your edits are retained locally; reload latest before continuing.', 409);
        }
        if ($version === 0 && DB::value('SELECT 1 FROM project_assets WHERE project_id=? LIMIT 1', [$pid])) {
            throw new InvalidArgumentException(values_enabled()
                ? 'Saving an order would replace legacy allocation hire charges. Retain this show for finance and receipts and duplicate it to create a new product order. Legacy prices and receipts are not converted.'
                : 'Saving an order would replace legacy allocations. Retain this show for historical receipts and duplicate it to create a new product order.');
        }
        $raw = input('lines', '[]');
        if (!is_string($raw) || strlen($raw) > 1000000) {
            throw new InvalidArgumentException('Order is too large.');
        }
        $lines = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (input('action') === 'order_create' && !empty($header['created_at'])) {
            throw new InvalidArgumentException('The initial order already exists.');
        }
        if (input('action') === 'order_revision' && empty($header['created_at'])) {
            throw new InvalidArgumentException('Create the initial order before creating a revision.');
        }
        if (!is_array($lines) || count($lines) > 1000) {
            throw new InvalidArgumentException('Order must contain at most 1000 products.');
        }
        if (input('include_components') === '1') {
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
                throw new InvalidArgumentException(input('action') === 'order_revision' && !$type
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
        if (in_array(input('action'),['order_create','order_revision'],true)) {
            return projects_order_record_revision($project,$header,input('action') === 'order_create');
        }
        return ['version'=>$header['version'],'created'=>!empty($header['created_at'])];
    });
    if (input('include_components') === '1') {
        $result['snapshot'] = projects_order_public_snapshot(projects_order_snapshot($project));
    }
    json_response($result + ['level'=>'success','message'=>isset($result['revision_id']) ? 'Created immutable snapshot '.$result['revision_number'] : 'Draft saved']);
} catch (InvalidArgumentException | JsonException $e) {
    json_response(['error'=>$e->getMessage(),'level'=>'error'], 422);
} catch (RuntimeException $e) {
    if ($e->getCode() === 409) {
        json_response(['error'=>$e->getMessage(),'level'=>'warning'], 409);
    }
    throw $e;
}
