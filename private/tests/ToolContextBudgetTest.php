<?php
declare(strict_types=1);
spl_autoload_register(static function(string $name):void{if(str_starts_with($name,'App\\'))require dirname(__DIR__).'/app/'.substr($name,4).'.php';});
(new ReflectionProperty(\App\Config::class,'values'))->setValue(null,['tools_enabled'=>false]);
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
(new ReflectionProperty(\App\Db::class,'connection'))->setValue(null,$db);
require __DIR__.'/fixtures/account-fixture.php';fixtureAccount($db);
$repo=new \App\ChatRepository();$chat=$repo->create()['id'];$trigger=$repo->addMessage($chat,'user','Preserve this question exactly.');
$relay=new \App\RelayClient(null,static fn($base)=>['base'=>'http://127.0.0.1:1/v1','resolve'=>[]]);
$calls=0;$notify=[];$mock=static function($model,$previous,$chunk)use(&$calls):string{$calls++;return 'short tool summary '.$previous;};
$manager=new \App\ContextManager($repo,$relay,$mock,6000);
try{
    $small=[['role'=>'system','content'=>'Follow the rules.'],['role'=>'user','content'=>'Preserve this question exactly.']];
    $fit=$manager->fitLive($chat,'gpt-6.1-sol',$trigger,$small);
    if($fit['compressed']||$calls!==0||$fit['messages']!==$small)throw new RuntimeException('A small tool context must not be summarized.');
    $fileId=str_repeat('e',32);
    $large=[
        ['role'=>'system','content'=>'Follow the rules.'],
        ['role'=>'user','content'=>str_repeat('earlier history ',600)],
        ['role'=>'assistant','content'=>'Earlier reply'],
        ['role'=>'user','content'=>'Preserve this question exactly.'],
        ['role'=>'assistant','content'=>null,'tool_calls'=>[['id'=>'call_1','type'=>'function','function'=>['name'=>'read_file','arguments'=>'{}']]]],
        ['role'=>'tool','tool_call_id'=>'call_1','content'=>json_encode(['file_id'=>$fileId,'next_offset'=>3000,'text'=>str_repeat('tool result ',3000)])],
    ];
    $event=static function($event)use(&$notify):void{$notify[]=$event['status'];};
    $fit=$manager->fitLive($chat,'gpt-6.1-sol',$trigger,$large,$event);
    if(!$fit['compressed']||$calls===0||$notify!==['start','done'])throw new RuntimeException('Oversized in-flight tool context must be summarized and announced.');
    if(count($fit['messages'])!==2||$fit['messages'][1]['content']!=='Preserve this question exactly.')throw new RuntimeException('Current user request and a valid message sequence must remain intact.');
    if(!str_contains($fit['messages'][0]['content'],'short tool summary')||!str_contains($fit['messages'][0]['content'],$fileId))throw new RuntimeException('The summary must retain relevant tool output and file IDs.');
    $history=$repo->messageList($chat);
    if(empty(end($history)['context_compressed']))throw new RuntimeException('In-flight compression must leave a visible history notice.');
}finally{try{$repo->delete($chat);}catch(\Throwable $e){}if(session_status()===PHP_SESSION_ACTIVE)session_destroy();}
echo "ToolContextBudgetTest: oversized tool context is compressed without losing the current question\n";
