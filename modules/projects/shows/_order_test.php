<?php
/** Run with php modules/projects/shows/_order_test.php. No database required. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__,3) . '/app/bootstrap.php';
require __DIR__ . '/_order.php';
$checks = 0;
$assert = function (bool $condition,string $name) use (&$checks): void {
    $checks++;
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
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
foreach ([0,1,100000,'0','0001','100000'] as $value) {
    $assert(projects_order_quantity($value)===(int)$value,'valid integer quantity');
}
foreach ([-1,100001,'1.5','2e2','','12abc',[],null,true] as $value) {
    $reject(fn()=>projects_order_quantity($value),'invalid integer quantity rejected');
}
$empty = ['quantity'=>0,'prepared_quantity'=>0,'picked_quantity'=>0,'returned_quantity'=>0];
$prepared = projects_order_transition($empty,'prep',5);
$assert($prepared===['quantity'=>5,'prepared_quantity'=>5,'picked_quantity'=>0,'returned_quantity'=>0],'bulk preparation allocates quantity');
$picked = projects_order_transition($prepared,'pick',3);
$assert($picked['picked_quantity']===3,'partial pick');
$returned = projects_order_transition($picked,'return',2);
$assert($returned['returned_quantity']===2 && $returned['picked_quantity']===3,'partial return retains picked history');
$reject(fn()=>projects_order_transition($picked,'pick',3),'overpick rejected');
$reject(fn()=>projects_order_transition($returned,'return',2),'overreturn rejected');
$reject(fn()=>projects_order_transition($empty,'return',1),'unpicked return rejected');
$reject(fn()=>projects_order_transition($empty,'pick',1),'unprepared pick rejected');
$reject(fn()=>projects_order_transition($empty,'prep',0),'zero operation rejected');
$reject(fn()=>projects_order_transition($empty,'delete',1),'unknown operation rejected');
$serial = projects_order_transition(projects_order_transition(projects_order_transition($empty,'prep',1),'pick',1),'return',1);
$reject(fn()=>projects_order_transition($serial,'pick',1),'duplicate serial pick rejected');
$reject(fn()=>projects_order_transition($serial,'return',1),'duplicate serial return rejected');
$parts = DB::splitSql(file_get_contents(APP_ROOT.'/database/migrations/0004_show_orders.sql'));
$assert(count($parts)===21,'migration contains four independently guarded columns, four tables and show barcode backfill');
$barcode = projects_order_barcode_svg('SHOW-1');
$assert(str_contains($barcode,'viewBox="0 0 121 65"'),'Code 128 symbol includes start, checksum, stop and quiet zones');
$assert(str_contains($barcode,'Show barcode SHOW-1'),'barcode accessible label');
$reject(fn()=>projects_order_barcode_svg("\n"),'non-printable barcode rejected');
$recipes = [1=>[['asset_type_id'=>3,'quantity'=>2,'name'=>'Cable']],2=>[['asset_type_id'=>3,'quantity'=>1,'name'=>'Cable']],3=>[['asset_type_id'=>4,'quantity'=>3,'name'=>'Connector']]];
$expanded = array_column(projects_order_expand_lines([
    ['asset_type_id'=>1,'required_quantity'=>2,'spare_quantity'=>1],
    ['asset_type_id'=>2,'required_quantity'=>1,'spare_quantity'=>0],
],$recipes),null,'asset_type_id');
$assert($expanded[3]['required_quantity']===5 && $expanded[3]['spare_quantity']===2,'shared accessories sum parent multiplicities');
$assert($expanded[4]['required_quantity']===15 && $expanded[4]['spare_quantity']===6,'nested components multiply quantities');
$again = array_column(projects_order_expand_lines(array_values($expanded),$recipes),null,'asset_type_id');
$assert($again===$expanded,'recipe inclusion is idempotent');
$extras = projects_order_expand_lines([['asset_type_id'=>1,'required_quantity'=>1,'spare_quantity'=>0],['asset_type_id'=>3,'required_quantity'=>12,'spare_quantity'=>1]],$recipes);
$assert(array_column($extras,null,'asset_type_id')[3]['required_quantity']===12,'explicit accessory extras retained');
$assert(array_column($extras,null,'asset_type_id')[4]['required_quantity']===36,'extra accessories propagate to nested components');
$reject(fn()=>projects_order_expand_lines([['asset_type_id'=>1,'required_quantity'=>1,'spare_quantity'=>0]],[1=>[['asset_type_id'=>1,'quantity'=>1]]]),'cyclic recipe rejected');
$reject(fn()=>projects_order_expand_lines([['asset_type_id'=>1,'required_quantity'=>100000,'spare_quantity'=>0]],$recipes),'expanded overflow rejected');
$hold = ['quantity'=>10,'prepared_quantity'=>3,'returned_quantity'=>1,'start_at'=>'2030-01-01 10:00:00','end_at'=>'2030-01-02 18:00:00','deleted_at'=>null,'assets_released'=>0];
$assert(projects_order_stock_hold($hold,'2030-02-01 10:00:00','2030-02-02 18:00:00')===2,'nonoverlap holds physical stock only');
$assert(projects_order_stock_hold($hold,'2030-01-01 10:00:00','2030-01-02 18:00:00')===9,'overlap holds full outstanding allocation');
$hold['assets_released']=1;
$assert(projects_order_stock_hold($hold,null,null)===2,'released shows still hold physical stock');
$hold['assets_released']=0;$hold['prepared_quantity']=0;$hold['returned_quantity']=0;$hold['start_at']=null;$hold['end_at']=null;
$assert(projects_order_stock_hold($hold,'2030-02-01 10:00:00','2030-02-02 18:00:00')===10,'undated legacy reservations remain conservative');
echo 'All ' . $checks . " show order tests passed\n";
