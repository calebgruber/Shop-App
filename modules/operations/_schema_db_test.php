<?php
/** MySQL schema/migration regression; creates uniquely prefixed tables and removes them. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__,2) . '/app/bootstrap.php';
$schema = file_get_contents(APP_ROOT.'/database/schema.sql');
preg_match_all('/CREATE TABLE IF NOT EXISTS (\w+)/',$schema,$matches);
$prefix = 'opsreg_'.bin2hex(random_bytes(4)).'_';
$names = array_fill_keys($matches[1],true);
$rewrite = function (string $sql) use ($prefix,$names): string {
    $sql = preg_replace_callback('/(?<!\.)\b[a-z][a-z0-9_]*\b(?!\.)/i',fn($m)=>isset($names[$m[0]]) ? $prefix.$m[0] : $m[0],$sql);
    return preg_replace('/CONSTRAINT (\w+)/','CONSTRAINT '.$prefix.'$1',$sql);
};
$run = function (string $sql) use ($rewrite): void {
    foreach (DB::splitSql($rewrite($sql)) as $statement) {
        DB::pdo()->exec($statement);
    }
};
$checks = 0;
$assert = function (bool $ok,string $label) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException('Failed: '.$label);
    }
    $checks++;
    echo 'PASS '.$label."\n";
};
$migration = file_get_contents(APP_ROOT.'/database/migrations/0006_operations_manual_orders.sql');
try {
    $run($schema);
    $run($schema);
    $run($migration);
    $run($migration);
    $assert(DB::value("SELECT column_type FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name='operation'",[$prefix.'project_asset_operations'])==="enum('prep','pick','dispatch','return','qc')",'fresh schema matches operation enum after repeated migration');
    foreach (['project_orders'=>['created_at','initial_revision_id'],'project_assets'=>['dispatched_quantity','qc_quantity']] as $table=>$columns) {
        foreach ($columns as $column) {
            $assert((bool)DB::value('SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?',[$prefix.$table,$column]),'fresh schema contains '.$column);
        }
    }
    DB::run('ALTER TABLE '.$prefix.'project_orders DROP COLUMN created_at,DROP COLUMN initial_revision_id');
    DB::run('ALTER TABLE '.$prefix.'project_assets DROP COLUMN dispatched_quantity,DROP COLUMN qc_quantity');
    DB::run("ALTER TABLE ".$prefix."project_asset_operations MODIFY operation ENUM('prep','pick','return') NOT NULL");
    $role = DB::insert($prefix.'roles',['name'=>'Legacy operator','permissions'=>'["projects.view","projects.assets"]']);
    $viewRole = DB::insert($prefix.'roles',['name'=>'Partial operator','permissions'=>'["projects.assets","operations.view"]']);
    $manageRole = DB::insert($prefix.'roles',['name'=>'Existing operator','permissions'=>'["operations.manage"]']);
    $type = DB::insert($prefix.'asset_types',['name'=>'Legacy stock']);
    $asset = DB::insert($prefix.'assets',['tag'=>'LEGACY','asset_type_id'=>$type,'quantity'=>5]);
    $project = DB::insert($prefix.'projects',['name'=>'Legacy show']);
    DB::insert($prefix.'project_orders',['project_id'=>$project,'barcode'=>'SHOW-LEGACY','version'=>7]);
    $revision = DB::insert($prefix.'project_order_revisions',['project_id'=>$project,'revision_number'=>7,'snapshot_json'=>'{"legacy":"immutable"}']);
    DB::insert($prefix.'project_assets',['project_id'=>$project,'asset_id'=>$asset,'quantity'=>5,'prepared_quantity'=>5,'picked_quantity'=>3,'returned_quantity'=>2]);
    $run($migration);
    $run($migration);
    $line = DB::one('SELECT * FROM '.$prefix.'project_assets WHERE project_id=?',[$project]);
    $header = DB::one('SELECT * FROM '.$prefix.'project_orders WHERE project_id=?',[$project]);
    $assert((int)$line['dispatched_quantity']===3,'legacy picks backfilled as dispatch exactly once');
    $assert((int)$line['qc_quantity']===0 && (int)$line['returned_quantity']===2,'legacy returns retained without fabricated QC checks');
    $assert((int)$header['initial_revision_id']===$revision && $header['created_at']!==null && (int)$header['version']===7,'legacy initial history preserved without changing concurrency token');
    $assert(DB::value('SELECT snapshot_json FROM '.$prefix.'project_order_revisions WHERE id=?',[$revision])==='{"legacy":"immutable"}','migration preserves historical snapshot bytes');
    foreach ([$role,$viewRole,$manageRole] as $roleId) {
        $permissions = json_decode(DB::value('SELECT permissions FROM '.$prefix.'roles WHERE id=?',[$roleId]),true);
        $assert(count(array_keys($permissions,'operations.view',true))===1 && count(array_keys($permissions,'operations.manage',true))===1,'migration grants missing operations permissions without duplicates for role '.$roleId);
    }
} finally {
    DB::run('SET FOREIGN_KEY_CHECKS=0');
    foreach (array_reverse($matches[1]) as $table) {
        DB::run('DROP TABLE IF EXISTS '.$prefix.$table);
    }
    DB::run('SET FOREIGN_KEY_CHECKS=1');
}
echo 'All '.$checks." schema/migration regressions passed\n";
