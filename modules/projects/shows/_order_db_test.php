<?php
/**
 * Opt-in sandbox integration regression: php modules/projects/shows/_order_db_test.php
 * Requires an installed MySQL application. Creates and removes its own fixtures.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__,3) . '/app/bootstrap.php';
require __DIR__ . '/../_lib.php';
require __DIR__ . '/_order.php';
$user = DB::one("SELECT u.id,u.password_hash FROM users u JOIN roles r ON r.id=u.role_id WHERE u.is_active=1 AND u.deleted_at IS NULL AND r.permissions LIKE '%\"*\"%' LIMIT 1");
if (!$user) {
    throw new RuntimeException('Sandbox requires an active administrator.');
}
$_SESSION = ['user_id'=>$user['id'],'pw_fingerprint'=>password_fingerprint($user['password_hash'])];
$projects = [];
$types = [];
$assets = [];
$barcodes = [];
$projectTypes = [];
$assignmentStatuses = [];
$testUsers = [];
$testRoles = [];
$children = [];
$checks = 0;
$assert = function (bool $ok,string $name) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException('Failed: ' . $name);
    }
    $checks++;
    echo "PASS $name\n";
};
$scan = function (int $pid,int $asset,string $operation,int $quantity): array {
    $_POST = ['barcode'=>DB::value('SELECT tag FROM assets WHERE id=?',[$asset]),'operation'=>$operation,'quantity'=>(string)$quantity,'request_key'=>bin2hex(random_bytes(16))];
    return projects_order_scan(projects_load($pid));
};
$reject = function (callable $fn,string $name) use ($assert): void {
    try {
        $fn();
    } catch (InvalidArgumentException $e) {
        $assert(true,$name);
        return;
    }
    $assert(false,$name);
};
$save = function (int $pid,string $action,int $version,array $lines,array $extra=[],?array $asUser=null) use ($user): array {
    $asUser ??= $user;
    $post = $extra + ['action'=>$action,'version'=>(string)$version,'lines'=>json_encode($lines),'_csrf'=>'regression-token'];
    $endpoint = in_array($action, ['live','items'], true) ? APP_ROOT.'/modules/operations/_workflow.php' : __DIR__.'/_order_actions.php';
    $request = in_array($action, ['live','items'], true)
        ? '$_POST=[];$_GET='.var_export(['show_id'=>$pid,'operations_api'=>$action,'after_id'=>(int)($extra['after_id'] ?? 0),'q'=>$extra['q'] ?? '','offset'=>(int)($extra['offset'] ?? 0)],true).';$scanOperation="prep";'
        : '$_POST='.var_export($post,true).';';
    $code = 'require '.var_export(APP_ROOT.'/app/bootstrap.php',true).';require '.var_export(__DIR__.'/../_lib.php',true).';'
        .'$u=DB::one("SELECT id,password_hash FROM users WHERE id=?",['.(int)$asUser['id'].']);'
        .'$_SESSION=["user_id"=>$u["id"],"pw_fingerprint"=>password_fingerprint($u["password_hash"]),"_csrf"=>"regression-token"];'
        .$request.'$pid='.$pid.';$project=projects_load($pid);require '.var_export($endpoint,true).';';
    $process = proc_open([PHP_BINARY,'-r',$code],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,APP_ROOT);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start draft regression worker.');
    }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process)!==0) {
        throw new RuntimeException('Draft worker failed: '.$error);
    }
    return json_decode($output,true,32,JSON_THROW_ON_ERROR);
};
$import = function (int $pid,array $query,?array $asUser=null) use ($user): array {
    $asUser ??= $user;
    $code = 'require '.var_export(APP_ROOT.'/app/bootstrap.php',true).';'
        .'$u=DB::one("SELECT id,password_hash FROM users WHERE id=?",['.(int)$asUser['id'].']);'
        .'$_SESSION=["user_id"=>$u["id"],"pw_fingerprint"=>password_fingerprint($u["password_hash"])];'
        .'$_GET='.var_export($query,true).';$GLOBALS["APP_ROUTE"]=["ids"=>['.$pid.']];'
        .'try { require '.var_export(__DIR__.'/view.php',true).'; } catch (HttpException $e) { echo json_encode(["denied"=>true]); }';
    $process = proc_open([PHP_BINARY,'-r',$code],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,APP_ROOT);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start import regression worker.');
    }
    fclose($pipes[0]); $output=stream_get_contents($pipes[1]); $error=stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($process)!==0) {
        throw new RuntimeException('Import worker failed: '.$error);
    }
    return json_decode($output,true,32,JSON_THROW_ON_ERROR);
};
$showRequest = function (int $pid,array $get,array $post=[],?array $asUser=null) use ($user): string {
    $asUser ??= $user;
    $code = 'require '.var_export(APP_ROOT.'/app/bootstrap.php',true).';'
        .'$u=DB::one("SELECT id,password_hash FROM users WHERE id=?",['.(int)$asUser['id'].']);'
        .'$_SESSION=["user_id"=>$u["id"],"pw_fingerprint"=>password_fingerprint($u["password_hash"]),"_csrf"=>"regression-token"];'
        .'$_GET='.var_export($get,true).';$_POST='.var_export($post,true).';'
        .'$_SERVER["REQUEST_METHOD"]='.var_export($post ? 'POST' : 'GET',true).';'
        .'$GLOBALS["APP_ROUTE"]=["ids"=>['.$pid.']];try { require '.var_export(__DIR__.'/view.php',true).'; } catch (HttpException $e) { echo json_encode(["denied"=>$e->status]); }';
    $process = proc_open([PHP_BINARY,'-r',$code],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,APP_ROOT);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start show regression worker.');
    }
    fclose($pipes[0]); $output=stream_get_contents($pipes[1]); $error=stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($process)!==0) {
        throw new RuntimeException('Show worker failed: '.$error);
    }
    return $output;
};
try {
    $draftPid = DB::insert('projects',['name'=>'Manual order regression '.bin2hex(random_bytes(4))]);
    $projects[] = $draftPid;
    $draftType = DB::insert('asset_types',['name'=>'Zero-stock catalogue regression '.bin2hex(random_bytes(4)),'tracking_mode'=>'bulk']);
    $types[] = $draftType;
    projects_order_header($draftPid,true);
    $draftLines = [['asset_type_id'=>$draftType,'required_quantity'=>2,'spare_quantity'=>0]];
    $assert(in_array($draftType,array_column(projects_order_catalog(projects_load($draftPid)),'id')),'initial catalogue includes zero-stock products');
    $assert($save($draftPid,'order_save',0,$draftLines)['version']===1,'autosave advances draft concurrency');
    $assert((int)DB::value('SELECT COUNT(*) FROM project_order_revisions WHERE project_id=?',[$draftPid])===0,'autosave creates no revisions');
    $assert(empty(projects_order_header($draftPid)['created_at']),'autosaved draft is not an initial order');
    $draftAsset = DB::insert('assets',['asset_type_id'=>$draftType,'tag'=>'DRAFT-REGRESSION-'.bin2hex(random_bytes(8)),'quantity'=>5]);
    $assets[] = $draftAsset;
    $legacyFlow = DB::insert('projects',['name'=>'Legacy scan flow '.bin2hex(random_bytes(4))]);
    $newShow = DB::insert('projects',['name'=>'Fresh scan gate '.bin2hex(random_bytes(4))]);
    $draftOnly = DB::insert('projects',['name'=>'Draft scan gate '.bin2hex(random_bytes(4))]);
    $projects[] = $legacyFlow; $projects[] = $newShow; $projects[] = $draftOnly;
    $legacyStock = DB::insert('assets',['asset_type_id'=>$draftType,'tag'=>'LEGACY-FLOW-'.bin2hex(random_bytes(8)),'quantity'=>2]);
    $unallocatedStock = DB::insert('assets',['asset_type_id'=>$draftType,'tag'=>'UNALLOCATED-'.bin2hex(random_bytes(8)),'quantity'=>2]);
    $assets[] = $legacyStock; $assets[] = $unallocatedStock;
    projects_order_header($legacyFlow,true); projects_order_header($newShow,true);
    DB::insert('project_assets',['project_id'=>$legacyFlow,'asset_id'=>$legacyStock,'quantity'=>2,'custom_price'=>23,'discount_pct'=>10]);
    DB::insert('project_order_lines',['project_id'=>$legacyFlow,'asset_type_id'=>$draftType,'required_quantity'=>0,'rental_price'=>1]);
    DB::insert('project_order_lines',['project_id'=>$newShow,'asset_type_id'=>$draftType,'required_quantity'=>2,'rental_price'=>1]);
    $assert($save($draftOnly,'order_save',0,$draftLines)['version']===1,'draft-only show initialized without a snapshot');
    DB::insert('project_assets',['project_id'=>$draftOnly,'asset_id'=>$unallocatedStock,'quantity'=>1]);
    $legacyHire = project_finance(projects_load($legacyFlow))['hire'];
    $reject(fn()=>$scan($newShow,$unallocatedStock,'prep',1),'new version-zero show still requires initial order');
    $reject(fn()=>$scan($legacyFlow,$unallocatedStock,'prep',1),'legacy scan cannot add unallocated stock even with an order line');
    $reject(fn()=>$scan($draftOnly,$unallocatedStock,'prep',1),'non-legacy draft still requires initial order even with an allocation');
    DB::update('assets',['archived'=>1],['id'=>$legacyStock]);
    $reject(fn()=>$scan($legacyFlow,$legacyStock,'prep',1),'legacy scan still rejects archived stock');
    DB::update('assets',['archived'=>0],['id'=>$legacyStock]);
    $key = bin2hex(random_bytes(16));
    $_POST = ['barcode'=>DB::value('SELECT tag FROM assets WHERE id=?',[$legacyStock]),'operation'=>'prep','quantity'=>'1','request_key'=>$key];
    $first = projects_order_scan(projects_load($legacyFlow));
    $retry = projects_order_scan(projects_load($legacyFlow));
    $assert($first['operation_id']===$retry['operation_id'] && $retry['level']==='warning','legacy scan retry remains idempotent');
    $assert((float)$first['receipt']['unit_cost']===20.7,'legacy receipt uses allocation price and discount, not draft price');
    $reject(fn()=>$scan($legacyFlow,$legacyStock,'prep',2),'legacy preparation cannot exceed original allocation');
    foreach (['pick','dispatch','return'] as $operation) {
        $assert($scan($legacyFlow,$legacyStock,$operation,1)['level']==='success','legacy '.$operation.' succeeds');
    }
    $legacyState = DB::one('SELECT * FROM project_assets WHERE project_id=? AND asset_id=?',[$legacyFlow,$legacyStock]);
    $assert((int)$legacyState['quantity']===2 && (int)$legacyState['returned_quantity']===1,'legacy workflow preserves reservation quantity and returns stock');
    $assert((int)projects_order_header($legacyFlow)['version']===0 && project_finance(projects_load($legacyFlow))['hire']===$legacyHire && (float)DB::value('SELECT rental_price FROM project_order_lines WHERE project_id=? AND asset_type_id=?',[$legacyFlow,$draftType])===1.0,'legacy scans do not change finance or draft prices');
    $assert((int)DB::value('SELECT COUNT(*) FROM project_assets WHERE project_id=?',[$legacyFlow])===1,'legacy scan never creates physical allocations');
    $sharedShow = DB::insert('projects',['name'=>'Shared stock flow '.bin2hex(random_bytes(4))]);
    $projects[] = $sharedShow;
    projects_order_header($sharedShow,true);
    $sharedTag = 'SHARED-'.bin2hex(random_bytes(8));
    $sharedA = DB::insert('assets',['asset_type_id'=>$draftType,'tag'=>$sharedTag,'quantity'=>2]);
    $sharedB = DB::insert('assets',['asset_type_id'=>$draftType,'tag'=>$sharedTag,'quantity'=>3]);
    $assets[]=$sharedA; $assets[]=$sharedB;
    DB::insert('project_assets',['project_id'=>$sharedShow,'asset_id'=>$sharedA,'quantity'=>2,'custom_price'=>10]);
    DB::insert('project_assets',['project_id'=>$sharedShow,'asset_id'=>$sharedB,'quantity'=>3,'custom_price'=>20]);
    $sharedKey = bin2hex(random_bytes(16));
    $_POST = ['barcode'=>$sharedTag,'operation'=>'prep','quantity'=>'5','request_key'=>$sharedKey];
    DB::update('assets',['archived'=>1],['id'=>$sharedB]);
    $reject(fn()=>projects_order_scan(projects_load($sharedShow)),'shared prep does not use archived batches');
    $assert((int)DB::value('SELECT SUM(prepared_quantity) FROM project_assets WHERE project_id=?',[$sharedShow])===0, 'insufficient shared prep rolls back all batches');
    DB::update('assets',['archived'=>0],['id'=>$sharedB]);
    $otherShow = DB::insert('projects',['name'=>'Shared stock reservation '.bin2hex(random_bytes(4))]);
    $projects[]=$otherShow;
    DB::insert('project_assets',['project_id'=>$otherShow,'asset_id'=>$sharedB,'quantity'=>3]);
    $reject(fn()=>projects_order_scan(projects_load($sharedShow)),'shared prep respects overlapping reservations');
    DB::delete('project_assets',['project_id'=>$otherShow,'asset_id'=>$sharedB]);
    $sharedReceipt = projects_order_scan(projects_load($sharedShow));
    $assert(array_column($sharedReceipt['receipt']['allocations'],'asset_id')===[$sharedA,$sharedB]
        && array_column($sharedReceipt['receipt']['allocations'],'quantity')===[2,3], 'shared prep deterministically spans existing batches');
    $assert(array_map('floatval',array_column($sharedReceipt['receipt']['allocations'],'unit_cost'))===[10.0,20.0], 'multirow receipt snapshots each allocation price');
    $assert(projects_order_scan(projects_load($sharedShow))['operation_id']===$sharedReceipt['operation_id'], 'multirow retry has one immutable receipt');
    DB::update('assets',['tag'=>$sharedTag.'-changed'],['id'=>$sharedA]);
    $assert(projects_order_scan(projects_load($sharedShow))['operation_id']===$sharedReceipt['operation_id'], 'retry uses recorded input after identifiers change');
    DB::update('assets',['tag'=>$sharedTag],['id'=>$sharedA]);
    $_POST['quantity']='4';
    $reject(fn()=>projects_order_scan(projects_load($sharedShow)),'multirow key cannot be reused with changed quantity');
    DB::update('assets',['serial'=>$sharedTag],['id'=>$sharedA]);
    $_POST=['barcode'=>$sharedTag,'operation'=>'pick','quantity'=>'1','request_key'=>bin2hex(random_bytes(16))];
    $reject(fn()=>projects_order_scan(projects_load($sharedShow)),'manufacturer serial collision is not treated as a shared code');
    DB::update('assets',['serial'=>null],['id'=>$sharedA]);
    foreach (['pick','dispatch','return','qc'] as $step) {
        $_POST=['barcode'=>$sharedTag,'operation'=>$step,'quantity'=>'3','request_key'=>bin2hex(random_bytes(16))];
        $result=projects_order_scan(projects_load($sharedShow));
        $assert(array_column($result['receipt']['allocations'],'quantity')===[2,1], 'shared '.$step.' follows per-batch lifecycle');
    }
    $_POST=['barcode'=>$sharedTag,'operation'=>'qc','quantity'=>'3','request_key'=>bin2hex(random_bytes(16))];
    $reject(fn()=>projects_order_scan(projects_load($sharedShow)),'shared QC cannot exceed returned quantities');
    $assert((int)DB::value('SELECT SUM(qc_quantity) FROM project_assets WHERE project_id=?',[$sharedShow])===3, 'failed shared scan leaves every batch unchanged');
    $foreignType = DB::insert('asset_types',['name'=>'Conflicting product '.bin2hex(random_bytes(4)),'tracking_mode'=>'bulk']);
    $types[]=$foreignType;
    $foreignAsset = DB::insert('assets',['asset_type_id'=>$foreignType,'tag'=>$sharedTag,'quantity'=>1]);
    $assets[]=$foreignAsset;
    $_POST=['barcode'=>$sharedTag,'operation'=>'pick','quantity'=>'1','request_key'=>bin2hex(random_bytes(16))];
    $reject(fn()=>projects_order_scan(projects_load($sharedShow)),'cross-product identifier ambiguity rejected');
    DB::delete('assets',['id'=>$foreignAsset]);
    $orderedShow = DB::insert('projects',['name'=>'Shared product order '.bin2hex(random_bytes(4))]);
    $projects[]=$orderedShow;
    projects_order_header($orderedShow,true);
    DB::update('project_orders',['created_at'=>date('Y-m-d H:i:s')],['project_id'=>$orderedShow]);
    DB::insert('project_order_lines',['project_id'=>$orderedShow,'asset_type_id'=>$draftType,'required_quantity'=>4,'rental_price'=>11]);
    $orderedTag = 'ORDERED-'.bin2hex(random_bytes(8));
    $orderedA=DB::insert('assets',['asset_type_id'=>$draftType,'tag'=>$orderedTag,'quantity'=>2]);
    $orderedB=DB::insert('assets',['asset_type_id'=>$draftType,'tag'=>$orderedTag,'quantity'=>3]);
    $assets[]=$orderedA; $assets[]=$orderedB;
    $manualShow = DB::insert('projects',['name'=>'Manual search flow '.bin2hex(random_bytes(4))]);
    $projects[] = $manualShow;
    projects_order_header($manualShow,true);
    DB::update('project_orders',['created_at'=>date('Y-m-d H:i:s'),'version'=>1],['project_id'=>$manualShow]);
    $manualType = DB::insert('asset_types',['name'=>'Manual unique product '.bin2hex(random_bytes(4)),'tracking_mode'=>'bulk']);
    $types[] = $manualType;
    $manualTag = 'MANUAL-'.bin2hex(random_bytes(8));
    $manualA = DB::insert('assets',['asset_type_id'=>$manualType,'tag'=>$manualTag,'quantity'=>2]);
    $manualB = DB::insert('assets',['asset_type_id'=>$manualType,'tag'=>$manualTag,'quantity'=>2]);
    $assets[] = $manualA; $assets[] = $manualB;
    DB::insert('project_order_lines',['project_id'=>$manualShow,'asset_type_id'=>$manualType,'required_quantity'=>4]);
    $search = $save($manualShow,'items',0,[],['q'=>$manualTag]);
    $assert(count($search['items'])===2 && array_column($search['items'],'id')===[$manualA,$manualB],'search returns distinct batches for a shared tag');
    $later = $save($manualShow,'items',0,[],['q'=>$manualTag,'offset'=>1]);
    $assert(array_column($later['items'],'id')===[$manualB], 'search pagination returns the next stock record');
    $byId = $save($manualShow,'items',0,[],['q'=>(string)$manualB]);
    $assert(in_array($manualB,array_column($byId['items'],'id'),true),'stock ID can find a specific shared-tag batch');
    $assert($save($manualShow,'items',0,[],['q'=>'not-present-'.bin2hex(random_bytes(8))])['items']===[],'search excludes unrelated stock');
    $manualKey = bin2hex(random_bytes(16));
    $_POST=['asset_id'=>(string)$manualB,'operation'=>'prep','quantity'=>'2','request_key'=>$manualKey];
    $manual = projects_order_scan(projects_load($manualShow));
    $assert($manual['receipt']['selected_asset_id']===$manualB && array_column($manual['receipt']['allocations'],'asset_id')===[$manualB], 'manual selection processes the chosen shared-tag batch only');
    $assert(projects_order_scan(projects_load($manualShow))['operation_id']===$manual['operation_id'],'manual selection retry is idempotent');
    $_POST['asset_id']=(string)$manualA;
    $reject(fn()=>projects_order_scan(projects_load($manualShow)),'manual retry key cannot select another item');
    $_POST=['barcode'=>$manualTag,'operation'=>'prep','quantity'=>'2','request_key'=>$manualKey];
    $reject(fn()=>projects_order_scan(projects_load($manualShow)),'barcode cannot reuse a manual request key');
    $_POST=['asset_id'=>(string)$manualA,'barcode'=>$manualTag,'operation'=>'prep','quantity'=>'1','request_key'=>bin2hex(random_bytes(16))];
    $reject(fn()=>projects_order_scan(projects_load($manualShow)),'manual selection rejects mixed identities');
    $_POST=['asset_id'=>(string)$manualA,'operation'=>'pick','quantity'=>'1','request_key'=>bin2hex(random_bytes(16))];
    $reject(fn()=>projects_order_scan(projects_load($manualShow)),'manual selection enforces previous stage');
    DB::update('assets',['archived'=>1],['id'=>$manualA]);
    $_POST['operation']='prep';
    $reject(fn()=>projects_order_scan(projects_load($manualShow)),'manual preparation rejects archived stock');
    DB::update('assets',['archived'=>0],['id'=>$manualA]);
    foreach (['pick','dispatch','return','qc'] as $step) {
        $_POST=['asset_id'=>(string)$manualB,'operation'=>$step,'quantity'=>'2','request_key'=>bin2hex(random_bytes(16))];
        $result=projects_order_scan(projects_load($manualShow));
        $assert($result['receipt']['asset_id']===$manualB,'manual selection records '.$step.' using the regular lifecycle');
    }
    $alias='ALIAS-'.bin2hex(random_bytes(8));
    DB::insert('asset_barcodes',['asset_id'=>$orderedA,'value'=>$alias,'type'=>'CODE_128']);
    DB::insert('asset_barcodes',['asset_id'=>$orderedB,'value'=>$alias,'type'=>'CODE_128']);
    $_POST=['barcode'=>$alias,'operation'=>'prep','quantity'=>'5','request_key'=>bin2hex(random_bytes(16))];
    $reject(fn()=>projects_order_scan(projects_load($orderedShow)),'shared prep respects product order total');
    $_POST['quantity']='4';
    $orderedReceipt=projects_order_scan(projects_load($orderedShow));
    $assert(array_column($orderedReceipt['receipt']['allocations'],'quantity')===[2,2], 'shared barcode creates deterministic order allocations');
    $assert((int)DB::value('SELECT COUNT(*) FROM project_assets WHERE project_id=?',[$orderedShow])===2, 'shared prep creates all allocation rows');
    $legacyCode = 'require '.var_export(APP_ROOT.'/app/bootstrap.php',true).';require '.var_export(__DIR__.'/../_lib.php',true).';require '.var_export(__DIR__.'/_order.php',true).';'
        .'$u=DB::one("SELECT id,password_hash FROM users WHERE id=?",['.(int)$user['id'].']);'
        .'$_SESSION=["user_id"=>$u["id"],"pw_fingerprint"=>password_fingerprint($u["password_hash"])];'
        .'$_POST=["action"=>"assets_add","asset_ids"=>['.$draftAsset.']];$pid='.$draftPid.';$project=projects_load($pid);require '.var_export(__DIR__.'/_actions.php',true).';';
    $worker = proc_open([PHP_BINARY,'-r',$legacyCode],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,APP_ROOT);
    if (!is_resource($worker)) {
        throw new RuntimeException('Could not start legacy-add regression worker.');
    }
    fclose($pipes[0]); stream_get_contents($pipes[1]); $legacyError=stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
    $assert(proc_close($worker)===0,'legacy add request handled: '.$legacyError);
    $assert((int)DB::value('SELECT COUNT(*) FROM project_assets WHERE project_id=?',[$draftPid])===0,'legacy direct asset add cannot bypass order and scans');
    $mappingAsset = DB::insert('assets',['asset_type_id'=>$draftType,'tag'=>'MAPPING-'.bin2hex(random_bytes(8)),'quantity'=>2]);
    $assets[] = $mappingAsset;
    $oldTag = DB::value('SELECT tag FROM assets WHERE id=?',[$draftAsset]);
    $ambiguousTag = 'SHARED-MAPPING-'.bin2hex(random_bytes(8));
    DB::insert('asset_barcodes',['asset_id'=>$legacyStock,'value'=>$ambiguousTag,'type'=>'CODE_128']);
    DB::insert('asset_barcodes',['asset_id'=>$draftAsset,'value'=>$ambiguousTag,'type'=>'CODE_128']);
    DB::pdo()->beginTransaction();
    assets_lock_identifiers();
    $resolveCode = 'require '.var_export(APP_ROOT.'/app/bootstrap.php',true).';require '.var_export(__DIR__.'/../_lib.php',true).';require '.var_export(__DIR__.'/_order.php',true).';'
        .'$_POST=["action"=>"test_unknown"];$pid='.$draftPid.';$project=projects_load($pid);try{require '.var_export(__DIR__.'/_actions.php',true).';}catch(HttpException $e){}'
        .'echo "ready\n";flush();$warnings=[];$ids=projects_order_transaction(function()use($resolveLegacyAssetTags,&$warnings){assets_lock_identifiers();return $resolveLegacyAssetTags(['.$legacyStock.'],['.var_export($oldTag,true).','.var_export($ambiguousTag,true).'],$warnings);});'
        .'echo json_encode(["ids"=>$ids,"warnings"=>$warnings]);';
    $resolver = proc_open([PHP_BINARY,'-r',$resolveCode],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$resolvePipes,APP_ROOT);
    if (!is_resource($resolver)) {
        throw new RuntimeException('Could not start legacy identifier resolver.');
    }
    fclose($resolvePipes[0]);
    $children[] = [$resolver,$resolvePipes];
    $assert(trim((string)fgets($resolvePipes[1]))==='ready','legacy identifier resolver starts while namespace locked');
    usleep(300000);
    $assert(proc_get_status($resolver)['running'],'legacy identifier lookup waits for namespace lock');
    DB::update('assets',['tag'=>'CHANGED-'.bin2hex(random_bytes(8))],['id'=>$draftAsset]);
    DB::update('assets',['tag'=>$oldTag],['id'=>$mappingAsset]);
    DB::pdo()->commit();
    $resolvedOutput=stream_get_contents($resolvePipes[1]); $resolvedError=stream_get_contents($resolvePipes[2]);
    fclose($resolvePipes[1]); fclose($resolvePipes[2]);
    $assert(proc_close($resolver)===0,'legacy identifier resolver completed: '.$resolvedError);
    $children = [];
    $resolved=json_decode($resolvedOutput,true,32,JSON_THROW_ON_ERROR);
    $expected=[$legacyStock,$mappingAsset]; sort($expected,SORT_NUMERIC);
    $assert($resolved['ids']===$expected && count($resolved['warnings'])===1 && str_contains($resolved['warnings'][0],'matches multiple assets'),
        'legacy typed code uses post-lock owner, rejects ambiguous code and retains explicit selections');
    $reject(fn()=>$scan($draftPid,$draftAsset,'prep',1),'fresh prep request on draft-only order rejected');
    $assert((int)DB::value('SELECT COUNT(*) FROM project_asset_operations WHERE project_id=?',[$draftPid])===0,'draft-only scan creates no receipt or stock movement');
    $assert(isset($save($draftPid,'order_revision',1,$draftLines)['error']),'manual revision before initial order rejected');
    $initial = $save($draftPid,'order_create',1,$draftLines);
    $assert($initial['version']===2 && $initial['revision_number']===1,'initial snapshot has separate human and concurrency versions');
    $initialJson = DB::value('SELECT snapshot_json FROM project_order_revisions WHERE id=?',[$initial['revision_id']]);
    $draftLines[0]['required_quantity']=3;
    $assert($save($draftPid,'order_save',2,$draftLines)['version']===3,'post-initial edits autosave draft only');
    $assert((int)DB::value('SELECT COUNT(*) FROM project_order_revisions WHERE project_id=?',[$draftPid])===1,'post-initial autosave creates no revision');
    $assert(isset($save($draftPid,'order_save',2,$draftLines)['error']),'stale draft concurrency rejected');
    $assert(isset($save($draftPid,'order_create',3,$draftLines)['error']),'duplicate initial order rejected');
    $manual = $save($draftPid,'order_revision',3,$draftLines);
    $assert($manual['revision_number']===2 && $manual['version']===4,'manual button captures current draft as next human revision');
    $assert(DB::value('SELECT snapshot_json FROM project_order_revisions WHERE id=?',[$initial['revision_id']])===$initialJson,'initial snapshot immutable after autosave and manual revision');
    $assert((int)projects_order_header($draftPid)['initial_revision_id']===$initial['revision_id'],'initial snapshot pointer remains fixed');
    $assert((int)json_decode(DB::value('SELECT snapshot_json FROM project_order_revisions WHERE id=?',[$manual['revision_id']]),true)['lines'][0]['required_quantity']===3,'manual snapshot contains current draft');
    $target = DB::insert('projects',['name'=>'Import target '.bin2hex(random_bytes(4))]);
    $projects[] = $target;
    $other = DB::insert('projects',['name'=>'Import other '.bin2hex(random_bytes(4))]);
    $projects[] = $other;
    $targetLines = [['asset_type_id'=>$draftType,'required_quantity'=>1,'spare_quantity'=>0,'rental_price'=>'17.50']];
    $assert($save($target,'order_save',0,$targetLines)['version']===1,'import target draft prepared');
    $role = DB::insert('roles',['name'=>'Import regression '.bin2hex(random_bytes(4)),'permissions'=>json_encode(['projects.view','projects.assets'])]);
    $testRoles[] = $role;
    $limitedUser = DB::insert('users',['first_name'=>'Import','email'=>bin2hex(random_bytes(8)).'@example.invalid','password_hash'=>'test-hash','role_id'=>$role]);
    $testUsers[] = $limitedUser;
    $limited = ['id'=>$limitedUser];
    $scanRole = DB::insert('roles',['name'=>'Scan regression '.bin2hex(random_bytes(4)),'permissions'=>json_encode(['operations.view'])]);
    $testRoles[] = $scanRole;
    $scanUser = DB::insert('users',['first_name'=>'Scanner','email'=>bin2hex(random_bytes(8)).'@example.invalid','password_hash'=>'test-hash','role_id'=>$scanRole]);
    $testUsers[] = $scanUser;
    $restrictedLive = $save($sharedShow,'live',0,[],[],['id'=>$scanUser]);
    $restrictedReceipt = $restrictedLive['receipts'][0]['receipt'];
    $assert(!isset($restrictedReceipt['unit_cost']) && !isset($restrictedReceipt['allocations'][0]['unit_cost'])
        && !isset($restrictedReceipt['allocations'][1]['unit_cost']), 'live multirow receipts redact all prices without finance permission');
    $options = $import($target,['order_api'=>'import_options','source_id'=>$draftPid],$limited);
    $assert(count($options['revisions'])===2,'source revisions listed for authorized editor');
    $source = $import($target,['order_api'=>'import','source_id'=>$draftPid,'revision_id'=>$initial['revision_id']],$limited);
    $assert((int)$source['lines'][0]['required_quantity']===2 && !isset($source['lines'][0]['rental_price']),'historical import is redacted without finance permission');
    $assert((int)DB::value('SELECT required_quantity FROM project_order_lines WHERE project_id=? AND asset_type_id=?',[$target,$draftType])===1,'loading source does not replace target draft');
    $assert(isset($import($target,['order_api'=>'import','source_id'=>$target])['error']),'same-show import rejected');
    $assert(isset($import($target,['order_api'=>'import','source_id'=>$draftPid,'revision_id'=>'invalid'])['error']),'invalid revision never falls back to draft');
    $assert(isset($import($target,['order_api'=>'import','source_id'=>$other,'revision_id'=>$initial['revision_id']])['error']),'source revision ownership enforced');
    $assert(isset($save($target,'order_save',0,$source['lines'],[],$limited)['error']),'stale imported draft rejected');
    $assert($save($target,'order_save',1,$source['lines'],[],$limited)['version']===2,'confirmed imported draft can be saved');
    $assert((float)DB::value('SELECT rental_price FROM project_order_lines WHERE project_id=? AND asset_type_id=?',[$target,$draftType])===17.5,'finance-less import preserves target price');
    $assert(DB::value('SELECT snapshot_json FROM project_order_revisions WHERE id=?',[$initial['revision_id']])===$initialJson,'copy and save leave source history unchanged');
    projects_order_header($other,true);
    DB::insert('project_assets',['project_id'=>$other,'asset_id'=>$draftAsset]);
    DB::pdo()->beginTransaction();
    DB::one('SELECT id FROM projects WHERE id=? FOR UPDATE',[$other]);
    $readerCode = 'require '.var_export(APP_ROOT.'/app/bootstrap.php',true).';'
        .'$u=DB::one("SELECT id,password_hash FROM users WHERE id=?",['.(int)$user['id'].']);'
        .'$_SESSION=["user_id"=>$u["id"],"pw_fingerprint"=>password_fingerprint($u["password_hash"])];'
        .'$_GET=["order_api"=>"import","source_id"=>'.$other.'];$GLOBALS["APP_ROUTE"]=["ids"=>['.$target.']];'
        .'require '.var_export(__DIR__.'/view.php',true).';';
    $reader = proc_open([PHP_BINARY,'-r',$readerCode],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$readerPipes,APP_ROOT);
    if (!is_resource($reader)) {
        throw new RuntimeException('Could not start concurrent import worker.');
    }
    $children[] = [$reader,$readerPipes];
    fclose($readerPipes[0]);
    usleep(300000);
    $assert(proc_get_status($reader)['running'],'import waits while source project is locked');
    DB::delete('project_assets',['project_id'=>$other]);
    DB::insert('project_order_lines',['project_id'=>$other,'asset_type_id'=>$draftType,'required_quantity'=>7]);
    DB::update('project_orders',['version'=>1],['project_id'=>$other]);
    DB::pdo()->commit();
    $readerOutput = stream_get_contents($readerPipes[1]); $readerError = stream_get_contents($readerPipes[2]);
    fclose($readerPipes[1]); fclose($readerPipes[2]);
    $assert(proc_close($reader)===0,'concurrent import worker completed: '.$readerError);
    $readerResult = json_decode($readerOutput,true,32,JSON_THROW_ON_ERROR);
    $assert((int)$readerResult['lines'][0]['required_quantity']===7,'import reads one consistent post-commit source state');
    DB::update('roles',['permissions'=>json_encode(['projects.view'])],['id'=>$role]);
    $assert(!empty($import($target,['order_api'=>'import','source_id'=>$draftPid],$limited)['denied']),'import requires order edit permission');
    $legacy = DB::insert('projects',['name'=>'Legacy allocations '.bin2hex(random_bytes(4))]);
    $projects[] = $legacy;
    $legacyAsset = DB::insert('assets',['asset_type_id'=>$draftType,'tag'=>'LEGACY-'.bin2hex(random_bytes(8)),'quantity'=>2]);
    $scannedAsset = DB::insert('assets',['asset_type_id'=>$draftType,'tag'=>'SCANNED-'.bin2hex(random_bytes(8)),'quantity'=>2]);
    $receiptAsset = DB::insert('assets',['asset_type_id'=>$draftType,'tag'=>'RECEIPT-'.bin2hex(random_bytes(8)),'quantity'=>1]);
    $assets[]=$legacyAsset; $assets[]=$scannedAsset; $assets[]=$receiptAsset;
    $legacyLine = DB::insert('project_assets',['project_id'=>$legacy,'asset_id'=>$legacyAsset,'quantity'=>1,'comment'=>'Legacy pick comment','custom_price'=>23,'discount_pct'=>10]);
    $scannedLine = DB::insert('project_assets',['project_id'=>$legacy,'asset_id'=>$scannedAsset,'quantity'=>1,'prepared_quantity'=>1,'comment'=>'Scanned pick comment','custom_price'=>19,'discount_pct'=>20]);
    $receiptLine = DB::insert('project_assets',['project_id'=>$legacy,'asset_id'=>$receiptAsset,'quantity'=>1,'comment'=>'Receipt pick comment','custom_price'=>18,'discount_pct'=>15]);
    DB::insert('project_asset_operations',['project_id'=>$legacy,'asset_id'=>$receiptAsset,'operation'=>'prep','quantity'=>1,'request_key'=>bin2hex(random_bytes(16)),'receipt_json'=>'{}']);
    $assert(isset($import($target,['order_api'=>'import','source_id'=>$legacy])['error']),'version-zero legacy allocations cannot silently import as empty draft');
    $assert((int)DB::value('SELECT required_quantity FROM project_order_lines WHERE project_id=? AND asset_type_id=?',[$target,$draftType])===2,'rejected legacy import leaves target unchanged');
    $oldHire = project_finance(projects_load($legacy))['hire'];
    $assert(isset($save($legacy,'order_save',0,$draftLines)['error']) && isset($save($legacy,'order_create',0,$draftLines)['error']),'legacy first save and initial order blocked');
    $assert((int)projects_order_header($legacy)['version']===0 && project_finance(projects_load($legacy))['hire']===$oldHire,'blocked conversion preserves version and legacy hire');
    $assert((int)DB::value('SELECT COUNT(*) FROM project_order_revisions WHERE project_id=?',[$legacy])===0,'blocked conversion creates no revision');
    $mixed = DB::insert('projects',['name'=>'Existing order with legacy allocation '.bin2hex(random_bytes(4))]);
    $projects[] = $mixed;
    $assert(isset($save($mixed,'order_create',0,$draftLines)['revision_id']),'initial order created on separate show');
    DB::insert('project_assets',['project_id'=>$mixed,'asset_id'=>$legacyAsset,'comment'=>'Mixed legacy allocation']);
    $mixedHtml = $showRequest($mixed,['tab'=>'order']);
    $assert(str_contains($mixedHtml,'Mixed legacy allocation'),'legacy controls remain visible after initial order');
    $html = $showRequest($legacy,['tab'=>'order']);
    $assert(str_contains($html,'Legacy pick comment') && str_contains($html,'duplicate it to create a new product order'),'blocked legacy order offers history-preserving guidance');
    $assert(!str_contains($html,'Scanned pick comment') && !str_contains($html,'Receipt pick comment'),'prepared or receipted allocations not exposed in legacy editing controls');
    $print = $showRequest($legacy,['pick_list'=>'1'],[],$limited);
    $assert(str_contains($print,'Legacy pick comment') && str_contains($print,'Scanned pick comment') && str_contains($print,'Receipt pick comment'),'physical pick list includes all allocation comments without reports permission');
    $noFinanceHtml = $showRequest($legacy,['tab'=>'finance'],[],$limited);
    $assert(!str_contains($noFinanceHtml,'Physical allocation pricing'),'allocation pricing hidden without finance permission');
    DB::update('roles',['permissions'=>json_encode(['projects.view','projects.finance'])],['id'=>$role]);
    $financeHtml = $showRequest($legacy,['tab'=>'finance'],[],$limited);
    $assert(str_contains($financeHtml,'Physical allocation pricing') && str_contains($financeHtml,DB::value('SELECT tag FROM assets WHERE id=?',[$scannedAsset])) && str_contains($financeHtml,DB::value('SELECT tag FROM assets WHERE id=?',[$receiptAsset])) && str_contains($financeHtml,e(money(19))) && str_contains($financeHtml,e(money(18))) && str_contains($financeHtml,'20%') && str_contains($financeHtml,'15%'),'finance-only user can inspect scanned and receipted allocation prices and discounts');
    $showRequest($legacy,[],['action'=>'asset_update','line_id'=>$scannedLine,'comment'=>'tampered','custom_price'=>'1','discount_pct'=>'0']);
    $showRequest($legacy,[],['action'=>'asset_remove','line_id'=>$scannedLine]);
    $assert(DB::value('SELECT comment FROM project_assets WHERE id=?',[$scannedLine])==='Scanned pick comment','prepared allocation cannot be edited or removed through legacy actions');
    $showRequest($legacy,[],['action'=>'asset_update','line_id'=>$receiptLine,'comment'=>'tampered','custom_price'=>'1','discount_pct'=>'0']);
    $showRequest($legacy,[],['action'=>'asset_remove','line_id'=>$receiptLine]);
    $assert(DB::value('SELECT comment FROM project_assets WHERE id=?',[$receiptLine])==='Receipt pick comment','receipted allocation cannot be edited or removed even with zero counters');
    $secondaryAsset = DB::insert('assets',['asset_type_id'=>$draftType,'tag'=>'SECONDARY-'.bin2hex(random_bytes(8)),'quantity'=>2]);
    $freeAsset = DB::insert('assets',['asset_type_id'=>$draftType,'tag'=>'FREE-'.bin2hex(random_bytes(8)),'quantity'=>2]);
    $assets[]=$secondaryAsset; $assets[]=$freeAsset;
    $status = DB::insert('assignment_statuses',['name'=>'Receipt guard '.bin2hex(random_bytes(4))]);
    $assignmentStatuses[] = $status;
    $secondaryLine = DB::insert('project_assets',['project_id'=>$legacy,'asset_id'=>$secondaryAsset,'quantity'=>1,'comment'=>'Secondary receipt']);
    $freeLine = DB::insert('project_assets',['project_id'=>$legacy,'asset_id'=>$freeAsset,'quantity'=>1,'comment'=>'Unscanned allocation']);
    DB::insert('project_asset_operations',['project_id'=>$legacy,'asset_id'=>$receiptAsset,'operation'=>'return','quantity'=>2,'request_key'=>bin2hex(random_bytes(16)),
        'receipt_json'=>json_encode(['allocations'=>[['asset_id'=>$receiptAsset,'quantity'=>1,'unit_cost'=>18],['asset_id'=>$secondaryAsset,'quantity'=>1,'unit_cost'=>9]]])]);
    $showRequest($legacy,[],['action'=>'asset_status','line_id'=>(string)$secondaryLine,'assignment_status_id'=>(string)$status]);
    $showRequest($legacy,[],['action'=>'asset_update','line_id'=>(string)$secondaryLine,'comment'=>'tampered','custom_price'=>'1','discount_pct'=>'0']);
    $showRequest($legacy,[],['action'=>'asset_remove','line_id'=>(string)$secondaryLine]);
    $secondary = DB::one('SELECT * FROM project_assets WHERE id=?',[$secondaryLine]);
    $assert($secondary && $secondary['comment']==='Secondary receipt' && $secondary['assignment_status_id']===null,'secondary receipt allocation blocks individual legacy edits and removal with zero counters');
    $showRequest($legacy,[],['action'=>'assets_bulk','line_ids'=>[(string)$secondaryLine,(string)$freeLine],'assignment_status_id'=>(string)$status]);
    $assert(DB::value('SELECT assignment_status_id FROM project_assets WHERE id=?',[$secondaryLine])===null
        && (int)DB::value('SELECT assignment_status_id FROM project_assets WHERE id=?',[$freeLine])===$status,'bulk status skips secondary receipt but updates unscanned allocation');
    $showRequest($legacy,[],['action'=>'assets_bulk','bulk'=>'remove','line_ids'=>[(string)$secondaryLine,(string)$freeLine]]);
    $assert((bool)DB::value('SELECT 1 FROM project_assets WHERE id=?',[$secondaryLine])
        && !DB::value('SELECT 1 FROM project_assets WHERE id=?',[$freeLine]),'bulk removal retains secondary receipt but removes unscanned allocation');
    DB::update('roles',['permissions'=>json_encode(['projects.view','projects.assets'])],['id'=>$role]);
    $showRequest($legacy,[],['action'=>'asset_update','line_id'=>$legacyLine,'comment'=>'Edited legacy comment','custom_price'=>'1','discount_pct'=>'0'],$limited);
    $assert((float)DB::value('SELECT custom_price FROM project_assets WHERE id=?',[$legacyLine])===23.0,'legacy edit without finance permission preserves price');
    $showRequest($legacy,[],['action'=>'asset_remove','line_id'=>$legacyLine],$limited);
    $assert(!DB::value('SELECT 1 FROM project_assets WHERE id=?',[$legacyLine]),'authorized unprepared legacy allocation can be removed');
    $noAssetType = DB::insert('project_types',['name'=>'No-assets regression '.bin2hex(random_bytes(4)),'uses_assets'=>0]);
    $projectTypes[] = $noAssetType;
    foreach (['serial'=>1,'bulk'=>5] as $mode => $quantity) {
        $type = DB::insert('asset_types',['name'=>'Order regression '.bin2hex(random_bytes(4)),'tracking_mode'=>$mode]);
        $types[] = $type;
        $asset = DB::insert('assets',['asset_type_id'=>$type,'tag'=>'ORDER-REGRESSION-'.bin2hex(random_bytes(8)),'quantity'=>$quantity]);
        $assets[] = $asset;
        $pair = [];
        foreach (['2036-01-01','2036-02-01'] as $day) {
            $pid = DB::insert('projects',['name'=>'Order regression '.bin2hex(random_bytes(4)),'start_at'=>$day.' 10:00:00','end_at'=>$day.' 18:00:00']);
            $projects[] = $pid;
            $pair[] = $pid;
            projects_order_header($pid,true);
            DB::insert('project_order_lines',['project_id'=>$pid,'asset_type_id'=>$type,'required_quantity'=>$quantity]);
            projects_order_transaction(function () use ($pid): void {
                DB::one('SELECT id FROM projects WHERE id=? FOR UPDATE',[$pid]);
                $header = DB::one('SELECT * FROM project_orders WHERE project_id=? FOR UPDATE',[$pid]);
                projects_order_record_revision(projects_load($pid),$header,true);
            });
        }
        DB::pdo()->beginTransaction();
        DB::one('SELECT id FROM assets WHERE id=? FOR UPDATE',[$asset]);
        $workers = [];
        foreach ($pair as $pid) {
            $code = 'require '.var_export(APP_ROOT.'/app/bootstrap.php',true).';require '.var_export(__DIR__.'/../_lib.php',true).';require '.var_export(__DIR__.'/_order.php',true).';'
                . '$u=DB::one("SELECT id,password_hash FROM users WHERE id=?",['.(int)$user['id'].']);'
                . '$_SESSION=["user_id"=>$u["id"],"pw_fingerprint"=>password_fingerprint($u["password_hash"])];'
                . '$p=projects_load('.$pid.');$_POST=["barcode"=>DB::value("SELECT tag FROM assets WHERE id=?",['.$asset.']),"operation"=>"prep","quantity"=>"'.$quantity.'","request_key"=>bin2hex(random_bytes(16))];'
                . 'echo "ready\n";flush();try{projects_order_scan($p);echo "success\n";}catch(InvalidArgumentException $e){echo "rejected\n";}';
            $process = proc_open([PHP_BINARY,'-r',$code],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,APP_ROOT);
            if (!is_resource($process)) {
                throw new RuntimeException('Could not start concurrent regression worker.');
            }
            fclose($pipes[0]);
            $children[] = [$process,$pipes];
            $workers[$pid] = [$process,$pipes];
            $assert(trim((string)fgets($pipes[1]))==='ready',$mode.' worker ready');
        }
        $waiting = 0;
        for ($attempt=0;$attempt<50;$attempt++) {
            $waiting = (int)DB::value("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID<>CONNECTION_ID() AND (INFO LIKE '%eff_day_rate%FOR UPDATE%' OR INFO LIKE '%assets.identifier_lock%')");
            if ($waiting>=2) {
                break;
            }
            usleep(100000);
        }
        $assert($waiting>=2,$mode.' competing workers wait on stock and identifier locks');
        DB::pdo()->commit();
        $results = [];
        foreach ($workers as $pid => [$process,$pipes]) {
            $results[$pid] = trim(stream_get_contents($pipes[1]));
            $errors = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $assert(proc_close($process)===0,$mode.' worker completed: '.$errors);
        }
        $children = [];
        $assert(count(array_filter($results,fn($result)=>$result==='success'))===1 && count(array_filter($results,fn($result)=>$result==='rejected'))===1,$mode.' concurrent scans have exactly one winner');
        $winner = (int)array_search('success',$results,true);
        $loser = (int)array_search('rejected',$results,true);
        $assert((int)DB::value('SELECT SUM(prepared_quantity) FROM project_assets WHERE asset_id=?',[$asset])===$quantity,$mode.' no physical oversubscription');
        $reject(fn()=>$scan($loser,$asset,'prep',$quantity),$mode.' nonoverlapping prepared stock unavailable');
        $scan($winner,$asset,'pick',$quantity);
        $reject(fn()=>$scan($loser,$asset,'prep',$quantity),$mode.' nonoverlapping picked stock unavailable');
        $reject(fn()=>$scan($winner,$asset,'return',$quantity),$mode.' undispatched return rejected');
        $scan($winner,$asset,'dispatch',$quantity);
        $firstRequest = $_POST;
        $assert(projects_order_scan(projects_load($winner))['level']==='warning',$mode.' retry is idempotent');
        $_POST['operation']='qc';
        $reject(fn()=>projects_order_scan(projects_load($winner)),$mode.' reused key with another operation rejected');
        $_POST=$firstRequest;
        $reject(fn()=>$scan($winner,$asset,'dispatch',1),$mode.' duplicate dispatch rejected');
        $reject(fn()=>$scan($winner,$asset,'qc',1),$mode.' QC before return rejected');
        DB::update('projects',['type_id'=>$noAssetType],['id'=>$winner]);
        $returnPost = ['barcode'=>DB::value('SELECT tag FROM assets WHERE id=?',[$asset]),'operation'=>'return','quantity'=>(string)$quantity,'request_key'=>bin2hex(random_bytes(16))];
        $assert(($save($winner,'order_scan',0,[],$returnPost)['level'] ?? '')==='success',$mode.' endpoint return allowed after project type disables assets');
        $assert($scan($loser,$asset,'prep',$quantity)['level']==='success',$mode.' stock available only after return');
        $qcPost = ['barcode'=>$returnPost['barcode'],'operation'=>'qc','quantity'=>(string)$quantity,'request_key'=>bin2hex(random_bytes(16))];
        $assert(($save($winner,'order_scan',0,[],$qcPost)['level'] ?? '')==='success',$mode.' endpoint QC allowed after project type disables assets');
        $reject(fn()=>$scan($winner,$asset,'qc',1),$mode.' duplicate QC rejected');
        $assert((int)DB::value('SELECT qc_quantity FROM project_assets WHERE project_id=? AND asset_id=?',[$winner,$asset])===$quantity,$mode.' QC counter persisted');
        $beforeLive = DB::value('SELECT COUNT(*) FROM project_asset_operations WHERE project_id=?',[$winner]);
        $beforeVersion = projects_order_header($winner)['version'];
        $live = $save($winner,'live',0,[]);
        $assert(count($live['receipts'])===5 && $live['allocations'][0]['state']['qc_quantity']===$quantity,$mode.' live endpoint exposes current counters and five lifecycle receipts');
        $assert(DB::value('SELECT COUNT(*) FROM project_asset_operations WHERE project_id=?',[$winner])===$beforeLive && projects_order_header($winner)['version']===$beforeVersion,$mode.' live polling is read-only');
        $lastReceipt = max(array_column($live['receipts'],'operation_id'));
        $assert($save($winner,'live',0,[],['after_id'=>$lastReceipt])['receipts']===[],$mode.' live receipts cursor prevents duplicate history');
    }
    $raceTag='RACE-SHARED-'.bin2hex(random_bytes(8));
    $raceA=DB::insert('assets',['asset_type_id'=>$draftType,'tag'=>$raceTag,'quantity'=>2]);
    $raceB=DB::insert('assets',['asset_type_id'=>$draftType,'tag'=>$raceTag,'quantity'=>3]);
    $assets[]=$raceA; $assets[]=$raceB;
    $raceShows=[];
    for ($i=0;$i<2;$i++) {
        $raceShow=DB::insert('projects',['name'=>'Shared scan race '.bin2hex(random_bytes(4))]);
        $projects[]=$raceShow; $raceShows[]=$raceShow;
        projects_order_header($raceShow,true);
        DB::update('project_orders',['created_at'=>date('Y-m-d H:i:s')],['project_id'=>$raceShow]);
        DB::insert('project_order_lines',['project_id'=>$raceShow,'asset_type_id'=>$draftType,'required_quantity'=>5]);
    }
    DB::pdo()->beginTransaction();
    DB::one('SELECT id FROM assets WHERE id=? FOR UPDATE',[$raceA]);
    $raceWorkers=[];
    foreach ($raceShows as $raceShow) {
        $code='require '.var_export(APP_ROOT.'/app/bootstrap.php',true).';require '.var_export(__DIR__.'/../_lib.php',true).';require '.var_export(__DIR__.'/_order.php',true).';'
            .'$u=DB::one("SELECT id,password_hash FROM users WHERE id=?",['.(int)$user['id'].']);'
            .'$_SESSION=["user_id"=>$u["id"],"pw_fingerprint"=>password_fingerprint($u["password_hash"])];'
            .'$_POST=["barcode"=>'.var_export($raceTag,true).',"operation"=>"prep","quantity"=>"5","request_key"=>bin2hex(random_bytes(16))];'
            .'echo "ready\n";flush();try{projects_order_scan(projects_load('.$raceShow.'));echo "success\n";}catch(InvalidArgumentException $e){echo "rejected\n";}';
        $process=proc_open([PHP_BINARY,'-r',$code],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,APP_ROOT);
        if (!is_resource($process)) { throw new RuntimeException('Could not start shared race worker.'); }
        fclose($pipes[0]); $children[]=[$process,$pipes]; $raceWorkers[]=[$process,$pipes];
        $assert(trim((string)fgets($pipes[1]))==='ready','shared race worker ready');
    }
    $waiting=0;
    for ($attempt=0;$attempt<50;$attempt++) {
        $waiting=(int)DB::value("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID<>CONNECTION_ID() AND (INFO LIKE '%eff_day_rate%FOR UPDATE%' OR INFO LIKE '%assets.identifier_lock%')");
        if ($waiting>=2) { break; }
        usleep(100000);
    }
    $assert($waiting>=2,'shared race workers contend before stock changes');
    DB::pdo()->commit();
    $raceResults=[];
    foreach ($raceWorkers as [$process,$pipes]) {
        $raceResults[]=trim(stream_get_contents($pipes[1])); $error=stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $assert(proc_close($process)===0,'shared race worker completed: '.$error);
    }
    $children=[];
    $assert(count(array_filter($raceResults,fn($result)=>$result==='success'))===1
        && count(array_filter($raceResults,fn($result)=>$result==='rejected'))===1, 'shared race has exactly one winner');
    $assert((int)DB::value('SELECT SUM(prepared_quantity) FROM project_assets WHERE asset_id IN (?,?)',[$raceA,$raceB])===5,
        'shared race never overallocates across batches');
    $barcodeShow=DB::insert('projects',['name'=>'Show barcode race '.bin2hex(random_bytes(4))]);
    $projects[]=$barcodeShow;
    $showCode='SHOW-'.$barcodeShow;
    DB::pdo()->beginTransaction();
    assets_lock_identifiers();
    $barcodeWorkers=[];
    foreach (['show','manual'] as $kind) {
        $code='require '.var_export(APP_ROOT.'/app/bootstrap.php',true).';require '.var_export(__DIR__.'/../_lib.php',true).';require '.var_export(__DIR__.'/_order.php',true).';'
            .'echo "ready\n";flush();';
        if ($kind==='show') {
            $code.='ini_set("display_errors","0");$u=DB::one("SELECT id,password_hash FROM users WHERE id=?",['.(int)$user['id'].']);'
                .'$_SESSION=["user_id"=>$u["id"],"pw_fingerprint"=>password_fingerprint($u["password_hash"]),"_csrf"=>"regression-token"];'
                .'$_POST=["action"=>"order_save","version"=>"0","lines"=>"[]","_csrf"=>"regression-token"];'
                .'$pid='.$barcodeShow.';$project=projects_load($pid);require '.var_export(__DIR__.'/_order_actions.php',true).';';
        } else {
            $code.='DB::transaction(function(){assets_lock_identifiers();if(!assets_barcode_collision('.var_export($showCode,true).',null,"CODE_128"))'
                .'{DB::insert("asset_barcodes",["value"=>'.var_export($showCode,true).',"type"=>"CODE_128"]);}});echo "done\n";';
        }
        $process=proc_open([PHP_BINARY,'-r',$code],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,APP_ROOT);
        if (!is_resource($process)) { throw new RuntimeException('Could not start barcode race worker.'); }
        fclose($pipes[0]); $children[]=[$process,$pipes]; $barcodeWorkers[]=[$process,$pipes,$kind];
        $assert(trim((string)fgets($pipes[1]))==='ready',$kind.' barcode race worker ready');
    }
    $waiting=0;
    for ($attempt=0;$attempt<50;$attempt++) {
        $waiting=(int)DB::value("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID<>CONNECTION_ID() AND INFO LIKE '%assets.identifier_lock%'");
        if ($waiting>=2) { break; }
        usleep(100000);
    }
    $assert($waiting>=2,'show and manual barcode writers contend on the namespace');
    DB::pdo()->commit();
    foreach ($barcodeWorkers as [$process,$pipes,$kind]) {
        $output=trim(stream_get_contents($pipes[1])); $error=stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $valid=$kind==='manual' ? $output==='done' : is_array(json_decode($output,true));
        $assert(proc_close($process)===0 && $valid,'barcode race worker completed: '.$output.' '.$error);
    }
    $children=[];
    $barcodes=array_merge($barcodes,array_column(DB::all('SELECT id FROM asset_barcodes WHERE value=? AND asset_id IS NULL',[$showCode]),'id'));
    $createdCode=DB::value('SELECT barcode FROM project_orders WHERE project_id=?',[$barcodeShow]);
    $assert((bool)$createdCode && !DB::value('SELECT 1 FROM asset_barcodes WHERE value=?',[$createdCode]),
        'concurrent manual registration and show creation never share an identifier');
    $policyPid = DB::insert('projects',['name'=>'Values policy regression '.bin2hex(random_bytes(4)),'invoice_notes'=>'Private invoice policy note']);
    $projects[] = $policyPid;
    $policyType = DB::insert('asset_types',['name'=>'Values policy stock '.bin2hex(random_bytes(4)),'tracking_mode'=>'bulk','day_rate'=>9.87,'week_rate'=>47.61,'value'=>9876.54]);
    $types[] = $policyType;
    $policyAsset = DB::insert('assets',['asset_type_id'=>$policyType,'tag'=>'VALUES-POLICY-'.bin2hex(random_bytes(8)),'quantity'=>10]);
    $assets[] = $policyAsset;
    $policyLines = [['asset_type_id'=>$policyType,'required_quantity'=>2,'spare_quantity'=>0,'rental_price'=>'47.61']];
    $policyInitial = $save($policyPid,'order_create',0,$policyLines);
    $policyJson = DB::value('SELECT snapshot_json FROM project_order_revisions WHERE id=?',[$policyInitial['revision_id']]);
    $policyReceipt = $scan($policyPid,$policyAsset,'prep',1);
    $receiptJson = DB::value('SELECT receipt_json FROM project_asset_operations WHERE id=?',[$policyReceipt['operation_id']]);
    $nestedSnapshot = json_decode($policyJson,true);
    $nestedSnapshot['lines'][0]['asset_type'] = ['day_rate'=>9.87,'value'=>9876.54,'currency'=>'GBP'];
    $nestedSnapshot['finance'] = ['total'=>99,'outstanding'=>45];
    $nestedRevision = DB::insert('project_order_revisions',['project_id'=>$policyPid,'revision_number'=>2,'snapshot_json'=>json_encode($nestedSnapshot),'created_by'=>$user['id']]);
    $nestedReceipt = json_decode($receiptJson,true);
    $nestedReceipt['allocations'][0]['asset_type'] = $nestedSnapshot['lines'][0]['asset_type'];
    $nestedReceipt['allocations'][0]['finance'] = $nestedSnapshot['finance'];
    $nestedReceiptJson = json_encode($nestedReceipt);
    $nestedOperation = DB::insert('project_asset_operations',['project_id'=>$policyPid,'asset_id'=>$policyAsset,'operation'=>'prep','quantity'=>1,'request_key'=>bin2hex(random_bytes(16)),'receipt_json'=>$nestedReceiptJson,'created_by'=>$user['id']]);
    $policyPayment = DB::insert('project_payments',['project_id'=>$policyPid,'type'=>'received','description'=>'Historical policy payment','amount'=>44.32,'created_by'=>$user['id']]);
    $priorValues = DB::one('SELECT * FROM settings WHERE `key`=?',['business.values_enabled']);
    try {
        setting_set('business.values_enabled','0');
        $assert(!can('projects.finance') && can('projects.assets'),'instance values policy overrides wildcard finance without blocking order edits');
        $catalog = projects_order_catalog(projects_load($policyPid));
        $assert($catalog===projects_order_redact_values($catalog) && isset(array_column($catalog,null,'id')[$policyType]['shop_total']),'disabled catalog has no asset type monetary fields and preserves stock totals');
        foreach ([
            ['order_api'=>'latest'],
            ['order_api'=>'revision','revision_id'=>$nestedRevision],
            ['order_api'=>'import','source_id'=>$policyPid,'revision_id'=>$nestedRevision],
            ['order_api'=>'import_options','source_id'=>$policyPid],
        ] as $query) {
            $response = $import(isset($query['source_id']) ? $target : $policyPid,$query);
            $assert($response===projects_order_redact_values($response),'disabled '.$query['order_api'].' recursively redacts financial response');
        }
        $live = $save($policyPid,'live',0,[]);
        $assert($live===projects_order_redact_values($live) && !str_contains(json_encode($live),'47.61') && !str_contains(json_encode($live),'9876.54'),'disabled live operation feed recursively redacts nested receipt allocations and prices');
        $_POST = ['barcode'=>DB::value('SELECT tag FROM assets WHERE id=?',[$policyAsset]),'operation'=>'prep','quantity'=>'1','request_key'=>DB::value('SELECT request_key FROM project_asset_operations WHERE id=?',[$policyReceipt['operation_id']])];
        $retry = projects_order_scan(projects_load($policyPid));
        $assert($retry['operation_id']===$policyReceipt['operation_id'] && $retry===projects_order_redact_values($retry),'disabled scan retry stays idempotent and redacts immutable receipt');
        $html = $showRequest($policyPid,['tab'=>'order']);
        $assert(!str_contains($html,'<th>Unit rental</th>') && !str_contains($html,'<th>Line rental</th>') && !str_contains($html,'id="orderRentalTotal"') && !str_contains($html,'tab=finance') && !str_contains($html,'47.61') && !str_contains($html,'9876.54'),'disabled order renders no finance navigation, monetary columns or sentinel prices in downloadable script data');
        $overview = $showRequest($policyPid,['tab'=>'finance']);
        $assert(!str_contains($overview,'Private invoice policy note') && !str_contains($overview,'Total charges'),'disabled crafted finance tab shows no monetary overview or invoice notes');
        $pick = $showRequest($policyPid,['pick_list'=>'1']);
        $assert(!str_contains($pick,'47.61') && !str_contains($pick,'9876.54'),'physical pick list has no monetary outputs');
        $policyLines[0]['rental_price'] = ['crafted'=>'invalid price'];
        $assert($save($policyPid,'order_save',1,$policyLines)['version']===2,'disabled ordinary autosave ignores crafted price and stays available');
        unset($policyLines[0]['rental_price']);
        $newRevision = $save($policyPid,'order_revision',2,$policyLines);
        $assert(isset($newRevision['revision_id']) && (float)DB::value('SELECT rental_price FROM project_order_lines WHERE project_id=?',[$policyPid])===47.61,'disabled revision preserves stored unit price');
        $assert((float)json_decode(DB::value('SELECT snapshot_json FROM project_order_revisions WHERE id=?',[$newRevision['revision_id']]),true)['lines'][0]['rental_price']===47.61,'disabled revision retains internal historical monetary data');
        $imported = $import($target,['order_api'=>'import','source_id'=>$policyPid]);
        $targetPrice = DB::value('SELECT rental_price FROM project_order_lines WHERE project_id=? AND asset_type_id=?',[$target,$draftType]);
        $imported['lines'][0]['asset_type_id'] = $draftType;
        $assert(isset($save($target,'order_save',(int)projects_order_header($target)['version'],$imported['lines'])['version'])
            && DB::value('SELECT rental_price FROM project_order_lines WHERE project_id=? AND asset_type_id=?',[$target,$draftType])===$targetPrice,'disabled imported quantities preserve existing target price');
        require_once __DIR__.'/_save.php';
        $_POST = ['name'=>'Policy form','invoice_notes'=>'crafted invoice change'];
        [$formData] = projects_form_data($policyPid);
        $assert(!array_key_exists('invoice_notes',$formData) && DB::value('SELECT invoice_notes FROM projects WHERE id=?',[$policyPid])==='Private invoice policy note','disabled ordinary project forms ignore invoice changes and preserve stored notes');
        $_POST = [];
        $denied = json_decode($showRequest($policyPid,[],['action'=>'payment_add','amount'=>'99','description'=>'crafted']),true);
        $assert(($denied['denied'] ?? 0)===403 && (int)DB::value('SELECT COUNT(*) FROM project_payments WHERE project_id=?',[$policyPid])===1,'disabled finance additions reject crafted POST even for administrator');
        $denied = json_decode($showRequest($policyPid,[],['action'=>'payment_delete','payment_id'=>$policyPayment]),true);
        $assert(($denied['denied'] ?? 0)===403 && (float)DB::value('SELECT amount FROM project_payments WHERE id=?',[$policyPayment])===44.32,'disabled finance deletion rejects crafted POST and preserves stored payments');
        $assert(DB::value('SELECT snapshot_json FROM project_order_revisions WHERE id=?',[$policyInitial['revision_id']])===$policyJson && DB::value('SELECT receipt_json FROM project_asset_operations WHERE id=?',[$policyReceipt['operation_id']])===$receiptJson && DB::value('SELECT receipt_json FROM project_asset_operations WHERE id=?',[$nestedOperation])===$nestedReceiptJson,'disabled responses and saves never rewrite persisted snapshots or receipts');
        setting_set('business.values_enabled','1');
        $restored = $import($policyPid,['order_api'=>'latest']);
        $assert(can('projects.finance') && (float)$restored['lines'][0]['rental_price']===47.61,'re-enabling restores stored finance data');
    } finally {
        if ($priorValues) {
            setting_set('business.values_enabled',$priorValues['value']);
        } else {
            DB::delete('settings',['key'=>'business.values_enabled']);
            setting('__flush__');
        }
    }
    if (trim((string)shell_exec('command -v node'))!=='') {
        $pid = $draftPid;
        $project = projects_load($pid);
        foreach (['_tab_order.php','_tab_scan.php'] as $template) {
            ob_start();
            require __DIR__.'/'.$template;
            $html = ob_get_clean();
            preg_match_all('/<script[^>]*>(.*?)<\/script>/s',$html,$scripts);
            foreach ($scripts[1] as $source) {
                $process = proc_open(['node','--check'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,APP_ROOT);
                if (!is_resource($process)) {
                    throw new RuntimeException('Could not start JavaScript syntax checker.');
                }
                fwrite($pipes[0],$source);
                fclose($pipes[0]);
                $error = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $assert(proc_close($process)===0,$template.' rendered JavaScript syntax valid: '.$error);
            }
        }
    }
} finally {
    if (DB::pdo()->inTransaction()) {
        DB::pdo()->rollBack();
    }
    foreach ($children as [$process,$pipes]) {
        if (is_resource($process)) {
            proc_terminate($process);
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($process);
        }
    }
    foreach ($projects as $pid) {
        foreach (['project_asset_operations','project_order_revisions','project_order_lines','project_orders','project_assets'] as $table) {
            DB::delete($table,['project_id'=>$pid]);
        }
        DB::delete('audit_log',['entity_type'=>'project','entity_id'=>$pid]);
        DB::delete('projects',['id'=>$pid]);
    }
    foreach ($assets as $id) {
        DB::delete('assets',['id'=>$id]);
    }
    foreach ($barcodes as $id) {
        DB::delete('asset_barcodes',['id'=>$id]);
    }
    foreach ($types as $id) {
        DB::delete('asset_types',['id'=>$id]);
    }
    foreach ($projectTypes as $id) {
        DB::delete('project_types',['id'=>$id]);
    }
    foreach ($assignmentStatuses as $id) {
        DB::delete('assignment_statuses',['id'=>$id]);
    }
    foreach ($testUsers as $id) {
        DB::delete('users',['id'=>$id]);
    }
    foreach ($testRoles as $id) {
        DB::delete('roles',['id'=>$id]);
    }
}
echo 'All '.$checks." MySQL order concurrency tests passed\n";
