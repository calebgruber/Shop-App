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
    $result = projects_order_save_lines($pid, (string)input('action'), input('version', '0'), input('lines', '[]'), input('include_components') === '1');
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
