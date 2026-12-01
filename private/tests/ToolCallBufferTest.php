<?php
declare(strict_types=1);
spl_autoload_register(static function(string $n):void { if(str_starts_with($n,'App\\')) require dirname(__DIR__).'/app/'.substr($n,4).'.php'; });
assert(class_exists(\App\ToolCallBuffer::class), 'A bounded streamed tool call assembler must exist');
$b=new \App\ToolCallBuffer();
$b->push([['index'=>0,'id'=>'call_a','type'=>'function','function'=>['name'=>'create_','arguments'=>'{"filename":"a']]]);
$b->push([['index'=>0,'function'=>['name'=>'file','arguments'=>'.txt","content":"你好"}']]]);
$want=[['id'=>'call_a','type'=>'function','function'=>['name'=>'create_file','arguments'=>'{"filename":"a.txt","content":"你好"}']]];
assert($b->finish()===$want,'Fragmented arguments and function names are reassembled exactly');
foreach([
    [['index'=>9,'id'=>'call_a','function'=>['name'=>'read_file','arguments'=>'{}']]],
    [['index'=>0,'id'=>'bad id','function'=>['name'=>'read_file','arguments'=>'{}']]],
    [['index'=>0,'id'=>'call_a','function'=>['name'=>'read_file','arguments'=>str_repeat('x',262145)]]],
] as $chunks){try{$bad=new \App\ToolCallBuffer();$bad->push($chunks);$bad->finish();assert(false,'Malformed/oversized calls must be rejected');}catch(\App\ApiException $e){assert($e->httpStatus===502);}}
echo "ToolCallBufferTest: 5 checks OK\n";
