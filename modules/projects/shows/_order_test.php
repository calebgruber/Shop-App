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
$assert($prepared===['quantity'=>5,'prepared_quantity'=>5,'picked_quantity'=>0,'dispatched_quantity'=>0,'returned_quantity'=>0,'qc_quantity'=>0],'bulk preparation allocates quantity');
$picked = projects_order_transition($prepared,'pick',3);
$assert($picked['picked_quantity']===3,'partial pick');
$dispatched = projects_order_transition($picked,'dispatch',2);
$returned = projects_order_transition($dispatched,'return',2);
$assert($returned['returned_quantity']===2 && $returned['picked_quantity']===3,'partial return retains picked history');
$checked = projects_order_transition($returned,'qc',1);
$assert($checked['qc_quantity']===1 && $checked['returned_quantity']===2,'QC records a partial post-return check');
$reject(fn()=>projects_order_transition($checked,'qc',2),'QC greater than returned rejected');
$reject(fn()=>projects_order_transition($picked,'return',1),'return before dispatch rejected');
$reject(fn()=>projects_order_transition($dispatched,'dispatch',2),'overdispatch rejected');
$reject(fn()=>projects_order_transition($empty,'qc',1),'QC before return rejected');
$reject(fn()=>projects_order_transition($picked,'pick',3),'overpick rejected');
$reject(fn()=>projects_order_transition($returned,'return',2),'overreturn rejected');
$reject(fn()=>projects_order_transition($empty,'return',1),'unpicked return rejected');
$reject(fn()=>projects_order_transition($empty,'pick',1),'unprepared pick rejected');
$reject(fn()=>projects_order_transition($empty,'prep',0),'zero operation rejected');
$reject(fn()=>projects_order_transition($empty,'delete',1),'unknown operation rejected');
$assert(projects_order_stage_capacity(null,'prep')===PHP_INT_MAX,'new allocation can prepare');
$assert(projects_order_stage_capacity(null,'pick')===0,'missing allocation cannot pick');
$assert(projects_order_stage_capacity($checked,'pick')===2,'pick capacity uses unpicked preparations');
$assert(projects_order_stage_capacity($checked,'dispatch')===1,'dispatch capacity uses undispatched picks');
$assert(projects_order_stage_capacity($checked,'return')===0,'return capacity excludes already returned stock');
$assert(projects_order_stage_capacity($checked,'qc')===1,'QC capacity excludes already checked stock');
$legacy = ['quantity'=>2,'prepared_quantity'=>0,'picked_quantity'=>0,'dispatched_quantity'=>0,'returned_quantity'=>0,'qc_quantity'=>0];
$reject(fn()=>projects_order_legacy_transition(null,'prep',1),'legacy scan cannot add an allocation');
$reject(fn()=>projects_order_legacy_transition($legacy,'prep',3),'legacy preparation cannot exceed allocation');
$legacy = projects_order_legacy_transition($legacy,'prep',2);
$reject(fn()=>projects_order_legacy_transition($legacy,'prep',1),'legacy allocation cannot grow on repeated prep');
$legacy = projects_order_legacy_transition($legacy,'pick',2);
$legacy = projects_order_legacy_transition($legacy,'dispatch',2);
$legacy = projects_order_transition($legacy,'return',2);
$assert($legacy['quantity']===2 && $legacy['returned_quantity']===2,'legacy allocation can advance through return without growing');
$serial = $empty;
foreach (['prep','pick','dispatch','return','qc'] as $operation) {
    $serial = projects_order_transition($serial,$operation,1);
}
$reject(fn()=>projects_order_transition($serial,'pick',1),'duplicate serial pick rejected');
$reject(fn()=>projects_order_transition($serial,'return',1),'duplicate serial return rejected');
$reject(fn()=>projects_order_transition($serial,'dispatch',1),'duplicate serial dispatch rejected');
$reject(fn()=>projects_order_transition($serial,'qc',1),'duplicate serial QC rejected');
$simpleSteps = projects_operation_validate_steps(['pick','qc','return']);
$assert($simpleSteps===['pick','return','qc'],'workflow steps use lifecycle order');
$simplePick = projects_order_transition($empty,'pick',2,$simpleSteps);
$assert($simplePick['prepared_quantity']===2 && $simplePick['picked_quantity']===2,'skipped preparation still holds stock');
$simpleReturn = projects_order_transition($simplePick,'return',1,$simpleSteps);
$assert($simpleReturn['dispatched_quantity']===1 && $simpleReturn['returned_quantity']===1,'skipped dispatch advances only returned stock');
$assert(projects_order_stage_capacity($simpleReturn,'return',$simpleSteps)===1,'partial simple return keeps remaining picked stock eligible');
$reject(fn()=>projects_order_transition($simpleReturn,'return',2,$simpleSteps),'optional stages cannot overreturn');
$reject(fn()=>projects_order_transition($simpleReturn,'prep',1,$simpleSteps),'disabled stage rejected');
$simpleQc = projects_order_transition($simpleReturn,'qc',1,$simpleSteps);
$assert($simpleQc['qc_quantity']===1,'optional workflow QC checks returned stock');
$noQc = ['dispatch','return'];
$simpleDispatch = projects_order_transition($empty,'dispatch',3,$noQc);
$assert($simpleDispatch['prepared_quantity']===3 && $simpleDispatch['picked_quantity']===3,'dispatch-only outbound holds all stock');
$simpleDispatch = projects_order_transition($simpleDispatch,'return',3,$noQc);
$assert($simpleDispatch['returned_quantity']===3,'dispatch-only workflow can fully return');
$reject(fn()=>projects_order_transition($simpleDispatch,'qc',1,$noQc),'disabled QC rejected');
$reject(fn()=>projects_operation_validate_steps(['return','qc']),'workflow needs an outbound step');
$reject(fn()=>projects_operation_validate_steps(['pick']),'workflow requires return');
$reject(fn()=>projects_operation_validate_steps(['pick','return','bogus']),'unknown workflow steps rejected');
$reject(fn()=>projects_operation_validate_steps(['pick','return','pick']),'duplicate workflow steps rejected');
$reject(fn()=>projects_operation_validate_steps([['pick'],'return']),'nested workflow input rejected');
$reject(fn()=>projects_order_legacy_transition(['quantity'=>1]+$empty,'pick',2,['pick','return']),'implicit legacy prep cannot exceed allocation');
$pullSteps = projects_operation_validate_steps(['prep','return']);
$pulled = projects_order_transition($empty,'prep',2,$pullSteps);
$returnedPull = projects_order_transition($pulled,'return',1,$pullSteps);
$assert($returnedPull['returned_quantity']===1 && $returnedPull['picked_quantity']===1 && $returnedPull['dispatched_quantity']===1,'pull and return workflow skips pick, dispatch and QC safely');
$reject(fn()=>projects_order_transition($pulled,'pick',1,$pullSteps),'pick cannot run when disabled in pull and return workflow');
$reject(fn()=>projects_order_transition($returnedPull,'qc',1,$pullSteps),'QC cannot run when disabled in pull and return workflow');
$parts = DB::splitSql(file_get_contents(APP_ROOT.'/database/migrations/0004_show_orders.sql'));
$assert(count($parts)===21,'migration contains four independently guarded columns, four tables and show barcode backfill');
$barcode = projects_order_barcode_svg('SHOW-1');
if (is_file(APP_ROOT.'/vendor/autoload.php')) {
    $assert(str_contains($barcode,'<svg') && str_contains($barcode,'<rect'),'PDF417 show label renders');
    $assert(str_contains($barcode,'PDF417 show barcode SHOW-1'),'barcode accessible label');
} else {
    $assert($barcode==='','missing PDF417 dependency safely returns no SVG');
}
$assert(projects_order_barcode_svg('')==='','blank barcode does not render');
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
$financial = [
    'project'=>['name'=>'Show','invoice_notes'=>'Private invoice note','finance'=>['total'=>300]],
    'lines'=>[['asset_type_id'=>1,'required_quantity'=>2,'rental_price'=>40,'asset_type'=>['day_rate'=>10,'week_rate'=>40,'value'=>900,'currency'=>'GBP']]],
    'allocations'=>[['unit_cost'=>40,'state'=>['prepared_quantity'=>2],'nested'=>['purchase_price'=>90,'discount_pct'=>10,'tax_amount'=>4]]],
    'shop_total'=>12,'available'=>10,'total_quantity'=>2,'total_mass'=>5,'received_quantity'=>1,'hire_days'=>3,
];
$redacted = projects_order_redact_values($financial);
$assert($redacted === [
    'project'=>['name'=>'Show'],
    'lines'=>[['asset_type_id'=>1,'required_quantity'=>2,'asset_type'=>[]]],
    'allocations'=>[['state'=>['prepared_quantity'=>2],'nested'=>[]]],
    'shop_total'=>12,'available'=>10,'total_quantity'=>2,'total_mass'=>5,'received_quantity'=>1,'hire_days'=>3,
],'recursive redaction removes monetary fields and retains stock counts');
$assert($financial['lines'][0]['rental_price']===40 && $financial['allocations'][0]['unit_cost']===40,'redaction does not mutate source snapshots or receipts');
echo 'All ' . $checks . " show order tests passed\n";
