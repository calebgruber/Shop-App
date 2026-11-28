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
try {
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
            $waiting = (int)DB::value("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID<>CONNECTION_ID() AND INFO LIKE '%eff_day_rate%FOR UPDATE%'");
            if ($waiting>=2) {
                break;
            }
            usleep(100000);
        }
        $assert($waiting>=2,$mode.' both competing workers wait on the asset lock');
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
        $scan($winner,$asset,'return',$quantity);
        $assert($scan($loser,$asset,'prep',$quantity)['level']==='success',$mode.' stock available only after return');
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
    foreach ($types as $id) {
        DB::delete('asset_types',['id'=>$id]);
    }
}
echo 'All '.$checks." MySQL order concurrency tests passed\n";
