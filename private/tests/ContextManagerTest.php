<?php
declare(strict_types=1);
spl_autoload_register(static function(string $name):void{if(str_starts_with($name,'App\\'))require dirname(__DIR__).'/app/'.substr($name,4).'.php';});
$config=require dirname(__DIR__).'/config/app.php';
if (empty($config['test_environment'])) throw new RuntimeException('This test requires an isolated fixture configuration.');
$config['tools_enabled']=false;
(new ReflectionProperty(\App\Config::class,'values'))->setValue(null,$config);
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
(new ReflectionProperty(\App\Db::class,'connection'))->setValue(null,$db);
\App\Db::installSchema($db);\App\Auth::start();\App\Auth::login('Tree','fixture-legacy-password');
$repo=new \App\ChatRepository();
$relay=new \App\RelayClient(null,static fn($base)=>['base'=>'http://127.0.0.1:1/v1','resolve'=>[]]);
$chats=[];$checks=0;
$check=static function(bool $ok,string $message)use(&$checks):void{if(!$ok)throw new RuntimeException($message);$checks++;};
try {
    $small=$repo->create()['id'];$chats[]=$small;
    $smallId=$repo->addMessage($small,'user','Small chat is kept exactly.');
    $calls=0;$mock=static function($model,$previous,$chunk)use(&$calls):string{$calls++;return 'compressed '.$calls.' '.$previous;};
    $smallContext=(new \App\ContextManager($repo,$relay,$mock,6000))->build($small,'gpt-6.1-sol',$smallId);
    $check(!$smallContext['compressed'] && $calls===0,'A short chat is not compressed');
    $check(str_contains(json_encode($smallContext['messages']),'Small chat is kept exactly.'),'A short message remains in the model input');

    $long=$repo->create()['id'];$chats[]=$long;
    for($i=0;$i<12;$i++)$repo->addMessage($long,$i%2?'assistant':'user',str_repeat('history-'.$i.' ',420));
    $trigger=$repo->addMessage($long,'user','Keep the newest request exactly.');
    $before=$repo->messageList($long);$events=[];
    $notify=static function(array $event)use(&$events):void{$events[]=$event['status'];};
    $context=(new \App\ContextManager($repo,$relay,$mock,6000))->build($long,'gpt-6.1-sol',$trigger,$notify);
    $check($context['compressed'] && $calls>0,'An over-budget chat is summarized');
    $check($events[0]==='start' && end($events)==='done','Compression emits start and completion notices');
    $row=$db->query("SELECT through_message_id,summary FROM context_summaries WHERE chat_id='".$long."'")->fetch();
    $check((int)$row['through_message_id']<$trigger && str_contains($row['summary'],'compressed'),'Summary persists only for older messages');
    $after=$repo->messageList($long);
    $check(count($before)===count($after) && $after[0]['content']===$before[0]['content'],'Compression preserves the full visible history');
    $check(!empty(end($after)['context_compressed']),'A compression notice persists on the triggering message');
    $encoded=json_encode($context['messages'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    $check(str_contains($encoded,'compressed') && str_contains($encoded,'Keep the newest request exactly.'),'Model input contains summary and latest message');
    $callCount=$calls;
    $second=(new \App\ContextManager($repo,$relay,$mock,6000))->build($long,'gpt-6.1-sol',$trigger);
    $check(!$second['compressed'] && $calls===$callCount,'Saved summary prevents repeated compression of the same context');

    for($i=0;$i<10;$i++)$repo->addMessage($long,$i%2?'assistant':'user',str_repeat('additional-'.$i.' ',400));
    $trigger2=$repo->addMessage($long,'user','Next request');
    $injected=false;
    $concurrent=static function($model,$previous,$chunk)use(&$injected,$db,$long):string{
        if(!$injected){$injected=true;$db->prepare('UPDATE context_summaries SET summary=? WHERE chat_id=?')->execute(['OTHER_CONCURRENT_SUMMARY',$long]);}
        return 'merge '.$previous;
    };
    $concurrentContext=(new \App\ContextManager($repo,$relay,$concurrent,6000))->build($long,'gpt-6.1-sol',$trigger2);
    $check(str_contains(json_encode($concurrentContext['messages']),'OTHER_CONCURRENT_SUMMARY'),'Concurrent summaries are retried rather than overwritten');

    $failed=$repo->create()['id'];$chats[]=$failed;
    for($i=0;$i<10;$i++)$repo->addMessage($failed,$i%2?'assistant':'user',str_repeat('failure history ',400));
    $failedId=$repo->addMessage($failed,'user','Latest request');
    $bad=static function(){throw new \App\ApiException('mock summarizer failed',502);};
    try{(new \App\ContextManager($repo,$relay,$bad,6000))->build($failed,'gpt-6.1-sol',$failedId);$check(false,'A failed summary must stop the request');}
    catch(\App\ApiException $e){$check($e->httpStatus===502,'Compression failure is reported');}
    $q=$db->prepare('SELECT COUNT(*) FROM context_summaries WHERE chat_id=?');$q->execute([$failed]);
    $check((int)$q->fetchColumn()===0 && count($repo->messageList($failed))===11,'Failure keeps original history and does not create a fake summary');
    $stopped=(new \App\ContextManager($repo,$relay,$mock,6000))->build($failed,'gpt-6.1-sol',$failedId,null,static fn()=>true);
    $check(!empty($stopped['stopped']),'Stop is honored before compression');
} finally {
    foreach($chats as $id){try{$repo->delete($id);}catch(\Throwable $e){}}
    if(session_status()===PHP_SESSION_ACTIVE)session_destroy();
}
echo "ContextManagerTest: $checks checks OK\n";
