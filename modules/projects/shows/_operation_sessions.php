<?php
defined('APP_ROOT') || exit;
require_once APP_ROOT . '/modules/assets/_lib.php';
require_once __DIR__ . '/_operation_status.php';

function projects_operation_labels(): array
{
    return ['prep'=>'Pull / prepare','pick'=>'Pick','dispatch'=>'Dispatch','return'=>'Return','qc'=>'QC pass'];
}

function projects_operation_revision_label(int $pid): string
{
    $number = DB::value('SELECT r.revision_number FROM project_orders o JOIN project_order_revisions r ON r.id=o.latest_revision_id AND r.project_id=o.project_id WHERE o.project_id=?', [$pid]);
    if (!$number) { return 'Current order · no saved revision'; }
    return 'Current order · latest saved revision ' . (int)$number . ' · may include newer draft changes';
}

function projects_operation_validate_steps(array $steps): array
{
    if (!array_is_list($steps) || count($steps)>5 || array_filter($steps,fn($step)=>!is_string($step))) {
        throw new InvalidArgumentException('Invalid operation steps.');
    }
    $ordered = array_values(array_intersect(array_keys(projects_operation_labels()), $steps));
    if (count($ordered)!==count($steps) || !in_array('return',$steps,true)
        || !array_intersect(['prep','pick','dispatch'],$steps)) {
        throw new InvalidArgumentException('Choose at least one outbound step and Return. Steps follow the stock lifecycle; QC is optional.');
    }
    return $ordered;
}

/** Steps used by shows without their own workflow; Settings › Operations can change it. */
function projects_operation_default_steps(): array
{
    $fallback = ['pick','return','qc'];
    if (!class_exists('DB', false) || !function_exists('setting')) {
        return $fallback;
    }
    try {
        $raw = setting('operations.default_steps', '');
        return $raw ? projects_operation_validate_steps(json_decode((string)$raw,true,32,JSON_THROW_ON_ERROR)) : $fallback;
    } catch (Throwable) {
        return $fallback;
    }
}

function projects_operation_steps(int $pid): array
{
    $raw = DB::value('SELECT steps_json FROM project_operation_workflows WHERE project_id=?',[$pid]);
    return $raw ? projects_operation_validate_steps(json_decode($raw,true,32,JSON_THROW_ON_ERROR)) : projects_operation_default_steps();
}

function projects_operation_field(string $operation): string
{
    return ['prep'=>'prepared_quantity','pick'=>'picked_quantity','dispatch'=>'dispatched_quantity','return'=>'returned_quantity','qc'=>'qc_quantity'][$operation];
}

function projects_operation_identifiers(int $pid): array
{
    $rows = DB::all(
        "SELECT a.asset_type_id, COUNT(DISTINCT a.id) AS asset_count, MIN(NULLIF(a.tag,'')) AS tag, COUNT(DISTINCT NULLIF(a.tag,'')) AS tag_count,
                MIN(NULLIF(b.value,'')) AS sku, COUNT(DISTINCT NULLIF(b.value,'')) AS sku_count
         FROM assets a LEFT JOIN asset_barcodes b ON b.asset_id=a.id AND b.notes='Inventory CSV SKU alias'
         WHERE a.deleted_at IS NULL AND (EXISTS (SELECT 1 FROM project_order_lines l WHERE l.project_id=? AND l.asset_type_id=a.asset_type_id)
             OR EXISTS (SELECT 1 FROM project_assets pa WHERE pa.project_id=? AND pa.asset_id=a.id))
         GROUP BY a.asset_type_id", [$pid,$pid]
    );
    $identifiers = [];
    foreach ($rows as $row) {
        $sku = (string)($row['sku'] ?? '');
        $tag = (string)($row['tag'] ?? '');
        if ($sku !== '') {
            $identifiers[(int)$row['asset_type_id']] = ['label'=>(int)$row['sku_count'] > 1 || (int)$row['asset_count'] > 1 ? 'Example SKU (verify stock)' : 'SKU', 'value'=>$sku];
        } elseif ($tag !== '') {
            $identifiers[(int)$row['asset_type_id']] = ['label'=>(int)$row['tag_count'] > 1 ? 'Example stock tag (verify stock)' : 'Stock tag', 'value'=>$tag];
        }
    }
    return $identifiers;
}

function projects_operation_card_barcodes_enabled(): bool
{
    return (string) setting('operations.card_barcodes', '1') !== '0';
}

function projects_operation_kds_enabled(): bool
{
    return (string) setting('operations.kds_view', '0') === '1';
}

/**
 * Extract numeric geometry from the shared renderer for safe client-side SVG drawing.
 */
function projects_operation_barcode(string $value): ?array
{
    static $cache = [];
    $format = assets_barcode_format();
    $key = $format . "\0" . $value;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        // Codabar's encoder adds its own start/stop characters; embedded markers
        // cannot reliably scan back to the original identifier.
        if (!preg_match('//u', $value) || assets_barcode_value_problem($value, $format) !== null
            || ($format === 'CODABAR' && preg_match('/[A-D]/', $value))) {
            return $cache[$key] = null;
        }
        require_once APP_ROOT . '/modules/assets/barcodes/_render.php';
        $document = new DOMDocument();
        if (!$document->loadXML(assets_barcode_svg($value, $format), LIBXML_NONET)) {
            return $cache[$key] = null;
        }
        $svg = $document->documentElement;
        $width = (float) $svg->getAttribute('width');
        $height = (float) $svg->getAttribute('height');
        $bars = [];
        foreach ($svg->getElementsByTagName('g') as $group) {
            if ($group->getAttribute('id') !== 'bars') { continue; }
            foreach ($group->getElementsByTagName('rect') as $bar) {
                $bars[] = array_map(fn ($attribute) => (float) $bar->getAttribute($attribute), ['x', 'y', 'width', 'height']);
            }
        }
        if ($width <= 0 || $height <= 0 || !$bars) { return $cache[$key] = null; }
        return $cache[$key] = ['value' => $value, 'width' => $width, 'height' => $height, 'bars' => $bars,
            'matrix' => in_array($format, ['QR_CODE', 'DATA_MATRIX', 'AZTEC'], true)];
    } catch (\Throwable $ex) {
        return $cache[$key] = null;
    }
}

/** Include unscanned order products, not just rows with a physical allocation. */
function projects_operation_products(int $pid): array
{
    $products = [];
    foreach (DB::all('SELECT l.asset_type_id,t.name,t.category_id,l.required_quantity+l.spare_quantity AS expected FROM project_order_lines l JOIN asset_types t ON t.id=l.asset_type_id WHERE l.project_id=?',[$pid]) as $line) {
        $products[$line['asset_type_id']] = $line + ['state'=>array_fill_keys(['quantity','prepared_quantity','picked_quantity','dispatched_quantity','returned_quantity','qc_quantity'],0)];
    }
    foreach (DB::all('SELECT a.asset_type_id,t.name,t.category_id,SUM(pa.quantity) AS quantity,SUM(pa.prepared_quantity) AS prepared_quantity,SUM(pa.picked_quantity) AS picked_quantity,SUM(pa.dispatched_quantity) AS dispatched_quantity,SUM(pa.returned_quantity) AS returned_quantity,SUM(pa.qc_quantity) AS qc_quantity FROM project_assets pa JOIN assets a ON a.id=pa.asset_id JOIN asset_types t ON t.id=a.asset_type_id WHERE pa.project_id=? GROUP BY a.asset_type_id,t.name,t.category_id',[$pid]) as $line) {
        $id = $line['asset_type_id'];
        $products[$id] ??= ['asset_type_id'=>$id,'name'=>$line['name'],'category_id'=>$line['category_id'],'expected'=>(int)$line['quantity']];
        foreach (['quantity','prepared_quantity','picked_quantity','dispatched_quantity','returned_quantity','qc_quantity'] as $field) {
            $products[$id]['state'][$field] = (int)$line[$field];
        }
    }
    $categories = projects_order_categories();
    $identifiers = projects_operation_identifiers($pid);
    $barcodes = projects_operation_card_barcodes_enabled();
    foreach ($products as &$product) {
        $product['asset_type_id'] = (int)$product['asset_type_id'];
        $product['expected'] = (int)$product['expected'];
        $product['category'] = $categories[$product['category_id']] ?? 'Uncategorised';
        $product['identifier'] = $identifiers[$product['asset_type_id']] ?? null;
        $product['barcode'] = $barcodes && $product['identifier'] ? projects_operation_barcode((string) $product['identifier']['value']) : null;
    }
    return array_values($products);
}

function projects_operation_finish(array $project): array
{
    $pid = (int)$project['id'];
    $operation = enum_in('operation',array_keys(projects_operation_labels()),'');
    $key = str_in('request_key',64);
    $raw = input('operation_ids','[]');
    if (!$operation || !preg_match('/^[a-zA-Z0-9-]{16,64}$/D',$key) || !is_string($raw) || strlen($raw)>50000) {
        throw new InvalidArgumentException('Invalid session request.');
    }
    $ids = json_decode($raw,true,32,JSON_THROW_ON_ERROR);
    if (!is_array($ids) || !array_is_list($ids) || count($ids)>2000
        || count(array_unique($ids,SORT_REGULAR))!==count($ids)
        || array_filter($ids,fn($id)=>!is_int($id) || $id<1)) {
        throw new InvalidArgumentException('Invalid session operation list (maximum 2000 scans).');
    }
    sort($ids);
    return projects_order_transaction(function () use ($pid,$project,$operation,$key,$ids) {
        DB::one('SELECT id FROM projects WHERE id=? FOR UPDATE',[$pid]);
        if (!projects_load($pid)) {
            throw new InvalidArgumentException('This show was deleted.');
        }
        $previous = DB::one('SELECT * FROM project_operation_sessions WHERE project_id=? AND request_key=?',[$pid,$key]);
        if ($previous) {
            $receipt = json_decode($previous['receipt_json'],true);
            if ((int)$previous['created_by']!==auth_id() || $previous['operation']!==$operation || $receipt['operation_ids']!==$ids) {
                throw new InvalidArgumentException('Session request key already used.');
            }
            return ['session_id'=>(int)$previous['id'],'receipt_url'=>url('operations/receipts/'.$previous['id']),'message'=>'Session already finished. Stock was not changed.'];
        }
        if (!in_array($operation,projects_operation_steps($pid),true)) {
            throw new InvalidArgumentException('This step is disabled for this show.');
        }
        $lines = [];
        $claimed = [];
        foreach ($ids as $id) {
            $record = DB::one('SELECT * FROM project_asset_operations WHERE id=? AND project_id=? AND operation=? AND created_by=?',[$id,$pid,$operation,auth_id()]);
            if (!$record) {
                throw new InvalidArgumentException('A session scan does not belong to this show, operation and operator.');
            }
            if (DB::value('SELECT session_id FROM project_operation_session_scans WHERE operation_id=?',[$id])) {
                $claimed[] = $id;
            }
            $r = json_decode($record['receipt_json'],true);
            $type = $r['asset_type_id'];
            $lines[$type] ??= ['product'=>$r['product'],'category'=>$r['category_name'] ?? 'Uncategorised','quantity'=>0,'tags'=>[]];
            $lines[$type]['quantity'] += (int)$record['quantity'];
            foreach ($r['allocations'] ?? [$r] as $allocation) {
                $lines[$type]['tags'][] = $allocation['tag'];
            }
            if ($claimed) {
                return ['error'=>'Some scans were already included in a finished session. They have been removed from this tab; finish again for any remaining scans.','finished_operation_ids'=>$claimed];
            }
        }
        $receipt = ['project_id'=>$pid,'show_name'=>$project['name'],'operation'=>$operation,'operation_ids'=>$ids,
            'actor_id'=>auth_id(),'at'=>date('c'),'lines'=>array_values($lines),'progress'=>projects_operation_products($pid),
            'steps'=>projects_operation_steps($pid),'note'=>'Partial session receipt. Finishing does not complete the show or release unreturned stock.'];
        $id = DB::insert('project_operation_sessions',['project_id'=>$pid,'operation'=>$operation,'request_key'=>$key,'created_by'=>auth_id(),'receipt_json'=>json_encode($receipt,JSON_THROW_ON_ERROR)]);
        foreach ($ids as $operationId) {
            DB::insert('project_operation_session_scans',['session_id'=>$id,'operation_id'=>$operationId]);
        }
        audit('project.operation_finish','project',$pid,['session_id'=>$id,'scans'=>count($ids)]);
        $statusChange = projects_operation_is_complete(projects_operation_products($pid),$operation)
            ? projects_operation_apply_status($pid,$operation,'finish') : null;
        return ['session_id'=>$id,'receipt_url'=>url('operations/receipts/'.$id),'message'=>'Session finished. Remaining products can be processed later.'
            .($statusChange ? ' Show status changed to '.$statusChange['to'].'.' : ''),'status_change'=>$statusChange];
    });
}
