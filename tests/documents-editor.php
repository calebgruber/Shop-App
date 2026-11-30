<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$root = dirname(__DIR__);
$command = [PHP_BINARY, $root . '/modules/reports/_documents_test.php', '--editor-html'];
if (in_array('--values-disabled', $argv, true)) $command[] = '--values-disabled';
$process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
fclose($pipes[0]);
$html = stream_get_contents($pipes[1]);
$error = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
if (proc_close($process) !== 0 || !preg_match('/id="document-editor-data">(.*?)<\/script>/s', $html, $match)) {
    throw new RuntimeException('Could not render editor fixture: ' . $error);
}
if (!str_contains($html, '<div class="document-preview-sticky">')
    || !str_contains($html, '@media(min-width:992px){.document-preview-sticky{position:sticky;')) {
    throw new RuntimeException('Template preview must stay sticky beside the editor on desktop.');
}
$editorSource = file_get_contents($root . '/modules/reports/editor.js');
$documentSource = file_get_contents($root . '/modules/reports/_documents.php');
foreach (["['document-center', 'document-text-col', 'document-text-col', 'document-num', 'document-num']", "['document-text-col', 'document-num', 'document-num', 'document-num']"] as $alignmentClasses) {
    if (!str_contains($editorSource, $alignmentClasses) || !str_contains($documentSource, $alignmentClasses)) {
        throw new RuntimeException('Editor preview must use the same header/data alignment classes as documents.');
    }
}
if (!str_contains($editorSource, "th.style.width = percent[i] + '%'")) {
    throw new RuntimeException('Editor preview header cells must carry the column widths.');
}
$javascript = <<<'JS'
const assert = require('node:assert/strict'), vm = require('node:vm');
const initial = __INITIAL__, elements = new Map();
class Element {
    constructor(tag) { this.tagName = tag; this.children = []; this.events = {}; this.style = {setProperty(){}}; this.value = ''; this.custom = ''; this.validity = {rangeUnderflow:false,rangeOverflow:false,stepMismatch:false}; this.classList = {add(){}}; }
    set id(value) { this._id = value; elements.set(value, this); }
    get id() { return this._id; }
    append(...children) { this.children.push(...children); }
    replaceChildren(...children) { this.children = children; }
    setAttribute(key, value) { this[key] = value; }
    addEventListener(key, fn) { (this.events[key] ||= []).push(fn); }
    setCustomValidity(value) { this.custom = value; }
    checkValidity() { return !this.custom && (this.type !== 'number' || this.value !== '' && Number(this.value) >= Number(this.min ?? 0) && Number(this.value) <= Number(this.max ?? Infinity) && Number.isInteger(Number(this.value))); }
    reportValidity() { return this.checkValidity(); }
    cloneNode() { const copy = new Element(this.tagName); copy.children = this.children.map(c => c.cloneNode ? c.cloneNode(true) : c); copy.style = {...this.style}; return copy; }
    querySelector() { return null; }
}
const document = {readyState:'complete', createElement:tag=>new Element(tag), createTextNode:text=>({textContent:text}), getElementById:id=>elements.get(id), addEventListener(){}};
for (const id of ['document-editor','document-editor-data','document-definition','document-blocks','document-live-preview','add-block','add-block-type','document-column-warning','document-reference-column-warning']) { const el=new Element('div');el.id=id; }
elements.get('document-editor-data').textContent = JSON.stringify(initial);
elements.get('document-editor').checkValidity = () => [...elements.values()].every(el=>el.checkValidity());
for (const [key,value] of Object.entries(initial.definition.styles)) {
    if (Array.isArray(value)) {
        const prefix=key==='column_widths'?'column':'reference-column';
        value.forEach((_,i)=>{
            if (!initial.data.finance && i >= (key==='column_widths'?2:4)) return;
            const el=new Element('input');el.id='style-'+prefix+'-'+i;el.type='number';el.min=5;el.max=85;
        });
    } else {
        const el=new Element('input');el.id='style-'+key;el.type=typeof value==='number'?'number':typeof value==='boolean'?'checkbox':'select';el.min=0;el.max=key.endsWith('_height')?600:100;
    }
}
let sortable;
vm.runInNewContext(__SCRIPT__, {document,window:{Sortable:{create(_,options){sortable=options;}}},console});
let checks=0;
const check=(ok,message)=>{assert.ok(ok,message);checks++;};
const saved=()=>JSON.parse(elements.get('document-definition').value);
const set=(id,value)=>{const el=elements.get(id);el.value=String(value);for(const fn of el.events.input||[])fn();};
for(const part of ['item','table_header','category','heading']){
    set('style-'+part+'_max_height',20);set('style-'+part+'_min_height',30);
    check(!elements.get('style-'+part+'_max_height').checkValidity(),'invalid pair '+part);
    set('style-'+part+'_max_height',40);
    check(saved().styles[part+'_min_height']===30 && saved().styles[part+'_max_height']===40,'atomic correction '+part);
    set('style-'+part+'_max_height',-1);check(!elements.get('style-'+part+'_max_height').checkValidity(),'negative '+part);
    set('style-'+part+'_max_height',1201);check(!elements.get('style-'+part+'_max_height').checkValidity(),'huge '+part);
    set('style-'+part+'_max_height',40);
}
initial.definition.blocks.forEach((_,i)=>{
    set('block-'+i+'-min_height',50);set('block-'+i+'-max_height',20);
    check(!elements.get('block-'+i+'-max_height').checkValidity(),'invalid block '+i);
    set('block-'+i+'-max_height',60);set('block-'+i+'-width',75);set('block-'+i+'-padding',4);set('block-'+i+'-text_size',12);set('block-'+i+'-spacing',8);
    check(saved().blocks[i].sizing.min_height===50 && saved().blocks[i].sizing.width===75 && saved().blocks[i].sizing.text_size===12,'corrected block '+i);
});
set('style-reference-column-0',10);check(!!elements.get('style-reference-column-0').custom,'invalid reference total');
set('style-reference-column-0',6);check(!elements.get('style-reference-column-0').custom,'valid reference total');
const old=saved().blocks.map(b=>b.type);
sortable.onEnd({oldIndex:2,newIndex:0});check(saved().blocks[0].type===old[2],'sortable reorders definitions');
check(saved().styles.column_widths.join(',')==='50,14,18,18','legacy widths retained');
const fire=(id,type,event={})=>{for(const fn of elements.get(id).events[type]||[])fn({preventDefault(){},stopPropagation(){},...event});};
const headingIndex=saved().blocks.findIndex(b=>b.type==='heading');
check(!('layout' in saved().blocks[headingIndex]),'legacy blocks start without element layout');
elements.get('block-'+headingIndex+'-layout').checked=true;fire('block-'+headingIndex+'-layout','change');
const layout=()=>saved().blocks[headingIndex].layout;
check(layout() && layout().elements.length===Object.keys(initial.elementKeys.heading).length,'toggle adds every allowlisted heading element');
const business=()=>layout().elements.find(e=>e.key==='business');
fire('block-'+headingIndex+'-element-business','keydown',{key:'ArrowRight'});
fire('block-'+headingIndex+'-element-business','keydown',{key:'ArrowDown',shiftKey:true});
check(business().x===1 && business().y===5,'arrow keys nudge on 1% grid (Shift = 5%)');
check(elements.get('block-'+headingIndex+'-element-business-x').value===1,'numeric fallback follows keyboard nudge');
fire('block-'+headingIndex+'-element-business','keydown',{key:'ArrowRight',altKey:true});
check(business().w===34,'Alt+Arrow resizes width');
for(let i=0;i<200;i++)fire('block-'+headingIndex+'-element-business','keydown',{key:'ArrowRight'});
check(business().x+business().w===100,'element is clamped inside the page');
set('block-'+headingIndex+'-element-business-size',3);check(!!elements.get('block-'+headingIndex+'-element-business-size').custom,'tiny element size rejected');
set('block-'+headingIndex+'-element-business-size',14);check(business().size===14,'element size saved');
const flat=el=>(el.textContent||'')+' '+(el.children||[]).map(c=>typeof c==='string'?c:flat(c)).join(' ');
check(flat(elements.get('document-live-preview')).includes(initial.data.business),'positioned elements render in live preview');
elements.get('block-'+headingIndex+'-element-business-hidden').checked=true;fire('block-'+headingIndex+'-element-business-hidden','change');
check(business().hidden===true,'element can be hidden');
elements.get('block-'+headingIndex+'-layout').checked=false;fire('block-'+headingIndex+'-layout','change');
check(!('layout' in saved().blocks[headingIndex]),'toggle off restores legacy rendering');
if (!initial.data.finance) {
    check(!('currency' in initial.data) && !('unit_cost' in initial.data.rows[0]),'no monetary preview payload');
    check(!elements.has('style-column-2') && !elements.has('style-reference-column-4'),'no monetary controls');
    const flatten=el=>(el.textContent||'')+' '+(el.children||[]).map(child=>typeof child==='string'?child:flatten(child)).join(' ');
    const preview=flatten(elements.get('document-live-preview'));
    check(!preview.includes('Item Cost') && !preview.includes('Unit cost') && !preview.includes('Line total'),'no monetary preview headers or totals');
}
console.log('Document editor: '+checks+' checks passed');
JS;
$javascript = str_replace(['__INITIAL__', '__SCRIPT__'], [$match[1], json_encode(file_get_contents($root . '/modules/reports/editor.js'), JSON_THROW_ON_ERROR)], $javascript);
$process = proc_open(['node'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
if (!is_resource($process)) {
    throw new RuntimeException('Node is required for document editor interaction tests.');
}
fwrite($pipes[0], $javascript);
fclose($pipes[0]);
echo stream_get_contents($pipes[1]);
$error = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
if (proc_close($process) !== 0) {
    throw new RuntimeException($error);
}
