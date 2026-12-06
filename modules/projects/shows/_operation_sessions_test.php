<?php
/** Opt-in sandbox regression: php modules/projects/shows/_operation_sessions_test.php */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__,3).'/app/bootstrap.php';
require __DIR__.'/../_lib.php';
require __DIR__.'/_order.php';
$user = DB::one("SELECT u.id,u.password_hash FROM users u JOIN roles r ON r.id=u.role_id WHERE u.is_active=1 AND u.deleted_at IS NULL AND r.permissions LIKE '%\"*\"%' LIMIT 1");
if (!$user) throw new RuntimeException('Sandbox requires an administrator.');
$_SESSION = ['user_id'=>$user['id'],'pw_fingerprint'=>password_fingerprint($user['password_hash'])];
$checks = 0;
$assert = function (bool $ok,string $name) use (&$checks): void {
    if (!$ok) throw new RuntimeException('Failed: '.$name);
    $checks++;
};
$reject = function (callable $fn,string $name) use ($assert): void {
    try { $fn(); } catch (InvalidArgumentException $error) { $assert(true,$name); return; }
    $assert(false,$name);
};
$pid = $type = $asset = $other = null;
try {
    $pid = DB::insert('projects',['name'=>'Partial session regression '.bin2hex(random_bytes(4))]);
    $type = DB::insert('asset_types',['name'=>'Partial stock regression','tracking_mode'=>'bulk']);
    $tag = 'SESSION-'.bin2hex(random_bytes(8));
    $asset = DB::insert('assets',['asset_type_id'=>$type,'tag'=>$tag,'quantity'=>5]);
    projects_order_header($pid,true);
    DB::update('project_orders',['created_at'=>date('Y-m-d H:i:s'),'version'=>1],['project_id'=>$pid]);
    DB::insert('project_order_lines',['project_id'=>$pid,'asset_type_id'=>$type,'required_quantity'=>5]);
    DB::insert('project_operation_workflows',['project_id'=>$pid,'steps_json'=>'["pick","return"]']);
    $project = projects_load($pid);
    $scan = function (string $op,int $qty) use ($project,$tag): array {
        $_POST = ['operation'=>$op,'barcode'=>$tag,'quantity'=>(string)$qty,'request_key'=>bin2hex(random_bytes(16))];
        return projects_order_scan($project);
    };
    $initial = projects_operation_products($pid);
    $assert(count($initial)===1 && $initial[0]['expected']===5 && $initial[0]['state']['picked_quantity']===0,'unscanned ordered products appear');
    $pick = $scan('pick',1);
    $assert($pick['receipt']['state']['prepared_quantity']===1,'pick without prep holds physical stock');
    $finishPost = ['operation'=>'pick','operation_ids'=>json_encode([$pick['operation_id']]),'request_key'=>bin2hex(random_bytes(16))];
    $_POST = $finishPost;
    $finished = projects_operation_finish($project);
    $frozen = DB::value('SELECT receipt_json FROM project_operation_sessions WHERE id=?',[$finished['session_id']]);
    $r = json_decode($frozen,true);
    $assert($r['lines'][0]['quantity']===1 && $r['progress'][0]['state']['picked_quantity']===1,'partial finish freezes session quantity and progress');
    $assert($r['progress'][0]['expected']===5,'partial finish does not require all products');
    $assert(projects_order_has_outstanding($pid),'finishing does not release stock');
    $_POST = $finishPost;
    $retry = projects_operation_finish($project);
    $assert($retry['session_id']===$finished['session_id'],'finish retry is idempotent');
    $_POST = $finishPost;
    $_POST['request_key']=bin2hex(random_bytes(16));
    $overlap = projects_operation_finish($project);
    $assert(($overlap['finished_operation_ids'] ?? [])===[$pick['operation_id']],'new session cannot claim already finished scans');
    $_POST = $finishPost;
    $_POST['operation_ids']='[]';
    $reject(fn()=>projects_operation_finish($project),'finish key cannot be reused for other scans');
    $scan('pick',2);
    $assert(DB::value('SELECT receipt_json FROM project_operation_sessions WHERE id=?',[$finished['session_id']])===$frozen,'later scans never mutate finished receipts');
    $returned = $scan('return',1);
    $assert($returned['receipt']['state']['prepared_quantity']===3 && $returned['receipt']['state']['returned_quantity']===1,'partial return preserves outstanding stock');
    $reject(fn()=>$scan('return',3),'optional workflow cannot overreturn');
    $reject(fn()=>$scan('qc',1),'disabled QC rejected');
    $_POST = ['operation'=>'return','operation_ids'=>json_encode([$pick['operation_id']]),'request_key'=>bin2hex(random_bytes(16))];
    $reject(fn()=>projects_operation_finish($project),'session rejects scans from another operation');
    $_POST = ['operation'=>'return','operation_ids'=>'[]','request_key'=>bin2hex(random_bytes(16))];
    $empty = projects_operation_finish($project);
    $assert(json_decode(DB::value('SELECT receipt_json FROM project_operation_sessions WHERE id=?',[$empty['session_id']]),true)['lines']===[],'empty partial session can finish');
    $other = DB::insert('projects',['name'=>'Outstanding stock regression']);
    projects_order_header($other,true);
    DB::update('project_orders',['created_at'=>date('Y-m-d H:i:s'),'version'=>1],['project_id'=>$other]);
    DB::insert('project_order_lines',['project_id'=>$other,'asset_type_id'=>$type,'required_quantity'=>5]);
    $_POST = ['operation'=>'prep','barcode'=>$tag,'quantity'=>'4','request_key'=>bin2hex(random_bytes(16))];
    $reject(fn()=>projects_order_scan(projects_load($other)),'partial finish leaves outstanding stock unavailable to other shows');
    $_POST = [];
    $project = projects_load($pid);
    $scanOperation = 'pick';
    ob_start();
    require __DIR__.'/_tab_scan.php';
    $html = ob_get_clean();
    $assert(str_contains($html,'scanProductCards') && str_contains($html,'scanFinish'),'product cards and partial finish render');
    $assert(!str_contains($html,'scanGiantFeedback') && str_contains($html,'scanStatus'),'scan feedback uses the status message rather than a central icon');
    preg_match_all('/<script[^>]*>(.*?)<\/script>/s',$html,$scripts);
    foreach ($scripts[1] as $source) {
        $process = proc_open(['node','--check'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,APP_ROOT);
        if (!is_resource($process)) throw new RuntimeException('Could not check scanner JavaScript.');
        fwrite($pipes[0],$source); fclose($pipes[0]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $assert(proc_close($process)===0,'rendered scanner JavaScript valid: '.$error);
    }
    $_GET = ['show_id'=>$pid];
    ob_start();
    require APP_ROOT.'/modules/operations/_workflow.php';
    $workflowHtml = ob_get_clean();
    $assert(str_contains($workflowHtml,'Save show steps') && str_contains($workflowHtml,'scanProductCards'),'selected show GET renders workflow settings and scanner');
    $GLOBALS['APP_ROUTE'] = ['ids'=>[$finished['session_id']]];
    ob_start();
    require APP_ROOT.'/modules/operations/receipts/view.php';
    $receiptHtml = ob_get_clean();
    $assert(str_contains($receiptHtml,'Print / save as PDF') && str_contains($receiptHtml,'Products processed in this session'),'finished partial receipt is printable');
    echo "All $checks partial operation session tests passed\n";
} finally {
    foreach ([$pid,$other] as $id) if ($id) {
        foreach (['project_operation_sessions','project_asset_operations','project_order_lines','project_orders','project_assets'] as $table) DB::delete($table,['project_id'=>$id]);
        DB::delete('audit_log',['entity_type'=>'project','entity_id'=>$id]);
        DB::delete('projects',['id'=>$id]);
    }
    if ($asset) DB::delete('assets',['id'=>$asset]);
    if ($type) DB::delete('asset_types',['id'=>$type]);
}
